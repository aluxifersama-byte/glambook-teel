<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_role('client');

function google_setup_needs_phone(?string $phoneNumber): bool
{
    $phoneNumber = trim($phoneNumber ?? '');

    return (bool) preg_match('/^(g_[0-9]+|gclient[0-9]+|g[a-f0-9]{14})$/i', $phoneNumber);
}

function google_setup_normalize_phone(string $phoneNumber): string
{
    return preg_replace('/[\s\-()]/', '', trim($phoneNumber));
}

$pdo = get_db_connection();
$userId = current_user_id();
$errorMessage = '';

$stmt = $pdo->prepare(
    'SELECT user_id, phone_number, email, role, auth_provider, is_active
     FROM users
     WHERE user_id = :user_id
     LIMIT 1'
);
$stmt->execute(['user_id' => $userId]);
$user = $stmt->fetch();

if (!$user || $user['role'] !== 'client' || (int) $user['is_active'] !== 1) {
    header('Location: /glambook/login.php');
    exit;
}

if (!google_setup_needs_phone($user['phone_number'] ?? '')) {
    header('Location: /glambook/client_dashboard.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $phoneNumber = google_setup_normalize_phone($_POST['phone_number'] ?? '');

    if ($phoneNumber === '') {
        $errorMessage = 'Please enter your phone number.';
    } elseif (!preg_match('/^\+?[0-9]{7,14}$/', $phoneNumber)) {
        $errorMessage = 'Please enter a valid phone number using digits, with an optional + country code.';
    } else {
        $stmt = $pdo->prepare(
            'SELECT COUNT(*)
             FROM users
             WHERE phone_number = :phone_number
               AND user_id <> :user_id'
        );
        $stmt->execute([
            'phone_number' => $phoneNumber,
            'user_id' => $userId,
        ]);

        if ((int) $stmt->fetchColumn() > 0) {
            $errorMessage = 'That phone number is already used by another account.';
        } else {
            $stmt = $pdo->prepare(
                'UPDATE users
                 SET phone_number = :phone_number
                 WHERE user_id = :user_id'
            );
            $stmt->execute([
                'phone_number' => $phoneNumber,
                'user_id' => $userId,
            ]);

            $_SESSION['phone_number'] = $phoneNumber;
            header('Location: /glambook/client_dashboard.php');
            exit;
        }
    }
}

$pageTitle = 'Complete Google Signup | GlamBook';
$bodyClass = 'client-page';
$mainClass = 'page-shell';
$showSiteHeader = false;
$showSiteFooter = false;

require_once __DIR__ . '/includes/header.php';
?>

<div class="modal-backdrop google-phone-backdrop">
    <article class="client-card modal-card google-phone-card">
        <p class="client-kicker">Google Signup</p>
        <h1>Complete your profile</h1>
        <p class="client-subtitle">Please add your phone number so the salon can contact you about appointments.</p>

        <?php if ($errorMessage !== ''): ?>
            <div class="status-message status-error"><?= e($errorMessage) ?></div>
        <?php endif; ?>

        <form class="client-form" method="post" action="<?= e(app_url('google_phone_setup.php')) ?>">
            <label>
                <span>Phone Number</span>
                <input type="tel" name="phone_number" value="<?= e($_POST['phone_number'] ?? '') ?>" placeholder="09171234567" required autofocus>
            </label>

            <button class="client-btn" type="submit">Save Phone Number</button>
        </form>
    </article>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
