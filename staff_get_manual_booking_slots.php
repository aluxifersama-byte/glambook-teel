<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/booking_availability.php';

header('Content-Type: application/json');

try {
    require_role(['admin', 'receptionist']);
    date_default_timezone_set('Asia/Manila');

    $pdo = get_db_connection();
    $rawServiceIds = $_GET['service_ids'] ?? [];
    if (!is_array($rawServiceIds)) {
        $rawServiceIds = explode(',', (string) $rawServiceIds);
    }

    $serviceIds = array_values(array_unique(array_filter(array_map('intval', $rawServiceIds), static function ($id) {
        return $id > 0;
    })));
    $stylistId = (int) ($_GET['stylist_id'] ?? 0);
    $appointmentDate = trim((string) ($_GET['appointment_date'] ?? ''));

    if (empty($serviceIds)) {
        echo json_encode([
            'success' => false,
            'message' => 'Please choose at least one service first.',
            'slots' => [],
        ]);
        exit;
    }

    if ($stylistId <= 0 || $appointmentDate === '') {
        echo json_encode([
            'success' => false,
            'message' => 'Please choose a stylist and appointment date.',
            'slots' => [],
        ]);
        exit;
    }

    $serviceData = booking_fetch_active_services($pdo, $serviceIds);
    if (count($serviceData['service_ids']) !== count($serviceIds)) {
        echo json_encode([
            'success' => false,
            'message' => 'One or more selected services are no longer active.',
            'slots' => [],
        ]);
        exit;
    }

    $slots = booking_generate_reschedule_slots(
        $pdo,
        0,
        $stylistId,
        $appointmentDate,
        $serviceData['service_ids'],
        $serviceData['service_minutes'],
        true
    );

    $bufferMinutes = booking_setting_int($pdo, 'default_buffer_minutes', 10);
    $totalDurationMinutes = $serviceData['service_minutes'] + $bufferMinutes;

    echo json_encode([
        'success' => !empty($slots),
        'message' => !empty($slots) ? 'Available slots loaded.' : 'No available slots exist for this date.',
        'slots' => $slots,
        'service_minutes' => $serviceData['service_minutes'],
        'buffer_minutes' => $bufferMinutes,
        'total_duration_minutes' => $totalDurationMinutes,
    ]);
} catch (Throwable $e) {
    echo json_encode([
        'success' => false,
        'message' => 'Unable to load slots right now. Please try again.',
        'slots' => [],
    ]);
}
