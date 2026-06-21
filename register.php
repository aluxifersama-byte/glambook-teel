<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

date_default_timezone_set('Asia/Manila');

function register_dashboard_for_role(string $role): string
{
    $dashboards = [
        'client' => 'client_dashboard.php',
        'receptionist' => 'receptionist_dashboard.php',
        'admin' => 'admin_dashboard.php',
        'stylist' => '404.php',
    ];

    return $dashboards[$role] ?? 'login.php';
}

function register_form_value(array $values, string $key): string
{
    return (string) ($values[$key] ?? '');
}

function register_account_exists(PDO $pdo, string $email, string $phoneNumber): bool
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*)
         FROM users
         WHERE email = :email OR phone_number = :phone_number'
    );
    $stmt->execute([
        'email' => $email,
        'phone_number' => $phoneNumber,
    ]);

    return (int) $stmt->fetchColumn() > 0;
}

function register_write_audit(PDO $pdo, int $userId, array $newValue): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO audit_logs (user_id, action_type, entity_type, entity_id, old_value, new_value)
         VALUES (:user_id, :action_type, :entity_type, :entity_id, NULL, :new_value)'
    );
    $stmt->execute([
        'user_id' => $userId,
        'action_type' => 'client_register',
        'entity_type' => 'users',
        'entity_id' => $userId,
        'new_value' => json_encode($newValue),
    ]);
}

if (is_logged_in()) {
    header('Location: ' . app_url(register_dashboard_for_role(current_user_role() ?? '')));
    exit;
}

$formValues = [
    'fname' => '',
    'lname' => '',
    'phone_number' => '',
    'email' => '',
    'allergies_text' => '',
    'allergies_consent' => 0,
];
$errorMessages = [];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $formValues = [
        'fname' => trim((string) ($_POST['fname'] ?? '')),
        'lname' => trim((string) ($_POST['lname'] ?? '')),
        'phone_number' => trim((string) ($_POST['phone_number'] ?? '')),
        'email' => trim((string) ($_POST['email'] ?? '')),
        'allergies_text' => trim((string) ($_POST['allergies_text'] ?? '')),
        'allergies_consent' => isset($_POST['allergies_consent']) ? 1 : 0,
    ];
    $password = (string) ($_POST['password'] ?? '');
    $confirmPassword = (string) ($_POST['confirm_password'] ?? '');

    if ($formValues['fname'] === '') {
        $errorMessages[] = 'First name is required.';
    }

    if ($formValues['lname'] === '') {
        $errorMessages[] = 'Last name is required.';
    }

    if ($formValues['email'] === '' || !filter_var($formValues['email'], FILTER_VALIDATE_EMAIL)) {
        $errorMessages[] = 'Please enter a valid email address.';
    }

    if ($formValues['phone_number'] === '' || !preg_match('/^09[0-9]{9}$/', $formValues['phone_number'])) {
        $errorMessages[] = 'Phone number must be 11 digits and start with 09.';
    }

    if ($password === '') {
        $errorMessages[] = 'Password is required.';
    } elseif (strlen($password) < 8) {
        $errorMessages[] = 'Password must be at least 8 characters.';
    }

    if ($confirmPassword === '' || $password !== $confirmPassword) {
        $errorMessages[] = 'Password confirmation must match.';
    }

    if (strlen($formValues['allergies_text']) > 1000) {
        $errorMessages[] = 'Allergy notes must be 1000 characters or fewer.';
    }

    if ((int) $formValues['allergies_consent'] !== 1) {
        $errorMessages[] = 'Consent is required to create a client account.';
    }

    if (!$errorMessages) {
        try {
            $pdo = get_db_connection();

            if (register_account_exists($pdo, $formValues['email'], $formValues['phone_number'])) {
                $errorMessages[] = 'An account with this email or phone number already exists.';
            } else {
                $pdo->beginTransaction();

                $userStmt = $pdo->prepare(
                    'INSERT INTO users
                        (phone_number, email, role, google_id, auth_provider, password_hash, must_change_password, is_active)
                     VALUES
                        (:phone_number, :email, "client", NULL, "local", :password_hash, 0, 1)'
                );
                $userStmt->execute([
                    'phone_number' => $formValues['phone_number'],
                    'email' => $formValues['email'],
                    'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                ]);

                $newUserId = (int) $pdo->lastInsertId();

                $profileStmt = $pdo->prepare(
                    'INSERT INTO client_profiles
                        (client_id, fname, lname, allergies_text, allergies_consent, reward_points_balance, no_show_count)
                     VALUES
                        (:client_id, :fname, :lname, :allergies_text, :allergies_consent, 0, 0)'
                );
                $profileStmt->execute([
                    'client_id' => $newUserId,
                    'fname' => $formValues['fname'],
                    'lname' => $formValues['lname'],
                    'allergies_text' => $formValues['allergies_text'] === '' ? null : $formValues['allergies_text'],
                    'allergies_consent' => $formValues['allergies_consent'],
                ]);

                register_write_audit($pdo, $newUserId, [
                    'user_id' => $newUserId,
                    'phone_number' => $formValues['phone_number'],
                    'email' => $formValues['email'],
                    'role' => 'client',
                    'auth_provider' => 'local',
                    'is_active' => 1,
                    'fname' => $formValues['fname'],
                    'lname' => $formValues['lname'],
                    'allergies_consent' => $formValues['allergies_consent'],
                ]);

                $pdo->commit();

                login_user([
                    'user_id' => $newUserId,
                    'role' => 'client',
                    'email' => $formValues['email'],
                    'phone_number' => $formValues['phone_number'],
                ]);

                header('Location: ' . app_url('client_dashboard.php'));
                exit;
            }
        } catch (Throwable $exception) {
            if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
                $pdo->rollBack();
            }

            if ($exception instanceof PDOException && $exception->getCode() === '23000') {
                $errorMessages[] = 'An account with this email or phone number already exists.';
            } else {
                $errorMessages[] = 'Registration could not be completed. Please try again.';
            }
        }
    }
}

