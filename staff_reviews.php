<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_role(['admin', 'receptionist']);
date_default_timezone_set('Asia/Manila');

$pdo = get_db_connection();
$currentRole = current_user_role();
$isAdmin = $currentRole === 'admin';
$successMessage = '';
$errorMessages = [];

function staff_review_date(?string $date): string
{
    return $date ? date('M j, Y', strtotime($date)) : '-';
}

function staff_review_time(?string $time): string
{
    return $time ? date('g:i A', strtotime($time)) : '-';
}

function staff_review_datetime(?string $dateTime): string
{
    return $dateTime ? date('M j, Y g:i A', strtotime($dateTime)) : '-';
}

function staff_review_stars(int $rating): string
{
    return str_repeat('★', max(0, min(5, $rating))) . str_repeat('☆', max(0, 5 - $rating));
}

function staff_review_add_search(array &$where, array &$params, string $search): void
{
    $search = trim(preg_replace('/\s+/', ' ', $search));
    if ($search === '') {
        return;
    }

    $fields = [
        'cp.fname',
        'cp.lname',
        "CONCAT(cp.fname, ' ', cp.lname)",
        'sp.display_name',
        'r.comment',
    ];
    $parts = [];

    foreach ($fields as $index => $field) {
        $param = 'search_full_' . $index;
        $params[$param] = '%' . $search . '%';
        $parts[] = "{$field} LIKE :{$param}";
    }

    $tokens = client_search_tokens($search);
    if (count($tokens) > 1) {
        $tokenGroups = [];
        foreach ($tokens as $tokenIndex => $token) {
            $tokenParts = [];
            foreach ($fields as $fieldIndex => $field) {
                $param = 'search_token_' . $tokenIndex . '_' . $fieldIndex;
                $params[$param] = '%' . $token . '%';
                $tokenParts[] = "{$field} LIKE :{$param}";
            }
            $tokenGroups[] = '(' . implode(' OR ', $tokenParts) . ')';
        }
        $parts[] = '(' . implode(' AND ', $tokenGroups) . ')';
    }

    $where[] = '(' . implode(' OR ', $parts) . ')';
}

function staff_review_audit(PDO $pdo, string $actionType, int $reviewId, array $oldValue, array $newValue): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO audit_logs (user_id, action_type, entity_type, entity_id, old_value, new_value)
         VALUES (:user_id, :action_type, :entity_type, :entity_id, :old_value, :new_value)'
    );
    $stmt->execute([
        'user_id' => current_user_id(),
        'action_type' => $actionType,
        'entity_type' => 'Review',
        'entity_id' => $reviewId,
        'old_value' => json_encode($oldValue),
        'new_value' => json_encode($newValue),
    ]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $reviewId = (int) ($_POST['review_id'] ?? 0);

    if (!$isAdmin) {
        $errorMessages[] = 'Only admins can moderate reviews.';
    } elseif (!in_array($action, ['hide', 'restore'], true)) {
        $errorMessages[] = 'Review action is not valid.';
    } elseif ($reviewId <= 0) {
        $errorMessages[] = 'Review record was not found.';
    } else {
        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare(
                'SELECT review_id, is_visible
                 FROM reviews
                 WHERE review_id = :review_id
                 FOR UPDATE'
            );
            $stmt->execute(['review_id' => $reviewId]);
            $review = $stmt->fetch();

            if (!$review) {
                $errorMessages[] = 'Review record was not found.';
                $pdo->rollBack();
            } else {
                $newVisibility = $action === 'hide' ? 0 : 1;
                $oldValue = ['is_visible' => (int) $review['is_visible']];
                $newValue = ['is_visible' => $newVisibility];

                $updateStmt = $pdo->prepare(
                    'UPDATE reviews
                     SET is_visible = :is_visible
                     WHERE review_id = :review_id'
                );
                $updateStmt->execute([
                    'is_visible' => $newVisibility,
                    'review_id' => $reviewId,
                ]);

                staff_review_audit($pdo, $action === 'hide' ? 'review_hide' : 'review_restore', $reviewId, $oldValue, $newValue);
                $pdo->commit();
                $successMessage = $action === 'hide' ? 'Review hidden successfully.' : 'Review restored successfully.';
            }
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errorMessages[] = 'Review moderation could not be saved.';
        }
    }
}

$search = trim((string) ($_GET['search'] ?? ''));
$ratingFilter = (int) ($_GET['rating'] ?? 0);
$visibilityFilter = trim((string) ($_GET['visibility'] ?? 'all'));
$dateFrom = trim((string) ($_GET['date_from'] ?? ''));
$dateTo = trim((string) ($_GET['date_to'] ?? ''));
$appointmentDate = trim((string) ($_GET['appointment_date'] ?? ''));

