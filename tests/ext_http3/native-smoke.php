<?php

declare(strict_types=1);

/**
 * @package     Localzet Server
 * @link        https://github.com/localzet/Server
 * @author      Ivan Zorin <creator@localzet.com>
 * @copyright   Copyright © 2016-2026 Localzet Group. All rights reserved.
 * @license     https://www.gnu.org/licenses/agpl-3.0 GNU Affero General Public License v3.0
 */

use localzet\Server;
use localzet\Server\Connection\Http3Connection;
use localzet\Server\Protocols\Http3;
use Localzet\Server\Native\Http3Endpoint;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$certificate = $argv[1] ?? '';
$privateKey = $argv[2] ?? $certificate;
if ($certificate === '' || !is_file($certificate) || !is_file($privateKey)) {
    throw new RuntimeException('Pass existing PEM certificate and private key paths.');
}

try {
    new Http3Endpoint([
        'certificate' => $certificate,
        'private_key' => $privateKey,
        'max_connections' => 1,
        'max_half_open_connections' => 2,
    ]);
    throw new RuntimeException('Invalid HTTP/3 connection limits were accepted.');
} catch (ValueError) {
}

$endpoint = new Http3Endpoint([
    'certificate' => $certificate,
    'private_key' => $privateKey,
    'max_connections' => 1,
    'max_half_open_connections' => 1,
]);
foreach (["\x00", str_repeat("\x00", 1200), str_repeat("\xff", 65535)] as $datagram) {
    $endpoint->receive($datagram, '127.0.0.1:12345', '127.0.0.1:4433');
}

if ($endpoint->pollEvents() !== [] || $endpoint->drainOutput() !== []) {
    throw new RuntimeException('Malformed QUIC datagrams created HTTP/3 events or output.');
}

try {
    $endpoint->receive("\x00", 'not-an-address', '127.0.0.1:4433');
    throw new RuntimeException('Invalid QUIC peer address was accepted.');
} catch (ValueError) {
}

echo "HTTP3_NATIVE_LIMITS_AND_MALFORMED_INPUT=ok\n";

Server::getEventLoop();
$wildcardServer = new Server('h3://0.0.0.0:0', [
    'ssl' => [
        'local_cert' => $certificate,
        'local_pk' => $privateKey,
    ],
]);
try {
    $wildcardServer->listen();
    throw new RuntimeException('The h3:// listener accepted an unspecified local address.');
} catch (InvalidArgumentException $exception) {
    if (!str_contains($exception->getMessage(), 'specific local IP address')) {
        throw $exception;
    }
} finally {
    $wildcardServer->unlisten();
}

echo "HTTP3_WILDCARD_LISTENER_REJECTED=ok\n";

$relistenServer = new Server('h3://127.0.0.1:0', [
    'ssl' => [
        'local_cert' => $certificate,
        'local_pk' => $privateKey,
    ],
]);
$statesProperty = new ReflectionProperty(Http3::class, 'states');
$serverId = spl_object_id($relistenServer);
$relistenServer->listen();
$firstEndpoint = $statesProperty->getValue()[$serverId]['endpoint'] ?? null;
if (!$firstEndpoint instanceof Http3Endpoint) {
    throw new RuntimeException('The first h3:// listen did not initialize its endpoint.');
}
$staleConnection = new Http3Connection(1, '127.0.0.1:12345', '127.0.0.1:4433', $relistenServer);
$relistenServer->unlisten();
if (isset($statesProperty->getValue()[$serverId]) || isset($relistenServer->connections[$staleConnection->id])) {
    throw new RuntimeException('The h3:// unlisten left endpoint or connection state behind.');
}
$relistenServer->listen();
$secondEndpoint = $statesProperty->getValue()[$serverId]['endpoint'] ?? null;
if (!$secondEndpoint instanceof Http3Endpoint || $secondEndpoint === $firstEndpoint) {
    throw new RuntimeException('The h3:// relisten did not create a fresh endpoint.');
}
$relistenServer->unlisten();

echo "HTTP3_UNLISTEN_RELISTEN_CLEANS_STATE=ok\n";
