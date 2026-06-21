<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/booking_availability.php';
require_once __DIR__ . '/includes/notification_jobs.php';

require_role(['admin', 'receptionist']);
date_default_timezone_set('Asia/Manila');

$pdo = get_db_connection();
$currentRole = current_user_role() === 'admin' ? 'admin' : 'receptionist';
$isAdmin = $currentRole === 'admin';
$pageTitle = ($isAdmin ? 'Admin' : 'Receptionist') . ' Manual Booking | GlamBook';
$bodyClass = $isAdmin ? 'admin-page' : 'receptionist-page';
$mainClass = $isAdmin ? 'admin-app-shell' : 'receptionist-app-shell';
$showSiteHeader = false;
$showSiteFooter = false;
$activeAdminPage = 'appointments';
$activeReceptionistPage = 'booking';

function staff_booking_ids_from_request(string $key): array
{
    $values = $_POST[$key] ?? $_GET[$key] ?? [];
    if (!is_array($values)) {
        $values = explode(',', (string) $values);
    }

    return array_values(array_unique(array_filter(array_map('intval', $values), static function ($id) {
        return $id > 0;
    })));
}

function staff_booking_find_client(PDO $pdo, int $clientId): ?array
{
    $stmt = $pdo->prepare(
        "SELECT cp.client_id, cp.fname, cp.lname, u.email, u.phone_number
         FROM client_profiles cp
         INNER JOIN users u ON u.user_id = cp.client_id
         WHERE cp.client_id = :client_id
           AND u.role = 'client'
           AND u.is_active = 1"
    );
    $stmt->execute([':client_id' => $clientId]);
    $client = $stmt->fetch();

    return $client ?: null;
}

function staff_booking_audit(PDO $pdo, int $appointmentId, array $newValue): void
{
    try {
        $stmt = $pdo->prepare(
            "INSERT INTO audit_logs (user_id, action_type, entity_type, entity_id, old_value, new_value)
             VALUES (:user_id, 'create_appointment_staff', 'appointments', :entity_id, NULL, :new_value)"
        );
        $stmt->execute([
            ':user_id' => current_user_id(),
            ':entity_id' => $appointmentId,
            ':new_value' => json_encode($newValue),
        ]);
    } catch (Throwable $e) {
        // TODO: Keep staff booking working if audit logging is unavailable in a local setup.
    }
}

