<?php

function client_setting_value(PDO $pdo, string $key, string $fallback): string
{
    $stmt = $pdo->prepare('SELECT setting_value FROM system_settings WHERE setting_key = :setting_key LIMIT 1');
    $stmt->execute(['setting_key' => $key]);
    $value = $stmt->fetchColumn();

    return $value === false ? $fallback : (string) $value;
}

function client_setting_int(PDO $pdo, string $key, int $fallback): int
{
    $value = client_setting_value($pdo, $key, (string) $fallback);

    return is_numeric($value) ? (int) $value : $fallback;
}

function client_format_date(?string $date): string
{
    return $date ? date('M j, Y', strtotime($date)) : '-';
}

function client_format_time(?string $time): string
{
    return $time ? date('g:i A', strtotime($time)) : '-';
}

function client_services_list(?string $serviceDetails): array
{
    return $serviceDetails ? array_filter(explode('||', $serviceDetails)) : [];
}

function client_can_manage_appointment(array $appointment, int $restrictedHours): bool
{
    if ($appointment['status'] !== 'Confirmed') {
        return false;
    }

    $restrictedHours = max(0, $restrictedHours);
    $start = new DateTime($appointment['appointment_date'] . ' ' . $appointment['start_time'], new DateTimeZone('Asia/Manila'));
    $cutoff = new DateTime('now', new DateTimeZone('Asia/Manila'));
    $cutoff->modify('+' . $restrictedHours . ' hours');

    return $start > $cutoff;
}

function client_appointment_base_sql(): string
{
    return "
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
            sp.display_name AS stylist_name,
            sp.level AS stylist_level,
            p.promo_name,
            COALESCE(svc.service_names, '-') AS service_names,
            COALESCE(svc.service_details, '') AS service_details,
            COALESCE(svc.total_service_minutes, 0) AS total_service_minutes
        FROM appointments a
        INNER JOIN stylist_profiles sp ON sp.stylist_id = a.stylist_id
        LEFT JOIN promos p ON p.promo_id = a.promo_tag_id
        LEFT JOIN (
            SELECT
                aps.appointment_id,
                GROUP_CONCAT(s.service_name ORDER BY s.service_name SEPARATOR ', ') AS service_names,
                GROUP_CONCAT(CONCAT(s.service_name, ' - ', aps.service_duration_minutes, ' min') ORDER BY s.service_name SEPARATOR '||') AS service_details,
                SUM(aps.service_duration_minutes) AS total_service_minutes
            FROM appointment_services aps
            INNER JOIN services s ON s.service_id = aps.service_id
            GROUP BY aps.appointment_id
        ) svc ON svc.appointment_id = a.appointment_id
    ";
}

function client_fetch_appointments(PDO $pdo, int $clientId, string $mode): array
{
    $today = date('Y-m-d');
    $sql = client_appointment_base_sql();

    if ($mode === 'upcoming') {
        $sql .= "
            WHERE a.client_id = :client_id
              AND a.status IN ('Confirmed', 'Checked-In', 'Checked-Out')
              AND a.appointment_date >= :today
            ORDER BY a.appointment_date ASC, a.start_time ASC
        ";
    } else {
        $sql .= "
            WHERE a.client_id = :client_id
              AND (
                  a.status IN ('Completed', 'Cancelled', 'No-Show')
                  OR a.appointment_date < :today
              )
            ORDER BY a.appointment_date DESC, a.start_time DESC
        ";
    }

    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        'client_id' => $clientId,
        'today' => $today,
    ]);

    return $stmt->fetchAll();
}

function client_fetch_appointment(PDO $pdo, int $clientId, int $appointmentId): ?array
{
    $sql = client_appointment_base_sql() . '
        WHERE a.client_id = :client_id
          AND a.appointment_id = :appointment_id
        LIMIT 1
    ';

    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        'client_id' => $clientId,
        'appointment_id' => $appointmentId,
    ]);
    $appointment = $stmt->fetch();

    return $appointment ?: null;
}
