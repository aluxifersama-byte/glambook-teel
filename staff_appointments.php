<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/booking_availability.php';
require_once __DIR__ . '/includes/appointment_no_show.php';
require_once __DIR__ . '/includes/appointment_actions.php';
require_once __DIR__ . '/includes/notification_jobs.php';

require_role(['admin', 'receptionist']);
date_default_timezone_set('Asia/Manila');

function appointment_status_class(string $status): string
{
    return strtolower(preg_replace('/[^a-z0-9]+/i', '', $status));
}

function format_staff_date(?string $date): string
{
    return $date ? date('M j, Y', strtotime($date)) : '-';
}

function format_staff_time(?string $time): string
{
    return $time ? date('g:i A', strtotime($time)) : '-';
}

function format_staff_datetime(?string $dateTime): string
{
    return $dateTime ? date('M j, Y g:i A', strtotime($dateTime)) : '-';
}

function appointment_late_state(array $appointment, DateTimeImmutable $now, int $graceMinutes): string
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

function appointment_is_auto_no_show_due(array $appointment, DateTimeImmutable $now, int $graceMinutes): bool
{
    return appointment_late_state($appointment, $now, $graceMinutes) === 'grace';
}

function appointment_services_list(?string $serviceDetails): array
{
    if (!$serviceDetails) {
        return [];
    }

    return array_filter(explode('||', $serviceDetails));
}

function appointment_filter_url(string $quick): string
{
    return app_url('staff_appointments.php?quick=' . urlencode($quick));
}

function find_appointment_for_action(PDO $pdo, int $appointmentId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT a.appointment_id,
                a.client_id,
                a.stylist_id,
                a.appointment_date,
                a.start_time,
                a.end_time,
                a.buffer_minutes,
                a.status,
                a.cancellation_reason,
                a.promo_tag_id,
                p.promo_name
         FROM appointments a
         LEFT JOIN promos p ON p.promo_id = a.promo_tag_id
         WHERE a.appointment_id = :appointment_id
         LIMIT 1'
    );
    $stmt->execute(['appointment_id' => $appointmentId]);
    $appointment = $stmt->fetch();

    return $appointment ?: null;
}

function find_active_promo(PDO $pdo, int $promoId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT promo_id, promo_name
         FROM promos
         WHERE promo_id = :promo_id AND is_active = 1
         LIMIT 1'
    );
    $stmt->execute(['promo_id' => $promoId]);
    $promo = $stmt->fetch();

    return $promo ?: null;
}

function write_appointment_audit(PDO $pdo, string $actionType, int $appointmentId, ?array $oldValue, ?array $newValue): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO audit_logs (user_id, action_type, entity_type, entity_id, old_value, new_value)
         VALUES (:user_id, :action_type, :entity_type, :entity_id, :old_value, :new_value)'
    );
    $stmt->execute([
        'user_id' => current_user_id(),
        'action_type' => $actionType,
        'entity_type' => 'appointments',
        'entity_id' => $appointmentId,
        'old_value' => $oldValue === null ? null : json_encode($oldValue),
        'new_value' => $newValue === null ? null : json_encode($newValue),
    ]);
}

function current_staff_ledger_role(): string
{
    return current_user_role() === 'admin' ? 'admin' : 'receptionist';
}

function reward_points_for_appointment(PDO $pdo, int $appointmentId): int
{
    $stmt = $pdo->prepare(
        'SELECT COALESCE(SUM(s.reward_points), 0)
         FROM appointment_services aps
         INNER JOIN services s ON s.service_id = aps.service_id
         WHERE aps.appointment_id = :appointment_id'
    );
    $stmt->execute(['appointment_id' => $appointmentId]);

    return (int) $stmt->fetchColumn();
}

$pdo = get_db_connection();
$today = date('Y-m-d');
$staffNow = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
$autoNoShowGraceMinutes = appointment_setting_int($pdo, 'auto_no_show_grace_minutes', 15, 1);
$validStatuses = ['Confirmed', 'Cancelled', 'Checked-In', 'Checked-Out', 'Completed', 'No-Show'];
$validQuickFilters = ['all', 'today', 'upcoming', 'past', 'cancelled', 'no-show'];
$successMessage = '';
$successAction = '';
$errorMessages = [];

$quickFilter = strtolower(trim($_GET['quick'] ?? 'today'));
if (!in_array($quickFilter, $validQuickFilters, true)) {
    $quickFilter = 'today';
}

$dateFilter = trim($_GET['date'] ?? '');
$statusFilter = trim($_GET['status'] ?? '');
$stylistFilter = (int) ($_GET['stylist_id'] ?? 0);
$clientSearch = trim($_GET['client_search'] ?? '');

if (!in_array($statusFilter, $validStatuses, true)) {
    $statusFilter = '';
}

if ($dateFilter !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFilter)) {
    $dateFilter = '';
}

$stylistStmt = $pdo->query(
    'SELECT stylist_id, display_name, level
     FROM stylist_profiles
     ORDER BY display_name'
);
$stylists = $stylistStmt->fetchAll();

