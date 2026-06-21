<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_role('admin');
date_default_timezone_set('Asia/Manila');

function admin_dashboard_clean_date(string $date, string $fallback): string
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return $fallback;
    }

    $dateObject = DateTimeImmutable::createFromFormat('Y-m-d', $date, new DateTimeZone('Asia/Manila'));
    return $dateObject && $dateObject->format('Y-m-d') === $date ? $date : $fallback;
}

function admin_dashboard_status_class(string $status): string
{
    return strtolower(preg_replace('/[^a-z0-9]+/i', '', $status));
}

function admin_dashboard_format_date(?string $date): string
{
    return $date ? date('M j, Y', strtotime($date)) : '-';
}

function admin_dashboard_format_time(?string $time): string
{
    return $time ? date('g:i A', strtotime($time)) : '-';
}

function admin_dashboard_format_datetime(?string $dateTime): string
{
    return $dateTime ? date('M j, Y g:i A', strtotime($dateTime)) : '-';
}

function admin_dashboard_actor_name(array $row): string
{
    $clientName = trim((string) ($row['client_fname'] ?? '') . ' ' . (string) ($row['client_lname'] ?? ''));
    if ($clientName !== '') {
        return $clientName;
    }

    $stylistName = trim((string) ($row['stylist_display_name'] ?? ''));
    if ($stylistName !== '') {
        return $stylistName;
    }

    $email = trim((string) ($row['email'] ?? ''));
    if ($email !== '') {
        return $email;
    }

    $phone = trim((string) ($row['phone_number'] ?? ''));
    if ($phone !== '') {
        return $phone;
    }

    return 'User #' . (int) ($row['user_id'] ?? 0);
}

$pdo = get_db_connection();
$now = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
$today = $now->format('Y-m-d');
$currentTime = $now->format('H:i:s');
$selectedDate = admin_dashboard_clean_date(trim((string) ($_GET['date'] ?? $today)), $today);
$selectedDateLabel = admin_dashboard_format_date($selectedDate);
$validStatuses = ['Confirmed', 'Cancelled', 'Checked-In', 'Checked-Out', 'Completed', 'No-Show'];

$dateSummaryStmt = $pdo->prepare(
    "SELECT
        COUNT(*) AS appointments_count,
        SUM(CASE WHEN status = 'Completed' THEN 1 ELSE 0 END) AS completed_count,
        SUM(CASE WHEN status = 'Cancelled' THEN 1 ELSE 0 END) AS cancelled_count,
        SUM(CASE WHEN status = 'No-Show' THEN 1 ELSE 0 END) AS no_show_count
     FROM appointments
     WHERE appointment_date = :appointment_date"
);
$dateSummaryStmt->execute(['appointment_date' => $selectedDate]);
$dateSummary = $dateSummaryStmt->fetch() ?: [];

$upcomingCountStmt = $pdo->prepare(
    "SELECT COUNT(*)
     FROM appointments
     WHERE status = 'Confirmed'
       AND (
            appointment_date > :future_date
            OR (appointment_date = :current_date AND start_time >= :current_time)
       )"
);
$upcomingCountStmt->execute([
    'future_date' => $today,
    'current_date' => $today,
    'current_time' => $currentTime,
]);
$upcomingCount = (int) $upcomingCountStmt->fetchColumn();

$activeClients = (int) $pdo->query(
    "SELECT COUNT(*)
     FROM users
     WHERE role = 'client' AND is_active = 1"
)->fetchColumn();

$activeStylists = (int) $pdo->query(
    "SELECT COUNT(*)
     FROM users u
     INNER JOIN stylist_profiles sp ON sp.stylist_id = u.user_id
     WHERE u.role = 'stylist'
       AND u.is_active = 1
       AND sp.is_active = 1"
)->fetchColumn();

$pendingNotifications = (int) $pdo->query(
    "SELECT COUNT(*)
     FROM notification_jobs
     WHERE status = 'scheduled'"
)->fetchColumn();

$statusBreakdownStmt = $pdo->prepare(
    'SELECT status, COUNT(*) AS status_count
     FROM appointments
     WHERE appointment_date = :appointment_date
     GROUP BY status'
);
$statusBreakdownStmt->execute(['appointment_date' => $selectedDate]);
$statusBreakdown = array_fill_keys($validStatuses, 0);
foreach ($statusBreakdownStmt->fetchAll() as $row) {
    if (isset($statusBreakdown[$row['status']])) {
        $statusBreakdown[$row['status']] = (int) $row['status_count'];
    }
}

$upcomingStmt = $pdo->prepare(
    "SELECT
        a.appointment_id,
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
     WHERE a.status = 'Confirmed'
       AND (
            a.appointment_date > :future_date
            OR (a.appointment_date = :current_date AND a.start_time >= :current_time)
       )
     ORDER BY a.appointment_date ASC, a.start_time ASC, a.appointment_id ASC
     LIMIT 8"
);
$upcomingStmt->execute([
    'future_date' => $today,
    'current_date' => $today,
    'current_time' => $currentTime,
]);
$upcomingAppointments = $upcomingStmt->fetchAll();

