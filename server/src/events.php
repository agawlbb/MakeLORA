<?php
declare(strict_types=1);

// Coalesced, durable invalidations, not a second copy of application data.
// Five fixed filenames bound the outbox even while the service is stopped.
function eventDirectory(): string {
    global $config;
    $directory=$config['private_session_directory'].'/events';
    if (!is_dir($directory) && !mkdir($directory,0700,true) && !is_dir($directory)) throw new RuntimeException('Event outbox unavailable.');
    return $directory;
}
function eventSocketPath(): string {
    global $config;
    return $config['event_socket'] ?? $config['private_session_directory'].'/events.sock';
}
function notifyChange(string $topic): void {
    global $config;
    if (empty($config['private_session_directory'])) return; // isolated legacy fixtures
    if (!in_array($topic,['gallery','datasets','access','configuration','scheduler'],true)) throw new LogicException('Unknown event topic.');
    try {
        $path=eventDirectory().'/'.$topic;
        $temporary=$path.'.pending';
        $lock=fopen(eventDirectory().'/.lock','c');
        if (!$lock || !flock($lock,LOCK_EX)) throw new RuntimeException('Event lock unavailable.');
        try {
            if (file_put_contents($temporary,bin2hex(random_bytes(16)),LOCK_EX)!==32) throw new RuntimeException('Event write failed.');
            chmod($temporary,0600);
            if (!rename($temporary,$path)) throw new RuntimeException('Event publication failed.');
        } finally {
            if (is_file($temporary)) unlink($temporary);
            flock($lock,LOCK_UN);fclose($lock);
        }
        // A failed wake leaves the invalidation on disk for service recovery.
        $socket=@stream_socket_client('unix://'.eventSocketPath(),$code,$message,0.2);
        if ($socket) fclose($socket);
    } catch (Throwable $error) {
        // A notification failure must never turn an accepted paid request into
        // an apparent submission failure. Reconnect always reconciles state.
        error_log('MakeLORA event publication failed: '.get_class($error));
    }
}
function pendingChanges(): array {
    $pending=[];
    $lock=fopen(eventDirectory().'/.lock','c');
    if (!$lock || !flock($lock,LOCK_EX)) throw new RuntimeException('Event lock unavailable.');
    try {
        foreach (['gallery','datasets','access','configuration','scheduler'] as $topic) {
            $path=eventDirectory().'/'.$topic;
            // Recover a publisher interrupted between writing and renaming.
            if (is_file($path.'.pending')) {
                if (preg_match('/^[a-f0-9]{32}$/D',file_get_contents($path.'.pending'))) rename($path.'.pending',$path);
                else unlink($path.'.pending');
            }
            if (is_file($path)) $pending[$topic]=file_get_contents($path);
        }
    } finally { flock($lock,LOCK_UN);fclose($lock); }
    return $pending;
}
function acknowledgeChanges(array $pending): void {
    $lock=fopen(eventDirectory().'/.lock','c');
    if (!$lock || !flock($lock,LOCK_EX)) throw new RuntimeException('Event lock unavailable.');
    try {
        foreach ($pending as $topic=>$value) {
            $path=eventDirectory().'/'.$topic;
            if (is_file($path) && file_get_contents($path)===$value) unlink($path);
        }
    } finally { flock($lock,LOCK_UN);fclose($lock); }
}
function notifyDatabaseMutation(string $sql): void {
    static $topics=[],$registered=false;
    if (!preg_match('/^(?:INSERT INTO|UPDATE|DELETE FROM)\s+makelora_(generations|outputs|generation_attempts|generation_recipes|devices)\b/i',$sql,$match)) return;
    $topics[$match[1]==='devices' ? 'access':'gallery']=true;
    $topics['scheduler']=true;
    if ($registered) return;
    $registered=true;
    register_shutdown_function(static function() use (&$topics): void {
        foreach (array_keys($topics) as $topic) notifyChange($topic);
    });
}
