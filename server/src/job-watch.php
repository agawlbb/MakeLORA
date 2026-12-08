<?php
declare(strict_types=1);

use Amp\TimeoutCancellation;
use Amp\Websocket\Client\WebsocketHandshake;
use Revolt\EventLoop;
use function Amp\async;
use function Amp\Websocket\Client\connect;

require_once __DIR__.'/pending-work.php';

function acquireLiveSlot(string $device): array {
    global $config;
    $deviceLock=fopen($config['private_session_directory'].'/live-device-'.hash('sha256',$device).'.lock','c');
    if (!$deviceLock || !flock($deviceLock,LOCK_EX|LOCK_NB)) { if ($deviceLock) fclose($deviceLock);fail('This device already has an open status request.',429); }
    for ($slot=0;$slot<4;$slot++) {
        $lock=fopen($config['private_session_directory'].'/live-slot-'.$slot.'.lock','c');
        if (!$lock) continue;
        if (!flock($lock,LOCK_EX|LOCK_NB)) { fclose($lock);continue; }
        $path=liveSocketPath($slot);
        if (file_exists($path)) unlink($path); // stale socket, protected by its slot lock
        if (strlen($path)>100) { fclose($lock);fclose($deviceLock);throw new RuntimeException('Private status socket path is too long.'); }
        $socket=stream_socket_server('udg://'.$path,$code,$message,STREAM_SERVER_BIND);
        if (!$socket) { fclose($lock);fclose($deviceLock);throw new RuntimeException('Status request socket unavailable.'); }
        chmod($path,0600);stream_set_blocking($socket,false);
        return [$lock,$deviceLock,$socket,$path];
    }
    fclose($deviceLock);header('Retry-After: 30');fail('Live status capacity is busy. Try again shortly.',503);
}
function watchGenerationIDs(): array {
    $raw=$_GET['ids'] ?? '';
    if (!is_string($raw) || strlen($raw)>6500) throw new InvalidArgumentException('Invalid generation list.');
    $ids=array_values(array_unique(explode(',',$raw)));
    if (count($ids)<1 || count($ids)>100) throw new InvalidArgumentException('Invalid generation list.');
    foreach ($ids as $id) if (!preg_match('/^[a-f0-9]{64}$/D',$id)) throw new InvalidArgumentException('Invalid generation.');
    return $ids;
}
function generationWatchSnapshot(array $ids): array {
    $rows=query('SELECT * FROM makelora_generations WHERE dismissed_at IS NULL AND id IN ('.implode(',',array_fill(0,count($ids),'?')).')',$ids)->fetchAll();
    $jobs=[];$pending=false;$cutoff=null;
    foreach ($rows as $row) {
        $active=actionableGeneration($row);
        $pending=$pending || $active;
        if ($active) $cutoff=min($cutoff ?? PHP_INT_MAX,generationRecoveryDeadline($row));
        $jobs[]=['id'=>$row['id'],'status'=>$row['status'],'latestStatus'=>latestGenerationStatus($row)];
    }
    return ['pending'=>$pending,'jobs'=>$jobs,'cutoff'=>$cutoff];
}
function datasetWatchSnapshot(string $id,bool $sync): array {
    $project=datasetRead($id);
    if ($sync && !empty($project['exportJob']) && in_array($project['exportStatus'],['queued','processing'],true)) {
        syncDatasetExport($id);$project=datasetRead($id);
    }
    return ['pending'=>!empty($project['exportJob']) && in_array($project['exportStatus'],['queued','processing'],true),
        'exportJob'=>$project['exportJob'] ?? null,'status'=>$project['exportStatus'],'revision'=>$project['revision']];
}
function watchJobRequest(string $kind,array $device,string $authorization): never {
    if ($device['status']!=='active') fail('Approve pairing on the server first.',403);
    if (($_SERVER['REQUEST_METHOD'] ?? '')!=='GET') fail('Unsupported method.',405);
    $ids=$kind==='gallery' ? watchGenerationIDs():[];
    $project=$kind==='datasets' ? datasetID($_GET['id'] ?? null):null;
    // Register before reading the snapshot, closing the subscribe/read race.
    [$slotLock,$deviceLock,$socket,$socketPath]=acquireLiveSlot($device['id']);
    $closed=false;$watchers=[];$upstream=null;$last=null;
    $close=static function() use (&$closed,&$watchers,&$upstream,$socket,$socketPath,$slotLock,$deviceLock): void {
        if ($closed) return;$closed=true;
        foreach ($watchers as $watcher) EventLoop::cancel($watcher);
        $upstream?->close();$upstream=null;
        if (is_resource($socket)) fclose($socket);
        if (file_exists($socketPath)) unlink($socketPath);
        fclose($slotLock);fclose($deviceLock);
    };
    register_shutdown_function($close);
    try {
        // Initial errors remain ordinary HTTP errors, before SSE headers.
        $snapshot=$kind==='gallery' ? generationWatchSnapshot($ids):datasetWatchSnapshot($project,false);
        releaseDatabaseConnection();
        ini_set('zlib.output_compression','0');
        while (ob_get_level()>0) ob_end_clean();
        header('Content-Type: text/event-stream');header('Cache-Control: no-store');
        ignore_user_abort(true);set_time_limit(310);
        $send=static function(string $type,array $data=[]) use ($close): void {
            echo 'data: '.json_encode(['type'=>$type]+$data,JSON_THROW_ON_ERROR)."\n\n";
            flush();
            if (connection_aborted()) $close();
        };
        $send('snapshot',['pending'=>$snapshot['pending']]);$last=json_encode($snapshot);
        if ($closed || !$snapshot['pending']) { $close();exit; }
        $refresh=static function(bool $sync=false) use ($kind,$ids,$project,$authorization,$send,$close,&$last,&$closed): void {
            if ($closed) return;
            try {
                $active=deviceCredential($authorization);
                if (!$active || $active['status']!=='active') { releaseDatabaseConnection();$send('denied');$close();return; }
                $value=$kind==='gallery' ? generationWatchSnapshot($ids):datasetWatchSnapshot($project,$sync);
                releaseDatabaseConnection();
                if (json_encode($value)!==$last) { $send('changed',['pending'=>$value['pending']]);$last=json_encode($value); }
                if (!$value['pending']) $close();
            } catch (Throwable $error) {
                releaseDatabaseConnection();error_log('MakeLORA live status failed: '.get_class($error));$send('error');$close();
            }
        };
        $watchers[]=EventLoop::onReadable($socket,static function() use ($socket,$kind,$refresh,&$upstream,$close,$send,&$closed): void {
            while (!$closed && (($topic=@stream_socket_recvfrom($socket,1024))!==false && $topic!=='')) {
                if ($topic==='access' || $topic===$kind) $refresh(false);
                if ($topic==='configuration' && $kind==='datasets') { $send('reconnect');$close();return; }
            }
        });
        $watchers[]=EventLoop::repeat(15,static function() use ($close): void { echo ": keepalive\n\n";flush();if (connection_aborted()) $close(); });
        $watchers[]=EventLoop::delay(300,static function() use ($send,$close): void { $send('reconnect');$close(); });
        if ($kind==='gallery' && $snapshot['cutoff']!==null) $watchers[]=EventLoop::delay(max(0.01,$snapshot['cutoff']-time()),static fn()=>$refresh(false));
        if ($kind==='datasets') {
            $settings=filebeansSettings();
            if (!str_starts_with($settings['url'],'https://')) throw new RuntimeException('FileBeans requires HTTPS.');
            async(static function() use ($settings,&$upstream,&$closed,$refresh,$close,$send): void {
                try {
                    $peer=connect(new WebsocketHandshake('wss://'.substr(rtrim($settings['url'],'/'),8).'/v1/datasets/events',['Authorization'=>'Bearer '.$settings['token']]),new TimeoutCancellation(20));
                    if ($closed) { $peer->close();return; }
                    $upstream=$peer;
                    // FileBeans guarantees an initial datasets_changed frame.
                    // Its snapshot is fetched after subscription, so neither a
                    // completion race nor a redundant pre-handshake fetch occurs.
                    while (!$closed && ($message=$peer->receive())!==null) {
                        $event=json_decode($message->buffer(limit:1024),true,8,JSON_THROW_ON_ERROR);
                        if (($event['type'] ?? '')!=='datasets_changed') throw new RuntimeException('Unexpected FileBeans notification.');
                        $refresh(true);
                    }
                    if (!$closed) { $send('reconnect');$close(); }
                } catch (Throwable $error) {
                    if (!$closed) { error_log('MakeLORA live FileBeans connection failed: '.get_class($error));$send('error');$close(); }
                }
            })->ignore();
        }
        EventLoop::run();
    } finally { $close(); }
    exit;
}
