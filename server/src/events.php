<?php
declare(strict_types=1);

// Notifications exist only for currently open PHP requests. There is no outbox
// or resident notification process. Fixed slots bound both sockets and workers.
function liveSocketPath(int $slot): string {
    global $config;
    return $config['private_session_directory'].'/live-'.$slot.'.sock';
}
function requestWorkSchedule(): void {
    global $config;
    if (defined('MAKELORA_WORK_TASK') || empty($config['private_session_directory'])) return;
    $directory=$config['private_session_directory'].'/work';
    if (!is_dir($directory) && !mkdir($directory,0700,true) && !is_dir($directory)) throw new RuntimeException('Scheduling storage unavailable.');
    $temporary=tempnam($directory,'.wake-');
    if ($temporary===false) throw new RuntimeException('Scheduling wake unavailable.');
    try {
        chmod($temporary,0600);
        if (file_put_contents($temporary,"1\n")!==2 || !rename($temporary,$directory.'/requested')) throw new RuntimeException('Scheduling wake failed.');
    } finally { if (is_file($temporary)) unlink($temporary); }
}
function notifyChange(string $topic): void {
    global $config;
    if (empty($config['private_session_directory'])) return;
    if (!in_array($topic,['gallery','datasets','access','configuration','scheduler'],true)) throw new LogicException('Unknown notification.');
    try {
        if ($topic==='scheduler') { requestWorkSchedule();return; }
        for ($slot=0;$slot<4;$slot++) {
            $path=liveSocketPath($slot);
            if (!file_exists($path)) continue;
            $socket=@stream_socket_client('udg://'.$path,$code,$message,0.05);
            if ($socket) { stream_set_blocking($socket,false);@fwrite($socket,$topic);fclose($socket); }
        }
    } catch (Throwable $error) {
        // An accepted provider request must not appear to fail because a
        // notification could not be delivered. Reconnection reads current state.
        error_log('MakeLORA request notification failed: '.get_class($error));
    }
}
function notifyDatabaseMutation(string $sql): void {
    static $topics=[],$registered=false;
    if (!preg_match('/^(?:INSERT INTO|UPDATE|DELETE FROM)\s+makelora_(generations|outputs|generation_attempts|generation_recipes|devices)\b/i',$sql,$match)) return;
    if ($match[1]==='devices') $topics['access']=true;
    else { $topics['gallery']=true;$topics['scheduler']=true; }
    if ($registered) return;
    $registered=true;
    register_shutdown_function(static function() use (&$topics): void {
        foreach (array_keys($topics) as $topic) notifyChange($topic);
    });
}
