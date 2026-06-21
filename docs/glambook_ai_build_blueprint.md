# GlamBook AI Build Blueprint

**Purpose:** This is the clean AI-facing build reference for GlamBook. It is meant to help future ChatGPT sessions, coding assistants, and developers understand the system quickly without rereading the older patched technical blueprint and implementation plan.

**Last rebuilt from:** Approved `GlamBook Revision v2.docx` + current `glambook_schema_sql.txt`.

**Main rule:** The current SQL schema is the technical source of truth for table names, field names, enums, relationships, and configurable values. The approved paper is the authority for system intent, scope, workflows, and functional requirements. Older technical blueprint and implementation plan files are archived references only and should not override this file.

---

## 0. Source Authority and Conflict Rules

Use the following order when answering future questions or generating code:

1. **Approved GlamBook paper** = main authority for accepted scope, business rules, academic wording, and panel-approved project direction.
2. **Current `glambook_schema_sql.txt`** = main technical authority for actual database implementation.
3. **This Markdown file** = AI working blueprint that consolidates the approved paper and schema into one reference.
4. **Old Master Technical Blueprint and Implementation Plan** = archived only. Do not copy old patch logic unless it already exists in the approved paper or current schema.

Important conflict-handling rules:

- If old documents say **3 consecutive no-shows**, ignore that. Current approved rule and current schema use `no_show_count` with reset threshold `2`.
- If old documents describe automatic stylist absence cascade or a `stylist_absence` table, ignore that. Current approved direction and schema support manual staff handling when a stylist becomes unavailable.
- If old documents mention SMS only, update to **SMS and email notifications** because the approved paper and schema now support both channels through `notification_jobs.channel`.
- If old documents imply client OTP-only login, update to the approved client login model: phone/email/password, Google login support, and optional OTP/MFA verification.
- Do not invent new tables unless the user explicitly asks for a schema expansion.
- Do not rename tables or fields when writing code. Use the schema names exactly.

---

## 1. System Identity

**System name:** GlamBook

**Business:** Serom Hair Marilao

**System type:** Web-based salon appointment and operations management system.

**Primary purpose:** Replace manual logbook, call, SMS, and Facebook Messenger appointment handling with a centralized web-based appointment system.

**Main operational goals:**

- Allow clients to book appointments online.
- Automatically confirm valid bookings.
- Prevent double booking and scheduling conflicts.
- Help receptionists manage walk-ins, calls, appointment changes, client lookup, check-in, check-out, completion, and no-show handling.
- Allow stylists to view schedules without modifying appointment records.
- Allow admins to manage users, services, stylists, promos, operating hours, settings, reports, and audit logs.
- Send appointment notifications through SMS and email.
- Track rewards, reviews, promos, and operational reports.

**Timezone:** Asia/Manila / UTC+08:00. The SQL file sets `time_zone = '+08:00'`.

---

## 2. Hard Scope Boundaries

### Included

- Web-based booking interface.
- Mobile-responsive browser access.
- Client registration and login.
- Google login support for clients.
- Optional OTP/MFA behavior where needed.
- Staff credential login.
- Role-based dashboards.
- Auto-confirmed appointments.
- Booking rule validation.
- Multi-service booking under one stylist.
- Stylist capability filtering.
- Salon operating hours.
- Stylist working hours.
- Appointment management by receptionist/admin.
- Client self-service cancellation/rescheduling only when allowed by policy.
- Check-in and check-out timing.
- Completion and no-show status handling.
- SMS and email notification job queue.
- Rewards points and ledger.
- Review submission after completed appointments.
- Promo tagging for reporting.
- Audit logging.
- Operational reports.
- Admin-configurable system settings.

### Excluded

- Online payments.
- Invoicing.
- Dedicated mobile app.
- External calendar sync such as Google Calendar or Outlook.
- Multi-branch/franchise support.
- Large-scale distributed deployment.
- Advanced analytics beyond basic operational reports.
- Complex multi-stylist appointments.
- Stylist self-management of schedules or appointment status.
- Automatic stylist absence cascade table/module unless explicitly requested later.
- Dynamic walk-in queue algorithm.

---

## 3. Technology Stack and Runtime Assumptions

Use common PHP + MySQL web application assumptions.

### Core stack

- Backend: PHP.
- Database: MySQL / MariaDB-compatible MySQL.
- Frontend: HTML, CSS, JavaScript.
- Local development: XAMPP is acceptable.
- Database design/testing: MySQL Workbench or phpMyAdmin.
- API testing: Postman if endpoints are used.
- Reporting visuals: Chart.js may be used where visual dashboards are needed.
- Report export: CSV is required; PDF export may be optional only if already planned in the approved paper.

### Production/runtime requirements

- Web hosting capable of PHP and MySQL.
- HTTPS/SSL enabled.
- Cron job support for scheduled notification worker.
- Server-side configuration file for secrets.
- Database credentials, Google OAuth credentials, Twilio keys, SMTP credentials, and other secrets must never be exposed in client-side code or committed to a public repository.
- Application should consistently use Asia/Manila timezone.

### External services

- Twilio: SMS and optional OTP verification.
- Google authentication service: Google login support for clients.
- SMTP/email provider: email appointment notifications.

Client devices must never connect directly to Twilio, Google internals, SMTP, or MySQL. All external service calls must be initiated and controlled by the GlamBook server.

---

## 4. Roles and Permissions

The system has four roles stored in `users.role`:

```sql
ENUM('client', 'receptionist', 'stylist', 'admin')
```

### Client

Clients can:

- Register and log in.
- Book appointments through the web interface.
- Select one or more services.
- Select a qualified stylist.
- Select from available generated time slots.
- View their own upcoming appointments.
- View their own appointment history.
- Cancel or reschedule only when the appointment is more than the configured allowed number of hours away. Default is `48` hours.
- Update their own profile information.
- View reward points balance.
- View services and promos.
- Submit one review for each eligible completed appointment.

Clients cannot:

