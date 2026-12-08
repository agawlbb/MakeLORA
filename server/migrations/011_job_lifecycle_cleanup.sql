-- Preserve historical records and uncertain provider outcomes. Never resubmit.
START TRANSACTION;
UPDATE makelora_generations SET next_retry_at=NULL,next_check_at=NULL,manual_check_at=NULL
 WHERE status IN ('succeeded','failed','canceled','retry_expired','retry_canceled');
UPDATE makelora_generations SET status='unconfirmed',next_retry_at=NULL,next_check_at=NULL,manual_check_at=NULL
 WHERE status='starting' AND dismissed_at IS NOT NULL AND provider_id IS NULL
 AND retry_enabled=0 AND retry_payload_key IS NULL AND created_at<DATE_SUB(UTC_TIMESTAMP(),INTERVAL 12 HOUR);
COMMIT;
