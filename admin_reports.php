<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_role('admin');
date_default_timezone_set('Asia/Manila');

function report_types(): array
{
    return [
        'appointment_summary' => 'Appointment Summary',
        'cancellations' => 'Cancellation Report',
        'no_shows' => 'No-Show Report',
        'stylist_workload' => 'Stylist Workload',
        'service_popularity' => 'Service Popularity',
        'peak_hours' => 'Peak Hours',
        'promo_performance' => 'Promo Performance',
        'duration' => 'Duration Report',
        'reviews' => 'Reviews / Client Feedback',
    ];
}

function report_clean_date(string $date): string
{
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? $date : '';
}

function report_positive_int($value): int
{
    $value = (int) $value;
    return $value > 0 ? $value : 0;
}

function report_format_date(?string $date): string
{
    return $date ? date('M j, Y', strtotime($date)) : '-';
}

function report_format_time(?string $time): string
{
    return $time ? date('g:i A', strtotime($time)) : '-';
}

function report_filter_url(array $overrides = []): string
{
    $query = array_merge($_GET, $overrides);

    foreach ($query as $key => $value) {
        if ($value === '' || $value === null || $value === 0) {
            unset($query[$key]);
        }
    }

    return app_url('admin_reports.php' . ($query ? '?' . http_build_query($query) : ''));
}

function report_csv_filename(string $reportType, string $fromDate, string $toDate): string
{
    $safeType = preg_replace('/[^a-z0-9_]+/', '_', strtolower($reportType));
    return 'glambook_' . $safeType . '_' . $fromDate . '_to_' . $toDate . '.csv';
}

function report_client_name_sql(string $profileAlias, string $userAlias): string
{
    return "COALESCE(NULLIF(TRIM(CONCAT({$profileAlias}.fname, ' ', {$profileAlias}.lname)), ''), {$userAlias}.email, {$userAlias}.phone_number, CONCAT('User #', {$userAlias}.user_id))";
}

function report_base_filters(array $filters, string $dateExpression = 'a.appointment_date'): array
{
    $where = [
        "{$dateExpression} >= :from_date",
        "{$dateExpression} <= :to_date",
    ];
    $params = [
        'from_date' => $filters['from_date'],
        'to_date' => $filters['to_date'],
    ];

    if ($filters['stylist_id'] > 0) {
        $where[] = 'a.stylist_id = :stylist_id';
        $params['stylist_id'] = $filters['stylist_id'];
    }

    if ($filters['service_id'] > 0) {
        $where[] = 'EXISTS (
            SELECT 1
            FROM appointment_services aps_filter
            WHERE aps_filter.appointment_id = a.appointment_id
              AND aps_filter.service_id = :service_id
        )';
        $params['service_id'] = $filters['service_id'];
    }

    if ($filters['status'] !== '') {
        $where[] = 'a.status = :status';
        $params['status'] = $filters['status'];
    }

    if ($filters['promo_id'] > 0) {
        $where[] = 'a.promo_tag_id = :promo_id';
        $params['promo_id'] = $filters['promo_id'];
    }

    return [$where, $params];
}

function report_run_query(PDO $pdo, string $sql, array $params = []): array
{
    $stmt = $pdo->prepare($sql);
    foreach ($params as $key => $value) {
        $type = is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR;
        $stmt->bindValue(':' . $key, $value, $type);
    }
    $stmt->execute();

    return $stmt->fetchAll();
}

