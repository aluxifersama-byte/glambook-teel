<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_role(['admin', 'receptionist']);
date_default_timezone_set('Asia/Manila');

function receptionist_dashboard_setting_int(PDO $pdo, string $key, int $fallback, int $minimum = 0): int
{
    $stmt = $pdo->prepare('SELECT setting_value FROM system_settings WHERE setting_key = :setting_key LIMIT 1');
    $stmt->execute(['setting_key' => $key]);
    $value = $stmt->fetchColumn();

    if (!is_numeric($value)) {
        return max($minimum, $fallback);
    }

    return max($minimum, (int) $value);
}

function receptionist_dashboard_setting_bool(PDO $pdo, string $key, bool $fallback): bool
{
    $stmt = $pdo->prepare('SELECT setting_value FROM system_settings WHERE setting_key = :setting_key LIMIT 1');
    $stmt->execute(['setting_key' => $key]);
    $value = $stmt->fetchColumn();

    if ($value === false || $value === null || $value === '') {
        return $fallback;
    }

    return (int) $value === 1;
}

function receptionist_status_class(string $status): string
{
    return strtolower(preg_replace('/[^a-z0-9]+/i', '', $status));
}

function receptionist_format_time(?string $time): string
{
    return $time ? date('g:i A', strtotime($time)) : '-';
}

function receptionist_late_state(array $appointment, DateTimeImmutable $now, int $graceMinutes): string
{
    if (($appointment['status'] ?? '') !== 'Confirmed') {
        return '';
    }

    $scheduledStart = DateTimeImmutable::createFromFormat(
        'Y-m-d H:i:s',
        $appointment['appointment_date'] . ' ' . $appointment['start_time'],
        new DateTimeZone('Asia/Manila')
    );

    if (!$scheduledStart) {
        return '';
    }

    if ($now >= $scheduledStart->modify('+' . $graceMinutes . ' minutes')) {
        return 'grace';
    }

    if ($now > $scheduledStart) {
        return 'late';
    }

    return '';
}

$pdo = get_db_connection();
$now = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
$today = $now->format('Y-m-d');
$selectedDate = trim((string) ($_GET['date'] ?? $today));

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $selectedDate)) {
    $selectedDate = $today;
}

$selectedDateObject = DateTimeImmutable::createFromFormat('Y-m-d', $selectedDate, new DateTimeZone('Asia/Manila'));
if (!$selectedDateObject || $selectedDateObject->format('Y-m-d') !== $selectedDate) {
    $selectedDate = $today;
    $selectedDateObject = DateTimeImmutable::createFromFormat('Y-m-d', $selectedDate, new DateTimeZone('Asia/Manila'));
}

$graceMinutes = receptionist_dashboard_setting_int($pdo, 'auto_no_show_grace_minutes', 15, 1);
$autoNoShowEnabled = receptionist_dashboard_setting_bool($pdo, 'auto_no_show_enabled', true);

$summaryStmt = $pdo->prepare(
    "SELECT
        COUNT(*) AS total_count,
        SUM(CASE WHEN status = 'Confirmed' THEN 1 ELSE 0 END) AS confirmed_count,
        SUM(CASE WHEN status IN ('Checked-In', 'Checked-Out') THEN 1 ELSE 0 END) AS active_count,
        SUM(CASE WHEN status = 'Completed' THEN 1 ELSE 0 END) AS completed_count,
        SUM(CASE WHEN status = 'Cancelled' THEN 1 ELSE 0 END) AS cancelled_count,
        SUM(CASE WHEN status = 'No-Show' THEN 1 ELSE 0 END) AS no_show_count
     FROM appointments
     WHERE appointment_date = :appointment_date"
);
$summaryStmt->execute(['appointment_date' => $selectedDate]);
$summary = $summaryStmt->fetch() ?: [];

$scheduleStmt = $pdo->prepare(
    "SELECT
        a.appointment_id,
        a.client_id,
        a.stylist_id,
        a.appointment_date,
        a.start_time,
        a.end_time,
        a.status,
        cp.fname,
        cp.lname,
        sp.display_name AS stylist_name,
        COALESCE(svc.service_names, '-') AS service_names
     FROM appointments a
     INNER JOIN client_profiles cp ON cp.client_id = a.client_id
     INNER JOIN stylist_profiles sp ON sp.stylist_id = a.stylist_id
     LEFT JOIN (
        SELECT
            aps.appointment_id,
            GROUP_CONCAT(s.service_name ORDER BY s.service_name SEPARATOR ', ') AS service_names
        FROM appointment_services aps
        INNER JOIN services s ON s.service_id = aps.service_id
        GROUP BY aps.appointment_id
     ) svc ON svc.appointment_id = a.appointment_id
     WHERE a.appointment_date = :appointment_date
     ORDER BY a.start_time ASC, a.appointment_id ASC"
);
$scheduleStmt->execute(['appointment_date' => $selectedDate]);
$appointments = $scheduleStmt->fetchAll();

