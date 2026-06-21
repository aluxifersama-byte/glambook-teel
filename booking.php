<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

date_default_timezone_set('Asia/Manila');
require_role('client');

function load_active_services(PDO $pdo): array
{
    $stmt = $pdo->prepare(
        'SELECT service_id, service_name, service_image_path, estimated_duration_minutes, reward_points
         FROM services
         WHERE is_active = 1
         ORDER BY service_name'
    );
    $stmt->execute();

    return $stmt->fetchAll();
}

function load_default_buffer_minutes(PDO $pdo): int
{
    $stmt = $pdo->prepare(
        'SELECT setting_value
         FROM system_settings
         WHERE setting_key = :setting_key
         LIMIT 1'
    );
    $stmt->execute(['setting_key' => 'default_buffer_minutes']);
    $value = $stmt->fetchColumn();

    return max(0, (int) ($value === false ? 10 : $value));
}

function load_booking_rule_int(PDO $pdo, string $settingKey, int $fallback, int $minimum = 0): int
{
    $stmt = $pdo->prepare(
        'SELECT setting_value
         FROM system_settings
         WHERE setting_key = :setting_key
         LIMIT 1'
    );
    $stmt->execute(['setting_key' => $settingKey]);
    $value = $stmt->fetchColumn();

    return max($minimum, (int) ($value === false ? $fallback : $value));
}

function load_booking_setting_text(PDO $pdo, string $settingKey, string $fallback): string
{
    $stmt = $pdo->prepare(
        'SELECT setting_value
         FROM system_settings
         WHERE setting_key = :setting_key
         LIMIT 1'
    );
    $stmt->execute(['setting_key' => $settingKey]);
    $value = $stmt->fetchColumn();
    $value = trim((string) ($value === false ? '' : $value));

    return $value === '' ? $fallback : $value;
}

function service_image_src(?string $imagePath): string
{
    $path = trim($imagePath ?? '');

    if ($path !== '' && is_file(__DIR__ . '/' . $path)) {
        return app_url($path);
    }

    return app_url('assets/uploads/services/service-placeholder.svg');
}

function load_eligible_stylists(PDO $pdo, array $serviceIds): array
{
    if (!$serviceIds) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($serviceIds), '?'));
    $params = $serviceIds;
    $params[] = count($serviceIds);

    $stmt = $pdo->prepare(
        "SELECT sp.stylist_id, sp.display_name, sp.level, sp.profile_image_path, u.email
         FROM stylist_profiles sp
         INNER JOIN users u ON u.user_id = sp.stylist_id
         INNER JOIN stylist_service_capabilities ssc ON ssc.stylist_id = sp.stylist_id
         INNER JOIN services s ON s.service_id = ssc.service_id
         WHERE sp.is_active = 1
           AND u.is_active = 1
           AND u.role = 'stylist'
           AND s.is_active = 1
           AND ssc.service_id IN ({$placeholders})
         GROUP BY sp.stylist_id, sp.display_name, sp.level, sp.profile_image_path, u.email
         HAVING COUNT(DISTINCT ssc.service_id) = ?
         ORDER BY sp.display_name"
    );
    $stmt->execute($params);

    return $stmt->fetchAll();
}

function stylist_image_src(?string $imagePath): string
{
    $path = trim($imagePath ?? '');

    if ($path !== '' && is_file(__DIR__ . '/' . $path)) {
        return app_url($path);
    }

    return app_url('assets/uploads/stylists/stylist-placeholder.svg');
}

