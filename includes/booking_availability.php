<?php

function booking_setting_int(PDO $pdo, string $key, int $fallback): int
{
    $stmt = $pdo->prepare('SELECT setting_value FROM system_settings WHERE setting_key = :setting_key LIMIT 1');
    $stmt->execute(['setting_key' => $key]);
    $value = $stmt->fetchColumn();

    return is_numeric($value) ? (int) $value : $fallback;
}

function booking_day_key(string $date): string
{
    return date('D', strtotime($date));
}

function booking_fetch_appointment_services(PDO $pdo, int $appointmentId): array
{
    $stmt = $pdo->prepare(
        'SELECT service_id, service_duration_minutes
         FROM appointment_services
         WHERE appointment_id = :appointment_id
         ORDER BY service_id'
    );
    $stmt->execute(['appointment_id' => $appointmentId]);
    $rows = $stmt->fetchAll();

    $serviceIds = [];
    $totalMinutes = 0;

    foreach ($rows as $row) {
        $serviceIds[] = (int) $row['service_id'];
        $totalMinutes += (int) $row['service_duration_minutes'];
    }

    return [
        'service_ids' => $serviceIds,
        'service_minutes' => $totalMinutes,
    ];
}

function booking_fetch_active_services(PDO $pdo, array $serviceIds): array
{
    $serviceIds = array_values(array_unique(array_map('intval', $serviceIds)));
    if (!$serviceIds) {
        return [
            'services' => [],
            'service_ids' => [],
            'service_minutes' => 0,
        ];
    }

    $placeholders = implode(',', array_fill(0, count($serviceIds), '?'));
    $stmt = $pdo->prepare(
        "SELECT service_id, service_name, estimated_duration_minutes, reward_points
         FROM services
         WHERE is_active = 1 AND service_id IN ($placeholders)
         ORDER BY service_name"
    );
    $stmt->execute($serviceIds);
    $services = $stmt->fetchAll();

    $validIds = [];
    $totalMinutes = 0;
    foreach ($services as $service) {
        $validIds[] = (int) $service['service_id'];
        $totalMinutes += (int) $service['estimated_duration_minutes'];
    }

    return [
        'services' => $services,
        'service_ids' => $validIds,
        'service_minutes' => $totalMinutes,
    ];
}

function booking_stylist_can_perform_services(PDO $pdo, int $stylistId, array $serviceIds): bool
{
    $serviceIds = array_values(array_unique(array_map('intval', $serviceIds)));
    if (!$serviceIds) {
        return false;
    }

    $placeholders = implode(',', array_fill(0, count($serviceIds), '?'));
    $params = array_merge([$stylistId], $serviceIds);
    $stmt = $pdo->prepare(
        "SELECT COUNT(DISTINCT service_id)
         FROM stylist_service_capabilities
         WHERE stylist_id = ? AND service_id IN ($placeholders)"
    );
    $stmt->execute($params);

    return (int) $stmt->fetchColumn() === count($serviceIds);
}

function booking_get_eligible_stylists(PDO $pdo, array $serviceIds): array
{
    $serviceIds = array_values(array_unique(array_map('intval', $serviceIds)));
    if (!$serviceIds) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($serviceIds), '?'));
    $stmt = $pdo->prepare(
        "SELECT sp.stylist_id, sp.display_name, sp.level, sp.profile_image_path
         FROM stylist_profiles sp
         INNER JOIN users u ON u.user_id = sp.stylist_id
         INNER JOIN stylist_service_capabilities ssc ON ssc.stylist_id = sp.stylist_id
         WHERE sp.is_active = 1
           AND u.is_active = 1
           AND ssc.service_id IN ($placeholders)
         GROUP BY sp.stylist_id, sp.display_name, sp.level, sp.profile_image_path
         HAVING COUNT(DISTINCT ssc.service_id) = ?
         ORDER BY sp.display_name"
    );
    $params = array_merge($serviceIds, [count($serviceIds)]);
    $stmt->execute($params);

    return $stmt->fetchAll();
}

