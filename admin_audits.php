<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/audit_formatter.php';

require_role('admin');
date_default_timezone_set('Asia/Manila');

function audit_clean_date(string $date): string
{
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? $date : '';
}

function audit_actor_name(array $row): string
{
    $clientName = trim((string) ($row['client_fname'] ?? '') . ' ' . (string) ($row['client_lname'] ?? ''));
    if ($clientName !== '') {
        return $clientName;
    }

    $stylistName = trim((string) ($row['stylist_display_name'] ?? ''));
    if ($stylistName !== '') {
        return $stylistName;
    }

    $email = trim((string) ($row['email'] ?? ''));
    if ($email !== '') {
        return $email;
    }

    $phone = trim((string) ($row['phone_number'] ?? ''));
    if ($phone !== '') {
        return $phone;
    }

    return 'User #' . (int) $row['user_id'];
}

function audit_format_datetime(?string $dateTime): string
{
    return $dateTime ? date('M j, Y g:i A', strtotime($dateTime)) : '-';
}

function audit_entity_map(): array
{
    return [
        'appointments' => ['label' => 'Appointments', 'aliases' => ['Appointment', 'appointment', 'appointments']],
        'promos' => ['label' => 'Promos', 'aliases' => ['Promo', 'promo', 'promos']],
        'services' => ['label' => 'Services', 'aliases' => ['Service', 'service', 'services']],
        'users' => ['label' => 'Users', 'aliases' => ['User', 'user', 'users']],
        'client_profiles' => ['label' => 'Client Profiles', 'aliases' => ['ClientProfile', 'client_profile', 'client_profiles', 'ClientProfiles']],
        'stylist_profiles' => ['label' => 'Stylist Profiles', 'aliases' => ['StylistProfile', 'stylist_profile', 'stylist_profiles', 'StylistProfiles', 'stylist']],
        'rewards_ledger' => ['label' => 'Rewards Ledger', 'aliases' => ['Reward', 'Rewards', 'reward', 'rewards', 'RewardsLedger', 'rewards_ledger']],
        'system_settings' => ['label' => 'System Settings', 'aliases' => ['SystemSetting', 'system_setting', 'system_settings']],
        'notification_jobs' => ['label' => 'Notification Jobs', 'aliases' => ['NotificationJob', 'notification_job', 'notification_jobs']],
        'reviews' => ['label' => 'Reviews', 'aliases' => ['Review', 'review', 'reviews']],
        'audit_logs' => ['label' => 'Audit Logs', 'aliases' => ['AuditLog', 'audit_log', 'audit_logs']],
        'appointment_services' => ['label' => 'Appointment Services', 'aliases' => ['AppointmentService', 'appointment_service', 'appointment_services']],
        'appointment_check_timing' => ['label' => 'Appointment Check Timing', 'aliases' => ['AppointmentCheckTiming', 'appointment_check_timing']],
        'stylist_working_hours' => ['label' => 'Stylist Working Hours', 'aliases' => ['StylistWorkingHours', 'stylist_working_hours']],
        'stylist_service_capabilities' => ['label' => 'Stylist Service Capabilities', 'aliases' => ['StylistServiceCapability', 'stylist_service_capabilities']],
        'salon_operating_hours' => ['label' => 'Salon Operating Hours', 'aliases' => ['SalonOperatingHours', 'salon_operating_hours']],
    ];
}

function audit_entity_lookup(): array
{
    static $lookup = null;

    if ($lookup !== null) {
        return $lookup;
    }

    $lookup = [];
    foreach (audit_entity_map() as $key => $entity) {
        $lookup[strtolower($key)] = $key;
        foreach ($entity['aliases'] as $alias) {
            $lookup[strtolower($alias)] = $key;
        }
    }

    return $lookup;
}

function audit_entity_key(?string $rawEntity): string
{
    $rawEntity = trim((string) $rawEntity);
    if ($rawEntity === '') {
        return '';
    }

    $lookup = audit_entity_lookup();
    return $lookup[strtolower($rawEntity)] ?? $rawEntity;
}

