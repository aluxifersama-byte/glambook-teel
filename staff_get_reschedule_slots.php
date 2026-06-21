<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/booking_availability.php';

require_role(['admin', 'receptionist']);
date_default_timezone_set('Asia/Manila');

header('Content-Type: application/json');

$pdo = get_db_connection();
$appointmentId = (int) ($_GET['appointment_id'] ?? 0);
$stylistId = (int) ($_GET['stylist_id'] ?? 0);
$appointmentDate = trim($_GET['appointment_date'] ?? '');

try {
    $appointmentStmt = $pdo->prepare(
        "SELECT appointment_id, status
         FROM appointments
         WHERE appointment_id = :appointment_id
         LIMIT 1"
    );
    $appointmentStmt->execute(['appointment_id' => $appointmentId]);
    $appointment = $appointmentStmt->fetch();

    if (!$appointment) {
        echo json_encode(['success' => false, 'message' => 'Appointment record was not found.', 'slots' => []]);
        exit;
    }

    if ($appointment['status'] !== 'Confirmed') {
        echo json_encode(['success' => false, 'message' => 'Only confirmed appointments can be rescheduled.', 'slots' => []]);
        exit;
    }

    $serviceData = booking_fetch_appointment_services($pdo, $appointmentId);
    $slots = booking_generate_reschedule_slots(
        $pdo,
        $appointmentId,
        $stylistId,
        $appointmentDate,
        $serviceData['service_ids'],
        $serviceData['service_minutes']
    );

    echo json_encode([
        'success' => true,
        'message' => $slots ? 'Available slots loaded.' : 'No available slots for this stylist and date.',
        'slots' => $slots,
        'service_minutes' => $serviceData['service_minutes'],
        'buffer_minutes' => booking_setting_int($pdo, 'default_buffer_minutes', 10),
        'total_duration_minutes' => $serviceData['service_minutes'] + booking_setting_int($pdo, 'default_buffer_minutes', 10),
    ]);
} catch (PDOException $exception) {
    echo json_encode(['success' => false, 'message' => 'Available slots could not be loaded.', 'slots' => []]);
}
