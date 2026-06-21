USE glambook_db;

SET time_zone = '+08:00';

START TRANSACTION;

-- =========================================================
-- GlamBook Demo Seed Data
-- For local XAMPP/phpMyAdmin testing and school defense demo.
-- Import database/schema.sql first, then import this file.
-- All demo accounts use this password: password123
-- Hash was generated with PHP password_hash('password123', PASSWORD_BCRYPT).
-- =========================================================

-- =========================================================
-- Users
-- =========================================================
INSERT INTO users
(user_id, phone_number, email, role, google_id, auth_provider, password_hash, must_change_password, is_active)
VALUES
(1, '09170000001', 'admin@glambook.test', 'admin', NULL, 'local', '$2y$10$5qUFB8dDA356w5OztCibEe8JqZgHvvCDZqC5oZ2wL.iAIBXK3ygvO', 0, 1),
(2, '09170000002', 'reception@glambook.test', 'receptionist', NULL, 'local', '$2y$10$5qUFB8dDA356w5OztCibEe8JqZgHvvCDZqC5oZ2wL.iAIBXK3ygvO', 0, 1),
(3, '09170000003', 'mia.stylist@glambook.test', 'stylist', NULL, 'local', '$2y$10$5qUFB8dDA356w5OztCibEe8JqZgHvvCDZqC5oZ2wL.iAIBXK3ygvO', 0, 1),
(4, '09170000004', 'anne.stylist@glambook.test', 'stylist', NULL, 'local', '$2y$10$5qUFB8dDA356w5OztCibEe8JqZgHvvCDZqC5oZ2wL.iAIBXK3ygvO', 0, 1),
(5, '09170000005', 'joel.stylist@glambook.test', 'stylist', NULL, 'local', '$2y$10$5qUFB8dDA356w5OztCibEe8JqZgHvvCDZqC5oZ2wL.iAIBXK3ygvO', 0, 1),
(6, '09171234501', 'maria.santos@example.test', 'client', NULL, 'local', '$2y$10$5qUFB8dDA356w5OztCibEe8JqZgHvvCDZqC5oZ2wL.iAIBXK3ygvO', 0, 1),
(7, '09171234502', 'camille.reyes@example.test', 'client', NULL, 'local', '$2y$10$5qUFB8dDA356w5OztCibEe8JqZgHvvCDZqC5oZ2wL.iAIBXK3ygvO', 0, 1),
(8, '09171234503', 'joana.cruz@example.test', 'client', NULL, 'local', '$2y$10$5qUFB8dDA356w5OztCibEe8JqZgHvvCDZqC5oZ2wL.iAIBXK3ygvO', 0, 1),
(9, '09171234504', 'erika.lim@example.test', 'client', NULL, 'local', '$2y$10$5qUFB8dDA356w5OztCibEe8JqZgHvvCDZqC5oZ2wL.iAIBXK3ygvO', 0, 1),
(10, '09171234505', 'bea.garcia@example.test', 'client', NULL, 'local', '$2y$10$5qUFB8dDA356w5OztCibEe8JqZgHvvCDZqC5oZ2wL.iAIBXK3ygvO', 0, 1),
(11, '09171234506', 'nina.dizon@example.test', 'client', NULL, 'local', '$2y$10$5qUFB8dDA356w5OztCibEe8JqZgHvvCDZqC5oZ2wL.iAIBXK3ygvO', 0, 1),
(12, '09171234507', 'tricia.mendoza@example.test', 'client', NULL, 'local', '$2y$10$5qUFB8dDA356w5OztCibEe8JqZgHvvCDZqC5oZ2wL.iAIBXK3ygvO', 0, 1),
(13, '09171234508', 'alyssa.navarro@example.test', 'client', NULL, 'local', '$2y$10$5qUFB8dDA356w5OztCibEe8JqZgHvvCDZqC5oZ2wL.iAIBXK3ygvO', 0, 1);

-- =========================================================
-- Client Profiles
-- =========================================================
INSERT INTO client_profiles
(client_id, fname, lname, allergies_text, allergies_consent, reward_points_balance, no_show_count)
VALUES
(6, 'Maria', 'Santos', 'Sensitive scalp; avoid strong bleach when possible.', 1, 95, 0),
(7, 'Camille', 'Reyes', NULL, 0, 35, 0),
(8, 'Joana', 'Cruz', 'Mild fragrance sensitivity.', 1, 0, 2),
(9, 'Erika', 'Lim', NULL, 0, 70, 0),
(10, 'Bea', 'Garcia', 'Allergic to some hair dyes; patch test required.', 1, 0, 1),
(11, 'Nina', 'Dizon', NULL, 0, 0, 0),
(12, 'Tricia', 'Mendoza', 'Prefers sulfate-free products.', 1, 0, 0),
(13, 'Alyssa', 'Navarro', NULL, 0, 0, 0);