function audit_entity_label(?string $rawEntity): string
{
    $key = audit_entity_key($rawEntity);
    $map = audit_entity_map();

    if (isset($map[$key])) {
        return $map[$key]['label'];
    }

    $readable = preg_replace('/(?<!^)[A-Z]/', ' $0', trim((string) $rawEntity));
    $readable = str_replace(['_', '-'], ' ', (string) $readable);
    $readable = trim(preg_replace('/\s+/', ' ', $readable));

    return $readable !== '' ? ucwords($readable) : 'Unknown';
}

function audit_entity_aliases(string $entityKey): array
{
    $map = audit_entity_map();
    if (isset($map[$entityKey])) {
        return array_values(array_unique(array_merge([$entityKey], $map[$entityKey]['aliases'])));
    }

    return [$entityKey];
}

function audit_matching_entity_aliases(string $search): array
{
    $search = strtolower(trim($search));
    if ($search === '') {
        return [];
    }

    $matches = [];
    foreach (audit_entity_map() as $key => $entity) {
        $haystack = strtolower($key . ' ' . $entity['label'] . ' ' . implode(' ', $entity['aliases']));
        if (strpos($haystack, $search) !== false) {
            $matches = array_merge($matches, audit_entity_aliases($key));
        }
    }

    return array_values(array_unique($matches));
}

function audit_pretty_value(?string $value): string
{
    $value = trim((string) $value);
    if ($value === '') {
        return '-';
    }

    $decoded = json_decode($value, true);
    if (json_last_error() === JSON_ERROR_NONE) {
        return json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: $value;
    }

    return $value;
}

function audit_filter_url(array $overrides = []): string
{
    $query = array_merge($_GET, $overrides);

    foreach ($query as $key => $value) {
        if ($value === '' || $value === null) {
            unset($query[$key]);
        }
    }

    return app_url('admin_audits.php' . ($query ? '?' . http_build_query($query) : ''));
}

$pdo = get_db_connection();
$search = trim((string) ($_GET['search'] ?? ''));
$actionFilter = trim((string) ($_GET['action_type'] ?? ''));
$entityFilter = trim((string) ($_GET['entity_type'] ?? ''));
$userFilter = (int) ($_GET['user_id'] ?? 0);
$fromDate = audit_clean_date(trim((string) ($_GET['from_date'] ?? '')));
$toDate = audit_clean_date(trim((string) ($_GET['to_date'] ?? '')));
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 20;
$offset = ($page - 1) * $perPage;
$logs = [];
$actionTypes = [];
$entityTypes = [];
$auditUsers = [];
$auditDetails = [];
$auditFormatted = [];
$totalLogs = 0;
$queryError = '';

