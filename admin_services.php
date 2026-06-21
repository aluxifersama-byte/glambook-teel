<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_role('admin');

const SERVICE_PLACEHOLDER_IMAGE = 'assets/uploads/services/service-placeholder.svg';
const SERVICE_UPLOAD_DIR = __DIR__ . '/assets/uploads/services/';
const SERVICE_UPLOAD_PATH = 'assets/uploads/services/';

function service_status_text(int $isActive): string
{
    return $isActive === 1 ? 'Active' : 'Inactive';
}

function service_image_src(?string $imagePath): string
{
    $path = trim($imagePath ?? '');

    if ($path !== '' && is_file(__DIR__ . '/' . $path)) {
        return app_url($path);
    }

    return app_url(SERVICE_PLACEHOLDER_IMAGE);
}

function service_snapshot(array $service): array
{
    return [
        'service_name' => $service['service_name'] ?? '',
        'service_image_path' => $service['service_image_path'] ?? null,
        'estimated_duration_minutes' => (int) ($service['estimated_duration_minutes'] ?? 0),
        'reward_points' => (int) ($service['reward_points'] ?? 0),
        'is_active' => (int) ($service['is_active'] ?? 0),
    ];
}

function write_service_audit(PDO $pdo, string $actionType, int $serviceId, ?array $oldValue, ?array $newValue): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO audit_logs (user_id, action_type, entity_type, entity_id, old_value, new_value)
         VALUES (:user_id, :action_type, :entity_type, :entity_id, :old_value, :new_value)'
    );

    $stmt->execute([
        'user_id' => current_user_id(),
        'action_type' => $actionType,
        'entity_type' => 'services',
        'entity_id' => $serviceId,
        'old_value' => $oldValue === null ? null : json_encode($oldValue),
        'new_value' => $newValue === null ? null : json_encode($newValue),
    ]);
}

function find_service(PDO $pdo, int $serviceId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT service_id, service_name, service_image_path, estimated_duration_minutes, reward_points, is_active
         FROM services
         WHERE service_id = :service_id
         LIMIT 1'
    );
    $stmt->execute(['service_id' => $serviceId]);
    $service = $stmt->fetch();

    return $service ?: null;
}

function upload_service_image(array $file, array &$errors): ?string
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }

    if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
        $errors[] = 'Service image could not be uploaded. Please try another file.';
        return null;
    }

    $extension = strtolower(pathinfo($file['name'] ?? '', PATHINFO_EXTENSION));
    $allowedExtensions = ['jpg', 'jpeg', 'png', 'webp'];

    if (!in_array($extension, $allowedExtensions, true)) {
        $errors[] = 'Service image must be a JPG, JPEG, PNG, or WEBP file.';
        return null;
    }

    if (!is_uploaded_file($file['tmp_name']) || getimagesize($file['tmp_name']) === false) {
        $errors[] = 'Service image must be a valid image file.';
        return null;
    }

    if (!is_dir(SERVICE_UPLOAD_DIR)) {
        mkdir(SERVICE_UPLOAD_DIR, 0775, true);
    }

    $filename = 'service_' . date('YmdHis') . '_' . bin2hex(random_bytes(4)) . '.' . $extension;
    $relativePath = SERVICE_UPLOAD_PATH . $filename;

    if (!move_uploaded_file($file['tmp_name'], __DIR__ . '/' . $relativePath)) {
        $errors[] = 'Service image could not be saved.';
        return null;
    }

    return $relativePath;
}

