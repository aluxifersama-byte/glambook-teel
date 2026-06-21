<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/notification_jobs.php';

date_default_timezone_set('Asia/Manila');
require_role('client');

header('Content-Type: application/json');

function booking_save_response(bool $success, string $message, array $extra = []): void
{
    echo json_encode(array_merge([
        'success' => $success,
        'message' => $message,
    ], $extra));
    exit;
}

function booking_save_time_to_minutes(string $time): int
{
    [$hours, $minutes] = array_map('intval', explode(':', substr($time, 0, 5)));

    return ($hours * 60) + $minutes;
}

function booking_save_minutes_to_time(int $minutes): string
{
    return sprintf('%02d:%02d:00', intdiv($minutes, 60), $minutes % 60);
}

function booking_save_date_time(string $date, string $time): DateTimeImmutable
{
    return new DateTimeImmutable($date . ' ' . substr($time, 0, 5), new DateTimeZone('Asia/Manila'));
}

function booking_save_settings(PDO $pdo): array
{
    $keys = [
        'booking_window_days',
        'same_day_cutoff_hours',
        'minimum_lead_time_hours',
        'default_buffer_minutes',
    ];
    $placeholders = implode(',', array_fill(0, count($keys), '?'));
    $stmt = $pdo->prepare(
        "SELECT setting_key, setting_value
         FROM system_settings
         WHERE setting_key IN ({$placeholders})"
    );
    $stmt->execute($keys);

    $settings = [
        'booking_window_days' => 30,
        'same_day_cutoff_hours' => 3,
        'minimum_lead_time_hours' => 1,
        'default_buffer_minutes' => 10,
    ];

    foreach ($stmt->fetchAll() as $row) {
        $settings[$row['setting_key']] = max(0, (int) $row['setting_value']);
    }

    $settings['booking_window_days'] = max(1, $settings['booking_window_days']);

    return $settings;
}

function booking_save_audit(PDO $pdo, int $appointmentId, array $summary): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO audit_logs (user_id, action_type, entity_type, entity_id, old_value, new_value)
         VALUES (:user_id, :action_type, :entity_type, :entity_id, :old_value, :new_value)'
    );

    $stmt->execute([
        'user_id' => current_user_id(),
        'action_type' => 'create_booking',
        'entity_type' => 'appointments',
        'entity_id' => $appointmentId,
        'old_value' => null,
        'new_value' => json_encode($summary),
    ]);
}

$pdo = get_db_connection();
$clientId = current_user_id();
$serviceIds = $_POST['services'] ?? [];
$serviceIds = is_array($serviceIds) ? $serviceIds : [$serviceIds];
$serviceIds = array_values(array_unique(array_filter(array_map('intval', $serviceIds))));
$stylistId = (int) ($_POST['stylist_id'] ?? 0);
$appointmentDate = trim($_POST['appointment_date'] ?? '');
$startTime = trim($_POST['start_time'] ?? '');

if ($clientId === null) {
    booking_save_response(false, 'Please log in before booking an appointment.');
}

if (!$serviceIds || $stylistId <= 0 || $appointmentDate === '' || $startTime === '') {
    booking_save_response(false, 'Please complete services, stylist, date, and time before confirming.');
}

if (count($serviceIds) > 3) {
    booking_save_response(false, 'You can select up to 3 services only.');
}

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $appointmentDate) || !preg_match('/^\d{2}:\d{2}$/', $startTime)) {
    booking_save_response(false, 'Please choose a valid date and time.');
}