try {
    $actionStmt = $pdo->query(
        'SELECT DISTINCT action_type
         FROM audit_logs
         ORDER BY action_type'
    );
    $actionTypes = $actionStmt->fetchAll(PDO::FETCH_COLUMN);

    $entityStmt = $pdo->query(
        'SELECT DISTINCT entity_type
         FROM audit_logs
         ORDER BY entity_type'
    );
    $rawEntityTypes = $entityStmt->fetchAll(PDO::FETCH_COLUMN);
    $entityOptions = [];
    foreach ($rawEntityTypes as $rawEntityType) {
        $entityKey = audit_entity_key($rawEntityType);
        $entityOptions[$entityKey] = audit_entity_label($rawEntityType);
    }
    asort($entityOptions);
    $entityTypes = $entityOptions;

    $userStmt = $pdo->query(
        "SELECT DISTINCT u.user_id, u.email, u.phone_number, u.role,
                cp.fname AS client_fname, cp.lname AS client_lname,
                sp.display_name AS stylist_display_name
         FROM audit_logs al
         INNER JOIN users u ON u.user_id = al.user_id
         LEFT JOIN client_profiles cp ON cp.client_id = u.user_id
         LEFT JOIN stylist_profiles sp ON sp.stylist_id = u.user_id
         ORDER BY u.email, u.phone_number"
    );
    $auditUsers = $userStmt->fetchAll();

    $where = [];
    $params = [];

    if ($search !== '') {
        $searchFields = ['al.action_type', 'al.entity_type', 'CAST(al.entity_id AS CHAR)', 'u.email', 'u.phone_number', 'al.old_value', 'al.new_value'];
        $searchParts = [];
        foreach ($searchFields as $index => $field) {
            $paramName = 'search_' . $index;
            $searchParts[] = "{$field} LIKE :{$paramName}";
            $params[$paramName] = '%' . $search . '%';
        }

        $searchEntityAliases = audit_matching_entity_aliases($search);
        if ($searchEntityAliases) {
            $placeholders = [];
            foreach ($searchEntityAliases as $index => $alias) {
                $paramName = 'search_entity_' . $index;
                $placeholders[] = ':' . $paramName;
                $params[$paramName] = $alias;
            }
            $searchParts[] = 'al.entity_type IN (' . implode(', ', $placeholders) . ')';
        }

        $where[] = '(' . implode(' OR ', $searchParts) . ')';
    }

    if ($actionFilter !== '') {
        $where[] = 'al.action_type = :action_type';
        $params['action_type'] = $actionFilter;
    }

    if ($entityFilter !== '') {
        $entityAliases = audit_entity_aliases($entityFilter);
        $placeholders = [];
        foreach ($entityAliases as $index => $alias) {
            $paramName = 'entity_type_' . $index;
            $placeholders[] = ':' . $paramName;
            $params[$paramName] = $alias;
        }
        $where[] = 'al.entity_type IN (' . implode(', ', $placeholders) . ')';
    }

    if ($userFilter > 0) {
        $where[] = 'al.user_id = :user_id';
        $params['user_id'] = $userFilter;
    }

    if ($fromDate !== '') {
        $where[] = 'al.timestamp >= :from_date';
        $params['from_date'] = $fromDate . ' 00:00:00';
    }

    if ($toDate !== '') {
        $where[] = 'al.timestamp <= :to_date';
        $params['to_date'] = $toDate . ' 23:59:59';
    }

    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
    $fromSql = "
        FROM audit_logs al
        INNER JOIN users u ON u.user_id = al.user_id
        LEFT JOIN client_profiles cp ON cp.client_id = u.user_id
        LEFT JOIN stylist_profiles sp ON sp.stylist_id = u.user_id
        {$whereSql}
    ";

    $countStmt = $pdo->prepare('SELECT COUNT(*) ' . $fromSql);
    $countStmt->execute($params);
    $totalLogs = (int) $countStmt->fetchColumn();
    $totalPages = max(1, (int) ceil($totalLogs / $perPage));
    if ($page > $totalPages) {
        $page = $totalPages;
        $offset = ($page - 1) * $perPage;
    }

    $sql = "
        SELECT
            al.audit_id,
            al.user_id,
            al.action_type,
            al.entity_type,
            al.entity_id,
            al.old_value,
            al.new_value,
            al.timestamp,
            u.email,
            u.phone_number,
            u.role,
            cp.fname AS client_fname,
            cp.lname AS client_lname,
            sp.display_name AS stylist_display_name
        {$fromSql}
        ORDER BY al.timestamp DESC, al.audit_id DESC
        LIMIT :limit OFFSET :offset
    ";

    $stmt = $pdo->prepare($sql);
    foreach ($params as $key => $value) {
        $stmt->bindValue(':' . $key, $value);
    }
    $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $logs = $stmt->fetchAll();

    foreach ($logs as $log) {
        $auditId = (int) $log['audit_id'];
        $formatted = audit_format_entry($pdo, $log);
        $auditFormatted[$auditId] = $formatted;
        $auditDetails[$auditId] = [
            'dateTime' => audit_format_datetime($log['timestamp']),
            'user' => audit_actor_name($log) . ' (User #' . (int) $log['user_id'] . ')',
            'role' => (string) $log['role'],
            'actionType' => $formatted['friendly_action_label'] . ' (' . (string) $log['action_type'] . ')',
            'canonicalEntity' => audit_entity_label($log['entity_type']),
            'rawEntityType' => (string) $log['entity_type'],
            'entityId' => '#' . (int) $log['entity_id'],
            'summary' => $formatted['summary_text'],
            'oldValue' => $formatted['technical_old_value'],
            'newValue' => $formatted['technical_new_value'],
        ];
    }
} catch (PDOException $exception) {
    $queryError = 'Audit logs could not be loaded. Please check the local database setup.';
}

