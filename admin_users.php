<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_role('admin');

$pdo = get_db_connection();
$successMessage = '';
$errorMessages = [];
$editingUser = null;
$allowedRoles = ['client', 'receptionist', 'stylist', 'admin'];
$staffRoles = ['receptionist', 'stylist', 'admin'];
$allowedStylistLevels = ['Junior', 'Senior'];
$roleFilter = $_GET['role'] ?? 'all';
$currentAdminId = current_user_id();

if (!in_array($roleFilter, array_merge(['all'], $allowedRoles), true)) {
    $roleFilter = 'all';
}

function user_status_text(int $isActive): string
{
    return $isActive === 1 ? 'Active' : 'Inactive';
}

function user_display_name(array $user): string
{
    if (($user['stylist_display_name'] ?? '') !== '') {
        return $user['stylist_display_name'];
    }

    $clientName = trim(($user['client_fname'] ?? '') . ' ' . ($user['client_lname'] ?? ''));
    if ($clientName !== '') {
        return $clientName;
    }

    return '-';
}

function user_snapshot(array $user): array
{
    return [
        'phone_number' => $user['phone_number'] ?? '',
        'email' => $user['email'] ?? '',
        'role' => $user['role'] ?? '',
        'auth_provider' => $user['auth_provider'] ?? '',
        'must_change_password' => (int) ($user['must_change_password'] ?? 0),
        'is_active' => (int) ($user['is_active'] ?? 0),
    ];
}

function write_user_audit(PDO $pdo, string $actionType, int $userId, ?array $oldValue, ?array $newValue): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO audit_logs (user_id, action_type, entity_type, entity_id, old_value, new_value)
         VALUES (:user_id, :action_type, :entity_type, :entity_id, :old_value, :new_value)'
    );

    $stmt->execute([
        'user_id' => current_user_id(),
        'action_type' => $actionType,
        'entity_type' => 'users',
        'entity_id' => $userId,
        'old_value' => $oldValue === null ? null : json_encode($oldValue),
        'new_value' => $newValue === null ? null : json_encode($newValue),
    ]);
}

function find_user(PDO $pdo, int $userId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT u.user_id, u.phone_number, u.email, u.role, u.auth_provider,
                u.must_change_password, u.is_active, u.created_at, u.updated_at,
                cp.fname AS client_fname, cp.lname AS client_lname,
                sp.display_name AS stylist_display_name, sp.level AS stylist_level
         FROM users u
         LEFT JOIN client_profiles cp ON cp.client_id = u.user_id
         LEFT JOIN stylist_profiles sp ON sp.stylist_id = u.user_id
         WHERE u.user_id = :user_id
         LIMIT 1'
    );
    $stmt->execute(['user_id' => $userId]);
    $user = $stmt->fetch();

    return $user ?: null;
}

function user_value_exists(PDO $pdo, string $field, string $value, int $exceptUserId = 0): bool
{
    if (!in_array($field, ['email', 'phone_number'], true)) {
        return false;
    }

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE {$field} = :value AND user_id <> :user_id");
    $stmt->execute([
        'value' => $value,
        'user_id' => $exceptUserId,
    ]);

    return (int) $stmt->fetchColumn() > 0;
}

