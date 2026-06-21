<?php
$activeAdminPage = $activeAdminPage ?? '';

$adminNavItems = [
    'dashboard' => ['label' => 'Dashboard', 'url' => 'admin_dashboard.php'],
    'appointments' => ['label' => 'Appointments', 'url' => 'staff_appointments.php'],
    'users' => ['label' => 'Users & Roles', 'url' => 'admin_users.php'],
    'stylists' => ['label' => 'Stylists', 'url' => 'admin_stylists.php'],
    'stylist_hours' => ['label' => 'Stylist Hours', 'url' => 'admin_stylist_hours.php'],
    'services' => ['label' => 'Services', 'url' => 'admin_services.php'],
    'schedule' => ['label' => 'Schedule Rules', 'url' => 'admin_schedule_rules.php'],
    'promos' => ['label' => 'Promo Tags', 'url' => 'admin_promos.php'],
    'reviews' => ['label' => 'Reviews', 'url' => 'staff_reviews.php'],
    'rewards' => ['label' => 'Rewards Rules', 'url' => 'admin_rewards_rules.php'],
    'sms' => ['label' => 'SMS Settings', 'url' => 'admin_sms_settings.php'],
    'reports' => ['label' => 'Reports', 'url' => 'admin_reports.php'],
    'audit' => ['label' => 'Audit Log', 'url' => 'admin_audits.php'],
    'logout' => ['label' => 'Logout', 'url' => 'logout.php'],
];
?>

<aside class="admin-sidebar">
    <a class="admin-logo" href="<?= e(app_url('admin_dashboard.php')) ?>">
        <strong>GlamBook Admin</strong>
        <span>Salon operations</span>
    </a>

    <nav class="admin-nav" aria-label="Admin navigation">
        <?php foreach ($adminNavItems as $key => $item): ?>
            <a class="<?= $activeAdminPage === $key ? 'is-active' : '' ?>" href="<?= e(app_url($item['url'])) ?>">
                <?= e($item['label']) ?>
            </a>
        <?php endforeach; ?>
    </nav>
</aside>
