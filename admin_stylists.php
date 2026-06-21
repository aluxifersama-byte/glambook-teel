<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_role('admin');

const STYLIST_PLACEHOLDER_IMAGE = 'assets/uploads/stylists/stylist-placeholder.svg';
const STYLIST_UPLOAD_DIR = __DIR__ . '/assets/uploads/stylists/';
const STYLIST_UPLOAD_PATH = 'assets/uploads/stylists/';

function stylist_status_text(int $isActive): string
{
    return $isActive === 1 ? 'Active' : 'Inactive';
}

function stylist_image_src(?string $imagePath): string
{
    $path = trim($imagePath ?? '');

    if ($path !== '' && is_file(__DIR__ . '/' . $path)) {
        return app_url($path);
    }

    return app_url(STYLIST_PLACEHOLDER_IMAGE);
}

function stylist_snapshot(array $stylist): array
{
    return [
        'display_name' => $stylist['display_name'] ?? '',
        'profile_image_path' => $stylist['profile_image_path'] ?? null,
        'level' => $stylist['level'] ?? '',
        'email' => $stylist['email'] ?? '',
        'phone_number' => $stylist['phone_number'] ?? '',
        'profile_is_active' => (int) ($stylist['profile_is_active'] ?? 0),
        'user_is_active' => (int) ($stylist['user_is_active'] ?? 0),
    ];
}

function write_stylist_audit(PDO $pdo, string $actionType, int $stylistId, ?array $oldValue, ?array $newValue): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO audit_logs (user_id, action_type, entity_type, entity_id, old_value, new_value)
         VALUES (:user_id, :action_type, :entity_type, :entity_id, :old_value, :new_value)'
    );

    $stmt->execute([
        'user_id' => current_user_id(),
        'action_type' => $actionType,
        'entity_type' => 'stylist_profiles',
        'entity_id' => $stylistId,
        'old_value' => $oldValue === null ? null : json_encode($oldValue),
        'new_value' => $newValue === null ? null : json_encode($newValue),
    ]);
}

function capability_snapshot(array $capabilities): array
{
    return [
        'services' => array_values(array_map(
            fn (array $service): string => $service['service_name'],
            $capabilities
        )),
    ];
}

function find_stylist(PDO $pdo, int $stylistId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT sp.stylist_id, sp.display_name, sp.profile_image_path, sp.level,
                sp.is_active AS profile_is_active,
                u.email, u.phone_number, u.is_active AS user_is_active
         FROM stylist_profiles sp
         INNER JOIN users u ON u.user_id = sp.stylist_id
         WHERE sp.stylist_id = :stylist_id AND u.role = "stylist"
         LIMIT 1'
    );
    $stmt->execute(['stylist_id' => $stylistId]);
    $stylist = $stmt->fetch();

    return $stylist ?: null;
}

function get_stylist_capabilities(PDO $pdo, int $stylistId): array
{
    $stmt = $pdo->prepare(
        'SELECT s.service_id, s.service_name
         FROM stylist_service_capabilities ssc
         INNER JOIN services s ON s.service_id = ssc.service_id
         WHERE ssc.stylist_id = :stylist_id
         ORDER BY s.service_name'
    );
    $stmt->execute(['stylist_id' => $stylistId]);

    return $stmt->fetchAll();
}

function load_capabilities_by_stylist(PDO $pdo): array
{
    $stmt = $pdo->query(
        'SELECT ssc.stylist_id, s.service_id, s.service_name
         FROM stylist_service_capabilities ssc
         INNER JOIN services s ON s.service_id = ssc.service_id
         ORDER BY s.service_name'
    );

    $grouped = [];

    foreach ($stmt->fetchAll() as $row) {
        $grouped[(int) $row['stylist_id']][] = $row;
    }

    return $grouped;
}

function load_active_services(PDO $pdo): array
{
    $stmt = $pdo->query(
        'SELECT service_id, service_name
         FROM services
         WHERE is_active = 1
         ORDER BY service_name'
    );

    return $stmt->fetchAll();
}

