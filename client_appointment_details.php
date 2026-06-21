<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/client_appointments.php';
require_once __DIR__ . '/includes/booking_availability.php';
require_once __DIR__ . '/includes/notification_jobs.php';
require_once __DIR__ . '/includes/client_reschedule.php';

require_role('client');
date_default_timezone_set('Asia/Manila');

$pdo = get_db_connection();
$appointmentId = (int) ($_GET['id'] ?? 0);
$clientId = current_user_id();
$successMessage = '';
$errorMessages = [];
$selectedAction = $_GET['action'] ?? '';
$selectedAction = in_array($selectedAction, ['cancel', 'reschedule'], true) ? $selectedAction : '';
$restrictedHours = max(0, client_setting_int($pdo, 'client_cancel_reschedule_hours', 48));
$restrictedMessage = client_setting_value(
    $pdo,
    'cancel_reschedule_restricted_message',
    'Since this appointment is less than 48 hours away, this appointment can no longer be cancelled or rescheduled. Please contact us at 09161547585, 11:00 AM–9:00 PM.'
);
$bookingWindowDays = max(1, booking_setting_int($pdo, 'booking_window_days', 30));
$minAppointmentDate = date('Y-m-d');
$maxAppointmentDate = (new DateTimeImmutable('today', new DateTimeZone('Asia/Manila')))
    ->modify('+' . $bookingWindowDays . ' days')
    ->format('Y-m-d');

function client_action_snapshot(array $appointment): array
{
    return [
        'status' => $appointment['status'],
        'appointment_date' => $appointment['appointment_date'],
        'start_time' => $appointment['start_time'],
        'end_time' => $appointment['end_time'],
        'stylist_id' => (int) $appointment['stylist_id'],
        'cancellation_reason' => $appointment['cancellation_reason'],
    ];
}