$activePromoStmt = $pdo->query(
    'SELECT promo_id, promo_name
     FROM promos
     WHERE is_active = 1
     ORDER BY promo_name'
);
$activePromos = $activePromoStmt->fetchAll();
$bookingWindowDays = booking_setting_int($pdo, 'booking_window_days', 30);
$maxBookableDate = date('Y-m-d', strtotime('+' . $bookingWindowDays . ' days'));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $appointmentId = (int) ($_POST['appointment_id'] ?? 0);

    try {
        if ($appointmentId <= 0) {
            $errorMessages[] = 'Appointment record was not found.';
        } elseif ($action === 'cancel_appointment') {
            $reason = trim($_POST['cancellation_reason'] ?? '');

            if ($reason === '') {
                $errorMessages[] = 'Cancellation reason is required.';
            }

            if (!$errorMessages) {
                $pdo->beginTransaction();
                $appointment = find_appointment_for_action($pdo, $appointmentId);

                if ($appointment === null) {
                    $errorMessages[] = 'Appointment record was not found.';
                    $pdo->rollBack();
                } elseif (!appointment_staff_action_availability($pdo, $appointment, $staffNow)['can_cancel']) {
                    $errorMessages[] = 'This appointment can no longer be cancelled.';
                    $pdo->rollBack();
                } else {
                    $oldValue = [
                        'status' => $appointment['status'],
                        'cancellation_reason' => $appointment['cancellation_reason'],
                    ];

                    $stmt = $pdo->prepare(
                        "UPDATE appointments
                         SET status = 'Cancelled',
                             cancellation_reason = :cancellation_reason
                         WHERE appointment_id = :appointment_id"
                    );
                    $stmt->execute([
                        'cancellation_reason' => $reason,
                        'appointment_id' => $appointmentId,
                    ]);

                    $newValue = [
                        'status' => 'Cancelled',
                        'cancellation_reason' => $reason,
                    ];
                    write_appointment_audit($pdo, 'cancel_appointment', $appointmentId, $oldValue, $newValue);
                    notification_cancel_scheduled_for_appointment($pdo, $appointmentId);
                    notification_queue_cancelled($pdo, $appointmentId);
                    $pdo->commit();
                    $successMessage = 'Appointment cancelled successfully.';
                }
            }
        } elseif ($action === 'update_promo') {
            $promoId = (int) ($_POST['promo_id'] ?? 0);
            $newPromo = null;

            if ($promoId > 0) {
                $newPromo = find_active_promo($pdo, $promoId);
                if ($newPromo === null) {
                    $errorMessages[] = 'Selected promo tag was not found or is inactive.';
                }
            }

            if (!$errorMessages) {
                $pdo->beginTransaction();
                $appointment = find_appointment_for_action($pdo, $appointmentId);

                if ($appointment === null) {
                    $errorMessages[] = 'Appointment record was not found.';
                    $pdo->rollBack();
                } else {
                    $oldValue = [
                        'promo_id' => $appointment['promo_tag_id'] === null ? null : (int) $appointment['promo_tag_id'],
                        'promo_name' => $appointment['promo_name'],
                    ];
                    $newValue = [
                        'promo_id' => $promoId > 0 ? $promoId : null,
                        'promo_name' => $newPromo['promo_name'] ?? null,
                    ];

                    $stmt = $pdo->prepare(
                        'UPDATE appointments
                         SET promo_tag_id = :promo_tag_id
                         WHERE appointment_id = :appointment_id'
                    );
                    $stmt->execute([
                        'promo_tag_id' => $promoId > 0 ? $promoId : null,
                        'appointment_id' => $appointmentId,
                    ]);

                    write_appointment_audit($pdo, 'update_appointment_promo', $appointmentId, $oldValue, $newValue);
                    $pdo->commit();
                    $successMessage = $promoId > 0 ? 'Promo tag updated successfully.' : 'Promo tag cleared successfully.';
                }
            }
        } elseif ($action === 'mark_no_show') {
            try {
                $appointment = find_appointment_for_action($pdo, $appointmentId);
                if ($appointment === null) {
                    $errorMessages[] = 'Appointment record was not found.';
                } elseif (!appointment_staff_action_availability($pdo, $appointment, $staffNow)['can_mark_no_show']) {
                    $errorMessages[] = 'No-show can be marked after the scheduled start time.';
                } else {
                    $result = process_appointment_no_show($pdo, $appointmentId, 'manual', current_user_id());

                    if (empty($result['success'])) {
                        $errorMessages[] = $result['message'] ?? 'Appointment could not be marked no-show.';
                    } else {
                        $successMessage = $result['message'];
                        $successAction = 'no_show';
                    }
                }
            } catch (Throwable $exception) {
                $errorMessages[] = 'Appointment could not be marked no-show. Please try again.';
            }
        } elseif (in_array($action, ['check_in', 'check_out', 'complete_appointment'], true)) {
            $pdo->beginTransaction();
            $appointment = find_appointment_for_action($pdo, $appointmentId);
            $now = date('Y-m-d H:i:s');

            if ($appointment === null) {
                $errorMessages[] = 'Appointment record was not found.';
                $pdo->rollBack();
            } elseif ($action === 'check_in') {
                if (!appointment_staff_action_availability($pdo, $appointment, new DateTimeImmutable($now, new DateTimeZone('Asia/Manila')))['can_check_in']) {
                    $checkInWindowHours = staff_action_setting_int($pdo, 'staff_checkin_window_hours', 5, 0);
                    $errorMessages[] = $appointment['status'] === 'Confirmed'
                        ? 'Check-in opens ' . $checkInWindowHours . ' hours before the appointment.'
                        : 'Only confirmed appointments can be checked in.';
                    $pdo->rollBack();
                } else {
                    $oldValue = ['status' => $appointment['status'], 'check_in_time' => null];

                    $timingStmt = $pdo->prepare(
                        'INSERT INTO appointment_check_timing (appointment_id, check_in_time)
                         VALUES (:appointment_id, :check_in_time)
                         ON DUPLICATE KEY UPDATE check_in_time = VALUES(check_in_time)'
                    );
                    $timingStmt->execute([
                        'appointment_id' => $appointmentId,
                        'check_in_time' => $now,
                    ]);

                    $statusStmt = $pdo->prepare("UPDATE appointments SET status = 'Checked-In' WHERE appointment_id = :appointment_id");
                    $statusStmt->execute(['appointment_id' => $appointmentId]);

                    $newValue = ['status' => 'Checked-In', 'check_in_time' => $now];
                    write_appointment_audit($pdo, 'check_in_appointment', $appointmentId, $oldValue, $newValue);
                    $pdo->commit();
                    $successMessage = 'Appointment checked in successfully.';
                    $successAction = 'check_in';
                }
            } elseif ($action === 'check_out') {
                if (!appointment_staff_action_availability($pdo, $appointment, new DateTimeImmutable($now, new DateTimeZone('Asia/Manila')))['can_check_out']) {
                    $errorMessages[] = 'Only checked-in appointments can be checked out.';
                    $pdo->rollBack();
                } else {
                    $timingStmt = $pdo->prepare(
                        'SELECT check_in_time, check_out_time
                         FROM appointment_check_timing
                         WHERE appointment_id = :appointment_id
                         LIMIT 1'
                    );
                    $timingStmt->execute(['appointment_id' => $appointmentId]);
                    $timing = $timingStmt->fetch();

                    if (!$timing || !$timing['check_in_time']) {
                        $errorMessages[] = 'Check-in time is missing. Please check the appointment in first.';
                        $pdo->rollBack();
                    } else {
                        $oldValue = [
                            'status' => $appointment['status'],
                            'check_in_time' => $timing['check_in_time'],
                            'check_out_time' => $timing['check_out_time'],
                        ];

                        $updateTimingStmt = $pdo->prepare(
                            'UPDATE appointment_check_timing
                             SET check_out_time = :check_out_time
                             WHERE appointment_id = :appointment_id'
                        );
                        $updateTimingStmt->execute([
                            'check_out_time' => $now,
                            'appointment_id' => $appointmentId,
                        ]);

                        $statusStmt = $pdo->prepare("UPDATE appointments SET status = 'Checked-Out' WHERE appointment_id = :appointment_id");
                        $statusStmt->execute(['appointment_id' => $appointmentId]);

                        $newValue = [
                            'status' => 'Checked-Out',
                            'check_in_time' => $timing['check_in_time'],
                            'check_out_time' => $now,
                        ];
                        write_appointment_audit($pdo, 'check_out_appointment', $appointmentId, $oldValue, $newValue);
                        $pdo->commit();
                        $successMessage = 'Appointment checked out successfully.';
                        $successAction = 'check_out';
                    }
                }
            } elseif ($action === 'complete_appointment') {
                if (!appointment_staff_action_availability($pdo, $appointment, new DateTimeImmutable($now, new DateTimeZone('Asia/Manila')))['can_complete']) {
                    $errorMessages[] = 'Only checked-out appointments can be completed.';
                    $pdo->rollBack();
                } else {
                    $earnedPoints = reward_points_for_appointment($pdo, $appointmentId);
                    $oldValue = ['status' => $appointment['status'], 'earned_points' => 0];

                    $statusStmt = $pdo->prepare("UPDATE appointments SET status = 'Completed' WHERE appointment_id = :appointment_id");
                    $statusStmt->execute(['appointment_id' => $appointmentId]);

                    $profileStmt = $pdo->prepare(
                        'UPDATE client_profiles
                         SET reward_points_balance = reward_points_balance + :earned_points
                         WHERE client_id = :client_id'
                    );
                    $profileStmt->execute([
                        'earned_points' => $earnedPoints,
                        'client_id' => (int) $appointment['client_id'],
                    ]);

                    $ledgerStmt = $pdo->prepare(
                        "INSERT INTO rewards_ledger (client_id, points_change, reason, related_appointment_id, created_by)
                         VALUES (:client_id, :points_change, 'earned', :appointment_id, :created_by)"
                    );
                    $ledgerStmt->execute([
                        'client_id' => (int) $appointment['client_id'],
                        'points_change' => $earnedPoints,
                        'appointment_id' => $appointmentId,
                        'created_by' => current_staff_ledger_role(),
                    ]);

                    $newValue = ['status' => 'Completed', 'earned_points' => $earnedPoints];
                    write_appointment_audit($pdo, 'complete_appointment', $appointmentId, $oldValue, $newValue);
                    $pdo->commit();
                    $successMessage = 'Appointment completed successfully. Reward points were added.';
                    $successAction = 'complete';
                }
            }
        } elseif ($action === 'reschedule_appointment') {
            $stylistId = (int) ($_POST['stylist_id'] ?? 0);
            $newDate = trim($_POST['appointment_date'] ?? '');
            $newStartTime = trim($_POST['start_time'] ?? '');

            $pdo->beginTransaction();
            $appointment = find_appointment_for_action($pdo, $appointmentId);

            if ($appointment === null) {
                $errorMessages[] = 'Appointment record was not found.';
                $pdo->rollBack();
            } elseif (!appointment_staff_action_availability($pdo, $appointment, $staffNow)['can_reschedule']) {
                $errorMessages[] = 'Only confirmed appointments can be rescheduled.';
                $pdo->rollBack();
            } else {
                $serviceData = booking_fetch_appointment_services($pdo, $appointmentId);
                $validation = booking_validate_reschedule_slot(
                    $pdo,
                    $appointmentId,
                    $stylistId,
                    $newDate,
                    $newStartTime,
                    $serviceData['service_ids'],
                    $serviceData['service_minutes']
                );

                if (!$validation['success']) {
                    $errorMessages[] = $validation['message'];
                    $pdo->rollBack();
                } else {
                    $oldValue = [
                        'stylist_id' => (int) $appointment['stylist_id'],
                        'appointment_date' => $appointment['appointment_date'],
                        'start_time' => $appointment['start_time'],
                        'end_time' => $appointment['end_time'],
                        'buffer_minutes' => (int) $appointment['buffer_minutes'],
                    ];
                    $newValue = [
                        'stylist_id' => $stylistId,
                        'appointment_date' => $newDate,
                        'start_time' => $validation['start_time'],
                        'end_time' => $validation['end_time'],
                        'buffer_minutes' => (int) $validation['buffer_minutes'],
                    ];

                    $stmt = $pdo->prepare(
                        'UPDATE appointments
                         SET stylist_id = :stylist_id,
                             appointment_date = :appointment_date,
                             start_time = :start_time,
                             end_time = :end_time,
                             buffer_minutes = :buffer_minutes
                         WHERE appointment_id = :appointment_id'
                    );
                    $stmt->execute([
                        'stylist_id' => $stylistId,
                        'appointment_date' => $newDate,
                        'start_time' => $validation['start_time'],
                        'end_time' => $validation['end_time'],
                        'buffer_minutes' => (int) $validation['buffer_minutes'],
                        'appointment_id' => $appointmentId,
                    ]);

                    write_appointment_audit($pdo, 'reschedule_appointment', $appointmentId, $oldValue, $newValue);
                    notification_cancel_scheduled_for_appointment($pdo, $appointmentId);
                    notification_queue_rescheduled($pdo, $appointmentId);
                    $pdo->commit();
                    $successMessage = 'Appointment rescheduled successfully.';
                    $successAction = 'reschedule';
                }
            }
        }
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $errorMessages[] = 'Appointment action could not be saved. Please check the database setup.';
    }
}

