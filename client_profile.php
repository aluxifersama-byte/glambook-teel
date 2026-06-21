<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_role('client');
require_once __DIR__ . '/includes/client_context.php';

$pdo = get_db_connection();
$clientId = current_user_id();
$successMessage = '';
$errorMessages = [];

function client_profile_snapshot(array $profile): array
{
    return [
        'phone_number' => $profile['phone_number'] ?? '',
        'email' => $profile['email'] ?? '',
        'fname' => $profile['fname'] ?? '',
        'lname' => $profile['lname'] ?? '',
        'allergies_text' => $profile['allergies_text'] ?? '',
        'allergies_consent' => (int) ($profile['allergies_consent'] ?? 0),
    ];
}

function client_profile_load(PDO $pdo, int $clientId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT u.user_id, u.phone_number, u.email,
                cp.fname, cp.lname, cp.allergies_text, cp.allergies_consent
         FROM users u
         INNER JOIN client_profiles cp ON cp.client_id = u.user_id
         WHERE u.user_id = :user_id AND u.role = "client"
         LIMIT 1'
    );
    $stmt->execute(['user_id' => $clientId]);
    $profile = $stmt->fetch();

    return $profile ?: null;
}

function client_profile_value_exists(PDO $pdo, string $field, string $value, int $clientId): bool
{
    if (!in_array($field, ['email', 'phone_number'], true)) {
        return false;
    }

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE {$field} = :value AND user_id <> :user_id");
    $stmt->execute([
        'value' => $value,
        'user_id' => $clientId,
    ]);

    return (int) $stmt->fetchColumn() > 0;
}

function client_profile_write_audit(PDO $pdo, int $clientId, array $oldValue, array $newValue): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO audit_logs (user_id, action_type, entity_type, entity_id, old_value, new_value)
         VALUES (:user_id, :action_type, :entity_type, :entity_id, :old_value, :new_value)'
    );
    $stmt->execute([
        'user_id' => $clientId,
        'action_type' => 'client_profile_update',
        'entity_type' => 'client_profiles',
        'entity_id' => $clientId,
        'old_value' => json_encode($oldValue),
        'new_value' => json_encode($newValue),
    ]);
}

$profile = client_profile_load($pdo, $clientId);

if (!$profile) {
    http_response_code(404);
    $errorMessages[] = 'Profile record could not be loaded.';
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && $profile) {
    $formValues = [
        'fname' => trim((string) ($_POST['fname'] ?? '')),
        'lname' => trim((string) ($_POST['lname'] ?? '')),
        'phone_number' => trim((string) ($_POST['phone_number'] ?? '')),
        'email' => trim((string) ($_POST['email'] ?? '')),
        'allergies_text' => trim((string) ($_POST['allergies_text'] ?? '')),
        'allergies_consent' => isset($_POST['allergies_consent']) ? 1 : 0,
    ];

    if ($formValues['fname'] === '') {
        $errorMessages[] = 'First name is required.';
    }

    if ($formValues['lname'] === '') {
        $errorMessages[] = 'Last name is required.';
    }

    if ($formValues['email'] === '' || !filter_var($formValues['email'], FILTER_VALIDATE_EMAIL)) {
        $errorMessages[] = 'Email must be valid.';
    }

    if ($formValues['phone_number'] === '' || !preg_match('/^09[0-9]{9}$/', $formValues['phone_number'])) {
        $errorMessages[] = 'Phone number must be 11 digits and start with 09.';
    }

    if (!in_array($formValues['allergies_consent'], [0, 1], true)) {
        $errorMessages[] = 'Allergy consent value is invalid.';
    }

    if ($formValues['email'] !== '' && client_profile_value_exists($pdo, 'email', $formValues['email'], $clientId)) {
        $errorMessages[] = 'Email is already used by another account.';
    }

    if ($formValues['phone_number'] !== '' && client_profile_value_exists($pdo, 'phone_number', $formValues['phone_number'], $clientId)) {
        $errorMessages[] = 'Phone number is already used by another account.';
    }

    if (!$errorMessages) {
        try {
            $pdo->beginTransaction();
            $oldValue = client_profile_snapshot($profile);

            $userStmt = $pdo->prepare(
                'UPDATE users
                 SET phone_number = :phone_number,
                     email = :email
                 WHERE user_id = :user_id AND role = "client"'
            );
            $userStmt->execute([
                'phone_number' => $formValues['phone_number'],
                'email' => $formValues['email'],
                'user_id' => $clientId,
            ]);

            $profileStmt = $pdo->prepare(
                'UPDATE client_profiles
                 SET fname = :fname,
                     lname = :lname,
                     allergies_text = :allergies_text,
                     allergies_consent = :allergies_consent
                 WHERE client_id = :client_id'
            );
            $profileStmt->execute([
                'fname' => $formValues['fname'],
                'lname' => $formValues['lname'],
                'allergies_text' => $formValues['allergies_text'],
                'allergies_consent' => $formValues['allergies_consent'],
                'client_id' => $clientId,
            ]);

            $newValue = $formValues;
            client_profile_write_audit($pdo, $clientId, $oldValue, $newValue);
            $pdo->commit();

            $_SESSION['email'] = $formValues['email'];
            $_SESSION['phone_number'] = $formValues['phone_number'];
            $successMessage = 'Profile updated successfully.';
            $profile = client_profile_load($pdo, $clientId);
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            if ($exception->getCode() === '23000') {
                $errorMessages[] = 'Email or phone number is already used by another account.';
            } else {
                $errorMessages[] = 'Profile could not be updated. Please try again.';
            }

            $profile = array_merge($profile, $formValues);
        }
    } else {
        $profile = array_merge($profile, $formValues);
    }
}

