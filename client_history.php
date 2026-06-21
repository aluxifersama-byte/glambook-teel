<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/client_appointments.php';

require_role('client');
date_default_timezone_set('Asia/Manila');

$pdo = get_db_connection();
$appointments = client_fetch_appointments($pdo, current_user_id(), 'history');

$pageTitle = 'Appointment History | GlamBook';
$bodyClass = 'client-page';
$mainClass = 'client-app-shell';
$showSiteHeader = false;
$showSiteFooter = false;
$activeClientPage = 'history';

require_once __DIR__ . '/includes/header.php';
?>

<div class="client-layout">
    <?php require __DIR__ . '/includes/client_sidebar.php'; ?>

    <section class="client-content">
        <header class="client-topbar">
            <div>
                <h1>Appointment History</h1>
                <p>Review your completed, cancelled, no-show, and past salon visits.</p>
            </div>
            <a class="client-btn outline-btn" href="<?= e(app_url('client_upcoming.php')) ?>">Upcoming</a>
        </header>

        <div class="appointment-card-grid">
            <?php if (!$appointments): ?>
                <article class="client-card">
                    <h2>No appointment history</h2>
                    <p>Your previous appointments will appear here.</p>
                </article>
            <?php endif; ?>

            <?php foreach ($appointments as $appointment): ?>
                <?php
                $serviceMinutes = (int) $appointment['total_service_minutes'];
                $totalMinutes = $serviceMinutes + (int) $appointment['buffer_minutes'];
                ?>
                <article class="client-card client-appointment-card">
                    <div class="appointment-card-head">
                        <span class="appointment-number">Appointment #<?= e((string) $appointment['appointment_id']) ?></span>
                        <span class="status-chip <?= e(strtolower(str_replace('-', '', $appointment['status']))) ?>"><?= e($appointment['status']) ?></span>
                    </div>
                    <h2><?= e($appointment['service_names']) ?></h2>
                    <p><?= e($appointment['stylist_name']) ?> - <?= e($appointment['stylist_level']) ?></p>
                    <dl class="detail-grid">
                        <dt>Date</dt><dd><?= e(client_format_date($appointment['appointment_date'])) ?></dd>
                        <dt>Time</dt><dd><?= e(client_format_time($appointment['start_time']) . ' - ' . client_format_time($appointment['end_time'])) ?></dd>
                        <dt>Duration</dt><dd><?= e((string) $totalMinutes) ?> min</dd>
                        <dt>Promo</dt><dd><?= e($appointment['promo_name'] ?: '-') ?></dd>
                        <?php if ($appointment['status'] === 'Cancelled'): ?>
                            <dt>Reason</dt><dd><?= e($appointment['cancellation_reason'] ?: '-') ?></dd>
                        <?php endif; ?>
                    </dl>
                    <div class="appointment-card-actions">
                        <a class="client-btn pale-btn" href="<?= e(app_url('client_appointment_details.php?id=' . $appointment['appointment_id'])) ?>">View Details</a>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    </section>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