function format_user_datetime(?string $value): string
{
    if (!$value) {
        return '-';
    }

    return date('M j, Y g:i A', strtotime($value));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'save_user') {
            $userId = (int) ($_POST['user_id'] ?? 0);
            $phoneNumber = trim($_POST['phone_number'] ?? '');
            $email = trim($_POST['email'] ?? '');
            $role = trim($_POST['role'] ?? '');
            $temporaryPassword = $_POST['temporary_password'] ?? '';
            $mustChangePassword = isset($_POST['must_change_password']) ? 1 : 0;
            $isActive = isset($_POST['is_active']) ? 1 : 0;
            $clientFname = trim($_POST['client_fname'] ?? '');
            $clientLname = trim($_POST['client_lname'] ?? '');
            $displayName = trim($_POST['display_name'] ?? '');
            $level = trim($_POST['level'] ?? '');
            $oldUser = $userId > 0 ? find_user($pdo, $userId) : null;

            if ($phoneNumber === '') {
                $errorMessages[] = 'Phone number is required.';
            }

            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $errorMessages[] = 'Email must be valid.';
            }

            if ($userId === 0 && !in_array($role, $allowedRoles, true)) {
                $errorMessages[] = 'New admin-created accounts must be client, receptionist, stylist, or admin.';
            }

            if ($userId > 0 && $oldUser === null) {
                $errorMessages[] = 'User record was not found.';
            }

            if ($userId > 0 && $oldUser !== null) {
                $roleCanChange = in_array($oldUser['role'], ['receptionist', 'admin'], true);
                if (!$roleCanChange) {
                    $role = $oldUser['role'];
                } elseif (!in_array($role, ['receptionist', 'admin'], true)) {
                    $errorMessages[] = 'Only receptionist and admin accounts can safely switch roles here.';
                }

                if ($userId === $currentAdminId && $isActive === 0) {
                    $errorMessages[] = 'You cannot deactivate your own currently logged-in account.';
                }
            }

            if ($userId === 0 && trim($temporaryPassword) === '') {
                $errorMessages[] = 'Temporary password is required when creating a user.';
            }

            if ($role === 'client') {
                if ($clientFname === '') {
                    $errorMessages[] = 'Client first name is required.';
                }

                if ($clientLname === '') {
                    $errorMessages[] = 'Client last name is required.';
                }
            }

            if ($role === 'stylist') {
                if ($displayName === '') {
                    $errorMessages[] = 'Display name is required for stylist accounts.';
                }

                if (!in_array($level, $allowedStylistLevels, true)) {
                    $errorMessages[] = 'Stylist level must be Junior or Senior.';
                }
            }

            if ($email !== '' && user_value_exists($pdo, 'email', $email, $userId)) {
                $errorMessages[] = 'Email is already used by another account.';
            }

            if ($phoneNumber !== '' && user_value_exists($pdo, 'phone_number', $phoneNumber, $userId)) {
                $errorMessages[] = 'Phone number is already used by another account.';
            }

            if (!$errorMessages) {
                $pdo->beginTransaction();

                if ($userId > 0) {
                    $stmt = $pdo->prepare(
                        'UPDATE users
                         SET phone_number = :phone_number,
                             email = :email,
                             role = :role,
                             must_change_password = :must_change_password,
                             is_active = :is_active
                         WHERE user_id = :user_id'
                    );
                    $stmt->execute([
                        'phone_number' => $phoneNumber,
                        'email' => $email,
                        'role' => $role,
                        'must_change_password' => $mustChangePassword,
                        'is_active' => $isActive,
                        'user_id' => $userId,
                    ]);

                    $newUser = find_user($pdo, $userId);
                    write_user_audit($pdo, 'user_update', $userId, user_snapshot($oldUser), user_snapshot($newUser));
                    $successMessage = 'User updated successfully.';
                } else {
                    $stmt = $pdo->prepare(
                        'INSERT INTO users (phone_number, email, role, auth_provider, password_hash, must_change_password, is_active)
                         VALUES (:phone_number, :email, :role, "local", :password_hash, :must_change_password, 1)'
                    );
                    $stmt->execute([
                        'phone_number' => $phoneNumber,
                        'email' => $email,
                        'role' => $role,
                        'password_hash' => password_hash($temporaryPassword, PASSWORD_DEFAULT),
                        'must_change_password' => in_array($role, $staffRoles, true) ? 1 : 0,
                    ]);

                    $newUserId = (int) $pdo->lastInsertId();

                    if ($role === 'client') {
                        $stmt = $pdo->prepare(
                            'INSERT INTO client_profiles (client_id, fname, lname, allergies_text, allergies_consent, reward_points_balance, no_show_count)
                             VALUES (:client_id, :fname, :lname, NULL, 0, 0, 0)'
                        );
                        $stmt->execute([
                            'client_id' => $newUserId,
                            'fname' => $clientFname,
                            'lname' => $clientLname,
                        ]);
                    } elseif ($role === 'stylist') {
                        $stmt = $pdo->prepare(
                            'INSERT INTO stylist_profiles (stylist_id, display_name, level, is_active)
                             VALUES (:stylist_id, :display_name, :level, 1)'
                        );
                        $stmt->execute([
                            'stylist_id' => $newUserId,
                            'display_name' => $displayName,
                            'level' => $level,
                        ]);
                    }

                    $newUser = find_user($pdo, $newUserId);
                    write_user_audit($pdo, 'user_create', $newUserId, null, user_snapshot($newUser));
                    $successMessage = $role === 'client' ? 'Client user created successfully.' : 'Staff user created successfully.';
                }

                $pdo->commit();
            }
        }

        if ($action === 'toggle_status') {
            $userId = (int) ($_POST['user_id'] ?? 0);
            $oldUser = find_user($pdo, $userId);

            if ($oldUser === null) {
                $errorMessages[] = 'User record was not found.';
            } elseif ($userId === $currentAdminId && (int) $oldUser['is_active'] === 1) {
                $errorMessages[] = 'You cannot deactivate your own currently logged-in account.';
            } else {
                $newStatus = (int) $oldUser['is_active'] === 1 ? 0 : 1;
                $stmt = $pdo->prepare('UPDATE users SET is_active = :is_active WHERE user_id = :user_id');
                $stmt->execute([
                    'is_active' => $newStatus,
                    'user_id' => $userId,
                ]);

                $newUser = find_user($pdo, $userId);
                write_user_audit(
                    $pdo,
                    $newStatus === 1 ? 'user_activate' : 'user_deactivate',
                    $userId,
                    user_snapshot($oldUser),
                    user_snapshot($newUser)
                );
                $successMessage = $newStatus === 1 ? 'User activated successfully.' : 'User deactivated successfully.';
            }
        }

        if ($action === 'reset_password') {
            $userId = (int) ($_POST['user_id'] ?? 0);
            $temporaryPassword = $_POST['new_temporary_password'] ?? '';
            $oldUser = find_user($pdo, $userId);

            if ($oldUser === null) {
                $errorMessages[] = 'User record was not found.';
            } elseif (trim($temporaryPassword) === '') {
                $errorMessages[] = 'New temporary password is required.';
            } elseif ($oldUser['auth_provider'] === 'google') {
                $errorMessages[] = 'Google-only accounts cannot be password reset here.';
            } else {
                $stmt = $pdo->prepare(
                    'UPDATE users
                     SET password_hash = :password_hash,
                         must_change_password = 1
                     WHERE user_id = :user_id'
                );
                $stmt->execute([
                    'password_hash' => password_hash($temporaryPassword, PASSWORD_DEFAULT),
                    'user_id' => $userId,
                ]);

                $newUser = find_user($pdo, $userId);
                write_user_audit($pdo, 'user_password_reset', $userId, user_snapshot($oldUser), user_snapshot($newUser));
                $successMessage = 'Temporary password saved. The user must change it on next login.';
            }
        }
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        if ($exception->getCode() === '23000') {
            $errorMessages[] = 'Email or phone number is already used by another account.';
        } else {
            $errorMessages[] = 'User changes could not be saved. Please check the database setup.';
        }
    }
}

