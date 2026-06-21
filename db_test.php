<?php
$pageTitle = 'Database Status | GlamBook';

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/db.php';

$isConnected = false;
$settingsCount = null;
$errorMessage = '';

try {
    $pdo = get_db_connection();
    $statement = $pdo->query('SELECT COUNT(*) AS total_settings FROM system_settings');
    $result = $statement->fetch();

    $isConnected = true;
    $settingsCount = (int) $result['total_settings'];
} catch (PDOException $exception) {
    $errorMessage = 'Database connection failed. Please check if MySQL is running, the database was imported, and config/database.php is correct.';
}
?>

<section class="welcome-panel">
    <p class="eyebrow">System Status</p>
    <h1>GlamBook Database Status</h1>

    <?php if ($isConnected): ?>
        <div class="status-message status-success">
            <strong>Success:</strong> Connected to MySQL and found <?= e((string) $settingsCount) ?> system settings.
        </div>
    <?php else: ?>
        <div class="status-message status-error">
            <strong>Error:</strong> <?= e($errorMessage) ?>
        </div>
    <?php endif; ?>

    <p class="note">
        This page only checks the database connection. It does not create tables,
        change data, show passwords, or build login and booking features.
    </p>
</section>

<?php
require_once __DIR__ . '/includes/footer.php';
?>
