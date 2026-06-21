<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_role('admin');

function promo_status_text(int $isActive): string
{
    return $isActive === 1 ? 'Active' : 'Inactive';
}

function promo_snapshot(array $promo): array
{
    return [
        'promo_name' => $promo['promo_name'] ?? '',
        'description' => $promo['description'] ?? '',
        'is_active' => (int) ($promo['is_active'] ?? 0),
    ];
}

function write_promo_audit(PDO $pdo, string $actionType, int $promoId, ?array $oldValue, ?array $newValue): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO audit_logs (user_id, action_type, entity_type, entity_id, old_value, new_value)
         VALUES (:user_id, :action_type, :entity_type, :entity_id, :old_value, :new_value)'
    );

    $stmt->execute([
        'user_id' => current_user_id(),
        'action_type' => $actionType,
        'entity_type' => 'promos',
        'entity_id' => $promoId,
        'old_value' => $oldValue === null ? null : json_encode($oldValue),
        'new_value' => $newValue === null ? null : json_encode($newValue),
    ]);
}

function find_promo(PDO $pdo, int $promoId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT promo_id, promo_name, description, is_active, created_at, updated_at
         FROM promos
         WHERE promo_id = :promo_id
         LIMIT 1'
    );
    $stmt->execute(['promo_id' => $promoId]);
    $promo = $stmt->fetch();

    return $promo ?: null;
}

function format_promo_datetime(?string $value): string
{
    if (!$value) {
        return '-';
    }

    return date('M j, Y g:i A', strtotime($value));
}

$pdo = get_db_connection();
$successMessage = '';
$errorMessages = [];
$editingPromo = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'save_promo') {
            $promoId = (int) ($_POST['promo_id'] ?? 0);
            $promoName = trim($_POST['promo_name'] ?? '');
            $description = trim($_POST['description'] ?? '');

            if ($promoName === '') {
                $errorMessages[] = 'Promo name is required.';
            }

            $oldPromo = $promoId > 0 ? find_promo($pdo, $promoId) : null;

            if ($promoId > 0 && $oldPromo === null) {
                $errorMessages[] = 'Promo record was not found.';
            }

            if (!$errorMessages) {
                if ($promoId > 0) {
                    $stmt = $pdo->prepare(
                        'UPDATE promos
                         SET promo_name = :promo_name,
                             description = :description
                         WHERE promo_id = :promo_id'
                    );
                    $stmt->execute([
                        'promo_name' => $promoName,
                        'description' => $description === '' ? null : $description,
                        'promo_id' => $promoId,
                    ]);

                    $newPromo = find_promo($pdo, $promoId);
                    write_promo_audit($pdo, 'promo_update', $promoId, promo_snapshot($oldPromo), promo_snapshot($newPromo));
                    $successMessage = 'Promo updated successfully.';
                } else {
                    $stmt = $pdo->prepare(
                        'INSERT INTO promos (promo_name, description, is_active)
                         VALUES (:promo_name, :description, 1)'
                    );
                    $stmt->execute([
                        'promo_name' => $promoName,
                        'description' => $description === '' ? null : $description,
                    ]);

                    $newPromoId = (int) $pdo->lastInsertId();
                    $newPromo = find_promo($pdo, $newPromoId);
                    write_promo_audit($pdo, 'promo_create', $newPromoId, null, promo_snapshot($newPromo));
                    $successMessage = 'Promo created successfully.';
                }
            }
        }

        if ($action === 'toggle_status') {
            $promoId = (int) ($_POST['promo_id'] ?? 0);
            $oldPromo = find_promo($pdo, $promoId);

            if ($oldPromo === null) {
                $errorMessages[] = 'Promo record was not found.';
            } else {
                $newStatus = (int) $oldPromo['is_active'] === 1 ? 0 : 1;
                $stmt = $pdo->prepare('UPDATE promos SET is_active = :is_active WHERE promo_id = :promo_id');
                $stmt->execute([
                    'is_active' => $newStatus,
                    'promo_id' => $promoId,
                ]);

                $newPromo = find_promo($pdo, $promoId);
                write_promo_audit(
                    $pdo,
                    $newStatus === 1 ? 'promo_activate' : 'promo_deactivate',
                    $promoId,
                    promo_snapshot($oldPromo),
                    promo_snapshot($newPromo)
                );
                $successMessage = $newStatus === 1 ? 'Promo activated successfully.' : 'Promo deactivated successfully.';
            }
        }
    } catch (PDOException $exception) {
        $errorMessages[] = 'Promo changes could not be saved. Please check the database setup.';
    }
}

if (isset($_GET['edit'])) {
    $editingPromo = find_promo($pdo, (int) $_GET['edit']);
}

$postedPromoId = (int) ($_POST['promo_id'] ?? 0);
$isEditingForm = $editingPromo !== null || (($_POST['action'] ?? '') === 'save_promo' && $postedPromoId > 0);
$showPromoForm = $editingPromo !== null || ($errorMessages && ($_POST['action'] ?? '') === 'save_promo');
$formValues = $editingPromo ?: [
    'promo_id' => $postedPromoId,
    'promo_name' => $_POST['promo_name'] ?? '',
    'description' => $_POST['description'] ?? '',
];