$where = [];
$params = [];

if ($quickFilter === 'today') {
    $where[] = 'a.appointment_date = :today';
    $params['today'] = $today;
} elseif ($quickFilter === 'upcoming') {
    $where[] = 'a.appointment_date >= :today';
    $where[] = "a.status NOT IN ('Cancelled', 'Completed', 'No-Show')";
    $params['today'] = $today;
} elseif ($quickFilter === 'past') {
    $where[] = 'a.appointment_date < :today';
    $params['today'] = $today;
} elseif ($quickFilter === 'cancelled') {
    $where[] = "a.status = 'Cancelled'";
} elseif ($quickFilter === 'no-show') {
    $where[] = "a.status = 'No-Show'";
}

if ($dateFilter !== '') {
    $where[] = 'a.appointment_date = :date_filter';
    $params['date_filter'] = $dateFilter;
}

if ($statusFilter !== '') {
    $where[] = 'a.status = :status_filter';
    $params['status_filter'] = $statusFilter;
}

if ($stylistFilter > 0) {
    $where[] = 'a.stylist_id = :stylist_id';
    $params['stylist_id'] = $stylistFilter;
}

if ($clientSearch !== '') {
    add_client_search_filter($where, $params, $clientSearch, 'cp', 'cu', 'appointment_client_search');
}

