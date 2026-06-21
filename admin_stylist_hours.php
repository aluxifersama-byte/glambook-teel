<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_role('admin');

$allowedDays = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

function find_working_hour(PDO $pdo, int $workingHoursId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT swh.working_hours_id, swh.stylist_id, sp.display_name,
                swh.day_of_week, swh.start_time, swh.end_time, swh.is_active
         FROM stylist_working_hours swh
         INNER JOIN stylist_profiles sp ON sp.stylist_id = swh.stylist_id
         WHERE swh.working_hours_id = :working_hours_id
         LIMIT 1'
    );
    $stmt->execute(['working_hours_id' => $workingHoursId]);
    $row = $stmt->fetch();

    return $row ?: null;
}

function stylist_exists(PDO $pdo, int $stylistId): bool
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM stylist_profiles WHERE stylist_id = :stylist_id');
    $stmt->execute(['stylist_id' => $stylistId]);

    return (int) $stmt->fetchColumn() > 0;
}

function working_hour_snapshot(array $row): array
{
    return [
        'stylist_id' => (int) ($row['stylist_id'] ?? 0),
        'display_name' => $row['display_name'] ?? '',
        'day_of_week' => $row['day_of_week'] ?? '',
        'start_time' => $row['start_time'] ?? '',
        'end_time' => $row['end_time'] ?? '',
        'is_active' => (int) ($row['is_active'] ?? 0),
    ];
}

function write_working_hour_audit(PDO $pdo, string $actionType, int $workingHoursId, ?array $oldValue, ?array $newValue): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO audit_logs (user_id, action_type, entity_type, entity_id, old_value, new_value)
         VALUES (:user_id, :action_type, :entity_type, :entity_id, :old_value, :new_value)'
    );

    $stmt->execute([
        'user_id' => current_user_id(),
        'action_type' => $actionType,
        'entity_type' => 'stylist_working_hours',
        'entity_id' => $workingHoursId,
        'old_value' => $oldValue === null ? null : json_encode($oldValue),
        'new_value' => $newValue === null ? null : json_encode($newValue),
    ]);
}

function format_time_label(string $time): string
{
    $timestamp = strtotime($time);

    return $timestamp === false ? $time : date('g:i A', $timestamp);
}

function stylist_color_class(int $stylistId): string
{
    return 'stylist-color-' . (($stylistId % 8) + 1);
}

