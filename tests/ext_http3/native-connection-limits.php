<?php

declare(strict_types=1);

/**
 * @package     Localzet Server
 * @link        https://github.com/localzet/Server
 * @author      Ivan Zorin <creator@localzet.com>
 * @copyright   Copyright © 2016-2026 Localzet Group. All rights reserved.
 * @license     https://www.gnu.org/licenses/agpl-3.0 GNU Affero General Public License v3.0
 */

use Localzet\Server\Native\Http3Endpoint;

$certificate = $argv[1] ?? '';
$privateKey = $argv[2] ?? '';
$initialPacketPath = $argv[3] ?? '';
$remotePort = (int)($argv[4] ?? 0);
$localPort = (int)($argv[5] ?? 0);
$initialPacket = file_get_contents($initialPacketPath);

if (!is_string($initialPacket) || $initialPacket === '' || $remotePort < 1 || $localPort < 1) {
    throw new RuntimeException('A captured QUIC Initial packet and valid endpoint ports are required.');
}

$endpoint = new Http3Endpoint([
    'certificate' => $certificate,
    'private_key' => $privateKey,
    'max_connections' => 1,
    'max_half_open_connections' => 1,
    'idle_timeout_ms' => 1000,
]);
$endpoint->receive(
    $initialPacket,
    "127.0.0.1:$remotePort",
    "127.0.0.1:$localPort",
);

if ($endpoint->nextTimeout() === null) {
    throw new RuntimeException('The QUIC Initial packet did not create timeout state.');
}

$sentBytes = 0;
foreach ($endpoint->drainOutput() as $item) {
    $sentBytes += strlen($item['datagram']);
}

$closed = false;
$deadline = microtime(true) + 8;
while (microtime(true) < $deadline && !$closed) {
    $delay = $endpoint->nextTimeout();
    if ($delay !== null && $delay > 0) {
        usleep((int)(min($delay, 0.05) * 1_000_000));
    }

    $endpoint->handleTimeout();
    foreach ($endpoint->drainOutput() as $item) {
        $sentBytes += strlen($item['datagram']);
    }
    foreach ($endpoint->pollEvents() as $event) {
        if (($event['type'] ?? null) === 'closed') {
            $closed = true;
            break;
        }
    }
}

if (!$closed) {
    throw new RuntimeException('The half-open QUIC connection did not expire within its idle timeout bound.');
}
if ($sentBytes === 0) {
    throw new RuntimeException('The unvalidated QUIC peer produced no output to evaluate for anti-amplification.');
}
if ($sentBytes > 3 * strlen($initialPacket)) {
    throw new RuntimeException('An unvalidated QUIC peer exceeded the 3x anti-amplification limit.');
}

echo "HTTP3_HALF_OPEN_IDLE_TIMEOUT_CLEANED=ok\n";
echo "HTTP3_PREVALIDATION_ANTI_AMPLIFICATION_LIMIT=ok\n";