$pdo = get_db_connection();
$services = load_active_services($pdo);
$bufferMinutes = load_default_buffer_minutes($pdo);
$bookingWindowDays = load_booking_rule_int($pdo, 'booking_window_days', 30, 1);
$autoNoShowEnabled = load_booking_rule_int($pdo, 'auto_no_show_enabled', 1, 0) === 1;
$autoNoShowGraceMinutes = load_booking_rule_int($pdo, 'auto_no_show_grace_minutes', 15, 1);
$clientCancelRescheduleHours = load_booking_rule_int($pdo, 'client_cancel_reschedule_hours', 48, 0);
$lateArrivalDisclaimer = load_booking_setting_text(
    $pdo,
    'late_arrival_disclaimer',
    'Late arrivals may result in walk-ins being accommodated first. You may be served once your preferred stylist becomes available or by another available stylist at staff discretion.'
);
$cancelRestrictedMessage = load_booking_setting_text(
    $pdo,
    'cancel_reschedule_restricted_message',
    'Since this appointment is less than 48 hours away, this appointment can no longer be cancelled or rescheduled. Please contact us at 09161547585, 11:00 AM–9:00 PM.'
);
$minAppointmentDate = date('Y-m-d');
$maxAppointmentDate = (new DateTimeImmutable('today', new DateTimeZone('Asia/Manila')))
    ->modify('+' . $bookingWindowDays . ' days')
    ->format('Y-m-d');
$serviceMap = [];

foreach ($services as $service) {
    $serviceMap[(int) $service['service_id']] = $service;
}

$selectedServiceIds = $_GET['services'] ?? [];
$selectedServiceIds = is_array($selectedServiceIds) ? $selectedServiceIds : [$selectedServiceIds];
$selectedServiceIds = array_values(array_unique(array_filter(array_map('intval', $selectedServiceIds))));
$selectedServiceIds = array_values(array_filter(
    $selectedServiceIds,
    fn (int $serviceId): bool => isset($serviceMap[$serviceId])
));
$selectedServiceIds = array_slice($selectedServiceIds, 0, 3);

$selectedStylistId = (int) ($_GET['stylist_id'] ?? 0);
$selectedServices = [];
$totalServiceMinutes = 0;
$totalRewardPoints = 0;

foreach ($selectedServiceIds as $serviceId) {
    $selectedServices[] = $serviceMap[$serviceId];
    $totalServiceMinutes += (int) $serviceMap[$serviceId]['estimated_duration_minutes'];
    $totalRewardPoints += (int) $serviceMap[$serviceId]['reward_points'];
}

$totalAppointmentMinutes = $selectedServiceIds ? $totalServiceMinutes + $bufferMinutes : 0;
$eligibleStylists = load_eligible_stylists($pdo, $selectedServiceIds);
$eligibleStylistIds = array_map(fn (array $stylist): int => (int) $stylist['stylist_id'], $eligibleStylists);

if (!in_array($selectedStylistId, $eligibleStylistIds, true)) {
    $selectedStylistId = 0;
}

$selectedStylist = null;
foreach ($eligibleStylists as $stylist) {
    if ((int) $stylist['stylist_id'] === $selectedStylistId) {
        $selectedStylist = $stylist;
        break;
    }
}

$activeStep = 1;
if ($selectedServiceIds) {
    $activeStep = 2;
}
if ($selectedServiceIds && $selectedStylistId > 0) {
    $activeStep = 3;
}

$pageTitle = 'Book Appointment | GlamBook';
$bodyClass = 'client-page';
$mainClass = 'client-app-shell';
$showSiteHeader = false;
$showSiteFooter = false;
$activeClientPage = 'booking';

require_once __DIR__ . '/includes/header.php';
?>