$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
$orderSql = $quickFilter === 'past'
    ? 'ORDER BY a.appointment_date DESC, a.start_time DESC'
    : 'ORDER BY a.appointment_date ASC, a.start_time ASC';

$appointmentSql = "
    SELECT
        a.appointment_id,
        a.client_id,
        a.stylist_id,
        a.appointment_date,
        a.start_time,
        a.end_time,
        a.buffer_minutes,
        a.status,
        a.cancellation_reason,
        a.created_by,
        a.created_at,
        a.updated_at,
        cp.fname,
        cp.lname,
        cp.allergies_text,
        cp.allergies_consent,
        cu.phone_number AS client_phone,
        cu.email AS client_email,
        sp.display_name AS stylist_name,
        sp.level AS stylist_level,
        p.promo_id,
        p.promo_name,
        act.check_in_time,
        act.check_out_time,
        COALESCE(svc.service_names, '-') AS service_names,
        COALESCE(svc.service_ids, '') AS service_ids,
        COALESCE(svc.service_details, '') AS service_details,
        COALESCE(svc.total_service_minutes, 0) AS total_service_minutes
    FROM appointments a
    INNER JOIN client_profiles cp ON cp.client_id = a.client_id
    INNER JOIN users cu ON cu.user_id = cp.client_id
    INNER JOIN stylist_profiles sp ON sp.stylist_id = a.stylist_id
    LEFT JOIN promos p ON p.promo_id = a.promo_tag_id
    LEFT JOIN appointment_check_timing act ON act.appointment_id = a.appointment_id
    LEFT JOIN (
        SELECT
            aps.appointment_id,
            GROUP_CONCAT(aps.service_id ORDER BY aps.service_id SEPARATOR ',') AS service_ids,
            GROUP_CONCAT(s.service_name ORDER BY s.service_name SEPARATOR ', ') AS service_names,
            GROUP_CONCAT(CONCAT(s.service_name, ' - ', aps.service_duration_minutes, ' min') ORDER BY s.service_name SEPARATOR '||') AS service_details,
            SUM(aps.service_duration_minutes) AS total_service_minutes
        FROM appointment_services aps
        INNER JOIN services s ON s.service_id = aps.service_id
        GROUP BY aps.appointment_id
    ) svc ON svc.appointment_id = a.appointment_id
    $whereSql
    $orderSql
";

$appointmentStmt = $pdo->prepare($appointmentSql);
$appointmentStmt->execute($params);
$appointments = $appointmentStmt->fetchAll();

$currentRole = current_user_role();
$isAdmin = $currentRole === 'admin';
$successPopupTitles = [
    'reschedule' => 'Rescheduled successfully',
    'check_in' => 'Checked in successfully',
    'check_out' => 'Checked out successfully',
    'complete' => 'Appointment completed',
    'no_show' => 'No-show recorded',
];
$successPopupMessages = [
    'reschedule' => 'The appointment schedule has been updated.',
    'check_in' => 'The actual check-in time has been recorded.',
    'check_out' => 'The actual check-out time has been recorded.',
    'complete' => 'The appointment was completed and reward points were processed.',
    'no_show' => 'The client no-show count and reward rules were processed.',
];
$successPopupTitle = $successPopupTitles[$successAction] ?? '';
$successPopupMessage = $successPopupMessages[$successAction] ?? $successMessage;
$pageTitle = ($isAdmin ? 'Admin' : 'Receptionist') . ' Appointments | GlamBook';
$bodyClass = $isAdmin ? 'admin-page' : 'receptionist-page';
$mainClass = $isAdmin ? 'admin-app-shell' : 'receptionist-app-shell';
$showSiteHeader = false;
$showSiteFooter = false;
$activeAdminPage = 'appointments';
$activeReceptionistPage = 'appointments';

require_once __DIR__ . '/includes/header.php';
?>

