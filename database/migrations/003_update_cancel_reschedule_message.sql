INSERT INTO system_settings (setting_key, setting_value, setting_description)
VALUES
(
  'cancel_reschedule_restricted_message',
  'Since this appointment is less than 48 hours away, this appointment can no longer be cancelled or rescheduled. Please contact us at 09161547585, 11:00 AM–9:00 PM.',
  'Message shown when client cancellation or rescheduling is blocked by the 48-hour rule.'
)
ON DUPLICATE KEY UPDATE
  setting_value = VALUES(setting_value),
  setting_description = VALUES(setting_description);