function booking_validate_reschedule_slot(PDO $pdo, int $appointmentId, int $stylistId, string $appointmentDate, string $startTime, array $serviceIds, int $serviceMinutes, bool $allowSameDayWalkIn = false): array
{
    $bufferMinutes = booking_setting_int($pdo, 'default_buffer_minutes', 10);
    $bookingWindowDays = booking_setting_int($pdo, 'booking_window_days', 30);
    $sameDayCutoffHours = booking_setting_int($pdo, 'same_day_cutoff_hours', 3);
    $minimumLeadTimeHours = booking_setting_int($pdo, 'minimum_lead_time_hours', 1);
    $totalMinutes = $serviceMinutes + $bufferMinutes;

    if ($appointmentId < 0) {
        return ['success' => false, 'message' => 'Appointment record was not found.'];
    }

    if ($stylistId <= 0) {
        return ['success' => false, 'message' => 'Please choose a stylist.'];
    }

    if (!$serviceIds || $serviceMinutes <= 0) {
        return ['success' => false, 'message' => 'Appointment services were not found.'];
    }

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $appointmentDate)) {
        return ['success' => false, 'message' => 'Please choose a valid appointment date.'];
    }

    if (!preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $startTime)) {
        return ['success' => false, 'message' => 'Please choose a valid appointment time.'];
    }

    $startTime = strlen($startTime) === 5 ? $startTime . ':00' : $startTime;
    $today = new DateTime('today', new DateTimeZone('Asia/Manila'));
    $selectedDate = DateTime::createFromFormat('Y-m-d', $appointmentDate, new DateTimeZone('Asia/Manila'));

    if (!$selectedDate) {
        return ['success' => false, 'message' => 'Please choose a valid appointment date.'];
    }

    $latestDate = (clone $today)->modify('+' . $bookingWindowDays . ' days');
    if ($selectedDate < $today) {
        return ['success' => false, 'message' => 'Past dates cannot be booked.'];
    }

    if ($selectedDate > $latestDate) {
        return ['success' => false, 'message' => 'Selected date is beyond the booking window.'];
    }

    $stylistStmt = $pdo->prepare(
        'SELECT sp.stylist_id
         FROM stylist_profiles sp
         INNER JOIN users u ON u.user_id = sp.stylist_id
         WHERE sp.stylist_id = :stylist_id
           AND sp.is_active = 1
           AND u.is_active = 1
         LIMIT 1'
    );
    $stylistStmt->execute(['stylist_id' => $stylistId]);
    if (!$stylistStmt->fetchColumn()) {
        return ['success' => false, 'message' => 'Selected stylist is inactive or unavailable.'];
    }

    if (!booking_stylist_can_perform_services($pdo, $stylistId, $serviceIds)) {
        return ['success' => false, 'message' => 'Selected stylist cannot perform all appointment services.'];
    }

    $dayOfWeek = booking_day_key($appointmentDate);
    $isSameDayWalkIn = $allowSameDayWalkIn && $selectedDate->format('Y-m-d') === $today->format('Y-m-d');

    $salonSql = 'SELECT start_time, end_time
                 FROM salon_operating_hours
                 WHERE day_of_week = :day_of_week';
    if (!$isSameDayWalkIn) {
        $salonSql .= ' AND is_active = 1';
    }
    $salonSql .= ' LIMIT 1';

    $salonStmt = $pdo->prepare($salonSql);
    $salonStmt->execute(['day_of_week' => $dayOfWeek]);
    $salonHours = $salonStmt->fetch();
    if (!$salonHours) {
        return ['success' => false, 'message' => 'The salon is closed on this date.'];
    }

    $workingStmt = $pdo->prepare(
        'SELECT start_time, end_time
         FROM stylist_working_hours
         WHERE stylist_id = :stylist_id
           AND day_of_week = :day_of_week
           AND is_active = 1
         ORDER BY start_time'
    );
    $workingStmt->execute([
        'stylist_id' => $stylistId,
        'day_of_week' => $dayOfWeek,
    ]);
    $workingRows = $workingStmt->fetchAll();
    if (!$workingRows) {
        return ['success' => false, 'message' => 'Selected stylist is not working on this date.'];
    }

    $start = new DateTime($appointmentDate . ' ' . $startTime, new DateTimeZone('Asia/Manila'));
    $end = (clone $start)->modify('+' . $totalMinutes . ' minutes');
    $now = new DateTime('now', new DateTimeZone('Asia/Manila'));
    if ($isSameDayWalkIn) {
        $currentMinute = (int) $now->format('i');
        $nextMinuteBlock = (int) ceil($currentMinute / 15) * 15;
        $earliestAllowed = (clone $now)->setTime((int) $now->format('H'), 0, 0)->modify('+' . $nextMinuteBlock . ' minutes');
    } else {
        $leadHours = $selectedDate->format('Y-m-d') === $today->format('Y-m-d')
            ? max($minimumLeadTimeHours, $sameDayCutoffHours)
            : $minimumLeadTimeHours;
        $earliestAllowed = (clone $now)->modify('+' . $leadHours . ' hours');
    }

    if ($start < $earliestAllowed) {
        return ['success' => false, 'message' => 'Selected time does not meet the lead-time rule.'];
    }

    $fitsWorkingHours = false;
    foreach ($workingRows as $workingRow) {
        $effectiveStartText = max($salonHours['start_time'], $workingRow['start_time']);
        $effectiveEndText = min($salonHours['end_time'], $workingRow['end_time']);
        $effectiveStart = new DateTime($appointmentDate . ' ' . $effectiveStartText, new DateTimeZone('Asia/Manila'));
        $effectiveEnd = new DateTime($appointmentDate . ' ' . $effectiveEndText, new DateTimeZone('Asia/Manila'));

        if ($start >= $effectiveStart && $end <= $effectiveEnd) {
            $fitsWorkingHours = true;
            break;
        }
    }

    if (!$fitsWorkingHours) {
        return ['success' => false, 'message' => 'Selected time does not fit salon and stylist working hours.'];
    }

    $overlapStmt = $pdo->prepare(
        "SELECT COUNT(*)
         FROM appointments
         WHERE stylist_id = :stylist_id
           AND appointment_date = :appointment_date
           AND appointment_id <> :appointment_id
           AND status IN ('Confirmed', 'Checked-In', 'Checked-Out')
           AND :start_time < end_time
           AND :end_time > start_time"
    );
    $overlapStmt->execute([
        'stylist_id' => $stylistId,
        'appointment_date' => $appointmentDate,
        'appointment_id' => $appointmentId,
        'start_time' => $start->format('H:i:s'),
        'end_time' => $end->format('H:i:s'),
    ]);

    if ((int) $overlapStmt->fetchColumn() > 0) {
        return ['success' => false, 'message' => 'Selected slot is no longer available.'];
    }

    return [
        'success' => true,
        'message' => 'Slot is available.',
        'start_time' => $start->format('H:i:s'),
        'end_time' => $end->format('H:i:s'),
        'buffer_minutes' => $bufferMinutes,
        'service_minutes' => $serviceMinutes,
        'total_duration_minutes' => $totalMinutes,
    ];
}

function booking_generate_reschedule_slots(PDO $pdo, int $appointmentId, int $stylistId, string $appointmentDate, array $serviceIds, int $serviceMinutes, bool $allowSameDayWalkIn = false): array
{
    $slots = [];
    $startOfDay = new DateTime($appointmentDate . ' 00:00:00', new DateTimeZone('Asia/Manila'));

    for ($slot = (clone $startOfDay)->setTime(6, 0, 0); $slot->format('H:i:s') <= '22:00:00'; $slot->modify('+15 minutes')) {
        $validation = booking_validate_reschedule_slot(
            $pdo,
            $appointmentId,
            $stylistId,
            $appointmentDate,
            $slot->format('H:i:s'),
            $serviceIds,
            $serviceMinutes,
            $allowSameDayWalkIn
        );

        if ($validation['success']) {
            $slots[] = [
                'start_time' => $validation['start_time'],
                'label' => date('g:i A', strtotime($validation['start_time'])),
            ];
        }
    }

    return $slots;
}
