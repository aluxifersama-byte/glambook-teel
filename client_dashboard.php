<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/client_context.php';

require_role('client');
date_default_timezone_set('Asia/Manila');

function client_dashboard_format_date(?string $date): string
{
    return $date ? date('M j, Y', strtotime($date)) : '-';
}

function client_dashboard_format_time(?string $time): string
{
    return $time ? date('g:i A', strtotime($time)) : '-';
}

function client_dashboard_status_class(string $status): string
{
    return strtolower(preg_replace('/[^a-z0-9]+/i', '', $status));
}

function client_dashboard_appointment_select_sql(): string
{
    return "
        SELECT
            a.appointment_id,
            a.appointment_date,
            a.start_time,
            a.end_time,
            a.status,
            sp.display_name AS stylist_name,
            sp.level AS stylist_level,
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
    ";
}

$pdo = get_db_connection();
$clientId = (int) current_user_id();
$now = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
$today = $now->format('Y-m-d');
$currentTime = $now->format('H:i:s');
$clientContext = current_client_context();

$profileStmt = $pdo->prepare(
    "SELECT
        u.email,
        u.phone_number,
        cp.fname,
        cp.lname,
        cp.allergies_text,
        cp.allergies_consent,
        cp.reward_points_balance,
        cp.no_show_count
     FROM users u
     INNER JOIN client_profiles cp ON cp.client_id = u.user_id
     WHERE u.user_id = :client_id
       AND u.role = 'client'
     LIMIT 1"
);
$profileStmt->execute(['client_id' => $clientId]);
$profile = $profileStmt->fetch();

if ($profile) {
    $clientName = trim($profile['fname'] . ' ' . $profile['lname']);
    $clientContext['name'] = $clientName !== '' ? $clientName : $clientContext['name'];
    $clientContext['first_name'] = $profile['fname'];
    $clientContext['last_name'] = $profile['lname'];
    $clientContext['email'] = $profile['email'];
    $clientContext['phone_number'] = $profile['phone_number'];
    $clientContext['allergies_text'] = $profile['allergies_text'] ?? '';
    $clientContext['allergies_consent'] = (int) $profile['allergies_consent'];
    $clientContext['reward_points_balance'] = (int) $profile['reward_points_balance'];
    $clientContext['no_show_count'] = (int) $profile['no_show_count'];
    $clientContext['initial'] = strtoupper(substr($clientContext['name'] ?: 'C', 0, 1));
}

$nextAppointmentStmt = $pdo->prepare(
    client_dashboard_appointment_select_sql() . "
        WHERE a.client_id = :client_id
          AND a.status = 'Confirmed'
          AND (
              a.appointment_date > :future_date
              OR (a.appointment_date = :current_date AND a.start_time >= :current_time)
          )
        ORDER BY a.appointment_date ASC, a.start_time ASC
        LIMIT 1"
);
$nextAppointmentStmt->execute([
    'client_id' => $clientId,
    'future_date' => $today,
    'current_date' => $today,
    'current_time' => $currentTime,
]);
$nextAppointment = $nextAppointmentStmt->fetch() ?: null;

$historyStmt = $pdo->prepare(
    client_dashboard_appointment_select_sql() . "
        WHERE a.client_id = :client_id
        ORDER BY a.appointment_date DESC, a.start_time DESC
        LIMIT 5"
);
$historyStmt->execute(['client_id' => $clientId]);
$historyAppointments = $historyStmt->fetchAll();

$eligibleReviewsStmt = $pdo->prepare(
    "SELECT COUNT(*)
     FROM appointments a
     LEFT JOIN reviews r ON r.appointment_id = a.appointment_id
     WHERE a.client_id = :client_id
       AND a.status = 'Completed'
       AND a.updated_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
       AND r.review_id IS NULL"
);
$eligibleReviewsStmt->execute(['client_id' => $clientId]);
$eligibleReviewCount = (int) $eligibleReviewsStmt->fetchColumn();