$pdo = get_db_connection();
$successMessage = '';
$errorMessages = [];
$editingService = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'save_service') {
            $serviceId = (int) ($_POST['service_id'] ?? 0);
            $serviceName = trim($_POST['service_name'] ?? '');
            $durationInput = trim($_POST['estimated_duration_minutes'] ?? '');
            $rewardPointsInput = trim($_POST['reward_points'] ?? '');
            $duration = ctype_digit($durationInput) ? (int) $durationInput : 0;
            $rewardPoints = ctype_digit($rewardPointsInput) ? (int) $rewardPointsInput : -1;

            if ($serviceName === '') {
                $errorMessages[] = 'Service name is required.';
            }

            if (!ctype_digit($durationInput) || $duration <= 0) {
                $errorMessages[] = 'Estimated duration must be a whole number greater than 0.';
            }

            if (!ctype_digit($rewardPointsInput)) {
                $errorMessages[] = 'Reward points must be a whole number 0 or greater.';
            }

            $oldService = $serviceId > 0 ? find_service($pdo, $serviceId) : null;

            if ($serviceId > 0 && $oldService === null) {
                $errorMessages[] = 'Service record was not found.';
            }

            $uploadedImagePath = upload_service_image($_FILES['service_image'] ?? [], $errorMessages);

            if (!$errorMessages) {
                if ($serviceId > 0) {
                    $imagePath = $uploadedImagePath ?? $oldService['service_image_path'];
                    $stmt = $pdo->prepare(
                        'UPDATE services
                         SET service_name = :service_name,
                             service_image_path = :service_image_path,
                             estimated_duration_minutes = :estimated_duration_minutes,
                             reward_points = :reward_points
                         WHERE service_id = :service_id'
                    );
                    $stmt->execute([
                        'service_name' => $serviceName,
                        'service_image_path' => $imagePath,
                        'estimated_duration_minutes' => $duration,
                        'reward_points' => $rewardPoints,
                        'service_id' => $serviceId,
                    ]);

                    $newService = find_service($pdo, $serviceId);
                    write_service_audit($pdo, 'service_update', $serviceId, service_snapshot($oldService), service_snapshot($newService));
                    $successMessage = 'Service updated successfully.';
                } else {
                    $stmt = $pdo->prepare(
                        'INSERT INTO services (service_name, service_image_path, estimated_duration_minutes, reward_points, is_active)
                         VALUES (:service_name, :service_image_path, :estimated_duration_minutes, :reward_points, 1)'
                    );
                    $stmt->execute([
                        'service_name' => $serviceName,
                        'service_image_path' => $uploadedImagePath,
                        'estimated_duration_minutes' => $duration,
                        'reward_points' => $rewardPoints,
                    ]);

                    $newServiceId = (int) $pdo->lastInsertId();
                    $newService = find_service($pdo, $newServiceId);
                    write_service_audit($pdo, 'service_create', $newServiceId, null, service_snapshot($newService));
                    $successMessage = 'Service created successfully.';
                }
            }
        }

        if ($action === 'toggle_status') {
            $serviceId = (int) ($_POST['service_id'] ?? 0);
            $oldService = find_service($pdo, $serviceId);

            if ($oldService === null) {
                $errorMessages[] = 'Service record was not found.';
            } else {
                $newStatus = (int) $oldService['is_active'] === 1 ? 0 : 1;
                $stmt = $pdo->prepare('UPDATE services SET is_active = :is_active WHERE service_id = :service_id');
                $stmt->execute([
                    'is_active' => $newStatus,
                    'service_id' => $serviceId,
                ]);

                $newService = find_service($pdo, $serviceId);
                write_service_audit($pdo, $newStatus === 1 ? 'service_activate' : 'service_deactivate', $serviceId, service_snapshot($oldService), service_snapshot($newService));
                $successMessage = $newStatus === 1 ? 'Service activated successfully.' : 'Service deactivated successfully.';
            }
        }
    } catch (PDOException $exception) {
        if ($exception->getCode() === '23000') {
            $errorMessages[] = 'A service with that name already exists.';
        } else {
            $errorMessages[] = 'Service changes could not be saved. Please check the database setup.';
        }
    }
}

if (isset($_GET['edit'])) {
    $editingService = find_service($pdo, (int) $_GET['edit']);
}

$showServiceForm = $editingService !== null || ($errorMessages && ($_POST['action'] ?? '') === 'save_service');

$stmt = $pdo->query(
    'SELECT service_id, service_name, service_image_path, estimated_duration_minutes, reward_points, is_active
     FROM services
     ORDER BY service_name'
);
$services = $stmt->fetchAll();

$pageTitle = 'Admin Services | GlamBook';
$bodyClass = 'admin-page';
$mainClass = 'admin-app-shell';
$showSiteHeader = false;
$showSiteFooter = false;
$activeAdminPage = 'services';

require_once __DIR__ . '/includes/header.php';
?>