function report_load_data(PDO $pdo, string $reportType, array $filters): array
{
    $columns = [];
    $rows = [];

    if ($reportType === 'appointment_summary') {
        [$where, $params] = report_base_filters($filters);
        $summaryRows = report_run_query(
            $pdo,
            'SELECT a.status, COUNT(*) AS appointment_count
             FROM appointments a
             WHERE ' . implode(' AND ', $where) . '
             GROUP BY a.status',
            $params
        );
        $counts = array_fill_keys(['Confirmed', 'Cancelled', 'Checked-In', 'Checked-Out', 'Completed', 'No-Show'], 0);
        foreach ($summaryRows as $row) {
            $counts[$row['status']] = (int) $row['appointment_count'];
        }
        $totalAppointments = 0;
        foreach ($counts as $status => $count) {
            $totalAppointments += $count;
            $rows[] = ['status' => $status, 'appointment_count' => $count];
        }
        $rows[] = ['status' => 'Total', 'appointment_count' => $totalAppointments];
        $columns = ['status' => 'Status', 'appointment_count' => 'Count'];
    } elseif ($reportType === 'cancellations') {
        [$where, $params] = report_base_filters(array_merge($filters, ['status' => '']));
        $where[] = "a.status = 'Cancelled'";
        $columns = ['cancellation_reason' => 'Cancellation Reason', 'appointment_count' => 'Count'];
        $rows = report_run_query(
            $pdo,
            "SELECT COALESCE(NULLIF(TRIM(a.cancellation_reason), ''), 'No reason provided') AS cancellation_reason,
                    COUNT(*) AS appointment_count
             FROM appointments a
             WHERE " . implode(' AND ', $where) . '
             GROUP BY COALESCE(NULLIF(TRIM(a.cancellation_reason), \'\'), \'No reason provided\')
             ORDER BY appointment_count DESC, cancellation_reason ASC',
            $params
        );
    } elseif ($reportType === 'no_shows') {
        [$where, $params] = report_base_filters(array_merge($filters, ['status' => '']));
        $where[] = "a.status = 'No-Show'";
        $clientName = report_client_name_sql('cp', 'cu');
        $columns = [
            'appointment_date' => 'Appointment Date',
            'client_name' => 'Client',
            'stylist_name' => 'Stylist',
            'start_time' => 'Start Time',
            'status' => 'Status',
        ];
        $rows = report_run_query(
            $pdo,
            "SELECT a.appointment_date,
                    {$clientName} AS client_name,
                    sp.display_name AS stylist_name,
                    a.start_time,
                    a.status
             FROM appointments a
             INNER JOIN client_profiles cp ON cp.client_id = a.client_id
             INNER JOIN users cu ON cu.user_id = cp.client_id
             INNER JOIN stylist_profiles sp ON sp.stylist_id = a.stylist_id
             WHERE " . implode(' AND ', $where) . '
             ORDER BY a.appointment_date DESC, a.start_time DESC',
            $params
        );
    } elseif ($reportType === 'stylist_workload') {
        [$where, $params] = report_base_filters($filters);
        if ($filters['status'] === '') {
            $where[] = "a.status NOT IN ('Cancelled', 'No-Show')";
        }
        $columns = ['stylist_name' => 'Stylist', 'appointment_count' => 'Appointment Count', 'booked_minutes' => 'Booked Minutes'];
        $rows = report_run_query(
            $pdo,
            'SELECT sp.display_name AS stylist_name,
                    COUNT(DISTINCT a.appointment_id) AS appointment_count,
                    COALESCE(SUM(service_totals.service_minutes + a.buffer_minutes), 0) AS booked_minutes
             FROM appointments a
             INNER JOIN stylist_profiles sp ON sp.stylist_id = a.stylist_id
             LEFT JOIN (
                SELECT appointment_id, SUM(service_duration_minutes) AS service_minutes
                FROM appointment_services
                GROUP BY appointment_id
             ) service_totals ON service_totals.appointment_id = a.appointment_id
             WHERE ' . implode(' AND ', $where) . '
             GROUP BY sp.stylist_id, sp.display_name
             ORDER BY appointment_count DESC, booked_minutes DESC, sp.display_name ASC',
            $params
        );
    } elseif ($reportType === 'service_popularity') {
        [$where, $params] = report_base_filters($filters);
        if ($filters['status'] === '') {
            $where[] = "a.status <> 'Cancelled'";
        }
        $columns = ['service_name' => 'Service', 'booking_count' => 'Booking Count'];
        $rows = report_run_query(
            $pdo,
            'SELECT s.service_name, COUNT(*) AS booking_count
             FROM appointment_services aps
             INNER JOIN services s ON s.service_id = aps.service_id
             INNER JOIN appointments a ON a.appointment_id = aps.appointment_id
             WHERE ' . implode(' AND ', $where) . '
             GROUP BY s.service_id, s.service_name
             ORDER BY booking_count DESC, s.service_name ASC',
            $params
        );
    } elseif ($reportType === 'peak_hours') {
        [$where, $params] = report_base_filters($filters);
        $columns = ['start_hour' => 'Hour', 'appointment_count' => 'Appointment Count'];
        $rows = report_run_query(
            $pdo,
            "SELECT DATE_FORMAT(a.start_time, '%h:00 %p') AS start_hour,
                    HOUR(a.start_time) AS hour_sort,
                    COUNT(*) AS appointment_count
             FROM appointments a
             WHERE " . implode(' AND ', $where) . '
             GROUP BY HOUR(a.start_time), DATE_FORMAT(a.start_time, \'%h:00 %p\')
             ORDER BY hour_sort ASC',
            $params
        );
    } elseif ($reportType === 'promo_performance') {
        [$where, $params] = report_base_filters($filters);
        $where[] = 'a.promo_tag_id IS NOT NULL';
        $columns = ['promo_name' => 'Promo', 'tagged_appointments_count' => 'Tagged Appointments'];
        $rows = report_run_query(
            $pdo,
            'SELECT p.promo_name, COUNT(*) AS tagged_appointments_count
             FROM appointments a
             INNER JOIN promos p ON p.promo_id = a.promo_tag_id
             WHERE ' . implode(' AND ', $where) . '
             GROUP BY p.promo_id, p.promo_name
             ORDER BY tagged_appointments_count DESC, p.promo_name ASC',
            $params
        );
    } elseif ($reportType === 'duration') {
        [$where, $params] = report_base_filters($filters);
        $where[] = 'act.check_in_time IS NOT NULL';
        $where[] = 'act.check_out_time IS NOT NULL';
        $clientName = report_client_name_sql('cp', 'cu');
        $columns = [
            'appointment_id' => 'Appointment ID',
            'appointment_date' => 'Appointment Date',
            'client_name' => 'Client',
            'stylist_name' => 'Stylist',
            'estimated_minutes' => 'Estimated Minutes',
            'actual_minutes' => 'Actual Minutes',
            'variance_minutes' => 'Variance Minutes',
        ];
        $rows = report_run_query(
            $pdo,
            "SELECT a.appointment_id,
                    a.appointment_date,
                    {$clientName} AS client_name,
                    sp.display_name AS stylist_name,
                    COALESCE(service_totals.service_minutes, 0) AS estimated_minutes,
                    TIMESTAMPDIFF(MINUTE, act.check_in_time, act.check_out_time) AS actual_minutes,
                    TIMESTAMPDIFF(MINUTE, act.check_in_time, act.check_out_time) - COALESCE(service_totals.service_minutes, 0) AS variance_minutes
             FROM appointments a
             INNER JOIN appointment_check_timing act ON act.appointment_id = a.appointment_id
             INNER JOIN client_profiles cp ON cp.client_id = a.client_id
             INNER JOIN users cu ON cu.user_id = cp.client_id
             INNER JOIN stylist_profiles sp ON sp.stylist_id = a.stylist_id
             LEFT JOIN (
                SELECT appointment_id, SUM(service_duration_minutes) AS service_minutes
                FROM appointment_services
                GROUP BY appointment_id
             ) service_totals ON service_totals.appointment_id = a.appointment_id
             WHERE " . implode(' AND ', $where) . '
             ORDER BY a.appointment_date DESC, a.start_time DESC',
            $params
        );
    } elseif ($reportType === 'reviews') {
        [$where, $params] = report_base_filters($filters, 'DATE(r.created_at)');
        $clientName = report_client_name_sql('cp', 'cu');
        $columns = [
            'review_date' => 'Review Date',
            'client_name' => 'Client',
            'stylist_name' => 'Stylist',
            'rating' => 'Rating',
            'comment' => 'Comment',
            'visible_status' => 'Visible Status',
        ];
        $rows = report_run_query(
            $pdo,
            "SELECT DATE(r.created_at) AS review_date,
                    {$clientName} AS client_name,
                    sp.display_name AS stylist_name,
                    r.rating,
                    COALESCE(NULLIF(TRIM(r.comment), ''), '-') AS comment,
                    CASE WHEN r.is_visible = 1 THEN 'Visible' ELSE 'Hidden' END AS visible_status
             FROM reviews r
             INNER JOIN appointments a ON a.appointment_id = r.appointment_id
             INNER JOIN client_profiles cp ON cp.client_id = r.client_id
             INNER JOIN users cu ON cu.user_id = cp.client_id
             INNER JOIN stylist_profiles sp ON sp.stylist_id = r.stylist_id
             WHERE " . implode(' AND ', $where) . '
             ORDER BY r.created_at DESC, r.review_id DESC',
            $params
        );
    }

    return ['columns' => $columns, 'rows' => $rows];
}

function report_display_value(string $key, $value): string
{
    if ($key === 'appointment_date' || $key === 'review_date') {
        return report_format_date((string) $value);
    }

    if ($key === 'start_time') {
        return report_format_time((string) $value);
    }

    if ($key === 'appointment_id') {
        return '#' . (int) $value;
    }

    return (string) $value;
}

$reportTypes = report_types();
$validStatuses = ['Confirmed', 'Cancelled', 'Checked-In', 'Checked-Out', 'Completed', 'No-Show'];
$today = new DateTimeImmutable('today', new DateTimeZone('Asia/Manila'));
$defaultFromDate = $today->modify('first day of this month')->format('Y-m-d');
$defaultToDate = $today->format('Y-m-d');

$reportType = (string) ($_GET['report_type'] ?? 'appointment_summary');
if (!array_key_exists($reportType, $reportTypes)) {
    $reportType = 'appointment_summary';
}

$fromDateInput = trim((string) ($_GET['from_date'] ?? $defaultFromDate));
$toDateInput = trim((string) ($_GET['to_date'] ?? $defaultToDate));
$fromDate = report_clean_date($fromDateInput);
$toDate = report_clean_date($toDateInput);
$stylistId = report_positive_int($_GET['stylist_id'] ?? 0);
$serviceId = report_positive_int($_GET['service_id'] ?? 0);
$promoId = report_positive_int($_GET['promo_id'] ?? 0);
$status = trim((string) ($_GET['status'] ?? ''));
$status = in_array($status, $validStatuses, true) ? $status : '';
$export = (string) ($_GET['export'] ?? '') === 'csv';

$filters = [
    'from_date' => $fromDate,
    'to_date' => $toDate,
    'stylist_id' => $stylistId,
    'service_id' => $serviceId,
    'status' => $status,
    'promo_id' => $promoId,
];

$pdo = get_db_connection();
$stylists = [];
$services = [];
$promos = [];
$reportData = ['columns' => [], 'rows' => []];
$errorMessage = '';

try {
    $stylists = $pdo->query(
        'SELECT stylist_id, display_name, level
         FROM stylist_profiles
         ORDER BY display_name'
    )->fetchAll();

    $services = $pdo->query(
        'SELECT service_id, service_name
         FROM services
         ORDER BY service_name'
    )->fetchAll();

    $promos = $pdo->query(
        'SELECT promo_id, promo_name
         FROM promos
         ORDER BY promo_name'
    )->fetchAll();

    if ($fromDate === '' || $toDate === '') {
        $errorMessage = 'Please enter a valid from date and to date.';
    } elseif ($fromDate > $toDate) {
        $errorMessage = 'From date must be earlier than or equal to to date.';
    } else {
        $reportData = report_load_data($pdo, $reportType, $filters);
    }
} catch (PDOException $exception) {
    $errorMessage = 'Report data could not be loaded. Please check the local database setup.';
}

if ($export && $errorMessage === '') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . report_csv_filename($reportType, $fromDate, $toDate) . '"');

    $output = fopen('php://output', 'w');
    fputcsv($output, array_values($reportData['columns']));
    foreach ($reportData['rows'] as $row) {
        $csvRow = [];
        foreach ($reportData['columns'] as $key => $label) {
            $csvRow[] = report_display_value($key, $row[$key] ?? '');
        }
        fputcsv($output, $csvRow);
    }
    fclose($output);
    exit;
}

$pageTitle = 'Admin Reports | GlamBook';
$bodyClass = 'admin-page';
$mainClass = 'admin-app-shell';
$showSiteHeader = false;
$showSiteFooter = false;
$activeAdminPage = 'reports';

require_once __DIR__ . '/includes/header.php';
?>

<div class="admin-layout">
    <?php require __DIR__ . '/includes/admin_sidebar.php'; ?>

    <section class="admin-content">
        <header class="admin-topbar">
            <div><h1>GlamBook Admin</h1><p>Reports</p></div>
            <div class="topbar-tools">
                <span class="date-pill"><?= e(date('l, F j, Y')) ?></span>
            </div>
        </header>

        <article class="client-card report-section-card">
            <div class="section-header-row">
                <div>
                    <h2><?= e($reportTypes[$reportType]) ?></h2>
                    <p class="form-note"><?= e(report_format_date($fromDate)) ?> to <?= e(report_format_date($toDate)) ?></p>
                </div>
                <a class="client-btn pale-btn" href="<?= e(report_filter_url(['export' => 'csv'])) ?>">Export CSV</a>
            </div>

            <form class="client-form compact-filter-form" method="get" action="<?= e(app_url('admin_reports.php')) ?>">
                <div class="form-grid">
                    <label>
                        <span>Report Type</span>
                        <select name="report_type">
                            <?php foreach ($reportTypes as $typeKey => $typeLabel): ?>
                                <option value="<?= e($typeKey) ?>" <?= $reportType === $typeKey ? 'selected' : '' ?>>
                                    <?= e($typeLabel) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>

                    <label>
                        <span>From Date</span>
                        <input type="date" name="from_date" value="<?= e($fromDate ?: $fromDateInput) ?>">
                    </label>

                    <label>
                        <span>To Date</span>
                        <input type="date" name="to_date" value="<?= e($toDate ?: $toDateInput) ?>">
                    </label>

                    <label>
                        <span>Stylist</span>
                        <select name="stylist_id">
                            <option value="0">All Stylists</option>
                            <?php foreach ($stylists as $stylist): ?>
                                <option value="<?= (int) $stylist['stylist_id'] ?>" <?= $stylistId === (int) $stylist['stylist_id'] ? 'selected' : '' ?>>
                                    <?= e($stylist['display_name'] . ' - ' . $stylist['level']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>

                    <label>
                        <span>Service</span>
                        <select name="service_id">
                            <option value="0">All Services</option>
                            <?php foreach ($services as $service): ?>
                                <option value="<?= (int) $service['service_id'] ?>" <?= $serviceId === (int) $service['service_id'] ? 'selected' : '' ?>>
                                    <?= e($service['service_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>

                    <label>
                        <span>Status</span>
                        <select name="status">
                            <option value="">All Statuses</option>
                            <?php foreach ($validStatuses as $statusOption): ?>
                                <option value="<?= e($statusOption) ?>" <?= $status === $statusOption ? 'selected' : '' ?>>
                                    <?= e($statusOption) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>

                    <label>
                        <span>Promo</span>
                        <select name="promo_id">
                            <option value="0">All Promos</option>
                            <?php foreach ($promos as $promo): ?>
                                <option value="<?= (int) $promo['promo_id'] ?>" <?= $promoId === (int) $promo['promo_id'] ? 'selected' : '' ?>>
                                    <?= e($promo['promo_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>

                    <label class="checkbox-row">
                        <button class="client-btn" type="submit">Apply Filters</button>
                    </label>
                </div>
            </form>

            <?php if ($errorMessage !== ''): ?>
                <p class="status-message status-error"><?= e($errorMessage) ?></p>
            <?php elseif (!$reportData['rows']): ?>
                <p class="form-note">No report data found for the selected filters.</p>
            <?php else: ?>
                <div class="client-table-wrap">
                    <table class="client-table admin-table report-data-table">
                        <thead>
                            <tr>
                                <?php foreach ($reportData['columns'] as $label): ?>
                                    <th><?= e($label) ?></th>
                                <?php endforeach; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($reportData['rows'] as $row): ?>
                                <tr>
                                    <?php foreach ($reportData['columns'] as $key => $label): ?>
                                        <td><?= e(report_display_value($key, $row[$key] ?? '')) ?></td>
                                    <?php endforeach; ?>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </article>
    </section>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