<div class="<?= e($isAdmin ? 'admin-layout' : 'receptionist-layout') ?>">
    <?php require __DIR__ . ($isAdmin ? '/includes/admin_sidebar.php' : '/includes/receptionist_sidebar.php'); ?>

    <section class="<?= e($isAdmin ? 'admin-content' : 'receptionist-content') ?>">
        <header class="<?= e($isAdmin ? 'admin-topbar' : 'frontdesk-topbar') ?>">
            <div>
                <h1>Appointment Management</h1>
                <p>View, search, and manage salon appointments.</p>
            </div>
            <div class="topbar-tools">
                <a class="client-btn" href="<?= e(app_url('staff_manual_booking.php')) ?>">Manual Booking</a>
                <span class="date-pill"><?= e(date('M d, Y')) ?></span>
            </div>
        </header>

        <?php if ($successMessage !== ''): ?>
            <p class="status-message status-success"><?= e($successMessage) ?></p>
        <?php endif; ?>

        <?php foreach ($errorMessages as $message): ?>
            <p class="status-message status-error"><?= e($message) ?></p>
        <?php endforeach; ?>

        <article class="client-card appointment-filter-card">
            <div class="section-header-row">
                <h2>Find Appointments</h2>
                <div class="filter-pills">
                    <?php
                    $quickTabs = [
                        'all' => 'All',
                        'today' => 'Today',
                        'upcoming' => 'Upcoming',
                        'past' => 'Past',
                        'cancelled' => 'Cancelled',
                        'no-show' => 'No-Show',
                    ];
                    ?>
                    <?php foreach ($quickTabs as $key => $label): ?>
                        <a class="mini-pill <?= $quickFilter === $key ? 'is-active' : '' ?>" href="<?= e(appointment_filter_url($key)) ?>"><?= e($label) ?></a>
                    <?php endforeach; ?>
                </div>
            </div>

            <form class="client-form compact-filter-form" method="get" action="<?= e(app_url('staff_appointments.php')) ?>">
                <input type="hidden" name="quick" value="<?= e($quickFilter) ?>">
                <div class="form-grid">
                    <label>
                        <span>Date</span>
                        <input type="date" name="date" value="<?= e($dateFilter) ?>">
                    </label>

                    <label>
                        <span>Status</span>
                        <select name="status">
                            <option value="">Any status</option>
                            <?php foreach ($validStatuses as $status): ?>
                                <option value="<?= e($status) ?>" <?= $statusFilter === $status ? 'selected' : '' ?>><?= e($status) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>

                    <label>
                        <span>Stylist</span>
                        <select name="stylist_id">
                            <option value="0">Any stylist</option>
                            <?php foreach ($stylists as $stylist): ?>
                                <option value="<?= e((string) $stylist['stylist_id']) ?>" <?= $stylistFilter === (int) $stylist['stylist_id'] ? 'selected' : '' ?>>
                                    <?= e($stylist['display_name'] . ' - ' . $stylist['level']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>

                    <label>
                        <span>Client Search</span>
                        <input type="search" name="client_search" value="<?= e($clientSearch) ?>" placeholder="Name, phone, or email">
                    </label>
                </div>

                <div class="table-actions">
                    <button class="client-btn" type="submit">Apply Filters</button>
                    <a class="client-btn outline-btn" href="<?= e(app_url('staff_appointments.php')) ?>">Reset</a>
                </div>
            </form>
        </article>

        <article class="client-card admin-table-card appointment-table-card">
            <div class="section-header-row">
                <h2>Appointments</h2>
                <span class="form-note"><?= e((string) count($appointments)) ?> record<?= count($appointments) === 1 ? '' : 's' ?> found</span>
            </div>

            <div class="client-table-wrap">
                <table class="client-table admin-table appointment-admin-table">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Client</th>
                            <th>Stylist</th>
                            <th>Services</th>
                            <th>Date</th>
                            <th>Time</th>
                            <th>Status</th>
                            <th>Promo</th>
                            <th>Created By</th>
                            <th>Details</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!$appointments): ?>
                            <tr><td colspan="10">No appointments found for the selected filters.</td></tr>
                        <?php endif; ?>

                        <?php foreach ($appointments as $appointment): ?>
                            <?php
                            $clientName = trim($appointment['fname'] . ' ' . $appointment['lname']);
                            $statusClass = appointment_status_class($appointment['status']);
                            $lateState = appointment_late_state($appointment, $staffNow, $autoNoShowGraceMinutes);
                            ?>
                            <tr>
                                <td>#<?= e((string) $appointment['appointment_id']) ?></td>
                                <td>
                                    <strong><?= e($clientName) ?></strong>
                                    <span class="form-note"><?= e($appointment['client_phone']) ?></span>
                                </td>
                                <td><?= e($appointment['stylist_name']) ?></td>
                                <td><?= e($appointment['service_names']) ?></td>
                                <td><?= e(format_staff_date($appointment['appointment_date'])) ?></td>
                                <td><?= e(format_staff_time($appointment['start_time']) . ' - ' . format_staff_time($appointment['end_time'])) ?></td>
                                <td>
                                    <span class="status-chip <?= e($statusClass) ?>"><?= e($appointment['status']) ?></span>
                                    <?php if ($lateState === 'late'): ?>
                                        <span class="status-chip late" title="Client has not been checked in yet.">Late</span>
                                    <?php elseif ($lateState === 'grace'): ?>
                                        <span class="status-chip gracepassed" title="Client has not been checked in yet.">Grace Period Passed</span>
                                    <?php endif; ?>
                                </td>
                                <td><?= e($appointment['promo_name'] ?: '-') ?></td>
                                <td><?= e(ucfirst($appointment['created_by'])) ?></td>
                                <td>
                                    <button class="client-btn pale-btn appointment-detail-button" type="button" data-target="appointment-detail-<?= e((string) $appointment['appointment_id']) ?>">
                                        View Details
                                    </button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </article>

        <div id="appointmentDetailModal" class="modal-backdrop" hidden>
            <article class="client-card modal-card appointment-detail-modal">
                <div class="section-header-row">
                    <h2>Appointment Details</h2>
                    <button id="closeAppointmentDetailModal" class="client-btn outline-btn" type="button">Close</button>
                </div>

                <?php foreach ($appointments as $appointment): ?>
                    <?php
                    $clientName = trim($appointment['fname'] . ' ' . $appointment['lname']);
                    $serviceItems = appointment_services_list($appointment['service_details']);
                    $serviceMinutes = (int) $appointment['total_service_minutes'];
                    $bufferMinutes = (int) $appointment['buffer_minutes'];
                    $totalMinutes = $serviceMinutes + $bufferMinutes;
                    $showAllergies = (int) $appointment['allergies_consent'] === 1 && trim((string) $appointment['allergies_text']) !== '';
                    $appointmentServiceIds = array_filter(array_map('intval', explode(',', (string) $appointment['service_ids'])));
                    $eligibleStylists = booking_get_eligible_stylists($pdo, $appointmentServiceIds);
                    $lateState = appointment_late_state($appointment, $staffNow, $autoNoShowGraceMinutes);
                    $actionAvailability = appointment_staff_action_availability($pdo, $appointment, $staffNow);
                    ?>
                    <section id="appointment-detail-<?= e((string) $appointment['appointment_id']) ?>" class="appointment-detail-panel" hidden>
                        <div class="appointment-detail-heading">
                            <span class="status-chip <?= e(appointment_status_class($appointment['status'])) ?>"><?= e($appointment['status']) ?></span>
                            <?php if ($lateState === 'late'): ?>
                                <span class="status-chip late" title="Client has not been checked in yet.">Late</span>
                            <?php elseif ($lateState === 'grace'): ?>
                                <span class="status-chip gracepassed" title="Client has not been checked in yet.">Grace Period Passed</span>
                            <?php endif; ?>
                            <p>Appointment #<?= e((string) $appointment['appointment_id']) ?></p>
                            <h3><?= e($clientName) ?></h3>
                            <p><?= e(format_staff_date($appointment['appointment_date'])) ?>, <?= e(format_staff_time($appointment['start_time'])) ?> - <?= e(format_staff_time($appointment['end_time'])) ?></p>
                        </div>

                        <dl class="detail-grid appointment-detail-grid">
                            <dt>Client Phone</dt><dd><?= e($appointment['client_phone']) ?></dd>
                            <dt>Client Email</dt><dd><?= e($appointment['client_email']) ?></dd>
                            <dt>Allergies</dt><dd><?= e($showAllergies ? $appointment['allergies_text'] : 'Not shown or no consent recorded') ?></dd>
                            <dt>Stylist</dt><dd><?= e($appointment['stylist_name'] . ' - ' . $appointment['stylist_level']) ?></dd>
                            <dt>Services</dt>
                            <dd>
                                <?php if (!$serviceItems): ?>
                                    -
                                <?php else: ?>
                                    <ul class="compact-list">
                                        <?php foreach ($serviceItems as $serviceItem): ?>
                                            <li><?= e($serviceItem) ?></li>
                                        <?php endforeach; ?>
                                    </ul>
                                <?php endif; ?>
                            </dd>
                            <dt>Estimated Service Duration</dt><dd><?= e((string) $serviceMinutes) ?> min</dd>
                            <dt>Buffer</dt><dd><?= e((string) $bufferMinutes) ?> min</dd>
                            <dt>Total Appointment Duration</dt><dd><?= e((string) $totalMinutes) ?> min</dd>
                            <dt>Actual Check-In</dt><dd><?= e(format_staff_datetime($appointment['check_in_time'] ?? null)) ?></dd>
                            <dt>Actual Check-Out</dt><dd><?= e(format_staff_datetime($appointment['check_out_time'] ?? null)) ?></dd>
                            <dt>Promo Tag</dt><dd><?= e($appointment['promo_name'] ?: '-') ?></dd>
                            <dt>Created By</dt><dd><?= e(ucfirst($appointment['created_by'])) ?></dd>
                            <dt>Created At</dt><dd><?= e(format_staff_datetime($appointment['created_at'])) ?></dd>
                            <dt>Updated At</dt><dd><?= e(format_staff_datetime($appointment['updated_at'])) ?></dd>
                            <?php if ($appointment['status'] === 'Cancelled'): ?>
                                <dt>Cancellation Reason</dt><dd><?= e($appointment['cancellation_reason'] ?: '-') ?></dd>
                            <?php endif; ?>
                        </dl>

                        <div class="appointment-action-buttons">
                            <?php if ($actionAvailability['can_check_in']): ?>
                                <button class="client-btn pale-btn appointment-action-button" type="button" data-action-target="action-check-in-<?= e((string) $appointment['appointment_id']) ?>">Check-In</button>
                            <?php endif; ?>
                            <?php if ($actionAvailability['can_mark_no_show']): ?>
                                <button class="client-btn danger-soft-btn appointment-action-button" type="button" data-action-target="action-no-show-<?= e((string) $appointment['appointment_id']) ?>">Mark No-Show</button>
                            <?php endif; ?>
                            <?php if ($actionAvailability['can_check_out']): ?>
                                <button class="client-btn pale-btn appointment-action-button" type="button" data-action-target="action-check-out-<?= e((string) $appointment['appointment_id']) ?>">Check-Out</button>
                            <?php endif; ?>
                            <?php if ($actionAvailability['can_complete']): ?>
                                <button class="client-btn pale-btn appointment-action-button" type="button" data-action-target="action-complete-<?= e((string) $appointment['appointment_id']) ?>">Complete Appointment</button>
                            <?php endif; ?>
                            <?php if ($actionAvailability['can_reschedule']): ?>
                                <button class="client-btn pale-btn appointment-action-button" type="button" data-action-target="action-reschedule-<?= e((string) $appointment['appointment_id']) ?>">Reschedule</button>
                            <?php endif; ?>
                            <button class="client-btn pale-btn appointment-action-button" type="button" data-action-target="action-promo-<?= e((string) $appointment['appointment_id']) ?>">Update Promo</button>
                            <?php if ($actionAvailability['can_cancel']): ?>
                                <button class="client-btn danger-soft-btn appointment-action-button" type="button" data-action-target="action-cancel-<?= e((string) $appointment['appointment_id']) ?>">Cancel</button>
                            <?php endif; ?>
                        </div>
                        <?php if ($actionAvailability['check_in_note'] !== '' || $actionAvailability['no_show_note'] !== ''): ?>
                            <p class="form-note"><?= e(trim($actionAvailability['check_in_note'] . ' ' . $actionAvailability['no_show_note'])) ?></p>
                        <?php endif; ?>

                        <div class="appointment-action-grid">
                            <?php if ($actionAvailability['can_check_in']): ?>
                                <section id="action-check-in-<?= e((string) $appointment['appointment_id']) ?>" class="appointment-action-card process-card">
                                    <h3>Check-In</h3>
                                    <p class="form-note">Record the client's actual arrival/start time and move this appointment to Checked-In.</p>
                                    <form class="client-form" method="post" action="<?= e($_SERVER['REQUEST_URI'] ?? app_url('staff_appointments.php')) ?>">
                                        <input type="hidden" name="action" value="check_in">
                                        <input type="hidden" name="appointment_id" value="<?= e((string) $appointment['appointment_id']) ?>">
                                        <button class="client-btn process-action-button" type="submit" data-confirm-message="Check in this appointment?">Confirm Check-In</button>
                                    </form>
                                </section>
                            <?php endif; ?>

                            <?php if ($actionAvailability['can_check_out']): ?>
                                <section id="action-check-out-<?= e((string) $appointment['appointment_id']) ?>" class="appointment-action-card process-card">
                                    <h3>Check-Out</h3>
                                    <p class="form-note">Record the actual service end time and move this appointment to Checked-Out.</p>
                                    <form class="client-form" method="post" action="<?= e($_SERVER['REQUEST_URI'] ?? app_url('staff_appointments.php')) ?>">
                                        <input type="hidden" name="action" value="check_out">
                                        <input type="hidden" name="appointment_id" value="<?= e((string) $appointment['appointment_id']) ?>">
                                        <button class="client-btn process-action-button" type="submit" data-confirm-message="Check out this appointment?">Confirm Check-Out</button>
                                    </form>
                                </section>
                            <?php endif; ?>

                            <?php if ($actionAvailability['can_complete']): ?>
                                <section id="action-complete-<?= e((string) $appointment['appointment_id']) ?>" class="appointment-action-card process-card">
                                    <h3>Complete Appointment</h3>
                                    <p class="form-note">Finish the appointment and award reward points based on the attached services.</p>
                                    <form class="client-form" method="post" action="<?= e($_SERVER['REQUEST_URI'] ?? app_url('staff_appointments.php')) ?>">
                                        <input type="hidden" name="action" value="complete_appointment">
                                        <input type="hidden" name="appointment_id" value="<?= e((string) $appointment['appointment_id']) ?>">
                                        <button class="client-btn process-action-button" type="submit" data-confirm-message="Complete this appointment and award rewards?">Confirm Completion</button>
                                    </form>
                                </section>
                            <?php endif; ?>

                            <?php if ($actionAvailability['can_mark_no_show']): ?>
                                <section id="action-no-show-<?= e((string) $appointment['appointment_id']) ?>" class="appointment-action-card danger-zone">
                                    <h3>Mark No-Show</h3>
                                    <p class="form-note">This increases the client's no-show count and may reset reward points based on the configured threshold.</p>
                                    <form class="client-form" method="post" action="<?= e($_SERVER['REQUEST_URI'] ?? app_url('staff_appointments.php')) ?>">
                                        <input type="hidden" name="action" value="mark_no_show">
                                        <input type="hidden" name="appointment_id" value="<?= e((string) $appointment['appointment_id']) ?>">
                                        <button class="client-btn danger-soft-btn process-action-button" type="submit" data-confirm-message="Mark this appointment as no-show?">Confirm No-Show</button>
                                    </form>
                                </section>
                            <?php endif; ?>

                            <?php if ($actionAvailability['can_reschedule']): ?>
                            <section id="action-reschedule-<?= e((string) $appointment['appointment_id']) ?>" class="appointment-action-card reschedule-card">
                                <h3>Reschedule Appointment</h3>
                                <p class="form-note">
                                    Current: <?= e($appointment['stylist_name']) ?>, <?= e(format_staff_date($appointment['appointment_date'])) ?>,
                                    <?= e(format_staff_time($appointment['start_time'])) ?> - <?= e(format_staff_time($appointment['end_time'])) ?>
                                </p>

                                <?php if ($appointment['status'] !== 'Confirmed'): ?>
                                    <p class="form-note">Only confirmed appointments can be rescheduled.</p>
                                <?php elseif (!$eligibleStylists): ?>
                                    <p class="form-note">No active stylist is currently capable of all services for this appointment.</p>
                                <?php else: ?>
                                    <form class="client-form reschedule-form" method="post" action="<?= e($_SERVER['REQUEST_URI'] ?? app_url('staff_appointments.php')) ?>" data-appointment-id="<?= e((string) $appointment['appointment_id']) ?>">
                                        <input type="hidden" name="action" value="reschedule_appointment">
                                        <input type="hidden" name="appointment_id" value="<?= e((string) $appointment['appointment_id']) ?>">
                                        <input class="reschedule-start-time" type="hidden" name="start_time" value="">

                                        <label>
                                            <span>Stylist</span>
                                            <select class="reschedule-stylist" name="stylist_id" required>
                                                <?php foreach ($eligibleStylists as $stylist): ?>
                                                    <option value="<?= e((string) $stylist['stylist_id']) ?>" <?= (int) $appointment['stylist_id'] === (int) $stylist['stylist_id'] ? 'selected' : '' ?>>
                                                        <?= e($stylist['display_name'] . ' - ' . $stylist['level']) ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </label>

                                        <label>
                                            <span>New Date</span>
                                            <input class="reschedule-date" type="date" name="appointment_date" min="<?= e($today) ?>" max="<?= e($maxBookableDate) ?>" value="<?= e($appointment['appointment_date']) ?>" required>
                                        </label>

                                        <button class="client-btn outline-btn load-reschedule-slots" type="button">Load Available Times</button>
                                        <p class="form-note reschedule-message">Choose a stylist and date, then load available times.</p>
                                        <div class="reschedule-slots time-slot-grid"></div>

                                        <button class="client-btn reschedule-submit" type="submit" disabled>Save Reschedule</button>
                                    </form>
                                <?php endif; ?>
                            </section>
                            <?php endif; ?>

                            <section id="action-promo-<?= e((string) $appointment['appointment_id']) ?>" class="appointment-action-card">
                                <h3>Update Promo Tag</h3>
                                <p class="form-note">Promo tags are for reporting only. This does not apply discounts or payments.</p>
                                <form class="client-form" method="post" action="<?= e($_SERVER['REQUEST_URI'] ?? app_url('staff_appointments.php')) ?>">
                                    <input type="hidden" name="action" value="update_promo">
                                    <input type="hidden" name="appointment_id" value="<?= e((string) $appointment['appointment_id']) ?>">

                                    <label>
                                        <span>Promo Tag</span>
                                        <select name="promo_id">
                                            <option value="0">No promo tag</option>
                                            <?php foreach ($activePromos as $promo): ?>
                                                <option value="<?= e((string) $promo['promo_id']) ?>" <?= (int) ($appointment['promo_id'] ?? 0) === (int) $promo['promo_id'] ? 'selected' : '' ?>>
                                                    <?= e($promo['promo_name']) ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </label>

                                    <button class="client-btn" type="submit">Save Promo Tag</button>
                                </form>
                            </section>

                            <?php if ($actionAvailability['can_cancel']): ?>
                            <section id="action-cancel-<?= e((string) $appointment['appointment_id']) ?>" class="appointment-action-card danger-zone">
                                <h3>Cancel Appointment</h3>
                                <?php if (in_array($appointment['status'], ['Cancelled', 'Completed', 'No-Show'], true)): ?>
                                    <p class="form-note">This appointment cannot be cancelled because its current status is <?= e($appointment['status']) ?>.</p>
                                <?php else: ?>
                                    <p class="form-note">A cancellation reason is required for reports. Notification jobs will be queued for this appointment.</p>
                                    <form class="client-form" method="post" action="<?= e($_SERVER['REQUEST_URI'] ?? app_url('staff_appointments.php')) ?>">
                                        <input type="hidden" name="action" value="cancel_appointment">
                                        <input type="hidden" name="appointment_id" value="<?= e((string) $appointment['appointment_id']) ?>">

                                        <label>
                                            <span>Cancellation Reason</span>
                                            <textarea name="cancellation_reason" rows="3" required></textarea>
                                        </label>

                                        <button class="client-btn danger-soft-btn cancel-appointment-button" type="submit">Cancel Appointment</button>
                                    </form>
                                <?php endif; ?>
                            </section>
                            <?php endif; ?>
                        </div>
                    </section>
                <?php endforeach; ?>
            </article>
        </div>

        <div id="appointmentActionModal" class="modal-backdrop" hidden>
            <article class="client-card modal-card appointment-action-modal">
                <div class="section-header-row">
                    <h2 id="appointmentActionModalTitle">Appointment Action</h2>
                    <button id="closeAppointmentActionModal" class="client-btn outline-btn" type="button">Close</button>
                </div>
                <div id="appointmentActionModalBody"></div>
            </article>
        </div>

        <div id="rescheduleSuccessModal" class="modal-backdrop" <?= $successAction !== '' ? '' : 'hidden' ?>>
            <article class="client-card modal-card appointment-success-modal">
                <h2><?= e($successPopupTitle) ?></h2>
                <p><?= e($successPopupMessage) ?></p>
                <button id="closeRescheduleSuccessModal" class="client-btn" type="button">OK</button>
            </article>
        </div>
    </section>
