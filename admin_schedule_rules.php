<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_role('admin');

$pdo = get_db_connection();
$successMessage = '';
$errorMessages = [];
$daysOfWeek = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
$settingLabels = [
    'booking_window_days' => 'Booking Window Days',
    'same_day_cutoff_hours' => 'Same-Day Cutoff Hours',
    'minimum_lead_time_hours' => 'Minimum Lead Time Hours',
    'client_cancel_reschedule_hours' => 'Client Cancel/Reschedule Hours',
    'default_buffer_minutes' => 'Default Buffer Minutes',
    'no_show_reset_threshold' => 'No-Show Reset Threshold',
    'staff_checkin_window_hours' => 'Staff Check-In Window (Hours)',
    'staff_no_show_after_minutes' => 'Staff No-Show Delay (Minutes)',
    'auto_no_show_enabled' => 'Automatic No-Show',
    'auto_no_show_grace_minutes' => 'No-Show Grace Period (Minutes)',
    'cancel_reschedule_restricted_message' => 'Cancel/Reschedule Restricted Message',
    'late_arrival_disclaimer' => 'Late Arrival Disclaimer',
    'booking_policy_message' => 'Booking Policy Message',
];
$numericSettingKeys = [
    'booking_window_days',
    'same_day_cutoff_hours',
    'minimum_lead_time_hours',
    'client_cancel_reschedule_hours',
    'default_buffer_minutes',
    'no_show_reset_threshold',
    'staff_checkin_window_hours',
    'staff_no_show_after_minutes',
    'auto_no_show_grace_minutes',
];
$messageSettingKeys = [
    'cancel_reschedule_restricted_message',
    'late_arrival_disclaimer',
    'booking_policy_message',
];
$settingDefaults = [
    'staff_checkin_window_hours' => [
        'value' => '5',
        'description' => 'Number of hours before scheduled appointment start when staff can check in a confirmed appointment.',
    ],
    'staff_no_show_after_minutes' => [
        'value' => '0',
        'description' => 'Number of minutes after scheduled appointment start before staff can mark a confirmed appointment as No-Show.',
    ],
];

function schedule_rule_snapshot(array $row): array
{
    return [
        'day_of_week' => $row['day_of_week'] ?? '',
        'start_time' => $row['start_time'] ?? '',
        'end_time' => $row['end_time'] ?? '',
        'is_active' => (int) ($row['is_active'] ?? 0),
    ];
}

function setting_snapshot(array $row): array
{
    return [
        'setting_key' => $row['setting_key'] ?? '',
        'setting_value' => $row['setting_value'] ?? '',
    ];
}

function write_schedule_audit(PDO $pdo, string $actionType, string $entityType, int $entityId, ?array $oldValue, ?array $newValue): void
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

