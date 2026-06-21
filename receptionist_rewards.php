<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_role(['admin', 'receptionist']);
date_default_timezone_set('Asia/Manila');

$pdo = get_db_connection();
$currentRole = current_user_role() === 'admin' ? 'admin' : 'receptionist';
$isAdmin = $currentRole === 'admin';
$pageTitle = 'Rewards Management | GlamBook';
$bodyClass = $isAdmin ? 'admin-page' : 'receptionist-page';
$mainClass = $isAdmin ? 'admin-app-shell' : 'receptionist-app-shell';
$showSiteHeader = false;
$showSiteFooter = false;
$activeAdminPage = 'users';
$activeReceptionistPage = 'rewards';

function rewards_client_name(array $client): string
{
    return trim($client['fname'] . ' ' . $client['lname']);
}

function rewards_datetime(?string $dateTime): string
{
    return $dateTime ? date('M j, Y g:i A', strtotime($dateTime)) : '-';
}

function rewards_write_audit(PDO $pdo, int $clientId, array $oldValue, array $newValue): void
{
    $stmt = $pdo->prepare(
        "INSERT INTO audit_logs (user_id, action_type, entity_type, entity_id, old_value, new_value)
         VALUES (:user_id, 'redeem_rewards', 'client_profiles', :entity_id, :old_value, :new_value)"
    );
    $stmt->execute([
        ':user_id' => current_user_id(),
        ':entity_id' => $clientId,
        ':old_value' => json_encode($oldValue),
        ':new_value' => json_encode($newValue),
    ]);
}

$search = trim((string) ($_GET['search'] ?? ''));
$selectedClientId = (int) ($_GET['client_id'] ?? $_POST['client_id'] ?? 0);
$successMessage = '';
$errorMessage = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'redeem_points') {
    $redeemClientId = (int) ($_POST['client_id'] ?? 0);
    $redeemAmount = (int) ($_POST['points_to_redeem'] ?? 0);
    $selectedClientId = $redeemClientId;

    try {
        if ($redeemClientId <= 0) {
            throw new RuntimeException('Please choose a client.');
        }

        if ($redeemAmount <= 0) {
            throw new RuntimeException('Points to redeem must be greater than 0.');
        }

        $pdo->beginTransaction();

        $clientStmt = $pdo->prepare(
            "SELECT cp.client_id, cp.fname, cp.lname, cp.reward_points_balance, cp.no_show_count, u.is_active
             FROM client_profiles cp
             INNER JOIN users u ON u.user_id = cp.client_id
             WHERE cp.client_id = :client_id
               AND u.role = 'client'
             FOR UPDATE"
        );
        $clientStmt->execute([':client_id' => $redeemClientId]);
        $client = $clientStmt->fetch();

        if (!$client) {
            throw new RuntimeException('Client record was not found.');
        }

        $currentBalance = (int) $client['reward_points_balance'];
        if ($redeemAmount > $currentBalance) {
            throw new RuntimeException('Redeemed points cannot exceed the current balance.');
        }

        $newBalance = $currentBalance - $redeemAmount;
        if ($newBalance < 0) {
            throw new RuntimeException('Reward balance cannot become negative.');
        }

        $updateStmt = $pdo->prepare(
            'UPDATE client_profiles
             SET reward_points_balance = :reward_points_balance
             WHERE client_id = :client_id'
        );
        $updateStmt->execute([
            ':reward_points_balance' => $newBalance,
            ':client_id' => $redeemClientId,
        ]);

        $ledgerStmt = $pdo->prepare(
            "INSERT INTO rewards_ledger (client_id, points_change, reason, related_appointment_id, created_by)
             VALUES (:client_id, :points_change, 'redeemed', NULL, :created_by)"
        );
        $ledgerStmt->execute([
            ':client_id' => $redeemClientId,
            ':points_change' => -$redeemAmount,
            ':created_by' => $currentRole,
        ]);

        rewards_write_audit(
            $pdo,
            $redeemClientId,
            [
                'reward_points_balance' => $currentBalance,
            ],
            [
                'reward_points_balance' => $newBalance,
                'points_redeemed' => $redeemAmount,
                'created_by' => $currentRole,
            ]
        );

        $pdo->commit();
        $successMessage = 'Reward points redeemed successfully.';
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $errorMessage = $e->getMessage();
    }
}