$pageTitle = 'Create Account | GlamBook';
$bodyClass = 'login-page';
$mainClass = 'login-shell';
$showSiteHeader = false;
$showSiteFooter = false;

require_once __DIR__ . '/includes/header.php';
?>

<section class="login-split register-split">
    <div class="login-image-panel" aria-label="Serom Hair Marilao salon">
        <div class="login-image-copy">
            <p>Serom Hair Marilao</p>
            <h1>Create your GlamBook client account.</h1>
        </div>
    </div>

    <div class="login-form-panel register-form-panel">
        <section class="login-card register-card">
            <p class="eyebrow">Client Registration</p>
            <h1>Create an account</h1>
            <p class="note">Register as a client to book appointments and manage your salon visits.</p>

            <?php foreach ($errorMessages as $message): ?>
                <p class="status-message status-error"><?= e($message) ?></p>
            <?php endforeach; ?>

            <form class="login-form register-form" method="post" action="<?= e(app_url('register.php')) ?>">
                <div class="form-grid">
                    <label>
                        First name
                        <input type="text" name="fname" value="<?= e(register_form_value($formValues, 'fname')) ?>" autocomplete="given-name" required>
                    </label>

                    <label>
                        Last name
                        <input type="text" name="lname" value="<?= e(register_form_value($formValues, 'lname')) ?>" autocomplete="family-name" required>
                    </label>

                    <label>
                        Phone number
                        <input type="tel" name="phone_number" value="<?= e(register_form_value($formValues, 'phone_number')) ?>" autocomplete="tel" inputmode="numeric" maxlength="11" pattern="09[0-9]{9}" placeholder="09XXXXXXXXX" required>
                    </label>

                    <label>
                        Email address
                        <input type="email" name="email" value="<?= e(register_form_value($formValues, 'email')) ?>" autocomplete="email" required>
                    </label>
                </div>

                <div class="form-grid">
                    <label>
                        Password
                        <span class="password-field">
                            <input id="registerPassword" type="password" name="password" autocomplete="new-password" required>
                            <button class="password-toggle-btn" type="button" data-password-toggle="registerPassword" aria-label="Show password">
                                Show
                            </button>
                        </span>
                    </label>

                    <label>
                        Confirm password
                        <span class="password-field">
                            <input id="registerConfirmPassword" type="password" name="confirm_password" autocomplete="new-password" required>
                            <button class="password-toggle-btn" type="button" data-password-toggle="registerConfirmPassword" aria-label="Show password">
                                Show
                            </button>
                        </span>
                    </label>
                </div>

                <label>
                    Allergy notes
                    <textarea name="allergies_text" rows="4" maxlength="1000"><?= e(register_form_value($formValues, 'allergies_text')) ?></textarea>
                </label>

                <label class="auth-checkbox">
                    <input type="checkbox" name="allergies_consent" value="1" <?= (int) ($formValues['allergies_consent'] ?? 0) === 1 ? 'checked' : '' ?> required>
                    <span>I consent storing the provided details for salon service reference.</span>
                </label>

                <button class="client-btn" type="submit">Create Account</button>
            </form>

            <p class="auth-switch">
                Already have an account? <a href="<?= e(app_url('login.php')) ?>">Sign in</a>
            </p>
        </section>
    </div>
</section>

<?php
require_once __DIR__ . '/includes/footer.php';
?>