function user_value_exists(PDO $pdo, string $field, string $value, int $exceptUserId = 0): bool
{
    $allowedFields = ['email', 'phone_number'];

    if (!in_array($field, $allowedFields, true)) {
        return false;
    }

    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM users WHERE {$field} = :value AND user_id <> :user_id"
    );
    $stmt->execute([
        'value' => $value,
        'user_id' => $exceptUserId,
    ]);

    return (int) $stmt->fetchColumn() > 0;
}

function upload_stylist_image(array $file, array &$errors): ?string
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }

    if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
        $errors[] = 'Stylist image could not be uploaded. Please try another file.';
        return null;
    }

    $extension = strtolower(pathinfo($file['name'] ?? '', PATHINFO_EXTENSION));
    $allowedExtensions = ['jpg', 'jpeg', 'png', 'webp'];

    if (!in_array($extension, $allowedExtensions, true)) {
        $errors[] = 'Stylist image must be a JPG, JPEG, PNG, or WEBP file.';
        return null;
    }

    if (!is_uploaded_file($file['tmp_name']) || getimagesize($file['tmp_name']) === false) {
        $errors[] = 'Stylist image must be a valid image file.';
        return null;
    }

    if (!is_dir(STYLIST_UPLOAD_DIR)) {
        mkdir(STYLIST_UPLOAD_DIR, 0775, true);
    }

    $filename = 'stylist_' . date('YmdHis') . '_' . bin2hex(random_bytes(4)) . '.' . $extension;
    $relativePath = STYLIST_UPLOAD_PATH . $filename;

    if (!move_uploaded_file($file['tmp_name'], __DIR__ . '/' . $relativePath)) {
        $errors[] = 'Stylist image could not be saved.';
        return null;
    }

    return $relativePath;
}