function client_write_appointment_audit(PDO $pdo, string $actionType, int $appointmentId, ?array $oldValue, ?array $newValue): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO audit_logs (user_id, action_type, entity_type, entity_id, old_value, new_value)
         VALUES (:user_id, :action_type, :entity_type, :entity_id, :old_value, :new_value)'
    );
    $stmt->execute([
        'user_id' => current_user_id(),
        'action_type' => $actionType,
        'entity_type' => 'appointments',
        'entity_id' => $appointmentId,
        'old_value' => $oldValue === null ? null : json_encode($oldValue),
        'new_value' => $newValue === null ? null : json_encode($newValue),
    ]);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $postAction = $_POST['action'] ?? '';
    $postAppointmentId = (int) ($_POST['appointment_id'] ?? 0);

    if ($postAppointmentId !== $appointmentId || $postAppointmentId <= 0) {
        $errorMessages[] = 'Appointment record was not found.';
    } elseif ($postAction === 'cancel_appointment') {
        $reason = trim((string) ($_POST['cancellation_reason'] ?? ''));
        if ($reason === '') {
            $errorMessages[] = 'Cancellation reason is required.';
            $selectedAction = 'cancel';
        }

        if (!$errorMessages) {
            try {
                $pdo->beginTransaction();
                $actionAppointment = client_reschedule_fetch_action_appointment($pdo, $clientId, $postAppointmentId, true);

                if ($actionAppointment === null) {
                    $errorMessages[] = 'Appointment record was not found.';
                    $pdo->rollBack();
                } elseif (!client_can_manage_appointment($actionAppointment, $restrictedHours)) {
                    $errorMessages[] = $restrictedMessage;
                    $pdo->rollBack();
                } else {
                    $oldValue = client_action_snapshot($actionAppointment);
                    $newValue = $oldValue;
                    $newValue['status'] = 'Cancelled';
                    $newValue['cancellation_reason'] = $reason;
                    $newValue['actor_role'] = 'client';

                    $stmt = $pdo->prepare(
                        "UPDATE appointments
                         SET status = 'Cancelled',
                             cancellation_reason = :cancellation_reason
                         WHERE appointment_id = :appointment_id AND client_id = :client_id"
                    );
                    $stmt->execute([
                        'cancellation_reason' => $reason,
                        'appointment_id' => $postAppointmentId,
                        'client_id' => $clientId,
                    ]);

                    client_write_appointment_audit($pdo, 'client_cancel_appointment', $postAppointmentId, $oldValue, $newValue);
                    notification_cancel_scheduled_for_appointment($pdo, $postAppointmentId);
                    notification_queue_cancelled($pdo, $postAppointmentId);
                    $pdo->commit();

                    header('Location: ' . app_url('client_appointment_details.php?id=' . $postAppointmentId . '&success=cancelled'));
                    exit;
                }
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $errorMessages[] = 'Appointment could not be cancelled. Please try again.';
            }
        }
    } elseif ($postAction === 'reschedule_appointment') {
        $selectedServiceIds = client_reschedule_service_ids_from_request();
        $stylistId = (int) ($_POST['stylist_id'] ?? 0);
        $newDate = trim((string) ($_POST['appointment_date'] ?? ''));
        $newStartTime = trim((string) ($_POST['start_time'] ?? ''));
        $selectedAction = 'reschedule';

        try {
            $pdo->beginTransaction();
            $actionAppointment = client_reschedule_fetch_action_appointment($pdo, $clientId, $postAppointmentId, true);

            if ($actionAppointment === null) {
                $errorMessages[] = 'Appointment record was not found.';
                $pdo->rollBack();
            } elseif (!client_can_manage_appointment($actionAppointment, $restrictedHours)) {
                $errorMessages[] = $restrictedMessage;
                $pdo->rollBack();
            } else {
                $serviceData = client_reschedule_fetch_active_services($pdo, $selectedServiceIds);

                if (!$serviceData['success']) {
                    $errorMessages[] = $serviceData['message'];
                    $pdo->rollBack();
                }
            }

            if (!$errorMessages && $pdo->inTransaction()) {
                $validation = booking_validate_reschedule_slot(
                    $pdo,
                    $postAppointmentId,
                    $stylistId,
                    $newDate,
                    $newStartTime,
                    $serviceData['service_ids'],
                    $serviceData['service_minutes']
                );

                if (!$validation['success']) {
                    $errorMessages[] = $validation['message'];
                    $pdo->rollBack();
                } else {
                    $oldValue = client_action_snapshot($actionAppointment);
                    $newValue = [
                        'status' => $actionAppointment['status'],
                        'appointment_date' => $newDate,
                        'start_time' => $validation['start_time'],
                        'end_time' => $validation['end_time'],
                        'stylist_id' => $stylistId,
                        'service_ids' => $serviceData['service_ids'],
                        'cancellation_reason' => $actionAppointment['cancellation_reason'],
                        'actor_role' => 'client',
                    ];

                    $stmt = $pdo->prepare(
                        'UPDATE appointments
                         SET stylist_id = :stylist_id,
                             appointment_date = :appointment_date,
                             start_time = :start_time,
                             end_time = :end_time,
                             buffer_minutes = :buffer_minutes
                         WHERE appointment_id = :appointment_id AND client_id = :client_id'
                    );
                    $stmt->execute([
                        'stylist_id' => $stylistId,
                        'appointment_date' => $newDate,
                        'start_time' => $validation['start_time'],
                        'end_time' => $validation['end_time'],
                        'buffer_minutes' => (int) $validation['buffer_minutes'],
                        'appointment_id' => $postAppointmentId,
                        'client_id' => $clientId,
                    ]);

                    $deleteServicesStmt = $pdo->prepare('DELETE FROM appointment_services WHERE appointment_id = :appointment_id');
                    $deleteServicesStmt->execute(['appointment_id' => $postAppointmentId]);

                    $insertServiceStmt = $pdo->prepare(
                        'INSERT INTO appointment_services (appointment_id, service_id, service_duration_minutes)
                         VALUES (:appointment_id, :service_id, :service_duration_minutes)'
                    );
                    foreach ($serviceData['services'] as $service) {
                        $insertServiceStmt->execute([
                            'appointment_id' => $postAppointmentId,
                            'service_id' => (int) $service['service_id'],
                            'service_duration_minutes' => (int) $service['estimated_duration_minutes'],
                        ]);
                    }

                    client_write_appointment_audit($pdo, 'client_reschedule_appointment', $postAppointmentId, $oldValue, $newValue);
                    notification_cancel_scheduled_for_appointment($pdo, $postAppointmentId);
                    notification_queue_rescheduled($pdo, $postAppointmentId);
                    $pdo->commit();

                    header('Location: ' . app_url('client_appointment_details.php?id=' . $postAppointmentId . '&success=rescheduled'));
                    exit;
                }
            }
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errorMessages[] = 'Appointment could not be rescheduled. Please try again.';
        }
    }
}