- Override booking rules.
- Create appointments outside the booking engine validation.
- Change appointment status.
- Check in, check out, complete, or mark no-show.
- Deduct or redeem reward points directly online.
- View other clients' appointment data.
- Manage services, stylists, promos, operating hours, users, reports, or audit logs.

### Receptionist

Receptionists are operational users. They can:

- View today’s appointment schedule.
- Search and look up clients.
- Create manual bookings for walk-ins or calls.
- Edit appointments.
- Cancel or reschedule appointments.
- Handle appointments affected by stylist unavailability through manual cancellation or rescheduling.
- Check clients in.
- Check clients out.
- Mark appointments as completed.
- Mark appointments as no-show.
- Deduct rewards manually for in-salon redemption if enabled in the UI.
- View daily operational summaries.

Receptionists cannot:

- Access all admin-only settings unless explicitly permitted.
- Manage high-level system configuration unless the admin role allows it.
- Bypass audit logging.

### Stylist

Stylists are view-only users. They can:

- Log in to view assigned schedules.
- View today’s schedule.
- View upcoming appointments.
- View appointment details relevant to their assigned services.

Stylists cannot:

- Create, edit, cancel, or reschedule appointments.
- Check in or check out clients.
- Mark appointments completed or no-show.
- Manage availability.
- Manage services, promos, clients, reports, settings, or audit logs.

### Admin

Admins have full system management access. They can:

- Manage users.
- Manage client/staff account status.
- Manage services.
- Manage stylists.
- Manage stylist working hours.
- Manage stylist service capabilities.
- Manage salon operating hours.
- Manage promos.
- Manage system settings.
- Manage appointments.
- Override normal operational restrictions where necessary.
- View reports.
- View audit logs.

All admin and receptionist overrides must be logged.

---

## 5. Authentication and Account Rules

### Schema authority

Authentication-related fields are stored in `users`:

- `user_id`
- `phone_number`
- `email`
- `role`
- `google_id`
- `auth_provider`
- `password_hash`
- `must_change_password`
- `is_active`
- `created_at`
- `updated_at`

Important constraints:

- `phone_number` is required and unique.
- `email` is required and unique.
- `google_id` is nullable but unique when present.
- `role` is required.
- `auth_provider` is `local`, `google`, or `hybrid`.
- `password_hash` is nullable in the schema to allow Google-based accounts, but credential-based accounts must have it.

### Client registration/login

Clients may register/login using:

- phone number + password,
- email + password,
- Google login,
- optional OTP/MFA verification when implemented.

When registering a local client account:

1. Validate phone number and email format.
2. Ensure phone number and email are unique.
3. Hash the password securely.
4. Insert into `users` with `role = 'client'` and `auth_provider = 'local'`.
5. Insert matching `client_profiles` row.
6. Start authenticated session.

When using Google login:

1. Redirect to Google auth.
2. Receive authenticated Google user identity.
3. If `google_id` already exists, log the user in.
4. If the email exists but Google is not linked, link account if safe and approved by the app flow.
5. If no account exists, create a `users` row with `role = 'client'`, `google_id`, and `auth_provider = 'google'` or `hybrid` depending on password availability.
6. Create `client_profiles` row if missing.

### Staff login

Staff means `receptionist`, `stylist`, or `admin`.

Staff accounts are created by admin through user management.

Staff login uses:

- username/email/phone as implemented by the UI, but schema directly supports email and phone;
- password checked against `password_hash`;
- active account check through `is_active`.

If `must_change_password = 1`, require password change before normal dashboard access.

### Security rules

- Passwords must be hashed, never stored in plain text.
- Sessions must be secure and role-aware.
- Protected pages must check session and role.
- Server-side validation is required for all sensitive actions.
- Do not rely on hidden form fields or frontend restrictions for permissions.
- Optional OTP/MFA should use provider-managed verification when possible.

---

## 6. Database Source of Truth

Use the following table names exactly:

1. `users`
2. `client_profiles`
3. `stylist_profiles`
4. `stylist_working_hours`
5. `salon_operating_hours`
6. `services`
7. `stylist_service_capabilities`
8. `promos`
9. `appointments`
10. `appointment_services`
11. `appointment_check_timing`
12. `notification_jobs`
13. `audit_logs`
14. `reviews`
15. `rewards_ledger`
16. `system_settings`

Do not use old singular names such as `User`, `ClientProfile`, `SMSJob`, or `AuditLog` in actual code unless only writing documentation. Code must use snake_case SQL table names.

---

## 7. Table-by-Table Technical Reference

### 7.1 `users`

Purpose: Stores all client and staff accounts.

Key fields:

- `user_id` primary key.
- `phone_number` unique required contact/login identifier.
- `email` unique required contact/login identifier.
- `role` role enum: `client`, `receptionist`, `stylist`, `admin`.
- `google_id` optional Google account link.
- `auth_provider` enum: `local`, `google`, `hybrid`.
- `password_hash` hashed credential.
- `must_change_password` staff onboarding control.
- `is_active` account availability flag.

Implementation notes:

- All user-facing login checks start here.
- All audit entries point to `users.user_id`.
- Client-specific details are not stored here; use `client_profiles`.
- Stylist-specific details are not stored here; use `stylist_profiles`.

### 7.2 `client_profiles`

Purpose: Stores client profile data, rewards balance, and no-show count.

Key fields:

- `client_id` primary key and foreign key to `users.user_id`.
- `fname`
- `lname`
- `allergies_text`
- `allergies_consent`
- `reward_points_balance`
- `no_show_count`
- `created_at`
- `updated_at`

Implementation notes:

- Only users with `role = 'client'` should have rows here.
- `reward_points_balance` is the fast current balance.
- `rewards_ledger` is the historical record of points changes.
- `no_show_count` is the field used by the current schema for delinquency/reset logic.
- Do not refer to `no_show_streak` in code because the current schema does not contain it.
- Reset threshold is configurable through `system_settings.no_show_reset_threshold`, default `2`.

### 7.3 `stylist_profiles`

Purpose: Stores stylist display identity and active status.

Key fields:

- `stylist_id` primary key and foreign key to `users.user_id`.
- `display_name`
- `level` enum: `Junior`, `Senior`.
- `is_active`
- `created_at`
- `updated_at`