$pdo = get_db_connection();
$successMessage = '';
$errorMessages = [];
$editingStylist = null;
$allowedLevels = ['Junior', 'Senior'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'save_stylist') {
            $stylistId = (int) ($_POST['stylist_id'] ?? 0);
            $displayName = trim($_POST['display_name'] ?? '');
            $level = trim($_POST['level'] ?? '');
            $email = trim($_POST['email'] ?? '');
            $phoneNumber = trim($_POST['phone_number'] ?? '');
            $temporaryPassword = $_POST['temporary_password'] ?? '';

            if ($displayName === '') {
                $errorMessages[] = 'Display name is required.';
            }

            if (!in_array($level, $allowedLevels, true)) {
                $errorMessages[] = 'Level must be Junior or Senior.';
            }

            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $errorMessages[] = 'Email must be valid.';
            }

            if ($phoneNumber === '') {
                $errorMessages[] = 'Phone number is required.';
            }

            if ($stylistId === 0 && trim($temporaryPassword) === '') {
                $errorMessages[] = 'Temporary password is required when creating a stylist.';
            }

            $oldStylist = $stylistId > 0 ? find_stylist($pdo, $stylistId) : null;

            if ($stylistId > 0 && $oldStylist === null) {
                $errorMessages[] = 'Stylist record was not found.';
            }

            if ($email !== '' && user_value_exists($pdo, 'email', $email, $stylistId)) {
                $errorMessages[] = 'Email is already used by another account.';
            }

            if ($phoneNumber !== '' && user_value_exists($pdo, 'phone_number', $phoneNumber, $stylistId)) {
                $errorMessages[] = 'Phone number is already used by another account.';
            }

            $uploadedImagePath = null;

            if (!$errorMessages) {
                $uploadedImagePath = upload_stylist_image($_FILES['profile_image'] ?? [], $errorMessages);
            }

            if (!$errorMessages) {
                $pdo->beginTransaction();

                if ($stylistId > 0) {
                    $imagePath = $uploadedImagePath ?? $oldStylist['profile_image_path'];

                    $stmt = $pdo->prepare(
                        'UPDATE users
                         SET email = :email, phone_number = :phone_number
                         WHERE user_id = :user_id AND role = "stylist"'
                    );
                    $stmt->execute([
                        'email' => $email,
                        'phone_number' => $phoneNumber,
                        'user_id' => $stylistId,
                    ]);

                    $stmt = $pdo->prepare(
                        'UPDATE stylist_profiles
                         SET display_name = :display_name,
                             profile_image_path = :profile_image_path,
                             level = :level
                         WHERE stylist_id = :stylist_id'
                    );
                    $stmt->execute([
                        'display_name' => $displayName,
                        'profile_image_path' => $imagePath,
                        'level' => $level,
                        'stylist_id' => $stylistId,
                    ]);

                    $newStylist = find_stylist($pdo, $stylistId);
                    write_stylist_audit($pdo, 'stylist_update', $stylistId, stylist_snapshot($oldStylist), stylist_snapshot($newStylist));
                    $pdo->commit();
                    $successMessage = 'Stylist updated successfully.';
                } else {
                    $stmt = $pdo->prepare(
                        'INSERT INTO users (phone_number, email, role, auth_provider, password_hash, must_change_password, is_active)
                         VALUES (:phone_number, :email, "stylist", "local", :password_hash, 1, 1)'
                    );
                    $stmt->execute([
                        'phone_number' => $phoneNumber,
                        'email' => $email,
                        'password_hash' => password_hash($temporaryPassword, PASSWORD_DEFAULT),
                    ]);

                    $newStylistId = (int) $pdo->lastInsertId();

                    $stmt = $pdo->prepare(
                        'INSERT INTO stylist_profiles (stylist_id, display_name, profile_image_path, level, is_active)
                         VALUES (:stylist_id, :display_name, :profile_image_path, :level, 1)'
                    );
                    $stmt->execute([
                        'stylist_id' => $newStylistId,
                        'display_name' => $displayName,
                        'profile_image_path' => $uploadedImagePath,
                        'level' => $level,
                    ]);

                    $newStylist = find_stylist($pdo, $newStylistId);
                    write_stylist_audit($pdo, 'stylist_create', $newStylistId, null, stylist_snapshot($newStylist));
                    $pdo->commit();
                    $successMessage = 'Stylist created successfully.';
                }
            }
        }

        if ($action === 'toggle_status') {
            $stylistId = (int) ($_POST['stylist_id'] ?? 0);
            $oldStylist = find_stylist($pdo, $stylistId);

            if ($oldStylist === null) {
                $errorMessages[] = 'Stylist record was not found.';
            } else {
                $newStatus = (int) $oldStylist['profile_is_active'] === 1 ? 0 : 1;

                $pdo->beginTransaction();
                $stmt = $pdo->prepare('UPDATE stylist_profiles SET is_active = :is_active WHERE stylist_id = :stylist_id');
                $stmt->execute([
                    'is_active' => $newStatus,
                    'stylist_id' => $stylistId,
                ]);

                $stmt = $pdo->prepare('UPDATE users SET is_active = :is_active WHERE user_id = :user_id AND role = "stylist"');
                $stmt->execute([
                    'is_active' => $newStatus,
                    'user_id' => $stylistId,
                ]);

                $newStylist = find_stylist($pdo, $stylistId);
                write_stylist_audit($pdo, $newStatus === 1 ? 'stylist_activate' : 'stylist_deactivate', $stylistId, stylist_snapshot($oldStylist), stylist_snapshot($newStylist));
                $pdo->commit();
                $successMessage = $newStatus === 1 ? 'Stylist activated successfully.' : 'Stylist deactivated successfully.';
            }
        }

        if ($action === 'save_capabilities') {
            $stylistId = (int) ($_POST['capability_stylist_id'] ?? 0);
            $selectedServiceIds = $_POST['service_ids'] ?? [];
            $selectedServiceIds = is_array($selectedServiceIds) ? $selectedServiceIds : [];
            $selectedServiceIds = array_values(array_unique(array_filter(array_map('intval', $selectedServiceIds))));
            $stylist = find_stylist($pdo, $stylistId);

            if ($stylist === null) {
                $errorMessages[] = 'Please choose a valid stylist.';
            }

            if ($selectedServiceIds) {
                $placeholders = implode(',', array_fill(0, count($selectedServiceIds), '?'));
                $stmt = $pdo->prepare(
                    "SELECT service_id
                     FROM services
                     WHERE is_active = 1 AND service_id IN ({$placeholders})"
                );
                $stmt->execute($selectedServiceIds);
                $validServiceIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

                if (count($validServiceIds) !== count($selectedServiceIds)) {
                    $errorMessages[] = 'Selected services must be active existing services.';
                }
            }

            if (!$errorMessages) {
                $oldCapabilities = get_stylist_capabilities($pdo, $stylistId);

                $pdo->beginTransaction();
                $stmt = $pdo->prepare('DELETE FROM stylist_service_capabilities WHERE stylist_id = :stylist_id');
                $stmt->execute(['stylist_id' => $stylistId]);

                if ($selectedServiceIds) {
                    $stmt = $pdo->prepare(
                        'INSERT INTO stylist_service_capabilities (stylist_id, service_id)
                         VALUES (:stylist_id, :service_id)'
                    );

                    foreach ($selectedServiceIds as $serviceId) {
                        $stmt->execute([
                            'stylist_id' => $stylistId,
                            'service_id' => $serviceId,
                        ]);
                    }
                }

                $newCapabilities = get_stylist_capabilities($pdo, $stylistId);
                write_stylist_audit(
                    $pdo,
                    'stylist_capabilities_update',
                    $stylistId,
                    capability_snapshot($oldCapabilities),
                    capability_snapshot($newCapabilities)
                );
                $pdo->commit();
                $successMessage = 'Stylist service capabilities saved successfully.';
            }
        }
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        if ($exception->getCode() === '23000') {
            $errorMessages[] = 'Email or phone number is already used by another account.';
        } else {
            $errorMessages[] = 'Stylist changes could not be saved. Please check the database setup.';
        }
    }
}

