<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_role('admin');

$pdo = get_db_connection();
$successMessage = '';
$errorMessages = [];

function reward_service_snapshot(array $service): array
{
    return [
        'service_name' => $service['service_name'] ?? '',
        'reward_points' => (int) ($service['reward_points'] ?? 0),
    ];
}

function reward_setting_snapshot(array $setting): array
{
    return [
        'setting_key' => $setting['setting_key'] ?? 'no_show_reset_threshold',
        'setting_value' => (string) ($setting['setting_value'] ?? ''),
    ];
}

function write_reward_audit(PDO $pdo, string $actionType, string $entityType, int $entityId, ?array $oldValue, ?array $newValue): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO audit_logs (user_id, action_type, entity_type, entity_id, old_value, new_value)
         VALUES (:user_id, :action_type, :entity_type, :entity_id, :old_value, :new_value)'
    );

    $stmt->execute([
        'user_id' => current_user_id(),
        'action_type' => $actionType,
        'entity_type' => $entityType,
        'entity_id' => $entityId,
        'old_value' => $oldValue === null ? null : json_encode($oldValue),
        'new_value' => $newValue === null ? null : json_encode($newValue),
    ]);
}

function load_reward_services(PDO $pdo): array
{
    $stmt = $pdo->query(
        'SELECT service_id, service_name, estimated_duration_minutes, reward_points, is_active
         FROM services
         ORDER BY service_name'
    );

    return $stmt->fetchAll();
}

function load_no_show_threshold_setting(PDO $pdo): ?array
{
    $stmt = $pdo->prepare(
        'SELECT setting_id, setting_key, setting_value, setting_description
         FROM system_settings
         WHERE setting_key = :setting_key
         LIMIT 1'
    );
    $stmt->execute(['setting_key' => 'no_show_reset_threshold']);
    $setting = $stmt->fetch();

    return $setting ?: null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'save_reward_rules') {
            $postedPoints = $_POST['reward_points'] ?? [];
            $postedPoints = is_array($postedPoints) ? $postedPoints : [];
            $thresholdValue = trim($_POST['no_show_reset_threshold'] ?? '');

            $services = load_reward_services($pdo);
            $servicesById = [];

            foreach ($services as $service) {
                $servicesById[(int) $service['service_id']] = $service;
            }

            $cleanPoints = [];

            foreach ($postedPoints as $serviceId => $points) {
                $serviceId = (int) $serviceId;
                $points = trim((string) $points);
                $pointsValue = filter_var($points, FILTER_VALIDATE_INT);

                if (!isset($servicesById[$serviceId])) {
                    $errorMessages[] = 'One service reward row was not found.';
                    continue;
                }

                if ($pointsValue === false || $pointsValue < 0) {
                    $errorMessages[] = $servicesById[$serviceId]['service_name'] . ' reward points must be 0 or higher.';
                    continue;
                }

                $cleanPoints[$serviceId] = $pointsValue;
            }

            $threshold = filter_var($thresholdValue, FILTER_VALIDATE_INT);
            $thresholdSetting = load_no_show_threshold_setting($pdo);

            if ($threshold === false || $threshold < 1) {
                $errorMessages[] = 'No-show reset threshold must be at least 1.';
            }

            if ($thresholdSetting === null) {
                $errorMessages[] = 'No-show reset threshold setting is missing from system_settings.';
            }

            if (!$errorMessages) {
                $pdo->beginTransaction();

                $stmt = $pdo->prepare(
                    'UPDATE services
                     SET reward_points = :reward_points
                     WHERE service_id = :service_id'
                );

                foreach ($cleanPoints as $serviceId => $pointsValue) {
                    $oldService = $servicesById[$serviceId];
                    $stmt->execute([
                        'reward_points' => $pointsValue,
                        'service_id' => $serviceId,
                    ]);

                    $newService = $oldService;
                    $newService['reward_points'] = $pointsValue;

                    if ((int) $oldService['reward_points'] !== $pointsValue) {
                        write_reward_audit(
                            $pdo,
                            'service_reward_points_update',
                            'services',
                            $serviceId,
                            reward_service_snapshot($oldService),
                            reward_service_snapshot($newService)
                        );
                    }
                }

                if ((string) $thresholdSetting['setting_value'] !== (string) $threshold) {
                    $stmt = $pdo->prepare(
                        'UPDATE system_settings
                         SET setting_value = :setting_value,
                             updated_by_user_id = :updated_by_user_id
                         WHERE setting_key = :setting_key'
                    );
                    $stmt->execute([
                        'setting_value' => (string) $threshold,
                        'updated_by_user_id' => current_user_id(),
                        'setting_key' => 'no_show_reset_threshold',
                    ]);

                    $newSetting = $thresholdSetting;
                    $newSetting['setting_value'] = (string) $threshold;

                    write_reward_audit(
                        $pdo,
                        'reward_no_show_threshold_update',
                        'system_settings',
                        (int) $thresholdSetting['setting_id'],
                        reward_setting_snapshot($thresholdSetting),
                        reward_setting_snapshot($newSetting)
                    );
                }

                $pdo->commit();
                $successMessage = 'Reward rules updated successfully.';
            }
        }
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        $errorMessages[] = 'Reward rules could not be saved. Please check the database setup.';
    }
}