Implementation notes:

- Only users with `role = 'stylist'` should have rows here.
- Inactive stylists should not appear as selectable booking options.
- Stylist profile does not store working hours; use `stylist_working_hours`.
- Stylist profile does not store capabilities; use `stylist_service_capabilities`.

### 7.4 `stylist_working_hours`

Purpose: Stores recurring weekly stylist schedules.

Key fields:

- `working_hours_id`
- `stylist_id`
- `day_of_week` enum: `Mon`, `Tue`, `Wed`, `Thu`, `Fri`, `Sat`, `Sun`.
- `start_time`
- `end_time`
- `is_active`

Implementation notes:

- Booking slots must not be generated outside active stylist working hours.
- Slot generation must combine this with `salon_operating_hours`.
- Validate `start_time < end_time`.
- If there are multiple active rows for one stylist/day in future, slot generation must support multiple shifts or admin UI must prevent duplicate active overlaps.

### 7.5 `salon_operating_hours`

Purpose: Stores weekly salon-level operating hours.

Key fields:

- `operating_hours_id`
- `day_of_week` enum: `Mon`, `Tue`, `Wed`, `Thu`, `Fri`, `Sat`, `Sun`.
- `start_time`
- `end_time`
- `is_active`

Implementation notes:

- One row per day is enforced by `UNIQUE KEY uq_soh_day`.
- Default seed is 10:00 to 21:00 active for every day.
- Admin can edit these hours later.
- Booking availability must use the intersection of salon operating hours and stylist working hours.

### 7.6 `services`

Purpose: Stores salon services, durations, reward points, and active status.

Key fields:

- `service_id`
- `service_name`
- `estimated_duration_minutes`
- `reward_points`
- `is_active`
- `created_at`
- `updated_at`

Implementation notes:

- `service_name` is unique.
- Only active services should appear in booking.
- Duration must be greater than zero.
- Reward points are fixed per service in the current schema.
- On booking, copy `estimated_duration_minutes` into `appointment_services.service_duration_minutes` so historical appointments do not change when service duration is later edited.

### 7.7 `stylist_service_capabilities`

Purpose: Maps which stylist can perform which service.

Key fields:

- `stylist_id`
- `service_id`

Primary key:

- composite primary key: `stylist_id`, `service_id`.

Implementation notes:

- A stylist is eligible for a booking only if the stylist has capability rows for all selected services.
- Multi-service booking is allowed only under one stylist who can perform every selected service.
- No “any available stylist” client option unless explicitly added later.

### 7.8 `promos`

Purpose: Stores promo/deal records that can be tagged to appointments for reporting.

Key fields:

- `promo_id`
- `promo_name`
- `description`
- `is_active`
- `created_at`
- `updated_at`

Implementation notes:

- Promos are managed by admin.
- Promos do not implement payment, discount computation, or checkout logic.
- Promo performance is measured by appointment tags through `appointments.promo_tag_id`.

### 7.9 `appointments`

Purpose: Core appointment record.

Key fields:

- `appointment_id`
- `client_id`
- `stylist_id`
- `appointment_date`
- `start_time`
- `end_time`
- `buffer_minutes`
- `status`
- `cancellation_reason`
- `promo_tag_id`
- `created_by`
- `created_at`
- `updated_at`

Status enum:

```sql
ENUM('Confirmed', 'Cancelled', 'Checked-In', 'Checked-Out', 'Completed', 'No-Show')
```

Created-by enum:

```sql
ENUM('client', 'receptionist', 'admin')
```

Implementation notes:

- Appointment is automatically created with status `Confirmed`.
- `end_time` is calculated from selected service durations plus buffer.
- `buffer_minutes` defaults to `10` but should be read from `system_settings.default_buffer_minutes` when creating new appointments.
- `cancellation_reason` is required by application logic when status becomes `Cancelled`.
- `promo_tag_id` is nullable and points to `promos.promo_id`.
- Use indexes for schedule lookups: `stylist_id + appointment_date`, status, client, appointment date/time.
- Prevent overlaps in PHP/application logic using `stylist_id`, `appointment_date`, `start_time`, and `end_time`.

### 7.10 `appointment_services`

Purpose: Stores selected services for each appointment.

Key fields:

- `appointment_id`
- `service_id`
- `service_duration_minutes`

Primary key:

- composite primary key: `appointment_id`, `service_id`.

Implementation notes:

- Insert one row per selected service.
- `service_duration_minutes` must be copied from `services.estimated_duration_minutes` at booking time.
- Reports for service popularity should count this table, not just appointments.
- Total estimated service duration is the sum of `appointment_services.service_duration_minutes` for the appointment.

### 7.11 `appointment_check_timing`

Purpose: Stores actual timing for service duration reporting.

Key fields:

- `appointment_id` primary key and foreign key to appointments.
- `check_in_time`
- `check_out_time`

Implementation notes:

- One timing record per appointment.
- Check-in records actual arrival/start handling time.
- Check-out records actual service end time.
- Duration report compares actual time difference against estimated duration from appointment services.
- Receptionist/admin only.

### 7.12 `notification_jobs`

Purpose: Stores scheduled and sent notification jobs for SMS and email.

Key fields:

- `notification_job_id`
- `recipient_value`
- `channel` enum: `sms`, `email`.
- `appointment_id`
- `message_type` enum: `confirmation`, `reminder_24h`, `reminder_1h`, `cancel`, `reschedule`.
- `message_body`
- `scheduled_time`
- `status` enum: `scheduled`, `sent`, `cancelled`, `failed`.
- `sent_at`
- `failed_reason`
- `created_at`
- `updated_at`

Implementation notes:

- This is not SMS-only. It supports SMS and email.
- On appointment creation, create confirmation notification jobs and reminder jobs.
- On appointment cancellation or reschedule, cancel outdated pending jobs.
- A cron worker sends due jobs and updates statuses.
- `idx_ntf_due (status, scheduled_time)` supports worker polling.
- Keep `message_body` for troubleshooting and historical visibility.