$clientSql = "
    SELECT
        cp.client_id,
        cp.fname,
        cp.lname,
        cp.reward_points_balance,
        cp.no_show_count,
        u.phone_number,
        u.email,
        u.is_active
    FROM client_profiles cp
    INNER JOIN users u ON u.user_id = cp.client_id
    WHERE u.role = 'client'
";
$clientParams = [];

if ($search !== '') {
    $clientWhere = [];
    add_client_search_filter($clientWhere, $clientParams, $search, 'cp', 'u', 'rewards_client_search');
    $clientSql .= ' AND ' . $clientWhere[0];
}

$clientSql .= ' ORDER BY cp.lname, cp.fname LIMIT 50';
$clientStmt = $pdo->prepare($clientSql);
$clientStmt->execute($clientParams);
$clients = $clientStmt->fetchAll();

if ($selectedClientId <= 0 && !empty($clients)) {
    $selectedClientId = (int) $clients[0]['client_id'];
}

$selectedClient = null;
$ledgerEntries = [];

if ($selectedClientId > 0) {
    $selectedStmt = $pdo->prepare(
        "SELECT
            cp.client_id,
            cp.fname,
            cp.lname,
            cp.reward_points_balance,
            cp.no_show_count,
            u.phone_number,
            u.email,
            u.is_active
         FROM client_profiles cp
         INNER JOIN users u ON u.user_id = cp.client_id
         WHERE cp.client_id = :client_id
           AND u.role = 'client'
         LIMIT 1"
    );
    $selectedStmt->execute([':client_id' => $selectedClientId]);
    $selectedClient = $selectedStmt->fetch() ?: null;
}

if ($selectedClient) {
    $ledgerStmt = $pdo->prepare(
        "SELECT
            ledger_id,
            points_change,
            reason,
            related_appointment_id,
            created_by,
            created_at
         FROM rewards_ledger
         WHERE client_id = :client_id
         ORDER BY created_at DESC, ledger_id DESC
         LIMIT 25"
    );
    $ledgerStmt->execute([':client_id' => (int) $selectedClient['client_id']]);
    $ledgerEntries = $ledgerStmt->fetchAll();
}

require_once __DIR__ . '/includes/header.php';
?>