$stmt = $pdo->query(
    'SELECT promo_id, promo_name, description, is_active, created_at, updated_at
     FROM promos
     ORDER BY created_at DESC, promo_name'
);
$promos = $stmt->fetchAll();

$pageTitle = 'Admin Promos | GlamBook';
$bodyClass = 'admin-page';
$mainClass = 'admin-app-shell';
$showSiteHeader = false;
$showSiteFooter = false;
$activeAdminPage = 'promos';

require_once __DIR__ . '/includes/header.php';
?>

<div class="admin-layout">
    <?php require __DIR__ . '/includes/admin_sidebar.php'; ?>

    <section class="admin-content">
        <header class="admin-topbar">
            <div><h1>GlamBook Admin</h1><p>Promo Tags</p></div>
            <div class="topbar-tools">
                <span class="date-pill"><?= e(date('l, F j, Y')) ?></span>
                <label class="search-pill"><span>Search</span><input id="promoSearch" type="search" placeholder="Search promos"></label>
            </div>
        </header>

        <?php if ($successMessage !== ''): ?>
            <p class="status-message status-success"><?= e($successMessage) ?></p>
        <?php endif; ?>

        <?php foreach ($errorMessages as $message): ?>
            <p class="status-message status-error"><?= e($message) ?></p>
        <?php endforeach; ?>

        <article id="promoFormCard" class="client-card admin-promo-form-card" <?= $showPromoForm ? '' : 'hidden' ?>>
            <div class="section-header-row">
                <h2><?= $isEditingForm ? 'Edit Promo' : 'Add Promo' ?></h2>
                <?php if ($isEditingForm): ?>
                    <a class="client-btn outline-btn" href="<?= e(app_url('admin_promos.php')) ?>">Cancel Edit</a>
                <?php else: ?>
                    <button id="cancelPromoForm" class="client-btn outline-btn" type="button">Cancel</button>
                <?php endif; ?>
            </div>

            <form class="client-form" method="post" action="<?= e(app_url('admin_promos.php')) ?>">
                <input type="hidden" name="action" value="save_promo">
                <input type="hidden" name="promo_id" value="<?= e((string) ($formValues['promo_id'] ?? 0)) ?>">

                <div class="form-grid">
                    <label>
                        <span>Promo Name</span>
                        <input type="text" name="promo_name" value="<?= e($formValues['promo_name'] ?? '') ?>" required>
                    </label>

                    <label>
                        <span>Description</span>
                        <textarea name="description" rows="3"><?= e($formValues['description'] ?? '') ?></textarea>
                    </label>
                </div>

                <button class="client-btn" type="submit"><?= $isEditingForm ? 'Update Promo' : 'Create Promo' ?></button>
            </form>
        </article>

        <article class="client-card admin-table-card">
            <div class="section-header-row">
                <h2>Promo Tags</h2>
                <button id="showPromoForm" class="client-btn" type="button">Add Tag</button>
            </div>

            <div class="client-table-wrap">
                <table class="client-table admin-table">
                    <thead>
                        <tr>
                            <th>Promo Name</th>
                            <th>Description</th>
                            <th>Status</th>
                            <th>Created</th>
                            <th>Updated</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!$promos): ?>
                            <tr><td colspan="6">No promos found. Add the first promo tag above.</td></tr>
                        <?php endif; ?>

                        <?php foreach ($promos as $promo): ?>
                            <?php $isActive = (int) $promo['is_active']; ?>
                            <tr class="promo-row">
                                <td><strong><?= e($promo['promo_name']) ?></strong></td>
                                <td><?= e($promo['description'] ?: '-') ?></td>
                                <td><span class="status-chip <?= $isActive === 1 ? 'active' : 'inactive' ?>"><?= e(promo_status_text($isActive)) ?></span></td>
                                <td><?= e(format_promo_datetime($promo['created_at'])) ?></td>
                                <td><?= e(format_promo_datetime($promo['updated_at'])) ?></td>
                                <td>
                                    <div class="table-actions">
                                        <a class="client-btn pale-btn" href="<?= e(app_url('admin_promos.php?edit=' . $promo['promo_id'])) ?>">Edit</a>
                                        <form method="post" action="<?= e(app_url('admin_promos.php')) ?>">
                                            <input type="hidden" name="action" value="toggle_status">
                                            <input type="hidden" name="promo_id" value="<?= e((string) $promo['promo_id']) ?>">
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
const promoFormCard = document.getElementById('promoFormCard');
const showPromoForm = document.getElementById('showPromoForm');
const cancelPromoForm = document.getElementById('cancelPromoForm');

if (showPromoForm && promoFormCard) {
    showPromoForm.addEventListener('click', function () {
        promoFormCard.hidden = false;
        promoFormCard.scrollIntoView({ behavior: 'smooth', block: 'start' });
    });
}

if (cancelPromoForm && promoFormCard) {
    cancelPromoForm.addEventListener('click', function () {
        promoFormCard.hidden = true;
    });
}

const promoSearch = document.getElementById('promoSearch');
if (promoSearch) {
    promoSearch.addEventListener('input', function () {
        const searchText = promoSearch.value.toLowerCase();
        document.querySelectorAll('.promo-row').forEach(function (row) {
            row.hidden = !row.textContent.toLowerCase().includes(searchText);
        });
    });
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