if ($ratingFilter < 1 || $ratingFilter > 5) {
    $ratingFilter = 0;
}
if (!in_array($visibilityFilter, ['all', 'public', 'hidden'], true)) {
    $visibilityFilter = 'all';
}
foreach (['dateFrom', 'dateTo', 'appointmentDate'] as $dateVar) {
    if ($$dateVar !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $$dateVar)) {
        $$dateVar = '';
    }
}

$where = ['1 = 1'];
$params = [];

if ($search !== '') {
    staff_review_add_search($where, $params, $search);
}
if ($ratingFilter > 0) {
    $where[] = 'r.rating = :rating';
    $params['rating'] = $ratingFilter;
}
if ($visibilityFilter === 'public') {
    $where[] = 'r.is_visible = 1';
} elseif ($visibilityFilter === 'hidden') {
    $where[] = 'r.is_visible = 0';
}
if ($dateFrom !== '') {
    $where[] = 'DATE(r.created_at) >= :date_from';
    $params['date_from'] = $dateFrom;
}
if ($dateTo !== '') {
    $where[] = 'DATE(r.created_at) <= :date_to';
    $params['date_to'] = $dateTo;
}
if ($appointmentDate !== '') {
    $where[] = 'a.appointment_date = :appointment_date';
    $params['appointment_date'] = $appointmentDate;
}

$reviewSql = "
    SELECT
        r.review_id,
        r.appointment_id,
        r.rating,
        r.comment,
        r.created_at,
        r.is_visible,
        cp.fname,
        cp.lname,
        sp.display_name AS stylist_name,
        sp.level AS stylist_level,
        a.appointment_date,
        a.start_time,
        a.end_time,
        COALESCE(svc.service_names, '-') AS service_names
    FROM reviews r
    INNER JOIN appointments a ON a.appointment_id = r.appointment_id
    INNER JOIN client_profiles cp ON cp.client_id = r.client_id
    INNER JOIN stylist_profiles sp ON sp.stylist_id = r.stylist_id
    LEFT JOIN (
        SELECT
            aps.appointment_id,
            GROUP_CONCAT(s.service_name ORDER BY s.service_name SEPARATOR ', ') AS service_names
        FROM appointment_services aps
        INNER JOIN services s ON s.service_id = aps.service_id
        GROUP BY aps.appointment_id
    ) svc ON svc.appointment_id = r.appointment_id
    WHERE " . implode(' AND ', $where) . "
    ORDER BY r.created_at DESC, r.review_id DESC
    LIMIT 200
";
$reviewStmt = $pdo->prepare($reviewSql);
$reviewStmt->execute($params);
$reviews = $reviewStmt->fetchAll();

$pageTitle = ($isAdmin ? 'Admin' : 'Receptionist') . ' Reviews | GlamBook';
$bodyClass = $isAdmin ? 'admin-page' : 'receptionist-page';
$mainClass = $isAdmin ? 'admin-app-shell' : 'receptionist-app-shell';
$showSiteHeader = false;
$showSiteFooter = false;
$activeAdminPage = 'reviews';
$activeReceptionistPage = 'reviews';

require_once __DIR__ . '/includes/header.php';
?>