$pdo = get_db_connection();
$successMessage = '';
$errorMessages = [];
$editingHour = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'save_working_hour') {
            $workingHoursId = (int) ($_POST['working_hours_id'] ?? 0);
            $stylistId = (int) ($_POST['stylist_id'] ?? 0);
            $dayOfWeek = trim($_POST['day_of_week'] ?? '');
            $startTime = trim($_POST['start_time'] ?? '');
            $endTime = trim($_POST['end_time'] ?? '');
            $isActive = isset($_POST['is_active']) ? 1 : 0;

            if (!stylist_exists($pdo, $stylistId)) {
                $errorMessages[] = 'Please choose a valid stylist.';
            }

            if (!in_array($dayOfWeek, $allowedDays, true)) {
                $errorMessages[] = 'Please choose a valid day of week.';
            }

            if ($startTime === '') {
                $errorMessages[] = 'Start time is required.';
            }

            if ($endTime === '') {
                $errorMessages[] = 'End time is required.';
            }

            if ($startTime !== '' && $endTime !== '' && $startTime >= $endTime) {
                $errorMessages[] = 'Start time must be earlier than end time.';
            }

            $oldHour = $workingHoursId > 0 ? find_working_hour($pdo, $workingHoursId) : null;

            if ($workingHoursId > 0 && $oldHour === null) {
                $errorMessages[] = 'Working hour row was not found.';
            }

            if (!$errorMessages) {
                if ($workingHoursId > 0) {
                    $stmt = $pdo->prepare(
                        'UPDATE stylist_working_hours
                         SET stylist_id = :stylist_id,
                             day_of_week = :day_of_week,
                             start_time = :start_time,
                             end_time = :end_time,
                             is_active = :is_active
                         WHERE working_hours_id = :working_hours_id'
                    );
                    $stmt->execute([
                        'stylist_id' => $stylistId,
                        'day_of_week' => $dayOfWeek,
                        'start_time' => $startTime,
                        'end_time' => $endTime,
                        'is_active' => $isActive,
                        'working_hours_id' => $workingHoursId,
                    ]);

                    $newHour = find_working_hour($pdo, $workingHoursId);
                    write_working_hour_audit($pdo, 'stylist_hours_update', $workingHoursId, working_hour_snapshot($oldHour), working_hour_snapshot($newHour));
                    $successMessage = 'Working hours updated successfully.';
                } else {
                    $stmt = $pdo->prepare(
                        'INSERT INTO stylist_working_hours (stylist_id, day_of_week, start_time, end_time, is_active)
                         VALUES (:stylist_id, :day_of_week, :start_time, :end_time, :is_active)'
                    );
                    $stmt->execute([
                        'stylist_id' => $stylistId,
                        'day_of_week' => $dayOfWeek,
                        'start_time' => $startTime,
                        'end_time' => $endTime,
                        'is_active' => $isActive,
                    ]);

                    $newWorkingHoursId = (int) $pdo->lastInsertId();
                    $newHour = find_working_hour($pdo, $newWorkingHoursId);
                    write_working_hour_audit($pdo, 'stylist_hours_create', $newWorkingHoursId, null, working_hour_snapshot($newHour));
                    $successMessage = 'Working hours created successfully.';
                }
            }
        }

        if ($action === 'toggle_status') {
            $workingHoursId = (int) ($_POST['working_hours_id'] ?? 0);
            $oldHour = find_working_hour($pdo, $workingHoursId);

            if ($oldHour === null) {
                $errorMessages[] = 'Working hour row was not found.';
            } else {
                $newStatus = (int) $oldHour['is_active'] === 1 ? 0 : 1;
                $stmt = $pdo->prepare('UPDATE stylist_working_hours SET is_active = :is_active WHERE working_hours_id = :working_hours_id');
                $stmt->execute([
                    'is_active' => $newStatus,
                    'working_hours_id' => $workingHoursId,
                ]);

                $newHour = find_working_hour($pdo, $workingHoursId);
                write_working_hour_audit(
                    $pdo,
                    $newStatus === 1 ? 'stylist_hours_activate' : 'stylist_hours_deactivate',
                    $workingHoursId,
                    working_hour_snapshot($oldHour),
                    working_hour_snapshot($newHour)
                );
                $successMessage = $newStatus === 1 ? 'Working hours activated successfully.' : 'Working hours deactivated successfully.';
            }
        }
    } catch (PDOException $exception) {
        $errorMessages[] = 'Working hours could not be saved. Please check the database setup.';
    }
}

if (isset($_GET['edit'])) {
    $editingHour = find_working_hour($pdo, (int) $_GET['edit']);
}

$stmt = $pdo->query(
    'SELECT stylist_id, display_name
     FROM stylist_profiles
     ORDER BY display_name'
);
$stylists = $stmt->fetchAll();

$stmt = $pdo->query(
    'SELECT swh.working_hours_id, swh.stylist_id, sp.display_name,
            swh.day_of_week, swh.start_time, swh.end_time, swh.is_active
     FROM stylist_working_hours swh
     INNER JOIN stylist_profiles sp ON sp.stylist_id = swh.stylist_id
     ORDER BY FIELD(swh.day_of_week, "Mon", "Tue", "Wed", "Thu", "Fri", "Sat", "Sun"),
              swh.start_time,
              sp.display_name'
);
$workingHours = $stmt->fetchAll();
$workingHoursByDay = array_fill_keys($allowedDays, []);

foreach ($workingHours as $hour) {
    $workingHoursByDay[$hour['day_of_week']][] = $hour;
}