</div>

<script>
const appointmentDetailModal = document.getElementById('appointmentDetailModal');
const closeAppointmentDetailModal = document.getElementById('closeAppointmentDetailModal');
const appointmentActionModal = document.getElementById('appointmentActionModal');
const appointmentActionModalBody = document.getElementById('appointmentActionModalBody');
const appointmentActionModalTitle = document.getElementById('appointmentActionModalTitle');
const closeAppointmentActionModal = document.getElementById('closeAppointmentActionModal');
const rescheduleSuccessModal = document.getElementById('rescheduleSuccessModal');
const closeRescheduleSuccessModal = document.getElementById('closeRescheduleSuccessModal');
let activeActionCard = null;
let activeActionPlaceholder = null;

function closeAppointmentDetails() {
    closeAppointmentAction();
    if (appointmentDetailModal) {
        appointmentDetailModal.hidden = true;
    }
}

function closeAppointmentAction() {
    if (activeActionCard && activeActionPlaceholder) {
        activeActionPlaceholder.parentNode.insertBefore(activeActionCard, activeActionPlaceholder);
        activeActionPlaceholder.remove();
    }

    activeActionCard = null;
    activeActionPlaceholder = null;

    if (appointmentActionModal) {
        appointmentActionModal.hidden = true;
    }
}

