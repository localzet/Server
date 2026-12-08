<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use localzet\Server;
use localzet\Server\Connection\AsyncTcpConnection;
use localzet\Server\Connection\AsyncUdpConnection;
use localzet\Server\Connection\Http3Connection;
use localzet\Server\Connection\TcpConnection;
use localzet\Server\Connection\UdpConnection;
use localzet\Server\Events\Select;
use localzet\Server\Protocols\Text;
use localzet\Server\Transport\ByteStreamInterface;
use localzet\Server\Transport\DatagramEndpointInterface;
use localzet\Server\Transport\EndpointInterface;

function transportOk(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
    echo "OK: $message\n";
}

$loop = new Select();
$pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
if ($pair === false) {
    throw new RuntimeException('Unable to create stream fixture.');
}
[$socket, $peer] = $pair;
$tcp = new TcpConnection($loop, $socket);
transportOk($tcp instanceof EndpointInterface && $tcp instanceof ByteStreamInterface && !$tcp instanceof DatagramEndpointInterface, 'TCP exposes byte stream capabilities');
$tcp->protocol = Text::class;
transportOk($tcp->send('raw', true) === true && fread($peer, 3) === 'raw', 'TCP raw mode bypasses application codec');
$tcp->destroy();
fclose($peer);
transportOk(is_subclass_of(AsyncTcpConnection::class, ByteStreamInterface::class), 'async TCP inherits byte stream contract');

$server = new Server();
$h3 = new Http3Connection(1, '127.0.0.1:1234', '127.0.0.1:443', $server);
transportOk($h3 instanceof EndpointInterface && !$h3 instanceof ByteStreamInterface && !$h3 instanceof DatagramEndpointInterface, 'HTTP/3 is an endpoint, not a byte stream or raw datagram endpoint');
$h3->nativeClosed();