$promosStmt = $pdo->prepare(
    'SELECT promo_id, promo_name, description
     FROM promos
     WHERE is_active = 1
     ORDER BY updated_at DESC, promo_id DESC
     LIMIT 4'
);
$promosStmt->execute();
$activePromos = $promosStmt->fetchAll();

$quickActions = [
    ['label' => 'Book Appointment', 'url' => 'booking.php', 'icon' => 'event_available'],
    ['label' => 'Upcoming', 'url' => 'client_upcoming.php', 'icon' => 'calendar_month'],
    ['label' => 'History', 'url' => 'client_history.php', 'icon' => 'history'],
    ['label' => 'Rewards', 'url' => 'client_rewards.php', 'icon' => 'redeem'],
    ['label' => 'Reviews', 'url' => 'client_reviews.php', 'icon' => 'rate_review'],
    ['label' => 'Profile', 'url' => 'client_profile.php', 'icon' => 'person'],
];

$pageTitle = 'Client Dashboard | GlamBook';
$bodyClass = 'client-page';
$mainClass = 'client-app-shell';
$showSiteHeader = false;
$showSiteFooter = false;
$activeClientPage = 'dashboard';

require_once __DIR__ . '/includes/header.php';
?>

<div class="client-layout">
    <?php require __DIR__ . '/includes/client_sidebar.php'; ?>

    <section class="client-content">
        <p class="client-kicker">GlamBook Client Experience</p>
        <h1>Welcome back, <?= e($clientContext['name']) ?></h1>
        <p class="client-subtitle">Signed in as <?= e($clientContext['email']) ?>.</p>

        <div class="client-stat-grid dashboard-client-stat-grid">
            <article class="client-card client-stat-card">
                <h2>Next Appointment</h2>
                <p><?= $nextAppointment ? e(client_dashboard_format_date($nextAppointment['appointment_date'])) : 'No upcoming appointment yet.' ?></p>
            </article>
            <article class="client-card client-stat-card">
                <h2>Reward Points</h2>
                <p><?= e((string) $clientContext['reward_points_balance']) ?> points</p>
            </article>
            <article class="client-card client-stat-card">
                <h2>Pending Reviews</h2>
                <p><?= e((string) $eligibleReviewCount) ?> appointment<?= $eligibleReviewCount === 1 ? '' : 's' ?></p>
            </article>
            <article class="client-card client-stat-card">
                <h2>Active Promos</h2>
                <p><?= e((string) count($activePromos)) ?> offer<?= count($activePromos) === 1 ? '' : 's' ?></p>
            </article>
        </div>

        <article class="client-card client-quick-actions-card">
            <div class="section-header-row">
                <h2>Quick Actions</h2>
            </div>
            <div class="client-quick-action-grid">
                <?php foreach ($quickActions as $action): ?>
                    <a class="quick-action-tile" href="<?= e(app_url($action['url'])) ?>">
                        <span class="quick-action-icon material-symbols-rounded" aria-hidden="true"><?= e($action['icon']) ?></span>
                        <strong><?= e($action['label']) ?></strong>
                    </a>
                <?php endforeach; ?>
            </div>
        </article>

        <div class="client-dashboard-grid">
            <article class="client-card client-dashboard-next-card">
                <div class="section-header-row">
                    <h2>Next Upcoming Appointment</h2>
                    <a class="client-btn outline-btn" href="<?= e(app_url('client_upcoming.php')) ?>">Go to Upcoming</a>
                </div>

                <?php if (!$nextAppointment): ?>
                    <p>No upcoming appointment yet.</p>
                    <a class="client-btn" href="<?= e(app_url('booking.php')) ?>">Book Appointment</a>
                <?php else: ?>
                    <div class="appointment-card-head">
                        <span class="appointment-number">Appointment #<?= e((string) $nextAppointment['appointment_id']) ?></span>
                        <span class="status-chip <?= e(client_dashboard_status_class($nextAppointment['status'])) ?>"><?= e($nextAppointment['status']) ?></span>
                    </div>
                    <h2><?= e($nextAppointment['service_names']) ?></h2>
                    <dl class="detail-grid">
                        <dt>Date</dt><dd><?= e(client_dashboard_format_date($nextAppointment['appointment_date'])) ?></dd>
                        <dt>Time</dt><dd><?= e(client_dashboard_format_time($nextAppointment['start_time']) . ' - ' . client_dashboard_format_time($nextAppointment['end_time'])) ?></dd>
                        <dt>Stylist</dt><dd><?= e($nextAppointment['stylist_name'] . ' - ' . $nextAppointment['stylist_level']) ?></dd>
                        <dt>Services</dt><dd><?= e($nextAppointment['service_names']) ?></dd>
                    </dl>
                    <a class="client-btn" href="<?= e(app_url('client_appointment_details.php?id=' . (int) $nextAppointment['appointment_id'])) ?>">View Details</a>
                <?php endif; ?>
            </article>

            <article class="client-card reward-balance-card">
                <div class="section-header-row">
                    <h2>Rewards Summary</h2>
                    <a class="client-btn outline-btn" href="<?= e(app_url('client_rewards.php')) ?>">View Rewards</a>
                </div>
                <p class="points-balance"><?= e((string) $clientContext['reward_points_balance']) ?> points</p>
                <p><strong>No-show count:</strong> <?= e((string) $clientContext['no_show_count']) ?></p>
                <p class="reward-note">Rewards are view-only online. Redemption is handled in-salon by salon staff.</p>
            </article>
        </div>

        <div class="client-dashboard-grid">
            <article class="client-card">
                <div class="section-header-row">
                    <div>
                        <h2>Review Shortcut</h2>
                        <p class="form-note">Completed appointments can be reviewed within 7 days.</p>
                    </div>
                    <a class="client-btn outline-btn" href="<?= e(app_url('client_reviews.php')) ?>">Submit Review</a>
                </div>
                <?php if ($eligibleReviewCount > 0): ?>
                    <p>You have <?= e((string) $eligibleReviewCount) ?> appointment<?= $eligibleReviewCount === 1 ? '' : 's' ?> eligible for review.</p>
                <?php else: ?>
                    <p>No pending reviews.</p>
                <?php endif; ?>
            </article>

            <article class="client-card">
                <div class="section-header-row">
                    <h2>Active Promos</h2>
                </div>
                <?php if (!$activePromos): ?>
                    <p>No active promos at the moment.</p>
                <?php else: ?>
                    <div class="client-promo-preview-list">
                        <?php foreach ($activePromos as $promo): ?>
                            <section>
                                <strong><?= e($promo['promo_name']) ?></strong>
                                <p><?= e(trim((string) $promo['description']) !== '' ? $promo['description'] : 'Ask the salon staff for details about this promo.') ?></p>
                            </section>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </article>
        </div>

        <article class="client-card">
            <div class="section-header-row">
                <div>
                    <h2>Recent Appointment History</h2>
                    <p class="form-note">Latest appointments from newest to oldest.</p>
                </div>
                <a class="client-btn outline-btn" href="<?= e(app_url('client_history.php')) ?>">View Appointment History</a>
            </div>

            <div class="client-table-wrap">
                <table class="client-table client-dashboard-history-table">
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Services</th>
                            <th>Stylist</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!$historyAppointments): ?>
                            <tr><td colspan="4">Your appointments will appear here after booking.</td></tr>
                        <?php endif; ?>

                        <?php foreach ($historyAppointments as $appointment): ?>
                            <tr>
                                <td><?= e(client_dashboard_format_date($appointment['appointment_date'])) ?></td>
                                <td><?= e($appointment['service_names']) ?></td>
                                <td><?= e($appointment['stylist_name']) ?></td>
                                <td><span class="status-chip <?= e(client_dashboard_status_class($appointment['status'])) ?>"><?= e($appointment['status']) ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </article>
    </section>
</div>

<?php
require_once __DIR__ . '/includes/footer.php';
?>
