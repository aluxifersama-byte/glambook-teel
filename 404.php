<?php
$pageTitle = 'Page Not Available | GlamBook';

require_once __DIR__ . '/includes/header.php';
?>

<section class="welcome-panel">
    <p class="eyebrow">GlamBook</p>
    <h1>Page Not Available</h1>
    <p>The page you are looking for is not available.</p>
    <p>
        <a class="client-btn" href="<?= e(app_url('login.php')) ?>">Back to Login</a>
    </p>
</section>

<?php
require_once __DIR__ . '/includes/footer.php';
?>