### 7.13 `audit_logs`

Purpose: Stores critical action logs.

Key fields:

- `audit_id`
- `user_id`
- `action_type`
- `entity_type`
- `entity_id`
- `old_value`
- `new_value`
- `timestamp`

Implementation notes:

- Write audit logs server-side only.
- Do not allow normal users to edit audit log records.
- Admin can view logs.
- At minimum, log critical appointment, reward, user, service, stylist, promo, and settings actions.
- Use JSON strings in `old_value` and `new_value` when useful.

### 7.14 `reviews`

Purpose: Stores public client reviews tied to appointments.

Key fields:

- `review_id`
- `appointment_id`
- `stylist_id`
- `client_id`
- `rating`
- `comment`
- `created_at`
- `is_visible`

Implementation notes:

- One review per appointment enforced by `UNIQUE KEY uq_reviews_appointment`.
- Only the client who owns the appointment can submit the review.
- Appointment must be `Completed`.
- Review should be allowed only within 7 days after completion.
- Rating must be 1 to 5.
- Admin moderation can hide reviews by setting `is_visible = 0`.

### 7.15 `rewards_ledger`

Purpose: Historical record of points earned, redeemed, and reset.

Key fields:

- `ledger_id`
- `client_id`
- `points_change`
- `reason` enum: `earned`, `redeemed`, `reset`.
- `related_appointment_id`
- `created_by` enum: `system`, `receptionist`, `admin`.
- `created_at`

Implementation notes:

- Every change to `client_profiles.reward_points_balance` must create a ledger row.
- `earned` is created when an appointment is marked `Completed`.
- `redeemed` is created when receptionist/admin manually deducts points in salon.
- `reset` is created when no-show reset threshold is reached.
- `points_change` is positive for earned points and negative for redemption/reset deductions.

### 7.16 `system_settings`

Purpose: Stores admin-configurable values and policy messages.

Key fields:

- `setting_id`
- `setting_key`
- `setting_value`
- `setting_description`
- `updated_by_user_id`
- `updated_at`

Default settings:

- `booking_window_days = 30`
- `same_day_cutoff_hours = 3`
- `minimum_lead_time_hours = 1`
- `client_cancel_reschedule_hours = 48`
- `default_buffer_minutes = 10`
- `no_show_reset_threshold = 2`
- `reminder_24h_enabled = 1`
- `reminder_1h_enabled = 1`
- `notification_sms_enabled = 1`
- `notification_email_enabled = 1`
- `sms_provider_name = Twilio`
- `email_provider_name = SMTP`
- `cancel_reschedule_restricted_message = This appointment can no longer be cancelled or rescheduled online. Please contact the salon for assistance.`
- `late_arrival_disclaimer = Late arrivals may result in walk-ins being accommodated first. You may be served once your preferred stylist becomes available or by another available stylist at staff discretion.`
- `booking_policy_message = Please review your selected service, stylist, date, and time before confirming your appointment.`

Implementation notes:

- Treat numeric settings as values that must be cast and validated in PHP.
- Admin updates should set `updated_by_user_id`.
- Admin updates should be audited.
- Do not hardcode these values in business logic if the setting exists.

---

## 8. Booking Engine Rules

Booking is the highest-risk module. It must be validated server-side.

### Main booking flow

1. User starts booking.
2. User selects one or more active services.
3. System calculates service duration by summing `services.estimated_duration_minutes` or copied service duration when editing an existing appointment.
4. System adds buffer from `system_settings.default_buffer_minutes`.
5. System filters stylists who:
   - are active in `stylist_profiles`,
   - have capability rows for every selected service in `stylist_service_capabilities`,
   - have active working hours for the selected day,
   - are within salon operating hours.
6. User selects stylist.
7. User selects date.
8. System generates available slots.
9. User selects time slot.
10. System revalidates everything at save time.
11. System creates `appointments` row with status `Confirmed`.
12. System creates `appointment_services` rows.
13. System creates notification jobs.
14. System creates audit log.
15. System shows success message.

### Slot generation

Effective availability is:

```text
salon operating hours ∩ stylist working hours - existing booked appointment ranges
```

Use only active rows:

- `salon_operating_hours.is_active = 1`
- `stylist_working_hours.is_active = 1`
- `stylist_profiles.is_active = 1`
- `services.is_active = 1`

### Date and time rules

Read settings from `system_settings`:

- `booking_window_days`, default `30`.
- `same_day_cutoff_hours`, default `3`.
- `minimum_lead_time_hours`, default `1`.
- `default_buffer_minutes`, default `10`.

Rules:

- Appointment date must not be in the past.
- Appointment date must not exceed booking window.
- Same-day booking must be at least `same_day_cutoff_hours` from now.
- All bookings must be at least `minimum_lead_time_hours` from now.
- End time must fit inside the effective available window.
- No overlaps with existing appointments for the same stylist and date.

### Overlap rule

A proposed appointment overlaps an existing appointment when:

```text
proposed_start < existing_end AND proposed_end > existing_start
```

Only block against active operational statuses:

- `Confirmed`
- `Checked-In`
- `Checked-Out`

Generally do not block against:

- `Cancelled`
- `Completed`
- `No-Show`

However, if the system allows same-day retroactive editing, be careful not to create historical inconsistencies.

### Multi-service rule

- Multi-service booking is allowed.
- All selected services must be handled by one stylist.
- The system must not split one appointment across multiple stylists.
- The system must not offer “any available stylist” unless explicitly added later.

### Booking transaction safety

When saving a booking:

- Start database transaction.
- Revalidate client, stylist, services, settings, and slot overlap.
- Insert appointment.
- Insert appointment services.
- Insert notification jobs.
- Insert audit log.
- Commit.
- Roll back on error.

---

## 9. Appointment Status Rules

Appointment statuses are stored in `appointments.status`:

```sql
'Confirmed', 'Cancelled', 'Checked-In', 'Checked-Out', 'Completed', 'No-Show'
```

### Basic valid transitions

- `Confirmed` → `Checked-In`
- `Confirmed` → `Cancelled`
- `Confirmed` → `No-Show`
- `Checked-In` → `Checked-Out`
- `Checked-Out` → `Completed`

