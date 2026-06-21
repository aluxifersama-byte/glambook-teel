<?php

function notification_setting_bool(PDO $pdo, string $key, bool $fallback): bool
{
    $stmt = $pdo->prepare('SELECT setting_value FROM system_settings WHERE setting_key = :setting_key LIMIT 1');
    $stmt->execute(['setting_key' => $key]);
    $value = $stmt->fetchColumn();

    if ($value === false) {
        return $fallback;
    }

    return (int) $value === 1;
}

function notification_settings(PDO $pdo): array
{
    return [
        'sms_enabled' => notification_setting_bool($pdo, 'notification_sms_enabled', true),
        'email_enabled' => notification_setting_bool($pdo, 'notification_email_enabled', true),
        'reminder_24h_enabled' => notification_setting_bool($pdo, 'reminder_24h_enabled', true),
        'reminder_1h_enabled' => notification_setting_bool($pdo, 'reminder_1h_enabled', true),
    ];
}

function notification_fetch_appointment(PDO $pdo, int $appointmentId): ?array
{
    $stmt = $pdo->prepare(
        "SELECT
            a.appointment_id,
            a.client_id,
            a.stylist_id,
            a.appointment_date,
            a.start_time,
            cu.phone_number AS client_phone,
            cu.email AS client_email,
            su.phone_number AS stylist_phone,
            su.email AS stylist_email
         FROM appointments a
         INNER JOIN users cu ON cu.user_id = a.client_id AND cu.role = 'client'
         INNER JOIN users su ON su.user_id = a.stylist_id AND su.role = 'stylist'
         WHERE a.appointment_id = :appointment_id
         LIMIT 1"
    );
    $stmt->execute(['appointment_id' => $appointmentId]);
    $appointment = $stmt->fetch();

    return $appointment ?: null;
}

function notification_start_datetime(array $appointment): DateTimeImmutable
{
    return new DateTimeImmutable(
        $appointment['appointment_date'] . ' ' . $appointment['start_time'],
        new DateTimeZone('Asia/Manila')
    );
}

function notification_date_label(DateTimeImmutable $start): string
{
    return $start->format('M j, Y');
}

function notification_time_label(DateTimeImmutable $start): string
{
    return $start->format('g:i A');
}

function notification_insert_for_recipient(
    PDO $pdo,
    int $appointmentId,
    array $settings,
    ?string $phoneNumber,
    ?string $email,
    string $messageType,
    string $messageBody,
    DateTimeImmutable $scheduledTime
): int {
    $created = 0;
    $stmt = $pdo->prepare(
        "INSERT INTO notification_jobs
            (recipient_value, channel, appointment_id, message_type, message_body, scheduled_time, status)
         VALUES
            (:recipient_value, :channel, :appointment_id, :message_type, :message_body, :scheduled_time, 'scheduled')"
    );

    $phoneNumber = trim((string) $phoneNumber);
    if ($settings['sms_enabled'] && $phoneNumber !== '') {
        $stmt->execute([
            'recipient_value' => $phoneNumber,
            'channel' => 'sms',
            'appointment_id' => $appointmentId,
            'message_type' => $messageType,
            'message_body' => $messageBody,
            'scheduled_time' => $scheduledTime->format('Y-m-d H:i:s'),
        ]);
        $created++;
    }

    $email = trim((string) $email);
    if ($settings['email_enabled'] && $email !== '') {
        $stmt->execute([
            'recipient_value' => $email,
            'channel' => 'email',
            'appointment_id' => $appointmentId,
            'message_type' => $messageType,
            'message_body' => $messageBody,
            'scheduled_time' => $scheduledTime->format('Y-m-d H:i:s'),
        ]);
        $created++;
    }

    return $created;
}

function notification_queue_client_message(PDO $pdo, array $appointment, array $settings, string $messageType, string $messageBody, DateTimeImmutable $scheduledTime): int
{
    return notification_insert_for_recipient(
        $pdo,
        (int) $appointment['appointment_id'],
        $settings,
        $appointment['client_phone'] ?? null,
        $appointment['client_email'] ?? null,
        $messageType,
        $messageBody,
        $scheduledTime
    );
}

