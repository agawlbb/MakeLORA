<?php
declare(strict_types=1);
define('MAKELORA_DEVICE_API',true);
define('MAKELORA_WORK_TASK',true);
require dirname(__DIR__).'/src/bootstrap.php';
require dirname(__DIR__).'/src/generation.php';
require_once dirname(__DIR__).'/src/pending-work.php';
if (in_array('--check', $argv, true)) {
    query('SELECT retry_enabled,retry_until,next_retry_at,retry_payload_key FROM makelora_generations LIMIT 0');
    query('SELECT id FROM makelora_generation_attempts LIMIT 0');
    query('SELECT generation_id FROM makelora_generation_recipes LIMIT 0');
    retryPayloadDirectory();recipeDirectory();
    echo "Generation retry schema and private storage available.\n";
    exit;
}
try {
    runPendingWork();
    $next=nextPendingWork();releaseDatabaseConnection();
    echo json_encode(['next'=>$next],JSON_THROW_ON_ERROR)."\n";
} catch (Throwable $error) { error_log('MakeLORA pending work failed: '.get_class($error));exit(1); }
