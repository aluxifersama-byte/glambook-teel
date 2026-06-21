<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/client_context.php';

require_role('client');
date_default_timezone_set('Asia/Manila');

$pdo = get_db_connection();
$clientId = (int) current_user_id();
$clientContext = current_client_context();

function client_rewards_datetime(?string $dateTime): string
{
    return $dateTime ? date('M j, Y g:i A', strtotime($dateTime)) : '-';
}

function client_rewards_date(?string $date): string
{
    return $date ? date('M j, Y', strtotime($date)) : '-';
}

function client_rewards_time(?string $time): string
{
    return $time ? date('g:i A', strtotime($time)) : '-';
}

function client_rewards_reason_label(string $reason): string
{
    if ($reason === 'earned') {
        return 'Earned after completed appointment';
    }

    if ($reason === 'redeemed') {
        return 'Redeemed in salon';
    }

    if ($reason === 'reset') {
        return 'Reset after no-show policy';
    }

    return ucfirst($reason);
}

$profileStmt = $pdo->prepare(
    'SELECT reward_points_balance, no_show_count
     FROM client_profiles
     WHERE client_id = :client_id
     LIMIT 1'
);
$profileStmt->execute([':client_id' => $clientId]);
$profile = $profileStmt->fetch() ?: [
    'reward_points_balance' => 0,
    'no_show_count' => 0,
];

$ledgerStmt = $pdo->prepare(
    "SELECT
        rl.ledger_id,
        rl.points_change,
        rl.reason,
        rl.related_appointment_id,
        rl.created_at,
        a.appointment_date,
        a.start_time,
        a.end_time,
        COALESCE(svc.service_names, '-') AS service_names
     FROM rewards_ledger rl
     LEFT JOIN appointments a
        ON a.appointment_id = rl.related_appointment_id
       AND a.client_id = rl.client_id
     LEFT JOIN (
        SELECT
            aps.appointment_id,
            GROUP_CONCAT(s.service_name ORDER BY s.service_name SEPARATOR ', ') AS service_names
        FROM appointment_services aps
        INNER JOIN services s ON s.service_id = aps.service_id
        GROUP BY aps.appointment_id
     ) svc ON svc.appointment_id = a.appointment_id
     WHERE rl.client_id = :client_id
     ORDER BY rl.created_at DESC, rl.ledger_id DESC"
);
$ledgerStmt->execute([':client_id' => $clientId]);
$ledgerEntries = $ledgerStmt->fetchAll();

$pageTitle = 'Rewards | GlamBook';
$bodyClass = 'client-page';
$mainClass = 'client-app-shell';
$showSiteHeader = false;
$showSiteFooter = false;
$activeClientPage = 'rewards';

require_once __DIR__ . '/includes/header.php';
?>

<div class="client-layout">
    <?php require __DIR__ . '/includes/client_sidebar.php'; ?>

    <section class="client-content">
        <p class="client-kicker">GlamBook Client Experience</p>
        <h1>Rewards</h1>
        <p class="client-subtitle">View your current points balance and reward history.</p>

        <div class="rewards-grid">
            <article class="client-card reward-balance-card">
                <h2>Reward Points Balance</h2>
                <p class="points-balance"><?= (int) $profile['reward_points_balance'] ?> points</p>
                <p><strong>No-show count:</strong> <?= (int) $profile['no_show_count'] ?></p>
                <p class="reward-note">Rewards are view-only here. In-salon redemption is handled by salon staff.</p>
            </article>

            <article class="client-card rewards-policy-card">
                <h2>Reward Policy</h2>
                <ul class="policy-list">
                    <li>Points are earned only after an appointment is marked Completed.</li>
                    <li>Points are based on the completed appointment services.</li>
                    <li>Points are redeemed in-salon through receptionist or admin staff.</li>
                    <li>Two no-shows may reset reward points according to salon policy.</li>
                </ul>
            </article>
        </div>

        <article class="client-card">
            <div class="section-header-row">
                <div>
                    <h2>Rewards History</h2>
                    <p class="form-note">Every balance change is listed from newest to oldest.</p>
                </div>
                <span class="admin-chip"><?= count($ledgerEntries) ?> entries</span>
            </div>

            <div class="client-table-wrap">
                <table class="client-table frontdesk-ledger-table">
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Activity</th>
                            <th>Appointment</th>
                            <th>Services</th>
                            <th>Points</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($ledgerEntries)): ?>
                            <tr>
                                <td colspan="5">You do not have rewards history yet.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($ledgerEntries as $entry): ?>
                                <tr>
                                    <td><?= e(client_rewards_datetime($entry['created_at'])) ?></td>
                                    <td><?= e(client_rewards_reason_label($entry['reason'])) ?></td>
                                    <td>
                                        <?php if ($entry['related_appointment_id']): ?>
                                            #<?= (int) $entry['related_appointment_id'] ?><br>
                                            <span class="form-note">
                                                <?= e(client_rewards_date($entry['appointment_date'])) ?>,
                                                <?= e(client_rewards_time($entry['start_time'])) ?> - <?= e(client_rewards_time($entry['end_time'])) ?>
                                            </span>
                                        <?php else: ?>
                                            -
                                        <?php endif; ?>
                                    </td>
                                    <td><?= e($entry['service_names']) ?></td>
                                    <td><?= (int) $entry['points_change'] > 0 ? '+' : '' ?><?= (int) $entry['points_change'] ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </article>
    </section>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
