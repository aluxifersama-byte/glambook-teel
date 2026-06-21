# GlamBook

GlamBook is a simple PHP + MySQL web-based salon appointment system for a school project.

## How to Run in XAMPP

1. Copy or keep this folder in:

   ```text
   C:\xampp\htdocs\glambook
   ```

2. Start **Apache** and **MySQL** in the XAMPP Control Panel.

3. Open phpMyAdmin:

   ```text
   http://localhost/phpmyadmin/
   ```

4. Create the database in phpMyAdmin:

   - Click **New** in the left sidebar.
   - Enter this database name:

   ```text
   glambook_db
   ```

   - Choose `utf8mb4_unicode_ci` if phpMyAdmin asks for collation.
   - Click **Create**.

5. Import the database schema first:

   - Click the `glambook_db` database.
   - Open the **Import** tab.
   - Choose this file:

   ```text
   database/schema.sql
   ```

   - Click **Import** or **Go**.

   The SQL file also contains `CREATE DATABASE IF NOT EXISTS glambook_db`, so it is okay if the database already exists.

6. Import the demo seed data second:

   - Stay inside the `glambook_db` database.
   - Open the **Import** tab again.
   - Choose this file:

   ```text
   database/seed.sql
   ```

   - Click **Import** or **Go**.

   All demo accounts use this password:

   ```text
   password123
   ```

7. Import the image path migration third:

   - Stay inside the `glambook_db` database.
   - Open the **Import** tab again.
   - Choose this file:

   ```text
   database/migrations/001_add_image_paths.sql
   ```

   - Click **Import** or **Go**.

   This adds image path columns only. Images should be saved as file paths, not database blobs.

8. Create these upload folders manually if needed:

   ```text
   assets/uploads/clients/
   assets/uploads/services/
   assets/uploads/stylists/
   ```

9. Check the database settings in:

   ```text
   config/database.php
   ```

   Default XAMPP settings are:

   ```text
   host: localhost
   database: glambook_db
   username: root
   password: empty
   ```

   For a normal XAMPP setup, the config should look like:

   ```php
   return [
       'host' => 'localhost',
       'database' => 'glambook_db',
       'username' => 'root',
       'password' => '',
       'charset' => 'utf8mb4',
   ];
   ```

10. Open the project in your browser:

   ```text
   http://localhost/glambook/
   ```

11. Test the database connection page:

   ```text
   http://localhost/glambook/db_test.php
   ```

   If the database is connected and imported correctly, the page should show a success message with the number of rows in `system_settings`.

## Google OAuth Setup

Google login is available for client accounts only. Admin, receptionist, and stylist accounts must continue using local password login.

In the Google Cloud Console, create an OAuth Client ID for a web application and add this authorized redirect URI:

```text
http://localhost/glambook/google_callback.php
```

Put the real Google Client ID and Client Secret in:

```text
config/google.php
```

Expected format:

```php
return [
    'client_id' => 'YOUR_GOOGLE_CLIENT_ID',
    'client_secret' => 'YOUR_GOOGLE_CLIENT_SECRET',
    'redirect_uri' => 'http://localhost/glambook/google_callback.php',
];
```

To test locally:

1. Start Apache and MySQL in XAMPP.
2. Confirm `config/google.php` has the correct local redirect URI.
3. Open:

   ```text
   http://localhost/glambook/login.php
   ```

4. Click **Continue with Google**.
5. Use a Google account email that is either new or already belongs to a client account.

If a Google email already belongs to an admin, receptionist, or stylist account, GlamBook will block Google login because Google login is client-only.

## Demo Login Accounts

All seeded local demo accounts use:

```text
password123
```

Main accounts for defense testing:

```text
admin@glambook.test
reception@glambook.test
mia.stylist@glambook.test
anne.stylist@glambook.test
joel.stylist@glambook.test
maria.santos@example.test
camille.reyes@example.test
joana.cruz@example.test
erika.lim@example.test
bea.garcia@example.test
nina.dizon@example.test
tricia.mendoza@example.test
alyssa.navarro@example.test
```

## Demo Data Included

The seed file includes:

- 1 admin, 1 receptionist, 3 stylists, and 8 clients
- client profiles with allergy notes, rewards balances, and no-show counts
- 3 stylist profiles with Junior/Senior levels
- 8 salon services with durations and reward points
- realistic stylist service capabilities
- active stylist working hours within salon operating hours
- 3 active promos
- appointments with Confirmed, Checked-In, Checked-Out, Completed, Cancelled, and No-Show statuses
- appointment service rows, check timing rows, rewards ledger rows, reviews, notification job examples, and audit logs

## Suggested Defense Demo Flow

1. Log in as admin and show dashboard/report-ready data.
2. Show services, stylists, promos, and system settings.
3. Log in as receptionist and show today's appointments.
4. Check in a confirmed appointment.
5. Check out and complete an appointment.
6. Show reward points updated.
7. Mark one appointment as no-show and show no-show tracking.
8. Show `notification_jobs` as queued, sent, cancelled, and failed examples.
9. Log in as client and show upcoming appointments, history, rewards, and review option.
10. Show reports using seeded appointment, promo, service, and no-show data.

## Current Status

This is still an early project build. It includes the welcome page, database connection helper, database test page, local login, client-only Google login, session helper functions, shared layout files, basic CSS and JavaScript, a placeholder notification worker, and demo-ready seed data.

Booking logic, live dashboards, reports, rewards processing, reviews processing, and real notifications are not built yet.