<div class="<?= e($isAdmin ? 'admin-layout' : 'receptionist-layout') ?>">
    <?php require __DIR__ . ($isAdmin ? '/includes/admin_sidebar.php' : '/includes/receptionist_sidebar.php'); ?>

    <section class="<?= e($isAdmin ? 'admin-content' : 'receptionist-content') ?>">
        <header class="<?= e($isAdmin ? 'admin-topbar' : 'frontdesk-topbar') ?>">
            <div>
                <h1>Client Reviews</h1>
                <p>View client feedback and review visibility status.</p>
            </div>
            <div class="topbar-tools">
                <span class="date-pill"><?= e(date('M d, Y')) ?></span>
            </div>
        </header>

        <?php if ($successMessage !== ''): ?>
            <p class="status-message status-success"><?= e($successMessage) ?></p>
        <?php endif; ?>

        <?php foreach ($errorMessages as $message): ?>
            <p class="status-message status-error"><?= e($message) ?></p>
        <?php endforeach; ?>

        <article class="client-card appointment-filter-card">
            <div class="section-header-row">
                <h2>Find Reviews</h2>
                <a class="client-btn outline-btn" href="<?= e(app_url('staff_reviews.php')) ?>">Reset</a>
            </div>

            <form class="client-form compact-filter-form" method="get" action="<?= e(app_url('staff_reviews.php')) ?>">
                <div class="form-grid">
                    <label>
                        <span>Search</span>
                        <input type="search" name="search" value="<?= e($search) ?>" placeholder="Client, stylist, or comment">
                    </label>

                    <label>
                        <span>Rating</span>
                        <select name="rating">
                            <option value="0">Any rating</option>
                            <?php for ($rating = 5; $rating >= 1; $rating--): ?>
                                <option value="<?= $rating ?>" <?= $ratingFilter === $rating ? 'selected' : '' ?>><?= $rating ?> star<?= $rating === 1 ? '' : 's' ?></option>
                            <?php endfor; ?>
                        </select>
                    </label>

                    <label>
                        <span>Visibility</span>
                        <select name="visibility">
                            <option value="all" <?= $visibilityFilter === 'all' ? 'selected' : '' ?>>All</option>
                            <option value="public" <?= $visibilityFilter === 'public' ? 'selected' : '' ?>>Public</option>
                            <option value="hidden" <?= $visibilityFilter === 'hidden' ? 'selected' : '' ?>>Hidden</option>
                        </select>
                    </label>

                    <label>
                        <span>Submitted From</span>
                        <input type="date" name="date_from" value="<?= e($dateFrom) ?>">
                    </label>

                    <label>
                        <span>Submitted To</span>
                        <input type="date" name="date_to" value="<?= e($dateTo) ?>">
                    </label>

                    <label>
                        <span>Appointment Date</span>
                        <input type="date" name="appointment_date" value="<?= e($appointmentDate) ?>">
                    </label>
                </div>

                <button class="client-btn" type="submit">Apply Filters</button>
            </form>
        </article>

        <article class="client-card admin-table-card">
            <div class="section-header-row">
                <h2>Reviews</h2>
                <span class="form-note"><?= count($reviews) ?> review<?= count($reviews) === 1 ? '' : 's' ?> shown</span>
            </div>

            <div class="client-table-wrap">
                <table class="client-table admin-table reviews-admin-table">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Rating</th>
                            <th>Review</th>
                            <th>Visibility</th>
                            <th>Client</th>
                            <th>Stylist</th>
                            <th>Appointment</th>
                            <th>Services</th>
                            <th>Submitted</th>
                            <?php if ($isAdmin): ?>
                                <th>Action</th>
                            <?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!$reviews): ?>
                            <tr>
                                <td colspan="<?= $isAdmin ? 10 : 9 ?>">No reviews found.</td>
                            </tr>
                        <?php endif; ?>

                        <?php foreach ($reviews as $review): ?>
                            <?php
                            $isVisible = (int) $review['is_visible'] === 1;
                            $clientName = trim($review['fname'] . ' ' . $review['lname']);
                            ?>
                            <tr>
                                <td>#<?= (int) $review['review_id'] ?></td>
                                <td>
                                    <strong><?= e(staff_review_stars((int) $review['rating'])) ?></strong>
                                    <span class="form-note"><?= (int) $review['rating'] ?> / 5</span>
                                </td>
                                <td><?= trim((string) $review['comment']) !== '' ? nl2br(e($review['comment'])) : 'No comment provided.' ?></td>
                                <td>
                                    <span class="status-chip <?= $isVisible ? 'active' : 'inactive' ?>">
                                        <?= $isVisible ? 'Public' : 'Hidden' ?>
                                    </span>
                                </td>
                                <td><?= e($clientName) ?></td>
                                <td><?= e($review['stylist_name'] . ' - ' . $review['stylist_level']) ?></td>
                                <td>
                                    <strong><?= e(staff_review_date($review['appointment_date'])) ?></strong>
                                    <span class="form-note"><?= e(staff_review_time($review['start_time']) . ' - ' . staff_review_time($review['end_time'])) ?></span>
                                </td>
                                <td><?= e($review['service_names']) ?></td>
                                <td><?= e(staff_review_datetime($review['created_at'])) ?></td>
                                <?php if ($isAdmin): ?>
                                    <td>
                                        <form method="post" action="<?= e(app_url('staff_reviews.php?' . http_build_query($_GET))) ?>">
                                            <input type="hidden" name="review_id" value="<?= (int) $review['review_id'] ?>">
                                            <?php if ($isVisible): ?>
                                                <input type="hidden" name="action" value="hide">
                                                <button class="client-btn danger-soft-btn" type="submit">Hide Review</button>
                                            <?php else: ?>
                                                <input type="hidden" name="action" value="restore">
                                                <button class="client-btn pale-btn" type="submit">Restore Review</button>
                                            <?php endif; ?>
                                        </form>
                                    </td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </article>
    </section>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