-- =========================================================
-- Stylist Profiles
-- =========================================================
INSERT INTO stylist_profiles
(stylist_id, display_name, level, is_active)
VALUES
(3, 'Mia - Junior Stylist', 'Junior', 1),
(4, 'Anne - Senior Stylist', 'Senior', 1),
(5, 'Joel - Senior Stylist', 'Senior', 1);

-- =========================================================
-- Services
-- =========================================================
INSERT INTO services
(service_id, service_name, estimated_duration_minutes, reward_points, is_active)
VALUES
(1, 'Haircut', 30, 10, 1),
(2, 'Hair Color', 120, 50, 1),
(3, 'Hair Treatment', 60, 35, 1),
(4, 'Rebond', 180, 100, 1),
(5, 'C5 Volume Rebond', 180, 120, 1),
(6, 'Perming', 120, 80, 1),
(7, 'Hair Spa', 60, 25, 1),
(8, 'Keratin Treatment', 120, 70, 1);

-- =========================================================
-- Stylist Service Capabilities
-- =========================================================
INSERT INTO stylist_service_capabilities
(stylist_id, service_id)
VALUES
(3, 1),
(3, 3),
(3, 7),
(4, 1),
(4, 2),
(4, 3),
(4, 4),
(4, 7),
(4, 8),
(5, 1),
(5, 2),
(5, 3),
(5, 4),
(5, 5),
(5, 6),
(5, 7),
(5, 8);

-- =========================================================
-- Stylist Working Hours
-- Salon operating hours from schema.sql are 10:00 to 21:00.
-- =========================================================
INSERT INTO stylist_working_hours
(stylist_id, day_of_week, start_time, end_time, is_active)
VALUES
(3, 'Mon', '10:00:00', '18:00:00', 1),
(3, 'Tue', '10:00:00', '18:00:00', 1),
(3, 'Wed', '10:00:00', '18:00:00', 1),
(3, 'Thu', '10:00:00', '18:00:00', 1),
(3, 'Fri', '10:00:00', '18:00:00', 1),
(3, 'Sat', '10:00:00', '16:00:00', 1),
(4, 'Mon', '11:00:00', '20:00:00', 1),
(4, 'Tue', '11:00:00', '20:00:00', 1),
(4, 'Wed', '11:00:00', '20:00:00', 1),
(4, 'Thu', '11:00:00', '20:00:00', 1),
(4, 'Fri', '11:00:00', '20:00:00', 1),
(4, 'Sat', '11:00:00', '20:00:00', 1),
(4, 'Sun', '11:00:00', '19:00:00', 1),
(5, 'Mon', '12:00:00', '21:00:00', 1),
(5, 'Tue', '10:00:00', '19:00:00', 1),
(5, 'Wed', '10:00:00', '21:00:00', 1),
(5, 'Fri', '12:00:00', '21:00:00', 1),
(5, 'Sat', '10:00:00', '19:00:00', 1),
(5, 'Sun', '10:00:00', '19:00:00', 1);

-- =========================================================
-- Promos
-- =========================================================
INSERT INTO promos
(promo_id, promo_name, description, is_active)
VALUES
(1, 'New Client Welcome Promo', 'Introductory salon promo for first-time GlamBook clients.', 1),
(2, 'Hair Treatment Bundle', 'Bundle promo for treatment and hair spa services.', 1),
(3, 'Rebond Care Promo', 'Care package promo for rebond and keratin services.', 1);