$services = load_reward_services($pdo);
$thresholdSetting = load_no_show_threshold_setting($pdo);
$noShowResetThreshold = $thresholdSetting['setting_value'] ?? '2';

$pageTitle = 'Admin Rewards Rules | GlamBook';
$bodyClass = 'admin-page';
$mainClass = 'admin-app-shell';
$showSiteHeader = false;
$showSiteFooter = false;
$activeAdminPage = 'rewards';

require_once __DIR__ . '/includes/header.php';
?>

<div class="admin-layout">
    <?php require __DIR__ . '/includes/admin_sidebar.php'; ?>

    <section class="admin-content">
        <header class="admin-topbar">
            <div><h1>GlamBook Admin</h1><p>Rewards Rules</p></div>
            <div class="topbar-tools">
                <span class="date-pill"><?= e(date('l, F j, Y')) ?></span>
                <label class="search-pill"><span>Search</span><input id="rewardSearch" type="search" placeholder="Search services"></label>
            </div>
        </header>

        <?php if ($successMessage !== ''): ?>
            <p class="status-message status-success"><?= e($successMessage) ?></p>
        <?php endif; ?>

        <?php foreach ($errorMessages as $message): ?>
            <p class="status-message status-error"><?= e($message) ?></p>
        <?php endforeach; ?>

        <form class="client-form" method="post" action="<?= e(app_url('admin_rewards_rules.php')) ?>">
            <input type="hidden" name="action" value="save_reward_rules">

            <div class="settings-grid rewards-rules-grid">
                <article class="client-card admin-table-card">
                    <div class="section-header-row">
                        <h2>Service Reward Points</h2>
                        <button class="client-btn" type="submit">Save Reward Rules</button>
                    </div>

                    <div class="client-table-wrap">
                        <table class="client-table admin-table compact-admin-table reward-service-table">
                            <thead>
                                <tr>
                                    <th>Service</th>
                                    <th>Duration</th>
                                    <th>Status</th>
                                    <th>Reward Points</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (!$services): ?>
                                    <tr><td colspan="4">No services found yet. Add services first, then return here to assign reward points.</td></tr>
                                <?php endif; ?>

                                <?php foreach ($services as $service): ?>
                                    <?php $isActive = (int) $service['is_active']; ?>
                                    <tr class="reward-service-row">
                                        <td><strong><?= e($service['service_name']) ?></strong></td>
                                        <td><?= e((string) $service['estimated_duration_minutes']) ?> min</td>
                                        <td><span class="status-chip <?= $isActive === 1 ? 'active' : 'inactive' ?>"><?= $isActive === 1 ? 'Active' : 'Inactive' ?></span></td>
                                        <td>
                                            <input
                                                type="number"
                                                name="reward_points[<?= e((string) $service['service_id']) ?>]"
                                                value="<?= e((string) $service['reward_points']) ?>"
                                                min="0"
                                                step="1"
                                                required
                                            >
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </article>

                <aside class="client-card rewards-policy-card">
                    <h2>No-Show Reset</h2>
                    <label>
                        <span>No-Show Reset Threshold</span>
                        <input type="number" name="no_show_reset_threshold" value="<?= e((string) $noShowResetThreshold) ?>" min="1" step="1" required>
                    </label>
                    <p class="form-note">Client reward points reset to 0 when their no-show count reaches this threshold.</p>

                    <h2>Reward Business Rules</h2>
                    <ul class="policy-list">
                        <li>Points are awarded only after an appointment is marked Completed.</li>
                        <li>Points are based on the selected services' reward point values.</li>
                        <li>Redemption is in-salon only.</li>
                        <li>Receptionist/Admin can deduct points manually later.</li>
                        <li>Client points reset to 0 when no_show_count reaches the configured threshold.</li>
                    </ul>

                    <h2>Redemption Policy</h2>
                    <p>No online client redemption is available in this phase. Redemption options are not stored in the current schema, so this page keeps redemption informational only.</p>
                </aside>
            </div>
        </form>
    </section>
</div>

<script>
const rewardSearch = document.getElementById('rewardSearch');
if (rewardSearch) {
    rewardSearch.addEventListener('input', function () {
        const searchText = rewardSearch.value.toLowerCase();
        document.querySelectorAll('.reward-service-row').forEach(function (row) {
            row.hidden = !row.textContent.toLowerCase().includes(searchText);
        });
    });
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
