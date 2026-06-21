<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_role(['admin', 'receptionist']);
date_default_timezone_set('Asia/Manila');

$pdo = get_db_connection();
$currentRole = current_user_role();
$isAdmin = $currentRole === 'admin';
$pageTitle = 'Client Management | GlamBook';
$bodyClass = $isAdmin ? 'admin-page' : 'receptionist-page';
$mainClass = $isAdmin ? 'admin-app-shell' : 'receptionist-app-shell';
$showSiteHeader = false;
$showSiteFooter = false;
$activeAdminPage = 'users';
$activeReceptionistPage = 'clients';

function client_lookup_status_class(int $isActive): string
{
    return $isActive === 1 ? 'active' : 'inactive';
}

function client_lookup_date(?string $date): string
{
    return $date ? date('M j, Y', strtotime($date)) : '-';
}

function client_lookup_time(?string $time): string
{
    return $time ? date('g:i A', strtotime($time)) : '-';
}

$search = trim((string) ($_GET['search'] ?? ''));
$selectedClientId = (int) ($_GET['client_id'] ?? 0);

$clientSql = "
    SELECT
        cp.client_id,
        cp.fname,
        cp.lname,
        cp.reward_points_balance,
        cp.no_show_count,
        cp.created_at AS profile_created_at,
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
    add_client_search_filter($clientWhere, $clientParams, $search, 'cp', 'u', 'lookup_client_search');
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
$appointments = [];
$ledgerEntries = [];

if ($selectedClientId > 0) {
    $detailStmt = $pdo->prepare(
        "SELECT
            cp.client_id,
            cp.fname,
            cp.lname,
            cp.allergies_text,
            cp.allergies_consent,
            cp.reward_points_balance,
            cp.no_show_count,
            cp.created_at,
            cp.updated_at,
            u.phone_number,
            u.email,
            u.is_active
         FROM client_profiles cp
         INNER JOIN users u ON u.user_id = cp.client_id
         WHERE cp.client_id = :client_id
           AND u.role = 'client'
         LIMIT 1"
    );
    $detailStmt->execute([':client_id' => $selectedClientId]);
    $selectedClient = $detailStmt->fetch() ?: null;
}

