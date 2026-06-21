INSERT INTO system_settings (setting_key, setting_value, setting_description)
VALUES
('staff_checkin_window_hours', '5', 'Number of hours before scheduled appointment start when staff can check in a confirmed appointment.'),
('staff_no_show_after_minutes', '0', 'Number of minutes after scheduled appointment start before staff can mark a confirmed appointment as No-Show.')
ON DUPLICATE KEY UPDATE setting_description = VALUES(setting_description);