$auditStmt = $pdo->query(
    'SELECT
        al.audit_id,
        al.user_id,
        al.action_type,
        al.entity_type,
        al.entity_id,
        al.timestamp,
        u.email,
        u.phone_number,
        cp.fname AS client_fname,
        cp.lname AS client_lname,
        sp.display_name AS stylist_display_name
     FROM audit_logs al
     INNER JOIN users u ON u.user_id = al.user_id
     LEFT JOIN client_profiles cp ON cp.client_id = u.user_id
     LEFT JOIN stylist_profiles sp ON sp.stylist_id = u.user_id
     ORDER BY al.timestamp DESC, al.audit_id DESC
     LIMIT 5'
);
$recentAudits = $auditStmt->fetchAll();

$appointmentsToday = (int) ($dateSummary['appointments_count'] ?? 0);
$completedToday = (int) ($dateSummary['completed_count'] ?? 0);
$cancelledToday = (int) ($dateSummary['cancelled_count'] ?? 0);
$noShowsToday = (int) ($dateSummary['no_show_count'] ?? 0);

$quickActions = [
    ['label' => 'Manage Appointments', 'hint' => 'Open staff appointment tools', 'url' => 'staff_appointments.php'],
    ['label' => 'Manual Booking', 'hint' => 'Create a staff booking', 'url' => 'staff_manual_booking.php'],
    ['label' => 'Manage Services', 'hint' => 'Edit salon services', 'url' => 'admin_services.php'],
    ['label' => 'Manage Stylists', 'hint' => 'Edit stylist profiles', 'url' => 'admin_stylists.php'],
    ['label' => 'Manage Users', 'hint' => 'Control accounts and roles', 'url' => 'admin_users.php'],
    ['label' => 'Manage Promos', 'hint' => 'Edit promo tags', 'url' => 'admin_promos.php'],
    ['label' => 'Reports', 'hint' => 'View operational reports', 'url' => 'admin_reports.php'],
    ['label' => 'Audit Logs', 'hint' => 'Review system activity', 'url' => 'admin_audits.php'],
    ['label' => 'Schedule Rules', 'hint' => 'Set salon scheduling rules', 'url' => 'admin_schedule_rules.php'],
    ['label' => 'SMS/Email Settings', 'hint' => 'Manage notification settings', 'url' => 'admin_sms_settings.php'],
];

$pageTitle = 'Admin Dashboard | GlamBook';
$bodyClass = 'admin-page';
$mainClass = 'admin-app-shell';
$showSiteHeader = false;
$showSiteFooter = false;
$activeAdminPage = 'dashboard';

require_once __DIR__ . '/includes/header.php';
?>

