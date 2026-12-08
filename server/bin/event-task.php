<?php
declare(strict_types=1);
// Short-lived operations keep blocking PDO/cURL out of the socket event loop.
define('MAKELORA_DEVICE_API',true);
require dirname(__DIR__).'/src/bootstrap.php';
require dirname(__DIR__).'/src/generation.php';
require_once dirname(__DIR__).'/src/datasets.php';
require dirname(__DIR__).'/src/device-auth.php';
require dirname(__DIR__).'/src/event-work.php';
try {
    $input=json_decode(stream_get_contents(STDIN,16385),true,8,JSON_THROW_ON_ERROR);
    if (!is_array($input)) throw new InvalidArgumentException('Invalid task.');
    $reply=match ($input['task'] ?? '') {
        'authenticate'=>eventAuthenticate($input),
        'metadata'=>['ok'=>true,'next'=>nextEventWork(),'devices'=>query("SELECT id FROM makelora_devices WHERE status='active'")->fetchAll(PDO::FETCH_COLUMN)],
        'work'=>eventRunWork(),
        'datasets'=>eventSyncDatasets(),
        default=>throw new InvalidArgumentException('Unknown task.'),
    };
    releaseDatabaseConnection();
    echo json_encode($reply,JSON_THROW_ON_ERROR)."\n";
} catch (Throwable $error) {
    error_log('MakeLORA event task failed: '.get_class($error));
    echo '{"ok":false}'."\n";
    exit(1);
}
function eventAuthenticate(array $input): array {
    $device=deviceCredential($input['authorization'] ?? '');
    if (!$device || $device['status']!=='active') return ['ok'=>true,'authorized'=>false];
    return ['ok'=>true,'authorized'=>true,'device'=>$device['id']];
}
function eventRunWork(): array { runEventWork();return ['ok'=>true]; }
function eventSyncDatasets(): array { syncDatasetExports();return ['ok'=>true]; }
