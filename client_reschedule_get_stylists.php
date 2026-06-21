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
$restrictedHours = max(0, client_setting_int($pdo, 'client_cancel_reschedule_hours', 48));
$eligibility = client_reschedule_validate_appointment($pdo, $clientId, $appointmentId, $restrictedHours);

if (!$eligibility['success']) {
    client_reschedule_json(false, $eligibility['message'], ['stylists' => []]);
}

$serviceIds = client_reschedule_service_ids_from_request();
$serviceData = client_reschedule_fetch_active_services($pdo, $serviceIds);

if (!$serviceData['success']) {
    client_reschedule_json(false, $serviceData['message'], ['stylists' => []]);
}

$stylists = booking_get_eligible_stylists($pdo, $serviceData['service_ids']);

client_reschedule_json(true, 'Eligible stylists loaded.', [
    'stylists' => array_map(static function (array $stylist): array {
        return [
            'stylist_id' => (int) $stylist['stylist_id'],
            'display_name' => $stylist['display_name'],
            'level' => $stylist['level'],
        ];
    }, $stylists),
]);