if (isset($_GET['edit'])) {
    $editingUser = find_user($pdo, (int) $_GET['edit']);
}

$postedUserId = (int) ($_POST['user_id'] ?? 0);
$isEditingForm = $editingUser !== null || (($_POST['action'] ?? '') === 'save_user' && $postedUserId > 0);
$showUserForm = $editingUser !== null || ($errorMessages && ($_POST['action'] ?? '') === 'save_user');
$showUserModal = $showUserForm;
$formValues = $editingUser ?: [
    'user_id' => $postedUserId,
    'phone_number' => $_POST['phone_number'] ?? '',
    'email' => $_POST['email'] ?? '',
    'role' => $_POST['role'] ?? 'receptionist',
    'auth_provider' => 'local',
    'must_change_password' => isset($_POST['must_change_password']) ? 1 : 0,
    'is_active' => isset($_POST['is_active']) ? 1 : 1,
    'client_fname' => $_POST['client_fname'] ?? '',
    'client_lname' => $_POST['client_lname'] ?? '',
    'stylist_display_name' => $_POST['display_name'] ?? '',
    'stylist_level' => $_POST['level'] ?? '',
];
$canEditRole = $isEditingForm && in_array($formValues['role'] ?? '', ['receptionist', 'admin'], true);
$createFormTitle = ($formValues['role'] ?? '') === 'client' ? 'Add Client' : 'Add Staff User';
$createButtonText = ($formValues['role'] ?? '') === 'client' ? 'Create Client' : 'Create Staff User';

$params = [];
$sql = 'SELECT u.user_id, u.phone_number, u.email, u.role, u.auth_provider,
               u.must_change_password, u.is_active, u.created_at, u.updated_at,
               cp.fname AS client_fname, cp.lname AS client_lname,
               sp.display_name AS stylist_display_name, sp.level AS stylist_level
        FROM users u
        LEFT JOIN client_profiles cp ON cp.client_id = u.user_id
        LEFT JOIN stylist_profiles sp ON sp.stylist_id = u.user_id';

