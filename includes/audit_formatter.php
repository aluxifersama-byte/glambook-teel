<?php

function audit_decode_value(?string $value): array
{
    $value = trim((string) $value);
    if ($value === '') {
        return [];
    }

    $decoded = json_decode($value, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
        return [];
    }

    return $decoded;
}

function audit_sensitive_keys(): array
{
    return ['password', 'password_hash', 'temporary_password', 'new_temporary_password', 'otp', 'token', 'secret', 'api_key'];
}

function audit_is_sensitive_key(string $key): bool
{
    $key = strtolower($key);
    foreach (audit_sensitive_keys() as $sensitiveKey) {
        if (strpos($key, $sensitiveKey) !== false) {
            return true;
        }
    }

    return false;
}

function audit_hide_sensitive_values($value)
{
    if (!is_array($value)) {
        return $value;
    }

    $clean = [];
    foreach ($value as $key => $item) {
        $clean[$key] = audit_is_sensitive_key((string) $key) ? 'Sensitive value hidden' : audit_hide_sensitive_values($item);
    }

    return $clean;
}

function audit_technical_value(?string $value): string
{
    $value = trim((string) $value);
    if ($value === '') {
        return '-';
    }

    $decoded = json_decode($value, true);
    if (json_last_error() === JSON_ERROR_NONE) {
        $safe = audit_hide_sensitive_values($decoded);
        return json_encode($safe, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '-';
    }

    foreach (audit_sensitive_keys() as $sensitiveKey) {
        if (stripos($value, $sensitiveKey) !== false) {
            return 'Sensitive value hidden';
        }
    }

    return $value;
}

function audit_action_label(string $actionType): string
{
    $labels = [
        'create_booking' => 'Created appointment',
        'create_appointment_staff' => 'Created appointment',
        'appointment_create' => 'Created appointment',
        'appointment_update' => 'Updated appointment',
        'appointment_reschedule' => 'Rescheduled appointment',
        'reschedule_appointment' => 'Rescheduled appointment',
        'client_reschedule_appointment' => 'Rescheduled appointment',
        'appointment_cancel' => 'Cancelled appointment',
        'cancel_appointment' => 'Cancelled appointment',
        'client_cancel_appointment' => 'Cancelled appointment',
        'status_update' => 'Updated appointment status',
        'check_in' => 'Checked in client',
        'check_in_appointment' => 'Checked in client',
        'check_out' => 'Checked out client',
        'check_out_appointment' => 'Checked out client',
        'complete' => 'Completed appointment',
        'complete_appointment' => 'Completed appointment',
        'no_show' => 'Marked no-show',
        'mark_no_show' => 'Marked no-show',
        'auto_no_show' => 'Marked no-show automatically',
        'update_appointment_promo' => 'Updated promo tag',
        'reward_earned' => 'Added reward points',
        'reward_redeemed' => 'Redeemed reward points',
        'redeem_rewards' => 'Redeemed reward points',
        'reward_reset' => 'Reset reward points',
        'review_hide' => 'Hid review',
        'review_restore' => 'Restored review',
        'submit_review' => 'Submitted review',
        'service_create' => 'Added service',
        'service_update' => 'Updated service',
        'service_activate' => 'Activated service',
        'service_deactivate' => 'Deactivated service',
        'service_reward_points_update' => 'Updated service reward points',
        'stylist_create' => 'Added stylist',
        'stylist_update' => 'Updated stylist',
        'stylist_activate' => 'Activated stylist',
        'stylist_deactivate' => 'Deactivated stylist',
        'stylist_capabilities_update' => 'Updated stylist services',
        'stylist_hours_create' => 'Added stylist hours',
        'stylist_hours_update' => 'Updated stylist hours',
        'stylist_hours_activate' => 'Activated stylist hours',
        'stylist_hours_deactivate' => 'Deactivated stylist hours',
        'user_create' => 'Added user',
        'user_update' => 'Updated user',
        'user_activate' => 'Activated user',
        'user_deactivate' => 'Deactivated user',
        'user_password_reset' => 'Reset user password',
        'system_setting_update' => 'Updated system setting',
        'reward_no_show_threshold_update' => 'Updated no-show reward rule',
        'salon_operating_hours_update' => 'Updated salon hours',
        'promo_create' => 'Added promo',
        'promo_update' => 'Updated promo',
        'promo_activate' => 'Activated promo',
        'promo_deactivate' => 'Deactivated promo',
        'client_register' => 'Registered client',
        'client_profile_update' => 'Updated client profile',
        'login' => 'User login',
        'logout' => 'User logout',
    ];

    if (isset($labels[$actionType])) {
        return $labels[$actionType];
    }

    return ucwords(str_replace('_', ' ', $actionType));
}

function audit_field_label(string $field): string
{
    $labels = [
        'status' => 'Status',
        'appointment_date' => 'Appointment date',
        'start_time' => 'Start time',
        'end_time' => 'End time',
        'stylist_id' => 'Stylist',
        'client_id' => 'Client',
        'service_id' => 'Service',
        'promo_tag_id' => 'Promo',
        'promo_id' => 'Promo',
        'reward_points_balance' => 'Reward points balance',
        'no_show_count' => 'No-show count',
        'is_visible' => 'Visibility',
        'is_active' => 'Active status',
        'service_name' => 'Service name',
        'estimated_duration_minutes' => 'Estimated duration',
        'buffer_minutes' => 'Buffer time',
        'cancellation_reason' => 'Cancellation reason',
        'display_name' => 'Display name',
        'level' => 'Level',
        'phone_number' => 'Phone number',
        'email' => 'Email',
        'role' => 'Role',
        'setting_key' => 'Setting',
        'setting_value' => 'Setting value',
        'rating' => 'Rating',
        'comment' => 'Comment',
    ];

    return $labels[$field] ?? ucwords(str_replace('_', ' ', $field));
}

function audit_format_date_label(?string $date): string
{
    return $date ? date('M j, Y', strtotime($date)) : '-';
}

function audit_format_time_label(?string $time): string
{
    return $time ? date('g:i A', strtotime($time)) : '-';
}

function audit_lookup_name(PDO $pdo, string $type, int $id): string
{
    static $cache = [];
    $key = $type . ':' . $id;
    if (isset($cache[$key])) {
        return $cache[$key];
    }

    if ($id <= 0) {
        return '-';
    }

    try {
        if ($type === 'client') {
            $stmt = $pdo->prepare('SELECT CONCAT(fname, " ", lname) FROM client_profiles WHERE client_id = :id LIMIT 1');
        } elseif ($type === 'stylist') {
            $stmt = $pdo->prepare('SELECT display_name FROM stylist_profiles WHERE stylist_id = :id LIMIT 1');
        } elseif ($type === 'service') {
            $stmt = $pdo->prepare('SELECT service_name FROM services WHERE service_id = :id LIMIT 1');
        } elseif ($type === 'promo') {
            $stmt = $pdo->prepare('SELECT promo_name FROM promos WHERE promo_id = :id LIMIT 1');
        } elseif ($type === 'user') {
            $stmt = $pdo->prepare('SELECT COALESCE(NULLIF(email, ""), phone_number, CONCAT("User #", user_id)) FROM users WHERE user_id = :id LIMIT 1');
        } else {
            return 'Record #' . $id;
        }
        $stmt->execute(['id' => $id]);
        $name = trim((string) $stmt->fetchColumn());
    } catch (Throwable $exception) {
        $name = '';
    }

    $cache[$key] = $name !== '' ? $name : 'Record no longer available';
    return $cache[$key];
}

function audit_appointment_context(PDO $pdo, int $appointmentId): array
{
    static $cache = [];
    if (isset($cache[$appointmentId])) {
        return $cache[$appointmentId];
    }

    try {
        $stmt = $pdo->prepare(
            "SELECT a.appointment_id, a.appointment_date, a.start_time, a.end_time,
                    CONCAT(cp.fname, ' ', cp.lname) AS client_name,
                    sp.display_name AS stylist_name
             FROM appointments a
             LEFT JOIN client_profiles cp ON cp.client_id = a.client_id
             LEFT JOIN stylist_profiles sp ON sp.stylist_id = a.stylist_id
             WHERE a.appointment_id = :appointment_id
             LIMIT 1"
        );
        $stmt->execute(['appointment_id' => $appointmentId]);
        $row = $stmt->fetch() ?: [];
    } catch (Throwable $exception) {
        $row = [];
    }

    if (!$row) {
        $row = [
            'appointment_id' => $appointmentId,
            'client_name' => 'Record no longer available',
            'stylist_name' => 'Record no longer available',
            'appointment_date' => null,
            'start_time' => null,
            'end_time' => null,
        ];
    }

    $cache[$appointmentId] = $row;
    return $row;
}

function audit_review_context(PDO $pdo, int $reviewId): array
{
    static $cache = [];
    if (isset($cache[$reviewId])) {
        return $cache[$reviewId];
    }

    try {
        $stmt = $pdo->prepare(
            "SELECT r.review_id, r.rating, CONCAT(cp.fname, ' ', cp.lname) AS client_name,
                    sp.display_name AS stylist_name
             FROM reviews r
             LEFT JOIN client_profiles cp ON cp.client_id = r.client_id
             LEFT JOIN stylist_profiles sp ON sp.stylist_id = r.stylist_id
             WHERE r.review_id = :review_id
             LIMIT 1"
        );
        $stmt->execute(['review_id' => $reviewId]);
        $row = $stmt->fetch() ?: [];
    } catch (Throwable $exception) {
        $row = [];
    }

    if (!$row) {
        $row = [
            'review_id' => $reviewId,
            'client_name' => 'Record no longer available',
            'stylist_name' => 'Record no longer available',
            'rating' => null,
        ];
    }

    $cache[$reviewId] = $row;
    return $row;
}

function audit_value_label(PDO $pdo, string $field, $value): string
{
    if (audit_is_sensitive_key($field)) {
        return 'Sensitive value hidden';
    }

    if ($value === null || $value === '') {
        return '-';
    }

    if ($field === 'client_id') {
        return audit_lookup_name($pdo, 'client', (int) $value);
    }
    if ($field === 'stylist_id') {
        return audit_lookup_name($pdo, 'stylist', (int) $value);
    }
    if ($field === 'service_id') {
        return audit_lookup_name($pdo, 'service', (int) $value);
    }
    if ($field === 'promo_tag_id' || $field === 'promo_id') {
        return audit_lookup_name($pdo, 'promo', (int) $value);
    }
    if ($field === 'user_id' || $field === 'updated_by_user_id') {
        return audit_lookup_name($pdo, 'user', (int) $value);
    }
    if ($field === 'is_visible') {
        return (int) $value === 1 ? 'Public' : 'Hidden';
    }
    if ($field === 'is_active') {
        return (int) $value === 1 ? 'Active' : 'Inactive';
    }
    if (in_array($field, ['appointment_date', 'created_at', 'updated_at'], true)) {
        return audit_format_date_label((string) $value);
    }
    if (in_array($field, ['start_time', 'end_time', 'check_in_time', 'check_out_time'], true)) {
        return strpos((string) $value, '-') !== false
            ? date('M j, Y g:i A', strtotime((string) $value))
            : audit_format_time_label((string) $value);
    }
    if ($field === 'estimated_duration_minutes' || $field === 'buffer_minutes') {
        return (string) $value . ' minutes';
    }

    return is_array($value) ? 'Multiple values' : (string) $value;
}

function audit_changed_fields(PDO $pdo, array $oldValue, array $newValue): array
{
    $keys = array_values(array_unique(array_merge(array_keys($oldValue), array_keys($newValue))));
    $changes = [];

    foreach ($keys as $key) {
        if (audit_is_sensitive_key((string) $key)) {
            $changes[] = audit_field_label((string) $key) . ': Sensitive value hidden';
            continue;
        }

        $oldExists = array_key_exists($key, $oldValue);
        $newExists = array_key_exists($key, $newValue);
        $old = $oldExists ? $oldValue[$key] : null;
        $new = $newExists ? $newValue[$key] : null;

        if ($oldExists && $newExists && $old == $new) {
            continue;
        }

        if (!$oldExists) {
            $changes[] = audit_field_label((string) $key) . ': set to ' . audit_value_label($pdo, (string) $key, $new);
        } elseif (!$newExists) {
            $changes[] = audit_field_label((string) $key) . ': removed';
        } else {
            $changes[] = audit_field_label((string) $key) . ': changed from ' . audit_value_label($pdo, (string) $key, $old) . ' to ' . audit_value_label($pdo, (string) $key, $new);
        }
    }

    return $changes;
}

function audit_entity_label_for_row(?string $rawEntity, int $entityId): string
{
    $entity = audit_entity_label($rawEntity);
    return $entity . ' #' . $entityId;
}

function audit_format_entry(PDO $pdo, array $row): array
{
    $actionType = (string) ($row['action_type'] ?? '');
    $entityType = (string) ($row['entity_type'] ?? '');
    $entityId = (int) ($row['entity_id'] ?? 0);
    $oldValue = audit_decode_value($row['old_value'] ?? null);
    $newValue = audit_decode_value($row['new_value'] ?? null);
    $actionLabel = audit_action_label($actionType);
    $entityLabel = audit_entity_label_for_row($entityType, $entityId);
    $summary = '';

    if (audit_entity_key($entityType) === 'appointments') {
        $appointment = audit_appointment_context($pdo, $entityId);
        $clientName = $appointment['client_name'] ?: 'Client';
        $entityLabel = 'Appointment #' . $entityId;

        if (in_array($actionType, ['check_in_appointment', 'check_in'], true)) {
            $summary = $clientName . ' was checked in for appointment #' . $entityId . '.';
        } elseif (in_array($actionType, ['check_out_appointment', 'check_out'], true)) {
            $summary = $clientName . ' was checked out for appointment #' . $entityId . '.';
        } elseif (in_array($actionType, ['complete_appointment', 'complete'], true)) {
            $points = $newValue['earned_points'] ?? null;
            $summary = $clientName . "'s appointment #" . $entityId . ' was completed' . ($points !== null ? ' and ' . (int) $points . ' reward points were added' : '') . '.';
        } elseif (in_array($actionType, ['mark_no_show', 'auto_no_show', 'no_show'], true)) {
            $summary = $clientName . ' was marked as No-Show for appointment #' . $entityId . '.';
        } elseif (in_array($actionType, ['cancel_appointment', 'client_cancel_appointment', 'appointment_cancel'], true)) {
            $reason = trim((string) ($newValue['cancellation_reason'] ?? ''));
            $summary = $clientName . "'s appointment #" . $entityId . ' was cancelled.' . ($reason !== '' ? ' Reason: ' . $reason . '.' : '');
        } elseif (in_array($actionType, ['reschedule_appointment', 'client_reschedule_appointment', 'appointment_reschedule'], true)) {
            $oldDate = $oldValue['appointment_date'] ?? null;
            $oldTime = $oldValue['start_time'] ?? null;
            $newDate = $newValue['appointment_date'] ?? null;
            $newTime = $newValue['start_time'] ?? null;
            if ($oldDate && $oldTime && $newDate && $newTime) {
                $summary = $clientName . "'s appointment was rescheduled from " . audit_format_date_label($oldDate) . ' at ' . audit_format_time_label($oldTime) . ' to ' . audit_format_date_label($newDate) . ' at ' . audit_format_time_label($newTime) . '.';
            }
        } elseif ($actionType === 'create_booking' || $actionType === 'create_appointment_staff') {
            $summary = 'Appointment #' . $entityId . ' was created for ' . $clientName . '.';
        } elseif (isset($oldValue['status'], $newValue['status'])) {
            $summary = $clientName . "'s appointment status was changed from " . $oldValue['status'] . ' to ' . $newValue['status'] . '.';
        }
    } elseif (audit_entity_key($entityType) === 'client_profiles') {
        $clientName = audit_lookup_name($pdo, 'client', $entityId);
        $entityLabel = $clientName;
        if ($actionType === 'redeem_rewards') {
            $oldBalance = (int) ($oldValue['reward_points_balance'] ?? 0);
            $newBalance = (int) ($newValue['reward_points_balance'] ?? 0);
            $summary = abs($oldBalance - $newBalance) . ' reward points were redeemed for ' . $clientName . '. Balance changed from ' . $oldBalance . ' to ' . $newBalance . '.';
        } elseif ($actionType === 'client_profile_update') {
            $summary = $clientName . "'s profile was updated.";
        }
    } elseif (audit_entity_key($entityType) === 'reviews') {
        $review = audit_review_context($pdo, $entityId);
        $clientName = $review['client_name'] ?: 'Client';
        $entityLabel = 'Review #' . $entityId;
        if ($actionType === 'review_hide') {
            $summary = 'A review from ' . $clientName . ' was hidden from public view.';
        } elseif ($actionType === 'review_restore') {
            $summary = 'A review from ' . $clientName . ' was restored to public view.';
        } elseif ($actionType === 'submit_review') {
            $summary = $clientName . ' submitted a review.';
        }
    } elseif (audit_entity_key($entityType) === 'system_settings') {
        $setting = $newValue['setting_key'] ?? $oldValue['setting_key'] ?? ('setting #' . $entityId);
        $entityLabel = audit_field_label((string) $setting);
        $oldSettingValue = $oldValue['setting_value'] ?? null;
        $newSettingValue = $newValue['setting_value'] ?? null;
        if ($oldSettingValue !== null && $newSettingValue !== null) {
            $summary = 'System setting "' . ucwords(str_replace('_', ' ', (string) $setting)) . '" was changed from ' . audit_value_label($pdo, 'setting_value', $oldSettingValue) . ' to ' . audit_value_label($pdo, 'setting_value', $newSettingValue) . '.';
        }
    } elseif (audit_entity_key($entityType) === 'services') {
        $serviceName = $newValue['service_name'] ?? $oldValue['service_name'] ?? audit_lookup_name($pdo, 'service', $entityId);
        $entityLabel = (string) $serviceName;
        $summary = 'Service "' . $serviceName . '" was updated.';
    } elseif (audit_entity_key($entityType) === 'users') {
        $entityLabel = audit_lookup_name($pdo, 'user', $entityId);
        $summary = 'User account ' . $entityLabel . ' was updated.';
    } elseif (audit_entity_key($entityType) === 'stylist_profiles') {
        $entityLabel = audit_lookup_name($pdo, 'stylist', $entityId);
        $summary = 'Stylist ' . $entityLabel . ' was updated.';
    } elseif (audit_entity_key($entityType) === 'promos') {
        $promoName = $newValue['promo_name'] ?? $oldValue['promo_name'] ?? audit_lookup_name($pdo, 'promo', $entityId);
        $entityLabel = (string) $promoName;
        $summary = 'Promo "' . $promoName . '" was updated.';
    }

    if ($summary === '') {
        $changes = audit_changed_fields($pdo, $oldValue, $newValue);
        $summary = $actionLabel . ' for ' . $entityLabel . '.';
        if ($changes) {
            $summary .= ' ' . implode(' ', array_slice($changes, 0, 3));
        }
    }

    return [
        'friendly_action_label' => $actionLabel,
        'friendly_entity_label' => $entityLabel,
        'summary_text' => $summary,
        'technical_old_value' => audit_technical_value($row['old_value'] ?? null),
        'technical_new_value' => audit_technical_value($row['new_value'] ?? null),
    ];
}