if (isset($_GET['edit'])) {
    $editingStylist = find_stylist($pdo, (int) $_GET['edit']);
}

$postedStylistId = (int) ($_POST['stylist_id'] ?? 0);
$isEditingForm = $editingStylist !== null || (($_POST['action'] ?? '') === 'save_stylist' && $postedStylistId > 0);
$showStylistForm = $editingStylist !== null || ($errorMessages && ($_POST['action'] ?? '') === 'save_stylist');
$formValues = $editingStylist ?: [
    'stylist_id' => $postedStylistId,
    'display_name' => $_POST['display_name'] ?? '',
    'profile_image_path' => null,
    'level' => $_POST['level'] ?? '',
    'email' => $_POST['email'] ?? '',
    'phone_number' => $_POST['phone_number'] ?? '',
];

$stmt = $pdo->query(
    'SELECT sp.stylist_id, sp.display_name, sp.profile_image_path, sp.level,
            sp.is_active AS profile_is_active,
            u.email, u.phone_number, u.is_active AS user_is_active
     FROM stylist_profiles sp
     INNER JOIN users u ON u.user_id = sp.stylist_id
     WHERE u.role = "stylist"
     ORDER BY sp.display_name'
);
$stylists = $stmt->fetchAll();
$detailStylist = $editingStylist ?: ($stylists[0] ?? null);
$capabilitiesByStylist = load_capabilities_by_stylist($pdo);
$activeServices = load_active_services($pdo);
$selectedCapabilityStylistId = (int) ($_POST['capability_stylist_id'] ?? ($_GET['capability_stylist_id'] ?? ($detailStylist['stylist_id'] ?? 0)));
$selectedCapabilityStylist = $selectedCapabilityStylistId > 0 ? find_stylist($pdo, $selectedCapabilityStylistId) : null;
$showCapabilitiesModal = isset($_GET['capability_stylist_id']) || (($_POST['action'] ?? '') === 'save_capabilities');

if ($selectedCapabilityStylist === null && $stylists) {
    $selectedCapabilityStylistId = (int) $stylists[0]['stylist_id'];
    $selectedCapabilityStylist = $stylists[0];
}

