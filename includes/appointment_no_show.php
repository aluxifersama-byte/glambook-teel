<?php

function appointment_setting_int(PDO $pdo, string $key, int $fallback, int $minimum = 0): int
{
    $stmt = $pdo->prepare('SELECT setting_value FROM system_settings WHERE setting_key = :setting_key LIMIT 1');
    $stmt->execute(['setting_key' => $key]);
    $value = $stmt->fetchColumn();

    if (!is_numeric($value)) {
        return max($minimum, $fallback);
    }

    return max($minimum, (int) $value);
}

function appointment_system_audit_user_id(PDO $pdo): int
{
    $stmt = $pdo->query(
        "SELECT user_id
         FROM users
         WHERE role = 'admin' AND is_active = 1
         ORDER BY user_id
         LIMIT 1"
    );
    $userId = $stmt ? (int) $stmt->fetchColumn() : 0;

    if ($userId > 0) {
        return $userId;
    }

    $stmt = $pdo->query('SELECT user_id FROM users ORDER BY user_id LIMIT 1');

    return max(1, (int) ($stmt ? $stmt->fetchColumn() : 1));
}

function process_appointment_no_show(PDO $pdo, int $appointmentId, string $source, ?int $actorUserId = null, ?int $graceMinutes = null, ?string $processorTime = null): array
{
    if ($appointmentId <= 0) {
        return ['success' => false, 'message' => 'Appointment record was not found.'];
    }

    if ($pdo->inTransaction()) {
        throw new RuntimeException('No-show processing must start without an active transaction.');
    }

    $source = $source === 'auto' ? 'auto' : 'manual';
    $currentRole = function_exists('current_user_role') ? current_user_role() : null;
    $ledgerCreatedBy = $source === 'auto' ? 'system' : ($currentRole === 'admin' ? 'admin' : 'receptionist');
    $actionType = $source === 'auto' ? 'auto_no_show' : 'mark_no_show';
    $auditUserId = $actorUserId ?: appointment_system_audit_user_id($pdo);
    $processorTime = $processorTime ?: date('Y-m-d H:i:s');

    try {
        $pdo->beginTransaction();

        $appointmentStmt = $pdo->prepare(
            'SELECT appointment_id, client_id, status
             FROM appointments
             WHERE appointment_id = :appointment_id
             FOR UPDATE'
        );
        $appointmentStmt->execute(['appointment_id' => $appointmentId]);
        $appointment = $appointmentStmt->fetch();

        if (!$appointment) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'Appointment record was not found.'];
        }

        if ($appointment['status'] !== 'Confirmed') {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'Only confirmed appointments can be marked as no-show.'];
        }

        $timingStmt = $pdo->prepare(
            'SELECT check_in_time
             FROM appointment_check_timing
             WHERE appointment_id = :appointment_id
             LIMIT 1'
        );
        $timingStmt->execute(['appointment_id' => $appointmentId]);
        $timing = $timingStmt->fetch();

        if ($timing && $timing['check_in_time'] !== null) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'Checked-in appointments cannot be marked as no-show.'];
        }

        $profileStmt = $pdo->prepare(
            'SELECT reward_points_balance, no_show_count
             FROM client_profiles
             WHERE client_id = :client_id
             FOR UPDATE'
        );
        $profileStmt->execute(['client_id' => (int) $appointment['client_id']]);
        $profile = $profileStmt->fetch();

        if (!$profile) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'Client profile was not found.'];
        }

        $oldBalance = (int) $profile['reward_points_balance'];
        $oldNoShowCount = (int) $profile['no_show_count'];
        $newNoShowCount = $oldNoShowCount + 1;
        $threshold = appointment_setting_int($pdo, 'no_show_reset_threshold', 2, 1);
        $shouldReset = $newNoShowCount >= $threshold;
        $newBalance = $shouldReset ? 0 : $oldBalance;

        $statusStmt = $pdo->prepare("UPDATE appointments SET status = 'No-Show' WHERE appointment_id = :appointment_id AND status = 'Confirmed'");
        $statusStmt->execute(['appointment_id' => $appointmentId]);

        if ($statusStmt->rowCount() !== 1) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'Appointment was already processed.'];
        }

        $clientStmt = $pdo->prepare(
            'UPDATE client_profiles
             SET no_show_count = :no_show_count,
                 reward_points_balance = :reward_points_balance
             WHERE client_id = :client_id'
        );
        $clientStmt->execute([
            'no_show_count' => $newNoShowCount,
            'reward_points_balance' => $newBalance,
            'client_id' => (int) $appointment['client_id'],
        ]);

        $resetLedgerCreated = false;
        if ($shouldReset && $oldBalance > 0) {
            $ledgerStmt = $pdo->prepare(
                "INSERT INTO rewards_ledger (client_id, points_change, reason, related_appointment_id, created_by)
                 VALUES (:client_id, :points_change, 'reset', :appointment_id, :created_by)"
            );
            $ledgerStmt->execute([
                'client_id' => (int) $appointment['client_id'],
                'points_change' => -$oldBalance,
                'appointment_id' => $appointmentId,
                'created_by' => $ledgerCreatedBy,
            ]);
            $resetLedgerCreated = true;
        }

        $oldValue = [
            'status' => $appointment['status'],
            'no_show_count' => $oldNoShowCount,
            'reward_points_balance' => $oldBalance,
        ];
        $newValue = [
            'status' => 'No-Show',
            'no_show_count' => $newNoShowCount,
            'reward_points_balance' => $newBalance,
            'reward_reset' => $shouldReset,
            'source' => $source,
            'grace_minutes' => $graceMinutes,
            'processed_at' => $processorTime,
        ];

        $auditStmt = $pdo->prepare(
            'INSERT INTO audit_logs (user_id, action_type, entity_type, entity_id, old_value, new_value)
             VALUES (:user_id, :action_type, :entity_type, :entity_id, :old_value, :new_value)'
        );
        $auditStmt->execute([
            'user_id' => $auditUserId,
            'action_type' => $actionType,
            'entity_type' => 'appointments',
            'entity_id' => $appointmentId,
            'old_value' => json_encode($oldValue),
            'new_value' => json_encode($newValue),
        ]);

        $pdo->commit();

        return [
            'success' => true,
            'message' => $shouldReset ? 'Appointment marked no-show. Client reward points were reset.' : 'Appointment marked no-show successfully.',
            'no_show_count' => $newNoShowCount,
            'reward_reset' => $shouldReset,
            'reset_ledger_created' => $resetLedgerCreated,
        ];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $exception;
    }
}