if ($selectedClient) {
    $appointmentStmt = $pdo->prepare(
        "SELECT
            a.appointment_id,
            a.appointment_date,
            a.start_time,
            a.end_time,
            a.status,
            a.cancellation_reason,
            sp.display_name AS stylist_name,
            COALESCE(svc.service_names, '-') AS service_names
         FROM appointments a
         INNER JOIN stylist_profiles sp ON sp.stylist_id = a.stylist_id
         LEFT JOIN (
            SELECT
                aps.appointment_id,
                GROUP_CONCAT(s.service_name ORDER BY s.service_name SEPARATOR ', ') AS service_names
            FROM appointment_services aps
            INNER JOIN services s ON s.service_id = aps.service_id
            GROUP BY aps.appointment_id
         ) svc ON svc.appointment_id = a.appointment_id
         WHERE a.client_id = :client_id
         ORDER BY a.appointment_date DESC, a.start_time DESC
         LIMIT 20"
    );
    $appointmentStmt->execute([':client_id' => (int) $selectedClient['client_id']]);
    $appointments = $appointmentStmt->fetchAll();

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
         LIMIT 10"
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
                <h1><?= e($isAdmin ? 'Client Management' : 'Client Lookup') ?></h1>
                <p>Search clients, review profile details, appointments, rewards, and no-show information.</p>
            </div>
            <div class="topbar-tools">
                <span class="date-pill"><?= e(date('M d, Y')) ?></span>
            </div>
        </header>

        <form class="client-card client-form appointment-filter-card" method="get" action="<?= e(app_url('receptionist_client_lookup.php')) ?>">
            <div class="section-header-row">
                <div>
                    <h2>Find Clients</h2>
                    <p class="form-note">Search by first name, last name, phone number, or email.</p>
                </div>
                <a class="client-btn outline-btn" href="<?= e(app_url('receptionist_client_lookup.php')) ?>">Reset</a>
            </div>

            <div class="form-grid">
                <label>
                    <span>Client search</span>
                    <input type="search" name="search" value="<?= e($search) ?>" placeholder="Maria, 0917, or email">
                </label>
                <label class="checkbox-row">
                    <button class="client-btn" type="submit">Search</button>
                </label>
            </div>
        </form>

        <div class="lookup-grid">
            <article class="client-card">
                <div class="section-header-row">
                    <h2>Client List</h2>
                    <span class="admin-chip"><?= count($clients) ?> shown</span>
                </div>

                <div class="client-result-list">
                    <?php if (empty($clients)): ?>
                        <p class="form-note">No clients found yet.</p>
                    <?php else: ?>
                        <?php foreach ($clients as $client): ?>
                            <?php
                            $clientName = trim($client['fname'] . ' ' . $client['lname']);
                            $isSelected = (int) $client['client_id'] === $selectedClientId;
                            $detailUrl = app_url('receptionist_client_lookup.php?' . http_build_query([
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
                                    <span class="status-chip <?= e(client_lookup_status_class((int) $client['is_active'])) ?>">
                                        <?= (int) $client['is_active'] === 1 ? 'Active' : 'Inactive' ?>
                                    </span>
                                    <a class="client-btn outline-btn" href="<?= e($detailUrl) ?>">View Client</a>
                                </div>
                            </section>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </article>

            <article class="client-card client-detail-panel">
                <?php if (!$selectedClient): ?>
                    <h2>No Client Selected</h2>
                    <p class="form-note">Search for a client or choose one from the list.</p>
                <?php else: ?>
                    <?php $selectedName = trim($selectedClient['fname'] . ' ' . $selectedClient['lname']); ?>
                    <div class="section-header-row">
                        <div>
                            <h2><?= e($selectedName) ?></h2>
                            <p><?= e($selectedClient['phone_number']) ?> &middot; <?= e($selectedClient['email']) ?></p>
                        </div>
                        <span class="status-chip <?= e(client_lookup_status_class((int) $selectedClient['is_active'])) ?>">
                            <?= (int) $selectedClient['is_active'] === 1 ? 'Active' : 'Inactive' ?>
                        </span>
                    </div>

                    <div class="client-detail-stats">
                        <section>
                            <strong>Reward Points</strong>
                            <p><?= (int) $selectedClient['reward_points_balance'] ?></p>
                        </section>
                        <section>
                            <strong>No-Show Count</strong>
                            <p><?= (int) $selectedClient['no_show_count'] ?></p>
                        </section>
                        <section>
                            <strong>Account Status</strong>
                            <p><?= (int) $selectedClient['is_active'] === 1 ? 'Active' : 'Inactive' ?></p>
                        </section>
                        <section>
                            <strong>Created Date</strong>
                            <p><?= e(client_lookup_date($selectedClient['created_at'])) ?></p>
                        </section>
                    </div>

                    <section class="allergy-box">
                        <strong>Allergies</strong>
                        <?php if ((int) $selectedClient['allergies_consent'] === 1 && trim((string) $selectedClient['allergies_text']) !== ''): ?>
                            <p><?= nl2br(e($selectedClient['allergies_text'])) ?></p>
                        <?php elseif ((int) $selectedClient['allergies_consent'] === 1): ?>
                            <p>No allergies listed.</p>
                        <?php else: ?>
                            <p>Allergy details are hidden because consent is not enabled.</p>
                        <?php endif; ?>
                    </section>

                    <div class="appointment-actions">
                        <a class="client-btn" href="<?= e(app_url('staff_manual_booking.php?client_id=' . (int) $selectedClient['client_id'])) ?>">Create Manual Booking</a>
                    </div>

                    <section class="client-card client-history-section">
                        <div class="section-header-row">
                            <h2>Appointment History</h2>
                            <span class="admin-chip"><?= count($appointments) ?> shown</span>
                        </div>

                        <div class="client-table-wrap">
                            <table class="client-table frontdesk-client-table">
                                <thead>
                                    <tr>
                                        <th>ID</th>
                                        <th>Services</th>
                                        <th>Stylist</th>
                                        <th>Date</th>
                                        <th>Time</th>
                                        <th>Status</th>
                                        <th>Cancellation Reason</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($appointments)): ?>
                                        <tr>
                                            <td colspan="7">No appointments found for this client.</td>
                                        </tr>
                                    <?php else: ?>
                                        <?php foreach ($appointments as $appointment): ?>
                                            <tr>
                                                <td>#<?= (int) $appointment['appointment_id'] ?></td>
                                                <td><?= e($appointment['service_names']) ?></td>
                                                <td><?= e($appointment['stylist_name']) ?></td>
                                                <td><?= e(client_lookup_date($appointment['appointment_date'])) ?></td>
                                                <td><?= e(client_lookup_time($appointment['start_time'])) ?> - <?= e(client_lookup_time($appointment['end_time'])) ?></td>
                                                <td>
                                                    <span class="status-chip <?= e(strtolower(str_replace(['-', ' '], '', $appointment['status']))) ?>">
                                                        <?= e($appointment['status']) ?>
                                                    </span>
                                                </td>
                                                <td><?= $appointment['status'] === 'Cancelled' ? e($appointment['cancellation_reason'] ?: '-') : '-' ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </section>

                    <section class="client-card client-history-section">
                        <div class="section-header-row">
                            <h2>Rewards Ledger</h2>
                            <span class="admin-chip"><?= count($ledgerEntries) ?> latest</span>
                        </div>

                        <div class="client-table-wrap">
                            <table class="client-table frontdesk-client-table">
                                <thead>
                                    <tr>
                                        <th>Points</th>
                                        <th>Reason</th>
                                        <th>Appointment</th>
                                        <th>Created By</th>
                                        <th>Created At</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($ledgerEntries)): ?>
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
                                                <td><?= e(date('M j, Y g:i A', strtotime($entry['created_at']))) ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </section>
                <?php endif; ?>
            </article>
        </div>
    </section>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