function notification_queue_stylist_message(PDO $pdo, array $appointment, array $settings, string $messageType, string $messageBody, DateTimeImmutable $scheduledTime): int
{
    return notification_insert_for_recipient(
        $pdo,
        (int) $appointment['appointment_id'],
        $settings,
        $appointment['stylist_phone'] ?? null,
        $appointment['stylist_email'] ?? null,
        $messageType,
        $messageBody,
        $scheduledTime
    );
}

function notification_queue_client_reminders(PDO $pdo, array $appointment, array $settings): int
{
    $created = 0;
    $start = notification_start_datetime($appointment);
    $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));

    if ($settings['reminder_24h_enabled'] && $start > $now->modify('+24 hours')) {
        $created += notification_queue_client_message(
            $pdo,
            $appointment,
            $settings,
            'reminder_24h',
            'Reminder: Your GlamBook appointment is tomorrow at ' . notification_time_label($start) . '.',
            $start->modify('-24 hours')
        );
    }

    if ($settings['reminder_1h_enabled'] && $start > $now->modify('+1 hour')) {
        $created += notification_queue_client_message(
            $pdo,
            $appointment,
            $settings,
            'reminder_1h',
            'Reminder: Your GlamBook appointment is in 1 hour.',
            $start->modify('-1 hour')
        );
    }

    return $created;
}

function notification_queue_created(PDO $pdo, int $appointmentId): int
{
    $appointment = notification_fetch_appointment($pdo, $appointmentId);
    if ($appointment === null) {
        return 0;
    }

    $settings = notification_settings($pdo);
    $start = notification_start_datetime($appointment);
    $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
    $date = notification_date_label($start);
    $time = notification_time_label($start);

    $created = 0;
    $created += notification_queue_client_message(
        $pdo,
        $appointment,
        $settings,
        'confirmation',
        'Your GlamBook appointment is confirmed for ' . $date . ' at ' . $time . '.',
        $now
    );
    $created += notification_queue_stylist_message(
        $pdo,
        $appointment,
        $settings,
        'confirmation',
        'You have a new GlamBook appointment assigned on ' . $date . ' at ' . $time . '.',
        $now
    );
    $created += notification_queue_client_reminders($pdo, $appointment, $settings);

    return $created;
}

function notification_queue_rescheduled(PDO $pdo, int $appointmentId): int
{
    $appointment = notification_fetch_appointment($pdo, $appointmentId);
    if ($appointment === null) {
        return 0;
    }

    $settings = notification_settings($pdo);
    $start = notification_start_datetime($appointment);
    $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
    $date = notification_date_label($start);
    $time = notification_time_label($start);

    $created = 0;
    $created += notification_queue_client_message(
        $pdo,
        $appointment,
        $settings,
        'reschedule',
        'Your GlamBook appointment has been rescheduled to ' . $date . ' at ' . $time . '.',
        $now
    );
    $created += notification_queue_stylist_message(
        $pdo,
        $appointment,
        $settings,
        'reschedule',
        'Your assigned GlamBook appointment has been rescheduled to ' . $date . ' at ' . $time . '.',
        $now
    );
    $created += notification_queue_client_reminders($pdo, $appointment, $settings);

    return $created;
}

function notification_queue_cancelled(PDO $pdo, int $appointmentId): int
{
    $appointment = notification_fetch_appointment($pdo, $appointmentId);
    if ($appointment === null) {
        return 0;
    }

    $settings = notification_settings($pdo);
    $start = notification_start_datetime($appointment);
    $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
    $date = notification_date_label($start);
    $time = notification_time_label($start);

    $created = 0;
    $created += notification_queue_client_message(
        $pdo,
        $appointment,
        $settings,
        'cancel',
        'Your GlamBook appointment on ' . $date . ' at ' . $time . ' has been cancelled.',
        $now
    );
    $created += notification_queue_stylist_message(
        $pdo,
        $appointment,
        $settings,
        'cancel',
        'An assigned GlamBook appointment on ' . $date . ' at ' . $time . ' has been cancelled.',
        $now
    );

    return $created;
}

function notification_cancel_scheduled_for_appointment(PDO $pdo, int $appointmentId): int
{
    $stmt = $pdo->prepare(
        "UPDATE notification_jobs
         SET status = 'cancelled'
         WHERE appointment_id = :appointment_id
           AND status = 'scheduled'"
    );
    $stmt->execute(['appointment_id' => $appointmentId]);

    return $stmt->rowCount();
}