try {
    $settings = booking_save_settings($pdo);
    $bufferMinutes = $settings['default_buffer_minutes'];
    $today = new DateTimeImmutable('today', new DateTimeZone('Asia/Manila'));
    $selectedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $appointmentDate, new DateTimeZone('Asia/Manila'));

    if (!$selectedDate || $selectedDate->format('Y-m-d') !== $appointmentDate) {
        booking_save_response(false, 'Please choose a valid appointment date.');
    }

    if ($selectedDate < $today) {
        booking_save_response(false, 'Past dates cannot be booked.');
    }

    if ($selectedDate > $today->modify('+' . $settings['booking_window_days'] . ' days')) {
        booking_save_response(false, 'Please choose a date within the booking window.');
    }

    $pdo->beginTransaction();

    $stmt = $pdo->prepare('SELECT client_id FROM client_profiles WHERE client_id = :client_id LIMIT 1');
    $stmt->execute(['client_id' => $clientId]);

    if (!$stmt->fetch()) {
        throw new RuntimeException('Only client accounts with a client profile can book appointments.');
    }

    $placeholders = implode(',', array_fill(0, count($serviceIds), '?'));
    $stmt = $pdo->prepare(
        "SELECT service_id, service_name, estimated_duration_minutes, reward_points
         FROM services
         WHERE is_active = 1 AND service_id IN ({$placeholders})"
    );
    $stmt->execute($serviceIds);
    $services = $stmt->fetchAll();

    if (count($services) !== count($serviceIds)) {
        throw new RuntimeException('Selected services must be active services.');
    }

    $serviceDurationMinutes = 0;
    $serviceDurationsById = [];
    $serviceNames = [];

    foreach ($services as $service) {
        $serviceId = (int) $service['service_id'];
        $duration = (int) $service['estimated_duration_minutes'];
        $serviceDurationMinutes += $duration;
        $serviceDurationsById[$serviceId] = $duration;
        $serviceNames[] = $service['service_name'];
    }

    $totalDurationMinutes = $serviceDurationMinutes + $bufferMinutes;
    $startMinutes = booking_save_time_to_minutes($startTime);
    $endTime = booking_save_minutes_to_time($startMinutes + $totalDurationMinutes);
    $proposedStart = booking_save_date_time($appointmentDate, $startTime);
    $proposedEnd = booking_save_date_time($appointmentDate, $endTime);

    $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
    $earliestAllowed = $now->modify('+' . $settings['minimum_lead_time_hours'] . ' hours');
    $sameDayCutoff = $now->modify('+' . $settings['same_day_cutoff_hours'] . ' hours');

    if ($selectedDate->format('Y-m-d') === $today->format('Y-m-d') && $sameDayCutoff > $earliestAllowed) {
        $earliestAllowed = $sameDayCutoff;
    }

    if ($proposedStart < $earliestAllowed) {
        throw new RuntimeException('Selected time is no longer available because of booking lead-time rules.');
    }

    $stmt = $pdo->prepare(
        'SELECT sp.stylist_id, sp.display_name
         FROM stylist_profiles sp
         INNER JOIN users u ON u.user_id = sp.stylist_id
         WHERE sp.stylist_id = :stylist_id
           AND sp.is_active = 1
           AND u.is_active = 1
           AND u.role = "stylist"
         LIMIT 1'
    );
    $stmt->execute(['stylist_id' => $stylistId]);
    $stylist = $stmt->fetch();

    if (!$stylist) {
        throw new RuntimeException('Selected stylist is not active.');
    }

    $capabilityParams = $serviceIds;
    array_unshift($capabilityParams, $stylistId);
    $stmt = $pdo->prepare(
        "SELECT COUNT(DISTINCT service_id)
         FROM stylist_service_capabilities
         WHERE stylist_id = ? AND service_id IN ({$placeholders})"
    );
    $stmt->execute($capabilityParams);

    if ((int) $stmt->fetchColumn() !== count($serviceIds)) {
        throw new RuntimeException('Selected stylist cannot perform all selected services.');
    }

    $dayOfWeek = $selectedDate->format('D');
    $stmt = $pdo->prepare(
        'SELECT start_time, end_time
         FROM salon_operating_hours
         WHERE day_of_week = :day_of_week AND is_active = 1
         LIMIT 1'
    );
    $stmt->execute(['day_of_week' => $dayOfWeek]);
    $salonHours = $stmt->fetch();

    if (!$salonHours) {
        throw new RuntimeException('The salon is closed on this date.');
    }

    $stmt = $pdo->prepare(
        'SELECT start_time, end_time
         FROM stylist_working_hours
         WHERE stylist_id = :stylist_id
           AND day_of_week = :day_of_week
           AND is_active = 1
         ORDER BY start_time'
    );
    $stmt->execute([
        'stylist_id' => $stylistId,
        'day_of_week' => $dayOfWeek,
    ]);
    $stylistHoursRows = $stmt->fetchAll();

    if (!$stylistHoursRows) {
        throw new RuntimeException('The selected stylist is not working on this date.');
    }

    $salonStart = booking_save_time_to_minutes($salonHours['start_time']);
    $salonEnd = booking_save_time_to_minutes($salonHours['end_time']);
    $fitsWorkingWindow = false;

    foreach ($stylistHoursRows as $stylistHours) {
        $windowStart = max($salonStart, booking_save_time_to_minutes($stylistHours['start_time']));
        $windowEnd = min($salonEnd, booking_save_time_to_minutes($stylistHours['end_time']));

        if ($startMinutes >= $windowStart && $startMinutes + $totalDurationMinutes <= $windowEnd) {
            $fitsWorkingWindow = true;
            break;
        }
    }

    if (!$fitsWorkingWindow) {
        throw new RuntimeException('Selected time does not fit salon and stylist working hours.');
    }

    $stmt = $pdo->prepare(
        "SELECT appointment_id
         FROM appointments
         WHERE stylist_id = :stylist_id
           AND appointment_date = :appointment_date
           AND status IN ('Confirmed', 'Checked-In', 'Checked-Out')
           AND :start_time < end_time
           AND :end_time > start_time
         FOR UPDATE"
    );
    $stmt->execute([
        'stylist_id' => $stylistId,
        'appointment_date' => $appointmentDate,
        'start_time' => substr($startTime, 0, 5) . ':00',
        'end_time' => $endTime,
    ]);

    if ($stmt->fetch()) {
        throw new RuntimeException('Selected slot is no longer available. Please choose another time.');
    }

    $stmt = $pdo->prepare(
        'INSERT INTO appointments
         (client_id, stylist_id, appointment_date, start_time, end_time, buffer_minutes, status, promo_tag_id, created_by)
         VALUES
         (:client_id, :stylist_id, :appointment_date, :start_time, :end_time, :buffer_minutes, "Confirmed", NULL, "client")'
    );
    $stmt->execute([
        'client_id' => $clientId,
        'stylist_id' => $stylistId,
        'appointment_date' => $appointmentDate,
        'start_time' => substr($startTime, 0, 5) . ':00',
        'end_time' => $endTime,
        'buffer_minutes' => $bufferMinutes,
    ]);

    $appointmentId = (int) $pdo->lastInsertId();
    $stmt = $pdo->prepare(
        'INSERT INTO appointment_services (appointment_id, service_id, service_duration_minutes)
         VALUES (:appointment_id, :service_id, :service_duration_minutes)'
    );

    foreach ($serviceIds as $serviceId) {
        $stmt->execute([
            'appointment_id' => $appointmentId,
            'service_id' => $serviceId,
            'service_duration_minutes' => $serviceDurationsById[$serviceId],
        ]);
    }

    $summary = [
        'appointment_id' => $appointmentId,
        'client_id' => $clientId,
        'stylist_id' => $stylistId,
        'stylist_name' => $stylist['display_name'],
        'appointment_date' => $appointmentDate,
        'start_time' => substr($startTime, 0, 5) . ':00',
        'end_time' => $endTime,
        'buffer_minutes' => $bufferMinutes,
        'total_duration_minutes' => $totalDurationMinutes,
        'services' => $serviceNames,
        'status' => 'Confirmed',
        'created_by' => 'client',
    ];
    booking_save_audit($pdo, $appointmentId, $summary);
    notification_queue_created($pdo, $appointmentId);

    $pdo->commit();
    booking_save_response(true, 'Booking confirmed successfully.', [
        'appointment_id' => $appointmentId,
    ]);
} catch (RuntimeException $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    booking_save_response(false, $exception->getMessage());
} catch (PDOException $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    booking_save_response(false, 'Booking could not be saved. Please try another slot.');
}
