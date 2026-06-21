<?php

function staff_action_setting_int(PDO $pdo, string $key, int $fallback, int $minimum = 0): int
{
    $stmt = $pdo->prepare('SELECT setting_value FROM system_settings WHERE setting_key = :setting_key LIMIT 1');
    $stmt->execute(['setting_key' => $key]);
    $value = $stmt->fetchColumn();

    if (!is_numeric($value)) {
        return max($minimum, $fallback);
    }

    return max($minimum, (int) $value);
}

function appointment_scheduled_start(array $appointment): ?DateTimeImmutable
{
    if (empty($appointment['appointment_date']) || empty($appointment['start_time'])) {
        return null;
    }

    $scheduledStart = DateTimeImmutable::createFromFormat(
        'Y-m-d H:i:s',
        $appointment['appointment_date'] . ' ' . $appointment['start_time'],
        new DateTimeZone('Asia/Manila')
    );

    return $scheduledStart ?: null;
}

function appointment_staff_action_availability(PDO $pdo, array $appointment, ?DateTimeImmutable $now = null): array
{
    $now = $now ?: new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
    $status = $appointment['status'] ?? '';
    $scheduledStart = appointment_scheduled_start($appointment);
    $checkInWindowHours = staff_action_setting_int($pdo, 'staff_checkin_window_hours', 5, 0);
    $noShowAfterMinutes = staff_action_setting_int($pdo, 'staff_no_show_after_minutes', 0, 0);
    $checkInOpensAt = $scheduledStart ? $scheduledStart->modify('-' . $checkInWindowHours . ' hours') : null;
    $noShowOpensAt = $scheduledStart ? $scheduledStart->modify('+' . $noShowAfterMinutes . ' minutes') : null;
    $isTerminal = in_array($status, ['Cancelled', 'Completed', 'No-Show'], true);

    $canCheckIn = $status === 'Confirmed' && $checkInOpensAt !== null && $now >= $checkInOpensAt;
    $canMarkNoShow = $status === 'Confirmed' && $noShowOpensAt !== null && $now >= $noShowOpensAt;

    return [
        'can_check_in' => $canCheckIn,
        'can_check_out' => $status === 'Checked-In',
        'can_complete' => $status === 'Checked-Out',
        'can_mark_no_show' => $canMarkNoShow,
        'can_cancel' => !$isTerminal,
        'can_reschedule' => $status === 'Confirmed',
        'checkin_window_hours' => $checkInWindowHours,
        'no_show_after_minutes' => $noShowAfterMinutes,
        'check_in_note' => $canCheckIn || $status !== 'Confirmed' ? '' : 'Check-in opens ' . $checkInWindowHours . ' hours before the appointment.',
        'no_show_note' => $canMarkNoShow || $status !== 'Confirmed' ? '' : 'No-show can be marked after the scheduled start time.',
    ];
}