$successMessage = '';
$errorMessage = '';
$successAppointmentId = 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create_staff_booking') {
    $clientId = (int) ($_POST['client_id'] ?? 0);
    $stylistId = (int) ($_POST['stylist_id'] ?? 0);
    $appointmentDate = trim((string) ($_POST['appointment_date'] ?? ''));
    $startTime = trim((string) ($_POST['start_time'] ?? ''));
    $promoId = (int) ($_POST['promo_id'] ?? 0);
    $serviceIds = staff_booking_ids_from_request('service_ids');

    try {
        $pdo->beginTransaction();

        $client = staff_booking_find_client($pdo, $clientId);
        if (!$client) {
            throw new RuntimeException('Please select an active client.');
        }

        if (empty($serviceIds)) {
            throw new RuntimeException('Please choose at least one service.');
        }

        if (count($serviceIds) > 3) {
            throw new RuntimeException('Please choose up to 3 services only.');
        }

        $serviceData = booking_fetch_active_services($pdo, $serviceIds);
        if (count($serviceData['service_ids']) !== count($serviceIds)) {
            throw new RuntimeException('One or more selected services are no longer active.');
        }

        if ($promoId > 0) {
            $promoStmt = $pdo->prepare("SELECT promo_id FROM promos WHERE promo_id = :promo_id AND is_active = 1");
            $promoStmt->execute([':promo_id' => $promoId]);
            if (!$promoStmt->fetchColumn()) {
                throw new RuntimeException('Please choose an active promo or leave promo blank.');
            }
        }

        $validation = booking_validate_reschedule_slot(
            $pdo,
            0,
            $stylistId,
            $appointmentDate,
            $startTime,
            $serviceData['service_ids'],
            $serviceData['service_minutes'],
            true
        );

        if (empty($validation['success'])) {
            throw new RuntimeException($validation['message'] ?? 'Selected slot is no longer available.');
        }

        $appointmentStmt = $pdo->prepare(
            "INSERT INTO appointments
                (client_id, stylist_id, appointment_date, start_time, end_time, buffer_minutes, status, promo_tag_id, created_by)
             VALUES
                (:client_id, :stylist_id, :appointment_date, :start_time, :end_time, :buffer_minutes, 'Confirmed', :promo_tag_id, :created_by)"
        );
        $appointmentStmt->execute([
            ':client_id' => $clientId,
            ':stylist_id' => $stylistId,
            ':appointment_date' => $appointmentDate,
            ':start_time' => $startTime,
            ':end_time' => $validation['end_time'],
            ':buffer_minutes' => $validation['buffer_minutes'],
            ':promo_tag_id' => $promoId > 0 ? $promoId : null,
            ':created_by' => $currentRole,
        ]);

        $appointmentId = (int) $pdo->lastInsertId();
        $serviceStmt = $pdo->prepare(
            "INSERT INTO appointment_services (appointment_id, service_id, service_duration_minutes)
             VALUES (:appointment_id, :service_id, :service_duration_minutes)"
        );
        foreach ($serviceData['services'] as $service) {
            $serviceStmt->execute([
                ':appointment_id' => $appointmentId,
                ':service_id' => (int) $service['service_id'],
                ':service_duration_minutes' => (int) $service['estimated_duration_minutes'],
            ]);
        }

        staff_booking_audit($pdo, $appointmentId, [
            'client_id' => $clientId,
            'stylist_id' => $stylistId,
            'appointment_date' => $appointmentDate,
            'start_time' => $startTime,
            'end_time' => $validation['end_time'],
            'buffer_minutes' => $validation['buffer_minutes'],
            'service_ids' => $serviceData['service_ids'],
            'promo_tag_id' => $promoId > 0 ? $promoId : null,
            'created_by' => $currentRole,
        ]);
        notification_queue_created($pdo, $appointmentId);

        $pdo->commit();
        $successMessage = 'Appointment created successfully.';
        $successAppointmentId = $appointmentId;
        $_GET = [];
        $_POST = [];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $errorMessage = $e->getMessage();
    }
}

$clientSearch = trim((string) ($_GET['client_search'] ?? ''));
$selectedClientId = (int) ($_GET['client_id'] ?? $_POST['client_id'] ?? 0);
$selectedStylistId = (int) ($_GET['stylist_id'] ?? $_POST['stylist_id'] ?? 0);
$selectedDate = trim((string) ($_GET['appointment_date'] ?? $_POST['appointment_date'] ?? ''));
$selectedServiceIds = staff_booking_ids_from_request('service_ids');
if (count($selectedServiceIds) > 3) {
    $selectedServiceIds = array_slice($selectedServiceIds, 0, 3);
    if ($errorMessage === '') {
        $errorMessage = 'Please choose up to 3 services only.';
    }
}
$selectedClient = $selectedClientId > 0 ? staff_booking_find_client($pdo, $selectedClientId) : null;

$clientResults = [];
if ($clientSearch !== '') {
    $clientWhere = [];
    $clientParams = [];
    add_client_search_filter($clientWhere, $clientParams, $clientSearch, 'cp', 'u', 'manual_client_search');
    $stmt = $pdo->prepare(
        "SELECT cp.client_id, cp.fname, cp.lname, u.email, u.phone_number
         FROM client_profiles cp
         INNER JOIN users u ON u.user_id = cp.client_id
         WHERE u.role = 'client'
           AND u.is_active = 1
           AND {$clientWhere[0]}
         ORDER BY cp.lname, cp.fname
         LIMIT 20"
    );
    $stmt->execute($clientParams);
    $clientResults = $stmt->fetchAll();
}

$servicesStmt = $pdo->prepare(
    "SELECT service_id, service_name, estimated_duration_minutes, reward_points
     FROM services
     WHERE is_active = 1
     ORDER BY service_name"
);
$servicesStmt->execute();
$services = $servicesStmt->fetchAll();

