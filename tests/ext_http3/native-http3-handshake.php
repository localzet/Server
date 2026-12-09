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

[$script, $remote, $certificate, $untrusted, $settings] = $argv;

function verifyHttp3Handshake(string $remote, string $ca, string $name, bool $success, string $settings, bool $manualCredit = false): void
{
    if (is_file($settings)) {
        unlink($settings);
    }
    $endpoint = new Http3Endpoint([
        'client' => 1,
        'ca_file' => $ca,
        'max_connections' => 1,
        'max_half_open_connections' => 1,
        'idle_timeout_ms' => 3000,
        'max_streams' => 7,
        'max_body_bytes' => 16384,
        'manual_response_credit' => $manualCredit ? 1 : 0,
    ]);
    $socket = stream_socket_client('udp://' . $remote, $errno, $error, 2);
    if (!is_resource($socket)) {
        throw new RuntimeException($error, $errno);
    }
    try {
        stream_set_blocking($socket, false);
        $local = stream_socket_get_name($socket, false);
        if (!is_string($local)) {
            throw new RuntimeException('Unable to determine local UDP address.');
        }
        try {
            $endpoint->connect($remote, $local, '127.0.0.1');
            throw new RuntimeException('IP address accepted as TLS DNS name.');
        } catch (ValueError) {
        }
        $id = $endpoint->connect($remote, $local, $name);
        $connected = false;
        $pending = [];
        $responses = 0;
        $downloadId = null;
        $downloadBytes = 0;
        $downloadChunks = 0;
        $downloadHeaders = false;
        $unconsumed = 0;
        $creditPausedUntil = null;
        $creditResumed = false;
        $downloadHash = hash_init('sha256');
        $uploadId = null;
        $upload = str_repeat("0123456789abcdef\x00", 4096);
        $uploadOffset = 0;
        $uploadFinished = false;
        $uploadWritableEvents = 0;
        $payload = str_repeat("h3\x00body", 2048);
        $firstOutput = true;
        $deadline = hrtime(true) + 8_000_000_000;
        while (hrtime(true) < $deadline) {
            $packets = $endpoint->drainOutput();
            if ($firstOutput && ($packets === [] || strlen($packets[0]['datagram']) < 1200)) {
                throw new RuntimeException('HTTP/3 client did not emit a padded Initial.');
            }
            $firstOutput = false;
            foreach ($packets as $packet) {
                if ($packet['address'] !== $remote || fwrite($socket, $packet['datagram']) !== strlen($packet['datagram'])) {
                    throw new RuntimeException('HTTP/3 client UDP output failed.');
                }
            }
            $read = [$socket];
            $write = $except = [];
            if (stream_select($read, $write, $except, 0, 10000) === false) {
                throw new RuntimeException('HTTP/3 client UDP select failed.');
            }
            if ($read !== []) {
                $packet = stream_socket_recvfrom($socket, 65535);
                if (is_string($packet) && $packet !== '') {
                    $endpoint->receive($packet, $remote, $local);
                }
            }
            if (($timeout = $endpoint->nextTimeout()) !== null && $timeout <= 0.0) {
                $endpoint->handleTimeout();
            }
            if ($uploadId !== null && !$uploadFinished) {
                if ($uploadOffset < strlen($upload)) {
                    $chunk = substr($upload, $uploadOffset, 4096);
                    $written = $endpoint->writeRequestBody($id, $uploadId, $chunk);
                    if ($written < 0 || $written > strlen($chunk)) {
                        throw new RuntimeException('Invalid streaming upload acceptance.');
                    }
                    $uploadOffset += $written;
                    if ($written > 0 && $uploadOffset < strlen($upload)
                        && $endpoint->writeRequestBody($id, $uploadId, substr($upload, $uploadOffset, 1)) !== 0) {
                        throw new RuntimeException('Streaming upload accepted a second unacknowledged block.');
                    }
                }
                if ($uploadOffset === strlen($upload)) {
                    $endpoint->finishRequestBody($id, $uploadId);
                    $endpoint->finishRequestBody($id, $uploadId);
                    $uploadFinished = true;
                }
            }
            if ($manualCredit && !$creditResumed && $creditPausedUntil !== null
                && hrtime(true) >= $creditPausedUntil) {
                // Без consume DATA не может превысить initial_max_stream_data.
                if ($downloadBytes <= 0 || $downloadBytes > 16384 || $downloadBytes !== $unconsumed) {
                    throw new RuntimeException('Manual receive window was not respected.');
                }
                $creditResumed = true;
                // Ошибочное подтверждение не должно менять ledger или credit.
                foreach ([[$downloadId, $unconsumed + 1], [$downloadId, -1],
                    [$downloadId + 4, 1], [$downloadId + 2, 1]] as [$stream, $bytes]) {
                    try {
                        $endpoint->consumeResponseBody($id, $stream, $bytes);
                        throw new RuntimeException('Invalid receive credit accepted.');
                    } catch (ValueError) {
                    }
                }
                $endpoint->consumeResponseBody($id, $downloadId, 0);
                $endpoint->consumeResponseBody($id, $downloadId, $unconsumed - 1);
                $unconsumed = 1;
            }
            foreach ($endpoint->pollEvents() as $event) {
                if ($event['connection_id'] !== $id) {
                    throw new RuntimeException('Unexpected HTTP/3 client connection ID.');
                }
                if ($event['type'] === 'connected') {
                    if (!$success || $connected) {
                        throw new RuntimeException('Unexpected verified HTTP/3 handshake.');
                    }
                    $connected = true;
                    try {
                        $endpoint->submitResponse($id, 0, 200, [], '');
                        throw new RuntimeException('Client accepted server response submission.');
                    } catch (LogicException) {
                    }
                    foreach ([
                        ['GET', 'other.example', '/get', [], ''],
                        ["G\x00ET", 'localhost', '/get', [], ''],
                        ['CONNECT', 'localhost', '/get', [], ''],
                        ['GET', 'localhost', '/bad#fragment', [], ''],
                        ['POST', 'localhost', '/echo', ['Content-Length' => '1'], 'bad'],
                        ['POST', 'localhost', '/echo', ['Content-Length' => ['3', '3']], 'bad'],
                        ['GET', 'localhost', '/get', ['TE' => ['trailers', 'gzip']], ''],
                        ['GET', 'localhost', '/get', ['Host' => 'other.example'], ''],
                        ['GET', 'localhost', '/get', ['X-Test' => "bad\r\nvalue"], ''],
                    ] as $invalid) {
                        try {
                            $endpoint->submitRequest($id, ...$invalid);
                            throw new RuntimeException('Invalid HTTP/3 request was accepted.');
                        } catch (ValueError) {
                        }
                    }
                    foreach ([
                        ['POST', '/echo', ['Content-Length' => (string)strlen($payload)], $payload, 200, $payload],
                        ['GET', '/get', [], '', 200, 'ok'],
                        ['HEAD', '/head', [], '', 200, ''],
                        ['GET', '/empty', [], '', 204, ''],
                        ['GET', '/cached', [], '', 304, ''],
                    ] as [$method, $path, $headers, $body, $status, $expected]) {
                        $streamId = $endpoint->submitRequest($id, $method, 'localhost', $path, $headers, $body);
                        if ($streamId === null || isset($pending[$streamId]) || $streamId !== count($pending) * 4) {
                            throw new RuntimeException('Unexpected HTTP/3 request stream ID.');
                        }
                        $pending[$streamId] = [$status, $expected, $path];
                    }
                    $uploadId = $endpoint->submitRequest(
                        $id,
                        'POST',
                        'localhost',
                        '/upload-digest',
                        ['Content-Length' => (string)strlen($upload)],
                        '',
                        true
                    );
                    if ($uploadId !== 20) {
                        throw new RuntimeException('Unable to open streaming upload.');
                    }
                    $pending[$uploadId] = [200, hash('sha256', $upload), '/upload-digest'];
                    try {
                        $endpoint->finishRequestBody($id, $uploadId);
                        throw new RuntimeException('Premature upload FIN accepted.');
                    } catch (ValueError) {
                    }
                    try {
                        $endpoint->writeRequestBody($id, $uploadId, $upload . '!');
                        throw new RuntimeException('Oversized upload accepted.');
                    } catch (ValueError) {
                    }
                    $downloadId = $endpoint->submitRequest(
                        $id,
                        'GET',
                        'localhost',
                        '/download',
                        [],
                        '',
                        false,
                        true
                    );
                    if ($downloadId !== 24) {
                        throw new RuntimeException('Unable to open streaming download.');
                    }
                    $pending[$downloadId] = [200, '', '/download'];
                    if ($manualCredit) {
                        try {
                            $endpoint->consumeResponseBody($id, $downloadId, 1);
                            throw new RuntimeException('Receive credit accepted before delivery.');
                        } catch (ValueError) {
                        }
                    } else {
                        try {
                            $endpoint->consumeResponseBody($id, $downloadId, 1);
                            throw new RuntimeException('Disabled manual credit was accepted.');
                        } catch (LogicException) {
                        }
                    }
                    try {
                        $endpoint->submitRequest($id, 'GET', 'localhost', '/get', [], '');
                        throw new RuntimeException('HTTP/3 lifetime request limit was not enforced.');
                    } catch (LogicException) {
                    }
                } elseif ($event['type'] === 'response_headers') {
                    if ($event['stream_id'] !== $downloadId || $downloadHeaders
                        || $event['status'] !== 200 || ($event['headers']['x-stream'] ?? []) !== ['yes']) {
                        throw new RuntimeException('Invalid streaming response headers.');
                    }
                    $downloadHeaders = true;
                } elseif ($event['type'] === 'response_data') {
                    if ($event['stream_id'] !== $downloadId || !$downloadHeaders
                        || !isset($pending[$downloadId]) || $event['offset'] !== (string)$downloadBytes
                        || $event['data'] === '') {
                        throw new RuntimeException('Invalid streaming response chunk/order.');
                    }
                    hash_update($downloadHash, $event['data']);
                    $downloadBytes += strlen($event['data']);
                    ++$downloadChunks;
                    if ($manualCredit) {
                        $unconsumed += strlen($event['data']);
                        $creditPausedUntil ??= hrtime(true) + 250_000_000;
                        if ($creditResumed) {
                            // Оставляем один байт до terminal response: кредит
                            // должен пережить закрытие нативного потока.
                            $endpoint->consumeResponseBody($id, $downloadId, $unconsumed - 1);
                            $unconsumed = 1;
                        }
                    }
                } elseif ($event['type'] === 'request_writable') {
                    if ($event['stream_id'] !== $uploadId) {
                        throw new RuntimeException('Unexpected streaming upload writable event.');
                    }
                    ++$uploadWritableEvents;
                } elseif ($event['type'] === 'response') {
                    if (!$connected || !isset($pending[$event['stream_id']])) {
                        throw new RuntimeException('Unexpected HTTP/3 response.');
                    }
                    [$status, $expected, $path] = $pending[$event['stream_id']];
                    if ($event['status'] !== $status || $event['body'] !== $expected) {
                        throw new RuntimeException('HTTP/3 response status/body mismatch: ' . $path);
                    }
                    if ($path === '/echo' && (($event['headers']['set-cookie'] ?? []) !== ['a=1', 'b=2']
                        || isset($event['headers']['link']) || ($event['trailers']['x-trailer'] ?? []) !== ['done'])) {
                        throw new RuntimeException('HTTP/3 informational/final headers or trailers mismatch.');
                    }
                    if ($path === '/download' && (!$downloadHeaders || $downloadChunks < 2
                        || $downloadBytes !== strlen($upload) || $event['body_bytes'] !== (string)$downloadBytes
                        || hash_final($downloadHash) !== hash('sha256', $upload)
                        || ($event['trailers']['x-trailer'] ?? []) !== ['done'])) {
                        throw new RuntimeException('Streaming download digest, byte count or trailers mismatch.');
                    }
                    if ($path === '/download' && $manualCredit) {
                        if (!$creditResumed || $unconsumed !== 1) {
                            throw new RuntimeException('Manual receive credit lifecycle mismatch.');
                        }
                        $endpoint->consumeResponseBody($id, $downloadId, $unconsumed);
                        $unconsumed = 0;
                        try {
                            $endpoint->consumeResponseBody($id, $downloadId, 1);
                            throw new RuntimeException('Duplicate receive credit accepted.');
                        } catch (ValueError) {
                        }
                    }
                    unset($pending[$event['stream_id']]);
                    ++$responses;
                } elseif ($event['type'] === 'closed') {
                    if ($success || $connected) {
                        throw new RuntimeException('Verified HTTP/3 client closed before all responses: '
                            . json_encode(['event' => $event, 'connected' => $connected,
                                'responses' => $responses, 'pending_streams' => array_keys($pending)]));
                    }
                    if ($endpoint->getRoutingStats() !== ['connections' => 0, 'active_cids' => 0, 'initial_aliases' => 0]) {
                        throw new RuntimeException('Rejected HTTP/3 handshake leaked routing entries.');
                    }
                    return;
                } else {
                    throw new RuntimeException('Unexpected HTTP/3 client event: ' . json_encode($event));
                }
            }
            // TLS success недостаточен: независимый peer должен разобрать SETTINGS.
            clearstatcache(true, $settings);
            if ($connected && $responses === 7 && $pending === []
                && is_file($settings) && file_get_contents($settings) === 'ok') {
                if (!$uploadFinished || $uploadWritableEvents < 2) {
                    throw new RuntimeException('Streaming upload was not incrementally acknowledged.');
                }
                $endpoint->closeConnection($id);
                foreach ($endpoint->drainOutput() as $packet) {
                    fwrite($socket, $packet['datagram']);
                }
                if ($endpoint->getRoutingStats() !== ['connections' => 0, 'active_cids' => 0, 'initial_aliases' => 0]) {
                    throw new RuntimeException('HTTP/3 close leaked routing entries.');
                }
                return;
            }
        }
        throw new RuntimeException('HTTP/3 client test exceeded deadline: '
            . json_encode(['connected' => $connected, 'responses' => $responses,
                'pending_streams' => array_keys($pending)]));
    } finally {
        fclose($socket);
    }
}