if ($roleFilter !== 'all') {
    $sql .= ' WHERE u.role = :role';
    $params['role'] = $roleFilter;
}

$sql .= ' ORDER BY u.created_at DESC, u.user_id DESC';
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$users = $stmt->fetchAll();

$pageTitle = 'Admin Users | GlamBook';
$bodyClass = 'admin-page';
$mainClass = 'admin-app-shell';
$showSiteHeader = false;
$showSiteFooter = false;
$activeAdminPage = 'users';

require_once __DIR__ . '/includes/header.php';
?>

<div class="admin-layout">
    <?php require __DIR__ . '/includes/admin_sidebar.php'; ?>

    <section class="admin-content">
        <header class="admin-topbar">
            <div><h1>GlamBook Admin</h1><p>User Management</p></div>
            <div class="topbar-tools">
                <span class="date-pill"><?= e(date('l, F j, Y')) ?></span>
                <label class="search-pill"><span>Search</span><input id="userSearch" type="search" placeholder="Search users"></label>
            </div>
        </header>

        <?php if ($successMessage !== ''): ?>
            <p class="status-message status-success"><?= e($successMessage) ?></p>
        <?php endif; ?>

        <?php foreach ($errorMessages as $message): ?>
            <p class="status-message status-error"><?= e($message) ?></p>
        <?php endforeach; ?>

        <div id="userFormModal" class="modal-backdrop" <?= $showUserModal ? '' : 'hidden' ?>>
            <article id="userFormCard" class="client-card modal-card admin-user-form-card">
                <div class="section-header-row">
                    <h2 id="userFormTitle"><?= $isEditingForm ? 'Edit User' : e($createFormTitle) ?></h2>
                    <?php if ($isEditingForm): ?>
                        <a class="client-btn outline-btn" href="<?= e(app_url('admin_users.php?role=' . $roleFilter)) ?>">Close</a>
                    <?php else: ?>
                        <button id="cancelUserForm" class="client-btn outline-btn" type="button">Close</button>
                    <?php endif; ?>
                </div>

                <form class="client-form" method="post" action="<?= e(app_url('admin_users.php?role=' . $roleFilter)) ?>">
                    <input type="hidden" name="action" value="save_user">
                    <input type="hidden" name="user_id" value="<?= e((string) ($formValues['user_id'] ?? 0)) ?>">

                    <div class="form-grid">
                        <label>
                            <span>Phone Number</span>
                            <input type="text" name="phone_number" value="<?= e($formValues['phone_number'] ?? '') ?>" required>
                        </label>

                        <label>
                            <span>Email</span>
                            <input type="email" name="email" value="<?= e($formValues['email'] ?? '') ?>" required>
                        </label>

                        <label>
                            <span>Role</span>
                            <?php if ($isEditingForm && !$canEditRole): ?>
                                <input type="text" value="<?= e($formValues['role'] ?? '') ?>" disabled>
                                <input type="hidden" name="role" value="<?= e($formValues['role'] ?? '') ?>">
                            <?php else: ?>
                                <select id="userRoleSelect" name="role" required>
                                    <?php $roleChoices = $isEditingForm ? ['receptionist', 'admin'] : array_merge(['client'], $staffRoles); ?>
                                    <?php foreach ($roleChoices as $role): ?>
                                        <option value="<?= e($role) ?>" <?= ($formValues['role'] ?? '') === $role ? 'selected' : '' ?>><?= e(ucfirst($role)) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            <?php endif; ?>
                        </label>

                        <?php if (!$isEditingForm): ?>
                            <label>
                                <span>Temporary Password</span>
                                <input type="password" name="temporary_password" required>
                            </label>
                        <?php endif; ?>

                        <label class="client-only-field">
                            <span>Client First Name</span>
                            <input type="text" name="client_fname" value="<?= e($formValues['client_fname'] ?? '') ?>">
                        </label>

                        <label class="client-only-field">
                            <span>Client Last Name</span>
                            <input type="text" name="client_lname" value="<?= e($formValues['client_lname'] ?? '') ?>">
                        </label>

                        <label class="stylist-only-field">
                            <span>Stylist Display Name</span>
                            <input type="text" name="display_name" value="<?= e($formValues['stylist_display_name'] ?? '') ?>">
                        </label>

                        <label class="stylist-only-field">
                            <span>Stylist Level</span>
                            <select name="level">
                                <option value="">Select level</option>
                                <?php foreach ($allowedStylistLevels as $level): ?>
                                    <option value="<?= e($level) ?>" <?= ($formValues['stylist_level'] ?? '') === $level ? 'selected' : '' ?>><?= e($level) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>

                        <?php if ($isEditingForm): ?>
                            <label class="checkbox-row">
                                <input type="checkbox" name="must_change_password" value="1" <?= (int) ($formValues['must_change_password'] ?? 0) === 1 ? 'checked' : '' ?>>
                                <span>Must change password</span>
                            </label>

                            <label class="checkbox-row">
                                <input type="checkbox" name="is_active" value="1" <?= (int) ($formValues['is_active'] ?? 1) === 1 ? 'checked' : '' ?>>
                                <span>Active account</span>
                            </label>
                        <?php endif; ?>
                    </div>

                    <button id="saveUserButton" class="client-btn" type="submit"><?= $isEditingForm ? 'Update User' : e($createButtonText) ?></button>
                </form>
            </article>
        </div>

        <article class="client-card admin-table-card">
            <div class="section-header-row">
                <h2>Users</h2>
                <div class="table-actions">
                    <button id="showClientForm" class="client-btn outline-btn" type="button">Add Client</button>
                    <button id="showUserForm" class="client-btn" type="button">Add Staff</button>
                </div>
            </div>

            <div class="filter-pills">
                <?php foreach (array_merge(['all'], $allowedRoles) as $role): ?>
                    <a class="mini-pill <?= $roleFilter === $role ? 'is-active' : '' ?>" href="<?= e(app_url('admin_users.php?role=' . $role)) ?>"><?= e(ucfirst($role)) ?></a>
                <?php endforeach; ?>
            </div>

            <div class="client-table-wrap">
                <table class="client-table admin-table users-admin-table">
                    <thead>
                        <tr>
                            <th>User</th>
                            <th>Role</th>
                            <th>Contact</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!$users): ?>
                            <tr><td colspan="5">No users found for this filter.</td></tr>
                        <?php endif; ?>

                        <?php foreach ($users as $user): ?>
                            <?php $isActive = (int) $user['is_active']; ?>
                            <tr class="user-row">
                                <td>
                                    <strong><?= e(user_display_name($user) === '-' ? 'User #' . $user['user_id'] : user_display_name($user)) ?></strong>
                                    <span class="form-note">ID #<?= e((string) $user['user_id']) ?></span>
                                </td>
                                <td><span class="admin-chip"><?= e($user['role']) ?></span></td>
                                <td>
                                    <strong><?= e($user['email']) ?></strong>
                                    <span class="form-note"><?= e($user['phone_number']) ?></span>
                                </td>
                                <td><span class="status-chip <?= $isActive === 1 ? 'active' : 'inactive' ?>"><?= e(user_status_text($isActive)) ?></span></td>
                                <td>
                                    <div class="table-actions">
                                        <button class="client-btn pale-btn user-accordion-toggle" type="button" data-target="user-details-<?= e((string) $user['user_id']) ?>">Details</button>
                                        <a class="client-btn pale-btn" href="<?= e(app_url('admin_users.php?role=' . $roleFilter . '&edit=' . $user['user_id'])) ?>">Edit</a>

                                        <form method="post" action="<?= e(app_url('admin_users.php?role=' . $roleFilter)) ?>">
                                            <input type="hidden" name="action" value="toggle_status">
                                            <input type="hidden" name="user_id" value="<?= e((string) $user['user_id']) ?>">
                                            <button class="client-btn outline-btn" type="submit" <?= (int) $user['user_id'] === $currentAdminId && $isActive === 1 ? 'disabled' : '' ?>>
                                                <?= $isActive === 1 ? 'Deactivate' : 'Activate' ?>
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                            <tr id="user-details-<?= e((string) $user['user_id']) ?>" class="user-details-row" hidden>
                                <td colspan="5">
                                    <div class="user-accordion-panel">
                                        <section>
                                            <h3>Account Details</h3>
                                            <dl class="detail-grid">
                                                <dt>User ID</dt><dd><?= e((string) $user['user_id']) ?></dd>
                                                <dt>Name</dt><dd><?= e(user_display_name($user)) ?></dd>
                                                <dt>Auth Provider</dt><dd><?= e($user['auth_provider']) ?></dd>
                                                <dt>Password Change</dt><dd><?= (int) $user['must_change_password'] === 1 ? 'Required' : 'Not required' ?></dd>
                                                <dt>Created</dt><dd><?= e(format_user_datetime($user['created_at'])) ?></dd>
                                                <dt>Updated</dt><dd><?= e(format_user_datetime($user['updated_at'])) ?></dd>
                                            </dl>
                                        </section>

                                        <section>
                                            <h3>Password Reset</h3>
                                            <?php if ($user['auth_provider'] === 'google'): ?>
                                                <p class="form-note">Google-only client accounts do not use staff password reset.</p>
                                            <?php else: ?>
                                                <form class="password-reset-form" method="post" action="<?= e(app_url('admin_users.php?role=' . $roleFilter)) ?>">
                                                    <input type="hidden" name="action" value="reset_password">
                                                    <input type="hidden" name="user_id" value="<?= e((string) $user['user_id']) ?>">
                                                    <label>
                                                        <span>New Temporary Password</span>
                                                        <input type="password" name="new_temporary_password" required>
                                                    </label>
                                                    <button class="client-btn" type="submit">Save Reset</button>
                                                </form>
                                            <?php endif; ?>
                                        </section>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </article>
    </section>