$totalPages = max(1, (int) ceil($totalLogs / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
}

$pageTitle = 'Admin Audit Log | GlamBook';
$bodyClass = 'admin-page';
$mainClass = 'admin-app-shell';
$showSiteHeader = false;
$showSiteFooter = false;
$activeAdminPage = 'audit';

require_once __DIR__ . '/includes/header.php';
?>

<div class="admin-layout">
    <?php require __DIR__ . '/includes/admin_sidebar.php'; ?>

    <section class="admin-content">
        <header class="admin-topbar">
            <div><h1>GlamBook Admin</h1><p>Audit Log</p></div>
            <div class="topbar-tools">
                <span class="date-pill"><?= e(date('l, F j, Y')) ?></span>
            </div>
        </header>

        <article class="client-card admin-table-card">
            <div class="section-header-row">
                <div>
                    <h2>Audit Trail</h2>
                    <p class="form-note"><?= (int) $totalLogs ?> record(s) found</p>
                </div>
                <a class="client-btn outline-btn" href="<?= e(app_url('admin_audits.php')) ?>">Clear Filters</a>
            </div>

            <form class="client-form audit-filter-form" method="get" action="<?= e(app_url('admin_audits.php')) ?>">
                <div class="form-grid">
                    <label>
                        <span>Search</span>
                        <input type="search" name="search" value="<?= e($search) ?>" placeholder="Action, entity, user, or value">
                    </label>

                    <label>
                        <span>Action Type</span>
                        <select name="action_type">
                            <option value="">All Actions</option>
                            <?php foreach ($actionTypes as $actionType): ?>
                                <option value="<?= e($actionType) ?>" <?= $actionFilter === $actionType ? 'selected' : '' ?>>
                                    <?= e(audit_action_label($actionType)) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>

                    <label>
                        <span>Entity Type</span>
                        <select name="entity_type">
                            <option value="">All Entities</option>
                            <?php foreach ($entityTypes as $entityKey => $entityLabel): ?>
                                <option value="<?= e($entityKey) ?>" <?= $entityFilter === $entityKey ? 'selected' : '' ?>>
                                    <?= e($entityLabel) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>

                    <label>
                        <span>User</span>
                        <select name="user_id">
                            <option value="0">All Users</option>
                            <?php foreach ($auditUsers as $auditUser): ?>
                                <?php $auditUserName = audit_actor_name($auditUser); ?>
                                <option value="<?= (int) $auditUser['user_id'] ?>" <?= $userFilter === (int) $auditUser['user_id'] ? 'selected' : '' ?>>
                                    <?= e($auditUserName . ' (' . $auditUser['role'] . ')') ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>

                    <label>
                        <span>From Date</span>
                        <input type="date" name="from_date" value="<?= e($fromDate) ?>">
                    </label>

                    <label>
                        <span>To Date</span>
                        <input type="date" name="to_date" value="<?= e($toDate) ?>">
                    </label>

                    <label class="checkbox-row">
                        <button class="client-btn" type="submit">Apply Filters</button>
                    </label>
                </div>
            </form>

            <?php if ($queryError !== ''): ?>
                <p class="status-message status-error"><?= e($queryError) ?></p>
            <?php elseif (!$logs): ?>
                <p class="form-note">No audit log entries found.</p>
            <?php else: ?>
                <div class="client-table-wrap">
                    <table class="client-table admin-table audit-table">
                        <thead>
                            <tr>
                                <th>Date/Time</th>
                                <th>User</th>
                                <th>Action</th>
                                <th>Affected Record</th>
                                <th>Summary</th>
                                <th>Technical Details</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($logs as $log): ?>
                                <?php $formatted = $auditFormatted[(int) $log['audit_id']] ?? audit_format_entry($pdo, $log); ?>
                                <tr>
                                    <td><?= e(audit_format_datetime($log['timestamp'])) ?></td>
                                    <td>
                                        <strong><?= e(audit_actor_name($log)) ?></strong>
                                        <p class="form-note"><?= e($log['role']) ?> &middot; User #<?= (int) $log['user_id'] ?></p>
                                    </td>
                                    <td><strong><?= e($formatted['friendly_action_label']) ?></strong></td>
                                    <td><?= e($formatted['friendly_entity_label']) ?></td>
                                    <td class="audit-summary-cell"><?= e($formatted['summary_text']) ?></td>
                                    <td>
                                        <button class="client-btn pale-btn audit-details-button" type="button" data-audit-id="<?= (int) $log['audit_id'] ?>">View technical details</button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <div class="appointment-action-buttons">
                    <?php if ($page > 1): ?>
                        <a class="client-btn outline-btn" href="<?= e(audit_filter_url(['page' => $page - 1])) ?>">Previous</a>
                    <?php endif; ?>

                    <span class="date-pill">Page <?= (int) $page ?> of <?= (int) $totalPages ?></span>

                    <?php if ($page < $totalPages): ?>
                        <a class="client-btn outline-btn" href="<?= e(audit_filter_url(['page' => $page + 1])) ?>">Next</a>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </article>
    </section>
</div>

<div id="auditDetailsModal" class="modal-backdrop" hidden>
    <article class="client-card modal-card audit-details-modal" role="dialog" aria-modal="true" aria-labelledby="auditDetailsTitle">
        <div class="section-header-row">
            <div>
                <h2 id="auditDetailsTitle">Audit Details</h2>
                <p class="form-note">Full audit log values</p>
            </div>
            <button id="closeAuditDetails" class="client-btn outline-btn" type="button">Close</button>
        </div>

        <div class="audit-detail-grid">
            <div><span>Date/Time</span><strong data-audit-field="dateTime">-</strong></div>
            <div><span>User</span><strong data-audit-field="user">-</strong></div>
            <div><span>Role</span><strong data-audit-field="role">-</strong></div>
            <div><span>Action Type</span><strong data-audit-field="actionType">-</strong></div>
            <div><span>Canonical Entity</span><strong data-audit-field="canonicalEntity">-</strong></div>
            <div><span>Raw Entity Type</span><strong data-audit-field="rawEntityType">-</strong></div>
            <div><span>Entity ID</span><strong data-audit-field="entityId">-</strong></div>
            <div><span>Summary</span><strong data-audit-field="summary">-</strong></div>
        </div>

        <div class="audit-value-grid">
            <label>
                <span>Old Value</span>
                <pre class="audit-value-block" data-audit-field="oldValue">-</pre>
            </label>
            <label>
                <span>New Value</span>
                <pre class="audit-value-block" data-audit-field="newValue">-</pre>
            </label>
        </div>
    </article>
</div>

<script>
const auditDetails = <?= json_encode($auditDetails, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
const auditModal = document.getElementById('auditDetailsModal');
const closeAuditButton = document.getElementById('closeAuditDetails');

function setAuditField(name, value) {
    const field = auditModal.querySelector('[data-audit-field="' + name + '"]');
    if (field) {
        field.textContent = value || '-';
    }
}

function openAuditDetails(auditId) {
    const details = auditDetails[auditId];
    if (!details) {
        return;
    }

    Object.keys(details).forEach(function (key) {
        setAuditField(key, details[key]);
    });
    auditModal.hidden = false;
}

function closeAuditDetails() {
    auditModal.hidden = true;
}

document.querySelectorAll('.audit-details-button').forEach(function (button) {
    button.addEventListener('click', function () {
        openAuditDetails(button.dataset.auditId);
    });
});

closeAuditButton.addEventListener('click', closeAuditDetails);
auditModal.addEventListener('click', function (event) {
    if (event.target === auditModal) {
        closeAuditDetails();
    }
});
document.addEventListener('keydown', function (event) {
    if (event.key === 'Escape' && !auditModal.hidden) {
        closeAuditDetails();
    }
});
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