foreach ([
    ['client' => 2],
    ['manual_response_credit' => 1],
    ['client' => 1, 'manual_response_credit' => 2],
    ['client' => 1, 'alpn' => 'raw'],
    ['client' => 1, 'certificate' => $certificate],
] as $options) {
    try {
        new Http3Endpoint($options);
        throw new RuntimeException('Invalid HTTP/3 client options were accepted.');
    } catch (ValueError) {
    }
}

verifyHttp3Handshake($remote, $certificate, 'localhost', true, $settings);
echo "HTTP3_NATIVE_CLIENT_RETRY_SETTINGS=ok\n";
echo "HTTP3_NATIVE_CLIENT_MULTIPLEXED_REQUEST_RESPONSE=ok\n";
echo "HTTP3_NATIVE_CLIENT_REQUEST_VALIDATION_AND_LIMITS=ok\n";
echo "HTTP3_NATIVE_CLIENT_STREAMING_UPLOAD=ok\n";
echo "HTTP3_NATIVE_CLIENT_STREAMING_DOWNLOAD=ok\n";
verifyHttp3Handshake($remote, $certificate, 'localhost', true, $settings, true);
echo "HTTP3_NATIVE_CLIENT_MANUAL_RESPONSE_CREDIT=ok\n";
verifyHttp3Handshake($remote, $certificate, 'wrong.example', false, $settings);
echo "HTTP3_NATIVE_CLIENT_HOSTNAME_REJECTED=ok\n";
verifyHttp3Handshake($remote, $untrusted, 'localhost', false, $settings);
echo "HTTP3_NATIVE_CLIENT_UNTRUSTED_REJECTED=ok\n";
