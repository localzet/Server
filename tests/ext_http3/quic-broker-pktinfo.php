<?php

declare(strict_types=1);

use localzet\Server\Events\Select;
use localzet\Server\Transport\Quic\QuicIpcChannel;
use localzet\Server\Transport\Quic\QuicSocketBroker;
use Localzet\Server\Native\QuicEndpoint;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$udp = stream_socket_server('udp://0.0.0.0:0', $errno, $error, STREAM_SERVER_BIND);
$sink = stream_socket_server('udp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);
if (!is_resource($udp) || !is_resource($sink)) {
    throw new RuntimeException($error);
}
[$left, $right] = QuicIpcChannel::pair();
$channel = new QuicIpcChannel($left);
$worker = new QuicIpcChannel($right);
$broker = new QuicSocketBroker(
    $udp,
    new Select(),
    [$channel],
    random_bytes(32),
    static function (Throwable $error): void {
        throw $error;
    },
    packetInfo: true,
);
try {
    $bound = stream_socket_get_name($udp, false);
    $port = (int)substr($bound, strrpos($bound, ':') + 1);
    $peer = stream_socket_get_name($sink, false);
    $source = '127.0.0.2:' . $port;
    $wrongPort = $port === 65535 ? 65534 : $port + 1;
    // Отсутствующий local, wildcard source и чужой порт не должны уходить в UDP.
    foreach ([null, '0.0.0.0:' . $port, '127.0.0.2:' . $wrongPort, $source] as $local) {
        if (!$worker->send($peer, 'test', $local)) {
            throw new RuntimeException('IPC fixture send failed.');
        }
    }
    $broker->dispatchReadable($left);
    $read = [$sink];
    $write = $except = [];
    if (stream_select($read, $write, $except, 1) !== 1
        || QuicEndpoint::receiveUdpPacket($sink) !== ['address' => $source, 'datagram' => 'test']
        || QuicEndpoint::receiveUdpPacket($sink) !== null) {
        throw new RuntimeException('Broker sent malformed path or lost valid output.');
    }
    $stats = $broker->statistics();
    if ($stats['malformed'] !== 3 || $stats['sent'] !== 1) {
        throw new RuntimeException('Invalid source rejection counters: ' . json_encode($stats));
    }
    echo "QUIC_BROKER_PKTINFO_MALFORMED_PATH=ok\n";
} finally {
    $broker->close();
    fclose($left);
    fclose($right);
    fclose($udp);
    fclose($sink);
}
