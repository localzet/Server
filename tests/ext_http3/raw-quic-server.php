<?php

declare(strict_types=1);

use Localzet\Server\Native\QuicEndpoint;

[$script, $certificate, $key, $ready, $trace] = $argv;
$options = [
    'certificate' => $certificate,
    'private_key' => $key,
    'alpn' => 'localzet-raw-test/1',
    'max_body_bytes' => getenv('LOCALZET_QUIC_STREAMING') ? 4096 : 1024 * 1024,
    'streaming_receive' => getenv('LOCALZET_QUIC_STREAMING') ? 1 : 0,
    'manual_receive_credit' => getenv('LOCALZET_QUIC_MANUAL_CREDIT') ? 1 : 0,
    'max_streams' => 32,
    'max_datagram_frame_size' => getenv('LOCALZET_QUIC_STREAMING') ? 0 : 1200,
];
foreach (['', 'h3', 'h3-29', str_repeat('a', 256)] as $invalid) {
    try {
        new QuicEndpoint(array_replace($options, ['alpn' => $invalid]));
        throw new RuntimeException('Invalid raw ALPN was accepted.');
    } catch (ValueError) {
    }
}
foreach ([-1, 1201] as $invalidLimit) {
    try {
        new QuicEndpoint(array_replace($options, ['max_datagram_frame_size' => $invalidLimit]));
        throw new RuntimeException('Invalid DATAGRAM frame size accepted.');
    } catch (ValueError) {
    }
}
$endpoint = new QuicEndpoint($options);
if (method_exists($endpoint, 'submitResponse')) {
    throw new RuntimeException('Raw endpoint exposes HTTP response API.');
}
$socket = stream_socket_server('udp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);
if (!is_resource($socket)) {
    throw new RuntimeException($error);
}
stream_set_blocking($socket, false);
$local = stream_socket_get_name($socket, false);
file_put_contents($ready, $local);
$downloads = [];
$lateFin = [];
$downloadPayload = str_repeat(implode('', array_map('chr', range(0, 255))), 512);
$pump = static function (int $connectionId, int $streamId) use ($endpoint, &$downloads, $downloadPayload): void {
    $id = $connectionId . ':' . $streamId;
    if (!isset($downloads[$id])) {
        return;
    }
    $offset = $downloads[$id];
    $written = $endpoint->writeStream($connectionId, $streamId, substr($downloadPayload, $offset));
    if ($written < 0 || $written > 4096) {
        throw new RuntimeException('Unexpected incremental write size.');
    }
    $downloads[$id] += $written;
    if ($written > 0 && $downloads[$id] < strlen($downloadPayload)) {
        if ($endpoint->writeStream($connectionId, $streamId, 'must-not-be-accepted') !== 0) {
            throw new RuntimeException('Unacknowledged block did not apply backpressure.');
        }
    }
    if ($downloads[$id] === strlen($downloadPayload)) {
        unset($downloads[$id]);
        $endpoint->finishStream($connectionId, $streamId);
    }
};
$heldCredits = [];
$manualCredit = (bool)getenv('LOCALZET_QUIC_MANUAL_CREDIT');
$checkedCredit = false;
$deadline = hrtime(true) + 60_000_000_000;
while (hrtime(true) < $deadline) {
    $read = [$socket];
    $write = $except = [];
    if (stream_select($read, $write, $except, 0, 1000) === false) {
        throw new RuntimeException('UDP select failed.');
    }
    if ($read !== []) {
        $packet = stream_socket_recvfrom($socket, 65535, 0, $remote);
        if (is_string($packet) && $packet !== '') {
            $endpoint->receive($packet, $remote, $local);
        }
    }
    if (($timeout = $endpoint->nextTimeout()) !== null && $timeout <= 0.0) {
        $endpoint->handleTimeout();
    }
    clearstatcache(true, $trace . '.release');
    if ($manualCredit && is_file($trace . '.release')) {
        foreach ($heldCredits as [$connectionId, $streamId, $bytes]) {
            $endpoint->consumeStream($connectionId, $streamId, $bytes);
        }
        $heldCredits = [];
    }
    foreach ($endpoint->pollEvents() as $event) {
        if ($event['type'] === 'datagram') {
            if (!$endpoint->sendDatagram($event['connection_id'], $event['data'])) {
                throw new RuntimeException('DATAGRAM echo not accepted.');
            }
            continue;
        }
        if ($event['type'] === 'stream_reset' || $event['type'] === 'stream_closed') {
            if ($event['type'] === 'stream_reset' && $event['error_code'] === 55) {
                $endpoint->submitStream($event['connection_id'], $event['stream_id'], 'reset-observed');
            }
            continue;
        }
        if ($event['type'] === 'stream_writable') {
            $key = $event['connection_id'] . ':' . $event['stream_id'];
            if (isset($lateFin[$key])) {
                unset($lateFin[$key]);
                $endpoint->finishStream($event['connection_id'], $event['stream_id']);
                continue;
            }
            $pump($event['connection_id'], $event['stream_id']);
            continue;
        }
        if ($event['type'] === 'stream_data') {
            if ($manualCredit && $event['data'] !== '') {
                $connectionId = $event['connection_id'];
                $streamId = $event['stream_id'];
                $bytes = strlen($event['data']);
                if (!$checkedCredit) {
                    try {
                        $endpoint->consumeStream($connectionId, $streamId, 4097);
                        throw new RuntimeException('Excess receive credit was accepted.');
                    } catch (ValueError) {
                    }
                    $checkedCredit = true;
                }
                if (!is_file($trace . '.release')) {
                    $heldCredits[] = [$connectionId, $streamId, $bytes];
                } else {
                    $first = intdiv($bytes, 2);
                    $endpoint->consumeStream($connectionId, $streamId, $first);
                    $endpoint->consumeStream($connectionId, $streamId, $bytes - $first);
                }
            }
            // Отмечаем каждую порцию отдельно: клиент проверяет offset и FIN.
            file_put_contents($trace, json_encode([
                'id' => $event['stream_id'],
                'offset' => $event['offset'],
                'length' => strlen($event['data']),
                'fin' => $event['fin'],
                'data' => base64_encode($event['data']),
            ]) . "\n", FILE_APPEND);
            if ($event['offset'] === 0 && $event['data'] === 'stop-read' && !$event['fin']) {
                $endpoint->stopReceiving($event['connection_id'], $event['stream_id'], 77);
                $endpoint->submitStream($event['connection_id'], $event['stream_id'], 'read-stopped');
                continue;
            }
            if ($event['fin'] && $event['bidirectional']) {
                if ($event['offset'] === 0 && $event['data'] === '') {
                    $endpoint->finishStream($event['connection_id'], $event['stream_id']);
                } elseif ($event['data'] === 'reset-write') {
                    $endpoint->resetStream($event['connection_id'], $event['stream_id'], 42);
                } elseif ($event['data'] === 'late-fin') {
                    $lateFin[$event['connection_id'] . ':' . $event['stream_id']] = true;
                    if ($endpoint->writeStream($event['connection_id'], $event['stream_id'], 'delayed-fin') !== 11) {
                        throw new RuntimeException('Late FIN fixture write failed.');
                    }
                } elseif ($event['data'] === 'download') {
                    $downloads[$event['connection_id'] . ':' . $event['stream_id']] = 0;
                    $pump($event['connection_id'], $event['stream_id']);
                } else {
                    $endpoint->submitStream($event['connection_id'], $event['stream_id'], 'received');
                }
            }
            continue;
        }
        if ($event['type'] !== 'stream') {
            continue;
        }
        file_put_contents($trace, json_encode([
            'id' => $event['stream_id'],
            'bidirectional' => $event['bidirectional'],
            'length' => strlen($event['data']),
            'sha256' => hash('sha256', $event['data']),
        ]) . "\n", FILE_APPEND);
        // На удалённом uni-потоке запись и RESET_STREAM недопустимы.
        if (!$event['bidirectional']) {
            $cid = $event['connection_id'];
            $sid = $event['stream_id'];
            if ($endpoint->getWritableBytes($cid, $sid) !== 0) {
                throw new RuntimeException('Receive-only stream reports writable capacity.');
            }
            foreach ([
                static fn () => $endpoint->submitStream($cid, $sid, 'invalid'),
                static fn () => $endpoint->writeStream($cid, $sid, 'invalid'),
                static fn () => $endpoint->finishStream($cid, $sid),
                static fn () => $endpoint->resetStream($cid, $sid, 1),
            ] as $invalidWrite) {
                try {
                    $invalidWrite();
                    throw new RuntimeException('Receive-only stream accepted a write operation.');
                } catch (ValueError) {
                }
            }
        }
        if ($event['data'] === 'datagram-no-peer') {
            if ($endpoint->getMaxDatagramSize($event['connection_id']) !== 0
                || $endpoint->sendDatagram($event['connection_id'], 'invalid')) {
                throw new RuntimeException('DATAGRAM accepted without peer negotiation.');
            }
        }
        if ($event['bidirectional'] && ($event['stream_id'] & 1) === 0) {
            $endpoint->submitStream($event['connection_id'], $event['stream_id'], $event['data']);
        }
        if ($event['data'] === 'open-server-streams') {
            $bidi = $endpoint->openStream($event['connection_id']);
            $uni = $endpoint->openStream($event['connection_id'], false);
            if ($bidi === null || $uni === null || ($bidi & 3) !== 1 || ($uni & 3) !== 3) {
                throw new RuntimeException('Unexpected server stream IDs or flow control.');
            }
            // Локальный uni-поток запрещает STOP_SENDING на своём приёме.
            try {
                $endpoint->stopReceiving($event['connection_id'], $uni, 1);
                throw new RuntimeException('Send-only stream accepted STOP_SENDING.');
            } catch (ValueError) {
            }
            $endpoint->submitStream($event['connection_id'], $bidi, "server-bidi\x00");
            $endpoint->submitStream($event['connection_id'], $uni, "server-uni\x00");
        }
    }
    foreach ($endpoint->drainOutput() as $packet) {
        if (stream_socket_sendto($socket, $packet['datagram'], 0, $packet['address']) !== strlen($packet['datagram'])) {
            throw new RuntimeException('UDP output failed.');
        }
    }
}
