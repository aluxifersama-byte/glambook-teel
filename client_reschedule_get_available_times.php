<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/client_appointments.php';
require_once __DIR__ . '/includes/booking_availability.php';
require_once __DIR__ . '/includes/client_reschedule.php';

date_default_timezone_set('Asia/Manila');
require_role('client');

$pdo = get_db_connection();
$clientId = current_user_id();
$appointmentId = (int) ($_GET['appointment_id'] ?? $_POST['appointment_id'] ?? 0);
$stylistId = (int) ($_GET['stylist_id'] ?? $_POST['stylist_id'] ?? 0);
$appointmentDate = trim((string) ($_GET['appointment_date'] ?? $_POST['appointment_date'] ?? ''));
$restrictedHours = max(0, client_setting_int($pdo, 'client_cancel_reschedule_hours', 48));
$eligibility = client_reschedule_validate_appointment($pdo, $clientId, $appointmentId, $restrictedHours);

if (!$eligibility['success']) {
    client_reschedule_json(false, $eligibility['message'], [
        'slots' => [],
        'total_duration_minutes' => 0,
        'buffer_minutes' => 0,
    ]);
}

$serviceIds = client_reschedule_service_ids_from_request();
$serviceData = client_reschedule_fetch_active_services($pdo, $serviceIds);

if (!$serviceData['success']) {
    client_reschedule_json(false, $serviceData['message'], [
        'slots' => [],
        'total_duration_minutes' => 0,
        'buffer_minutes' => 0,
    ]);
}

$validation = booking_validate_reschedule_slot(
    $pdo,
    $appointmentId,
    $stylistId,
    $appointmentDate,
    '00:00:00',
    $serviceData['service_ids'],
    $serviceData['service_minutes']
);

$slots = [];
if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $appointmentDate) && $stylistId > 0) {
    $slots = booking_generate_reschedule_slots(
        $pdo,
        $appointmentId,
        $stylistId,
        $appointmentDate,
        $serviceData['service_ids'],
        $serviceData['service_minutes']
    );
}

$bufferMinutes = booking_setting_int($pdo, 'default_buffer_minutes', 10);
$totalDuration = $serviceData['service_minutes'] + $bufferMinutes;

if (!$slots) {
    $message = $validation['message'] === 'Selected time does not meet the lead-time rule.'
        ? 'No available times for this date. Please choose another date.'
        : 'No available times for this date. Please choose another date.';
    client_reschedule_json(false, $message, [
        'slots' => [],
        'total_duration_minutes' => $totalDuration,
        'buffer_minutes' => $bufferMinutes,
    ]);
}

$slotRows = [];
foreach ($slots as $slot) {
    $start = new DateTimeImmutable($appointmentDate . ' ' . $slot['start_time'], new DateTimeZone('Asia/Manila'));
    $end = $start->modify('+' . $totalDuration . ' minutes');
    $slotRows[] = [
        'start_time' => $slot['start_time'],
        'end_time' => $end->format('H:i:s'),
        'display_label' => $slot['label'] . ' - ' . $end->format('g:i A'),
    ];
}

client_reschedule_json(true, 'Available times loaded.', [
    'slots' => $slotRows,
    'total_duration_minutes' => $totalDuration,
    'buffer_minutes' => $bufferMinutes,
]);
