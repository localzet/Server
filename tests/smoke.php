<?php

declare(strict_types=1);

$root = dirname(__DIR__);
spl_autoload_register(static function (string $class) use ($root): void {
    if ($class === 'localzet\\Server') {
        require_once $root . '/Server.php';
        return;
    }
    if ($class === 'localzet\\Timer') {
        require_once $root . '/Timer.php';
        return;
    }
    if ($class === 'localzet\\ServerAbstract') {
        require_once $root . '/ServerAbstract.php';
        return;
    }
    $prefix = 'localzet\\Server\\';
    if (str_starts_with($class, $prefix)) {
        $relative = substr($class, strlen($prefix));
        $file = $root . '/src/' . str_replace('\\', '/', $relative) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
});
require_once $root . '/Helpers.php';

use localzet\Server;
use localzet\Server\Connection\TcpConnection;
use localzet\Server\Connection\AsyncUdpConnection;
use localzet\Server\Events\Select;
use localzet\Server\Events\EventLoopFactory;
use localzet\Server\Protocols\Frame;
use localzet\Server\Protocols\Http;
use localzet\Server\Protocols\Http\Response;
use localzet\Server\Protocols\Http\Chunk;
use localzet\Server\Protocols\Http\ServerSentEvents;
use localzet\Server\Protocols\Http\Request;
use localzet\Server\Protocols\Http\Session;
use localzet\Server\Protocols\Http\Session\FileSessionHandler;
use localzet\Server\Protocols\Redis;
use localzet\Server\Protocols\Websocket;
use localzet\Server\Protocols\ProtocolInterface;
use localzet\Server\Protocols\ProtocolMessageBatch;

final class BatchSmokeProtocol implements ProtocolInterface
{
    public static function input(string $buffer, \localzet\Server\Connection\ConnectionInterface $connection): int
    {
        return strlen($buffer);
    }

    public static function decode(string $buffer, \localzet\Server\Connection\ConnectionInterface $connection): mixed
    {
        return new ProtocolMessageBatch(['first', 'second']);
    }

    public static function encode(mixed $data, \localzet\Server\Connection\ConnectionInterface $connection): string
    {
        return (string)$data;
    }
}

final class BufferedTcpSmokeConnection extends TcpConnection
{
    public function queueForTest(string $data): ?bool
    {
        return $this->bufferData($data);
    }
}

final class RegistryUdpSmokeProtocol implements ProtocolInterface
{
    public static function input(string $buffer, \localzet\Server\Connection\ConnectionInterface $connection): int
    {
        return strlen($buffer);
    }

    public static function decode(string $buffer, \localzet\Server\Connection\ConnectionInterface $connection): mixed
    {
        return str_starts_with($buffer, 'registry:') ? substr($buffer, 9) : null;
    }

    public static function encode(mixed $data, \localzet\Server\Connection\ConnectionInterface $connection): string
    {
        return 'registry:' . $data;
    }
}

final class WorkerPolicySmokeServer extends Server
{
    public array $recycleReasons = [];

    protected function requestWorkerRecycle(string $reason): void
    {
        $this->recycleReasons[] = $reason;
    }
}

final class PidFileSmokeServer extends Server
{
    public static function readPidForTest(string $file): int
    {
        return parent::readPidFile($file);
    }

    public static function writePidForTest(string $file, int $pid): void
    {
        self::$pidFile = $file;
        parent::$masterPid = $pid;
        parent::writePidFile();
    }

    public static function runtimeDirectoryForTest(string $entry, string $pidFile): string
    {
        self::$startFile = $entry;
        self::$pidFile = $pidFile;
        return parent::runtimeDirectoryPath();
    }
}

function ok(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: {$message}\n");
}

function removeSmokeFixture(string $path): void
{
    if (is_dir($path) && !is_link($path)) {
        rmdir($path);
        return;
    }
    if (file_exists($path) || is_link($path)) {
        unlink($path);
    }
}

function connectionPair(): array
{
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    if ($pair === false) {
        throw new RuntimeException('stream_socket_pair failed');
    }
    return $pair;
}

$serverReflection = new ReflectionClass(Server::class);
$serverRegistry = new ReflectionProperty(Server::class, 'servers');
$registeredServers = $serverRegistry->getValue();
$makeStartInfoServer = static function (string $name, string $address, int $count) use ($serverReflection): Server {
    $server = new Server();
    $server->name = $name;
    $server->count = $count;
    $serverReflection->getProperty('socketName')->setValue($server, $address);
    return $server;
};
$startInfoServers = [
    $makeStartInfoServer('api', 'http://0.0.0.0:8080', 4),
    $makeStartInfoServer('metrics', 'http://127.0.0.1:9090', 1),
];
$serverRegistry->setValue(null, $registeredServers);
$startInfo = (new ReflectionMethod(Server::class, 'formatStartInfo'))->invoke(null, [
    ...$startInfoServers,
]);
ok(
    str_contains($startInfo, 'Localzet Server')
    && str_contains($startInfo, Server::VERSION)
    && str_contains($startInfo, 'PHP version:')
    && str_contains($startInfo, 'Event-loop:')
    && str_contains($startInfo, 'PROTO')
    && str_contains($startInfo, 'USER')
    && str_contains($startInfo, 'SERVER')
    && str_contains($startInfo, 'LISTEN')
    && str_contains($startInfo, 'PROCESSES')
    && str_contains($startInfo, 'STATE')
    && str_contains($startInfo, 'api')
    && str_contains($startInfo, 'http://0.0.0.0:8080')
    && str_contains($startInfo, 'metrics')
    && str_contains($startInfo, '4')
    && str_contains($startInfo, '[OK]'),
    'server startup information restores the legacy table layout'
);

$parseCliArguments = new ReflectionMethod(Server::class, 'parseCommand');
$commandArgumentsProperty = new ReflectionProperty(Server::class, 'commandArguments');
$setCommandArguments = static function (array $arguments) use ($commandArgumentsProperty, $parseCliArguments): void {
    $commandArgumentsProperty->setValue(null, $arguments);
    $parseCliArguments->invoke(null);
};
$setCommandArguments(['server.php', 'reload', '--graceful']);
ok(Server::getGracefulStop(), 'CLI parser accepts the long graceful option');
$setCommandArguments(['server.php', 'start', '--daemon']);
$daemonizeProperty = new ReflectionProperty(Server::class, 'daemonize');
ok($daemonizeProperty->getValue(), 'CLI parser accepts the long daemon option');
$daemonizeProperty->setValue(false);
$setCommandArguments(['server.php', 'status', '--json']);
$controlJsonProperty = new ReflectionProperty(Server::class, 'controlJson');
ok($controlJsonProperty->getValue(), 'CLI parser retains machine-readable JSON mode');
$controlJsonProperty->setValue(false);
$setCommandArguments(['server.php', 'start']);

// Политика перезапуска тестируется с фиксированными часами, без sleep и fork.
$restartPolicy = \localzet\Server\Runtime\WorkerRestartPolicy::class;
$previousCrash = null;
foreach ([0.125, 0.25, 0.5, 0.5] as $index => $expectedDelay) {
    $plan = $restartPolicy::afterCrash($previousCrash, 0.1, 10.0, 0.125, 0.5, 100.0 + $index);
    ok($plan['delay'] === $expectedDelay && $plan['failures'] === $index + 1, 'worker restart backoff respects cap');
    $previousCrash = ['failures' => $plan['failures'], 'last_crash' => $plan['last_crash']];
}
$stablePlan = $restartPolicy::afterCrash($previousCrash, 10.0, 10.0, 0.125, 0.5, 200.0);
ok($stablePlan === ['failures' => 1, 'last_crash' => 200.0, 'delay' => 0.125], 'stable worker resets crash streak');
$zeroPlan = $restartPolicy::afterCrash($previousCrash, 0.1, 10.0, 0.0, 5.0, 200.0);
ok($zeroPlan['delay'] === 0.0, 'zero restart delay preserves immediate restart');
$saturatedPlan = $restartPolicy::afterCrash(['failures' => 30, 'last_crash' => 100.0], 0.1, 10.0, 0.125, 0.5, 200.0);
ok($saturatedPlan['failures'] === 30 && $saturatedPlan['delay'] === 0.5, 'crash streak counter saturates');
$slotA = ['server_id' => 1, 'logical_id' => 0, 'due_at' => 101.0, 'delay' => 1.0, 'failures' => 1];
$slotB = ['server_id' => 2, 'logical_id' => 0, 'due_at' => 102.0, 'delay' => 2.0, 'failures' => 1];
$slotA2 = array_replace($slotA, ['due_at' => 103.0, 'delay' => 2.0, 'failures' => 2]);
$pending = $restartPolicy::enqueue([$slotA, $slotB], $slotA2);
ok($pending === [$slotB, $slotA2], 'worker restart queue deduplicates logical slot without affecting another server');
$partition = $restartPolicy::partition($pending, 102.0);
ok($partition === ['due' => [$slotB], 'remaining' => [$slotA2]], 'worker restart becomes due at exact deadline');
ok($restartPolicy::removeSlot($pending, 1, 0) === [$slotB], 'immediate restart cancels stale delayed restart for same slot');

// Проверяем частичную запись в реальный неблокирующий сокет без читающего peer-а.
foreach (['send', 'close', 'end'] as $method) {
    [$limitedSocket, $limitedPeer] = connectionPair();
    $limitedConnection = new TcpConnection(new Select(), $limitedSocket);
    $limitedConnection->maxSendBufferSize = 1024;
    if (function_exists('socket_import_stream')) {
        $nativeSocket = socket_import_stream($limitedSocket);
        if ($nativeSocket !== false) {
            socket_set_option($nativeSocket, SOL_SOCKET, SO_SNDBUF, 4096);
        }
    }
    $overflowErrors = [];
    $overflowCloses = 0;
    $limitedConnection->onError = static function (TcpConnection $connection, int $code) use (&$overflowErrors): void {
        $overflowErrors[] = $code;
        // Reentrant send из onError не может дописать данные к обрезанному сообщению.
        ok($connection->send('unexpected', true) === false, 'partial write prevents reentrant send');
    };
    $limitedConnection->onClose = static function () use (&$overflowCloses): void {
        $overflowCloses++;
    };
    $largePayload = str_repeat('x', 4 * 1024 * 1024);
    $result = $limitedConnection->$method($largePayload, true);
    ok($limitedConnection->bytesWritten > 0 && $limitedConnection->bytesWritten < strlen($largePayload), "$method exercises a real partial socket write");
    ok($limitedConnection->getStatus() === TcpConnection::STATUS_CLOSED && $overflowCloses === 1 && $overflowErrors === [3], "$method aborts the connection after partial overflow");
    ok($method !== 'send' || $result === false, 'partial overflow reports send failure');
    fclose($limitedPeer);
}

// Отказ до записи новых байтов оставляет ранее принятый буфер целым.
[$queuedSocket, $queuedPeer] = connectionPair();
$queuedConnection = new BufferedTcpSmokeConnection(new Select(), $queuedSocket);
$queuedConnection->maxSendBufferSize = 4;
ok($queuedConnection->queueForTest('abc') === null, 'queue accepts initial data');
ok($queuedConnection->send('xx', true) === false && $queuedConnection->getStatus() === TcpConnection::STATUS_ESTABLISHED, 'queue overflow before writing is recoverable');
ok($queuedConnection->getSendBufferQueueSize() === 3 && $queuedConnection->send('d', true) === null, 'queue preserves prior bytes after rejected block');
$queuedConnection->baseWrite($queuedSocket);
ok(fread($queuedPeer, 4) === 'abcd', 'queue sends the original ordered bytes');
$queuedConnection->destroy();
fclose($queuedPeer);

// Pipe не продолжает передачу после отклонения уже прочитанного блока.
[$sourceSocket, $sourcePeer] = connectionPair();
[$destinationSocket, $destinationPeer] = connectionPair();
$pipeSource = new TcpConnection(new Select(), $sourceSocket);
$pipeDestination = new BufferedTcpSmokeConnection(new Select(), $destinationSocket);
$pipeDestination->maxSendBufferSize = 4;
$pipeDestination->queueForTest('abc');
$pipeSource->pipe($pipeDestination);
($pipeSource->onMessage)($pipeSource, 'xx');
ok($pipeSource->getStatus() === TcpConnection::STATUS_CLOSED && $pipeDestination->getStatus() === TcpConnection::STATUS_CLOSED, 'pipe aborts both endpoints after rejected data');
fclose($sourcePeer);
fclose($destinationPeer);

// Runtime-снимки не должны смешиваться между master/worker и запросами CLI.
$snapshotStore = \localzet\Server\Runtime\RuntimeSnapshotStore::class;
$snapshotDir = sys_get_temp_dir() . '/localzet-snapshot-' . bin2hex(random_bytes(8));
ok(mkdir($snapshotDir, 0700), 'runtime snapshot fixture directory');
$snapshotFile = $snapshotDir . '/worker-11.json';
try {
    $snapshot = ['master_pid' => 10, 'pid' => 11, 'updated_at' => 100.0, 'connection_details' => []];
    $snapshotStore::writeAtomically($snapshotFile, json_encode($snapshot, JSON_PRESERVE_ZERO_FRACTION), 0600);
    $read = $snapshotStore::readJson($snapshotFile);
    ok($read === $snapshot, 'runtime snapshot atomically published');
    ok($snapshotStore::matchesWorker($read, 10, 11, true, 100.0), 'fresh empty connection list is valid');
    ok(!$snapshotStore::matchesWorker($read, 12, 11), 'runtime snapshot rejects stale master PID');
    ok(!$snapshotStore::matchesWorker($read, 10, 12), 'runtime snapshot rejects wrong worker PID');
    ok(!$snapshotStore::matchesWorker($read, 10, 11, true, 101.0), 'connections rejects stale snapshot');
    $heartbeat = array_replace($snapshot, ['connection_details' => null]);
    ok($snapshotStore::matchesWorker($heartbeat, 10, 11) && !$snapshotStore::matchesWorker($heartbeat, 10, 11, true), 'heartbeat is not a connection detail snapshot');
    $snapshotStore::writeAtomically($snapshotFile, 'invalid json', 0600);
    ok($snapshotStore::readJson($snapshotFile) === null, 'invalid snapshot is rejected');
    ok(count(glob($snapshotDir . '/.*.tmp') ?: []) === 0, 'atomic publication leaves no temporary files');
} finally {
    @unlink($snapshotFile);
    @rmdir($snapshotDir);
}

// Rolling reload выбирает только один живой PID, без реальных сигналов и fork.
$reloadPolicy = \localzet\Server\Runtime\RollingReloadPolicy::class;
$pidFixture = [1 => [11 => 11, 12 => 12], 2 => [21 => 21], 3 => [31 => 31]];
$reloadPlan = $reloadPolicy::plan($pidFixture, [1 => true, 2 => false], true);
$firstReload = ['server_id' => 1, 'pid' => 11, 'graceful' => true];
$secondReload = ['server_id' => 1, 'pid' => 12, 'graceful' => true];
ok($reloadPlan === [$firstReload, $secondReload], 'rolling reload excludes non-reloadable and missing servers');
ok($reloadPolicy::takeNext($reloadPlan, $pidFixture) === ['next' => $firstReload, 'remaining' => [$secondReload]], 'rolling reload selects exactly one worker');
$replacementFixture = [1 => [12 => 12, 13 => 13]];
ok($reloadPolicy::takeNext($reloadPlan, $replacementFixture) === ['next' => $secondReload, 'remaining' => []], 'rolling reload skips an exited PID without reloading replacement');
ok($reloadPolicy::takeNext($reloadPlan, []) === ['next' => null, 'remaining' => []], 'rolling reload discards all stale tasks');
ok($reloadPolicy::removeExited($reloadPlan, 12) === [$firstReload], 'rolling reload removes independently exited queued worker');
$reloadCurrent = $firstReload + ['started_at' => 100.0];
ok(!$reloadPolicy::gracefulDeadlineExpired($reloadCurrent, 102.99, 3.0) && $reloadPolicy::gracefulDeadlineExpired($reloadCurrent, 103.0, 3.0), 'rolling reload graceful timeout matches exact deadline');
ok(!$reloadPolicy::gracefulDeadlineExpired(array_replace($reloadCurrent, ['started_at' => PHP_FLOAT_MAX]), 200.0, 3.0), 'rolling reload escalates only once until worker reap');
ok(!$reloadPolicy::gracefulDeadlineExpired(array_replace($reloadCurrent, ['graceful' => false]), 200.0, 3.0), 'non-graceful reload timeout policy is unchanged');

// QUIC stream IDs: четыре независимых пространства и ограничения направления.
$quicId = \localzet\Server\Transport\Quic\StreamId::class;
foreach ([false, true] as $isServer) {
    foreach ([true, false] as $bidirectional) {
        $baseId = ($isServer ? 1 : 0) + ($bidirectional ? 0 : 2);
        foreach ([0, 1, 17] as $ordinal) {
            $id = $quicId::compose($ordinal, $isServer, $bidirectional);
            ok($id === $baseId + 4 * $ordinal && $quicId::ordinal($id) === $ordinal, 'QUIC stream ID preserves ordinal and type');
            ok($quicId::initiatedByServer($id) === $isServer && $quicId::isBidirectional($id) === $bidirectional, 'QUIC stream ID direction and initiator');
            foreach ([false, true] as $localIsServer) {
                $local = $localIsServer === $isServer;
                ok($quicId::isLocallyInitiated($id, $localIsServer) === $local, 'QUIC local initiator classification');
                ok($quicId::allowsSend($id, $localIsServer) === ($bidirectional || $local), 'QUIC stream send direction');
                ok($quicId::allowsReceive($id, $localIsServer) === ($bidirectional || !$local), 'QUIC stream receive direction');
            }
            ok($quicId::next($id) === $id + 4, 'QUIC next stream ID preserves type');
        }
    }
}
if (PHP_INT_SIZE === 8) {
    $lastId = $quicId::compose($quicId::MAX_ORDINAL, true, false);
    ok($lastId === $quicId::MAX_ID, 'QUIC maximum 62-bit stream ID');
    foreach ([-1, $quicId::MAX_ID + 1] as $invalidId) {
        $rejected = false;
        try {
            $quicId::validate($invalidId);
        } catch (InvalidArgumentException) {
            $rejected = true;
        }
        ok($rejected, 'QUIC invalid stream ID rejected');
    }
    $rejected = false;
    try {
        $quicId::next($lastId);
    } catch (OverflowException) {
        $rejected = true;
    }
    ok($rejected, 'QUIC stream ID exhaustion does not wrap');
}

// Проверяем подключение внешних кодеков без копирования в namespace Server.
$registry = \localzet\Server\Protocols\ProtocolRegistry::class;
$registry::register('smoke+tcp', 'tcp', BatchSmokeProtocol::class, BatchSmokeProtocol::class);
$registry::register('smoke+tcp', 'tcp', BatchSmokeProtocol::class, BatchSmokeProtocol::class);
$registry::register('smoke+udp', 'udp', BatchSmokeProtocol::class, BatchSmokeProtocol::class);
$registry::register('smoke-tls', 'ssl', BatchSmokeProtocol::class, BatchSmokeProtocol::class);
$registry::register('smoke-listener', 'tcp', BatchSmokeProtocol::class);
$registry::register('smoke-client', 'tcp', null, BatchSmokeProtocol::class);
foreach (['smoke+tcp' => 'tcp', 'smoke+udp' => 'udp', 'smoke-tls' => 'ssl'] as $scheme => $transport) {
    $registeredServer = new Server($scheme . '://127.0.0.1:0');
    ok($registeredServer->transport === $transport && $registeredServer->protocol === BatchSmokeProtocol::class, "registered $transport listener resolves codec");
}
$registeredTcp = new \localzet\Server\Connection\AsyncTcpConnection('smoke+tcp://127.0.0.1:1234', [], new Select());
$registeredTls = new \localzet\Server\Connection\AsyncTcpConnection('smoke-tls://127.0.0.1:1234', [], new Select());
$registeredUdp = new AsyncUdpConnection('smoke+udp://127.0.0.1:1234', [], new Select());
ok($registeredTcp->protocol === BatchSmokeProtocol::class && $registeredTcp->transport === 'tcp', 'registered TCP client resolves codec');
ok($registeredTls->protocol === BatchSmokeProtocol::class && $registeredTls->transport === 'ssl', 'registered TLS client resolves codec');
ok($registeredUdp->protocol === BatchSmokeProtocol::class, 'registered UDP client resolves codec');
$registeredTcp->destroy();
$registeredTls->destroy();
$registeredUdp->close();
foreach ([
    static fn () => $registry::register('https', 'tcp', BatchSmokeProtocol::class),
    static fn () => $registry::register('smoke+tcp', 'udp', BatchSmokeProtocol::class),
    static fn () => $registry::register('invalid', 'quic', BatchSmokeProtocol::class),
    static fn () => $registry::register('invalid', 'tcp', stdClass::class),
    static fn () => $registry::resolveListener('smoke-client://127.0.0.1:0'),
    static fn () => $registry::resolveClient('smoke-listener'),
    static fn () => $registry::resolveClient('smoke+udp'),
    static fn () => $registry::resolveClient('smoke+tcp', true),
] as $invalidRegistration) {
    $rejected = false;
    try {
        $invalidRegistration();
    } catch (InvalidArgumentException|RuntimeException) {
        $rejected = true;
    }
    ok($rejected, 'registry rejects conflicting scheme, role or transport');
}
foreach ([
    'tcp' => ['tcp', null, 'tcp'],
    'udp' => ['udp', null, 'udp'],
    'unix' => ['unix', null, 'unix'],
    'ssl' => ['ssl', null, 'tcp'],
    'http' => ['tcp', Http::class, 'tcp'],
    'https' => ['ssl', Http::class, 'tcp'],
    'h2' => ['ssl', \localzet\Server\Protocols\Http2::class, 'tcp'],
    'ws' => ['tcp', Websocket::class, 'tcp'],
    'wss' => ['ssl', Websocket::class, 'tcp'],
    'text' => ['tcp', \localzet\Server\Protocols\Text::class, 'tcp'],
    'frame' => ['tcp', Frame::class, 'tcp'],
    'redis' => ['tcp', Redis::class, 'tcp'],
] as $scheme => [$transport, $protocol, $socketScheme]) {
    $address = $scheme === 'unix' ? '/tmp/localzet-registry.sock' : '127.0.0.1:0';
    $definition = $registry::resolveListener("$scheme://$address");
    ok($definition === ['scheme' => $scheme, 'transport' => $transport, 'protocol' => $protocol, 'socket' => "$socketScheme://$address"], "legacy $scheme listener unchanged");
}
ok($registry::resolveClient('text')['protocol'] === '\\localzet\\Server\\Protocols\\Text', 'legacy client protocol namespace unchanged');

// Проверяем реальный UDP round trip с зарегистрированным сторонним кодеком.
$registry::register('smoke-wire', 'udp', RegistryUdpSmokeProtocol::class, RegistryUdpSmokeProtocol::class);
$previousLoop = Server::$globalEvent;
$registryLoop = new Select();
Server::$globalEvent = $registryLoop;
$wireServer = new Server('smoke-wire://127.0.0.1:0');
$wireServer->onMessage = static function (\localzet\Server\Connection\ConnectionInterface $connection, mixed $message): void {
    $connection->send('echo:' . $message);
};
$wireServer->listen();
$wireClient = new AsyncUdpConnection('smoke-wire://' . stream_socket_get_name($wireServer->getMainSocket(), false), [], $registryLoop);
$wireResponse = null;
$wireClient->onMessage = static function (AsyncUdpConnection $connection, mixed $message) use (&$wireResponse): void {
    $wireResponse = $message;
    $connection->close();
};
$wireClient->send('ping');
$registryLoop->delay(1.0, static fn () => $registryLoop->stop());
$registryLoop->repeat(0.001, static function () use (&$wireResponse, $registryLoop): void {
    if ($wireResponse !== null) {
        $registryLoop->stop();
    }
});
$registryLoop->run();
$wireClient->close();
$wireServer->unlisten();
Server::$globalEvent = $previousLoop;
ok($wireResponse === 'echo:ping', 'registered UDP codec works over real sockets');

// Абсолютный Unix URI должен работать в обеих ролях, а не только разбираться.
if (DIRECTORY_SEPARATOR === '/' && in_array('unix', stream_get_transports(), true)) {
    $unixPath = sys_get_temp_dir() . '/localzet-unix-' . bin2hex(random_bytes(6)) . '.sock';
    $unixLoop = new Select();
    $previousLoop = Server::$globalEvent;
    Server::$globalEvent = $unixLoop;
    $unixServer = new Server('unix://' . $unixPath);
    $unixServer->onMessage = static function (\localzet\Server\Connection\ConnectionInterface $connection, mixed $message): void {
        $connection->send('echo:' . $message, true);
    };
    $unixClient = null;
    $unixResponse = '';
    try {
        $unixServer->listen();
        $unixClient = new \localzet\Server\Connection\AsyncTcpConnection('unix://' . $unixPath, [], $unixLoop);
        $unixClient->onMessage = static function (TcpConnection $connection, string $message) use (&$unixResponse, $unixLoop): void {
            $unixResponse .= $message;
            if (strlen($unixResponse) >= 9) {
                $unixLoop->stop();
            }
        };
        $unixClient->send('ping', true);
        $unixLoop->delay(1.0, static fn () => $unixLoop->stop());
        $unixLoop->run();
        ok($unixResponse === 'echo:ping' && $unixClient->getRemoteAddress() === $unixPath, 'absolute Unix URI supports real client/server round trip');
    } finally {
        $unixClient?->destroy();
        foreach ($unixServer->connections as $unixConnection) {
            $unixConnection->destroy();
        }
        $unixServer->unlisten();
        @unlink($unixPath);
        Server::$globalEvent = $previousLoop;
    }
}

// Совместимость TLS проверяется и без установленного нативного расширения.
$http3 = \localzet\Server\Protocols\Http3::class;
ok($http3::supportsTlsOptions(['local_cert' => 'cert.pem', 'verify_peer' => false]), 'HTTP/3 accepts basic TLS policy');
foreach ([['verify_peer' => true], ['peer_fingerprint' => 'fingerprint'], ['cafile' => 'ca.pem'], ['ciphers' => 'custom'], ['SNI_server_certs' => ['example.test' => 'cert.pem']], ['unknown_policy' => true]] as $policy) {
    ok(!$http3::supportsTlsOptions($policy), 'HTTP/3 rejects unsupported TLS policy: ' . array_key_first($policy));
}

// TCP и QUIC могут иметь одинаковые внутренние идентификаторы, но не общий id.
[$identitySocket, $identityPeer] = connectionPair();
$identityServer = new Server();
$identityTcp = new TcpConnection(new Select(), $identitySocket, '127.0.0.1:12345');
$identityTcp->server = $identityServer;
$identityServer->connections[$identityTcp->id] = $identityTcp;
$identityQuic = new \localzet\Server\Connection\Http3Connection($identityTcp->id, '127.0.0.1:12346', '127.0.0.1:443', $identityServer);
ok(
    $identityQuic->getNativeConnectionId() === $identityTcp->id
    && $identityQuic->id !== $identityTcp->id
    && $identityServer->connections[$identityTcp->id] === $identityTcp
    && $identityServer->connections[$identityQuic->id] === $identityQuic,
    'TCP and QUIC use unique public connection IDs'
);
$identityQuic->nativeClosed();
ok($identityServer->connections === [$identityTcp->id => $identityTcp], 'QUIC close preserves TCP registry entry');
$identityTcp->destroy();
fclose($identityPeer);

[$batchServer, $batchPeer] = connectionPair();
$batchConnection = new TcpConnection(new Select(), $batchServer, '127.0.0.1:12345');
$batchConnection->protocol = BatchSmokeProtocol::class;
$batchMessages = [];
$batchConnection->onMessage = static function (TcpConnection $connection, string $message) use (&$batchMessages): void {
    $batchMessages[] = $message;
    if ($message === 'first') {
        $connection->pauseRecv();
    }
};
fwrite($batchPeer, 'batch');
$batchConnection->baseRead($batchServer);
ok($batchMessages === ['first'], 'paused protocol batch stops dispatching subsequent messages');
$batchConnection->resumeRecv();
ok($batchMessages === ['first', 'second'], 'resuming protocol batch dispatches queued messages');
$batchConnection->destroy();
fclose($batchPeer);

[$deferredServer, $deferredPeer] = connectionPair();
$deferredConnection = new TcpConnection(new Select(), $deferredServer, '127.0.0.1:12345');
$deferredConnection->protocol = BatchSmokeProtocol::class;
$deferredMessages = [];
$deferredConnection->onMessage = static function (TcpConnection $connection, string $message) use (&$deferredMessages): void {
    $deferredMessages[] = $message;
    if ($message === 'first') {
        $connection->context->localzetHttp2DeferredClose = 'close';
    }
};
fwrite($deferredPeer, 'batch');
$deferredConnection->baseRead($deferredServer);
ok($deferredMessages === ['first'], 'deferred protocol close stops the remaining batch callbacks');
$deferredConnection->destroy();
fclose($deferredPeer);

$pidFixture = sys_get_temp_dir() . '/localzet-pid-smoke-' . bin2hex(random_bytes(8));
ok(
    PidFileSmokeServer::runtimeDirectoryForTest('/tmp/shared-entry.php', '/tmp/one.pid')
    !== PidFileSmokeServer::runtimeDirectoryForTest('/tmp/shared-entry.php', '/tmp/two.pid'),
    'runtime lock directories respect distinct configured PID files'
);
if (function_exists('symlink') && @symlink($pidFixture . '.target', $pidFixture)) {
    file_put_contents($pidFixture . '.target', (string)getmypid());
    ok(PidFileSmokeServer::readPidForTest($pidFixture) === 0, 'PID reader rejects symlink files');
    PidFileSmokeServer::writePidForTest($pidFixture, 12345);
    ok(file_get_contents($pidFixture . '.target') === (string)getmypid(), 'atomic PID write does not follow symlink target');
    ok(!is_link($pidFixture) && trim((string)file_get_contents($pidFixture)) === '12345', 'atomic PID write replaces symlink itself');
    removeSmokeFixture($pidFixture);
    removeSmokeFixture($pidFixture . '.target');
} else {
    ok(true, 'PID symlink regression skipped on unsupported filesystem');
}

$loop = new Select();

// HTTP: обычный request.
[$serverSock, $peerSock] = connectionPair();
$conn = new TcpConnection($loop, $serverSock, '127.0.0.1:12345');
$conn->protocol = Http::class;
$raw = "GET /hello?a=1 HTTP/1.1\r\nHost: example.test\r\nAccept: application/json\r\n\r\n";
$length = Http::input($raw, $conn);
ok($length === strlen($raw), 'HTTP frame length');
$request = Http::decode($raw, $conn);
ok($request->method() === 'GET' && $request->path() === '/hello' && $request->get('a') === '1', 'HTTP Request parsing');
ok($request->host() === 'example.test' && $request->acceptsJson(), 'HTTP headers');

// HTTP methods are RFC tokens, not a closed list of framework verbs.
$customMethod = "PROPFIND /dav HTTP/1.1\r\nHost: example.test\r\n\r\n";
ok(Http::input($customMethod, $conn) === strlen($customMethod), 'HTTP extension method token');
$customRequest = Http::decode($customMethod, $conn);
ok($customRequest->method() === 'PROPFIND', 'HTTP extension method decode');

// HTTP: chunked body + trailers.
$chunked = "POST /form HTTP/1.1\r\nHost: example.test\r\nTransfer-Encoding: chunked\r\nContent-Type: application/x-www-form-urlencoded\r\n\r\n"
    . "4\r\na=1&\r\n3\r\nb=2\r\n0\r\nX-Trace: done\r\n\r\n";
$length = Http::input($chunked, $conn);
ok($length === strlen($chunked), 'HTTP chunked frame length');
$request = Http::decode($chunked, $conn);
ok($request->post('a') === '1' && $request->post('b') === '2', 'HTTP chunked body decode');
ok($request->trailer('x-trace') === 'done', 'HTTP chunked trailers');

[$chunkedServer, $chunkedPeer] = connectionPair();
$chunkedConnection = new TcpConnection(new Select(), $chunkedServer, '127.0.0.1:12345');
$chunkedConnection->protocol = Http::class;
$incrementalHeader = "POST /incremental HTTP/1.1\r\nHost: example.test\r\nTransfer-Encoding: chunked\r\n\r\n";
$incrementalBuffer = $incrementalHeader;
ok(Http::input($incrementalBuffer, $chunkedConnection) === 0, 'HTTP chunked parser waits for body');
$incrementalBuffer .= "2\r\nx";
ok(
    Http::input($incrementalBuffer, $chunkedConnection) === 0
    && $chunkedConnection->context->httpChunkedParserState['mode'] === 'data',
    'HTTP chunked parser retains partial payload state'
);
$incrementalBuffer .= "y\r\n";
ok(Http::input($incrementalBuffer, $chunkedConnection) === 0, 'HTTP chunked parser resumes partial payload');
$cursorAdvanced = true;
for ($index = 0; $index < 64; $index++) {
    $incrementalBuffer .= "1\r\nx\r\n";
    $cursorAdvanced = Http::input($incrementalBuffer, $chunkedConnection) === 0
        && $chunkedConnection->context->httpChunkedParserState['pos'] === strlen($incrementalBuffer)
        && $cursorAdvanced;
}
ok($cursorAdvanced, 'HTTP chunked parser advances its cursor');
$incrementalBuffer .= "0\r\nX-Trace: done\r";
ok(Http::input($incrementalBuffer, $chunkedConnection) === 0, 'HTTP chunked parser waits for trailer terminator');
$incrementalBuffer .= "\n\r\n";
ok(Http::input($incrementalBuffer, $chunkedConnection) === strlen($incrementalBuffer), 'HTTP chunked parser completes incremental frame');
$incrementalRequest = Http::decode($incrementalBuffer, $chunkedConnection);
ok(
    $incrementalRequest->rawBody() === 'xy' . str_repeat('x', 64)
    && $incrementalRequest->trailer('x-trace') === 'done',
    'HTTP chunked incremental body and trailers decode'
);
ok(
    $incrementalRequest instanceof \localzet\Server\Protocols\HttpRequestInterface
    && $incrementalRequest->getMethod() === 'POST'
    && $incrementalRequest->getScheme() === 'http'
    && $incrementalRequest->getAuthority() === 'example.test'
    && $incrementalRequest->getPath() === '/incremental'
    && $incrementalRequest->getProtocolVersion() === '1.1'
    && $incrementalRequest->getBody() === 'xy' . str_repeat('x', 64)
    && $incrementalRequest->getTrailers() === ['x-trace' => 'done'],
    'HTTP request exposes protocol-neutral metadata contract'
);
$unifiedHttpRequest = null;
$unifiedHttpConnection = null;
$legacyHttpMessageDispatched = false;
$unifiedHttpResponseAccepted = false;
$httpHandlerServer = new WorkerPolicySmokeServer();
$httpHandlerServer->maxRequests = 1;
$httpHandlerServer->onHttpRequest = static function (\localzet\Server\Protocols\HttpRequestInterface $request, \localzet\Server\Connection\ConnectionInterface $connection) use (&$unifiedHttpRequest, &$unifiedHttpConnection, &$unifiedHttpResponseAccepted): void {
    $unifiedHttpRequest = $request;
    $unifiedHttpConnection = $connection;
    $unifiedHttpResponseAccepted = $request->respond(204);
};
$httpHandlerServer->onMessage = static function () use (&$legacyHttpMessageDispatched): void {
    $legacyHttpMessageDispatched = true;
};
$httpHandlerServer->dispatchMessage($chunkedConnection, $incrementalRequest);
ok(
    $unifiedHttpRequest === $incrementalRequest
    && $unifiedHttpConnection === $chunkedConnection
    && $unifiedHttpResponseAccepted
    && !$legacyHttpMessageDispatched,
    'shared HTTP callback responds without changing legacy callback behavior'
);
ok($httpHandlerServer->recycleReasons === ['max_requests'], 'shared HTTP callback enforces worker request limit');
$incrementalRequest->destroy();
$chunkedConnection->destroy();
fclose($chunkedPeer);

// Multipart parser keeps ordinary fields and upload metadata separate and owns
// the temporary file lifecycle through Request::destroy().
$boundary = '----localzet-smoke-boundary';
$multipartBody = "--{$boundary}\r\n"
    . "Content-Disposition: form-data; name=\"title\"\r\n\r\n"
    . "demo\r\n"
    . "--{$boundary}\r\n"
    . "Content-Disposition: form-data; name=\"upload\"; filename=\"note.txt\"\r\n"
    . "Content-Type: text/plain\r\n\r\n"
    . "hello upload\r\n"
    . "--{$boundary}--\r\n";
$multipartRaw = "POST /upload HTTP/1.1\r\nHost: example.test\r\n"
    . "Content-Type: multipart/form-data; boundary={$boundary}\r\n"
    . 'Content-Length: ' . strlen($multipartBody) . "\r\n\r\n"
    . $multipartBody;
$multipartRequest = new Request($multipartRaw);
$upload = $multipartRequest->file('upload');
ok(
    $multipartRequest->post('title') === 'demo'
    && is_array($upload)
    && ($upload['name'] ?? '') === 'note.txt'
    && is_file((string)($upload['tmp_name'] ?? ''))
    && file_get_contents((string)$upload['tmp_name']) === 'hello upload',
    'HTTP multipart field and upload parsing'
);
$uploadTmp = (string)$upload['tmp_name'];
$multipartRequest->destroy();
ok(!is_file($uploadTmp), 'HTTP multipart temp file cleanup');

$multipartLimit = Request::$maxMultipartParts;
$uploadDir = sys_get_temp_dir() . '/localzet-multipart-limit-' . bin2hex(random_bytes(4));
mkdir($uploadDir, 0700);
$previousUploadDir = Http::uploadTmpDir();
Http::uploadTmpDir($uploadDir);
Request::$maxMultipartParts = 2;
$limitedBoundary = '----localzet-limited-multipart';
$limitedMultipartBody = "--{$limitedBoundary}\r\n"
    . "Content-Disposition: form-data; name=\"first\"\r\n\r\none\r\n"
    . "--{$limitedBoundary}\r\n"
    . "Content-Disposition: form-data; name=\"upload\"; filename=\"blocked.txt\"\r\n\r\nfile\r\n"
    . "--{$limitedBoundary}\r\n"
    . "Content-Disposition: form-data; name=\"third\"\r\n\r\nthree\r\n"
    . "--{$limitedBoundary}--\r\n";
$limitedMultipartRaw = "POST /upload HTTP/1.1\r\nHost: example.test\r\n"
    . "Content-Type: multipart/form-data; boundary={$limitedBoundary}\r\n"
    . 'Content-Length: ' . strlen($limitedMultipartBody) . "\r\n\r\n"
    . $limitedMultipartBody;
$limitedMultipart = new Request($limitedMultipartRaw);
$partLimitRejected = false;
try {
    $limitedMultipart->post();
} catch (LengthException) {
    $partLimitRejected = true;
}
ok(
    $partLimitRejected && (glob($uploadDir . '/localzet-upload-*') ?: []) === [],
    'HTTP multipart part limit rejects before creating upload files'
);
$limitedMultipart->destroy();
$atLimitBody = "--{$limitedBoundary}\r\n"
    . "Content-Disposition: form-data; name=\"first\"\r\n\r\none\r\n"
    . "--{$limitedBoundary}\r\n"
    . "Content-Disposition: form-data; name=\"second\"\r\n\r\ntwo\r\n"
    . "--{$limitedBoundary}--\r\n";
$atLimitRaw = "POST /upload HTTP/1.1\r\nHost: example.test\r\n"
    . "Content-Type: multipart/form-data; boundary={$limitedBoundary}\r\n"
    . 'Content-Length: ' . strlen($atLimitBody) . "\r\n\r\n"
    . $atLimitBody;
$atLimitRequest = new Request($atLimitRaw);
ok($atLimitRequest->post('second') === 'two', 'HTTP multipart request at configured part limit parses');
$atLimitRequest->destroy();
Request::$maxMultipartParts = $multipartLimit;
Http::uploadTmpDir($previousUploadDir);
removeSmokeFixture($uploadDir);

// Response: header injection не проходит.
$response = new Response(200, ['X-Test' => "safe\r\nInjected: yes"], 'body');
$encoded = (string)$response;
ok(!str_contains($encoded, "\r\nInjected: yes\r\n"), 'HTTP response header sanitization');

// Opt-in gzip compression is request-aware and preserves HEAD semantics.
if (function_exists('gzencode')) {
    $compressRequest = new Request("GET /gzip HTTP/1.1\r\nHost: example.test\r\nAccept-Encoding: br;q=1, gzip;q=0.8\r\n\r\n");
    $compressible = str_repeat('localzet-protocol-', 512);
    $compressedResponse = (new Response(200, ['Content-Type' => 'text/plain'], $compressible))
        ->withCompressionForRequest($compressRequest, 128);
    $compressedBody = $compressedResponse->rawBody();
    ok(
        $compressedResponse->getHeader('Content-Encoding') === 'gzip'
        && is_string($compressedBody)
        && gzdecode($compressedBody) === $compressible,
        'HTTP opt-in gzip compression'
    );
    ok(
        stripos((string)$compressedResponse->getHeader('Vary'), 'Accept-Encoding') !== false,
        'HTTP gzip Vary header'
    );

    $gzipRejected = new Request("GET /gzip HTTP/1.1\r\nHost: example.test\r\nAccept-Encoding: gzip;q=0, *;q=1\r\n\r\n");
    $notCompressed = (new Response(200, [], $compressible))->withCompressionForRequest($gzipRejected, 128);
    ok($notCompressed->getHeader('Content-Encoding') === null, 'HTTP gzip q=0 respected');

    $headRequest = new Request("HEAD /gzip HTTP/1.1\r\nHost: example.test\r\nAccept-Encoding: gzip\r\n\r\n");
    $headResponse = (new Response(200, [], $compressible))->withCompressionForRequest($headRequest, 128);
    $headEncoded = (string)$headResponse;
    ok(
        $headResponse->getHeader('Content-Encoding') === 'gzip'
        && str_ends_with($headEncoded, "\r\n\r\n"),
        'HTTP gzip HEAD suppresses body'
    );
}

ok((string)new Chunk('abc') === "3\r\nabc\r\n", 'HTTP chunk serialization');
$sse = (string)new ServerSentEvents("line1\nline2", 'update', '42', 1500);
ok(
    str_contains($sse, "event: update\n") && str_contains($sse, "data: line2\n") && str_ends_with($sse, "\n\n"),
    'Server-Sent Events serialization'
);


// HTTP framing: ambiguous / malformed requests must be rejected before application decode.
foreach ([
             "GET / HTTP/1.1\r\nUser-Agent: test\r\n\r\n" => 'HTTP/1.1 Host required',
             "POST / HTTP/1.1\r\nHost: example.test\r\nContent-Length: 1\r\nContent-Length: 2\r\n\r\na" => 'duplicate Content-Length rejected',
             "POST / HTTP/1.1\r\nHost: example.test\r\nTransfer-Encoding: chunked\r\nContent-Length: 4\r\n\r\n0\r\n\r\n" => 'TE + Content-Length rejected',
             "GET / HTTP/1.1\r\nHost: one.test\r\nHost: two.test\r\n\r\n" => 'duplicate Host rejected',
             "GET / HTTP/1.1\r\nHost: example.test:99999\r\n\r\n" => 'invalid Host port rejected',
             "GET / HTTP/1.1\r\nHost: example.test\r\nX-Test: safe\x01value\r\n\r\n" => 'HTTP control bytes in header values rejected',
             "POST / HTTP/1.0\r\nExpect: 100-continue\r\nContent-Length: 1\r\n\r\na" => 'HTTP/1.0 Expect rejected',
             "POST / HTTP/1.1\r\nHost: example.test\r\nTransfer-Encoding: chunked\r\nTrailer: Content-Length\r\n\r\n0\r\nContent-Length: 10\r\n\r\n" => 'forbidden framing trailer rejected',
         ] as $invalid => $label) {
    [$badServer, $badPeer] = connectionPair();
    $bad = new TcpConnection(new Select(), $badServer, '127.0.0.1:12345');
    $bad->protocol = Http::class;
    ok(Http::input($invalid, $bad) === 0, $label);
    $bad->destroy();
    fclose($badPeer);
}

// Forwarded client IP is trusted only when the socket peer is an explicitly trusted proxy.
[$proxyServer, $proxyPeer] = connectionPair();
$proxyConnection = new TcpConnection(new Select(), $proxyServer, '127.0.0.1:12345');
$proxyRequest = new Request("GET / HTTP/1.1\r\nHost: example.test\r\nX-Forwarded-For: 203.0.113.7\r\n\r\n");
$proxyRequest->connection = $proxyConnection;
Request::$trustedProxies = [];
ok($proxyRequest->getRequestIp() === '127.0.0.1', 'untrusted forwarded IP ignored');
Request::$trustedProxies = ['127.0.0.1'];
ok($proxyRequest->getRequestIp() === '203.0.113.7', 'trusted proxy forwarded IP accepted');
Request::$trustedProxies = [];
$proxyRequest->destroy();
$proxyConnection->destroy();
fclose($proxyPeer);

// File session backend roundtrip + explicit flush.
$sessionDir = sys_get_temp_dir() . '/localzet-session-smoke-' . bin2hex(random_bytes(4));
Session::setHandler(new FileSessionHandler($sessionDir));
$sessionId = bin2hex(random_bytes(32));
$session = new Session($sessionId);
$session->put(['user' => 42, 'nullable' => null]);
$session->save();
$reloaded = new Session($sessionId);
ok($reloaded->get('user') === 42 && $reloaded->exists('nullable') && !$reloaded->has('nullable'), 'HTTP session roundtrip');
$reloaded->flush();
$reloaded->save();
$empty = new Session($sessionId);
ok($empty->all() === [], 'HTTP session flush');
removeSmokeFixture($sessionDir);

// HTTP/1.1 chunked response must never emit conflicting Content-Length.
$chunkedHead = (string)(new Response(200))->withChunkedTransfer();
ok(str_contains($chunkedHead, "Transfer-Encoding: chunked\r\n")
    && !str_contains($chunkedHead, "Content-Length:"), 'HTTP chunked response has no Content-Length');

// HTTP conditional/range file serving.
$fileFixture = sys_get_temp_dir() . '/localzet-http-range-' . bin2hex(random_bytes(4)) . '.txt';
file_put_contents($fileFixture, 'abcdefghij');

$rangeRequest = new Request("GET /asset HTTP/1.1\r\nHost: example.test\r\nRange: bytes=2-5\r\n\r\n");
$rangeResponse = (new Response())->withFileForRequest($rangeRequest, $fileFixture);
$rangeEncoded = Http::encode($rangeResponse, $conn);
ok(str_starts_with($rangeEncoded, 'HTTP/1.1 206') && str_ends_with($rangeEncoded, 'cdef'), 'HTTP single byte range');
ok(str_contains($rangeEncoded, 'Content-Range: bytes 2-5/10'), 'HTTP Content-Range header');

$headRequest = new Request("HEAD /asset HTTP/1.1\r\nHost: example.test\r\nRange: bytes=2-5\r\n\r\n");
$headEncoded = Http::encode((new Response())->withFileForRequest($headRequest, $fileFixture), $conn);
[$headHeaders, $headBody] = explode("\r\n\r\n", $headEncoded, 2);
ok(str_starts_with($headHeaders, 'HTTP/1.1 206') && str_contains($headHeaders, 'Content-Length: 4') && $headBody === '', 'HTTP HEAD range without file read body');

$etagProbe = (new Response())->withFile($fileFixture);
$etag = (string)$etagProbe->getHeader('ETag');
$conditionalRequest = new Request("GET /asset HTTP/1.1\r\nHost: example.test\r\nIf-None-Match: {$etag}\r\n\r\n");
$conditionalEncoded = Http::encode((new Response())->withFileForRequest($conditionalRequest, $fileFixture), $conn);
ok(str_starts_with($conditionalEncoded, 'HTTP/1.1 304') && !str_contains($conditionalEncoded, 'abcdefghij'), 'HTTP ETag conditional request');

$invalidRangeRequest = new Request("GET /asset HTTP/1.1\r\nHost: example.test\r\nRange: bytes=99-100\r\n\r\n");
$invalidRangeEncoded = Http::encode((new Response())->withFileForRequest($invalidRangeRequest, $fileFixture), $conn);
ok(str_starts_with($invalidRangeEncoded, 'HTTP/1.1 416') && str_contains($invalidRangeEncoded, 'Content-Range: bytes */10'), 'HTTP invalid range response');

$failedMatchRequest = new Request("GET /asset HTTP/1.1\r\nHost: example.test\r\nIf-Match: \"not-current\"\r\n\r\n");
$failedMatchEncoded = Http::encode((new Response())->withFileForRequest($failedMatchRequest, $fileFixture), $conn);
ok(str_starts_with($failedMatchEncoded, 'HTTP/1.1 412'), 'HTTP If-Match precondition');

$oldDate = gmdate('D, d M Y H:i:s', max(0, filemtime($fileFixture) - 60)) . ' GMT';
$unmodifiedRequest = new Request("GET /asset HTTP/1.1\r\nHost: example.test\r\nIf-Unmodified-Since: {$oldDate}\r\n\r\n");
$unmodifiedEncoded = Http::encode((new Response())->withFileForRequest($unmodifiedRequest, $fileFixture), $conn);
ok(str_starts_with($unmodifiedEncoded, 'HTTP/1.1 412'), 'HTTP If-Unmodified-Since precondition');
removeSmokeFixture($fileFixture);

// Expect: 100-continue отправляется один раз до получения body.
[$continueServer, $continuePeer] = connectionPair();
$continueConnection = new TcpConnection(new Select(), $continueServer, '127.0.0.1:12345');
$continueConnection->protocol = Http::class;
$expectHead = "POST /upload HTTP/1.1\r\nHost: example.test\r\nContent-Length: 4\r\nExpect: 100-continue\r\n\r\n";
$expectedLength = Http::input($expectHead, $continueConnection);
ok($expectedLength === strlen($expectHead) + 4, 'HTTP Expect frame predicts body length');
Http::input($expectHead, $continueConnection);
stream_set_blocking($continuePeer, false);
usleep(20_000);
$continueRaw = fread($continuePeer, 8192);
ok(substr_count((string)$continueRaw, '100 Continue') === 1, 'HTTP 100 Continue sent once');
$continueConnection->destroy();
fclose($continuePeer);

// Idle timeout opt-in: default remains unlimited, configured socket is reaped.
[$idleServer, $idlePeer] = connectionPair();
$idleLoop = new Select();
$idleConnection = new TcpConnection($idleLoop, $idleServer, '127.0.0.1:12345');
$idleConnection->setIdleTimeout(0.01);
$idleLoop->delay(0.04, static fn () => $idleLoop->stop());
$idleLoop->run();
ok($idleConnection->getStatus() === TcpConnection::STATUS_CLOSED, 'TCP idle timeout');
fclose($idlePeer);

// Frame protocol roundtrip.
$packet = Frame::encode('payload', $conn);
ok(Frame::input($packet, $conn) === strlen($packet), 'Frame protocol length');
ok(Frame::decode($packet, $conn) === 'payload', 'Frame protocol decode');

$redisFrame = "*2\r\n$3\r\nGET\r\n$4\r\nkey1\r\n";
ok(Redis::input($redisFrame, $conn) === strlen($redisFrame), 'Redis array frame length');
ok(Redis::decode($redisFrame, $conn) === ['GET', 'key1'], 'Redis array decode');

$redisDeepFrame = str_repeat("*1\r\n", 64) . "+ok\r\n";
ok(Redis::input($redisDeepFrame, $conn) === strlen($redisDeepFrame), 'Redis nested frame within depth limit');
$redisTooDeepFrame = str_repeat("*1\r\n", 65) . "+no\r\n";
$redisRejected = false;
try {
    Redis::input($redisTooDeepFrame, $conn);
} catch (RuntimeException) {
    $redisRejected = true;
}
ok($redisRejected, 'Redis excessive nesting rejected');

$redisTooManyValues = "*100001\r\n";
$redisRejected = false;
try {
    Redis::input($redisTooManyValues, $conn);
} catch (RuntimeException) {
    $redisRejected = true;
}
ok($redisRejected, 'Redis excessive array element count rejected');

// Async UDP: application scheme должен кодироваться поверх UDP, а не становиться transport scheme.
$udpServer = stream_socket_server('udp://127.0.0.1:0', $udpErrno, $udpError, STREAM_SERVER_BIND);
if ($udpServer === false) {
    throw new RuntimeException("Unable to create UDP fixture: $udpError");
}
$udpAddress = (string)stream_socket_get_name($udpServer, false);
[, $udpPort] = explode(':', $udpAddress, 2);
$udpClient = new AsyncUdpConnection('text://127.0.0.1:' . $udpPort, [], new Select());
ok($udpClient->send('udp-ping') === true, 'Async UDP send');
stream_set_timeout($udpServer, 1);
$udpPayload = stream_socket_recvfrom($udpServer, 65535);
ok($udpPayload === "udp-ping\n", 'Async UDP application protocol scheme');
$udpClient->close();
fclose($udpServer);

$httpsServer = new Server('https://127.0.0.1:0');
ok($httpsServer->protocol === Http::class && $httpsServer->transport === 'ssl', 'HTTPS negotiates HTTP versions on one listener');
$httpServer = new Server('http://127.0.0.1:0');
ok($httpServer->protocol === Http::class && $httpServer->transport === 'tcp', 'Plain HTTP remains available for reverse-proxy upstreams');

// WebSocket server handshake.
$conn->protocol = Websocket::class;
$key = base64_encode(random_bytes(16));
$handshake = "GET /socket HTTP/1.1\r\nHost: example.test\r\nUpgrade: websocket\r\nConnection: keep-alive, Upgrade\r\nSec-WebSocket-Key: {$key}\r\nSec-WebSocket-Version: 13\r\n\r\n";
$length = Websocket::input($handshake, $conn);
ok($length === strlen($handshake), 'WebSocket handshake framing');
ok(Websocket::decode($handshake, $conn) === null, 'WebSocket handshake not emitted as message');
stream_set_blocking($peerSock, false);
usleep(20_000);
$upgrade = fread($peerSock, 8192);
ok(str_contains($upgrade, '101 Switching Protocols') && str_contains($upgrade, 'Sec-WebSocket-Accept:'), 'WebSocket handshake response');

// WebSocket opening handshake rejects ambiguous duplicate security headers.
[$dupWsServer, $dupWsPeer] = connectionPair();
$dupWs = new TcpConnection(new Select(), $dupWsServer, '127.0.0.1:12345');
$dupWs->protocol = Websocket::class;
$dupKey1 = base64_encode(random_bytes(16));
$dupKey2 = base64_encode(random_bytes(16));
$duplicateHandshake = "GET /socket HTTP/1.1\r\n"
    . "Host: example.test\r\n"
    . "Upgrade: websocket\r\n"
    . "Connection: Upgrade\r\n"
    . "Sec-WebSocket-Key: {$dupKey1}\r\n"
    . "Sec-WebSocket-Key: {$dupKey2}\r\n"
    . "Sec-WebSocket-Version: 13\r\n\r\n";
ok(Websocket::input($duplicateHandshake, $dupWs) === 0, 'WebSocket duplicate key rejected');
stream_set_blocking($dupWsPeer, false);
usleep(20_000);
$duplicateReject = fread($dupWsPeer, 8192);
ok(str_starts_with((string)$duplicateReject, 'HTTP/1.1 400'), 'WebSocket ambiguous handshake response');
$dupWs->destroy();
fclose($dupWsPeer);

// WebSocket Host validation follows HTTP rules, including the real port range.
[$badHostWsServer, $badHostWsPeer] = connectionPair();
$badHostWs = new TcpConnection(new Select(), $badHostWsServer, '127.0.0.1:12345');
$badHostWs->protocol = Websocket::class;
$badHostKey = base64_encode(random_bytes(16));
$badHostHandshake = "GET /socket HTTP/1.1\r\nHost: example.test:99999\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: {$badHostKey}\r\nSec-WebSocket-Version: 13\r\n\r\n";
ok(Websocket::input($badHostHandshake, $badHostWs) === 0, 'WebSocket invalid Host port rejected');
$badHostWs->destroy();
fclose($badHostWsPeer);

[$oldWsServer, $oldWsPeer] = connectionPair();
$oldWs = new TcpConnection(new Select(), $oldWsServer, '127.0.0.1:12345');
$oldWs->protocol = Websocket::class;
$oldKey = base64_encode(random_bytes(16));
$oldHandshake = "GET /socket HTTP/1.0\r\nHost: example.test\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: {$oldKey}\r\nSec-WebSocket-Version: 13\r\n\r\n";
ok(Websocket::input($oldHandshake, $oldWs) === 0, 'WebSocket requires HTTP/1.1 opening handshake');
$oldWs->destroy();
fclose($oldWsPeer);

// Masked client text frame.
$payload = 'hello';
$mask = "\x01\x02\x03\x04";
$masked = $payload;
for ($i = 0; $i < strlen($masked); $i++) {
    $masked[$i] = $masked[$i] ^ $mask[$i & 3];
}
$clientFrame = chr(0x81) . chr(0x80 | strlen($payload)) . $mask . $masked;
ok(Websocket::input($clientFrame, $conn) === strlen($clientFrame), 'WebSocket masked frame length');
ok(Websocket::decode($clientFrame, $conn) === 'hello', 'WebSocket masked frame decode');

// Fragmented messages are delivered only after the final continuation frame and
// the aggregate payload is bounded by maxPackageSize, not only each frame.
$makeMaskedFrame = static function (string $payload, int $opcode, bool $fin): string {
    $mask = "\x05\x06\x07\x08";
    $masked = $payload;
    for ($i = 0; $i < strlen($masked); $i++) {
        $masked[$i] = $masked[$i] ^ $mask[$i & 3];
    }
    return chr(($fin ? 0x80 : 0x00) | $opcode) . chr(0x80 | strlen($payload)) . $mask . $masked;
};
$fragmentA = $makeMaskedFrame('hel', 0x1, false);
$fragmentB = $makeMaskedFrame('lo', 0x0, true);
ok(Websocket::decode($fragmentA, $conn) === null, 'WebSocket first fragment is buffered');
ok(Websocket::decode($fragmentB, $conn) === 'hello', 'WebSocket fragmented message reassembly');

[$limitedWsServer, $limitedWsPeer] = connectionPair();
$limitedWs = new TcpConnection(new Select(), $limitedWsServer, '127.0.0.1:12345');
$limitedWs->protocol = Websocket::class;
$limitedWs->maxPackageSize = 4;
$limitedWs->context->websocketHandshake = true;
$partOne = $makeMaskedFrame('abc', 0x1, false);
$partTwo = $makeMaskedFrame('de', 0x0, true);
ok(Websocket::input($partOne, $limitedWs) === strlen($partOne), 'WebSocket limited first fragment accepted');
Websocket::decode($partOne, $limitedWs);
ok(Websocket::input($partTwo, $limitedWs) === strlen($partTwo), 'WebSocket limited continuation frame accepted');
Websocket::decode($partTwo, $limitedWs);
ok(
    in_array($limitedWs->getStatus(), [TcpConnection::STATUS_ENDING, TcpConnection::STATUS_CLOSING, TcpConnection::STATUS_CLOSED], true),
    'WebSocket aggregate fragmented message limit'
);
$limitedWs->destroy();
fclose($limitedWsPeer);

// Log rotation is serialized and retains the triggering previous log.
$oldLogFile = Server::$logFile;
$oldLogMax = Server::$logFileMaxSize;
$oldDaemonize = Server::$daemonize;
$logBase = sys_get_temp_dir() . '/localzet-log-smoke-' . getmypid() . '.log';
removeSmokeFixture($logBase);
removeSmokeFixture($logBase . '.lock');
foreach (glob($logBase . '.*.*') ?: [] as $archive) {
    removeSmokeFixture($archive);
}
Server::$logFile = $logBase;
Server::$logFileMaxSize = 32;
Server::$daemonize = true;
Server::log(str_repeat('A', 64));
Server::log('second-line');
$archives = glob($logBase . '.*.*') ?: [];
ok(count($archives) === 1 && str_contains((string)file_get_contents($logBase), 'second-line'), 'multi-process-safe log rotation');
Server::$logFile = $oldLogFile;
Server::$logFileMaxSize = $oldLogMax;
Server::$daemonize = $oldDaemonize;
removeSmokeFixture($logBase);
removeSmokeFixture($logBase . '.lock');
foreach ($archives as $archive) {
    removeSmokeFixture($archive);
}

// Event loop timer.
$fired = false;
$loop2 = new Select();
$loop2->delay(0.001, static function () use (&$fired, $loop2): void {
    $fired = true;
    $loop2->stop();
});
$loop2->run();
ok($fired, 'Select event-loop timer');

// Event backend resolution is explicit: requested backends never silently
// degrade to another implementation.
$selectedLoop = EventLoopFactory::create('select');
ok($selectedLoop instanceof Select, 'EventLoopFactory explicit Select backend');
$capabilities = EventLoopFactory::capabilities();
ok(($capabilities['select'] ?? false) === true, 'EventLoopFactory capability report');
$unknownRejected = false;
try {
    EventLoopFactory::create('definitely-not-a-loop');
} catch (RuntimeException) {
    $unknownRejected = true;
}
ok($unknownRejected, 'EventLoopFactory rejects unknown backend');

$conn->destroy();
fclose($peerSock);


ok(Server::UI_SAFE_LENGTH === 4, 'legacy UI_SAFE_LENGTH compatibility constant');
ok(isset(Server::ERROR_TYPE[E_ERROR]), 'legacy ERROR_TYPE compatibility table');
ok(Server::ERROR_TYPE[2048] === 'E_STRICT', 'E_STRICT mapping avoids deprecated constant access');
ok(property_exists(Server::class, 'outputStream'), 'legacy outputStream compatibility property');

echo "All smoke tests passed.\n";
