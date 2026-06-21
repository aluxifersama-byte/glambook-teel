<?php
$activeClientPage = $activeClientPage ?? '';

$clientNavItems = [
    'dashboard' => ['label' => 'Dashboard', 'url' => 'client_dashboard.php', 'icon' => 'dashboard'],
    'booking' => ['label' => 'Book Appointment', 'url' => 'booking.php', 'icon' => 'event_available'],
    'upcoming' => ['label' => 'Upcoming', 'url' => 'client_upcoming.php', 'icon' => 'calendar_month'],
    'history' => ['label' => 'History', 'url' => 'client_history.php', 'icon' => 'history'],
    'rewards' => ['label' => 'Rewards', 'url' => 'client_rewards.php', 'icon' => 'redeem'],
    'reviews' => ['label' => 'Reviews', 'url' => 'client_reviews.php', 'icon' => 'rate_review'],
    'profile' => ['label' => 'Profile', 'url' => 'client_profile.php', 'icon' => 'person'],
    'logout' => ['label' => 'Logout', 'url' => 'logout.php', 'icon' => 'logout'],
];
$activeClientLabel = $clientNavItems[$activeClientPage]['label'] ?? 'Client Portal';
?>

<header class="client-mobile-topbar">
    <a class="client-topbar-brand" href="<?= e(app_url('client_dashboard.php')) ?>">
        <strong>GlamBook</strong>
        <span><?= e($activeClientLabel) ?></span>
    </a>
    <button class="client-menu-toggle" type="button" data-client-menu-toggle aria-controls="clientSidebar" aria-expanded="false" aria-label="Open menu">
        <span class="material-symbols-rounded" aria-hidden="true">menu</span>
        <span>Menu</span>
    </button>
</header>

<div class="client-drawer-scrim" data-client-menu-close hidden></div>

<aside id="clientSidebar" class="client-sidebar" aria-label="Client menu">
    <button class="client-drawer-close" type="button" data-client-menu-close aria-label="Close menu">
        <span class="material-symbols-rounded" aria-hidden="true">close</span>
    </button>

    <a class="client-logo" href="<?= e(app_url('client_dashboard.php')) ?>">
        <strong>GlamBook</strong>
        <span>Client Portal</span>
    </a>

    <nav class="client-nav" aria-label="Client navigation">
        <?php foreach ($clientNavItems as $key => $item): ?>
            <a class="<?= $activeClientPage === $key ? 'is-active' : '' ?>" href="<?= e(app_url($item['url'])) ?>">
                <span class="client-nav-icon material-symbols-rounded" aria-hidden="true"><?= e($item['icon']) ?></span>
                <?= e($item['label']) ?>
            </a>
        <?php endforeach; ?>
    </nav>
</aside>
