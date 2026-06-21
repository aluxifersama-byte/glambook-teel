<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

function dashboard_for_role(string $role): string
{
    $dashboards = [
        'client' => 'client_dashboard.php',
        'receptionist' => 'receptionist_dashboard.php',
        'admin' => 'admin_dashboard.php',
        'stylist' => '404.php',
    ];

    return $dashboards[$role] ?? 'login.php';
}

if (is_logged_in()) {
    header('Location: ' . app_url(dashboard_for_role(current_user_role() ?? '')));
    exit;
}

$errorMessage = '';
$loginValue = '';

$googleErrors = [
    'google_config' => 'Google login is not configured yet.',
    'google_cancelled' => 'Google login was cancelled.',
    'google_state' => 'Google login could not be verified. Please try again.',
    'google_token' => 'Google could not verify the login. Check the Google Client ID, Client Secret, and redirect URI.',
    'google_failed' => 'Google login is unavailable right now. Please try again later.',
    'google_client_only' => 'Google login is only available for client accounts.',
    'google_not_allowed' => 'This Google account cannot be used to sign in.',
];

if (isset($_GET['error'], $googleErrors[$_GET['error']])) {
    $errorMessage = $googleErrors[$_GET['error']];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $loginValue = trim($_POST['login'] ?? '');
    $password = $_POST['password'] ?? '';

    if ($loginValue === '' || $password === '') {
        $errorMessage = 'Please enter your email or phone number and password.';
    } else {
        try {
            $pdo = get_db_connection();
            $stmt = $pdo->prepare(
                'SELECT user_id, phone_number, email, role, password_hash, is_active
                 FROM users
                 WHERE email = :email_login OR phone_number = :phone_login
                 LIMIT 1'
            );
            $stmt->execute([
                'email_login' => $loginValue,
                'phone_login' => $loginValue,
            ]);
            $user = $stmt->fetch();

            $hasValidPassword = $user
                && !empty($user['password_hash'])
                && password_verify($password, $user['password_hash']);

            if (!$hasValidPassword || (int) $user['is_active'] !== 1) {
                $errorMessage = 'Invalid login details or inactive account.';
            } else {
                login_user($user);
                header('Location: ' . app_url(dashboard_for_role($user['role'])));
                exit;
            }
        } catch (PDOException $exception) {
            $errorMessage = 'Login is unavailable right now. Please check the local database setup.';
        }
    }
}

$pageTitle = 'Login | GlamBook';
$bodyClass = 'login-page';
$mainClass = 'login-shell';
$showSiteHeader = false;
$showSiteFooter = false;

require_once __DIR__ . '/includes/header.php';
?>

<section class="login-split">
    <div class="login-image-panel" aria-label="Serom Hair Marilao salon">
        <div class="login-image-copy">
            <p>Serom Hair Marilao</p>
            <h1>Book your next salon visit with GlamBook.</h1>
        </div>
    </div>

    <div class="login-form-panel">
        <section class="login-card">
            <p class="eyebrow">Welcome back</p>
            <h1>Sign in to GlamBook</h1>
            <p class="note">Access your salon appointments, rewards, and profile.</p>

            <?php if ($errorMessage !== ''): ?>
                <p class="status-message status-error"><?= e($errorMessage) ?></p>
            <?php endif; ?>

            <form class="login-form" method="post" action="<?= e(app_url('login.php')) ?>">
                <label>
                    Email or phone number
                    <input type="text" name="login" value="<?= e($loginValue) ?>" autocomplete="username" required>
                </label>

                <label>
                    Password
                    <span class="password-field">
                        <input id="loginPassword" type="password" name="password" autocomplete="current-password" required>
                        <button class="password-toggle-btn" type="button" data-password-toggle="loginPassword" aria-label="Show password">
                            Show
                        </button>
                    </span>
                </label>

                <button class="client-btn" type="submit">Login</button>
            </form>

            <div class="login-divider">
                <span>or</span>
            </div>

            <a class="google-login-btn" href="<?= e(app_url('google_login.php')) ?>">
                Continue with Google
            </a>

            <p class="auth-switch">
                New client? <a href="<?= e(app_url('register.php')) ?>">Create an account</a>
            </p>
        </section>
    </div>
</section>

<?php
require_once __DIR__ . '/includes/footer.php';
?>