### Terminal statuses

These are usually terminal:

- `Cancelled`
- `Completed`
- `No-Show`

Admin override may exist but must be logged.

### Who can change status

- Receptionist and Admin can change appointment statuses.
- Stylist cannot change appointment statuses.
- Client cannot change appointment statuses except indirectly through cancel/reschedule actions when allowed.

### Check-in

When receptionist/admin clicks check-in:

1. Validate appointment exists.
2. Validate status is `Confirmed`.
3. Create or update `appointment_check_timing.check_in_time`.
4. Update `appointments.status = 'Checked-In'`.
5. Write audit log.

### Check-out

When receptionist/admin clicks check-out:

1. Validate appointment exists.
2. Validate status is `Checked-In`.
3. Validate check-in exists.
4. Set `appointment_check_timing.check_out_time`.
5. Update `appointments.status = 'Checked-Out'`.
6. Write audit log.

### Complete appointment

When receptionist/admin clicks complete:

1. Validate appointment exists.
2. Validate status is `Checked-Out`.
3. Update `appointments.status = 'Completed'`.
4. Award rewards based on services.
5. Create `rewards_ledger` earned row.
6. Do not automatically reset `no_show_count` on completion unless the user approves a schema/rule change. The current schema uses `no_show_count` as the technical delinquency counter and does not contain `no_show_streak`.
7. Write audit log.
8. Commit all changes together.

### Mark no-show

When receptionist/admin clicks no-show:

1. Validate appointment exists.
2. Validate status is `Confirmed` unless admin override.
3. Update `appointments.status = 'No-Show'`.
4. Increment `client_profiles.no_show_count` by 1.
5. If new `no_show_count >= system_settings.no_show_reset_threshold`:
   - Calculate reset deduction as current points balance.
   - Set `reward_points_balance = 0`.
   - Create `rewards_ledger` row with `reason = 'reset'` and negative `points_change` if balance was above zero.
   - Keep or reset `no_show_count` according to implementation decision. The SQL comments only say reset points when count reaches 2; they do not explicitly say to reset the count. Safer default: keep the count as an accumulated delinquency counter unless the user approves reset behavior.
6. Write audit log.
7. Commit.

### Cancellation

When cancelling:

1. Validate actor permission.
2. Validate client rule if actor is client.
3. Require cancellation reason.
4. Update `appointments.status = 'Cancelled'`.
5. Set `appointments.cancellation_reason`.
6. Cancel pending `notification_jobs` for the appointment.
7. Create cancellation notification jobs if needed.
8. Write audit log.

Cancelled appointments do not automatically change reward points.

---

## 10. Client Cancellation and Rescheduling

Default setting:

```text
client_cancel_reschedule_hours = 48
```

Client can cancel or reschedule only when:

```text
appointment start datetime - current datetime > 48 hours
```

If not allowed, show the configured message:

```text
This appointment can no longer be cancelled or rescheduled online. Please contact the salon for assistance.
```

Receptionist/admin can cancel or reschedule within the restricted window if operationally needed.

### Client cancellation flow

1. Client opens upcoming appointments.
2. Client selects appointment.
3. System checks owner and status.
4. System checks time remaining against `client_cancel_reschedule_hours`.
5. If allowed, require reason.
6. Update appointment to `Cancelled`.
7. Cancel pending notification jobs.
8. Queue cancellation notification.
9. Write audit log.

### Client reschedule flow

1. Client opens appointment.
2. System checks owner and status.
3. System checks time remaining.
4. If allowed, show available dates/times using booking engine.
5. Client chooses new slot.
6. Revalidate slot at save.
7. Update appointment date/time/end time and possibly service rows if service changes are allowed.
8. Cancel outdated notification jobs.
9. Queue new reminders and reschedule notification.
10. Write audit log.

---

## 11. Manual Stylist Unavailability Handling

Current schema does not include `stylist_absences`.

Current approved behavior:

- If a stylist becomes unavailable, receptionist/admin manually cancels or reschedules affected appointments using normal appointment management.
- Use `appointments.cancellation_reason` to record the reason.
- Do not build automatic absence cascade unless the user asks for a schema change.
- Do not recreate the old `StylistAbsence` module from archived documents.

Recommended cancellation reason text:

```text
Cancelled due to stylist unavailability
```

Audit log should record:

- who cancelled/rescheduled,
- appointment affected,
- old appointment values,
- new appointment values/status,
- reason.

---

## 12. Late Arrival Handling

Late arrival is an operational policy, not an automatic queue algorithm.

Default policy message is stored in `system_settings.late_arrival_disclaimer`:

```text
Late arrivals may result in walk-ins being accommodated first. You may be served once your preferred stylist becomes available or by another available stylist at staff discretion.
```

Implementation rules:

- Show the late arrival disclaimer in booking-related screens where appropriate.
- Do not create automatic queue reordering logic.
- If late arrival affects operations, receptionist/admin handles it manually.
- Possible staff actions:
  - proceed with the same appointment but actual check-in is later,
  - reschedule,
  - cancel,
  - reassign stylist only if operationally allowed by UI and business rules.
- Any override or reassignment should be audited.

---

## 13. Notification Rules

The current schema uses `notification_jobs`, not old `sms_jobs`.

The system supports both:

- SMS
- Email

### Channels

Stored in `notification_jobs.channel`:

```sql
ENUM('sms', 'email')
```

Admin-configurable enable flags:

- `notification_sms_enabled`
- `notification_email_enabled`

### Message types

Stored in `notification_jobs.message_type`:

```sql
ENUM('confirmation', 'reminder_24h', 'reminder_1h', 'cancel', 'reschedule')
```

### Job statuses

Stored in `notification_jobs.status`:

```sql
ENUM('scheduled', 'sent', 'cancelled', 'failed')
```

### Booking creation notifications

On appointment creation:

- Queue/send confirmation through enabled channels.
- Queue 24-hour reminder if enabled and appointment is more than 24 hours away.
- Queue 1-hour reminder if enabled and appointment timing makes it valid.