document.querySelectorAll('.appointment-detail-button').forEach(function (button) {
    button.addEventListener('click', function () {
        closeAppointmentAction();
        const targetId = button.dataset.target;
        document.querySelectorAll('.appointment-detail-panel').forEach(function (panel) {
            panel.hidden = panel.id !== targetId;
        });

        if (appointmentDetailModal) {
            appointmentDetailModal.hidden = false;
        }
    });
});

document.querySelectorAll('.appointment-action-button').forEach(function (button) {
    button.addEventListener('click', function () {
        const actionCard = document.getElementById(button.dataset.actionTarget);
        if (!actionCard || !appointmentActionModal || !appointmentActionModalBody) {
            return;
        }

        closeAppointmentAction();
        activeActionPlaceholder = document.createComment('appointment action placeholder');
        actionCard.parentNode.insertBefore(activeActionPlaceholder, actionCard);
        activeActionCard = actionCard;
        appointmentActionModalTitle.textContent = actionCard.querySelector('h3') ? actionCard.querySelector('h3').textContent : 'Appointment Action';
        appointmentActionModalBody.appendChild(actionCard);
        appointmentActionModal.hidden = false;
    });
});

document.querySelectorAll('.reschedule-form').forEach(function (form) {
    const stylistSelect = form.querySelector('.reschedule-stylist');
    const dateInput = form.querySelector('.reschedule-date');
    const startTimeInput = form.querySelector('.reschedule-start-time');
    const loadButton = form.querySelector('.load-reschedule-slots');
    const slotsContainer = form.querySelector('.reschedule-slots');
    const message = form.querySelector('.reschedule-message');
    const submitButton = form.querySelector('.reschedule-submit');

    function resetSelectedSlot() {
        startTimeInput.value = '';
        submitButton.disabled = true;
        slotsContainer.innerHTML = '';
    }

    function setMessage(text) {
        message.textContent = text;
    }

    stylistSelect.addEventListener('change', resetSelectedSlot);
    dateInput.addEventListener('change', resetSelectedSlot);

    loadButton.addEventListener('click', function () {
        resetSelectedSlot();
        setMessage('Loading available times...');

        const params = new URLSearchParams({
            appointment_id: form.dataset.appointmentId,
            stylist_id: stylistSelect.value,
            appointment_date: dateInput.value
        });

        fetch('<?= e(app_url('staff_get_reschedule_slots.php')) ?>?' + params.toString(), {
            headers: { 'Accept': 'application/json' }
        })
            .then(function (response) {
                return response.json();
            })
            .then(function (data) {
                setMessage(data.message || 'Available times loaded.');

                if (!data.success || !data.slots || data.slots.length === 0) {
                    return;
                }

                data.slots.forEach(function (slot) {
                    const slotButton = document.createElement('button');
                    slotButton.type = 'button';
                    slotButton.className = 'time-slot-button';
                    slotButton.textContent = slot.label;
                    slotButton.addEventListener('click', function () {
                        form.querySelectorAll('.time-slot-button').forEach(function (button) {
                            button.classList.remove('is-selected');
                        });
                        slotButton.classList.add('is-selected');
                        startTimeInput.value = slot.start_time;
                        submitButton.disabled = false;
                        setMessage('Selected time: ' + slot.label);
                    });
                    slotsContainer.appendChild(slotButton);
                });
            })
            .catch(function () {
                setMessage('Available times could not be loaded.');
            });
    });
});