<div class="client-layout">
    <?php require __DIR__ . '/includes/client_sidebar.php'; ?>

    <section class="client-content">
        <p class="client-kicker">Book Appointment</p>
        <h1>Choose your salon visit</h1>
        <p class="client-subtitle">Select one or more services, choose one qualified stylist, then pick a date and time.</p>

        <div class="booking-steps">
            <a class="step-pill <?= $activeStep === 1 ? 'is-active' : '' ?>" href="<?= e(app_url('booking.php')) ?>">1. Services</a>
            <a class="step-pill <?= $activeStep === 2 ? 'is-active' : '' ?> <?= !$selectedServiceIds ? 'is-disabled' : '' ?>" href="<?= $selectedServiceIds ? e(app_url('booking.php?' . http_build_query(['services' => $selectedServiceIds]))) : '#' ?>">2. Stylist</a>
            <a class="step-pill <?= $activeStep === 3 ? 'is-active' : '' ?> <?= $selectedStylistId === 0 ? 'is-disabled' : '' ?>" href="<?= $selectedStylistId > 0 ? e(app_url('booking.php?' . http_build_query(['services' => $selectedServiceIds, 'stylist_id' => $selectedStylistId]))) : '#' ?>">3. Date and Time</a>
        </div>

        <div class="client-dashboard-grid booking-flow-grid">
            <article class="client-card booking-form-card">
                <?php if ($activeStep === 1): ?>
                    <div class="section-header-row">
                        <h2>Services</h2>
                    </div>

                    <?php if (!$services): ?>
                        <p>No active services are available yet. Please check back later.</p>
                    <?php else: ?>
                        <form id="serviceSelectionForm" class="client-form" method="get" action="<?= e(app_url('booking.php')) ?>">
                            <div id="serviceSelectionNote" class="service-selection-note">
                                <span>You can select up to 3 services.</span>
                                <strong id="serviceSelectionCount"><?= e((string) count($selectedServiceIds)) ?>/3 selected</strong>
                            </div>
                            <div class="service-grid">
                                <?php foreach ($services as $service): ?>
                                    <?php
                                        $serviceId = (int) $service['service_id'];
                                        $isSelected = in_array($serviceId, $selectedServiceIds, true);
                                    ?>
                                    <label class="client-card service-card booking-select-card <?= $isSelected ? 'is-selected' : '' ?>">
                                        <input type="checkbox" name="services[]" value="<?= e((string) $serviceId) ?>" <?= $isSelected ? 'checked' : '' ?>>
                                        <img class="service-card-image" src="<?= e(service_image_src($service['service_image_path'] ?? null)) ?>" alt="<?= e($service['service_name']) ?>">
                                        <strong><?= e($service['service_name']) ?></strong>
                                        <span class="service-meta"><?= e((string) $service['estimated_duration_minutes']) ?> minutes</span>
                                        <span class="service-meta"><?= e((string) $service['reward_points']) ?> pts after completion</span>
                                    </label>
                                <?php endforeach; ?>
                            </div>

                            <button id="continueServicesButton" class="client-btn" type="submit" <?= !$selectedServiceIds ? 'disabled' : '' ?>>Continue to Stylist</button>
                        </form>
                    <?php endif; ?>
                <?php elseif ($activeStep === 2): ?>
                    <div class="section-header-row">
                        <h2>Choose Stylist</h2>
                        <a class="client-btn outline-btn" href="<?= e(app_url('booking.php?' . http_build_query(['services' => $selectedServiceIds]))) ?>">Change Services</a>
                    </div>

                    <?php if (!$eligibleStylists): ?>
                        <p>No active stylist can perform all selected services yet. Please try a different service combination.</p>
                    <?php else: ?>
                        <div class="stylist-booking-grid">
                            <?php foreach ($eligibleStylists as $stylist): ?>
                                <?php
                                    $query = http_build_query([
                                        'services' => $selectedServiceIds,
                                        'stylist_id' => (int) $stylist['stylist_id'],
                                    ]);
                                ?>
                                <a class="client-card stylist-booking-card" href="<?= e(app_url('booking.php?' . $query)) ?>">
                                    <img class="stylist-thumb" src="<?= e(stylist_image_src($stylist['profile_image_path'])) ?>" alt="<?= e($stylist['display_name']) ?>">
                                    <div>
                                        <strong><?= e($stylist['display_name']) ?></strong>
                                        <span><?= stripos($stylist['display_name'], $stylist['level']) === false ? e($stylist['level'] . ' Stylist') : 'Qualified Stylist' ?></span>
                                    </div>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                <?php else: ?>
                    <div class="section-header-row">
                        <h2>Date and Time</h2>
                        <a class="client-btn outline-btn" href="<?= e(app_url('booking.php?' . http_build_query(['services' => $selectedServiceIds]))) ?>">Change Stylist</a>
                    </div>

                    <form
                        id="dateTimeShell"
                        class="client-form"
                        action="<?= e(app_url('booking.php')) ?>"
                        method="get"
                        data-slots-url="<?= e(app_url('client_get_available_slots.php')) ?>"
                        data-save-url="<?= e(app_url('client_save_appointment.php')) ?>"
                        data-stylist-id="<?= e((string) $selectedStylistId) ?>"
                        data-service-ids="<?= e(json_encode($selectedServiceIds)) ?>"
                        data-service-names="<?= e(json_encode(array_map(fn (array $service): string => $service['service_name'], $selectedServices))) ?>"
                        data-stylist-name="<?= e($selectedStylist['display_name'] ?? '') ?>"
                        data-total-service-minutes="<?= e((string) $totalServiceMinutes) ?>"
                        data-buffer-minutes="<?= e((string) $bufferMinutes) ?>"
                        data-total-appointment-minutes="<?= e((string) $totalAppointmentMinutes) ?>"
                    >
                        <?php foreach ($selectedServiceIds as $serviceId): ?>
                            <input type="hidden" name="services[]" value="<?= e((string) $serviceId) ?>">
                        <?php endforeach; ?>
                        <input type="hidden" name="stylist_id" value="<?= e((string) $selectedStylistId) ?>">

                        <div class="form-grid">
                            <label>
                                <span>Preferred Date</span>
                                <input id="appointmentDate" type="date" name="appointment_date" min="<?= e($minAppointmentDate) ?>" max="<?= e($maxAppointmentDate) ?>" value="<?= e($_GET['appointment_date'] ?? '') ?>">
                            </label>
                        </div>

                        <section class="time-slot-panel">
                            <div class="section-header-row">
                                <h2>Available Time</h2>
                                <span id="slotDurationNote" class="form-note">Choose a date to load slots.</span>
                            </div>
                            <p id="slotStatus" class="form-note">Available slots will appear here after choosing a valid date.</p>
                            <div id="timeSlotList" class="time-slot-list"></div>
                            <input id="selectedStartTime" type="hidden" name="start_time">
                        </section>

                        <p class="form-note">Choose an available slot, then review the final confirmation popup before booking.</p>

                        <div id="bookingConfirmModal" class="modal-backdrop" hidden>
                            <article class="client-card modal-card booking-confirm-modal">
                                <div class="section-header-row">
                                    <h2>Confirm Booking</h2>
                                    <button id="closeBookingConfirmModal" class="client-btn outline-btn" type="button">Close</button>
                                </div>

                                <section id="bookingConfirmSummary" class="booking-confirm-summary" hidden>
                                    <div class="preview-list">
                                        <section>
                                            <strong>Services</strong>
                                            <p id="confirmServices">-</p>
                                        </section>
                                        <section>
                                            <strong>Stylist</strong>
                                            <p id="confirmStylist">-</p>
                                        </section>
                                        <section>
                                            <strong>Date and Time</strong>
                                            <p id="confirmDateTime">-</p>
                                        </section>
                                        <section>
                                            <strong>Duration</strong>
                                            <p id="confirmDuration">-</p>
                                        </section>
                                    </div>
                                    <div class="booking-policy-list">
                                        <section>
                                            <strong>Late Arrival Policy</strong>
                                            <p><?= e($lateArrivalDisclaimer) ?></p>
                                        </section>
                                        <section>
                                            <strong>Automatic No-Show Policy</strong>
                                            <p>
                                                <?php if ($autoNoShowEnabled): ?>
                                                    Please arrive on time for your appointment. If you are not checked in within <?= e((string) $autoNoShowGraceMinutes) ?> minutes after your scheduled start time, your appointment may be automatically marked as No-Show.
                                                <?php else: ?>
                                                    Please arrive on time for your appointment. Late arrivals may still be reviewed by the salon staff and may be marked as No-Show when applicable.
                                                <?php endif; ?>
                                            </p>
                                        </section>
                                        <section>
                                            <strong>Reward Impact Warning</strong>
                                            <p>No-show appointments may affect your reward eligibility. Repeated no-shows may cause your reward points to reset based on salon policy.</p>
                                        </section>
                                        <section>
                                            <strong>Cancellation/Reschedule Policy</strong>
                                            <p>You may cancel or reschedule online only if your appointment is more than <?= e((string) $clientCancelRescheduleHours) ?> hours away. For appointments within that period, please contact the salon for assistance.</p>
                                            <p class="form-note"><?= e($cancelRestrictedMessage) ?></p>
                                        </section>
                                    </div>
                                    <label class="policy-confirm-row">
                                        <input id="policyConfirmCheckbox" type="checkbox">
                                        <span>I understand the salon's late arrival, no-show, cancellation, and reward policies.</span>
                                    </label>
                                    <p id="bookingSaveMessage" class="form-note">Please review before confirming. Reward points are awarded only after completion.</p>
                                    <button id="reviewAppointmentButton" class="client-btn" type="button" disabled>Confirm Booking</button>
                                </section>
                            </article>
                        </div>
                    </form>
                <?php endif; ?>
            </article>

            <aside class="client-card booking-preview-card">
                <h2>Selected Visit</h2>

                <?php if (!$selectedServices): ?>
                    <p>No services selected yet.</p>
                <?php else: ?>
                    <div class="preview-list">
                        <section>
                            <strong>Services</strong>
                            <?php foreach ($selectedServices as $service): ?>
                                <p><?= e($service['service_name']) ?> · <?= e((string) $service['estimated_duration_minutes']) ?> min · <?= e((string) $service['reward_points']) ?> pts after completion</p>
                            <?php endforeach; ?>
                        </section>

                        <section>
                            <strong>Duration</strong>
                            <p>Services: <?= e((string) $totalServiceMinutes) ?> min</p>
                            <p>Buffer: <?= e((string) $bufferMinutes) ?> min</p>
                            <p>Total: <?= e((string) $totalAppointmentMinutes) ?> min</p>
                        </section>

                        <section>
                            <strong>Stylist</strong>
                            <p><?= $selectedStylist ? e($selectedStylist['display_name']) : 'Choose one qualified stylist.' ?></p>
                        </section>

                        <section>
                            <strong>Rewards Note</strong>
                            <p><?= e((string) $totalRewardPoints) ?> points can be earned only after the appointment is completed.</p>
                        </section>
                    </div>
                <?php endif; ?>
            </aside>
        </div>
    </section>