-- =========================================================
-- Appointments
-- Demo "today" is 2026-05-20.
-- Times include the default 10-minute buffer in the end_time.
-- Appointments for the same stylist do not overlap.
-- =========================================================
INSERT INTO appointments
(appointment_id, client_id, stylist_id, appointment_date, start_time, end_time, buffer_minutes, status, cancellation_reason, promo_tag_id, created_by)
VALUES
(1, 10, 3, '2026-05-20', '10:00:00', '10:40:00', 10, 'Confirmed', NULL, 1, 'client'),
(2, 11, 4, '2026-05-20', '11:00:00', '13:10:00', 10, 'Confirmed', NULL, 1, 'receptionist'),
(3, 12, 5, '2026-05-20', '14:00:00', '15:10:00', 10, 'Checked-In', NULL, 2, 'client'),
(4, 13, 4, '2026-05-20', '15:00:00', '16:40:00', 10, 'Checked-Out', NULL, 2, 'receptionist'),
(5, 6, 5, '2026-05-19', '10:00:00', '12:40:00', 10, 'Completed', NULL, 1, 'client'),
(6, 7, 4, '2026-05-18', '13:00:00', '14:40:00', 10, 'Completed', NULL, 2, 'receptionist'),
(7, 8, 5, '2026-05-17', '11:00:00', '14:10:00', 10, 'Completed', NULL, 3, 'client'),
(8, 6, 3, '2026-05-15', '10:00:00', '11:40:00', 10, 'Completed', NULL, 2, 'receptionist'),
(9, 9, 4, '2026-05-14', '11:00:00', '13:10:00', 10, 'Completed', NULL, 3, 'client'),
(10, 11, 5, '2026-05-23', '17:00:00', '20:10:00', 10, 'Cancelled', 'Client requested to cancel due to family schedule conflict.', 3, 'client'),
(11, 8, 3, '2026-05-19', '16:00:00', '16:40:00', 10, 'No-Show', NULL, NULL, 'receptionist'),
(12, 12, 5, '2026-05-22', '10:00:00', '13:10:00', 10, 'Confirmed', NULL, 3, 'client');

-- =========================================================
-- Appointment Services
-- service_duration_minutes copies the service duration at booking time.
-- =========================================================
INSERT INTO appointment_services
(appointment_id, service_id, service_duration_minutes)
VALUES
(1, 1, 30),
(2, 2, 120),
(3, 7, 60),
(4, 3, 60),
(4, 1, 30),
(5, 2, 120),
(5, 1, 30),
(6, 3, 60),
(6, 1, 30),
(7, 4, 180),
(8, 3, 60),
(8, 1, 30),
(9, 8, 120),
(10, 5, 180),
(11, 1, 30),
(12, 6, 120),
(12, 3, 60);

-- =========================================================
-- Appointment Check Timing
-- =========================================================
INSERT INTO appointment_check_timing
(appointment_id, check_in_time, check_out_time)
VALUES
(3, '2026-05-20 13:56:00', NULL),
(4, '2026-05-20 14:58:00', '2026-05-20 16:25:00'),
(5, '2026-05-19 09:55:00', '2026-05-19 12:30:00'),
(6, '2026-05-18 12:57:00', '2026-05-18 14:30:00'),
(7, '2026-05-17 10:54:00', '2026-05-17 14:02:00'),
(8, '2026-05-15 09:58:00', '2026-05-15 11:25:00'),
(9, '2026-05-14 10:59:00', '2026-05-14 13:00:00');

-- =========================================================
-- Rewards Ledger
-- These entries support demo reward balances in client_profiles.
-- =========================================================
INSERT INTO rewards_ledger
(ledger_id, client_id, points_change, reason, related_appointment_id, created_by, created_at)
VALUES
(1, 6, 60, 'earned', 5, 'system', '2026-05-19 12:35:00'),
(2, 7, 45, 'earned', 6, 'system', '2026-05-18 14:35:00'),
(3, 8, 100, 'earned', 7, 'system', '2026-05-17 14:05:00'),
(4, 6, 45, 'earned', 8, 'system', '2026-05-15 11:30:00'),
(5, 9, 70, 'earned', 9, 'system', '2026-05-14 13:05:00'),
(6, 6, -10, 'redeemed', NULL, 'receptionist', '2026-05-20 09:30:00'),
(7, 8, -100, 'reset', 11, 'system', '2026-05-19 16:45:00'),
(8, 7, -10, 'redeemed', NULL, 'receptionist', '2026-05-20 10:15:00');

-- =========================================================
-- Reviews
-- Reviews are only for completed appointments.
-- =========================================================
INSERT INTO reviews
(review_id, appointment_id, stylist_id, client_id, rating, comment, created_at, is_visible)
VALUES
(1, 5, 5, 6, 5, 'Loved the color result and the stylist explained the aftercare clearly.', '2026-05-19 18:15:00', 1),
(2, 6, 4, 7, 4, 'Clean service and friendly staff. The haircut looked neat.', '2026-05-18 19:10:00', 1),
(3, 7, 5, 8, 5, 'Very smooth rebond result. The appointment took time but was worth it.', '2026-05-17 18:30:00', 1),
(4, 9, 4, 9, 4, 'Keratin treatment made my hair easier to manage.', '2026-05-14 18:00:00', 1);