</div>

<script>
const userFormModal = document.getElementById('userFormModal');
const showUserForm = document.getElementById('showUserForm');
const showClientForm = document.getElementById('showClientForm');
const cancelUserForm = document.getElementById('cancelUserForm');
const userRoleSelect = document.getElementById('userRoleSelect');
const userFormTitle = document.getElementById('userFormTitle');
const saveUserButton = document.getElementById('saveUserButton');
const isEditingUserForm = <?= $isEditingForm ? 'true' : 'false' ?>;

function updateUserTypeFields() {
    const selectedRole = userRoleSelect ? userRoleSelect.value : '';

    document.querySelectorAll('.client-only-field').forEach(function (field) {
        const isClient = selectedRole === 'client';
        field.hidden = !isClient;
        field.querySelectorAll('input').forEach(function (input) {
            input.required = isClient;
        });
    });

    document.querySelectorAll('.stylist-only-field').forEach(function (field) {
        const isStylist = selectedRole === 'stylist';
        field.hidden = !isStylist;
        field.querySelectorAll('input, select').forEach(function (input) {
            input.required = isStylist;
        });
    });

    if (!isEditingUserForm && userFormTitle && saveUserButton) {
        userFormTitle.textContent = selectedRole === 'client' ? 'Add Client' : 'Add Staff User';
        saveUserButton.textContent = selectedRole === 'client' ? 'Create Client' : 'Create Staff User';
    }
}

