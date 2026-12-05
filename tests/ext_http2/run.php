<?php

/*
 * Localzet Server HTTP/2 extension tests
 * Copyright © 2016-2026 Localzet Group. All rights reserved.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

use Localzet\Server\Native\Http2Session;

function assertSameValue(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function fixture(string $binary, string ...$arguments): string
{
    $command = array_merge([$binary], $arguments);
    $pipes = [];
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to start nghttp2 client fixture.');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);
    if ($status !== 0) {
        throw new RuntimeException('nghttp2 fixture failed (' . $status . '): ' . $stderr);
    }
    return $stdout;
}

if (!extension_loaded('localzet_http2')) {
    throw new RuntimeException('localzet_http2 extension is not loaded.');
}
$binary = $argv[1] ?? '';
if ($binary === '' || !is_executable($binary)) {
    throw new RuntimeException('Pass an executable nghttp2 client fixture path.');
}

$session = new Http2Session([]);
$requestBytes = fixture($binary, 'request');
$events = [];
foreach (str_split($requestBytes, 7) as $chunk) {
    $events = array_merge($events, $session->receive($chunk));
}
assertSameValue(2, count($events), 'multiplexed request count');
$byPath = [];
foreach ($events as $event) {
    $byPath[$event['path']] = $event;
}
assertSameValue('ping', $byPath['/first']['body'], 'first request body');
assertSameValue(['one', 'two'], $byPath['/first']['headers']['x-repeat'], 'repeated request headers');
assertSameValue('pong', $byPath['/second']['body'], 'second request body');
assertSameValue(false, $session->hasPendingResponses(), 'no pending responses before submission');

$session->submitResponse($byPath['/second']['stream_id'], 202, ['content-type' => 'text/plain'], 'yes');
$session->submitResponse($byPath['/first']['stream_id'], 201, ['content-type' => 'text/plain', 'x-reply' => ['one', 'two']], 'ok');
assertSameValue(true, $session->hasPendingResponses(), 'submitted responses remain pending until drained');
$responseBytes = '';
while (($chunk = $session->drain(13)) !== '') {
    if (strlen($chunk) > 13) {
        throw new RuntimeException('drain(maxBytes) returned more bytes than requested.');
    }
    $responseBytes .= $chunk;
}
$responsePath = tempnam(sys_get_temp_dir(), 'h2-response-');
if ($responsePath === false) {
    throw new RuntimeException('Unable to create response fixture.');
}
try {
    if ($responseBytes === '') {
        throw new RuntimeException('HTTP/2 drain returned no response bytes.');
    }
    file_put_contents($responsePath, $responseBytes);
    fixture($binary, 'verify', $responsePath);
} finally {
    unlink($responsePath);
}

$limited = new Http2Session(['max_body_bytes' => 2]);
assertSameValue([], $limited->receive($requestBytes), 'oversized body is reset, not delivered');
$limited->drain();
assertSameValue(false, $limited->isClosed(), 'stream limit keeps session available');

$reset = new Http2Session([]);
$resetEvents = $reset->receive(fixture($binary, 'reset'));
assertSameValue(1, count($resetEvents), 'cancelled stream is removed while other stream survives');
assertSameValue('/second', $resetEvents[0]['path'], 'non-cancelled multiplexed stream remains deliverable');
try {
    $reset->submitResponse(1, 200, [], 'late');
    throw new RuntimeException('Cancelled stream unexpectedly accepted a response.');
} catch (LogicException) {
}
assertSameValue(false, $reset->isClosed(), 'stream reset keeps session available');

$headerLimited = new Http2Session(['max_header_bytes' => 32]);
assertSameValue([], $headerLimited->receive($requestBytes), 'oversized headers are reset, not delivered');
$headerLimited->drain();

$streamLimited = new Http2Session(['max_streams' => 1]);
assertSameValue(1, count($streamLimited->receive($requestBytes)), 'concurrent stream limit');

$bad = new Http2Session([]);
$thrown = false;
try {
    $bad->receive(str_repeat('x', 65537));
} catch (ValueError) {
    $thrown = true;
}
assertSameValue(true, $thrown, 'input chunk limit');

$invalidResponse = new Http2Session([]);
foreach (str_split($requestBytes, 4096) as $chunk) {
    $received = array_merge($received ?? [], $invalidResponse->receive($chunk));
}
$thrown = false;
try {
    $invalidResponse->submitResponse($received[0]['stream_id'], 200, ['connection' => 'close'], 'x');
} catch (ValueError) {
    $thrown = true;
}
assertSameValue(true, $thrown, 'connection-specific response header is rejected');

$thrown = false;
try {
    $invalidResponse->submitResponse($received[0]['stream_id'], 200, ['content-length' => '99'], 'x');
} catch (ValueError) {
    $thrown = true;
}
assertSameValue(true, $thrown, 'mismatched response content-length is rejected');

$thrown = false;
try {
    $invalidResponse->submitResponse($received[0]['stream_id'], 204, [], 'x');
} catch (ValueError) {
    $thrown = true;
}
assertSameValue(true, $thrown, 'body on a no-content response is rejected');
assertSameValue(false, $session->hasPendingResponses(), 'responses complete after output is drained');

echo "HTTP/2 extension tests passed.\n";