<div class="admin-layout">
    <?php require __DIR__ . '/includes/admin_sidebar.php'; ?>

    <section class="admin-content">
        <header class="admin-topbar">
            <div>
                <h1>GlamBook Admin</h1>
                <p>Database-driven overview for <?= e($selectedDateLabel) ?>.</p>
            </div>
            <div class="topbar-tools">
                <form class="dashboard-date-form" method="get" action="<?= e(app_url('admin_dashboard.php')) ?>">
                    <label>
                        <span>Date</span>
                        <input type="date" name="date" value="<?= e($selectedDate) ?>" onchange="this.form.submit()">
                    </label>
                </form>
                <span class="date-pill"><?= e(date('l, F j, Y')) ?></span>
            </div>
        </header>

        <div class="admin-stat-grid admin-dashboard-stat-grid">
            <article class="client-card admin-stat-card">
                <span class="admin-stat-icon">AT</span>
                <p>Appointments Today</p>
                <strong><?= e((string) $appointmentsToday) ?></strong>
                <small><?= e($selectedDateLabel) ?></small>
            </article>
            <article class="client-card admin-stat-card">
                <span class="admin-stat-icon">UP</span>
                <p>Upcoming Appointments</p>
                <strong><?= e((string) $upcomingCount) ?></strong>
                <small>Future confirmed bookings</small>
            </article>
            <article class="client-card admin-stat-card">
                <span class="admin-stat-icon">CP</span>
                <p>Completed Today</p>
                <strong><?= e((string) $completedToday) ?></strong>
                <small><?= e($selectedDateLabel) ?></small>
            </article>
            <article class="client-card admin-stat-card">
                <span class="admin-stat-icon">CN</span>
                <p>Cancelled Today</p>
                <strong><?= e((string) $cancelledToday) ?></strong>
                <small><?= e($selectedDateLabel) ?></small>
            </article>
            <article class="client-card admin-stat-card">
                <span class="admin-stat-icon">NS</span>
                <p>No-Shows Today</p>
                <strong><?= e((string) $noShowsToday) ?></strong>
                <small><?= e($selectedDateLabel) ?></small>
            </article>
            <article class="client-card admin-stat-card">
                <span class="admin-stat-icon">CL</span>
                <p>Active Clients</p>
                <strong><?= e((string) $activeClients) ?></strong>
                <small>Active client accounts</small>
            </article>
            <article class="client-card admin-stat-card">
                <span class="admin-stat-icon">ST</span>
                <p>Active Stylists</p>
                <strong><?= e((string) $activeStylists) ?></strong>
                <small>Active users and stylist profiles</small>
            </article>
            <article class="client-card admin-stat-card">
                <span class="admin-stat-icon">NT</span>
                <p>Pending Notification Jobs</p>
                <strong><?= e((string) $pendingNotifications) ?></strong>
                <small>Scheduled SMS/email jobs</small>
            </article>
        </div>

        <div class="admin-dashboard-grid admin-overview-grid">
            <article class="client-card report-panel">
                <div class="section-header-row">
                    <div>
                        <h2>Status Breakdown</h2>
                        <p class="form-note"><?= e($selectedDateLabel) ?></p>
                    </div>
                    <a class="client-btn outline-btn" href="<?= e(app_url('admin_reports.php?report_type=appointment_summary&from_date=' . urlencode($selectedDate) . '&to_date=' . urlencode($selectedDate))) ?>">Open Report</a>
                </div>
                <div class="status-breakdown-grid">
                    <?php foreach ($statusBreakdown as $status => $count): ?>
                        <section>
                            <span class="status-chip <?= e(admin_dashboard_status_class($status)) ?>"><?= e($status) ?></span>
                            <strong><?= e((string) $count) ?></strong>
                        </section>
                    <?php endforeach; ?>
                </div>
            </article>

            <article class="client-card quick-actions-panel admin-quick-actions-panel">
                <h2>Quick Actions</h2>
                <div class="admin-dashboard-action-grid">
                    <?php foreach ($quickActions as $action): ?>
                        <a class="dashboard-action-card" href="<?= e(app_url($action['url'])) ?>">
                            <strong><?= e($action['label']) ?></strong>
                            <span><?= e($action['hint']) ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>
            </article>
        </div>

        <div class="admin-dashboard-grid admin-overview-grid">
            <article class="client-card admin-table-card admin-dashboard-table-card">
                <div class="section-header-row">
                    <div>
                        <h2>Upcoming Confirmed Appointments</h2>
                        <p class="form-note">Next <?= e((string) count($upcomingAppointments)) ?> confirmed appointment<?= count($upcomingAppointments) === 1 ? '' : 's' ?>.</p>
                    </div>
                    <a class="client-btn outline-btn" href="<?= e(app_url('staff_appointments.php?quick=upcoming')) ?>">Manage Appointments</a>
                </div>

                <div class="client-table-wrap">
                    <table class="client-table admin-table admin-dashboard-table">
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Time</th>
                                <th>Client</th>
                                <th>Services</th>
                                <th>Stylist</th>
                                <th>Status</th>
                                <th>Manage</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!$upcomingAppointments): ?>
                                <tr><td colspan="7">No upcoming confirmed appointments.</td></tr>
                            <?php endif; ?>

                            <?php foreach ($upcomingAppointments as $appointment): ?>
                                <?php
                                $clientName = trim($appointment['fname'] . ' ' . $appointment['lname']);
                                $manageUrl = app_url('staff_appointments.php?quick=all&date=' . urlencode($appointment['appointment_date']));
                                ?>
                                <tr>
                                    <td><?= e(admin_dashboard_format_date($appointment['appointment_date'])) ?></td>
                                    <td><?= e(admin_dashboard_format_time($appointment['start_time']) . ' - ' . admin_dashboard_format_time($appointment['end_time'])) ?></td>
                                    <td>
                                        <strong><?= e($clientName) ?></strong>
                                        <span class="form-note">#<?= e((string) $appointment['appointment_id']) ?></span>
                                    </td>
                                    <td><?= e($appointment['service_names']) ?></td>
                                    <td><?= e($appointment['stylist_name']) ?></td>
                                    <td><span class="status-chip confirmed"><?= e($appointment['status']) ?></span></td>
                                    <td><a class="client-btn pale-btn" href="<?= e($manageUrl) ?>">Manage</a></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </article>

            <article class="client-card recent-activity-panel admin-dashboard-activity-panel">
                <div class="section-header-row">
                    <div>
                        <h2>Recent Activity</h2>
                        <p class="form-note">Latest audit log entries.</p>
                    </div>
                    <a class="client-btn outline-btn" href="<?= e(app_url('admin_audits.php')) ?>">View All Audit Logs</a>
                </div>

                <?php if (!$recentAudits): ?>
                    <p class="form-note">No recent activity found.</p>
                <?php else: ?>
                    <?php foreach ($recentAudits as $audit): ?>
                        <div class="activity-item">
                            <strong><?= e($audit['action_type']) ?></strong>
                            <p>
                                <?= e(admin_dashboard_format_datetime($audit['timestamp'])) ?>
                                &middot; <?= e(admin_dashboard_actor_name($audit)) ?>
                                &middot; <?= e($audit['entity_type']) ?> #<?= e((string) $audit['entity_id']) ?>
                            </p>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </article>
        </div>
    </section>
</div>

<?php
require_once __DIR__ . '/includes/footer.php';
?>
