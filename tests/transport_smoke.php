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

echo "TRANSPORT_CONTRACTS=ok\n";
