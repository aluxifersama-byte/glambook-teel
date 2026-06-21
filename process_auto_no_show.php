<?php
/**
 * GlamBook automatic no-show processor.
 *
 * XAMPP/manual run:
 *   C:\xampp\php\php.exe C:\xampp\htdocs\glambook\process_auto_no_show.php
 *
 * Cron example:
 *   * * * * * /usr/bin/php /path/to/glambook/process_auto_no_show.php
 *
 * This script is idempotent: it only processes appointments that are still Confirmed
 * and have no check-in time.
 */
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/appointment_no_show.php';

date_default_timezone_set('Asia/Manila');

function auto_no_show_log(string $message): void
{
    error_log('[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL, 3, __DIR__ . '/auto_no_show_processor.log');
}

try {
    $pdo = get_db_connection();
    $enabled = appointment_setting_int($pdo, 'auto_no_show_enabled', 1, 0);

    if ($enabled !== 1) {
        echo "Automatic no-show processing is disabled.\n";
        exit;
    }

    $graceMinutes = appointment_setting_int($pdo, 'auto_no_show_grace_minutes', 15, 1);
    $now = date('Y-m-d H:i:s');

    $stmt = $pdo->prepare(
        "SELECT a.appointment_id
         FROM appointments a
         LEFT JOIN appointment_check_timing act ON act.appointment_id = a.appointment_id
         WHERE a.status = 'Confirmed'
           AND act.check_in_time IS NULL
           AND TIMESTAMP(a.appointment_date, a.start_time) <= DATE_SUB(:now_time, INTERVAL {$graceMinutes} MINUTE)
         ORDER BY a.appointment_date, a.start_time"
    );
    $stmt->execute(['now_time' => $now]);
    $appointmentIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

    $processed = 0;
    $skipped = 0;

    foreach ($appointmentIds as $appointmentId) {
        try {
            $result = process_appointment_no_show($pdo, $appointmentId, 'auto', null, $graceMinutes, $now);

            if (!empty($result['success'])) {
                $processed++;
            } else {
                $skipped++;
                auto_no_show_log('Skipped appointment #' . $appointmentId . ': ' . ($result['message'] ?? 'not eligible'));
            }
        } catch (Throwable $exception) {
            $skipped++;
            auto_no_show_log('Failed appointment #' . $appointmentId . ': ' . $exception->getMessage());
        }
    }

    echo 'Auto no-show complete. Processed: ' . $processed . '. Skipped: ' . $skipped . ".\n";
} catch (Throwable $exception) {
    auto_no_show_log('Processor failed: ' . $exception->getMessage());
    echo "Auto no-show processor failed. Check auto_no_show_processor.log.\n";
    exit(1);
}
