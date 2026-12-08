<?php
declare(strict_types=1);
define('MAKELORA_DEVICE_API',true);
require dirname(__DIR__).'/src/bootstrap.php';
require dirname(__DIR__).'/src/filebeans.php';
require dirname(__DIR__).'/src/event-service.php';
if (!extension_loaded('pcntl') || !extension_loaded('posix')) throw new RuntimeException('The event service requires PHP pcntl and posix extensions.');
if (in_array('--check',$argv,true)) {
    query('SELECT next_check_at,recovery_count,manual_check_at FROM makelora_generations LIMIT 0');
    eventDirectory();releaseDatabaseConnection();
    echo "Event service runtime, schema and private outbox available.\n";
    exit;
}
(new MakeLORAEventService())->run($config['event_listen'] ?? '0.0.0.0:8091');
