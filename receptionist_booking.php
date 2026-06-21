<?php
require_once __DIR__ . '/includes/auth.php';
require_role('receptionist');
date_default_timezone_set('Asia/Manila');

$pageTitle = 'Receptionist Booking | GlamBook';
$bodyClass = 'receptionist-page';
$mainClass = 'receptionist-app-shell';
$showSiteHeader = false;
$showSiteFooter = false;
$activeReceptionistPage = 'booking';

require_once __DIR__ . '/includes/header.php';
?>

<div class="receptionist-layout">
    <?php require __DIR__ . '/includes/receptionist_sidebar.php'; ?>

    <section class="receptionist-content">
        <header class="frontdesk-topbar">
            <div>
                <h1>Book Appointment</h1>
                <p>Create and review receptionist-side booking requests.</p>
            </div>
            <div class="topbar-tools">
                <span class="date-pill"><?= e(date('M d, Y')) ?></span>
            </div>
        </header>

        <div class="frontdesk-main-grid booking-preview-grid">
            <article class="client-card booking-form-card">
                <h2>Booking Details</h2>
                <form class="client-form" action="#" method="post">
                    <div class="form-grid">
                        <label>
                            <span>Client</span>
                            <select>
                                <option>Bea Garcia</option>
                                <option>Nina Dizon</option>
                                <option>Tricia Mendoza</option>
                            </select>
                        </label>
                        <label>
                            <span>Service</span>
                            <select>
                                <option>Haircut - 30 mins</option>
                                <option>Hair Color - 120 mins</option>
                                <option>Hair Spa - 60 mins</option>
                                <option>Perming - 120 mins</option>
                            </select>
                        </label>
                        <label>
                            <span>Stylist</span>
                            <select>
                                <option>Mia - Junior Stylist</option>
                                <option>Anne - Senior Stylist</option>
                                <option>Joel - Senior Stylist</option>
                            </select>
                        </label>
                        <label>
                            <span>Date</span>
                            <input type="date" value="2026-05-23">
                        </label>
                    </div>

                    <h2>Time Slots</h2>
                    <div class="time-slot-list">
                        <button type="button">10:00 AM</button>
                        <button class="is-selected" type="button">11:00 AM</button>
                        <button type="button">01:30 PM</button>
                        <button type="button">03:30 PM</button>
                        <button type="button">05:30 PM</button>
                    </div>

                    <button class="client-btn" type="button">Create Booking</button>
                </form>
            </article>

            <aside class="client-card booking-preview-card">
                <h2>Booking Preview</h2>
                <div class="preview-list">
                    <section>
                        <strong>Client</strong>
                        <p>Bea Garcia</p>
                    </section>
                    <section>
                        <strong>Service</strong>
                        <p>Haircut</p>
                    </section>
                    <section>
                        <strong>Stylist</strong>
                        <p>Mia</p>
                    </section>
                    <section>
                        <strong>Requested Slot</strong>
                        <p>Saturday, May 23, 2026 at 11:00 AM</p>
                    </section>
                </div>
            </aside>
        </div>
    </section>
</div>

<?php
require_once __DIR__ . '/includes/footer.php';
?>