$selectedServiceData = [
    'services' => [],
    'service_ids' => [],
    'service_minutes' => 0,
];
if (!empty($selectedServiceIds)) {
    $selectedServiceData = booking_fetch_active_services($pdo, $selectedServiceIds);
    if (count($selectedServiceData['service_ids']) !== count($selectedServiceIds) && $errorMessage === '') {
        $errorMessage = 'One or more selected services are no longer active.';
    }
}

$bufferMinutes = booking_setting_int($pdo, 'default_buffer_minutes', 0);
$bookingWindowDays = booking_setting_int($pdo, 'booking_window_days', 30);
$todayDate = date('Y-m-d');
$maxBookableDate = date('Y-m-d', strtotime('+' . $bookingWindowDays . ' days'));
$eligibleStylists = [];
if (!empty($selectedServiceData['service_ids'])) {
    $eligibleStylists = booking_get_eligible_stylists($pdo, $selectedServiceData['service_ids']);
}

$promosStmt = $pdo->prepare(
    "SELECT promo_id, promo_name
     FROM promos
     WHERE is_active = 1
     ORDER BY promo_name"
);
$promosStmt->execute();
$promos = $promosStmt->fetchAll();

$selectedServiceNames = array_map(static function ($service) {
    return $service['service_name'];
}, $selectedServiceData['services']);

$bookingStep = 1;
if (!empty($selectedServiceData['service_ids'])) {
    $bookingStep = 2;
}
if ($selectedStylistId > 0 && !empty($selectedServiceData['service_ids'])) {
    $bookingStep = 3;
}

