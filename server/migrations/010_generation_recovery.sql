ALTER TABLE makelora_generations
 ADD COLUMN recovery_count INT UNSIGNED NOT NULL DEFAULT 0,
 ADD COLUMN manual_check_at DATETIME NULL,
 ADD INDEX recovery_due (next_check_at);
UPDATE makelora_generations SET next_check_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 5 MINUTE)
 WHERE provider_id IS NOT NULL AND status NOT IN ('succeeded','failed','canceled','retry_expired','retry_canceled');
UPDATE makelora_generations SET next_retry_at=NULL WHERE provider_id IS NOT NULL;
