<?php
require_once __DIR__ . '/includes/header.php';
?>

<section class="welcome-panel">
    <p class="eyebrow">Serom Hair Marilao</p>
    <h1>Welcome to GlamBook</h1>
    <p>
        GlamBook helps clients book salon appointments and manage their visit
        details in one place.
    </p>
    <p class="note">
        Sign in to view your dashboard, appointments, rewards, and account
        details.
    </p>
    <p>
        <a class="client-btn" href="<?= e(app_url('login.php')) ?>">Go to Login</a>
    </p>
</section>

<?php
require_once __DIR__ . '/includes/footer.php';
?>