Because booking less than one hour away is not allowed by default, 1-hour reminders should generally be schedulable for valid future bookings.

### Reschedule notifications

On reschedule:

- Cancel old scheduled jobs for the appointment that are still `scheduled`.
- Queue reschedule notification through enabled channels.
- Queue new 24-hour and 1-hour reminders based on new appointment date/time.

### Cancellation notifications

On cancellation:

- Cancel all pending `scheduled` jobs for the appointment.
- Queue cancellation notification through enabled channels.

### Worker rules

A cron-based worker should:

1. Find jobs where `status = 'scheduled'` and `scheduled_time <= NOW()`.
2. Send through correct channel:
   - `sms` through Twilio.
   - `email` through SMTP/email provider.
3. On success, set:
   - `status = 'sent'`
   - `sent_at = NOW()`
4. On failure, set:
   - `status = 'failed'`
   - `failed_reason` with safe error summary.

Do not send cancelled jobs.

---

## 14. Rewards Rules

### Current schema fields

Rewards data exists in:

- `client_profiles.reward_points_balance`
- `client_profiles.no_show_count`
- `services.reward_points`
- `rewards_ledger`
- `system_settings.no_show_reset_threshold`

### Earning points

Points are awarded only when an appointment is marked `Completed`.

Default earning logic:

```text
points earned = sum(services.reward_points for all appointment services)
```

Implementation detail:

- Join `appointment_services` to `services` using `service_id`.
- Sum `services.reward_points`.
- Add to `client_profiles.reward_points_balance`.
- Insert `rewards_ledger` row:
  - `points_change = earned points`
  - `reason = 'earned'`
  - `related_appointment_id = appointment_id`
  - `created_by = 'system'` or acting staff role depending on flow.
- Write audit log.

### Manual redemption

Redemption is in-salon only.

Receptionist/admin can deduct points manually.

Implementation rules:

- Validate actor is receptionist/admin.
- Validate deduction amount is positive.
- Validate resulting balance will not be negative.
- Update `client_profiles.reward_points_balance`.
- Insert `rewards_ledger` row:
  - `points_change = -deducted_points`
  - `reason = 'redeemed'`
  - `related_appointment_id` optional/null unless tied to an appointment.
  - `created_by = 'receptionist'` or `admin`.
- Write audit log.

### No-show reset

Default threshold from settings:

```text
no_show_reset_threshold = 2
```

When an appointment is marked `No-Show`:

- Increment `client_profiles.no_show_count`.
- If `no_show_count >= no_show_reset_threshold`, reset `reward_points_balance` to 0.
- Insert `rewards_ledger` row with `reason = 'reset'`.
- Write audit log.

Important note:

- The old 3-consecutive no-show rule is not part of the current schema.
- The current schema uses `no_show_count`, not `no_show_streak`.
- Treat `no_show_count` as the current technical delinquency counter.
- Do not reset `no_show_count` after a completed appointment unless the user approves adding or restoring separate streak behavior.
- If future user asks for consecutive tracking, schema must be revised first.

---

## 15. Review Rules

Reviews are stored in `reviews`.

Rules:

- Client can submit a review only for their own appointment.
- Appointment must be `Completed`.
- Review must be submitted within 7 days after completion.
- One review per appointment.
- Rating must be 1 to 5.
- Comment is optional.
- Review is visible by default with `is_visible = 1`.
- Admin may hide a review by setting `is_visible = 0` if moderation is implemented.
- No editing after submission unless explicitly requested later.

Implementation watchpoint:

- Current schema does not store `completed_at` separately. To enforce “within 7 days after completion” accurately, the app needs a reliable completion timestamp. Options:
  - Use `appointments.updated_at` at the moment status changes to `Completed`, if no later edits change it.
  - Better future improvement: add `completed_at` field if strict enforcement is needed.

Do not add `completed_at` without user approval.

---

## 16. Promo Rules

Promos are stored in `promos`.

Appointment promo tag is stored in:

```sql
appointments.promo_tag_id
```

Rules:

- Admin manages promos.
- Promo tag is optional on appointments.
- Receptionist/admin can tag a promo during manual booking or appointment edit.
- Client-facing promo selection is optional and not required unless specifically built.
- Promo tags are for reporting, not payments.
- No online discount redemption or checkout calculation is included.

Report logic:

```text
Promo performance = count of appointments grouped by promo_tag_id
```

Use only non-null `promo_tag_id` values and join to `promos`.

---

## 17. Reports

Reports are generated from existing tables. No report storage table exists in the current schema.

### Required / expected reports

- Appointment summary.
- Today’s appointments.
- Upcoming appointments.
- Cancellation counts and reasons.
- No-shows.
- Stylist workload.
- Service popularity.
- Peak hours.
- Promo performance.
- Duration report.
- Client feedback/reviews where needed.

### Data sources

Appointment summary:

- `appointments`

Cancellation reasons:

- `appointments.status = 'Cancelled'`
- `appointments.cancellation_reason`

No-shows:

- `appointments.status = 'No-Show'`

Stylist workload:

- `appointments.stylist_id`
- `appointment_services`
- `appointment_check_timing`
- scheduled duration or actual duration.

Service popularity:

- `appointment_services.service_id`
- join `services`.

Peak hours:

- `appointments.start_time`
- group by hour.

Promo performance:

- `appointments.promo_tag_id`
- join `promos`.

Duration report:

- estimated = sum `appointment_services.service_duration_minutes` plus appointment buffer if needed.
- actual = `appointment_check_timing.check_out_time - appointment_check_timing.check_in_time`.

Reviews/feedback:

- `reviews`
- join appointments, clients, stylists as needed.

### Export

- CSV export should be supported for reports.
- PDF export is optional unless the user asks for it.

---

## 18. Audit Logging Rules

Audit logging is required for critical actions.

Table:

```sql
audit_logs
```

Minimum fields:

- `user_id`
- `action_type`
- `entity_type`
- `entity_id`
- `old_value`
- `new_value`
- `timestamp`

### Log these actions

Appointment actions:

- appointment creation.
- appointment edit.
- appointment cancellation.
- appointment reschedule.
- check-in.
- check-out.
- completion.
- no-show.
- promo tag change.
- stylist reassignment if implemented.

Rewards actions:

- points earned.
- points redeemed.
- points reset due to no-show threshold.

User/account actions:

- staff account creation.
- account activation/deactivation.
- password reset or forced password change if implemented.
- role change.

Admin configuration actions:

- service create/update/activate/deactivate.
- stylist profile update.
- stylist working hours update.
- stylist capability update.
- salon operating hours update.
- promo create/update/activate/deactivate.
- system setting update.

Notification actions:

- notification job created.
- pending notification jobs cancelled due to appointment change.
- notification send failure if admin troubleshooting requires it.

### Value snapshots

Use `old_value` and `new_value` to store JSON-like summaries, such as:

```json
{"status":"Confirmed","start_time":"10:00:00"}
```

Do not store sensitive secrets in audit logs.

---

## 19. Admin Configuration Rules

Admin configuration includes:

- services,
- stylists,
- stylist working hours,
- stylist service capabilities,
- salon operating hours,
- promos,
- system settings,
- users.

### Important settings behavior

Admin-configurable values in `system_settings` must be used by business logic:

- booking window,
- same-day cutoff,
- minimum lead time,
- cancel/reschedule rule,
- buffer minutes,
- no-show reset threshold,
- reminders enabled/disabled,
- SMS/email enabled/disabled,
- policy messages.

Validate settings before saving:

- numeric settings must be numeric and non-negative where appropriate.
- time-related settings must not create impossible booking logic.
- notification flags must be `0` or `1`.
- provider name fields are labels only; actual credentials live in secure config files.

---

## 20. UI / Screen Inventory

### Public/Client side

- Website home page.
- Login/Register page.
- Google login button.
- Client dashboard.
- Book appointment page.
- Upcoming appointments page.
- Appointment history page.
- Appointment details page.
- Cancel/reschedule flow.
- Profile page.
- Rewards page.
- Review submission page.
- Services/promos browsing page.

### Receptionist side

- Receptionist dashboard.
- Today’s appointments.
- Appointment detail.
- Manual booking.
- Client lookup.
- Check-in/check-out controls.
- Complete/no-show controls.
- Daily summary.
- Manual cancellation/reschedule for stylist unavailability.
- Manual rewards redemption, if included in UI.

### Stylist side

- Today’s schedule.
- Upcoming schedule.
- Read-only appointment details.

### Admin side

- Admin dashboard.
- User management.
- Client management/lookup.
- Service management.
- Stylist management.
- Stylist working hours.
- Stylist capability mapping.
- Salon operating hours.
- Promo management.
- Appointment management.
- Reports.
- System settings.
- Audit logs.

### UI style notes from approved paper

- Clean layout.
- Card-style panels.
- Sidebar navigation and top header for dashboards.
- Poppins as main font, Canva Sans as secondary font where relevant.
- Primary background: `#FFFFFF`.
- Accent color: `#f5ca40`.
- Responsive layout for desktop, tablet, and smartphone.
- Clear validation and confirmation messages.

---

## 21. Build Order for Coding Tasks

Use this order when asking AI to help build the system.

### Phase 1: Project skeleton and database

1. Set up PHP project structure.
2. Create secure config file.
3. Import `glambook_schema_sql.txt`.
4. Create database connection helper.
5. Create session helper.
6. Create role guard/middleware helper.
7. Create shared audit logging helper.
8. Create system settings helper.

### Phase 2: Authentication and accounts

1. Client registration with phone/email/password.
2. Client login with phone/email + password.
3. Google login/linking if required.
4. Staff login.
5. Admin staff account creation.
6. Password hashing and password change flow.
7. Active/inactive account handling.

### Phase 3: Admin configuration

1. Services CRUD.
2. Stylists CRUD.
3. Stylist working hours CRUD.
4. Stylist service capability mapping.
5. Salon operating hours CRUD.
6. Promo CRUD.
7. System settings CRUD.

### Phase 4: Booking engine

1. Service selection.
2. Eligible stylist filtering.
3. Date selection.
4. Slot generation.
5. Overlap prevention.
6. Booking confirmation transaction.
7. Appointment services insertion.
8. Notification job creation.
9. Audit logging.

### Phase 5: Appointment management

1. Client upcoming/history pages.
2. Client cancel/reschedule rules.
3. Receptionist appointment dashboard.
4. Manual booking.
5. Edit/reschedule/cancel by staff.
6. Check-in/check-out.
7. Complete appointment.
8. Mark no-show.
9. Manual stylist-unavailability handling.

### Phase 6: Notifications

1. Notification job creator.
2. SMS sender through Twilio.
3. Email sender through SMTP.
4. Cron worker.
5. Cancellation of outdated jobs.
6. Failure logging.

### Phase 7: Rewards and reviews

1. Rewards earning on completion.
2. Manual redemption.
3. No-show reset.
4. Rewards history display.
5. Review eligibility check.
6. Review submission.
7. Admin moderation if needed.

### Phase 8: Reports and polish

1. Appointment summary report.
2. Cancellation/no-show report.
3. Stylist workload report.
4. Service popularity report.
5. Peak hours report.
6. Promo performance report.
7. Duration report.
8. CSV export.
9. UI responsiveness.
10. Final test pass.

---

## 22. Critical Implementation Helpers

Future code should include helper functions or service classes for these behaviors.

### Settings helper

Responsibilities:

- Fetch setting by key.
- Cast setting to int/bool/string.
- Provide fallback defaults.
- Cache settings for one request.

Common calls:

- `get_setting_int('booking_window_days', 30)`
- `get_setting_int('same_day_cutoff_hours', 3)`
- `get_setting_int('minimum_lead_time_hours', 1)`
- `get_setting_int('client_cancel_reschedule_hours', 48)`
- `get_setting_int('default_buffer_minutes', 10)`
- `get_setting_int('no_show_reset_threshold', 2)`
- `get_setting_bool('notification_sms_enabled', true)`
- `get_setting_bool('notification_email_enabled', true)`