$appointment = $appointmentId > 0 ? client_fetch_appointment($pdo, $clientId, $appointmentId) : null;

if (($_GET['success'] ?? '') === 'cancelled') {
    $successMessage = 'Appointment cancelled successfully.';
} elseif (($_GET['success'] ?? '') === 'rescheduled') {
    $successMessage = 'Appointment rescheduled successfully.';
}

if (!$appointment) {
    http_response_code(404);
}

$pageTitle = 'Appointment Details | GlamBook';
$bodyClass = 'client-page';
$mainClass = 'client-app-shell';
$showSiteHeader = false;
$showSiteFooter = false;
$activeClientPage = 'upcoming';

require_once __DIR__ . '/includes/header.php';
?>

<div class="client-layout">
    <?php require __DIR__ . '/includes/client_sidebar.php'; ?>

    <section class="client-content">
        <header class="client-topbar">
            <div>
                <h1>Appointment Details</h1>
                <p>Review your salon visit information.</p>
            </div>
            <a class="client-btn outline-btn" href="<?= e(app_url('client_upcoming.php')) ?>">Back to Appointments</a>
        </header>

        <p class="form-note">You may cancel or reschedule online only if your appointment is more than <?= e((string) $restrictedHours) ?> hours away.</p>

        <?php if ($successMessage !== ''): ?>
            <p class="status-message status-success"><?= e($successMessage) ?></p>
        <?php endif; ?>

        <?php foreach ($errorMessages as $message): ?>
            <p class="status-message status-error"><?= e($message) ?></p>
        <?php endforeach; ?>

        <?php if (!$appointment): ?>
            <article class="client-card">
                <h2>Appointment not found</h2>
                <p>This appointment does not exist or does not belong to your account.</p>
            </article>
        <?php else: ?>
            <?php
            $serviceItems = client_services_list($appointment['service_details']);
            $serviceMinutes = (int) $appointment['total_service_minutes'];
            $totalMinutes = $serviceMinutes + (int) $appointment['buffer_minutes'];
            $canManage = client_can_manage_appointment($appointment, $restrictedHours);
            $currentServiceData = booking_fetch_appointment_services($pdo, (int) $appointment['appointment_id']);
            $currentServiceIds = $currentServiceData['service_ids'];
            $activeServices = client_reschedule_all_active_services($pdo);
            $initialEligibleStylists = $canManage ? booking_get_eligible_stylists($pdo, $currentServiceIds) : [];
            $initialEligibleStylistIds = array_map(static fn (array $stylist): int => (int) $stylist['stylist_id'], $initialEligibleStylists);
            if (!in_array((int) $appointment['stylist_id'], $initialEligibleStylistIds, true) && $currentServiceIds) {
                $initialEligibleStylists = booking_get_eligible_stylists($pdo, $currentServiceIds);
            }
            ?>
            <article class="client-card client-appointment-detail-card">
                <div class="appointment-card-head">
                    <span class="appointment-number">Appointment #<?= e((string) $appointment['appointment_id']) ?></span>
                    <span class="status-chip <?= e(strtolower(str_replace('-', '', $appointment['status']))) ?>"><?= e($appointment['status']) ?></span>
                </div>

                <h2><?= e($appointment['service_names']) ?></h2>
                <p><?= e($appointment['stylist_name']) ?> - <?= e($appointment['stylist_level']) ?></p>

                <dl class="detail-grid appointment-detail-grid">
                    <dt>Services</dt>
                    <dd>
                        <?php if (!$serviceItems): ?>
                            -
                        <?php else: ?>
                            <ul class="compact-list">
                                <?php foreach ($serviceItems as $serviceItem): ?>
                                    <li><?= e($serviceItem) ?></li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </dd>
                    <dt>Date</dt><dd><?= e(client_format_date($appointment['appointment_date'])) ?></dd>
                    <dt>Time</dt><dd><?= e(client_format_time($appointment['start_time']) . ' - ' . client_format_time($appointment['end_time'])) ?></dd>
                    <dt>Estimated Service Duration</dt><dd><?= e((string) $serviceMinutes) ?> min</dd>
                    <dt>Buffer</dt><dd><?= e((string) $appointment['buffer_minutes']) ?> min</dd>
                    <dt>Total Estimated Duration</dt><dd><?= e((string) $totalMinutes) ?> min</dd>
                    <dt>Promo Tag</dt><dd><?= e($appointment['promo_name'] ?: '-') ?></dd>
                    <?php if ($appointment['status'] === 'Cancelled'): ?>
                        <dt>Cancellation Reason</dt><dd><?= e($appointment['cancellation_reason'] ?: '-') ?></dd>
                    <?php endif; ?>
                </dl>

                <div class="appointment-card-actions">
                    <?php if ($canManage): ?>
                        <a class="client-btn outline-btn" href="<?= e(app_url('client_appointment_details.php?id=' . $appointment['appointment_id'] . '&action=cancel')) ?>">Cancel</a>
                        <a class="client-btn outline-btn" href="<?= e(app_url('client_appointment_details.php?id=' . $appointment['appointment_id'] . '&action=reschedule')) ?>">Reschedule</a>
                    <?php elseif ($appointment['status'] === 'Confirmed'): ?>
                        <p class="form-note"><?= e($restrictedMessage) ?></p>
                    <?php endif; ?>
                </div>
            </article>

            <?php if ($canManage && $selectedAction === 'cancel'): ?>
                <div class="modal-backdrop">
                <article class="client-card modal-card app-modal-card appointment-action-card danger-zone">
                    <div class="section-header-row">
                        <h2>Cancel Appointment</h2>
                        <a class="client-btn outline-btn" href="<?= e(app_url('client_appointment_details.php?id=' . $appointment['appointment_id'])) ?>">Close</a>
                    </div>
                    <p class="form-note">Please tell us why you need to cancel this appointment.</p>
                    <form class="client-form" method="post" action="<?= e(app_url('client_appointment_details.php?id=' . $appointment['appointment_id'] . '&action=cancel')) ?>">
                        <input type="hidden" name="action" value="cancel_appointment">
                        <input type="hidden" name="appointment_id" value="<?= (int) $appointment['appointment_id'] ?>">
                        <label>
                            <span>Cancellation Reason</span>
                            <textarea name="cancellation_reason" rows="4" required><?= e($_POST['cancellation_reason'] ?? '') ?></textarea>
                        </label>
                        <div class="appointment-card-actions">
                            <button class="client-btn danger-soft-btn" type="submit">Confirm Cancellation</button>
                            <a class="client-btn outline-btn" href="<?= e(app_url('client_appointment_details.php?id=' . $appointment['appointment_id'])) ?>">Keep Appointment</a>
                        </div>
                    </form>
                </article>
                </div>
            <?php elseif ($canManage && $selectedAction === 'reschedule'): ?>
                <div class="modal-backdrop">
                <article class="client-card modal-card app-modal-card appointment-action-card reschedule-card">
                    <div class="section-header-row">
                        <h2>Reschedule Appointment</h2>
                        <a class="client-btn outline-btn" href="<?= e(app_url('client_appointment_details.php?id=' . $appointment['appointment_id'])) ?>">Close</a>
                    </div>
                    <p class="form-note">Change your selected services, stylist, date, and time. Availability will refresh automatically.</p>

                    <section class="reschedule-current-summary">
                        <strong>Current Appointment</strong>
                        <p><?= e($appointment['service_names']) ?> with <?= e($appointment['stylist_name']) ?> on <?= e(client_format_date($appointment['appointment_date'])) ?>, <?= e(client_format_time($appointment['start_time'])) ?> - <?= e(client_format_time($appointment['end_time'])) ?></p>
                    </section>

                    <form
                        id="clientRescheduleForm"
                        class="client-form"
                        method="post"
                        action="<?= e(app_url('client_appointment_details.php?id=' . $appointment['appointment_id'] . '&action=reschedule')) ?>"
                        data-stylists-url="<?= e(app_url('client_reschedule_get_stylists.php')) ?>"
                        data-times-url="<?= e(app_url('client_reschedule_get_available_times.php')) ?>"
                        data-appointment-id="<?= e((string) $appointment['appointment_id']) ?>"
                    >
                        <input type="hidden" name="action" value="reschedule_appointment">
                        <input type="hidden" name="appointment_id" value="<?= (int) $appointment['appointment_id'] ?>">
                        <input id="rescheduleStartTime" type="hidden" name="start_time" value="">

                        <section>
                            <h3>Services</h3>
                            <div id="rescheduleServiceNote" class="service-selection-note">
                                <span>You can select up to 3 services.</span>
                                <strong id="rescheduleServiceCount"><?= e((string) count($currentServiceIds)) ?>/3 selected</strong>
                            </div>
                            <div class="service-grid reschedule-service-grid">
                                <?php foreach ($activeServices as $service): ?>
                                    <?php
                                    $serviceId = (int) $service['service_id'];
                                    $isSelected = in_array($serviceId, $currentServiceIds, true);
                                    ?>
                                    <label class="client-card service-card booking-select-card <?= $isSelected ? 'is-selected' : '' ?>">
                                        <input class="reschedule-service-input" type="checkbox" name="service_ids[]" value="<?= e((string) $serviceId) ?>" data-service-name="<?= e($service['service_name']) ?>" data-service-minutes="<?= e((string) $service['estimated_duration_minutes']) ?>" <?= $isSelected ? 'checked' : '' ?>>
                                        <strong><?= e($service['service_name']) ?></strong>
                                        <span class="service-meta"><?= e((string) $service['estimated_duration_minutes']) ?> minutes</span>
                                        <span class="service-meta"><?= e((string) $service['reward_points']) ?> pts after completion</span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </section>

                        <div class="form-grid">
                            <label>
                                <span>Stylist</span>
                                <select id="rescheduleStylist" name="stylist_id" required>
                                    <option value="">Choose a stylist</option>
                                    <?php foreach ($initialEligibleStylists as $stylist): ?>
                                        <option value="<?= e((string) $stylist['stylist_id']) ?>" <?= (int) $appointment['stylist_id'] === (int) $stylist['stylist_id'] ? 'selected' : '' ?>>
                                            <?= e($stylist['display_name'] . ' - ' . $stylist['level']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </label>

                            <label>
                                <span>New Date</span>
                                <input id="rescheduleDate" type="date" name="appointment_date" min="<?= e($minAppointmentDate) ?>" max="<?= e($maxAppointmentDate) ?>" value="<?= e($appointment['appointment_date']) ?>" required>
                            </label>
                        </div>

                        <section class="time-slot-panel">
                            <div class="section-header-row">
                                <h3>Available Time</h3>
                                <span id="rescheduleDurationNote" class="form-note">Select service and stylist to view available times.</span>
                            </div>
                            <p id="rescheduleSlotStatus" class="form-note">Select service and stylist to view available times.</p>
                            <div id="rescheduleTimeSlots" class="time-slot-list"></div>
                        </section>

                        <section id="rescheduleSummary" class="booking-confirm-summary" hidden>
                            <div class="preview-list">
                                <section>
                                    <strong>Selected Services</strong>
                                    <p id="summaryServices">-</p>
                                </section>
                                <section>
                                    <strong>Selected Stylist</strong>
                                    <p id="summaryStylist">-</p>
                                </section>
                                <section>
                                    <strong>New Date and Time</strong>
                                    <p id="summaryDateTime">-</p>
                                </section>
                                <section>
                                    <strong>Estimated Duration</strong>
                                    <p id="summaryDuration">-</p>
                                </section>
                            </div>
                        </section>

                        <div class="appointment-card-actions">
                            <button id="confirmRescheduleButton" class="client-btn" type="submit" disabled>Confirm Reschedule</button>
                            <a class="client-btn outline-btn" href="<?= e(app_url('client_appointment_details.php?id=' . $appointment['appointment_id'])) ?>">Cancel</a>
                        </div>
                    </form>
                </article>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </section>
</div>

<script>
document.querySelectorAll('.booking-select-card input[type="checkbox"]').forEach(function (checkbox) {
    checkbox.addEventListener('change', function () {
        checkbox.closest('.booking-select-card').classList.toggle('is-selected', checkbox.checked);
    });
});

const clientRescheduleForm = document.getElementById('clientRescheduleForm');
if (clientRescheduleForm) {
    const serviceInputs = Array.from(document.querySelectorAll('.reschedule-service-input'));
    const stylistSelect = document.getElementById('rescheduleStylist');
    const dateInput = document.getElementById('rescheduleDate');
    const startTimeInput = document.getElementById('rescheduleStartTime');
    const slotStatus = document.getElementById('rescheduleSlotStatus');
    const slotList = document.getElementById('rescheduleTimeSlots');
    const durationNote = document.getElementById('rescheduleDurationNote');
    const confirmButton = document.getElementById('confirmRescheduleButton');
    const summary = document.getElementById('rescheduleSummary');
    const summaryServices = document.getElementById('summaryServices');
    const summaryStylist = document.getElementById('summaryStylist');
    const summaryDateTime = document.getElementById('summaryDateTime');
    const summaryDuration = document.getElementById('summaryDuration');
    const serviceNote = document.getElementById('rescheduleServiceNote');
    const serviceCount = document.getElementById('rescheduleServiceCount');

    function selectedServices() {
        return serviceInputs.filter(function (input) {
            return input.checked;
        });
    }

    function selectedServiceIds() {
        return selectedServices().map(function (input) {
            return input.value;
        });
    }

    function selectedServiceNames() {
        return selectedServices().map(function (input) {
            return input.dataset.serviceName;
        });
    }

    function selectedServiceMinutes() {
        return selectedServices().reduce(function (total, input) {
            return total + Number(input.dataset.serviceMinutes || 0);
        }, 0);
    }

    function resetSlots(message) {
        slotStatus.textContent = message;
        slotList.innerHTML = '';
        startTimeInput.value = '';
        confirmButton.disabled = true;
        summary.hidden = true;
    }

    function updateServiceLimitNote(message) {
        const selectedCount = selectedServiceIds().length;

        serviceInputs.forEach(function (input) {
            input.closest('.booking-select-card').classList.toggle('is-selected', input.checked);
        });

        if (serviceCount) {
            serviceCount.textContent = selectedCount + '/3 selected';
        }

        if (serviceNote) {
            serviceNote.classList.toggle('is-warning', Boolean(message));
            serviceNote.querySelector('span').textContent = message || 'You can select up to 3 services.';
        }
    }

    function requestParams() {
        const params = new URLSearchParams();
        params.set('appointment_id', clientRescheduleForm.dataset.appointmentId);
        selectedServiceIds().forEach(function (serviceId) {
            params.append('service_ids[]', serviceId);
        });
        return params;
    }

    function loadStylists() {
        const serviceIds = selectedServiceIds();
        const currentStylistId = stylistSelect.value;

        if (serviceIds.length === 0) {
            stylistSelect.innerHTML = '<option value="">Choose a stylist</option>';
            resetSlots('Select service and stylist to view available times.');
            return;
        }

        resetSlots('Checking eligible stylists...');
        const params = requestParams();

        fetch(clientRescheduleForm.dataset.stylistsUrl + '?' + params.toString(), {
            headers: { 'Accept': 'application/json' }
        })
            .then(function (response) {
                return response.json();
            })
            .then(function (data) {
                stylistSelect.innerHTML = '<option value="">Choose a stylist</option>';

                if (!data.success || !data.stylists || data.stylists.length === 0) {
                    resetSlots(data.message || 'No stylist can perform all selected services.');
                    return;
                }

                data.stylists.forEach(function (stylist) {
                    const option = document.createElement('option');
                    option.value = stylist.stylist_id;
                    option.textContent = stylist.display_name + ' - ' + stylist.level;
                    if (String(stylist.stylist_id) === String(currentStylistId)) {
                        option.selected = true;
                    }
                    stylistSelect.appendChild(option);
                });

                loadTimes();
            })
            .catch(function () {
                stylistSelect.innerHTML = '<option value="">Choose a stylist</option>';
                resetSlots('Eligible stylists could not be loaded.');
            });
    }

    function loadTimes() {
        if (selectedServiceIds().length === 0 || !stylistSelect.value || !dateInput.value) {
            resetSlots('Select service and stylist to view available times.');
            return;
        }

        resetSlots('Checking available times...');
        const params = requestParams();
        params.set('stylist_id', stylistSelect.value);
        params.set('appointment_date', dateInput.value);

        fetch(clientRescheduleForm.dataset.timesUrl + '?' + params.toString(), {
            headers: { 'Accept': 'application/json' }
        })
            .then(function (response) {
                return response.json();
            })
            .then(function (data) {
                durationNote.textContent = data.total_duration_minutes
                    ? 'Total duration: ' + data.total_duration_minutes + ' min including ' + data.buffer_minutes + ' min buffer.'
                    : 'Select service and stylist to view available times.';

                if (!data.success || !data.slots || data.slots.length === 0) {
                    resetSlots(data.message || 'No available times for this date. Please choose another date.');
                    return;
                }

                slotStatus.textContent = data.message || 'Available times loaded.';
                slotList.innerHTML = '';

                data.slots.forEach(function (slot) {
                    const button = document.createElement('button');
                    button.type = 'button';
                    button.textContent = slot.display_label;
                    button.dataset.startTime = slot.start_time;
                    button.dataset.label = slot.display_label;
                    button.addEventListener('click', function () {
                        document.querySelectorAll('#rescheduleTimeSlots button').forEach(function (slotButton) {
                            slotButton.classList.remove('is-selected');
                        });
                        button.classList.add('is-selected');
                        startTimeInput.value = slot.start_time;
                        confirmButton.disabled = false;
                        summary.hidden = false;
                        summaryServices.textContent = selectedServiceNames().join(', ');
                        summaryStylist.textContent = stylistSelect.options[stylistSelect.selectedIndex].textContent;
                        summaryDateTime.textContent = dateInput.value + ' at ' + slot.display_label;
                        summaryDuration.textContent = 'Services: ' + selectedServiceMinutes() + ' min, buffer: ' + data.buffer_minutes + ' min, total: ' + data.total_duration_minutes + ' min';
                    });
                    slotList.appendChild(button);
                });
            })
            .catch(function () {
                resetSlots('Available times could not be loaded. Please try another date.');
            });
    }

    serviceInputs.forEach(function (input) {
        input.addEventListener('change', function () {
            if (selectedServiceIds().length > 3) {
                input.checked = false;
                updateServiceLimitNote('You can select up to 3 services only.');
                return;
            }

            updateServiceLimitNote();
            loadStylists();
        });
    });
    stylistSelect.addEventListener('change', loadTimes);
    dateInput.addEventListener('change', loadTimes);

    loadTimes();
    updateServiceLimitNote();
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