$postedWorkingHoursId = (int) ($_POST['working_hours_id'] ?? 0);
$postedIsActive = (($_POST['action'] ?? '') === 'save_working_hour') ? (isset($_POST['is_active']) ? 1 : 0) : 1;
$formValues = $editingHour ?: [
    'working_hours_id' => $postedWorkingHoursId,
    'stylist_id' => $_POST['stylist_id'] ?? '',
    'day_of_week' => $_POST['day_of_week'] ?? '',
    'start_time' => $_POST['start_time'] ?? '',
    'end_time' => $_POST['end_time'] ?? '',
    'is_active' => $postedIsActive,
];
$isEditing = $editingHour !== null || (($_POST['action'] ?? '') === 'save_working_hour' && $postedWorkingHoursId > 0);
$showHoursModal = $isEditing || (($errorMessages !== []) && ($_POST['action'] ?? '') === 'save_working_hour');

$pageTitle = 'Admin Stylist Hours | GlamBook';
$bodyClass = 'admin-page';
$mainClass = 'admin-app-shell';
$showSiteHeader = false;
$showSiteFooter = false;
$activeAdminPage = 'stylist_hours';

require_once __DIR__ . '/includes/header.php';
?>

<div class="admin-layout">
    <?php require __DIR__ . '/includes/admin_sidebar.php'; ?>

    <section class="admin-content">
        <header class="admin-topbar">
            <div><h1>GlamBook Admin</h1><p>Stylist Working Hours</p></div>
            <div class="topbar-tools">
                <span class="date-pill"><?= e(date('l, F j, Y')) ?></span>
                <label class="search-pill"><span>Search</span><input id="hoursSearch" type="search" placeholder="Search hours"></label>
            </div>
        </header>

        <?php if ($successMessage !== ''): ?>
            <p class="status-message status-success"><?= e($successMessage) ?></p>
        <?php endif; ?>

        <?php foreach ($errorMessages as $message): ?>
            <p class="status-message status-error"><?= e($message) ?></p>
        <?php endforeach; ?>

        <div id="hoursModal" class="modal-backdrop" <?= $showHoursModal ? '' : 'hidden' ?>>
            <article class="client-card modal-card">
                <div class="section-header-row">
                    <h2><?= $isEditing ? 'Edit Working Hours' : 'Add Working Hours' ?></h2>
                    <?php if ($isEditing): ?>
                        <a class="client-btn outline-btn" href="<?= e(app_url('admin_stylist_hours.php')) ?>">Cancel Edit</a>
                    <?php else: ?>
                        <button id="closeHoursModal" class="client-btn outline-btn" type="button">Close</button>
                    <?php endif; ?>
                </div>

                <?php if (!$stylists): ?>
                    <p>Add a stylist before creating working hours.</p>
                <?php else: ?>
                    <form class="client-form" method="post" action="<?= e(app_url('admin_stylist_hours.php')) ?>">
                        <input type="hidden" name="action" value="save_working_hour">
                        <input type="hidden" name="working_hours_id" value="<?= e((string) ($formValues['working_hours_id'] ?? 0)) ?>">

                        <label>
                            <span>Stylist</span>
                            <select name="stylist_id" required>
                                <option value="">Select stylist</option>
                                <?php foreach ($stylists as $stylist): ?>
                                    <option value="<?= e((string) $stylist['stylist_id']) ?>" <?= (int) ($formValues['stylist_id'] ?? 0) === (int) $stylist['stylist_id'] ? 'selected' : '' ?>>
                                        <?= e($stylist['display_name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </label>

                        <div class="form-grid">
                            <label>
                                <span>Day</span>
                                <select name="day_of_week" required>
                                    <option value="">Select day</option>
                                    <?php foreach ($allowedDays as $day): ?>
                                        <option value="<?= e($day) ?>" <?= ($formValues['day_of_week'] ?? '') === $day ? 'selected' : '' ?>><?= e($day) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>

                            <label>
                                <span>Start Time</span>
                                <input type="time" name="start_time" value="<?= e(substr((string) ($formValues['start_time'] ?? ''), 0, 5)) ?>" required>
                            </label>

                            <label>
                                <span>End Time</span>
                                <input type="time" name="end_time" value="<?= e(substr((string) ($formValues['end_time'] ?? ''), 0, 5)) ?>" required>
                            </label>

                            <label class="checkbox-row">
                                <input type="checkbox" name="is_active" value="1" <?= (int) ($formValues['is_active'] ?? 1) === 1 ? 'checked' : '' ?>>
                                <span>Active</span>
                            </label>
                        </div>

                        <button class="client-btn" type="submit"><?= $isEditing ? 'Update Hours' : 'Create Hours' ?></button>
                    </form>
                <?php endif; ?>
            </article>
        </div>

        <article class="client-card weekly-hours-card">
            <div class="section-header-row">
                <h2>Quick View</h2>
                <button id="showHoursModal" class="client-btn" type="button">Add Working Hours</button>
            </div>
            <div class="weekly-hours-grid">
                <?php foreach ($workingHoursByDay as $day => $hoursForDay): ?>
                    <section class="weekly-hours-day">
                        <h3><?= e($day) ?></h3>

                        <?php if (!$hoursForDay): ?>
                            <p class="form-note">No hours set</p>
                        <?php endif; ?>

                        <?php foreach ($hoursForDay as $hour): ?>
                            <?php $isActive = (int) $hour['is_active']; ?>
                                <div class="weekly-hours-block <?= e(stylist_color_class((int) $hour['stylist_id'])) ?> <?= $isActive === 1 ? 'is-active' : 'is-inactive' ?>">
                                    <strong><?= e($hour['display_name']) ?></strong>
                                    <span><?= e(format_time_label($hour['start_time'])) ?> - <?= e(format_time_label($hour['end_time'])) ?></span>
                                </div>
                        <?php endforeach; ?>
                    </section>
                <?php endforeach; ?>
            </div>
        </article>

        <article class="client-card admin-table-card">
            <div class="section-header-row">
                <h2>Working Hours</h2>
                <button class="client-btn" type="button" data-open-hours-modal>Add Hours</button>
            </div>

            <div class="client-table-wrap">
                <table class="client-table admin-table">
                    <thead>
                        <tr>
                            <th>Stylist</th>
                            <th>Day</th>
                            <th>Start Time</th>
                            <th>End Time</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!$workingHours): ?>
                            <tr><td colspan="6">No working hours found. Add the first row above.</td></tr>
                        <?php endif; ?>

                        <?php foreach ($workingHours as $hour): ?>
                            <?php $isActive = (int) $hour['is_active']; ?>
                            <tr class="working-hour-row">
                                <td><strong><?= e($hour['display_name']) ?></strong></td>
                                <td><?= e($hour['day_of_week']) ?></td>
                                <td><?= e(format_time_label($hour['start_time'])) ?></td>
                                <td><?= e(format_time_label($hour['end_time'])) ?></td>
                                <td><span class="status-chip <?= $isActive === 1 ? 'active' : 'inactive' ?>"><?= $isActive === 1 ? 'Active' : 'Inactive' ?></span></td>
                                <td>
                                    <div class="table-actions">
                                        <a class="client-btn pale-btn" href="<?= e(app_url('admin_stylist_hours.php?edit=' . $hour['working_hours_id'])) ?>">Edit</a>
                                        <form method="post" action="<?= e(app_url('admin_stylist_hours.php')) ?>">
                                            <input type="hidden" name="action" value="toggle_status">
                                            <input type="hidden" name="working_hours_id" value="<?= e((string) $hour['working_hours_id']) ?>">
                                            <button class="client-btn outline-btn" type="submit"><?= $isActive === 1 ? 'Deactivate' : 'Activate' ?></button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </article>
    </section>
</div>

<script>
const hoursModal = document.getElementById('hoursModal');
const closeHoursModal = document.getElementById('closeHoursModal');
const openHoursButtons = document.querySelectorAll('#showHoursModal, [data-open-hours-modal]');

openHoursButtons.forEach(function (button) {
    button.addEventListener('click', function () {
        if (hoursModal) {
            hoursModal.hidden = false;
        }
    });
});

if (closeHoursModal && hoursModal) {
    closeHoursModal.addEventListener('click', function () {
        hoursModal.hidden = true;
    });
}

const hoursSearch = document.getElementById('hoursSearch');
if (hoursSearch) {
    hoursSearch.addEventListener('input', function () {
        const searchText = hoursSearch.value.toLowerCase();
        document.querySelectorAll('.working-hour-row').forEach(function (row) {
            row.hidden = !row.textContent.toLowerCase().includes(searchText);
        });
    });
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