<div class="<?= e($isAdmin ? 'admin-layout' : 'receptionist-layout') ?>">
    <?php require __DIR__ . ($isAdmin ? '/includes/admin_sidebar.php' : '/includes/receptionist_sidebar.php'); ?>

    <section class="<?= e($isAdmin ? 'admin-content' : 'receptionist-content') ?>">
        <header class="<?= e($isAdmin ? 'admin-topbar' : 'frontdesk-topbar') ?>">
            <div>
                <h1>Rewards Management</h1>
                <p>View reward balances and process in-salon point redemptions.</p>
            </div>
            <div class="topbar-tools">
                <span class="date-pill"><?= e(date('M d, Y')) ?></span>
            </div>
        </header>

        <?php if ($successMessage !== ''): ?>
            <p class="status-message status-success"><?= e($successMessage) ?></p>
        <?php endif; ?>

        <?php if ($errorMessage !== ''): ?>
            <p class="status-message status-error"><?= e($errorMessage) ?></p>
        <?php endif; ?>

        <form class="client-card client-form appointment-filter-card" method="get" action="<?= e(app_url('receptionist_rewards.php')) ?>">
            <div class="section-header-row">
                <div>
                    <h2>Find Client</h2>
                    <p class="form-note">Search by first name, last name, phone number, or email.</p>
                </div>
                <a class="client-btn outline-btn" href="<?= e(app_url('receptionist_rewards.php')) ?>">Reset</a>
            </div>

            <div class="form-grid">
                <label>
                    <span>Client search</span>
                    <input type="search" name="search" value="<?= e($search) ?>" placeholder="Client name, phone, or email">
                </label>
                <label class="checkbox-row">
                    <button class="client-btn" type="submit">Search</button>
                </label>
            </div>
        </form>

        <div class="lookup-grid receptionist-rewards-top">
            <article class="client-card">
                <div class="section-header-row">
                    <h2>Clients</h2>
                    <span class="admin-chip"><?= count($clients) ?> shown</span>
                </div>

                <div class="client-result-list">
                    <?php if (empty($clients)): ?>
                        <p class="form-note">No clients found yet.</p>
                    <?php else: ?>
                        <?php foreach ($clients as $client): ?>
                            <?php
                            $clientName = rewards_client_name($client);
                            $isSelected = (int) $client['client_id'] === $selectedClientId;
                            $clientUrl = app_url('receptionist_rewards.php?' . http_build_query([
                                'search' => $search,
                                'client_id' => (int) $client['client_id'],
                            ]));
                            ?>
                            <section class="client-result <?= $isSelected ? 'is-selected' : '' ?>">
                                <div>
                                    <h3><?= e($clientName) ?></h3>
                                    <p><?= e($client['phone_number']) ?> &middot; <?= e($client['email']) ?></p>
                                    <p class="form-note">
                                        <?= (int) $client['reward_points_balance'] ?> pts &middot;
                                        <?= (int) $client['no_show_count'] ?> no-show(s)
                                    </p>
                                </div>
                                <div class="client-list-actions">
                                    <span class="status-chip <?= (int) $client['is_active'] === 1 ? 'active' : 'inactive' ?>">
                                        <?= (int) $client['is_active'] === 1 ? 'Active' : 'Inactive' ?>
                                    </span>
                                    <a class="client-btn outline-btn" href="<?= e($clientUrl) ?>">View Rewards</a>
                                </div>
                            </section>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </article>

            <aside class="client-card reward-balance-card">
                <?php if (!$selectedClient): ?>
                    <h2>Selected Client</h2>
                    <p class="form-note">Choose a client to view balance and redeem points.</p>
                <?php else: ?>
                    <h2><?= e(rewards_client_name($selectedClient)) ?></h2>
                    <p><?= e($selectedClient['phone_number']) ?> &middot; <?= e($selectedClient['email']) ?></p>
                    <p class="points-balance"><?= (int) $selectedClient['reward_points_balance'] ?> points</p>
                    <div class="client-detail-stats">
                        <section>
                            <strong>No-Show Count</strong>
                            <p><?= (int) $selectedClient['no_show_count'] ?></p>
                        </section>
                        <section>
                            <strong>Account Status</strong>
                            <p><?= (int) $selectedClient['is_active'] === 1 ? 'Active' : 'Inactive' ?></p>
                        </section>
                    </div>

                    <p class="reward-note">Manual redemption is in-salon only. The balance cannot go below zero.</p>

                    <form class="client-form rewards-redeem-form" method="post" action="<?= e(app_url('receptionist_rewards.php?' . http_build_query(['search' => $search, 'client_id' => (int) $selectedClient['client_id']]))) ?>">
                        <input type="hidden" name="action" value="redeem_points">
                        <input type="hidden" name="client_id" value="<?= (int) $selectedClient['client_id'] ?>">
                        <label>
                            <span>Points to Redeem</span>
                            <input type="number" name="points_to_redeem" min="1" max="<?= (int) $selectedClient['reward_points_balance'] ?>" placeholder="Enter points" <?= (int) $selectedClient['reward_points_balance'] <= 0 ? 'disabled' : '' ?> required>
                        </label>
                        <button class="client-btn" type="submit" <?= (int) $selectedClient['reward_points_balance'] <= 0 ? 'disabled' : '' ?>>Redeem Points</button>
                    </form>

                    <?php if ((int) $selectedClient['reward_points_balance'] <= 0): ?>
                        <p class="form-note">This client has no available points to redeem.</p>
                    <?php endif; ?>
                <?php endif; ?>
            </aside>
        </div>

        <article class="client-card client-history-section">
            <div class="section-header-row">
                <div>
                    <h2>Rewards Ledger</h2>
                    <p class="form-note">Every reward balance change is recorded here.</p>
                </div>
                <span class="admin-chip"><?= count($ledgerEntries) ?> entries</span>
            </div>

            <div class="client-table-wrap">
                <table class="client-table frontdesk-ledger-table">
                    <thead>
                        <tr>
                            <th>Points Change</th>
                            <th>Reason</th>
                            <th>Related Appointment</th>
                            <th>Created By</th>
                            <th>Created At</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!$selectedClient): ?>
                            <tr>
                                <td colspan="5">Choose a client to view ledger history.</td>
                            </tr>
                        <?php elseif (empty($ledgerEntries)): ?>
                            <tr>
                                <td colspan="5">No rewards ledger entries yet.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($ledgerEntries as $entry): ?>
                                <tr>
                                    <td><?= (int) $entry['points_change'] ?></td>
                                    <td><?= e(ucfirst($entry['reason'])) ?></td>
                                    <td><?= $entry['related_appointment_id'] ? '#' . (int) $entry['related_appointment_id'] : '-' ?></td>
                                    <td><?= e($entry['created_by']) ?></td>
                                    <td><?= e(rewards_datetime($entry['created_at'])) ?></td>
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