</div>

<script>
const serviceSelectionForm = document.getElementById('serviceSelectionForm');
if (serviceSelectionForm) {
    const serviceSelectionNote = document.getElementById('serviceSelectionNote');
    const serviceSelectionCount = document.getElementById('serviceSelectionCount');
    const continueServicesButton = document.getElementById('continueServicesButton');
    const serviceCheckboxes = Array.from(serviceSelectionForm.querySelectorAll('.booking-select-card input[type="checkbox"]'));

    function updateServiceSelection(message) {
        const checkedCount = serviceCheckboxes.filter(function (checkbox) {
            return checkbox.checked;
        }).length;

        serviceCheckboxes.forEach(function (checkbox) {
            checkbox.closest('.booking-select-card').classList.toggle('is-selected', checkbox.checked);
        });

        if (serviceSelectionCount) {
            serviceSelectionCount.textContent = checkedCount + '/3 selected';
        }

        if (serviceSelectionNote) {
            serviceSelectionNote.classList.toggle('is-warning', Boolean(message));
            serviceSelectionNote.querySelector('span').textContent = message || 'You can select up to 3 services.';
        }

        if (continueServicesButton) {
            continueServicesButton.disabled = checkedCount < 1 || checkedCount > 3;
        }
    }

    serviceCheckboxes.forEach(function (checkbox) {
        checkbox.addEventListener('change', function () {
            const checkedCount = serviceCheckboxes.filter(function (input) {
                return input.checked;
            }).length;

            if (checkedCount > 3) {
                checkbox.checked = false;
                updateServiceSelection('You can select up to 3 services only.');
                return;
            }

            updateServiceSelection();
        });
    });

    updateServiceSelection();
}