<div class="admin-layout">
    <?php require __DIR__ . '/includes/admin_sidebar.php'; ?>

    <section class="admin-content">
        <header class="admin-topbar">
            <div><h1>GlamBook Admin</h1><p>Services</p></div>
            <div class="topbar-tools">
                <span class="date-pill"><?= e(date('l, F j, Y')) ?></span>
                <label class="search-pill"><span>Search</span><input id="serviceSearch" type="search" placeholder="Search services"></label>
            </div>
        </header>

        <?php if ($successMessage !== ''): ?>
            <p class="status-message status-success"><?= e($successMessage) ?></p>
        <?php endif; ?>

        <?php foreach ($errorMessages as $message): ?>
            <p class="status-message status-error"><?= e($message) ?></p>
        <?php endforeach; ?>

        <div id="serviceFormModal" class="modal-backdrop" <?= $showServiceForm ? '' : 'hidden' ?>>
            <article id="serviceFormCard" class="client-card modal-card admin-service-form-card">
                <div class="section-header-row">
                    <h2><?= $editingService ? 'Edit Service' : 'Add Service' ?></h2>
                    <?php if ($editingService): ?>
                        <a class="client-btn outline-btn" href="<?= e(app_url('admin_services.php')) ?>">Cancel Edit</a>
                    <?php else: ?>
                        <button id="cancelServiceForm" class="client-btn outline-btn" type="button">Cancel</button>
                    <?php endif; ?>
                </div>

                <form class="client-form" method="post" action="<?= e(app_url('admin_services.php')) ?>" enctype="multipart/form-data">
                    <input type="hidden" name="action" value="save_service">
                    <input type="hidden" name="service_id" value="<?= e((string) ($editingService['service_id'] ?? 0)) ?>">

                    <div class="form-grid">
                        <label>
                            <span>Service Name</span>
                            <input type="text" name="service_name" value="<?= e($editingService['service_name'] ?? '') ?>" required>
                        </label>

                        <label>
                            <span>Estimated Duration Minutes</span>
                            <input type="number" name="estimated_duration_minutes" min="1" value="<?= e((string) ($editingService['estimated_duration_minutes'] ?? '')) ?>" required>
                        </label>

                        <label>
                            <span>Reward Points</span>
                            <input type="number" name="reward_points" min="0" value="<?= e((string) ($editingService['reward_points'] ?? 0)) ?>" required>
                        </label>

                        <label>
                            <span>Service Image</span>
                            <input type="file" name="service_image" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp">
                        </label>
                    </div>

                    <?php if ($editingService && !empty($editingService['service_image_path'])): ?>
                        <p class="form-note">Current image: <?= e($editingService['service_image_path']) ?></p>
                    <?php endif; ?>

                    <button class="client-btn" type="submit"><?= $editingService ? 'Update Service' : 'Create Service' ?></button>
                </form>
            </article>
        </div>

        <article class="client-card admin-table-card">
            <div class="section-header-row">
                <h2>Service Catalog</h2>
                <button id="showServiceForm" class="client-btn" type="button">Add Service</button>
            </div>
            <div class="client-table-wrap">
                <table class="client-table admin-table service-admin-table">
                    <thead>
                        <tr><th>Image</th><th>Name</th><th>Duration</th><th>Reward Points</th><th>Active</th><th>Actions</th></tr>
                    </thead>
                    <tbody>
                        <?php if (!$services): ?>
                            <tr><td colspan="6">No services found. Add the first service above.</td></tr>
                        <?php endif; ?>

                        <?php foreach ($services as $service): ?>
                            <?php
                                $isActive = (int) $service['is_active'];
                                $statusText = service_status_text($isActive);
                            ?>
                            <tr class="service-row">
                                <td><img class="service-thumb" src="<?= e(service_image_src($service['service_image_path'])) ?>" alt="<?= e($service['service_name']) ?>"></td>
                                <td><strong><?= e($service['service_name']) ?></strong></td>
                                <td><?= e((string) $service['estimated_duration_minutes']) ?> mins</td>
                                <td><?= e((string) $service['reward_points']) ?></td>
                                <td><span class="status-chip <?= $isActive === 1 ? 'active' : 'inactive' ?>"><?= e($statusText) ?></span></td>
                                <td>
                                    <div class="table-actions">
                                        <a class="client-btn pale-btn" href="<?= e(app_url('admin_services.php?edit=' . $service['service_id'])) ?>">Edit</a>
                                        <form method="post" action="<?= e(app_url('admin_services.php')) ?>">
                                            <input type="hidden" name="action" value="toggle_status">
                                            <input type="hidden" name="service_id" value="<?= e((string) $service['service_id']) ?>">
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
const serviceFormModal = document.getElementById('serviceFormModal');
const serviceFormCard = document.getElementById('serviceFormCard');
const showServiceForm = document.getElementById('showServiceForm');
const cancelServiceForm = document.getElementById('cancelServiceForm');

if (showServiceForm && serviceFormModal) {
    showServiceForm.addEventListener('click', function () {
        serviceFormModal.hidden = false;
    });
}

if (cancelServiceForm && serviceFormModal) {
    cancelServiceForm.addEventListener('click', function () {
        serviceFormModal.hidden = true;
    });
}

if (serviceFormModal && cancelServiceForm) {
    serviceFormModal.addEventListener('click', function (event) {
        if (event.target === serviceFormModal) {
            serviceFormModal.hidden = true;
        }
    });
}

const serviceSearch = document.getElementById('serviceSearch');
if (serviceSearch) {
    serviceSearch.addEventListener('input', function () {
        const searchText = serviceSearch.value.toLowerCase();
        document.querySelectorAll('.service-row').forEach(function (row) {
            row.hidden = !row.textContent.toLowerCase().includes(searchText);
        });
    });
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
