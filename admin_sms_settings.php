<?php
require_once __DIR__ . '/includes/auth.php';
require_role('admin');

$pageTitle = 'Admin SMS Settings | GlamBook';
$bodyClass = 'admin-page';
$mainClass = 'admin-app-shell';
$showSiteHeader = false;
$showSiteFooter = false;
$activeAdminPage = 'sms';

require_once __DIR__ . '/includes/header.php';
?>

<div class="admin-layout">
    <?php require __DIR__ . '/includes/admin_sidebar.php'; ?>

    <section class="admin-content">
        <header class="admin-topbar">
            <div><h1>GlamBook Admin</h1><p>SMS Settings</p></div>
            <div class="topbar-tools">
                <span class="date-pill">Saturday, May 23, 2026</span>
                <label class="search-pill"><span>Search</span><input type="search" placeholder="Search notifications"></label>
            </div>
        </header>

        <div class="settings-grid">
            <article class="client-card">
                <h2>Provider Settings</h2>
                <dl class="detail-grid">
                    <dt>SMS Provider</dt><dd>Twilio</dd>
                    <dt>Email Provider</dt><dd>SMTP</dd>
                    <dt>Sender Name</dt><dd>GlamBook</dd>
                    <dt>Credentials</dt><dd>Stored securely on the server</dd>
                </dl>

                <h2>Enabled Toggles</h2>
                <div class="toggle-list">
                    <p><span>SMS Notifications</span><strong class="status-chip active">Enabled</strong></p>
                    <p><span>Email Notifications</span><strong class="status-chip active">Enabled</strong></p>
                    <p><span>24-hour Reminder</span><strong class="status-chip active">Enabled</strong></p>
                    <p><span>1-hour Reminder</span><strong class="status-chip active">Enabled</strong></p>
                </div>
                <button class="client-btn" type="button">Send SMS Check</button>
            </article>

            <article class="client-card">
                <div class="section-header-row">
                    <h2>Template Preview</h2>
                    <button class="client-btn" type="button">Add Template</button>
                </div>
                <div class="template-list">
                    <section><strong>Confirmation</strong><p>Hi {client_name}, your GlamBook appointment is confirmed for {appointment_time}.</p><button class="client-btn pale-btn" type="button">Edit</button></section>
                    <section><strong>Reminder</strong><p>Reminder: {client_name}, we will see you at GlamBook on {appointment_time}.</p><button class="client-btn pale-btn" type="button">Edit</button></section>
                    <section><strong>Cancellation</strong><p>Hi {client_name}, your GlamBook booking on {appointment_time} has been cancelled.</p><button class="client-btn pale-btn" type="button">Edit</button></section>
                </div>
            </article>
        </div>

        <article class="client-card">
            <h2>Notification Status</h2>
            <div class="client-table-wrap">
                <table class="client-table admin-table">
                    <thead><tr><th>Channel</th><th>Type</th><th>Recipient</th><th>Status</th><th>Scheduled Time</th></tr></thead>
                    <tbody>
                        <tr><td colspan="5">No notification jobs found.</td></tr>
                    </tbody>
                </table>
            </div>
        </article>
    </section>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
