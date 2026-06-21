<?php
$activeReceptionistPage = $activeReceptionistPage ?? '';

$receptionistNavItems = [
    'dashboard' => ['number' => '01', 'label' => 'Dashboard', 'url' => 'receptionist_dashboard.php'],
    'appointments' => ['number' => '02', 'label' => 'Appointments', 'url' => 'staff_appointments.php'],
    'booking' => ['number' => '03', 'label' => 'Book Appointment', 'url' => 'staff_manual_booking.php'],
    'clients' => ['number' => '04', 'label' => 'Clients', 'url' => 'receptionist_client_lookup.php'],
    'rewards' => ['number' => '05', 'label' => 'Rewards', 'url' => 'receptionist_rewards.php'],
    'reviews' => ['number' => '06', 'label' => 'Client Reviews', 'url' => 'staff_reviews.php'],
    'logout' => ['number' => '07', 'label' => 'Logout', 'url' => 'logout.php'],
];
?>

<aside class="receptionist-sidebar">
    <a class="frontdesk-logo" href="<?= e(app_url('receptionist_dashboard.php')) ?>">
        <span>Salon Front Desk</span>
        GlamBook
        <strong>FrontDesk</strong>
    </a>

    <nav class="frontdesk-nav" aria-label="Receptionist navigation">
        <?php foreach ($receptionistNavItems as $key => $item): ?>
            <a class="<?= $activeReceptionistPage === $key ? 'is-active' : '' ?>" href="<?= e(app_url($item['url'])) ?>">
                <span><?= e($item['number']) ?></span>
                <?= e($item['label']) ?>
            </a>
        <?php endforeach; ?>
    </nav>
</aside>