$selectedCapabilityIds = array_map(
    fn (array $service): int => (int) $service['service_id'],
    $capabilitiesByStylist[$selectedCapabilityStylistId] ?? []
);

if (($_POST['action'] ?? '') === 'save_capabilities' && isset($selectedServiceIds)) {
    $selectedCapabilityIds = $selectedServiceIds;
}

$pageTitle = 'Admin Stylists | GlamBook';
$bodyClass = 'admin-page';
$mainClass = 'admin-app-shell';
$showSiteHeader = false;
$showSiteFooter = false;
$activeAdminPage = 'stylists';

require_once __DIR__ . '/includes/header.php';
?>

<div class="admin-layout">
    <?php require __DIR__ . '/includes/admin_sidebar.php'; ?>

    <section class="admin-content">
        <header class="admin-topbar">
            <div><h1>GlamBook Admin</h1><p>Stylists</p></div>
            <div class="topbar-tools">
                <span class="date-pill"><?= e(date('l, F j, Y')) ?></span>
                <label class="search-pill"><span>Search</span><input id="stylistSearch" type="search" placeholder="Search stylists"></label>
            </div>
        </header>

        <?php if ($successMessage !== ''): ?>
            <p class="status-message status-success"><?= e($successMessage) ?></p>
        <?php endif; ?>

        <?php foreach ($errorMessages as $message): ?>
            <p class="status-message status-error"><?= e($message) ?></p>
        <?php endforeach; ?>

        <div id="stylistFormModal" class="modal-backdrop" <?= $showStylistForm ? '' : 'hidden' ?>>
            <article id="stylistFormCard" class="client-card modal-card admin-stylist-form-card">
                <div class="section-header-row">
                    <h2><?= $isEditingForm ? 'Edit Stylist' : 'Add Stylist' ?></h2>
                    <?php if ($isEditingForm): ?>
                        <a class="client-btn outline-btn" href="<?= e(app_url('admin_stylists.php')) ?>">Cancel Edit</a>
                    <?php else: ?>
                        <button id="cancelStylistForm" class="client-btn outline-btn" type="button">Cancel</button>
                    <?php endif; ?>
                </div>

                <form class="client-form" method="post" action="<?= e(app_url('admin_stylists.php')) ?>" enctype="multipart/form-data">
                    <input type="hidden" name="action" value="save_stylist">
                    <input type="hidden" name="stylist_id" value="<?= e((string) ($formValues['stylist_id'] ?? 0)) ?>">

                    <div class="form-grid">
                        <label>
                            <span>Display Name</span>
                            <input type="text" name="display_name" value="<?= e($formValues['display_name'] ?? '') ?>" required>
                        </label>

                        <label>
                            <span>Level</span>
                            <select name="level" required>
                                <option value="">Select level</option>
                                <?php foreach ($allowedLevels as $level): ?>
                                    <option value="<?= e($level) ?>" <?= ($formValues['level'] ?? '') === $level ? 'selected' : '' ?>><?= e($level) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>

                        <label>
                            <span>Email</span>
                            <input type="email" name="email" value="<?= e($formValues['email'] ?? '') ?>" required>
                        </label>

                        <label>
                            <span>Phone Number</span>
                            <input type="text" name="phone_number" value="<?= e($formValues['phone_number'] ?? '') ?>" required>
                        </label>

                        <?php if (!$isEditingForm): ?>
                            <label>
                                <span>Temporary Password</span>
                                <input type="password" name="temporary_password" required>
                            </label>
                        <?php endif; ?>

                        <label>
                            <span>Profile Image</span>
                            <input type="file" name="profile_image" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp">
                        </label>
                    </div>

                    <?php if (!empty($formValues['profile_image_path'])): ?>
                        <p class="form-note">Current image: <?= e($formValues['profile_image_path']) ?></p>
                    <?php endif; ?>

                    <button class="client-btn" type="submit"><?= $isEditingForm ? 'Update Stylist' : 'Create Stylist' ?></button>
                </form>
            </article>
        </div>

        <div class="stylist-admin-grid">
            <div class="stylist-list">
                <?php if (!$stylists): ?>
                    <article class="client-card stylist-admin-card">
                        <h2>No stylists found</h2>
                        <p>Add the first stylist account using the button on the detail card.</p>
                    </article>
                <?php endif; ?>

                <?php foreach ($stylists as $index => $stylist): ?>
                    <?php
                        $isActive = (int) $stylist['profile_is_active'];
                        $isSelected = $detailStylist && (int) $detailStylist['stylist_id'] === (int) $stylist['stylist_id'];
                        $stylistCapabilities = $capabilitiesByStylist[(int) $stylist['stylist_id']] ?? [];
                    ?>
                    <article class="client-card stylist-admin-card stylist-row <?= $isSelected || (!$detailStylist && $index === 0) ? 'is-selected' : '' ?>">
                        <span class="status-chip <?= $isActive === 1 ? 'active' : 'inactive' ?>"><?= e(stylist_status_text($isActive)) ?></span>
                        <div class="stylist-card-main">
                            <img class="stylist-thumb" src="<?= e(stylist_image_src($stylist['profile_image_path'])) ?>" alt="<?= e($stylist['display_name']) ?>">
                            <div>
                                <h2><?= e($stylist['display_name']) ?></h2>
                                <p><?= e($stylist['level']) ?> level</p>
                                <p><strong>Email:</strong> <?= e($stylist['email']) ?></p>
                                <p><strong>Phone:</strong> <?= e($stylist['phone_number']) ?></p>
                            </div>
                        </div>
                        <div class="capability-chip-list">
                            <?php if ($stylistCapabilities): ?>
                                <?php foreach ($stylistCapabilities as $service): ?>
                                    <span class="admin-chip"><?= e($service['service_name']) ?></span>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <span class="form-note">No services assigned</span>
                            <?php endif; ?>
                        </div>
                        <div class="appointment-actions">
                            <a class="client-btn pale-btn" href="<?= e(app_url('admin_stylists.php?edit=' . $stylist['stylist_id'])) ?>">Edit</a>
                            <a class="client-btn pale-btn" href="<?= e(app_url('admin_stylists.php?capability_stylist_id=' . $stylist['stylist_id'] . '#capabilities')) ?>">Services</a>
                            <form method="post" action="<?= e(app_url('admin_stylists.php')) ?>">
                                <input type="hidden" name="action" value="toggle_status">
                                <input type="hidden" name="stylist_id" value="<?= e((string) $stylist['stylist_id']) ?>">
                                <button class="client-btn outline-btn" type="submit"><?= $isActive === 1 ? 'Deactivate' : 'Activate' ?></button>
                            </form>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>

            <aside class="client-card stylist-detail-card">
                <div class="section-header-row">
                    <h2>Stylist Detail</h2>
                    <button id="showStylistForm" class="client-btn" type="button">Add Stylist</button>
                </div>

                <?php if ($detailStylist): ?>
                    <?php $detailActive = (int) $detailStylist['profile_is_active']; ?>
                    <?php $detailCapabilities = $capabilitiesByStylist[(int) $detailStylist['stylist_id']] ?? []; ?>
                    <img class="stylist-detail-image" src="<?= e(stylist_image_src($detailStylist['profile_image_path'])) ?>" alt="<?= e($detailStylist['display_name']) ?>">
                    <dl class="detail-grid">
                        <dt>Name</dt><dd><?= e($detailStylist['display_name']) ?></dd>
                        <dt>Level</dt><dd><?= e($detailStylist['level']) ?></dd>
                        <dt>Email</dt><dd><?= e($detailStylist['email']) ?></dd>
                        <dt>Phone</dt><dd><?= e($detailStylist['phone_number']) ?></dd>
                        <dt>Status</dt><dd><span class="status-chip <?= $detailActive === 1 ? 'active' : 'inactive' ?>"><?= e(stylist_status_text($detailActive)) ?></span></dd>
                        <dt>Services</dt>
                        <dd>
                            <div class="capability-chip-list">
                                <?php if ($detailCapabilities): ?>
                                    <?php foreach ($detailCapabilities as $service): ?>
                                        <span class="admin-chip"><?= e($service['service_name']) ?></span>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <span class="form-note">No services assigned</span>
                                <?php endif; ?>
                            </div>
                        </dd>
                    </dl>
                <?php else: ?>
                    <p>No stylist selected.</p>
                <?php endif; ?>
            </aside>
        </div>

        <div id="capabilitiesModal" class="modal-backdrop" <?= $showCapabilitiesModal ? '' : 'hidden' ?>>
            <article id="capabilities" class="client-card modal-card admin-capability-card">
                <div class="section-header-row">
                    <h2>Service Capabilities</h2>
                    <button id="closeCapabilities" class="client-btn outline-btn" type="button">Close</button>
                </div>

                <?php if (!$stylists): ?>
                    <p>Add a stylist before assigning service capabilities.</p>
                <?php elseif (!$activeServices): ?>
                    <p>No active services are available to assign.</p>
                <?php else: ?>
                    <form class="client-form" method="post" action="<?= e(app_url('admin_stylists.php#capabilities')) ?>">
                        <input type="hidden" name="action" value="save_capabilities">

                        <label>
                            <span>Stylist</span>
                            <select id="capabilityStylistSelect" name="capability_stylist_id" required>
                                <?php foreach ($stylists as $stylist): ?>
                                    <option value="<?= e((string) $stylist['stylist_id']) ?>" <?= (int) $stylist['stylist_id'] === $selectedCapabilityStylistId ? 'selected' : '' ?>>
                                        <?= e($stylist['display_name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </label>

                        <div class="capability-checkbox-grid">
                            <?php foreach ($activeServices as $service): ?>
                                <?php $serviceId = (int) $service['service_id']; ?>
                                <label class="capability-checkbox">
                                    <input type="checkbox" name="service_ids[]" value="<?= e((string) $serviceId) ?>" <?= in_array($serviceId, $selectedCapabilityIds, true) ? 'checked' : '' ?>>
                                    <span><?= e($service['service_name']) ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>

                        <button class="client-btn" type="submit">Save Capabilities</button>
                    </form>
                <?php endif; ?>
            </article>
        </div>
    </section>
</div>

<script>
const stylistFormModal = document.getElementById('stylistFormModal');
const stylistFormCard = document.getElementById('stylistFormCard');
const showStylistForm = document.getElementById('showStylistForm');
const cancelStylistForm = document.getElementById('cancelStylistForm');

if (showStylistForm && stylistFormModal) {
    showStylistForm.addEventListener('click', function () {
        stylistFormModal.hidden = false;
    });
}

if (cancelStylistForm && stylistFormModal) {
    cancelStylistForm.addEventListener('click', function () {
        stylistFormModal.hidden = true;
    });
}

if (stylistFormModal && cancelStylistForm) {
    stylistFormModal.addEventListener('click', function (event) {
        if (event.target === stylistFormModal) {
            stylistFormModal.hidden = true;
        }
    });
}

const stylistSearch = document.getElementById('stylistSearch');
if (stylistSearch) {
    stylistSearch.addEventListener('input', function () {
        const searchText = stylistSearch.value.toLowerCase();
        document.querySelectorAll('.stylist-row').forEach(function (row) {
            row.hidden = !row.textContent.toLowerCase().includes(searchText);
        });
    });
}

const capabilityStylistSelect = document.getElementById('capabilityStylistSelect');
if (capabilityStylistSelect) {
    capabilityStylistSelect.addEventListener('change', function () {
        window.location.href = '<?= e(app_url('admin_stylists.php')) ?>?capability_stylist_id=' + encodeURIComponent(capabilityStylistSelect.value) + '#capabilities';
    });
}

const capabilitiesModal = document.getElementById('capabilitiesModal');
const closeCapabilities = document.getElementById('closeCapabilities');
if (capabilitiesModal && closeCapabilities) {
    closeCapabilities.addEventListener('click', function () {
        capabilitiesModal.hidden = true;
    });
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