$lateCount = 0;
$graceCount = 0;
foreach ($appointments as $appointment) {
    $lateState = receptionist_late_state($appointment, $now, $graceMinutes);
    if ($lateState === 'grace') {
        $graceCount++;
        $lateCount++;
    } elseif ($lateState === 'late') {
        $lateCount++;
    }
}

$totalCount = (int) ($summary['total_count'] ?? 0);
$confirmedCount = (int) ($summary['confirmed_count'] ?? 0);
$activeCount = (int) ($summary['active_count'] ?? 0);
$completedCount = (int) ($summary['completed_count'] ?? 0);
$cancelledCount = (int) ($summary['cancelled_count'] ?? 0);
$noShowCount = (int) ($summary['no_show_count'] ?? 0);
$selectedDateLabel = $selectedDateObject ? $selectedDateObject->format('M d, Y') : date('M d, Y');
$isAdmin = current_user_role() === 'admin';

$pageTitle = ($isAdmin ? 'Admin' : 'Receptionist') . ' Dashboard | GlamBook';
$bodyClass = $isAdmin ? 'admin-page' : 'receptionist-page';
$mainClass = $isAdmin ? 'admin-app-shell' : 'receptionist-app-shell';
$showSiteHeader = false;
$showSiteFooter = false;
$activeAdminPage = 'dashboard';
$activeReceptionistPage = 'dashboard';

require_once __DIR__ . '/includes/header.php';
?>