document.querySelectorAll('.cancel-appointment-button').forEach(function (button) {
    button.addEventListener('click', function (event) {
        if (!confirm('Cancel this appointment? This cannot be undone from this page.')) {
            event.preventDefault();
        }
    });
});

document.querySelectorAll('.process-action-button').forEach(function (button) {
    button.addEventListener('click', function (event) {
        const message = button.dataset.confirmMessage || 'Continue with this appointment action?';
        if (!confirm(message)) {
            event.preventDefault();
        }
    });
});

if (closeAppointmentDetailModal) {
    closeAppointmentDetailModal.addEventListener('click', closeAppointmentDetails);
}

if (closeAppointmentActionModal) {
    closeAppointmentActionModal.addEventListener('click', closeAppointmentAction);
}

if (appointmentDetailModal) {
    appointmentDetailModal.addEventListener('click', function (event) {
        if (event.target === appointmentDetailModal) {
            closeAppointmentDetails();
        }
    });
}

if (appointmentActionModal) {
    appointmentActionModal.addEventListener('click', function (event) {
        if (event.target === appointmentActionModal) {
            closeAppointmentAction();
        }
    });
}

if (closeRescheduleSuccessModal && rescheduleSuccessModal) {
    closeRescheduleSuccessModal.addEventListener('click', function () {
        rescheduleSuccessModal.hidden = true;
    });
}

if (rescheduleSuccessModal) {
    rescheduleSuccessModal.addEventListener('click', function (event) {
        if (event.target === rescheduleSuccessModal) {
            rescheduleSuccessModal.hidden = true;
        }
    });
}

document.addEventListener('keydown', function (event) {
    if (event.key === 'Escape') {
        if (rescheduleSuccessModal && !rescheduleSuccessModal.hidden) {
            rescheduleSuccessModal.hidden = true;
        } else if (appointmentActionModal && !appointmentActionModal.hidden) {
            closeAppointmentAction();
        } else {
            closeAppointmentDetails();
        }
    }
});
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
