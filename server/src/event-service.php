<?php
declare(strict_types=1);

use Amp\ByteStream;
use Amp\Http\Server\DefaultErrorHandler;
use Amp\Http\Server\Request;
use Amp\Http\Server\Response;
use Amp\Http\Server\RequestHandler\ClosureRequestHandler;
use Amp\Http\Server\SocketHttpServer;
use Amp\Process\Process;
use Amp\Socket;
use Amp\Sync\LocalSemaphore;
use Amp\TimeoutCancellation;
use Amp\Websocket\Client\WebsocketHandshake;
use Amp\Websocket\Parser\Rfc6455ParserFactory;
use Amp\Websocket\Server\Rfc6455Acceptor;
use Amp\Websocket\Server\Rfc6455ClientFactory;
use Amp\Websocket\Server\Websocket;
use Amp\Websocket\Server\WebsocketAcceptor;
use Amp\Websocket\Server\WebsocketClientHandler;
use Amp\Websocket\WebsocketClient;
use Psr\Log\NullLogger;
use Revolt\EventLoop;
use function Amp\async;
use function Amp\delay;
use function Amp\Websocket\Client\connect;

final class MakeLORAEventService implements WebsocketAcceptor, WebsocketClientHandler {
    private array $clients=[];
    private LocalSemaphore $tasks;
    private bool $requested=false,$pumping=false,$syncDatasets=false,$stopping=false;
    private ?string $deadline=null;
    private int $filebeansEpoch=0;
    private ?WebsocketClient $filebeans=null;
    private array $sendPending=[];
    private array $sending=[];
    private bool $working=false;
    private int $workNotBefore=0;

