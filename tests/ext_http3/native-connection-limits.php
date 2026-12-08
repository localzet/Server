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
$retryInitialPacketPath = $argv[6] ?? '';
$remotePort = (int)($argv[4] ?? 0);
$localPort = (int)($argv[5] ?? 0);
$initialPacket = file_get_contents($initialPacketPath);
$retryInitialPacket = $retryInitialPacketPath !== '' ? file_get_contents($retryInitialPacketPath) : false;

if (!is_string($initialPacket) || $initialPacket === '' || !is_string($retryInitialPacket)
    || $retryInitialPacket === '' || $remotePort < 1 || $localPort < 1) {
    throw new RuntimeException('Captured QUIC Initial packets and valid endpoint ports are required.');
}

$mutationEndpoint = new Http3Endpoint([
    'certificate' => $certificate,
    'private_key' => $privateKey,
    'max_connections' => 64,
    'max_half_open_connections' => 64,
]);
$mutationCount = min(64, strlen($initialPacket));
for ($offset = 0; $offset < $mutationCount; $offset++) {
    $mutatedPacket = $initialPacket;
    $mutationPosition = intdiv(
        $offset * (strlen($initialPacket) - 1),
        max(1, $mutationCount - 1),
    );
    $mutatedPacket[$mutationPosition] = chr(
        ord($mutatedPacket[$mutationPosition]) ^ (1 << ($offset % 8)),
    );
    $mutationEndpoint->receive(
        $mutatedPacket,
        '127.0.0.1:' . (20000 + $offset),
        "127.0.0.1:$localPort",
    );
    foreach ($mutationEndpoint->pollEvents() as $event) {
        if (($event['type'] ?? null) === 'request') {
            throw new RuntimeException('A mutated QUIC Initial packet reached HTTP request dispatch.');
        }
    }
    $mutationEndpoint->drainOutput();
}
echo "HTTP3_MUTATED_INITIAL_SMOKE=ok cases=$mutationCount\n";
$mutationEndpoint->receive(
    substr($initialPacket, 0, -1),
    '127.0.0.1:20999',
    "127.0.0.1:$localPort",
);
foreach ($mutationEndpoint->pollEvents() as $event) {
    if (($event['type'] ?? null) === 'request') {
        throw new RuntimeException('A truncated QUIC Initial packet reached HTTP request dispatch.');
    }
}
if ($mutationEndpoint->drainOutput() !== []) {
    throw new RuntimeException('A truncated QUIC Initial packet produced output before it was accepted.');
}
echo "HTTP3_TRUNCATED_INITIAL_DROPPED=ok\n";
$undersizedEndpoint = new Http3Endpoint([
    'certificate' => $certificate,
    'private_key' => $privateKey,
    'max_connections' => 1,
    'max_half_open_connections' => 1,
]);
$undersizedEndpoint->receive(
    substr($initialPacket, 0, 1199),
    '127.0.0.1:20998',
    "127.0.0.1:$localPort",
);
if ($undersizedEndpoint->nextTimeout() !== null || $undersizedEndpoint->drainOutput() !== []) {
    throw new RuntimeException('An undersized QUIC Initial datagram allocated state or produced output.');
}
echo "HTTP3_UNDERSIZED_INITIAL_REJECTED=ok\n";
$invalidRetryEndpoint = new Http3Endpoint([
    'certificate' => $certificate,
    'private_key' => $privateKey,
    'max_connections' => 1,
    'max_half_open_connections' => 1,
]);
$invalidRetryEndpoint->receive(
    $retryInitialPacket,
    "127.0.0.1:$remotePort",
    "127.0.0.1:$localPort",
);
if ($invalidRetryEndpoint->nextTimeout() !== null || $invalidRetryEndpoint->drainOutput() !== []) {
    throw new RuntimeException('An invalid or foreign Retry token created state or produced output.');
}
echo "HTTP3_INVALID_RETRY_TOKEN_REJECTED=ok\n";

$boundedOutputEndpoint = new Http3Endpoint([
    'certificate' => $certificate,
    'private_key' => $privateKey,
    'max_connections' => 64,
    'max_half_open_connections' => 64,
    'max_output_bytes' => 1200,
]);
for ($index = 0; $index < 32; $index++) {
    $boundedOutputEndpoint->receive(
        $initialPacket,
        '127.0.0.1:' . (30000 + $index),
        "127.0.0.1:$localPort",
    );
}
$boundedOutput = $boundedOutputEndpoint->drainOutput();
$boundedOutputBytes = array_sum(array_map(
    static fn (array $item): int => strlen($item['datagram']),
    $boundedOutput,
));
if ($boundedOutputBytes === 0 || $boundedOutputBytes > 1200 || count($boundedOutput) >= 32) {
    throw new RuntimeException('The QUIC Retry output queue did not stay within its configured bound.');
}
echo 'HTTP3_OUTPUT_QUEUE_LIMIT=ok packets=' . count($boundedOutput) . " bytes=$boundedOutputBytes\n";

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