<div class="<?= e($isAdmin ? 'admin-layout' : 'receptionist-layout') ?>">
    <?php require __DIR__ . ($isAdmin ? '/includes/admin_sidebar.php' : '/includes/receptionist_sidebar.php'); ?>

    <section class="<?= e($isAdmin ? 'admin-content' : 'receptionist-content') ?>">
        <header class="<?= e($isAdmin ? 'admin-topbar' : 'frontdesk-topbar') ?>">
            <div>
                <h1>Receptionist Dashboard</h1>
                <p>Monitor front desk activity and appointment flow.</p>
            </div>
            <div class="topbar-tools">
                <form class="dashboard-date-form" method="get" action="<?= e(app_url('receptionist_dashboard.php')) ?>">
                    <label>
                        <span>Date</span>
                        <input type="date" name="date" value="<?= e($selectedDate) ?>" onchange="this.form.submit()">
                    </label>
                </form>
                <span class="date-pill"><?= e($selectedDateLabel) ?></span>
            </div>
        </header>

        <div class="dashboard-action-grid">
            <a class="client-card dashboard-action-card" href="<?= e(app_url('staff_appointments.php?quick=all&date=' . urlencode($selectedDate))) ?>">
                <strong>Manage Appointments</strong>
                <span>Open appointment management</span>
            </a>
            <a class="client-card dashboard-action-card" href="<?= e(app_url('staff_manual_booking.php')) ?>">
                <strong>Book Appointment</strong>
                <span>Create a manual booking</span>
            </a>
            <a class="client-card dashboard-action-card" href="<?= e(app_url('receptionist_client_lookup.php')) ?>">
                <strong>Client Lookup</strong>
                <span>Find client records</span>
            </a>
            <a class="client-card dashboard-action-card" href="<?= e(app_url('receptionist_rewards.php')) ?>">
                <strong>Rewards</strong>
                <span>Review and redeem points</span>
            </a>
        </div>

        <div class="frontdesk-stat-grid dashboard-stat-grid">
            <article class="client-card frontdesk-stat">
                <p>Total Appointments</p>
                <strong><?= e((string) $totalCount) ?></strong>
            </article>
            <article class="client-card frontdesk-stat">
                <p>Confirmed</p>
                <strong><?= e((string) $confirmedCount) ?></strong>
            </article>
            <article class="client-card frontdesk-stat">
                <p>Checked-In / Active</p>
                <strong><?= e((string) $activeCount) ?></strong>
            </article>
            <article class="client-card frontdesk-stat">
                <p>Completed</p>
                <strong><?= e((string) $completedCount) ?></strong>
            </article>
            <article class="client-card frontdesk-stat">
                <p>Cancelled</p>
                <strong><?= e((string) $cancelledCount) ?></strong>
            </article>
            <article class="client-card frontdesk-stat">
                <p>No-Show</p>
                <strong><?= e((string) $noShowCount) ?></strong>
            </article>
            <article class="client-card frontdesk-stat dashboard-late-stat">
                <p>Late / Grace</p>
                <strong><?= e((string) $lateCount) ?></strong>
                <span><?= e((string) $graceCount) ?> past grace</span>
            </article>
        </div>

        <div class="frontdesk-main-grid">
            <article class="client-card dashboard-schedule-card">
                <div class="section-header-row">
                    <div>
                        <h2>Schedule</h2>
                        <p class="form-note"><?= e($selectedDateLabel) ?> appointments sorted by start time.</p>
                    </div>
                    <a class="client-btn outline-btn" href="<?= e(app_url('staff_appointments.php?quick=all&date=' . urlencode($selectedDate))) ?>">Manage All</a>
                </div>

                <div class="client-table-wrap">
                    <table class="client-table dashboard-schedule-table">
                        <thead>
                            <tr>
                                <th>Time</th>
                                <th>Client</th>
                                <th>Services</th>
                                <th>Stylist</th>
                                <th>Status</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!$appointments): ?>
                                <tr>
                                    <td colspan="6">No appointments scheduled for today.</td>
                                </tr>
                            <?php endif; ?>

                            <?php foreach ($appointments as $appointment): ?>
                                <?php
                                $clientName = trim($appointment['fname'] . ' ' . $appointment['lname']);
                                $lateState = receptionist_late_state($appointment, $now, $graceMinutes);
                                $manageUrl = app_url('staff_appointments.php?quick=all&date=' . urlencode($appointment['appointment_date']));
                                ?>
                                <tr>
                                    <td><?= e(receptionist_format_time($appointment['start_time']) . ' - ' . receptionist_format_time($appointment['end_time'])) ?></td>
                                    <td>
                                        <strong><?= e($clientName) ?></strong>
                                        <span class="form-note">#<?= e((string) $appointment['appointment_id']) ?></span>
                                    </td>
                                    <td><?= e($appointment['service_names']) ?></td>
                                    <td><?= e($appointment['stylist_name']) ?></td>
                                    <td>
                                        <span class="status-chip <?= e(receptionist_status_class($appointment['status'])) ?>"><?= e($appointment['status']) ?></span>
                                        <?php if ($lateState === 'late'): ?>
                                            <span class="status-chip late">Late</span>
                                        <?php elseif ($lateState === 'grace'): ?>
                                            <span class="status-chip gracepassed"><?= e($autoNoShowEnabled ? 'Auto No-Show Eligible' : 'Grace Period Passed') ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <a class="client-btn pale-btn" href="<?= e($manageUrl) ?>">Manage</a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </article>

            <aside class="client-card snapshot-card">
                <div class="section-header-row">
                    <h2>Daily Summary</h2>
                </div>
                <div class="snapshot-note">
                    <strong>Confirmed Remaining</strong>
                    <p>You have <?= e((string) $confirmedCount) ?> confirmed appointment<?= $confirmedCount === 1 ? '' : 's' ?> remaining for this date.</p>
                </div>
                <div class="snapshot-note">
                    <strong>Checked In / Active</strong>
                    <p><?= e((string) $activeCount) ?> appointment<?= $activeCount === 1 ? ' is' : 's are' ?> currently checked in or checked out.</p>
                </div>
                <div class="snapshot-note">
                    <strong>Late Monitoring</strong>
                    <p><?= e((string) $lateCount) ?> appointment<?= $lateCount === 1 ? ' is' : 's are' ?> late or past the grace period.</p>
                </div>
                <div class="snapshot-note">
                    <strong>Manual Booking</strong>
                    <p>
                        <?php if ($appointments): ?>
                            Use appointment management for status updates, or create a new staff booking.
                        <?php else: ?>
                            No appointments scheduled for today.
                        <?php endif; ?>
                    </p>
                    <a class="client-btn" href="<?= e(app_url('staff_manual_booking.php')) ?>">Book Appointment</a>
                </div>
            </aside>
        </div>
    </section>
</div>

<?php
require_once __DIR__ . '/includes/footer.php';
?>