    public function __construct() { $this->tasks=new LocalSemaphore(4); }
    public function task(array $input,float $timeout=300): array {
        $lock=$this->tasks->acquire();
        $process=null;
        try {
            $cancel=new TimeoutCancellation($timeout);
            $process=Process::start([PHP_BINARY,dirname(__DIR__).'/bin/event-task.php']);
            $process->getStdin()->write(json_encode($input,JSON_THROW_ON_ERROR));
            $process->getStdin()->close();
            $errors=async(static fn()=>ByteStream\buffer($process->getStderr(),$cancel,65536));
            $output=ByteStream\buffer($process->getStdout(),$cancel,2*1024*1024);
            $exit=$process->join($cancel);$errors->await();
            $reply=json_decode($output,true,16,JSON_THROW_ON_ERROR);
            if ($exit!==0 || empty($reply['ok'])) throw new RuntimeException('Event task did not complete.');
            return $reply;
        } finally {
            if ($process?->isRunning()) $process->kill();
            $lock->release();
        }
    }
    public function handleHandshake(Request $request): Response {
        // Native paired clients send a bearer header and no browser Origin.
        // Browser WebSocket requests are deliberately rejected.
        if ($request->getUri()->getPath()!=='/MakeLORA/events' || $request->hasHeader('origin')) return new Response(403);
        $authorization=$request->getHeader('authorization') ?? '';
        if (!preg_match('/^Bearer [a-f0-9]{64}$/D',$authorization)) return new Response(401);
        try { $reply=$this->task(['task'=>'authenticate','authorization'=>$authorization],10); }
        catch (Throwable) { return new Response(503); }
        if (empty($reply['authorized'])) return new Response(401);
        $request->setAttribute('device',$reply['device']);
        return (new Rfc6455Acceptor())->handleHandshake($request);
    }
    public function handleClient(WebsocketClient $client,Request $request,Response $response): void {
        $this->clients[$client->getId()]=[$client,$request->getAttribute('device')];
        try {
            $client->sendText('{"type":"resync"}');
            // Application messages are unnecessary. Receiving handles control
            // frames, heartbeat failure and disconnect without querying SQL.
            if ($client->receive()!==null) $client->close(1008,'Notifications only');
        } finally { unset($this->clients[$client->getId()],$this->sendPending[$client->getId()]); }
    }
    private function broadcast(string $topic): void {
        foreach ($this->clients as $id=>[$client]) {
            $this->sendPending[$id][$topic]=true;
            if (isset($this->sending[$id])) continue;
            $this->sending[$id]=true;
            async(function() use ($id,$client): void {
                try {
                    while (!empty($this->sendPending[$id])) {
                        $topics=array_keys($this->sendPending[$id]);$this->sendPending[$id]=[];
                        $client->sendText(json_encode(['type'=>'changed','topics'=>$topics],JSON_THROW_ON_ERROR));
                    }
                } catch (Throwable) { $client->close(1013,'Reconnect to refresh'); }
                finally { unset($this->sendPending[$id],$this->sending[$id]); }
            })->ignore();
        }
    }
    public function wake(bool $datasets=false): void {
        $this->requested=true;$this->syncDatasets=$this->syncDatasets || $datasets;
        if ($this->pumping || $this->stopping) return;
        $this->pumping=true;
        async(function(): void {
            try {
                do {
                    $this->requested=false;
                    $pending=pendingChanges();
                    if (isset($pending['configuration'])) $this->connectFileBeans();
                    if ($this->syncDatasets || isset($pending['datasets'])) {
                        $this->syncDatasets=false;
                        $this->task(['task'=>'datasets']);
                    }
                    $metadata=$this->task(['task'=>'metadata']);
                    // Revalidate after changes, including browser-side revocation.
                    foreach ($this->clients as [$client,$device]) {
                        if (!in_array($device,$metadata['devices'],true)) $client->close(1008,'Device access revoked');
                    }
                    foreach (['gallery','datasets'] as $topic) if (isset($pending[$topic])) $this->broadcast($topic);
                    acknowledgeChanges($pending);
                    $this->arm($metadata['next']);
                } while ($this->requested && !$this->stopping);
            } catch (Throwable $error) {
                error_log('MakeLORA event reconciliation deferred: '.get_class($error));
                // Failure recovery only; a healthy idle service has no timer.
                $this->syncDatasets=true;
                $this->arm(time()+30);
            } finally { $this->pumping=false; }
        })->ignore();
    }
    private function arm(?int $at): void {
        if ($this->deadline!==null) EventLoop::cancel($this->deadline);
        $this->deadline=null;
        if ($at===null || $this->stopping || $this->working) return;
        $this->deadline=EventLoop::delay(max(1,$at-time(),$this->workNotBefore-time()),function(): void {
            $this->deadline=null;
            $this->working=true;
            async(function(): void {
                try { $this->task(['task'=>'work']);$this->workNotBefore=0; }
                catch (Throwable $error) { $this->workNotBefore=time()+30;error_log('MakeLORA scheduled work failed: '.get_class($error)); }
                finally { $this->working=false; }
                $this->wake();
            })->ignore();
        });
    }
    public function connectFileBeans(): void {
        $epoch=++$this->filebeansEpoch;
        $this->filebeans?->close();$this->filebeans=null;
        if (!filebeansConfigured()) return;
        $settings=filebeansSettings();
        if (!str_starts_with($settings['url'],'https://')) throw new RuntimeException('FileBeans requires HTTPS.');
        $url='wss://'.substr(rtrim($settings['url'],'/'),8).'/v1/datasets/events';
        async(function() use ($epoch,$settings,$url): void {
            $backoff=1;
            while (!$this->stopping && $epoch===$this->filebeansEpoch) {
                $connection=null;
                try {
                    $connection=connect(new WebsocketHandshake($url,['Authorization'=>'Bearer '.$settings['token']]),new TimeoutCancellation(20));
                    if ($epoch!==$this->filebeansEpoch) { $connection->close();return; }
                    $this->filebeans=$connection;
                    while ($message=$connection->receive()) {
                        $event=json_decode($message->buffer(limit:1024),true,8,JSON_THROW_ON_ERROR);
                        if (($event['type'] ?? '')!=='datasets_changed') throw new RuntimeException('Unexpected FileBeans event.');
                        $backoff=1;$this->wake(true);
                    }
                } catch (Throwable $error) { error_log('MakeLORA FileBeans event connection interrupted: '.get_class($error)); }
                finally { $connection?->close(); }
                if ($epoch!==$this->filebeansEpoch || $this->stopping) return;
                delay($backoff+random_int(0,1000)/1000);
                $backoff=min(60,$backoff*2);
            }
        })->ignore();
    }
    public function run(string $address): void {
        $socketPath=eventSocketPath();
        if (strlen($socketPath)>100) throw new RuntimeException('Configure a shorter event_socket path.');
        eventDirectory();
        $owner=fopen(eventDirectory().'/.service.lock','c');
        if (!$owner || !flock($owner,LOCK_EX|LOCK_NB)) throw new RuntimeException('Event service already running.');
        if (file_exists($socketPath)) unlink($socketPath);
        $listener=Socket\listen('unix://'.$socketPath);chmod($socketPath,0600);
        $server=SocketHttpServer::createForDirectAccess(new NullLogger(),enableCompression:false,connectionLimit:64,connectionLimitPerIp:64,concurrencyLimit:8);
        $server->expose(Socket\InternetAddress::fromString($address));
        $websocket=new Websocket($server,new NullLogger(),$this,$this,clientFactory:new Rfc6455ClientFactory(parserFactory:new Rfc6455ParserFactory(messageSizeLimit:1024,frameSizeLimit:1024)));
        $server->start(new ClosureRequestHandler(fn(Request $request)=>$websocket->handleRequest($request)),new DefaultErrorHandler());
        async(function() use ($listener): void {
            while ($socket=$listener->accept()) {
                $socket->close();$this->wake();
            }
        })->ignore();
        try {
            $this->connectFileBeans();$this->wake();
            Amp\trapSignal([SIGINT,SIGTERM]);
        } finally {
            $this->stopping=true;++$this->filebeansEpoch;
            if ($this->deadline!==null) EventLoop::cancel($this->deadline);
            $this->filebeans?->close();$listener->close();$server->stop();
            unlink($socketPath);flock($owner,LOCK_UN);fclose($owner);
        }
    }
}