function showCreateUserForm(defaultRole) {
    if (!userFormModal) {
        return;
    }

    if (userRoleSelect) {
        userRoleSelect.value = defaultRole;
    }

    userFormModal.hidden = false;
    updateUserTypeFields();
}

if (showUserForm && userFormModal) {
    showUserForm.addEventListener('click', function () {
        showCreateUserForm('receptionist');
    });
}

if (showClientForm && userFormModal) {
    showClientForm.addEventListener('click', function () {
        showCreateUserForm('client');
    });
}

if (cancelUserForm && userFormModal) {
    cancelUserForm.addEventListener('click', function () {
        userFormModal.hidden = true;
    });
}

if (userRoleSelect) {
    userRoleSelect.addEventListener('change', updateUserTypeFields);
    updateUserTypeFields();
}

const userSearch = document.getElementById('userSearch');
if (userSearch) {
    userSearch.addEventListener('input', function () {
        const searchText = userSearch.value.toLowerCase();
        document.querySelectorAll('.user-row').forEach(function (row) {
            row.hidden = !row.textContent.toLowerCase().includes(searchText);
            const detailsRow = row.nextElementSibling;
            if (detailsRow && detailsRow.classList.contains('user-details-row') && row.hidden) {
                detailsRow.hidden = true;
            }
        });
    });
}

document.querySelectorAll('.user-accordion-toggle').forEach(function (button) {
    button.addEventListener('click', function () {
        const detailsRow = document.getElementById(button.dataset.target);
        if (!detailsRow) {
            return;
        }

        const isOpening = detailsRow.hidden;
        document.querySelectorAll('.user-details-row').forEach(function (row) {
            row.hidden = true;
        });
        document.querySelectorAll('.user-accordion-toggle').forEach(function (toggle) {
            toggle.textContent = 'Details';
        });

        detailsRow.hidden = !isOpening;
        button.textContent = isOpening ? 'Close' : 'Details';
    });
});
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