function load_operating_hours(PDO $pdo): array
{
    $stmt = $pdo->query(
        "SELECT operating_hours_id, day_of_week, start_time, end_time, is_active
         FROM salon_operating_hours
         ORDER BY FIELD(day_of_week, 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun')"
    );

    return $stmt->fetchAll();
}

function load_schedule_settings(PDO $pdo, array $settingKeys): array
{
    $placeholders = implode(',', array_fill(0, count($settingKeys), '?'));
    $stmt = $pdo->prepare(
        "SELECT setting_id, setting_key, setting_value, setting_description, updated_by_user_id, updated_at
         FROM system_settings
         WHERE setting_key IN ({$placeholders})
         ORDER BY FIELD(setting_key, {$placeholders})"
    );
    $stmt->execute(array_merge($settingKeys, $settingKeys));

    $settings = [];
    foreach ($stmt->fetchAll() as $row) {
        $settings[$row['setting_key']] = $row;
    }

    return $settings;
}

function ensure_schedule_setting_defaults(PDO $pdo, array $settingDefaults): void
{
    if (!$settingDefaults) {
        return;
    }

    $stmt = $pdo->prepare(
        'INSERT IGNORE INTO system_settings (setting_key, setting_value, setting_description, updated_by_user_id)
         VALUES (:setting_key, :setting_value, :setting_description, :updated_by_user_id)'
    );

    foreach ($settingDefaults as $key => $default) {
        $stmt->execute([
            'setting_key' => $key,
            'setting_value' => $default['value'],
            'setting_description' => $default['description'],
            'updated_by_user_id' => current_user_id(),
        ]);
    }
}

function is_valid_time_value(string $time): bool
{
    return (bool) preg_match('/^\d{2}:\d{2}$/', $time);
}

ensure_schedule_setting_defaults($pdo, $settingDefaults);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'update_operating_hours') {
            $postedHours = $_POST['hours'] ?? [];
            $postedHours = is_array($postedHours) ? $postedHours : [];
            $existingRows = [];

            foreach (load_operating_hours($pdo) as $row) {
                $existingRows[(int) $row['operating_hours_id']] = $row;
            }

            $seenDays = [];
            $cleanRows = [];

            foreach ($postedHours as $hourId => $row) {
                $hourId = (int) $hourId;
                $day = trim($row['day_of_week'] ?? '');
                $startTime = trim($row['start_time'] ?? '');
                $endTime = trim($row['end_time'] ?? '');
                $isActive = isset($row['is_active']) ? 1 : 0;

                if (!isset($existingRows[$hourId])) {
                    $errorMessages[] = 'One operating hour row was not found.';
                    continue;
                }

                if (!in_array($day, $daysOfWeek, true)) {
                    $errorMessages[] = 'Operating hour day must be Mon, Tue, Wed, Thu, Fri, Sat, or Sun.';
                }

                if (isset($seenDays[$day])) {
                    $errorMessages[] = 'Each operating day can only appear once.';
                }

                if (!is_valid_time_value($startTime) || !is_valid_time_value($endTime)) {
                    $errorMessages[] = 'Start time and end time are required for every operating hour row.';
                } elseif ($startTime >= $endTime) {
                    $errorMessages[] = $day . ' start time must be earlier than end time.';
                }

                $seenDays[$day] = true;
                $cleanRows[$hourId] = [
                    'day_of_week' => $day,
                    'start_time' => $startTime,
                    'end_time' => $endTime,
                    'is_active' => $isActive,
                ];
            }

            if (!$errorMessages) {
                $pdo->beginTransaction();
                $stmt = $pdo->prepare(
                    'UPDATE salon_operating_hours
                     SET day_of_week = :day_of_week,
                         start_time = :start_time,
                         end_time = :end_time,
                         is_active = :is_active
                     WHERE operating_hours_id = :operating_hours_id'
                );

                foreach ($cleanRows as $hourId => $row) {
                    $oldRow = $existingRows[$hourId];
                    $stmt->execute([
                        'day_of_week' => $row['day_of_week'],
                        'start_time' => $row['start_time'],
                        'end_time' => $row['end_time'],
                        'is_active' => $row['is_active'],
                        'operating_hours_id' => $hourId,
                    ]);

                    $newRow = $row + ['operating_hours_id' => $hourId];
                    write_schedule_audit(
                        $pdo,
                        'salon_operating_hours_update',
                        'salon_operating_hours',
                        $hourId,
                        schedule_rule_snapshot($oldRow),
                        schedule_rule_snapshot($newRow)
                    );
                }

                $pdo->commit();
                $successMessage = 'Salon operating hours updated successfully.';
            }
        }

        if ($action === 'update_settings') {
            $postedSettings = $_POST['settings'] ?? [];
            $postedSettings = is_array($postedSettings) ? $postedSettings : [];
            $requiredKeys = array_keys($settingLabels);
            $existingSettings = load_schedule_settings($pdo, $requiredKeys);
            $cleanSettings = [];

            foreach ($requiredKeys as $key) {
                if (!isset($existingSettings[$key])) {
                    $errorMessages[] = $settingLabels[$key] . ' is missing from system settings.';
                    continue;
                }

                $value = trim($postedSettings[$key] ?? '');

                if (in_array($key, $numericSettingKeys, true)) {
                    $number = filter_var($value, FILTER_VALIDATE_INT);

                    if ($number === false) {
                        $errorMessages[] = $settingLabels[$key] . ' must be a valid whole number.';
                        continue;
                    }

                    if ($number < 0) {
                        $errorMessages[] = $settingLabels[$key] . ' must be 0 or greater.';
                    }

                    if (in_array($key, ['booking_window_days', 'no_show_reset_threshold', 'auto_no_show_grace_minutes'], true) && $number <= 0) {
                        $errorMessages[] = $settingLabels[$key] . ' must be greater than 0.';
                    }

                    $value = (string) $number;
                } elseif ($key === 'auto_no_show_enabled') {
                    if (!in_array($value, ['0', '1'], true)) {
                        $errorMessages[] = 'Automatic No-Show must be Enabled or Disabled.';
                        continue;
                    }
                }

                $cleanSettings[$key] = $value;
            }

            if (!$errorMessages) {
                $pdo->beginTransaction();
                $stmt = $pdo->prepare(
                    'UPDATE system_settings
                     SET setting_value = :setting_value,
                         updated_by_user_id = :updated_by_user_id
                     WHERE setting_key = :setting_key'
                );

                foreach ($cleanSettings as $key => $value) {
                    $oldSetting = $existingSettings[$key];
                    $stmt->execute([
                        'setting_value' => $value,
                        'updated_by_user_id' => current_user_id(),
                        'setting_key' => $key,
                    ]);

                    $newSetting = $oldSetting;
                    $newSetting['setting_value'] = $value;
                    write_schedule_audit(
                        $pdo,
                        'system_setting_update',
                        'system_settings',
                        (int) $oldSetting['setting_id'],
                        setting_snapshot($oldSetting),
                        setting_snapshot($newSetting)
                    );
                }

                $pdo->commit();
                $successMessage = 'System settings updated successfully.';
            }
        }
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        if ($exception->getCode() === '23000') {
            $errorMessages[] = 'Each operating day must be unique. Please check the day selections.';
        } else {
            $errorMessages[] = 'Schedule rules could not be saved. Please check the database setup.';
        }
    }
}

