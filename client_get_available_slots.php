<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

date_default_timezone_set('Asia/Manila');
require_role('client');

header('Content-Type: application/json');

function booking_json_response(bool $success, string $message, array $extra = []): void
{
    echo json_encode(array_merge([
        'success' => $success,
        'message' => $message,
        'slots' => [],
        'total_duration_minutes' => 0,
        'buffer_minutes' => 0,
    ], $extra));
    exit;
}

function booking_minutes_to_time(int $minutes): string
{
    return sprintf('%02d:%02d:00', intdiv($minutes, 60), $minutes % 60);
}

function booking_time_to_minutes(string $time): int
{
    [$hours, $minutes] = array_map('intval', explode(':', substr($time, 0, 5)));

    return ($hours * 60) + $minutes;
}

function booking_load_settings(PDO $pdo): array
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

function booking_date_time(string $date, string $time): DateTimeImmutable
{
    return new DateTimeImmutable($date . ' ' . substr($time, 0, 5), new DateTimeZone('Asia/Manila'));
}

$pdo = get_db_connection();
$settings = booking_load_settings($pdo);
$bufferMinutes = $settings['default_buffer_minutes'];

$serviceIds = $_GET['services'] ?? [];
$serviceIds = is_array($serviceIds) ? $serviceIds : [$serviceIds];
$serviceIds = array_values(array_unique(array_filter(array_map('intval', $serviceIds))));
$stylistId = (int) ($_GET['stylist_id'] ?? 0);
$appointmentDate = trim($_GET['appointment_date'] ?? '');

if (!$serviceIds) {
    booking_json_response(false, 'Please select at least one service.', ['buffer_minutes' => $bufferMinutes]);
}

if (count($serviceIds) > 3) {
    booking_json_response(false, 'You can select up to 3 services only.', ['buffer_minutes' => $bufferMinutes]);
}

if ($stylistId <= 0) {
    booking_json_response(false, 'Please choose a stylist.', ['buffer_minutes' => $bufferMinutes]);
}

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $appointmentDate)) {
    booking_json_response(false, 'Please choose a valid appointment date.', ['buffer_minutes' => $bufferMinutes]);
}

$selectedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $appointmentDate, new DateTimeZone('Asia/Manila'));
if (!$selectedDate || $selectedDate->format('Y-m-d') !== $appointmentDate) {
    booking_json_response(false, 'Please choose a valid appointment date.', ['buffer_minutes' => $bufferMinutes]);
}

$today = new DateTimeImmutable('today', new DateTimeZone('Asia/Manila'));
$maxDate = $today->modify('+' . $settings['booking_window_days'] . ' days');

if ($selectedDate < $today) {
    booking_json_response(false, 'Past dates cannot be booked.', ['buffer_minutes' => $bufferMinutes]);
}

if ($selectedDate > $maxDate) {
    booking_json_response(false, 'Please choose a date within the booking window.', ['buffer_minutes' => $bufferMinutes]);
}

$placeholders = implode(',', array_fill(0, count($serviceIds), '?'));
$stmt = $pdo->prepare(
    "SELECT service_id, estimated_duration_minutes
     FROM services
     WHERE is_active = 1 AND service_id IN ({$placeholders})"
);
$stmt->execute($serviceIds);
$services = $stmt->fetchAll();

if (count($services) !== count($serviceIds)) {
    booking_json_response(false, 'Selected services must be active services.', ['buffer_minutes' => $bufferMinutes]);
}

$serviceDurationMinutes = 0;
foreach ($services as $service) {
    $serviceDurationMinutes += (int) $service['estimated_duration_minutes'];
}

$totalDurationMinutes = $serviceDurationMinutes + $bufferMinutes;

$stmt = $pdo->prepare(
    'SELECT sp.stylist_id
     FROM stylist_profiles sp
     INNER JOIN users u ON u.user_id = sp.stylist_id
     WHERE sp.stylist_id = :stylist_id
       AND sp.is_active = 1
       AND u.is_active = 1
       AND u.role = "stylist"
     LIMIT 1'
);
$stmt->execute(['stylist_id' => $stylistId]);

