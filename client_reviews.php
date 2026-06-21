<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/client_context.php';

require_role('client');
date_default_timezone_set('Asia/Manila');

$pdo = get_db_connection();
$clientId = (int) current_user_id();
$clientContext = current_client_context();
$successMessage = '';
$errorMessage = '';

function review_format_date(?string $date): string
{
    return $date ? date('M j, Y', strtotime($date)) : '-';
}

function review_format_time(?string $time): string
{
    return $time ? date('g:i A', strtotime($time)) : '-';
}

function review_format_datetime(?string $dateTime): string
{
    return $dateTime ? date('M j, Y g:i A', strtotime($dateTime)) : '-';
}

function review_write_audit(PDO $pdo, int $reviewId, array $newValue): void
{
    try {
        $stmt = $pdo->prepare(
            "INSERT INTO audit_logs (user_id, action_type, entity_type, entity_id, old_value, new_value)
             VALUES (:user_id, 'submit_review', 'Review', :entity_id, NULL, :new_value)"
        );
        $stmt->execute([
            ':user_id' => current_user_id(),
            ':entity_id' => $reviewId,
            ':new_value' => json_encode($newValue),
        ]);
    } catch (Throwable $e) {
        // TODO: Keep review submission working if audit logging is unavailable in a local setup.
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'submit_review') {
    $appointmentId = (int) ($_POST['appointment_id'] ?? 0);
    $rating = (int) ($_POST['rating'] ?? 0);
    $comment = trim((string) ($_POST['comment'] ?? ''));

    try {
        if ($appointmentId <= 0) {
            throw new RuntimeException('Please choose an appointment to review.');
        }

        if ($rating < 1 || $rating > 5) {
            throw new RuntimeException('Rating must be between 1 and 5.');
        }

        if (strlen($comment) > 500) {
            throw new RuntimeException('Review notes must be 500 characters or fewer.');
        }

        $pdo->beginTransaction();

        $appointmentStmt = $pdo->prepare(
            "SELECT appointment_id, stylist_id, client_id, status, updated_at
             FROM appointments
             WHERE appointment_id = :appointment_id
               AND client_id = :client_id
               AND status = 'Completed'
               AND updated_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
             FOR UPDATE"
        );
        $appointmentStmt->execute([
            ':appointment_id' => $appointmentId,
            ':client_id' => $clientId,
        ]);
        $appointment = $appointmentStmt->fetch();

        if (!$appointment) {
            throw new RuntimeException('This appointment is not eligible for review.');
        }

        $existingStmt = $pdo->prepare(
            'SELECT review_id
             FROM reviews
             WHERE appointment_id = :appointment_id
             LIMIT 1'
        );
        $existingStmt->execute([':appointment_id' => $appointmentId]);
        if ($existingStmt->fetchColumn()) {
            throw new RuntimeException('This appointment already has a review.');
        }

        $insertStmt = $pdo->prepare(
            'INSERT INTO reviews (appointment_id, stylist_id, client_id, rating, comment, is_visible)
             VALUES (:appointment_id, :stylist_id, :client_id, :rating, :comment, 1)'
        );
        $insertStmt->execute([
            ':appointment_id' => $appointmentId,
            ':stylist_id' => (int) $appointment['stylist_id'],
            ':client_id' => $clientId,
            ':rating' => $rating,
            ':comment' => $comment === '' ? null : $comment,
        ]);

        $reviewId = (int) $pdo->lastInsertId();
        review_write_audit($pdo, $reviewId, [
            'appointment_id' => $appointmentId,
            'stylist_id' => (int) $appointment['stylist_id'],
            'client_id' => $clientId,
            'rating' => $rating,
            'comment' => $comment,
            'is_visible' => 1,
        ]);

        $pdo->commit();
        $successMessage = 'Review submitted successfully.';
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $errorMessage = $e->getMessage();
    }
}

$eligibleStmt = $pdo->prepare(
    "SELECT
        a.appointment_id,
        a.stylist_id,
        a.appointment_date,
        a.start_time,
        a.end_time,
        a.updated_at,
        sp.display_name AS stylist_name,
        sp.level AS stylist_level,
        COALESCE(svc.service_names, '-') AS service_names
     FROM appointments a
     INNER JOIN stylist_profiles sp ON sp.stylist_id = a.stylist_id
     LEFT JOIN reviews r ON r.appointment_id = a.appointment_id
     LEFT JOIN (
        SELECT
            aps.appointment_id,
            GROUP_CONCAT(s.service_name ORDER BY s.service_name SEPARATOR ', ') AS service_names
        FROM appointment_services aps
        INNER JOIN services s ON s.service_id = aps.service_id
        GROUP BY aps.appointment_id
     ) svc ON svc.appointment_id = a.appointment_id
     WHERE a.client_id = :client_id
       AND a.status = 'Completed'
       AND a.updated_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
       AND r.review_id IS NULL
     ORDER BY a.appointment_date DESC, a.start_time DESC"
);
$eligibleStmt->execute([':client_id' => $clientId]);
$eligibleAppointments = $eligibleStmt->fetchAll();

$submittedStmt = $pdo->prepare(
    "SELECT
        r.review_id,
        r.appointment_id,
        r.rating,
        r.comment,
        r.created_at,
        r.is_visible,
        a.appointment_date,
        a.start_time,
        a.end_time,
        sp.display_name AS stylist_name,
        sp.level AS stylist_level,
        COALESCE(svc.service_names, '-') AS service_names
     FROM reviews r
     INNER JOIN appointments a ON a.appointment_id = r.appointment_id
     INNER JOIN stylist_profiles sp ON sp.stylist_id = r.stylist_id
     LEFT JOIN (
        SELECT
            aps.appointment_id,
            GROUP_CONCAT(s.service_name ORDER BY s.service_name SEPARATOR ', ') AS service_names
        FROM appointment_services aps
        INNER JOIN services s ON s.service_id = aps.service_id
        GROUP BY aps.appointment_id
     ) svc ON svc.appointment_id = r.appointment_id
     WHERE r.client_id = :client_id
     ORDER BY r.created_at DESC, r.review_id DESC"
);
$submittedStmt->execute([':client_id' => $clientId]);
$submittedReviews = $submittedStmt->fetchAll();

$pageTitle = 'Reviews | GlamBook';
$bodyClass = 'client-page';
$mainClass = 'client-app-shell';
$showSiteHeader = false;
$showSiteFooter = false;
$activeClientPage = 'reviews';

require_once __DIR__ . '/includes/header.php';
?>

<div class="client-layout">
    <?php require __DIR__ . '/includes/client_sidebar.php'; ?>

    <section class="client-content">
        <p class="client-kicker">GlamBook Client Experience</p>
        <h1>Reviews</h1>
        <p class="client-subtitle">Share feedback for completed appointments within 7 days.</p>

        <?php if ($successMessage !== ''): ?>
            <p class="status-message status-success"><?= e($successMessage) ?></p>
        <?php endif; ?>

        <?php if ($errorMessage !== ''): ?>
            <p class="status-message status-error"><?= e($errorMessage) ?></p>
        <?php endif; ?>

        <div class="reviews-grid">
            <article class="client-card review-card">
                <h2>Eligible Appointments</h2>
                <p><strong>Client:</strong> <?= e($clientContext['name']) ?></p>

                <?php if (empty($eligibleAppointments)): ?>
                    <p class="form-note">No completed appointments are currently eligible for review.</p>
                <?php else: ?>
                    <div class="review-eligible-list">
                        <?php foreach ($eligibleAppointments as $appointment): ?>
                            <section class="past-review">
                                <p><strong>Appointment:</strong> #<?= (int) $appointment['appointment_id'] ?></p>
                                <p><strong>Services:</strong> <?= e($appointment['service_names']) ?></p>
                                <p><strong>Stylist:</strong> <?= e($appointment['stylist_name'] . ' - ' . $appointment['stylist_level'] . ' Stylist') ?></p>
                                <p><strong>Date/Time:</strong> <?= e(review_format_date($appointment['appointment_date'])) ?>, <?= e(review_format_time($appointment['start_time'])) ?> - <?= e(review_format_time($appointment['end_time'])) ?></p>
                                <p class="form-note">Review window uses last completion update: <?= e(review_format_datetime($appointment['updated_at'])) ?></p>

                                <button class="client-btn" type="button" data-modal-open="reviewModal<?= (int) $appointment['appointment_id'] ?>">Write Review</button>

                                <div id="reviewModal<?= (int) $appointment['appointment_id'] ?>" class="modal-backdrop" hidden>
                                    <article class="client-card modal-card app-modal-card">
                                        <div class="section-header-row">
                                            <h2>Write Review</h2>
                                            <button class="client-btn outline-btn" type="button" data-modal-close>Close</button>
                                        </div>

                                        <p class="form-note">Appointment #<?= (int) $appointment['appointment_id'] ?> with <?= e($appointment['stylist_name']) ?></p>

                                        <form class="client-form" method="post" action="<?= e(app_url('client_reviews.php')) ?>">
                                            <input type="hidden" name="action" value="submit_review">
                                            <input type="hidden" name="appointment_id" value="<?= (int) $appointment['appointment_id'] ?>">

                                            <label>
                                                <span>Your Rating</span>
                                                <select name="rating" required>
                                                    <option value="">Choose rating</option>
                                                    <option value="5">5 - Excellent</option>
                                                    <option value="4">4 - Good</option>
                                                    <option value="3">3 - Okay</option>
                                                    <option value="2">2 - Needs improvement</option>
                                                    <option value="1">1 - Poor</option>
                                                </select>
                                            </label>

                                            <label>
                                                <span>Review Notes</span>
                                                <textarea name="comment" rows="4" maxlength="500" placeholder="Share your experience"></textarea>
                                            </label>

                                            <button class="client-btn" type="submit">Submit Review</button>
                                        </form>
                                    </article>
                                </div>
                            </section>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </article>

            <article class="client-card review-card">
                <h2>Submitted Reviews</h2>

                <?php if (empty($submittedReviews)): ?>
                    <p class="form-note">You have not submitted any reviews yet.</p>
                <?php else: ?>
                    <?php foreach ($submittedReviews as $review): ?>
                        <div class="past-review">
                            <p><strong>Appointment:</strong> #<?= (int) $review['appointment_id'] ?></p>
                            <p><strong>Services:</strong> <?= e($review['service_names']) ?></p>
                            <p><strong>Stylist:</strong> <?= e($review['stylist_name'] . ' - ' . $review['stylist_level'] . ' Stylist') ?></p>
                            <p><strong>Date/Time:</strong> <?= e(review_format_date($review['appointment_date'])) ?>, <?= e(review_format_time($review['start_time'])) ?> - <?= e(review_format_time($review['end_time'])) ?></p>
                            <p class="rating-text">Rating: <?= (int) $review['rating'] ?> / 5</p>
                            <p><?= trim((string) $review['comment']) !== '' ? nl2br(e($review['comment'])) : 'No comment provided.' ?></p>
                            <p class="form-note">
                                Submitted <?= e(review_format_datetime($review['created_at'])) ?> &middot;
                                <?= (int) $review['is_visible'] === 1 ? 'Visible' : 'Hidden' ?>
                            </p>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </article>
        </div>
    </section>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