$operatingHours = load_operating_hours($pdo);
$settings = load_schedule_settings($pdo, array_keys($settingLabels));

$pageTitle = 'Admin Schedule Rules | GlamBook';
$bodyClass = 'admin-page';
$mainClass = 'admin-app-shell';
$showSiteHeader = false;
$showSiteFooter = false;
$activeAdminPage = 'schedule';

require_once __DIR__ . '/includes/header.php';
?>

<div class="admin-layout">
    <?php require __DIR__ . '/includes/admin_sidebar.php'; ?>

    <section class="admin-content">
        <header class="admin-topbar">
            <div><h1>GlamBook Admin</h1><p>Schedule Rules</p></div>
            <div class="topbar-tools">
                <span class="date-pill"><?= e(date('l, F j, Y')) ?></span>
                <label class="search-pill"><span>Search</span><input id="scheduleSearch" type="search" placeholder="Search schedule"></label>
            </div>
        </header>

        <?php if ($successMessage !== ''): ?>
            <p class="status-message status-success"><?= e($successMessage) ?></p>
        <?php endif; ?>

        <?php foreach ($errorMessages as $message): ?>
            <p class="status-message status-error"><?= e($message) ?></p>
        <?php endforeach; ?>

        <div class="settings-grid">
            <article class="client-card admin-table-card schedule-searchable">
                <div class="section-header-row">
                    <h2>Salon Operating Hours</h2>
                </div>

                <form class="client-form" method="post" action="<?= e(app_url('admin_schedule_rules.php')) ?>">
                    <input type="hidden" name="action" value="update_operating_hours">

                    <div class="client-table-wrap">
                        <table class="client-table admin-table compact-admin-table">
                            <thead>
                                <tr>
                                    <th>Day</th>
                                    <th>Start</th>
                                    <th>End</th>
                                    <th>Active</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($operatingHours as $hour): ?>
                                    <?php $hourId = (int) $hour['operating_hours_id']; ?>
                                    <tr>
                                        <td>
                                            <select name="hours[<?= e((string) $hourId) ?>][day_of_week]" required>
                                                <?php foreach ($daysOfWeek as $day): ?>
                                                    <option value="<?= e($day) ?>" <?= $hour['day_of_week'] === $day ? 'selected' : '' ?>><?= e($day) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </td>
                                        <td><input type="time" name="hours[<?= e((string) $hourId) ?>][start_time]" value="<?= e(substr($hour['start_time'], 0, 5)) ?>" required></td>
                                        <td><input type="time" name="hours[<?= e((string) $hourId) ?>][end_time]" value="<?= e(substr($hour['end_time'], 0, 5)) ?>" required></td>
                                        <td>
                                            <label class="table-checkbox">
                                                <input type="checkbox" name="hours[<?= e((string) $hourId) ?>][is_active]" value="1" <?= (int) $hour['is_active'] === 1 ? 'checked' : '' ?>>
                                                <span><?= (int) $hour['is_active'] === 1 ? 'Open' : 'Closed' ?></span>
                                            </label>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <button class="client-btn" type="submit">Save Operating Hours</button>
                </form>
            </article>

            <article class="client-card schedule-searchable">
                <div class="section-header-row">
                    <h2>Booking Settings</h2>
                </div>

                <form class="client-form" method="post" action="<?= e(app_url('admin_schedule_rules.php')) ?>">
                    <input type="hidden" name="action" value="update_settings">

                    <div class="form-grid">
                        <label>
                            <span><?= e($settingLabels['auto_no_show_enabled']) ?></span>
                            <select name="settings[auto_no_show_enabled]" required>
                                <option value="1" <?= ($settings['auto_no_show_enabled']['setting_value'] ?? '1') === '1' ? 'selected' : '' ?>>Enabled</option>
                                <option value="0" <?= ($settings['auto_no_show_enabled']['setting_value'] ?? '1') === '0' ? 'selected' : '' ?>>Disabled</option>
                            </select>
                        </label>

                        <?php foreach ($numericSettingKeys as $key): ?>
                            <label>
                                <span><?= e($settingLabels[$key]) ?></span>
                                <input
                                    type="number"
                                    name="settings[<?= e($key) ?>]"
                                    value="<?= e($settings[$key]['setting_value'] ?? '') ?>"
                                    min="<?= in_array($key, ['booking_window_days', 'no_show_reset_threshold', 'auto_no_show_grace_minutes'], true) ? '1' : '0' ?>"
                                    step="1"
                                    required
                                >
                            </label>
                        <?php endforeach; ?>
                    </div>

                    <p class="form-note">
                        When enabled, confirmed appointments that are not checked in within the grace period will be automatically marked as No-Show.
                        This may affect the client's no-show count and reward eligibility.
                    </p>

                    <?php foreach ($messageSettingKeys as $key): ?>
                        <label>
                            <span><?= e($settingLabels[$key]) ?></span>
                            <textarea name="settings[<?= e($key) ?>]" rows="3"><?= e($settings[$key]['setting_value'] ?? '') ?></textarea>
                        </label>
                    <?php endforeach; ?>

                    <button class="client-btn" type="submit">Save Settings</button>
                </form>
            </article>
        </div>
    </section>
</div>

<script>
const scheduleSearch = document.getElementById('scheduleSearch');
if (scheduleSearch) {
    scheduleSearch.addEventListener('input', function () {
        const searchText = scheduleSearch.value.toLowerCase();
        document.querySelectorAll('.schedule-searchable').forEach(function (card) {
            card.hidden = !card.textContent.toLowerCase().includes(searchText);
        });
    });
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
