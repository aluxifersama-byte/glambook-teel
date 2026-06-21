<?php
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/notification_jobs.php';

date_default_timezone_set('Asia/Manila');

const NOTIFICATION_WORKER_LIMIT = 50;
const NOTIFICATION_WORKER_LOG = __DIR__ . '/notification_worker_test.log';

function worker_mask_recipient(string $recipient): string
{
    $recipient = trim($recipient);

    if ($recipient === '') {
        return '';
    }

    if (str_contains($recipient, '@')) {
        [$name, $domain] = array_pad(explode('@', $recipient, 2), 2, '');
        $first = $name !== '' ? substr($name, 0, 1) : '*';

        return $first . '***@' . $domain;
    }

    $digits = preg_replace('/\D+/', '', $recipient);
    if (strlen($digits) <= 4) {
        return '****';
    }

    return str_repeat('*', max(0, strlen($digits) - 4)) . substr($digits, -4);
}

function worker_log(string $message): void
{
    error_log('[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL, 3, NOTIFICATION_WORKER_LOG);
}

function worker_fetch_due_jobs(PDO $pdo): array
{
    $stmt = $pdo->prepare(
        "SELECT
            nj.notification_job_id,
            nj.recipient_value,
            nj.channel,
            nj.appointment_id,
            nj.message_type,
            nj.scheduled_time,
            a.appointment_id AS existing_appointment_id
         FROM notification_jobs nj
         LEFT JOIN appointments a ON a.appointment_id = nj.appointment_id
         WHERE nj.status = 'scheduled'
           AND nj.scheduled_time <= NOW()
         ORDER BY nj.scheduled_time ASC, nj.notification_job_id ASC
         LIMIT " . NOTIFICATION_WORKER_LIMIT
    );
    $stmt->execute();

    return $stmt->fetchAll();
}

function worker_fail_job(PDO $pdo, int $jobId, string $reason): void
{
    $stmt = $pdo->prepare(
        "UPDATE notification_jobs
         SET status = 'failed',
             sent_at = NULL,
             failed_reason = :failed_reason
         WHERE notification_job_id = :notification_job_id
           AND status = 'scheduled'"
    );
    $stmt->execute([
        'failed_reason' => $reason,
        'notification_job_id' => $jobId,
    ]);
}

function worker_mark_sent(PDO $pdo, int $jobId): void
{
    $stmt = $pdo->prepare(
        "UPDATE notification_jobs
         SET status = 'sent',
             sent_at = NOW(),
             failed_reason = NULL
         WHERE notification_job_id = :notification_job_id
           AND status = 'scheduled'"
    );
    $stmt->execute(['notification_job_id' => $jobId]);
}

function worker_validate_job(array $job, array $settings): string
{
    $recipient = trim((string) ($job['recipient_value'] ?? ''));
    $channel = (string) ($job['channel'] ?? '');
    $messageType = trim((string) ($job['message_type'] ?? ''));
    $appointmentExists = (int) ($job['existing_appointment_id'] ?? 0) > 0;

    if ($recipient === '') {
        return 'Recipient value is missing.';
    }

    if (!in_array($channel, ['sms', 'email'], true)) {
        return 'Notification channel is invalid.';
    }

    if ($messageType === '') {
        return 'Message type is missing.';
    }

    if (!$appointmentExists) {
        return 'Related appointment was not found.';
    }

    if ($channel === 'sms' && !$settings['sms_enabled']) {
        return 'SMS notifications disabled at processing time.';
    }

    if ($channel === 'email' && !$settings['email_enabled']) {
        return 'Email notifications disabled at processing time.';
    }

    return '';
}

function worker_process_job(PDO $pdo, array $job): string
{
    $jobId = (int) $job['notification_job_id'];
    $settings = notification_settings($pdo);
    $failureReason = worker_validate_job($job, $settings);

    if ($failureReason !== '') {
        worker_fail_job($pdo, $jobId, $failureReason);
        worker_log(
            'FAILED notification_job_id=' . $jobId .
            ' channel=' . ($job['channel'] ?? '-') .
            ' recipient=' . worker_mask_recipient((string) ($job['recipient_value'] ?? '')) .
            ' message_type=' . ($job['message_type'] ?? '-') .
            ' appointment_id=' . (int) ($job['appointment_id'] ?? 0) .
            ' reason="' . $failureReason . '" TEST MODE - not actually sent'
        );

        return 'failed';
    }

    // Future live mode:
    // - If channel is sms, call the Twilio sender here.
    // - If channel is email, call the SMTP/email sender here.
    // This school-project worker currently demonstrates the pipeline only.
    worker_mark_sent($pdo, $jobId);
    worker_log(
        'SENT notification_job_id=' . $jobId .
        ' channel=' . $job['channel'] .
        ' recipient=' . worker_mask_recipient((string) $job['recipient_value']) .
        ' message_type=' . $job['message_type'] .
        ' appointment_id=' . (int) $job['appointment_id'] .
        ' processed_at=' . date('Y-m-d H:i:s') .
        ' TEST MODE - not actually sent'
    );

    return 'sent';
}

$processed = 0;
$failed = 0;

try {
    $pdo = get_db_connection();
    $jobs = worker_fetch_due_jobs($pdo);

    foreach ($jobs as $job) {
        $result = worker_process_job($pdo, $job);

        if ($result === 'sent') {
            $processed++;
        } elseif ($result === 'failed') {
            $failed++;
        }
    }
} catch (Throwable $exception) {
    worker_log('WORKER ERROR ' . $exception->getMessage());

    if (PHP_SAPI !== 'cli') {
        header('Content-Type: text/plain; charset=utf-8');
    }

    echo 'Notification worker failed. Test mode only.' . PHP_EOL;
    exit(1);
}

if (PHP_SAPI !== 'cli') {
    header('Content-Type: text/plain; charset=utf-8');
}

echo 'Processed ' . $processed . ' notification jobs. Failed ' . $failed . ' notification jobs. Test mode only.' . PHP_EOL;
