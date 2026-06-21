<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/client_appointments.php';

require_role('client');
date_default_timezone_set('Asia/Manila');

$pdo = get_db_connection();
$clientId = current_user_id();
$appointments = client_fetch_appointments($pdo, $clientId, 'upcoming');
$restrictedHours = max(0, client_setting_int($pdo, 'client_cancel_reschedule_hours', 48));
$restrictedMessage = client_setting_value(
    $pdo,
    'cancel_reschedule_restricted_message',
    'Since this appointment is less than 48 hours away, this appointment can no longer be cancelled or rescheduled. Please contact us at 09161547585, 11:00 AM–9:00 PM.'
);

$pageTitle = 'Upcoming Appointments | GlamBook';
$bodyClass = 'client-page';
$mainClass = 'client-app-shell';
$showSiteHeader = false;
$showSiteFooter = false;
$activeClientPage = 'upcoming';

require_once __DIR__ . '/includes/header.php';
?>

<div class="client-layout">
    <?php require __DIR__ . '/includes/client_sidebar.php'; ?>

    <section class="client-content">
        <header class="client-topbar">
            <div>
                <h1>Upcoming Appointments</h1>
                <p>View your confirmed and active salon visits.</p>
            </div>
            <a class="client-btn" href="<?= e(app_url('booking.php')) ?>">Book Appointment</a>
        </header>

        <p class="form-note">You may cancel or reschedule online only if your appointment is more than <?= e((string) $restrictedHours) ?> hours away.</p>

        <div class="appointment-card-grid">
            <?php if (!$appointments): ?>
                <article class="client-card">
                    <h2>No upcoming appointments</h2>
                    <p>You do not have any confirmed or active appointments yet.</p>
                </article>
            <?php endif; ?>

            <?php foreach ($appointments as $appointment): ?>
                <?php
                $serviceMinutes = (int) $appointment['total_service_minutes'];
                $totalMinutes = $serviceMinutes + (int) $appointment['buffer_minutes'];
                $canManage = client_can_manage_appointment($appointment, $restrictedHours);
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
                    </dl>

                    <div class="appointment-card-actions">
                        <a class="client-btn pale-btn" href="<?= e(app_url('client_appointment_details.php?id=' . $appointment['appointment_id'])) ?>">View Details</a>
                        <?php if ($canManage): ?>
                            <a class="client-btn outline-btn" href="<?= e(app_url('client_appointment_details.php?id=' . $appointment['appointment_id'] . '&action=cancel')) ?>">Cancel</a>
                            <a class="client-btn outline-btn" href="<?= e(app_url('client_appointment_details.php?id=' . $appointment['appointment_id'] . '&action=reschedule')) ?>">Reschedule</a>
                        <?php elseif ($appointment['status'] === 'Confirmed'): ?>
                            <p class="form-note"><?= e($restrictedMessage) ?></p>
                        <?php endif; ?>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    </section>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