-- =========================================================
-- Notification Jobs
-- Demo records only. No real SMS or email is sent by this seed file.
-- =========================================================
INSERT INTO notification_jobs
(notification_job_id, recipient_value, channel, appointment_id, message_type, message_body, scheduled_time, status, sent_at, failed_reason)
VALUES
(1, '09171234505', 'sms', 1, 'confirmation', 'GlamBook demo: Your haircut appointment is confirmed for 2026-05-20 10:00 AM.', '2026-05-20 09:00:00', 'sent', '2026-05-20 09:00:30', NULL),
(2, 'bea.garcia@example.test', 'email', 1, 'reminder_1h', 'GlamBook demo: Reminder for your appointment today at 10:00 AM.', '2026-05-20 09:00:00', 'sent', '2026-05-20 09:00:35', NULL),
(3, '09171234506', 'sms', 2, 'confirmation', 'GlamBook demo: Your hair color appointment is confirmed for 2026-05-20 11:00 AM.', '2026-05-20 08:30:00', 'sent', '2026-05-20 08:30:25', NULL),
(4, 'tricia.mendoza@example.test', 'email', 12, 'reminder_24h', 'GlamBook demo: Reminder for your appointment tomorrow at 10:00 AM.', '2026-05-21 10:00:00', 'scheduled', NULL, NULL),
(5, '09171234507', 'sms', 12, 'reminder_1h', 'GlamBook demo: Reminder for your appointment in 1 hour.', '2026-05-22 09:00:00', 'scheduled', NULL, NULL),
(6, '09171234506', 'sms', 10, 'cancel', 'GlamBook demo: Your cancelled appointment has been recorded.', '2026-05-20 12:00:00', 'sent', '2026-05-20 12:00:20', NULL),
(7, 'nina.dizon@example.test', 'email', 10, 'reminder_24h', 'GlamBook demo: Old reminder cancelled because the appointment was cancelled.', '2026-05-22 17:00:00', 'cancelled', NULL, NULL),
(8, '09171234508', 'sms', 4, 'confirmation', 'GlamBook demo: Confirmation message failed for testing.', '2026-05-20 13:00:00', 'failed', NULL, 'Demo provider timeout.'),
(9, 'tricia.mendoza@example.test', 'email', 12, 'reschedule', 'GlamBook demo: Your appointment was rescheduled to 2026-05-22 10:00 AM.', '2026-05-20 16:00:00', 'sent', '2026-05-20 16:00:25', NULL);

-- =========================================================
-- Audit Logs
-- Demo examples of important system actions.
-- =========================================================
INSERT INTO audit_logs
(audit_id, user_id, action_type, entity_type, entity_id, old_value, new_value, timestamp)
VALUES
(1, 10, 'booking_created', 'appointments', 1, NULL, '{"status":"Confirmed","stylist_id":3,"appointment_date":"2026-05-20","start_time":"10:00:00"}', '2026-05-19 08:30:00'),
(2, 2, 'booking_created', 'appointments', 2, NULL, '{"status":"Confirmed","stylist_id":4,"appointment_date":"2026-05-20","start_time":"11:00:00"}', '2026-05-19 09:00:00'),
(3, 11, 'appointment_cancelled', 'appointments', 10, '{"status":"Confirmed"}', '{"status":"Cancelled","reason":"Client requested to cancel due to family schedule conflict."}', '2026-05-20 11:55:00'),
(4, 2, 'status_update', 'appointments', 3, '{"status":"Confirmed"}', '{"status":"Checked-In","check_in_time":"2026-05-20 13:56:00"}', '2026-05-20 13:56:00'),
(5, 2, 'status_update', 'appointments', 4, '{"status":"Checked-In"}', '{"status":"Checked-Out","check_out_time":"2026-05-20 16:25:00"}', '2026-05-20 16:25:00'),
(6, 2, 'reward_earned', 'rewards_ledger', 1, NULL, '{"client_id":6,"points_change":60,"appointment_id":5}', '2026-05-19 12:35:00'),
(7, 2, 'reward_redeemed', 'rewards_ledger', 6, '{"client_id":6,"reward_points_balance":105}', '{"client_id":6,"points_change":-10,"reward_points_balance":95}', '2026-05-20 09:30:00'),
(8, 2, 'reward_reset', 'rewards_ledger', 7, '{"client_id":8,"reward_points_balance":100,"no_show_count":1}', '{"client_id":8,"reward_points_balance":0,"no_show_count":2}', '2026-05-19 16:45:00'),
(9, 1, 'promo_update', 'promos', 3, '{"promo_name":"Rebond Promo"}', '{"promo_name":"Rebond Care Promo","is_active":1}', '2026-05-18 15:20:00'),
(10, 1, 'setting_update', 'system_settings', 5, '{"default_buffer_minutes":"15"}', '{"default_buffer_minutes":"10"}', '2026-05-18 15:30:00');

COMMIT;