$udpSocket = stream_socket_server('udp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);
if ($udpSocket === false) {
    throw new RuntimeException("Unable to create datagram fixture: $error");
}
stream_set_timeout($udpSocket, 1);
$address = stream_socket_get_name($udpSocket, false);
$client = new AsyncUdpConnection('text://' . $address, [], $loop);
transportOk($client instanceof DatagramEndpointInterface && !$client instanceof ByteStreamInterface, 'async UDP exposes datagram capabilities');
$client->maxPackageSize = 4;
transportOk($client->getMaxDatagramSize() === 4, 'UDP configured payload limit');
transportOk($client->sendDatagram('raw') && stream_socket_recvfrom($udpSocket, 65535, 0, $remote) === 'raw', 'UDP raw datagram bypasses application codec');
transportOk($client->sendDatagram('') && stream_socket_recvfrom($udpSocket, 65535) === '', 'connected UDP sends zero-length datagram');
transportOk($client->sendDatagram('1234') && stream_socket_recvfrom($udpSocket, 65535) === '1234', 'UDP sends full datagram at limit');
transportOk(!$client->sendDatagram('12345'), 'UDP rejects oversized outgoing datagram');
transportOk($client->send('ok') === true && stream_socket_recvfrom($udpSocket, 65535) === "ok\n", 'legacy UDP send still encodes application message');

$reply = new UdpConnection($loop, $udpSocket, $remote);
transportOk($reply instanceof DatagramEndpointInterface && !$reply instanceof ByteStreamInterface, 'server-side UDP exposes datagram capabilities');
$client->protocol = null;
$received = [];
$errors = [];
$client->onMessage = static function (AsyncUdpConnection $connection, string $payload) use (&$received): void {
    $received[] = $payload;
};
$client->onError = static function (AsyncUdpConnection $connection, int $code, string $message) use (&$errors): void {
    $errors[] = $message;
};
transportOk($reply->sendDatagram('12345') && $reply->sendDatagram('') && $reply->sendDatagram('next'), 'server UDP sends independent datagrams including empty payload');
for ($i = 0; $i < 3; $i++) {
    $client->baseRead($client->getSocket());
}
transportOk($received === ['', 'next'] && count($errors) === 1, 'oversized UDP receive drops entire packet, empty packet survives');
$reply->close();
transportOk(is_resource($udpSocket), 'server UDP peer does not own listening socket');
$client->close();
fclose($udpSocket);

// Заполняем буфер ОС до EAGAIN: проверка не зависит от скорости сети.
$sourcePair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
$destinationPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
if ($sourcePair === false || $destinationPair === false) {
    throw new RuntimeException('Unable to create raw relay socket pairs.');
}
[$sourceSocket, $sourcePeer] = $sourcePair;
[$destinationSocket, $destinationPeer] = $destinationPair;
$relayLoop = new Select();
$source = new TcpConnection($relayLoop, $sourceSocket);
$destination = new TcpConnection($relayLoop, $destinationSocket);
$destination->maxSendBufferSize = 1024;
stream_set_blocking($destinationPeer, false);
$prefill = 0;
for ($i = 0; $i < 4096; $i++) {
    $n = fwrite($destinationSocket, str_repeat('x', 8192));
    if ($n === false || $n === 0) {
        break;
    }
    $prefill += $n;
}
transportOk($prefill > 0 && $i < 4096, 'destination kernel send buffer is saturated');
\localzet\Server\Transport\RawStreamRelay::attach($source, $destination);
$payload = str_repeat('0123456789abcdef', 512);
transportOk(fwrite($sourcePeer, $payload) === strlen($payload), 'source has more bytes than destination queue limit');
$source->baseRead($sourceSocket);
transportOk($source->bytesRead === 1024 && $destination->getSendBufferQueueSize() === 1024, 'raw relay reads only available send queue capacity');
$source->baseRead($sourceSocket);
transportOk($source->bytesRead === 1024, 'raw relay pauses before overflow');
$discarded = 0;
while (($chunk = fread($destinationPeer, 65536)) !== false && $chunk !== '') {
    $discarded += strlen($chunk);
}
transportOk($discarded === $prefill, 'test drains saturated kernel buffer');
$forwarded = '';
for ($i = 0; $i < 100 && strlen($forwarded) < strlen($payload); $i++) {
    $destination->baseWrite($destinationSocket);
    $source->baseRead($sourceSocket);
    while (($chunk = fread($destinationPeer, 65536)) !== false && $chunk !== '') {
        $forwarded .= $chunk;
    }
    transportOk($destination->getSendBufferQueueSize() <= 1024, 'raw relay queue remains bounded');
}
transportOk($forwarded === $payload && $source->getStatus() === TcpConnection::STATUS_ESTABLISHED && $destination->getStatus() === TcpConnection::STATUS_ESTABLISHED, 'raw relay resumes and preserves every byte under backpressure');
$source->destroy();
$destination->destroy();
fclose($sourcePeer);
fclose($destinationPeer);

// QUIC output использует общую ограниченную очередь UDP-датаграмм.
$queue = new \localzet\Server\Transport\DatagramOutputQueue(5, 3);
$packetA = ['address' => '127.0.0.1:10001', 'datagram' => 'abc'];
$packetB = ['address' => '127.0.0.1:10002', 'datagram' => 'de'];
$packetC = ['address' => '127.0.0.1:10003', 'datagram' => ''];
$queue->appendBatch([$packetA, $packetB]);
transportOk($queue->getByteCount() === 5 && $queue->getPacketCount() === 2, 'datagram queue counts bytes and packets');
transportOk($queue->peek() === $packetA && $queue->peek() === $packetA, 'would-block retry keeps first datagram intact');
$rejected = false;
try {
    $queue->appendBatch([$packetC, $packetA]);
} catch (OverflowException) {
    $rejected = true;
}
transportOk($rejected && $queue->getByteCount() === 5 && $queue->getPacketCount() === 2, 'datagram batch overflow is atomic');
$rejected = false;
try {
    $queue->acknowledge(2);
} catch (LogicException) {
    $rejected = true;
}
transportOk($rejected && $queue->peek() === $packetA, 'partial write cannot discard datagram');
$queue->appendBatch([$packetC]);
$rejected = false;
try {
    $queue->appendBatch([$packetC]);
} catch (OverflowException) {
    $rejected = true;
}
transportOk($rejected && $queue->getPacketCount() === 3, 'empty datagrams obey packet count limit');
$queue->acknowledge(3);
transportOk($queue->peek() === $packetB && $queue->getByteCount() === 2, 'datagram queue preserves FIFO order and peer addresses');
$queue->acknowledge(2);
transportOk(!$queue->isEmpty() && $queue->getByteCount() === 0 && $queue->peek() === $packetC, 'zero-byte packet remains pending');
$queue->acknowledge(0);
transportOk($queue->isEmpty() && $queue->peek() === null, 'datagram queue drains cleanly');
$queue->appendBatch([$packetA]);
$queue->acknowledge(3);
transportOk($queue->isEmpty() && $queue->getByteCount() === 0, 'datagram queue can be reused after drain');

// Проверяем общий UDP I/O независимо от нативной библиотеки HTTP/3.
$io = \localzet\Server\Transport\DatagramSocketIo::class;
$ioSocket = stream_socket_server('udp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);
$ioPeer = stream_socket_server('udp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);
if (!is_resource($ioSocket) || !is_resource($ioPeer)) {
    throw new RuntimeException('Unable to create datagram I/O fixtures.');
}
stream_set_blocking($ioSocket, false);
stream_set_blocking($ioPeer, false);
$ioAddress = stream_socket_get_name($ioSocket, false);
$ioPeerAddress = stream_socket_get_name($ioPeer, false);
try {
    transportOk($io::receive($ioSocket) === null, 'nonblocking datagram receive distinguishes no packet');
    transportOk($io::send($ioPeer, $ioAddress, '') === 0, 'datagram I/O sends empty packet');
    transportOk($io::receive($ioSocket) === ['address' => $ioPeerAddress, 'datagram' => ''], 'datagram I/O receives empty packet with sender address');
    $ioQueue = new \localzet\Server\Transport\DatagramOutputQueue(16, 3);
    $ioQueue->appendBatch([
        ['address' => $ioPeerAddress, 'datagram' => 'abc'],
        ['address' => $ioPeerAddress, 'datagram' => ''],
        ['address' => $ioPeerAddress, 'datagram' => 'def'],
    ]);
    $writes = [];
    transportOk($io::flush($ioSocket, $ioQueue, static function (int $bytes) use (&$writes): void {
        $writes[] = $bytes;
    }), 'datagram I/O flushes bounded queue');
    transportOk($writes === [3, 0, 3] && $ioQueue->isEmpty(), 'datagram I/O accounts for each successful packet');
    $dropQueue = new \localzet\Server\Transport\DatagramOutputQueue(16, 3);
    $dropQueue->appendBatch([
        ['address' => $ioPeerAddress, 'datagram' => 'too-big'],
        ['address' => $ioPeerAddress, 'datagram' => 'ok'],
    ]);
    $dropped = [];
    $sent = [];
    $blocked = true;
    $sender = static function ($socket, string $address, string $data) use (&$blocked): int|false|null {
        if ($data === 'too-big') {
            return false;
        }
        return $blocked ? null : strlen($data);
    };
    $onSent = static function (int $bytes) use (&$sent): void {
        $sent[] = $bytes;
    };
    $onDropped = static function (int $bytes) use (&$dropped): void {
        $dropped[] = $bytes;
    };
    transportOk(!$io::flush($ioSocket, $dropQueue, $onSent, $sender, $onDropped)
        && $dropQueue->getByteCount() === 2 && $sent === [] && $dropped === [7], 'UDP oversize drop does not block following datagram or count as sent');
    $blocked = false;
    transportOk($io::flush($ioSocket, $dropQueue, $onSent, $sender, $onDropped)
        && $dropQueue->isEmpty() && $sent === [2] && $dropped === [7], 'UDP queue resumes after explicit drop and would-block');
    // Маршрутизация сохраняет source tuple; пакеты закрытого пути не перенаправляются.
    $pathQueue = new \localzet\Server\Transport\DatagramOutputQueue(64, 4);
    $pathQueue->appendBatch([
        ['address' => $ioPeerAddress, 'datagram' => 'retired', 'local_address' => 'old'],
        ['address' => $ioPeerAddress, 'datagram' => 'new', 'local_address' => $ioAddress],
    ]);
    $pathsSent = [];
    $pathsDropped = [];
    $resolve = static fn (array $packet) => ($packet['local_address'] ?? '') === $ioAddress ? $ioSocket : null;
    transportOk($io::flush($ioPeer, $pathQueue, static function (int $bytes) use (&$pathsSent): void {
        $pathsSent[] = $bytes;
    }, null, static function (int $bytes) use (&$pathsDropped): void {
        $pathsDropped[] = $bytes;
    }, $resolve) && $pathsSent === [3] && $pathsDropped === [7], 'path queue discards retired route and sends via selected socket');
    foreach (['abc', '', 'def', 'new'] as $expected) {
        transportOk($io::receive($ioPeer) === ['address' => $ioAddress, 'datagram' => $expected], 'datagram I/O preserves packet boundaries and source address');
    }
    transportOk($io::receive($ioPeer) === null, 'no extra datagrams after flush');
} finally {
    fclose($ioSocket);
    fclose($ioPeer);
}

// IPC codec и kernel backpressure не требуют native QUIC.
$ipc = \localzet\Server\Transport\Quic\QuicIpcChannel::class;
foreach (['127.0.0.1:1234', '[::1]:65535'] as $ipcAddress) {
    foreach (['', "bin\0ary", str_repeat('x', 65535)] as $ipcData) {
        $frame = $ipc::encode($ipcAddress, $ipcData);
        transportOk($ipc::decode($frame) === ['address' => $ipcAddress, 'datagram' => $ipcData], 'IPC frame preserves binary payload and numeric address');
    }
}
// v1 сохраняет точное представление для hot upgrade старых worker-ов.
transportOk($ipc::encode('127.0.0.1:1234', 'data') === "Q\x01" . pack('Cnn', 4, 1234, 4)
    . "\x7f\0\0\x01" . str_repeat("\0", 12) . 'data', 'IPC v1 wire compatibility');
foreach ([['127.0.0.1:1234', '127.0.0.2:443'], ['[::1]:65535', '[2001:db8::1]:443']] as [$remote, $local]) {
    foreach (['', "bin\0ary", str_repeat('x', 65535)] as $ipcData) {
        $frame = $ipc::encode($remote, $ipcData, $local);
        transportOk(strlen($frame) === 42 + strlen($ipcData) && $ipc::decode($frame) === [
            'address' => $remote, 'datagram' => $ipcData, 'local_address' => $local,
        ], 'IPC v2 preserves both addresses and payload');
    }
}
$scoped = \localzet\Server\Transport\Quic\QuicAddress::parse('[fe80:0:0:0:0:0:0:1%2147483647]:443');
transportOk($scoped->ip === 'fe80::1' && $scoped->scopeId === 2147483647
    && (string)$scoped === '[fe80::1%2147483647]:443' && $scoped->family() === 6, 'Numeric scoped address canonicalization');
foreach (['[fe80::1]:443', '[fe80::1%0]:443', '[fe80::1%03]:443', '[fe80::1%2147483648]:443',
    '[fe80::1%eth0]:443', '[::1%3]:443', '127.0.0.1%3:443'] as $badAddress) {
    try {
        \localzet\Server\Transport\Quic\QuicAddress::parse($badAddress);
        throw new RuntimeException('Invalid scoped address accepted.');
    } catch (InvalidArgumentException) {
    }
}
foreach ([
    ['[fe80::1%3]:1234', '[fe80::2%3]:443'],
    ['[fe80::1%2147483647]:1234', '[2001:db8::1]:443'],
    ['[2001:db8::1]:1234', '[fe80::2%7]:443'],
] as [$remote, $local]) {
    foreach (['', "bin\0ary", str_repeat('x', 65535)] as $ipcData) {
        $frame = $ipc::encode($remote, $ipcData, $local);
        transportOk(
            substr($frame, 0, 2) === "Q\x03" && strlen($frame) === 50 + strlen($ipcData)
            && $ipc::decode($frame) === ['address' => $remote, 'datagram' => $ipcData, 'local_address' => $local],
            'IPC v3 preserves scoped path and binary payload'
        );
    }
}
$v3 = $ipc::encode('[fe80::1%3]:1234', 'data', '[fe80::2%3]:443');
foreach ([substr($v3, 0, 49), substr($v3, 0, -1), $v3 . 'x',
    substr_replace($v3, pack('NN', 3, 4), 42, 8),
    substr_replace($v3, pack('NN', 0, 0), 42, 8),
    substr_replace($v3, pack('NN', 0x80000000, 3), 42, 8)] as $invalidFrame) {
    try {
        $ipc::decode($invalidFrame);
        throw new RuntimeException('Malformed IPC v3 frame accepted.');
    } catch (UnexpectedValueException) {
    }
}
$v2 = $ipc::encode('127.0.0.1:1234', 'data', '127.0.0.2:443');
$badFamily = $v2;
$badFamily[23] = "\x06";
$badPort = $v2;
$badPort[24] = $badPort[25] = "\0";
$badPadding = $v2;
$badPadding[30] = "\x01";
foreach ([substr($v2, 0, 41), substr($v2, 0, -1), $v2 . 'x', $badFamily, $badPort, $badPadding] as $invalidFrame) {
    try {
        $ipc::decode($invalidFrame);
        throw new RuntimeException('Malformed IPC v2 frame accepted.');
    } catch (UnexpectedValueException) {
    }
}
try {
    $ipc::encode('127.0.0.1:1234', 'data', '[::1]:443');
    throw new RuntimeException('Mixed IPC address families accepted.');
} catch (InvalidArgumentException) {
}
$frame = $ipc::encode('127.0.0.1:1234', 'data');
foreach (['', substr($frame, 0, -1), $frame . 'x', 'X' . substr($frame, 1)] as $invalidFrame) {
    try {
        $ipc::decode($invalidFrame);
        throw new RuntimeException('Malformed IPC frame accepted.');
    } catch (UnexpectedValueException) {
    }
}
[$ipcLeft, $ipcRight] = $ipc::pair();
try {
    $left = new $ipc($ipcLeft);
    $right = new $ipc($ipcRight);
    transportOk($right->receive() === null, 'IPC empty channel is nonblocking');
    $accepted = 0;
    $data = str_repeat('p', 1452);
    while ($accepted < 8192 && $left->send('127.0.0.1:1234', $data)) {
        ++$accepted;
    }
    transportOk($accepted > 0 && $accepted < 8192, 'IPC pressure drops rather than growing userspace memory');
    for ($i = 0; $i < $accepted; ++$i) {
        if ($right->receive() !== ['address' => '127.0.0.1:1234', 'datagram' => $data]) {
            throw new RuntimeException('IPC lost frame boundary.');
        }
    }
    transportOk($right->receive() === null && $left->send('[::1]:443', "\0")
        && $right->receive() === ['address' => '[::1]:443', 'datagram' => "\0"], 'IPC recovers after pressure and preserves IPv6');
    transportOk(
        $left->send('127.0.0.1:1234', "\0", '127.0.0.2:443')
        && $right->receive() === ['address' => '127.0.0.1:1234', 'datagram' => "\0", 'local_address' => '127.0.0.2:443'],
        'IPC v2 real socket preserves local metadata'
    );
} finally {
    fclose($ipcLeft);
    fclose($ipcRight);
}

// Пакетный runtime работает с произвольным движком, без native HTTP/3.
$runtimeSocket = stream_socket_server('udp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);
$runtimePeer = stream_socket_server('udp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);
if (!is_resource($runtimeSocket) || !is_resource($runtimePeer)) {
    throw new RuntimeException('Unable to create packet runtime fixtures.');
}
stream_set_blocking($runtimeSocket, false);
stream_set_blocking($runtimePeer, false);
$runtimeLocal = stream_socket_get_name($runtimeSocket, false);
$runtimeRemote = stream_socket_get_name($runtimePeer, false);
$packetLoop = new Select();
$engine = new class () implements \localzet\Server\Transport\PacketEngineInterface {
    public array $received = [];
    public array $output = [];
    public ?float $timeout = 0.001;
    public int $expired = 0;

    public function receive(string $datagram, string $remoteAddress, string $localAddress): void
    {
        $this->received[] = [$datagram, $remoteAddress, $localAddress];
        $this->output[] = ['address' => $remoteAddress, 'datagram' => 'echo:' . $datagram];
    }

    public function drainOutput(): array
    {
        $batch = $this->output;
        $this->output = [];
        return $batch;
    }

    public function nextTimeout(): ?float
    {
        return $this->timeout;
    }

    public function handleTimeout(): void
    {
        ++$this->expired;
        $this->timeout = null;
    }
};
$runtimeEvents = 0;
$runtimeRead = 0;
$runtimeWritten = 0;
$runtimeErrors = [];
$packetRuntime = new \localzet\Server\Transport\DatagramTransportRuntime(
    $engine,
    $packetLoop,
    $runtimeSocket,
    $runtimeLocal,
    static function () use (&$runtimeEvents): void {
        ++$runtimeEvents;
    },
    static function (int $bytes) use (&$runtimeRead): void {
        $runtimeRead += $bytes;
    },
    static function (int $bytes) use (&$runtimeWritten): void {
        $runtimeWritten += $bytes;
    },
    static function (Throwable $e) use (&$runtimeErrors): void {
        $runtimeErrors[] = $e;
    },
);
try {
    $packetRuntime->receive('ping', $runtimeRemote);
    transportOk($engine->received === [['ping', $runtimeRemote, $runtimeLocal]], 'packet runtime preserves input addresses');
    transportOk($io::receive($runtimePeer) === ['address' => $runtimeLocal, 'datagram' => 'echo:ping'], 'packet engine output reaches real UDP socket');
    transportOk($runtimeRead === 4 && $runtimeWritten === 9 && $runtimeEvents === 1 && !$packetRuntime->hasPendingOutput(), 'packet runtime dispatch and byte accounting');
    $packetRuntime->refreshTimeout();
    transportOk($packetLoop->getTimerCount() === 1, 'packet runtime replaces previous deadline');
    $packetLoop->delay(0.02, static fn () => $packetLoop->stop());
    $packetLoop->run();
    transportOk($engine->expired === 1 && $runtimeEvents === 2 && $runtimeErrors === [], 'packet runtime handles deadline exactly once');
    $engine->timeout = 0.001;
    $packetRuntime->refreshTimeout();
    $packetRuntime->close();
    $packetRuntime->close();
    transportOk($packetLoop->getTimerCount() === 0 && is_resource($runtimeSocket), 'packet runtime cancels its own timer without closing socket');
    $packetRuntime->receive('ignored', $runtimeRemote);
    transportOk(count($engine->received) === 1, 'closed packet runtime ignores stale callbacks');
} finally {
    $packetRuntime->close();
    fclose($runtimeSocket);
    fclose($runtimePeer);
}

// Сокеты принадлежат Server, а операции привязки и watcher lifecycle вынесены.
$listener = \localzet\Server\Runtime\ListenerSocket::bind('tcp://127.0.0.1:0', 'test listener', false, null, 16, false);
$companion = \localzet\Server\Runtime\ListenerSocket::bindCompanionUdp($listener, 'test listener');
transportOk(stream_socket_get_name($listener, false) === stream_socket_get_name($companion, false), 'TCP and companion UDP share actual ephemeral port');
transportOk(!stream_get_meta_data($listener)['blocked'] && !stream_get_meta_data($companion)['blocked'], 'listener sockets are nonblocking');
$listenerAddress = stream_socket_get_name($listener, false);
$connection = stream_socket_client('udp://' . $listenerAddress);
$listenerLoop = new Select();
$receivedCount = 0;
$read = static function ($socket) use (&$receivedCount): void {
    stream_socket_recvfrom($socket, 65535);
    $receivedCount++;
};
\localzet\Server\Runtime\ListenerSocket::resume($companion, $listenerLoop, $read);
\localzet\Server\Runtime\ListenerSocket::pause($companion, $listenerLoop);
fwrite($connection, 'test');
$listenerLoop->delay(0.01, static fn () => $listenerLoop->stop());
$listenerLoop->run();
transportOk($receivedCount === 0, 'paused listener does not dispatch readable events');
\localzet\Server\Runtime\ListenerSocket::resume($companion, $listenerLoop, $read);
$listenerLoop->delay(0.05, static fn () => $listenerLoop->stop());
$listenerLoop->run();
transportOk($receivedCount === 1, 'resumed listener dispatches queued datagram');
\localzet\Server\Runtime\ListenerSocket::close($companion, $listenerLoop);
\localzet\Server\Runtime\ListenerSocket::close($listener, $listenerLoop);
\localzet\Server\Runtime\ListenerSocket::close($listener, $listenerLoop);
transportOk($listener === null && $companion === null, 'listener close clears resources and is idempotent');
fclose($connection);


// Проверяем обе роли QUIC без native расширения. Заглушка хранит только
// вызовы движка: управление направлениями, буфером и EOF проверяет PHP API.
$quicEngine = new class () implements \localzet\Server\Transport\Quic\QuicStreamEngine, \localzet\Server\Transport\Quic\QuicDatagramEngine {
    public array $calls = [];
    public ?int $nextStream = null;
    public int $datagramLimit = 1100;
    public bool $acceptDatagram = true;
    public int $progressCount = 0;

    public function getMaxDatagramSize(int $connectionId): int
    {
        return $this->datagramLimit;
    }

    public function sendDatagram(int $connectionId, string $data): bool
    {
        $this->calls[] = ['datagram', $connectionId, $data];
        return $this->acceptDatagram;
    }

    public function openStream(int $connectionId, bool $bidirectional): ?int
    {
        $this->calls[] = ['open', $connectionId, $bidirectional];
        return $this->nextStream;
    }

    public function getWritableBytes(int $connectionId, int $streamId): int
    {
        return 3;
    }

    public function writeStream(int $connectionId, int $streamId, string $data): int
    {
        $this->calls[] = ['write', $connectionId, $streamId, substr($data, 0, 3)];
        return min(3, strlen($data));
    }

    public function finishStream(int $connectionId, int $streamId): void
    {
        $this->calls[] = ['finish', $connectionId, $streamId];
    }

    public function resetStream(int $connectionId, int $streamId, int $applicationErrorCode): void
    {
        $this->calls[] = ['reset', $connectionId, $streamId, $applicationErrorCode];
    }

    public function stopReceiving(int $connectionId, int $streamId, int $applicationErrorCode): void
    {
        $this->calls[] = ['stop', $connectionId, $streamId, $applicationErrorCode];
    }

    public function consumeStream(int $connectionId, int $streamId, int $bytes): void
    {
        $this->calls[] = ['consume', $connectionId, $streamId, $bytes];
    }

    public function abortConnection(int $connectionId, int $applicationErrorCode): void
    {
        $this->calls[] = ['abort', $connectionId, $applicationErrorCode];
    }

    public function changed(): void
    {
        ++$this->progressCount;
    }
};

foreach ([false, true] as $isServer) {
    $localBit = $isServer ? 1 : 0;
    $remoteBit = $localBit ^ 1;
    $quicEngine->calls = [];
    $quic = new \localzet\Server\Transport\Quic\QuicConnection(
        $quicEngine,
        42,
        '127.0.0.1:1234',
        '127.0.0.1:4433',
        $isServer,
    );
    transportOk($quic->isServer() === $isServer, 'QUIC preserves local endpoint role');
    $receivedDatagrams = [];
    $quic->onDatagram = static function ($connection, string $data) use (&$receivedDatagrams, $quic): void {
        if ($connection !== $quic) {
            throw new RuntimeException('Unexpected DATAGRAM connection.');
        }
        $receivedDatagrams[] = $data;
    };
    $quic->dispatch(['type' => 'datagram', 'data' => "binary\x00"]);
    $quic->dispatch(['type' => 'datagram', 'data' => '']);
    transportOk($receivedDatagrams === ["binary\x00", ''] && $quic->getStreams() === [], 'QUIC DATAGRAM preserves message boundaries without streams');
    $progress = $quicEngine->progressCount;
    $quicEngine->acceptDatagram = true;
    transportOk($quic->getMaxDatagramSize() === 1100 && $quic->sendDatagram(''), 'QUIC DATAGRAM accepts empty message');
    $quicEngine->acceptDatagram = false;
    transportOk(!$quic->sendDatagram('blocked') && $quicEngine->progressCount === $progress + 2, 'QUIC DATAGRAM notifies runtime even when blocked');
    $quicEngine->calls = [];

    $incoming = [];
    $quic->onStream = static function ($stream) use (&$incoming): void {
        $incoming[] = $stream->getId();
    };
    $quicEngine->nextStream = $localBit | 2;
    $send = $quic->openStream(false);
    transportOk($send !== null && $send->isLocallyInitiated() && $send->canSend() && !$send->canReceive(), 'local unidirectional QUIC stream permits only send');
    transportOk($send->write('abcd') === 3, 'QUIC engine accepts a prefix');
    $send->finish();
    transportOk(!$send->canSend(), 'local FIN closes only send direction');

    $remoteUni = $remoteBit | 2;
    $quic->dispatch(['type' => 'stream_data', 'stream_id' => $remoteUni, 'data' => 'abc', 'offset' => 0, 'fin' => true]);
    $receive = $quic->getStream($remoteUni);
    transportOk($incoming === [$remoteUni] && $receive !== null && !$receive->isLocallyInitiated() && !$receive->canSend(), 'remote unidirectional QUIC stream permits only receive');
    transportOk($receive->read(2) === 'ab' && $receive->read(2) === 'c' && $receive->read(1) === null, 'QUIC buffered input survives FIN and ends with EOF');
    transportOk(in_array(['consume', 42, $remoteUni, 2], $quicEngine->calls, true)
        && in_array(['consume', 42, $remoteUni, 1], $quicEngine->calls, true), 'QUIC returns receive credit for bytes actually read');

    $quicEngine->nextStream = $localBit;
    $bidi = $quic->openStream();
    transportOk($bidi !== null && $bidi->canReceive() && $bidi->canSend(), 'local bidirectional QUIC stream supports both directions');
    $bidi->reset(9);
    transportOk(!$bidi->canSend() && $bidi->canReceive(), 'RESET_STREAM does not stop opposite direction');
    $bidi->stopReceiving(10);
    transportOk(!$bidi->canReceive(), 'STOP_SENDING stops receive direction');

    $quic->dispatch(['type' => 'stream_data', 'stream_id' => $localBit + 4, 'data' => 'x', 'offset' => 0, 'fin' => false]);
    transportOk($quic->getStream($localBit + 4) === null, 'unknown local stream is not created by peer events');
    $quic->dispatch(['type' => 'stream_data', 'stream_id' => $remoteBit, 'data' => 'x', 'offset' => 0, 'fin' => false]);
    $peerBidi = $quic->getStream($remoteBit);
    transportOk($peerBidi !== null && $peerBidi->canSend() && $peerBidi->canReceive() && $incoming === [$remoteUni, $remoteBit], 'remote bidirectional stream is dispatched for either role');

    $quicEngine->nextStream = null;
    transportOk($quic->openStream() === null, 'QUIC preserves temporary stream credit exhaustion');
    $quic->abort(11);
    transportOk($quic->isClosed() && $quic->getStreams() === []
        && in_array(['abort', 42, 11], $quicEngine->calls, true), 'QUIC abort closes all streams and forwards application error');
}

echo "TRANSPORT_CONTRACTS=ok\n";

// quic:// разрешается в UDP carrier без подмены byte-stream кодеком.
$quicDefinition = \localzet\Server\Protocols\ProtocolRegistry::resolveListener('quic://127.0.0.1:4433');
transportOk($quicDefinition === ['scheme' => 'quic', 'transport' => 'udp', 'protocol' => null, 'socket' => 'udp://127.0.0.1:4433'], 'QUIC listener resolves to UDP carrier without codec');