if (!$stmt->fetch()) {
    booking_json_response(false, 'Selected stylist is not active.', [
        'total_duration_minutes' => $totalDurationMinutes,
        'buffer_minutes' => $bufferMinutes,
    ]);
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
    booking_json_response(false, 'Selected stylist cannot perform all selected services.', [
        'total_duration_minutes' => $totalDurationMinutes,
        'buffer_minutes' => $bufferMinutes,
    ]);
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
    booking_json_response(false, 'The salon is closed on this date.', [
        'total_duration_minutes' => $totalDurationMinutes,
        'buffer_minutes' => $bufferMinutes,
    ]);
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
    booking_json_response(false, 'The selected stylist is not working on this date.', [
        'total_duration_minutes' => $totalDurationMinutes,
        'buffer_minutes' => $bufferMinutes,
    ]);
}

$stmt = $pdo->prepare(
    "SELECT start_time, end_time
     FROM appointments
     WHERE stylist_id = :stylist_id
       AND appointment_date = :appointment_date
       AND status IN ('Confirmed', 'Checked-In', 'Checked-Out')
     ORDER BY start_time"
);
$stmt->execute([
    'stylist_id' => $stylistId,
    'appointment_date' => $appointmentDate,
]);
$appointments = $stmt->fetchAll();

$now = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
$minimumLeadTime = $now->modify('+' . $settings['minimum_lead_time_hours'] . ' hours');
$sameDayCutoffTime = $now->modify('+' . $settings['same_day_cutoff_hours'] . ' hours');
$earliestAllowed = $minimumLeadTime;

if ($selectedDate->format('Y-m-d') === $today->format('Y-m-d') && $sameDayCutoffTime > $earliestAllowed) {
    $earliestAllowed = $sameDayCutoffTime;
}

$salonStart = booking_time_to_minutes($salonHours['start_time']);
$salonEnd = booking_time_to_minutes($salonHours['end_time']);
$slots = [];
$slotStepMinutes = 15;

foreach ($stylistHoursRows as $stylistHours) {
    $windowStart = max($salonStart, booking_time_to_minutes($stylistHours['start_time']));
    $windowEnd = min($salonEnd, booking_time_to_minutes($stylistHours['end_time']));

    if ($windowStart >= $windowEnd) {
        continue;
    }

    for ($start = $windowStart; $start + $totalDurationMinutes <= $windowEnd; $start += $slotStepMinutes) {
        $startTime = booking_minutes_to_time($start);
        $endTime = booking_minutes_to_time($start + $totalDurationMinutes);
        $proposedStart = booking_date_time($appointmentDate, $startTime);
        $proposedEnd = booking_date_time($appointmentDate, $endTime);

        if ($proposedStart < $earliestAllowed) {
            continue;
        }

        $hasOverlap = false;
        foreach ($appointments as $appointment) {
            $existingStart = booking_date_time($appointmentDate, $appointment['start_time']);
            $existingEnd = booking_date_time($appointmentDate, $appointment['end_time']);

            if ($proposedStart < $existingEnd && $proposedEnd > $existingStart) {
                $hasOverlap = true;
                break;
            }
        }

        if (!$hasOverlap) {
            $slots[] = [
                'time' => substr($startTime, 0, 5),
                'label' => $proposedStart->format('g:i A'),
                'end_time' => substr($endTime, 0, 5),
            ];
        }
    }
}

if (!$slots) {
    booking_json_response(false, 'No available slots exist for this date.', [
        'total_duration_minutes' => $totalDurationMinutes,
        'buffer_minutes' => $bufferMinutes,
    ]);
}

booking_json_response(true, 'Available slots loaded.', [
    'slots' => $slots,
    'total_duration_minutes' => $totalDurationMinutes,
    'buffer_minutes' => $bufferMinutes,
]);