### Audit helper

Responsibilities:

- Write to `audit_logs`.
- Accept user ID, action type, entity type, entity ID, old value, new value.
- Encode arrays as JSON.
- Never log secrets.

### Booking helper

Responsibilities:

- Compute duration.
- Filter eligible stylists.
- Generate slots.
- Check overlap.
- Create appointment transaction.

### Notification helper

Responsibilities:

- Create notification jobs.
- Cancel pending jobs.
- Build message bodies.
- Respect enabled/disabled channel settings.

### Rewards helper

Responsibilities:

- Award points.
- Redeem points.
- Reset points.
- Write ledger entries.
- Coordinate with audit helper.

---

## 23. Testing Checklist

### Authentication

- Client can register with phone/email/password.
- Duplicate phone/email is rejected.
- Client can log in.
- Google login creates or links client account correctly.
- Staff can log in with password.
- Inactive account is blocked.
- Role-based access works.

### Booking

- Active services display.
- Inactive services are hidden.
- Only eligible stylists show for selected services.
- Booking window is enforced.
- Same-day cutoff is enforced.
- Minimum lead time is enforced.
- Salon operating hours are enforced.
- Stylist working hours are enforced.
- Overlapping appointment is rejected.
- Valid booking creates appointment and appointment_services.
- Confirmation notification jobs are created.

### Appointment management

- Client can view own upcoming appointments.
- Client cannot view others' appointments.
- Client can cancel/reschedule only outside restricted window.
- Client is blocked inside restricted window.
- Receptionist/admin can cancel/reschedule operationally.
- Cancellation requires reason.
- Check-in works only from Confirmed.
- Check-out works only from Checked-In.
- Complete works only from Checked-Out.
- No-show works only from Confirmed unless override.

### Notifications

- 24-hour reminder created only when applicable.
- 1-hour reminder created when applicable.
- SMS jobs respect SMS enabled setting.
- Email jobs respect email enabled setting.
- Reschedule cancels old scheduled jobs.
- Cancellation cancels pending jobs.
- Worker sends due jobs only.
- Worker does not send cancelled jobs.

### Rewards

- Completed appointment awards points.
- Ledger row is created for earned points.
- Manual redemption deducts points.
- Redemption cannot make balance negative.
- No-show increments no_show_count.
- Threshold no-show resets balance to zero.
- Reset ledger row is created.

### Reviews

- Review only allowed for completed appointment.
- Review only allowed by appointment owner.
- One review per appointment.
- Rating outside 1-5 is rejected.

### Reports

- Appointment summary returns correct counts.
- Cancellations grouped by reason.
- No-shows counted by status.
- Stylist workload uses appointment and/or timing records.
- Service popularity uses appointment_services.
- Peak hours uses start_time.
- Promo performance uses promo_tag_id.
- Duration report compares actual vs estimated.
- CSV export works.

### Audit

- Booking creation logged.
- Cancellation logged.
- Reschedule logged.
- Status changes logged.
- Reward changes logged.
- Settings changes logged.
- Admin/user management actions logged.

---

## 24. Known Watchpoints / Do Not Invent

- Do not use old `StylistAbsence` table logic. It is not in current schema.
- Do not use old `SMSJob` table name. Use `notification_jobs`.
- Do not use SMS-only assumptions. Use SMS and email channels.
- Do not use `no_show_streak` unless schema is revised. Current schema uses `no_show_count`.
- Do not use 3 consecutive no-shows. Current threshold is default `2` in settings.
- Do not add online payments.
- Do not add invoicing.
- Do not add mobile app features.
- Do not add Google/Outlook calendar sync.
- Do not allow stylists to modify appointments.
- Do not let clients bypass booking rules.
- Do not trust frontend validation alone.
- Do not hardcode configurable values that exist in `system_settings`.
- Do not store Twilio/SMTP/Google secrets in database unless explicitly designed; use secure server config.
- Do not expose database or API credentials to the browser.
- Do not generate reports from guessed data; use the actual schema tables.
- Do not rename columns to academic document names when coding.

---

## 25. Minimum Viable Build Definition

A working MVP must include:

1. Login/registration for clients and staff.
2. Admin setup of services, stylists, hours, and capabilities.
3. Client booking with valid slot generation.
4. No double booking.
5. Auto-confirmed appointments.
6. Notification job creation.
7. Receptionist dashboard for today’s appointments.
8. Manual booking for receptionist/admin.
9. Cancel/reschedule with rules.
10. Check-in/check-out/complete/no-show.
11. Rewards earning and reset at no-show threshold.
12. Review submission after completion.
13. Basic reports.
14. Audit logs.
15. CSV export.

If time is short, prioritize:

1. Authentication.
2. Admin configuration.
3. Booking engine.
4. Appointment management.
5. Notifications.
6. Rewards/no-show handling.
7. Reports and reviews.

---

## 26. Suggested Prompting Rules for Future AI Sessions

When asking AI to build or revise code, start with:

```text
Use glambook_ai_build_blueprint.md and glambook_schema_sql.txt as the source of truth. Do not use the old technical blueprint or old implementation plan unless I explicitly ask. Follow the current schema exactly and do not invent new tables.
```

When asking for a module, include:

```text
Build only this module first. Use the exact table names and fields from the schema. Keep it simple and compatible with PHP + MySQL shared hosting.
```

When asking for code changes, include:

```text
Before changing the schema, tell me why the current schema cannot support the requirement. Do not assume schema changes are allowed.
```

---

## 27. Final Build Philosophy

This system should be clean, operational, and realistic for a student/capstone-level PHP + MySQL implementation.

Prioritize:

- correctness over sophistication,
- clear rules over clever automation,
- stable operations over advanced features,
- schema alignment over theoretical improvements,
- simple admin-configurable settings over hardcoded values,
- auditability for dispute-prone actions,
- readable PHP/MySQL logic that can be maintained.

The system does not need to be enterprise-grade. It needs to work cleanly, follow the approved paper, match the schema, and avoid resurrecting outdated patch rules from old documents.
