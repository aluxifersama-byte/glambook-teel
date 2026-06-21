<?php

function client_reschedule_service_ids_from_request(string $key = 'service_ids'): array
{
    $values = $_POST[$key] ?? $_GET[$key] ?? $_POST['services'] ?? $_GET['services'] ?? [];
    if (!is_array($values)) {
        $values = explode(',', (string) $values);
    }

    return array_values(array_unique(array_filter(array_map('intval', $values), static function ($id) {
        return $id > 0;
    })));
}

function client_reschedule_fetch_action_appointment(PDO $pdo, int $clientId, int $appointmentId, bool $forUpdate = false): ?array
{
    $sql = 'SELECT appointment_id, client_id, stylist_id, appointment_date, start_time, end_time, buffer_minutes, status, cancellation_reason
            FROM appointments
            WHERE appointment_id = :appointment_id AND client_id = :client_id
            LIMIT 1';

    if ($forUpdate) {
        $sql .= ' FOR UPDATE';
    }

    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        'appointment_id' => $appointmentId,
        'client_id' => $clientId,
    ]);
    $appointment = $stmt->fetch();

    return $appointment ?: null;
}

function client_reschedule_validate_appointment(PDO $pdo, int $clientId, int $appointmentId, int $restrictedHours): array
{
    $appointment = client_reschedule_fetch_action_appointment($pdo, $clientId, $appointmentId);

    if ($appointment === null) {
        return ['success' => false, 'message' => 'Appointment record was not found.', 'appointment' => null];
    }

    if (!client_can_manage_appointment($appointment, $restrictedHours)) {
        return ['success' => false, 'message' => client_setting_value(
            $pdo,
            'cancel_reschedule_restricted_message',
            'Since this appointment is less than 48 hours away, this appointment can no longer be cancelled or rescheduled. Please contact us at 09161547585, 11:00 AM–9:00 PM.'
        ), 'appointment' => $appointment];
    }

    return ['success' => true, 'message' => '', 'appointment' => $appointment];
}

function client_reschedule_fetch_active_services(PDO $pdo, array $serviceIds): array
{
    if (count(array_values(array_unique(array_map('intval', $serviceIds)))) > 3) {
        return [
            'success' => false,
            'message' => 'You can select up to 3 services only.',
            'services' => [],
            'service_ids' => [],
            'service_minutes' => 0,
        ];
    }

    $serviceData = booking_fetch_active_services($pdo, $serviceIds);

    if (count($serviceData['service_ids']) !== count(array_values(array_unique(array_map('intval', $serviceIds))))) {
        return [
            'success' => false,
            'message' => 'Selected services must be active services.',
            'services' => [],
            'service_ids' => [],
            'service_minutes' => 0,
        ];
    }

    if (!$serviceData['service_ids']) {
        return [
            'success' => false,
            'message' => 'Please select at least one service.',
            'services' => [],
            'service_ids' => [],
            'service_minutes' => 0,
        ];
    }

    return array_merge(['success' => true, 'message' => ''], $serviceData);
}

function client_reschedule_all_active_services(PDO $pdo): array
{
    $stmt = $pdo->prepare(
        'SELECT service_id, service_name, estimated_duration_minutes, reward_points
         FROM services
         WHERE is_active = 1
         ORDER BY service_name'
    );
    $stmt->execute();

    return $stmt->fetchAll();
}

function client_reschedule_json(bool $success, string $message, array $extra = []): void
{
    header('Content-Type: application/json');
    echo json_encode(array_merge([
        'success' => $success,
        'message' => $message,
    ], $extra));
    exit;
}