const dateTimeShell = document.getElementById('dateTimeShell');
if (dateTimeShell) {
    const appointmentDate = document.getElementById('appointmentDate');
    const slotStatus = document.getElementById('slotStatus');
    const timeSlotList = document.getElementById('timeSlotList');
    const selectedStartTime = document.getElementById('selectedStartTime');
    const reviewAppointmentButton = document.getElementById('reviewAppointmentButton');
    const bookingConfirmModal = document.getElementById('bookingConfirmModal');
    const closeBookingConfirmModal = document.getElementById('closeBookingConfirmModal');
    const slotDurationNote = document.getElementById('slotDurationNote');
    const bookingConfirmSummary = document.getElementById('bookingConfirmSummary');
    const confirmServices = document.getElementById('confirmServices');
    const confirmStylist = document.getElementById('confirmStylist');
    const confirmDateTime = document.getElementById('confirmDateTime');
    const confirmDuration = document.getElementById('confirmDuration');
    const bookingSaveMessage = document.getElementById('bookingSaveMessage');
    const policyConfirmCheckbox = document.getElementById('policyConfirmCheckbox');
    const serviceIds = JSON.parse(dateTimeShell.dataset.serviceIds || '[]');
    const serviceNames = JSON.parse(dateTimeShell.dataset.serviceNames || '[]');

    function refreshConfirmButton() {
        reviewAppointmentButton.disabled = !selectedStartTime.value || !policyConfirmCheckbox.checked;
    }

    function closeConfirmModal() {
        bookingConfirmModal.hidden = true;
    }

    function setSlotMessage(message) {
        slotStatus.textContent = message;
        timeSlotList.innerHTML = '';
        selectedStartTime.value = '';
        reviewAppointmentButton.disabled = true;
        bookingConfirmModal.hidden = true;
        bookingConfirmSummary.hidden = true;
        policyConfirmCheckbox.checked = false;
        bookingSaveMessage.className = 'form-note';
        bookingSaveMessage.textContent = 'Please review before confirming. Reward points are awarded only after completion.';
    }

    function renderSlots(slots) {
        timeSlotList.innerHTML = '';
        selectedStartTime.value = '';
        reviewAppointmentButton.disabled = true;
        bookingConfirmModal.hidden = true;
        bookingConfirmSummary.hidden = true;
        policyConfirmCheckbox.checked = false;

        slots.forEach(function (slot) {
            const button = document.createElement('button');
            button.type = 'button';
            button.textContent = slot.label;
            button.dataset.startTime = slot.time;
            button.dataset.label = slot.label;
            button.addEventListener('click', function () {
                document.querySelectorAll('#timeSlotList button').forEach(function (slotButton) {
                    slotButton.classList.remove('is-selected');
                });
                button.classList.add('is-selected');
                selectedStartTime.value = button.dataset.startTime;
                bookingConfirmModal.hidden = false;
                bookingConfirmSummary.hidden = false;
                confirmServices.textContent = serviceNames.join(', ');
                confirmStylist.textContent = dateTimeShell.dataset.stylistName;
                confirmDateTime.textContent = appointmentDate.value + ' at ' + button.dataset.label;
                confirmDuration.textContent =
                    'Services: ' + dateTimeShell.dataset.totalServiceMinutes + ' min, buffer: ' +
                    dateTimeShell.dataset.bufferMinutes + ' min, total: ' +
                    dateTimeShell.dataset.totalAppointmentMinutes + ' min';
                bookingSaveMessage.className = 'form-note';
                bookingSaveMessage.textContent = 'Please review before confirming. Reward points are awarded only after completion.';
                refreshConfirmButton();
            });
            timeSlotList.appendChild(button);
        });
    }

    function loadSlots() {
        const selectedDate = appointmentDate.value;

        if (!selectedDate) {
            setSlotMessage('Choose a date to load available slots.');
            return;
        }

        setSlotMessage('Loading available slots...');

        const params = new URLSearchParams();
        serviceIds.forEach(function (serviceId) {
            params.append('services[]', serviceId);
        });
        params.set('stylist_id', dateTimeShell.dataset.stylistId);
        params.set('appointment_date', selectedDate);

        fetch(dateTimeShell.dataset.slotsUrl + '?' + params.toString(), {
            headers: { 'Accept': 'application/json' }
        })
            .then(function (response) {
                return response.json();
            })
            .then(function (data) {
                slotDurationNote.textContent = data.total_duration_minutes
                    ? 'Total duration: ' + data.total_duration_minutes + ' min including ' + data.buffer_minutes + ' min buffer.'
                    : 'Choose a date to load slots.';

                if (!data.success) {
                    setSlotMessage(data.message || 'No slots are available for this date.');
                    return;
                }

                slotStatus.textContent = data.message;
                renderSlots(data.slots || []);
            })
            .catch(function () {
                setSlotMessage('Available slots could not be loaded. Please try another date.');
            });
    }

    appointmentDate.addEventListener('change', loadSlots);

    if (appointmentDate.value) {
        loadSlots();
    }

    policyConfirmCheckbox.addEventListener('change', refreshConfirmButton);

    closeBookingConfirmModal.addEventListener('click', closeConfirmModal);

    bookingConfirmModal.addEventListener('click', function (event) {
        if (event.target === bookingConfirmModal) {
            closeConfirmModal();
        }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && !bookingConfirmModal.hidden) {
            closeConfirmModal();
        }
    });

    reviewAppointmentButton.addEventListener('click', function () {
        if (!selectedStartTime.value || !policyConfirmCheckbox.checked) {
            return;
        }

        reviewAppointmentButton.disabled = true;
        bookingSaveMessage.className = 'form-note';
        bookingSaveMessage.textContent = 'Saving your booking...';

        const params = new URLSearchParams();
        serviceIds.forEach(function (serviceId) {
            params.append('services[]', serviceId);
        });
        params.set('stylist_id', dateTimeShell.dataset.stylistId);
        params.set('appointment_date', appointmentDate.value);
        params.set('start_time', selectedStartTime.value);

        fetch(dateTimeShell.dataset.saveUrl, {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/x-www-form-urlencoded'
            },
            body: params.toString()
        })
            .then(function (response) {
                return response.json();
            })
            .then(function (data) {
                bookingSaveMessage.className = data.success ? 'status-message status-success' : 'status-message status-error';
                bookingSaveMessage.textContent = data.message || 'Booking request finished.';

                if (!data.success) {
                    reviewAppointmentButton.disabled = false;
                    loadSlots();
                } else {
                    reviewAppointmentButton.textContent = 'Booking Confirmed';
                    bookingSaveMessage.textContent = 'Booking confirmed successfully. Redirecting to your upcoming appointments...';
                    document.querySelectorAll('#timeSlotList button').forEach(function (slotButton) {
                        slotButton.disabled = true;
                    });
                    window.location.href = '<?= e(app_url('client_upcoming.php')) ?>';
                }
            })
            .catch(function () {
                bookingSaveMessage.className = 'status-message status-error';
                bookingSaveMessage.textContent = 'Booking could not be saved. Please try again.';
                reviewAppointmentButton.disabled = false;
            });
    });
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