require_once __DIR__ . '/includes/header.php';
?>
<div class="<?= e($isAdmin ? 'admin-layout' : 'receptionist-layout') ?>">
    <?php
    if ($isAdmin) {
        require __DIR__ . '/includes/admin_sidebar.php';
    } else {
        require __DIR__ . '/includes/receptionist_sidebar.php';
    }
    ?>

    <section class="<?= e($isAdmin ? 'admin-content' : 'receptionist-content') ?>">
        <header class="<?= e($isAdmin ? 'admin-topbar' : 'frontdesk-topbar') ?>">
            <div>
                <h1>Manual Booking</h1>
                <p>Create a confirmed appointment for walk-ins, phone bookings, or in-person clients.</p>
            </div>
            <div class="topbar-tools">
                <a class="client-btn outline-btn" href="<?= e(app_url('staff_appointments.php')) ?>">Appointment Management</a>
                <span class="date-pill"><?= e(date('M d, Y')) ?></span>
            </div>
        </header>

        <?php if ($errorMessage !== ''): ?>
            <div class="status-message status-error"><?= e($errorMessage) ?></div>
        <?php endif; ?>

        <section class="client-card appointment-filter-card">
            <div class="section-header-row">
                <div>
                    <h2>Find Client</h2>
                    <p class="form-note">Search an existing client before creating a staff booking.</p>
                </div>
                <?php if ($selectedClient): ?>
                    <a class="client-btn outline-btn" href="<?= e(app_url('staff_manual_booking.php')) ?>">Change Client</a>
                <?php endif; ?>
            </div>

            <?php if ($selectedClient): ?>
                <div class="manual-selected-client">
                    <strong><?= e(trim($selectedClient['fname'] . ' ' . $selectedClient['lname'])) ?></strong>
                    <span><?= e($selectedClient['phone_number']) ?> &middot; <?= e($selectedClient['email']) ?></span>
                </div>
            <?php else: ?>
                <form class="client-form compact-filter-form" method="get">
                    <div class="form-grid">
                        <label>
                            <span>Client search</span>
                            <input type="search" name="client_search" value="<?= e($clientSearch) ?>" placeholder="Name, phone, or email">
                        </label>
                        <label class="checkbox-row">
                            <button class="client-btn" type="submit">Search Client</button>
                        </label>
                    </div>
                </form>

                <div class="client-result-list manual-client-results">
                    <?php if ($clientSearch === ''): ?>
                        <p class="form-note">Enter a name, phone number, or email to find a client.</p>
                    <?php elseif (empty($clientResults)): ?>
                        <p class="form-note">No matching active clients found.</p>
                    <?php else: ?>
                        <?php foreach ($clientResults as $client): ?>
                            <article class="client-result">
                                <div>
                                    <h3><?= e(trim($client['fname'] . ' ' . $client['lname'])) ?></h3>
                                    <p><?= e($client['phone_number']) ?> &middot; <?= e($client['email']) ?></p>
                                </div>
                                <a class="client-btn" href="<?= e(app_url('staff_manual_booking.php?client_id=' . (int) $client['client_id'])) ?>">Select</a>
                            </article>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </section>

        <?php if ($selectedClient): ?>
            <div class="booking-steps">
                <span class="step-pill <?= $bookingStep === 1 ? 'is-active' : '' ?>">1. Services</span>
                <span class="step-pill <?= $bookingStep === 2 ? 'is-active' : (empty($selectedServiceData['service_ids']) ? 'is-disabled' : '') ?>">2. Stylist</span>
                <span class="step-pill <?= $bookingStep === 3 ? 'is-active' : ($selectedStylistId <= 0 ? 'is-disabled' : '') ?>">3. Date and Time</span>
            </div>

            <div class="frontdesk-main-grid booking-flow-grid manual-booking-grid">
                <section class="client-card booking-form-card">
                    <form class="client-form" method="get" id="manualBookingChoices">
                        <input type="hidden" name="client_id" value="<?= (int) $selectedClient['client_id'] ?>">

                        <?php if ($bookingStep === 1): ?>
                            <div class="section-header-row">
                                <div>
                                    <h2>Step 1: Services</h2>
                                    <p class="form-note">Choose up to 3 active services.</p>
                                </div>
                            </div>

                            <?php if (empty($services)): ?>
                                <p class="form-note">No active services are available yet.</p>
                            <?php else: ?>
                                <div class="service-grid manual-service-grid">
                                    <?php foreach ($services as $service): ?>
                                        <?php $isSelected = in_array((int) $service['service_id'], $selectedServiceData['service_ids'], true); ?>
                                        <label class="client-card booking-select-card service-card manual-service-card <?= $isSelected ? 'is-selected' : '' ?>">
                                            <input type="checkbox" name="service_ids[]" value="<?= (int) $service['service_id'] ?>" <?= $isSelected ? 'checked' : '' ?>>
                                            <strong data-service-name="<?= e($service['service_name']) ?>"><?= e($service['service_name']) ?></strong>
                                            <span data-service-minutes="<?= (int) $service['estimated_duration_minutes'] ?>"><?= (int) $service['estimated_duration_minutes'] ?> min</span>
                                            <span data-service-points="<?= (int) $service['reward_points'] ?>"><?= (int) $service['reward_points'] ?> pts after completion</span>
                                            <small class="manual-selected-badge">Selected</small>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                                <div class="appointment-action-buttons">
                                    <button class="client-btn" type="submit" id="manualContinueServices" <?= empty($selectedServiceData['service_ids']) ? 'disabled' : '' ?>>Continue to Stylist</button>
                                </div>
                                <p class="form-note" id="manualServiceLimitNote">Select at least 1 service and up to 3 services.</p>
                            <?php endif; ?>
                        <?php elseif ($bookingStep === 2): ?>
                            <?php foreach ($selectedServiceData['service_ids'] as $serviceId): ?>
                                <input type="hidden" name="service_ids[]" value="<?= (int) $serviceId ?>">
                            <?php endforeach; ?>

                            <div class="section-header-row">
                                <div>
                                    <h2>Step 2: Stylist</h2>
                                    <p class="form-note">Only stylists capable of all selected services are shown.</p>
                                </div>
                                <a class="client-btn outline-btn" href="<?= e(app_url('staff_manual_booking.php?client_id=' . (int) $selectedClient['client_id'])) ?>">Change Services</a>
                            </div>

                            <?php if (empty($eligibleStylists)): ?>
                                <p class="form-note">No active stylist can perform all selected services yet.</p>
                            <?php else: ?>
                                <div class="stylist-booking-grid">
                                    <?php foreach ($eligibleStylists as $stylist): ?>
                                        <?php $stylistChecked = $selectedStylistId === (int) $stylist['stylist_id']; ?>
                                        <label class="client-card booking-select-card stylist-booking-card <?= $stylistChecked ? 'is-selected' : '' ?>">
                                            <input type="radio" name="stylist_id" value="<?= (int) $stylist['stylist_id'] ?>" <?= $stylistChecked ? 'checked' : '' ?>>
                                            <?php if (!empty($stylist['profile_image_path'])): ?>
                                                <img class="stylist-thumb" src="<?= e($stylist['profile_image_path']) ?>" alt="">
                                            <?php else: ?>
                                                <span class="stylist-thumb service-image-placeholder">GB</span>
                                            <?php endif; ?>
                                            <span>
                                                <strong><?= e($stylist['display_name']) ?></strong>
                                                <span><?= e($stylist['level']) ?> Stylist</span>
                                            </span>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        <?php else: ?>
                            <?php foreach ($selectedServiceData['service_ids'] as $serviceId): ?>
                                <input type="hidden" name="service_ids[]" value="<?= (int) $serviceId ?>">
                            <?php endforeach; ?>
                            <input type="hidden" name="stylist_id" value="<?= (int) $selectedStylistId ?>">

                            <div class="section-header-row">
                                <div>
                                    <h2>Step 3: Date and Time</h2>
                                    <p class="form-note">Pick a date and available times will load automatically.</p>
                                </div>
                                <a class="client-btn outline-btn" href="<?= e(app_url('staff_manual_booking.php?client_id=' . (int) $selectedClient['client_id'] . '&' . http_build_query(['service_ids' => $selectedServiceData['service_ids']]))) ?>">Change Stylist</a>
                            </div>

                            <div class="form-grid">
                                <label>
                                    <span>Appointment date</span>
                                    <input type="date" name="appointment_date" id="manualAppointmentDate" min="<?= e($todayDate) ?>" max="<?= e($maxBookableDate) ?>" value="<?= e($selectedDate) ?>">
                                </label>
                            </div>
                            <div class="time-slot-panel">
                                <p class="form-note" id="manualSlotMessage">Choose a date to load available times.</p>
                                <div class="time-slot-list" id="manualSlotList"></div>
                            </div>
                        <?php endif; ?>
                    </form>
                </section>

                <aside class="client-card booking-preview-card">
                    <form class="client-form" method="post" id="manualSaveForm">
                        <input type="hidden" name="action" value="create_staff_booking">
                        <input type="hidden" name="client_id" value="<?= (int) $selectedClient['client_id'] ?>">
                        <input type="hidden" name="stylist_id" id="manualSaveStylist" value="<?= (int) $selectedStylistId ?>">
                        <input type="hidden" name="appointment_date" id="manualSaveDate" value="<?= e($selectedDate) ?>">
                        <input type="hidden" name="start_time" id="manualSaveStartTime" value="">
                        <?php foreach ($selectedServiceData['service_ids'] as $serviceId): ?>
                            <input type="hidden" name="service_ids[]" value="<?= (int) $serviceId ?>">
                        <?php endforeach; ?>

                        <h2>Booking Summary</h2>
                        <div class="preview-list">
                            <section>
                                <strong>Client</strong>
                                <p><?= e(trim($selectedClient['fname'] . ' ' . $selectedClient['lname'])) ?></p>
                                <p><?= e($selectedClient['phone_number']) ?> &middot; <?= e($selectedClient['email']) ?></p>
                            </section>

                            <section>
                                <strong>Services</strong>
                                <?php if (empty($selectedServiceNames)): ?>
                                    <p id="manualSummaryServices">Choose services.</p>
                                <?php else: ?>
                                    <p id="manualSummaryServices"><?= e(implode(', ', $selectedServiceNames)) ?></p>
                                <?php endif; ?>
                            </section>

                            <section>
                                <strong>Duration</strong>
                                <p>Services: <span id="manualSummaryServiceMinutes"><?= (int) $selectedServiceData['service_minutes'] ?></span> min</p>
                                <p>Buffer: <span id="manualSummaryBufferMinutes"><?= (int) $bufferMinutes ?></span> min</p>
                                <p>Total: <span id="manualSummaryTotalMinutes"><?= (int) ($selectedServiceData['service_minutes'] + $bufferMinutes) ?></span> min</p>
                            </section>

                            <section>
                                <strong>Date and Time</strong>
                                <p id="manualSelectedDateTime">Choose an available time.</p>
                            </section>

                            <section>
                                <strong>Promo Tag</strong>
                                <label>
                                    <span class="sr-only">Promo tag</span>
                                    <select name="promo_id">
                                        <option value="0">No promo</option>
                                        <?php foreach ($promos as $promo): ?>
                                            <option value="<?= (int) $promo['promo_id'] ?>"><?= e($promo['promo_name']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </label>
                            </section>
                        </div>

                        <p class="form-note">Staff booking will be auto-confirmed. Reward points are awarded only after completion.</p>
                        <button class="client-btn" type="submit" id="manualConfirmButton" disabled>Confirm Booking</button>
                    </form>
                </aside>
            </div>
        <?php endif; ?>
    </section>
</div>

<?php if ($successMessage !== ''): ?>
    <div class="modal-backdrop" id="manualSuccessModal">
        <section class="client-card modal-card appointment-success-modal">
            <h2><?= e($successMessage) ?></h2>
            <p>Appointment #<?= (int) $successAppointmentId ?> is now Confirmed.</p>
            <div class="appointment-action-buttons">
                <a class="client-btn" href="<?= e(app_url('staff_appointments.php')) ?>">View Appointments</a>
                <a class="client-btn outline-btn" href="<?= e(app_url('staff_manual_booking.php')) ?>">Book Another</a>
            </div>
        </section>
    </div>
<?php endif; ?>

<script>
(function () {
    var slotList = document.getElementById('manualSlotList');
    var slotMessage = document.getElementById('manualSlotMessage');
    var dateInput = document.getElementById('manualAppointmentDate');
    var saveDate = document.getElementById('manualSaveDate');
    var saveStylist = document.getElementById('manualSaveStylist');
    var saveStartTime = document.getElementById('manualSaveStartTime');
    var confirmButton = document.getElementById('manualConfirmButton');
    var selectedDateTime = document.getElementById('manualSelectedDateTime');
    var choicesForm = document.getElementById('manualBookingChoices');
    var continueServicesButton = document.getElementById('manualContinueServices');
    var serviceLimitNote = document.getElementById('manualServiceLimitNote');
    var summaryServices = document.getElementById('manualSummaryServices');
    var summaryServiceMinutes = document.getElementById('manualSummaryServiceMinutes');
    var summaryBufferMinutes = document.getElementById('manualSummaryBufferMinutes');
    var summaryTotalMinutes = document.getElementById('manualSummaryTotalMinutes');

    if (!choicesForm) {
        return;
    }

    function updateServiceSelectionUI(message) {
        var serviceCards = Array.prototype.slice.call(choicesForm.querySelectorAll('.manual-service-card'));
        if (!serviceCards.length) {
            return;
        }

        var checkedServices = Array.prototype.slice.call(choicesForm.querySelectorAll('input[name="service_ids[]"]:checked'));
        var selectedNames = [];
        var serviceMinutes = 0;
        var bufferMinutes = summaryBufferMinutes ? parseInt(summaryBufferMinutes.textContent, 10) || 0 : 0;

        serviceCards.forEach(function (card) {
            var input = card.querySelector('input[name="service_ids[]"]');
            var isSelected = input && input.checked;
            card.classList.toggle('is-selected', isSelected);

            if (isSelected) {
                var name = card.querySelector('[data-service-name]');
                var minutes = card.querySelector('[data-service-minutes]');
                selectedNames.push(name ? name.textContent.trim() : 'Selected service');
                serviceMinutes += minutes ? parseInt(minutes.dataset.serviceMinutes, 10) || 0 : 0;
            }
        });

        if (serviceLimitNote) {
            serviceLimitNote.textContent = message || (checkedServices.length
                ? checkedServices.length + ' service(s) selected. You can choose up to 3.'
                : 'Select at least 1 service and up to 3 services.');
        }

        if (continueServicesButton) {
            continueServicesButton.disabled = checkedServices.length < 1 || checkedServices.length > 3;
        }

        if (summaryServices) {
            summaryServices.textContent = selectedNames.length ? selectedNames.join(', ') : 'Choose services.';
        }

        if (summaryServiceMinutes) {
            summaryServiceMinutes.textContent = String(serviceMinutes);
        }

        if (summaryTotalMinutes) {
            summaryTotalMinutes.textContent = String(serviceMinutes + bufferMinutes);
        }
    }

    updateServiceSelectionUI();

    choicesForm.addEventListener('change', function (event) {
        if (event.target.matches('input[name="service_ids[]"]')) {
            var checkedServices = Array.prototype.slice.call(choicesForm.querySelectorAll('input[name="service_ids[]"]:checked'));
            if (checkedServices.length > 3) {
                event.target.checked = false;
                updateServiceSelectionUI('You can choose up to 3 services only.');
            } else {
                updateServiceSelectionUI();
            }
        }

        if (event.target.matches('input[name="stylist_id"]')) {
            choicesForm.submit();
        }
    });

    if (!slotList || !dateInput) {
        return;
    }

    function selectedServices() {
        var checked = Array.prototype.slice.call(document.querySelectorAll('input[name="service_ids[]"]:checked'));
        var hidden = Array.prototype.slice.call(document.querySelectorAll('input[type="hidden"][name="service_ids[]"]'));
        return checked.concat(hidden).map(function (input) {
            return input.value;
        }).filter(function (value, index, values) {
            return value && values.indexOf(value) === index;
        });
    }

    function selectedStylist() {
        var input = document.querySelector('input[name="stylist_id"]:checked');
        if (input) {
            return input.value;
        }

        var hidden = document.querySelector('input[type="hidden"][name="stylist_id"]');
        return hidden ? hidden.value : '';
    }

    function resetSlotSelection(message) {
        slotList.innerHTML = '';
        slotMessage.textContent = message;
        saveStartTime.value = '';
        confirmButton.disabled = true;
        selectedDateTime.textContent = 'Choose an available time.';
    }

    function loadAvailableSlots() {
        var services = selectedServices();
        var stylist = selectedStylist();
        var appointmentDate = dateInput.value;

        if (!services.length || !stylist || !appointmentDate) {
            resetSlotSelection('Please choose services, stylist, and date first.');
            return;
        }

        resetSlotSelection('Loading available times...');

        var params = new URLSearchParams();
        services.forEach(function (id) {
            params.append('service_ids[]', id);
        });
        params.set('stylist_id', stylist);
        params.set('appointment_date', appointmentDate);

        fetch('<?= e(app_url('staff_get_manual_booking_slots.php')) ?>?' + params.toString(), {
            headers: {'Accept': 'application/json'}
        })
            .then(function (response) {
                return response.text().then(function (text) {
                    try {
                        return JSON.parse(text);
                    } catch (error) {
                        return {
                            success: false,
                            message: text ? text.replace(/<[^>]*>/g, ' ').trim() : 'Available times could not be loaded.',
                            slots: []
                        };
                    }
                });
            })
            .then(function (data) {
                slotList.innerHTML = '';
                slotMessage.textContent = data.message || 'Choose an available time.';

                if (!data.success || !data.slots || !data.slots.length) {
                    return;
                }

                data.slots.forEach(function (slot) {
                    var button = document.createElement('button');
                    button.type = 'button';
                    button.className = 'time-slot-button';
                    button.textContent = slot.label || slot.start_time;
                    button.addEventListener('click', function () {
                        Array.prototype.forEach.call(slotList.querySelectorAll('button'), function (otherButton) {
                            otherButton.classList.remove('is-selected');
                        });
                        button.classList.add('is-selected');
                        saveStartTime.value = slot.start_time;
                        saveDate.value = appointmentDate;
                        saveStylist.value = stylist;
                        confirmButton.disabled = false;
                        selectedDateTime.textContent = appointmentDate + ' at ' + (slot.label || slot.start_time);
                    });
                    slotList.appendChild(button);
                });
            })
            .catch(function () {
                resetSlotSelection('Unable to load slots right now. Please try again.');
            });
    }

    dateInput.addEventListener('change', function () {
        if (saveDate) {
            saveDate.value = dateInput.value;
        }
        loadAvailableSlots();
    });

    if (dateInput.value) {
        loadAvailableSlots();
    }
})();
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