$pageTitle = 'Profile | GlamBook';
$bodyClass = 'client-page';
$mainClass = 'client-app-shell';
$showSiteHeader = false;
$showSiteFooter = false;
$activeClientPage = 'profile';

$clientContext = current_client_context();
if ($profile) {
    $clientContext['name'] = trim($profile['fname'] . ' ' . $profile['lname']);
    $clientContext['first_name'] = $profile['fname'];
    $clientContext['last_name'] = $profile['lname'];
    $clientContext['phone_number'] = $profile['phone_number'];
    $clientContext['email'] = $profile['email'];
    $clientContext['allergies_text'] = $profile['allergies_text'] ?? '';
    $clientContext['allergies_consent'] = (int) $profile['allergies_consent'];
    $clientContext['initial'] = strtoupper(substr($clientContext['name'] ?: 'C', 0, 1));
}
$showProfileModal = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && $errorMessages;

require_once __DIR__ . '/includes/header.php';
?>

<div class="client-layout">
    <?php require __DIR__ . '/includes/client_sidebar.php'; ?>

    <section class="client-content">
        <p class="client-kicker">GlamBook Client Experience</p>
        <h1>Profile</h1>
        <p class="client-subtitle">Manage your client details.</p>

        <?php if ($successMessage !== ''): ?>
            <p class="status-message status-success"><?= e($successMessage) ?></p>
        <?php endif; ?>

        <?php foreach ($errorMessages as $message): ?>
            <p class="status-message status-error"><?= e($message) ?></p>
        <?php endforeach; ?>

        <article class="client-card profile-card">
            <div class="profile-summary-grid">
                <div class="profile-avatar" aria-hidden="true"><?= e($clientContext['initial']) ?></div>
                <div>
                    <h2><?= e($clientContext['name']) ?></h2>
                    <p><?= e($clientContext['email']) ?></p>
                    <p><?= e($clientContext['phone_number']) ?></p>
                </div>
            </div>

            <dl class="detail-grid">
                <dt>Allergy Notes</dt>
                <dd><?= trim((string) $clientContext['allergies_text']) !== '' ? e($clientContext['allergies_text']) : 'No allergy notes saved.' ?></dd>
                <dt>Consent</dt>
                <dd><?= (int) $clientContext['allergies_consent'] === 1 ? 'Recorded' : 'Not recorded' ?></dd>
            </dl>

            <div class="profile-summary-actions">
                <button class="client-btn" type="button" data-modal-open="profileEditModal">Edit Profile</button>
            </div>
        </article>

        <div id="profileEditModal" class="modal-backdrop" <?= $showProfileModal ? '' : 'hidden' ?>>
            <article class="client-card modal-card app-modal-card">
                <div class="section-header-row">
                    <h2>Edit Profile</h2>
                    <button class="client-btn outline-btn" type="button" data-modal-close>Close</button>
                </div>

                <form class="client-form" action="<?= e(app_url('client_profile.php')) ?>" method="post">
                <div class="form-grid">
                    <label>
                        <span>First Name</span>
                        <input type="text" name="fname" value="<?= e($clientContext['first_name']) ?>" required>
                    </label>

                    <label>
                        <span>Last Name</span>
                        <input type="text" name="lname" value="<?= e($clientContext['last_name']) ?>" required>
                    </label>

                    <label>
                        <span>Phone Number</span>
                        <input type="tel" name="phone_number" value="<?= e($clientContext['phone_number']) ?>" inputmode="numeric" maxlength="11" pattern="09[0-9]{9}" placeholder="09XXXXXXXXX" required>
                    </label>

                    <label>
                        <span>Email</span>
                        <input type="email" name="email" value="<?= e($clientContext['email']) ?>" required>
                    </label>
                </div>

                <label>
                    <span>Allergy Notes</span>
                    <textarea name="allergies_text" rows="4"><?= e($clientContext['allergies_text']) ?></textarea>
                </label>

                <label class="checkbox-row">
                    <input type="checkbox" name="allergies_consent" value="1" <?= (int) $clientContext['allergies_consent'] === 1 ? 'checked' : '' ?>>
                    <span>I consent storing the provided details for salon service reference.</span>
                </label>

                <button class="client-btn" type="submit">Save Profile</button>
                </form>
            </article>
        </div>
    </section>
</div>

<?php
require_once __DIR__ . '/includes/footer.php';
?>
