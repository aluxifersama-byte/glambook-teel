CREATE DATABASE IF NOT EXISTS glambook_db
CHARACTER SET utf8mb4
COLLATE utf8mb4_unicode_ci;

USE glambook_db;

SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';
SET time_zone = '+08:00';
SET FOREIGN_KEY_CHECKS = 0;

DROP TABLE IF EXISTS system_settings;
DROP TABLE IF EXISTS rewards_ledger;
DROP TABLE IF EXISTS reviews;
DROP TABLE IF EXISTS audit_logs;
DROP TABLE IF EXISTS notification_jobs;
DROP TABLE IF EXISTS appointment_check_timing;
DROP TABLE IF EXISTS appointment_services;
DROP TABLE IF EXISTS appointments;
DROP TABLE IF EXISTS promos;
DROP TABLE IF EXISTS stylist_service_capabilities;
DROP TABLE IF EXISTS services;
DROP TABLE IF EXISTS salon_operating_hours;
DROP TABLE IF EXISTS stylist_working_hours;
DROP TABLE IF EXISTS stylist_profiles;
DROP TABLE IF EXISTS client_profiles;
DROP TABLE IF EXISTS users;

SET FOREIGN_KEY_CHECKS = 1;

CREATE TABLE users (
    user_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    phone_number VARCHAR(15) NOT NULL,
    email VARCHAR(120) NOT NULL,
    role ENUM('client', 'receptionist', 'stylist', 'admin') NOT NULL,
    google_id VARCHAR(255) NULL,
    auth_provider ENUM('local', 'google', 'hybrid') NOT NULL DEFAULT 'local',
    password_hash VARCHAR(255) NULL,
    must_change_password TINYINT(1) NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_users_phone_number (phone_number),
    UNIQUE KEY uq_users_email (email),
    UNIQUE KEY uq_users_google_id (google_id),
    KEY idx_users_role (role),
    KEY idx_users_active (is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE client_profiles (
    client_id INT UNSIGNED PRIMARY KEY,
    fname VARCHAR(120) NOT NULL,
    lname VARCHAR(120) NOT NULL,
    allergies_text TEXT NULL,
    allergies_consent TINYINT(1) NOT NULL DEFAULT 0,
    reward_points_balance INT NOT NULL DEFAULT 0,
    no_show_count INT NOT NULL DEFAULT 0 COMMENT 'Used for approved reward delinquency rule: reset at 2 no-shows.',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_client_profiles_user
        FOREIGN KEY (client_id) REFERENCES users(user_id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    KEY idx_client_profiles_name (lname, fname),
    KEY idx_client_profiles_no_show_count (no_show_count)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE stylist_profiles (
    stylist_id INT UNSIGNED PRIMARY KEY,
    display_name VARCHAR(80) NOT NULL,
    level ENUM('Junior', 'Senior') NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_stylist_profiles_user
        FOREIGN KEY (stylist_id) REFERENCES users(user_id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    KEY idx_stylist_profiles_display_name (display_name),
    KEY idx_stylist_profiles_active (is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE stylist_working_hours (
    working_hours_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    stylist_id INT UNSIGNED NOT NULL,
    day_of_week ENUM('Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun') NOT NULL,
    start_time TIME NOT NULL,
    end_time TIME NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    CONSTRAINT fk_stylist_working_hours_stylist
        FOREIGN KEY (stylist_id) REFERENCES stylist_profiles(stylist_id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    KEY idx_swh_stylist_day (stylist_id, day_of_week),
    KEY idx_swh_active (is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE salon_operating_hours (
    operating_hours_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    day_of_week ENUM('Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun') NOT NULL,
    start_time TIME NOT NULL,
    end_time TIME NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    UNIQUE KEY uq_soh_day (day_of_week),
    KEY idx_soh_active (is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE services (
    service_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    service_name VARCHAR(120) NOT NULL,
    estimated_duration_minutes INT UNSIGNED NOT NULL,
    reward_points INT NOT NULL DEFAULT 0 COMMENT 'Needed so completed appointments can calculate earned points without hardcoding.',
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_services_name (service_name),
    KEY idx_services_active (is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE stylist_service_capabilities (
    stylist_id INT UNSIGNED NOT NULL,
    service_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (stylist_id, service_id),
    CONSTRAINT fk_ssc_stylist
        FOREIGN KEY (stylist_id) REFERENCES stylist_profiles(stylist_id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_ssc_service
        FOREIGN KEY (service_id) REFERENCES services(service_id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    KEY idx_ssc_service (service_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE promos (
    promo_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    promo_name VARCHAR(120) NOT NULL,
    description TEXT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_promos_name (promo_name),
    KEY idx_promos_active (is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE appointments (
    appointment_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    client_id INT UNSIGNED NOT NULL,
    stylist_id INT UNSIGNED NOT NULL,
    appointment_date DATE NOT NULL,
    start_time TIME NOT NULL,
    end_time TIME NOT NULL,
    buffer_minutes INT UNSIGNED NOT NULL DEFAULT 10,
    status ENUM('Confirmed', 'Cancelled', 'Checked-In', 'Checked-Out', 'Completed', 'No-Show') NOT NULL DEFAULT 'Confirmed',
    cancellation_reason TEXT NULL COMMENT 'Required when status is Cancelled. Also used for manual stylist-unavailability handling.',
    promo_tag_id INT UNSIGNED NULL,
    created_by ENUM('client', 'receptionist', 'admin') NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_appointments_client
        FOREIGN KEY (client_id) REFERENCES client_profiles(client_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_appointments_stylist
        FOREIGN KEY (stylist_id) REFERENCES stylist_profiles(stylist_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_appointments_promo
        FOREIGN KEY (promo_tag_id) REFERENCES promos(promo_id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    KEY idx_appointments_stylist_date (stylist_id, appointment_date),
    KEY idx_appointments_client (client_id),
    KEY idx_appointments_status (status),
    KEY idx_appointments_date_time (appointment_date, start_time, end_time),
    KEY idx_appointments_promo (promo_tag_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE appointment_services (
    appointment_id INT UNSIGNED NOT NULL,
    service_id INT UNSIGNED NOT NULL,
    service_duration_minutes INT UNSIGNED NOT NULL,
    PRIMARY KEY (appointment_id, service_id),
    CONSTRAINT fk_appointment_services_appointment
        FOREIGN KEY (appointment_id) REFERENCES appointments(appointment_id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_appointment_services_service
        FOREIGN KEY (service_id) REFERENCES services(service_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    KEY idx_aps_service (service_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE appointment_check_timing (
    appointment_id INT UNSIGNED PRIMARY KEY,
    check_in_time DATETIME NULL,
    check_out_time DATETIME NULL,
    CONSTRAINT fk_act_appointment
        FOREIGN KEY (appointment_id) REFERENCES appointments(appointment_id)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE notification_jobs (
    notification_job_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    recipient_value VARCHAR(120) NOT NULL,
    channel ENUM('sms', 'email') NOT NULL,
    appointment_id INT UNSIGNED NOT NULL,
    message_type ENUM('confirmation', 'reminder_24h', 'reminder_1h', 'cancel', 'reschedule') NOT NULL,
    message_body TEXT NULL COMMENT 'For troubleshooting sent/failed notifications.',
    scheduled_time DATETIME NOT NULL,
    status ENUM('scheduled', 'sent', 'cancelled', 'failed') NOT NULL DEFAULT 'scheduled',
    sent_at DATETIME NULL,
    failed_reason TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_notification_jobs_appointment
        FOREIGN KEY (appointment_id) REFERENCES appointments(appointment_id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    KEY idx_ntf_appointment (appointment_id),
    KEY idx_ntf_due (status, scheduled_time),
    KEY idx_ntf_channel (channel),
    KEY idx_ntf_type (message_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE audit_logs (
    audit_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    action_type VARCHAR(40) NOT NULL,
    entity_type VARCHAR(40) NOT NULL,
    entity_id INT UNSIGNED NOT NULL,
    old_value TEXT NULL,
    new_value TEXT NULL,
    timestamp DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_audit_logs_user
        FOREIGN KEY (user_id) REFERENCES users(user_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    KEY idx_audit_user (user_id),
    KEY idx_audit_entity (entity_type, entity_id),
    KEY idx_audit_timestamp (timestamp),
    KEY idx_audit_action (action_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE reviews (
    review_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    appointment_id INT UNSIGNED NOT NULL,
    stylist_id INT UNSIGNED NOT NULL,
    client_id INT UNSIGNED NOT NULL,
    rating TINYINT UNSIGNED NOT NULL,
    comment TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    is_visible TINYINT(1) NOT NULL DEFAULT 1,
    CONSTRAINT fk_reviews_appointment
        FOREIGN KEY (appointment_id) REFERENCES appointments(appointment_id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_reviews_stylist
        FOREIGN KEY (stylist_id) REFERENCES stylist_profiles(stylist_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_reviews_client
        FOREIGN KEY (client_id) REFERENCES client_profiles(client_id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    UNIQUE KEY uq_reviews_appointment (appointment_id),
    KEY idx_reviews_stylist (stylist_id),
    KEY idx_reviews_client (client_id),
    KEY idx_reviews_visible (is_visible),
    KEY idx_reviews_rating (rating)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE rewards_ledger (
    ledger_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    client_id INT UNSIGNED NOT NULL,
    points_change INT NOT NULL,
    reason ENUM('earned', 'redeemed', 'reset') NOT NULL,
    related_appointment_id INT UNSIGNED NULL,
    created_by ENUM('system', 'receptionist', 'admin') NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_rewards_ledger_client
        FOREIGN KEY (client_id) REFERENCES client_profiles(client_id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_rewards_ledger_appointment
        FOREIGN KEY (related_appointment_id) REFERENCES appointments(appointment_id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    KEY idx_rld_client (client_id),
    KEY idx_rld_appointment (related_appointment_id),
    KEY idx_rld_created_at (created_at),
    KEY idx_rld_reason (reason)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE system_settings (
    setting_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    setting_key VARCHAR(100) NOT NULL,
    setting_value TEXT NOT NULL,
    setting_description VARCHAR(255) NULL,
    updated_by_user_id INT UNSIGNED NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_system_settings_updated_by
        FOREIGN KEY (updated_by_user_id) REFERENCES users(user_id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    UNIQUE KEY uq_system_settings_key (setting_key),
    KEY idx_system_settings_updated_by (updated_by_user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO salon_operating_hours (day_of_week, start_time, end_time, is_active) VALUES
('Mon', '10:00:00', '21:00:00', 1),
('Tue', '10:00:00', '21:00:00', 1),
('Wed', '10:00:00', '21:00:00', 1),
('Thu', '10:00:00', '21:00:00', 1),
('Fri', '10:00:00', '21:00:00', 1),
('Sat', '10:00:00', '21:00:00', 1),
('Sun', '10:00:00', '21:00:00', 1);

INSERT INTO system_settings 
(setting_key, setting_value, setting_description)
VALUES
('booking_window_days', '30', 'Maximum number of days ahead a client can book an appointment.'),
('same_day_cutoff_hours', '3', 'Minimum required lead time for same-day bookings.'),
('minimum_lead_time_hours', '1', 'Absolute minimum lead time before an appointment can be booked.'),
('client_cancel_reschedule_hours', '48', 'Minimum number of hours before appointment start for client self-service cancellation or rescheduling.'),
('default_buffer_minutes', '10', 'Default buffer time added between appointments.'),
('no_show_reset_threshold', '2', 'Number of no-show records that triggers reward points reset.'),
('staff_checkin_window_hours', '5', 'Number of hours before scheduled appointment start when staff can check in a confirmed appointment.'),
('staff_no_show_after_minutes', '0', 'Number of minutes after scheduled appointment start before staff can mark a confirmed appointment as No-Show.'),
('auto_no_show_enabled', '1', 'Enables or disables automatic no-show processing for confirmed appointments that pass the grace period.'),
('auto_no_show_grace_minutes', '15', 'Number of minutes after the scheduled appointment start time before a confirmed appointment is automatically marked as No-Show.'),
('reminder_24h_enabled', '1', 'Enables the 24-hour appointment reminder notification.'),
('reminder_1h_enabled', '1', 'Enables the 1-hour appointment reminder notification.'),
('notification_sms_enabled', '1', 'Enables SMS notifications.'),
('notification_email_enabled', '1', 'Enables email notifications.'),
('sms_provider_name', 'Twilio', 'SMS provider used for OTP and appointment notifications.'),
('email_provider_name', 'SMTP', 'Email delivery method or provider used for email notifications.'),
('cancel_reschedule_restricted_message', 'Since this appointment is less than 48 hours away, this appointment can no longer be cancelled or rescheduled. Please contact us at 09161547585, 11:00 AM–9:00 PM.', 'Message shown when client cancellation or rescheduling is blocked by the 48-hour rule.'),
('late_arrival_disclaimer', 'Late arrivals may result in walk-ins being accommodated first. You may be served once your preferred stylist becomes available or by another available stylist at staff discretion.', 'Policy message shown to clients regarding late arrivals.'),
('booking_policy_message', 'Please review your selected service, stylist, date, and time before confirming your appointment.', 'General reminder shown before appointment confirmation.');

-- =========================================================
-- Application Logic Notes
-- =========================================================
-- 1. Prevent overlapping appointments in PHP using stylist_id + appointment_date + time range validation.
-- 2. Enforce booking_window_days, same_day_cutoff_hours, and minimum_lead_time_hours in PHP.
-- 3. Clients may cancel/reschedule only when appointment is more than client_cancel_reschedule_hours away.
-- 4. Marking Completed should award rewards and create a rewards_ledger entry.
-- 5. Marking No-Show should increment client_profiles.no_show_count.
-- 6. When no_show_count reaches no_show_reset_threshold, reset reward_points_balance to 0 and create a rewards_ledger reset entry.
-- 7. Staff should manually cancel/reschedule appointments affected by stylist unavailability.
-- 8. Outdated scheduled notification_jobs must be cancelled when appointments are cancelled or rescheduled.
