<?php

/*
 * Localzet Server HTTP/2 extension tests
 * Copyright © 2016-2026 Localzet Group. All rights reserved.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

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

function acknowledgeDrainProbe(string $wire): ?string
{
    $offset = 0;
    $wireLength = strlen($wire);
    while ($offset + 9 <= $wireLength) {
        $length = (ord($wire[$offset]) << 16) | (ord($wire[$offset + 1]) << 8) | ord($wire[$offset + 2]);
        $frameLength = 9 + $length;
        if ($offset + $frameLength > $wireLength) {
            return null;
        }
        if (ord($wire[$offset + 3]) === 6 && (ord($wire[$offset + 4]) & 1) === 0 && $length === 8) {
            $frame = substr($wire, $offset, $frameLength);
            $frame[4] = chr(ord($frame[4]) | 1);
            return $frame;
        }
        $offset += $frameLength;
    }
    return null;
}

function countHttp2Frames(string $wire, int $type): int
{
    $count = 0;
    for ($offset = 0, $wireLength = strlen($wire); $offset + 9 <= $wireLength;) {
        $length = (ord($wire[$offset]) << 16) | (ord($wire[$offset + 1]) << 8) | ord($wire[$offset + 2]);
        if ($offset + 9 + $length > $wireLength) {
            throw new RuntimeException('Invalid truncated HTTP/2 fixture wire.');
        }
        if (ord($wire[$offset + 3]) === $type) {
            $count++;
        }
        $offset += 9 + $length;
    }
    return $count;
}

if (!extension_loaded('localzet_http2')) {
    throw new RuntimeException('localzet_http2 extension is not loaded.');
}
$binary = $argv[1] ?? '';
if ($binary === '' || !is_executable($binary)) {
    throw new RuntimeException('Pass an executable nghttp2 client fixture path.');
}

$socketContext = new ReflectionProperty(\localzet\Server::class, 'socketContext');
$wssServer = new \localzet\Server('wss://127.0.0.1:0', ['ssl' => ['alpn_protocols' => 'h2,http/1.1']]);
$wssOptions = stream_context_get_options($socketContext->getValue($wssServer));
assertSameValue('http/1.1', $wssOptions['ssl']['alpn_protocols'], 'WSS does not advertise HTTP/2');

$httpsServer = new \localzet\Server('https://127.0.0.1:0', ['ssl' => ['alpn_protocols' => 'h2,http/1.1']]);
$httpsOptions = stream_context_get_options($socketContext->getValue($httpsServer));
assertSameValue('h2,http/1.1', $httpsOptions['ssl']['alpn_protocols'], 'HTTPS advertises HTTP/2');

$invalidTe = new Http2Session([]);
assertSameValue([], $invalidTe->receive(fixture($binary, 'te-invalid')), 'invalid TE request is rejected');

$validTe = new Http2Session([]);
$validTeEvents = $validTe->receive(fixture($binary, 'te-valid'));
assertSameValue(1, count($validTeEvents), 'TE trailers request is accepted');
assertSameValue(['trailers'], $validTeEvents[0]['headers']['te'], 'accepted TE value');

$mixedCaseTe = new Http2Session([]);
assertSameValue(1, count($mixedCaseTe->receive(fixture($binary, 'te-mixed-case'))), 'TE token comparison is case-insensitive');

$responseTe = new Http2Session([]);
$responseTeEvents = $responseTe->receive(fixture($binary, 'request'));
try {
    $responseTe->submitResponse($responseTeEvents[0]['stream_id'], 200, ['te' => 'trailers'], '');
    throw new RuntimeException('HTTP/2 response accepted the request-only TE header.');
} catch (ValueError) {
}
echo "HTTP2_WSS_ALPN_AND_TE_VALIDATION=ok\n";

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

foreach ([['content-length' => '0'], [':status' => '200'], ['x-invalid' => "bad\r\n"], ['x-big' => str_repeat('x', 65536)]] as $invalidTrailers) {
    try {
        $session->submitResponse($byPath['/second']['stream_id'], 202, [], '', $invalidTrailers);
        throw new RuntimeException('Invalid response trailers accepted.');
    } catch (ValueError) {
    }
}
$session->submitResponse($byPath['/second']['stream_id'], 202, ['content-type' => 'text/plain'], '', ['grpc-status' => '7']);
$session->submitResponse($byPath['/first']['stream_id'], 201, ['content-type' => 'text/plain', 'x-reply' => ['one', 'two']], 'ok', ['grpc-status' => '0', 'x-final' => ['one', 'two']]);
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

$drainBasePath = tempnam(sys_get_temp_dir(), 'h2-drain-base-');
$drainRacePath = tempnam(sys_get_temp_dir(), 'h2-drain-race-');
$drainRefusedPath = tempnam(sys_get_temp_dir(), 'h2-drain-refused-');
if ($drainBasePath === false || $drainRacePath === false || $drainRefusedPath === false) {
    throw new RuntimeException('Unable to create split HTTP/2 request fixtures.');
}
fixture($binary, 'request-split', $drainBasePath, $drainRacePath, $drainRefusedPath);
$draining = new Http2Session([]);
$drainEvents = $draining->receive((string) file_get_contents($drainBasePath));
assertSameValue(2, count($drainEvents), 'requests are accepted before graceful drain');
assertSameValue(true, $draining->beginDrain(), 'initial graceful GOAWAY is submitted');
assertSameValue(true, $draining->beginDrain(), 'initial graceful GOAWAY is idempotent');
assertSameValue(false, $draining->isDrainComplete(), 'accepted streams keep drain pending');
assertSameValue(false, $draining->isDrainGracePeriodElapsed(), 'grace period awaits matching peer PING acknowledgement');
$prematureFinishRejected = false;
try {
    $draining->finishDrain();
} catch (LogicException) {
    $prematureFinishRejected = true;
}
assertSameValue(true, $prematureFinishRejected, 'final GOAWAY cannot precede the peer round-trip probe');
$drainWire = '';
while (($chunk = $draining->drain(13)) !== '') {
    $drainWire .= $chunk;
}
$raceEvents = $draining->receive((string) file_get_contents($drainRacePath));
assertSameValue(1, count($raceEvents), 'new request racing with the initial GOAWAY is accepted');
assertSameValue('/late', $raceEvents[0]['path'], 'racing request is delivered before final boundary');
$probeAck = acknowledgeDrainProbe($drainWire);
if ($probeAck === null) {
    throw new RuntimeException('Initial GOAWAY did not include its drain probe.');
}
assertSameValue([], $draining->receive($probeAck), 'drain probe acknowledgement does not emit a request');
assertSameValue(true, $draining->isDrainGracePeriodElapsed(), 'matching PING acknowledgement ends the grace interval');
assertSameValue(true, $draining->finishDrain(), 'final GOAWAY is submitted after the grace interval');
assertSameValue(true, $draining->finishDrain(), 'final graceful GOAWAY is idempotent');

assertSameValue([], $draining->receive((string) file_get_contents($drainRefusedPath)), 'stream above final GOAWAY boundary is not delivered');
$draining->submitResponse($byPath['/second']['stream_id'], 202, ['content-type' => 'text/plain'], '', ['grpc-status' => '7']);
$draining->submitResponse($byPath['/first']['stream_id'], 201, ['content-type' => 'text/plain', 'x-reply' => ['one', 'two']], 'ok', ['grpc-status' => '0', 'x-final' => ['one', 'two']]);
$draining->submitResponse($raceEvents[0]['stream_id'], 203, ['content-type' => 'text/plain'], 'race');
while (($chunk = $draining->drain(13)) !== '') {
    $drainWire .= $chunk;
}
assertSameValue(true, str_contains($drainWire, "\x00\x00\x04\x03\x00\x00\x00\x00\x07\x00\x00\x00\x07"), 'late stream is refused after final GOAWAY');
assertSameValue(false, $draining->hasPendingStreams(), 'accepted streams finish while draining');
assertSameValue(false, $draining->hasPendingResponses(), 'accepted responses finish while draining');
assertSameValue(true, $draining->isDrainComplete(), 'drain completes after accepted streams and native output finish');

$drainPath = tempnam(sys_get_temp_dir(), 'h2-goaway-');
if ($drainPath === false) {
    throw new RuntimeException('Unable to create GOAWAY fixture.');
}
try {
    file_put_contents($drainPath, $drainWire);
    fixture($binary, 'verify-goaway', $drainPath, '2', '5');
    fixture($binary, 'verify-drain', $drainPath);
} finally {
    unlink($drainPath);
    unlink($drainBasePath);
    unlink($drainRacePath);
    unlink($drainRefusedPath);
}

$streamHeadersPath = tempnam(sys_get_temp_dir(), 'h2-stream-head-');
$streamBodyPath = tempnam(sys_get_temp_dir(), 'h2-stream-body-');
if ($streamHeadersPath === false || $streamBodyPath === false) {
    throw new RuntimeException('Unable to create streaming request fixtures.');
}
try {
    fixture($binary, 'stream-request', $streamHeadersPath, $streamBodyPath, '50000', '50000');
    $streamHeaders = (string) file_get_contents($streamHeadersPath);
    $streamBodyFrames = (string) file_get_contents($streamBodyPath);
    $streamIngress = new Http2Session([]);
    $streamEvents = $streamIngress->receiveStreaming($streamHeaders);
    assertSameValue(1, count($streamEvents), 'streaming request headers are delivered before body EOF');
    $streamId = $streamEvents[0]['stream_id'];
    assertSameValue(false, $streamEvents[0]['body_complete'], 'streaming headers event reports incomplete body');
    assertSameValue(false, $streamIngress->isRequestBodyComplete($streamId), 'body remains incomplete after HEADERS');
    assertSameValue('', $streamIngress->readRequestBody($streamId, 8192), 'empty queue reports temporary no-data before DATA');
    $streamIngress->drain();
    foreach (str_split($streamBodyFrames, 7) as $wirePart) {
        assertSameValue([], $streamIngress->receiveStreaming($wirePart), 'fragmented DATA does not redeliver request headers');
    }
    assertSameValue(true, $streamIngress->isRequestBodyComplete($streamId), 'END_STREAM marks streamed request complete');
    assertSameValue([], $streamIngress->requestTrailers($streamId), 'request without trailers has an empty trailer map');
    $beforeRead = $streamIngress->drain();
    assertSameValue(0, countHttp2Frames($beforeRead, 8), 'slow reader receives no WINDOW_UPDATE before consuming body');
    $body = '';
    while (($part = $streamIngress->readRequestBody($streamId, 8192)) !== null) {
        if ($part === '') {
            throw new RuntimeException('Completed request body unexpectedly became temporarily empty.');
        }
        assertSameValue(true, strlen($part) <= 8192, 'request body reads are bounded');
        $body .= $part;
    }
    assertSameValue(str_repeat('x', 50000), $body, 'streamed request body preserves exact bytes');
    assertSameValue(true, countHttp2Frames($streamIngress->drain(), 8) > 0, 'body reads restore HTTP/2 receive flow credit');

    $coalesced = new Http2Session([]);
    $coalescedEvents = $coalesced->receiveStreaming($requestBytes);
    assertSameValue(2, count($coalescedEvents), 'coalesced streams each deliver streaming headers');
    assertSameValue(true, $coalescedEvents[0]['body_complete'] && $coalescedEvents[1]['body_complete'], 'coalesced ended bodies are reported complete');

    $cancelled = new Http2Session([]);
    $cancelEvents = $cancelled->receiveStreaming($streamHeaders);
    $cancelStreamId = $cancelEvents[0]['stream_id'];
    assertSameValue(true, $cancelled->cancelRequestBody($cancelStreamId), 'body cancellation succeeds');
    assertSameValue(true, $cancelled->isRequestBodyCancelled($cancelStreamId), 'body cancellation is observable');
    assertSameValue(false, $cancelled->isRequestBodyComplete($cancelStreamId), 'cancellation and network EOF are separate states');
    assertSameValue(null, $cancelled->readRequestBody($cancelStreamId, 8192), 'cancelled body reads as terminal');
    assertSameValue([], $cancelled->receiveStreaming($streamBodyFrames), 'cancelled body data is discarded without new request delivery');
    assertSameValue(true, $cancelled->isRequestBodyComplete($cancelStreamId), 'cancelled stream can still reach network EOF');
    assertSameValue(true, countHttp2Frames($cancelled->drain(), 8) > 0, 'cancelled body restores receive credit while discarding');
    $cancelled->submitResponseStream($cancelStreamId, 204, []);
    assertSameValue(true, $cancelled->finishResponseStream($cancelStreamId), 'cancelled upload can still receive a response');
    $cancelled->drain();
    $cancelNotices = $cancelled->takeClosedStreams();
    assertSameValue(1, count($cancelNotices), 'body-cancelled response stream closes once');
    assertSameValue(0, $cancelNotices[0]['error_code'], 'body cancellation does not reset response stream');
    assertSameValue(true, $cancelled->releaseRequestStream($cancelStreamId), 'cancelled request stream is released after normal close');
    assertSameValue(null, $cancelled->readRequestBody($cancelStreamId, 8192), 'late body reads after release are terminal');
    assertSameValue(true, $cancelled->cancelRequestBody($cancelStreamId), 'late body cancellation after release is idempotent');

    fixture($binary, 'stream-request', $streamHeadersPath, $streamBodyPath, '50000', '50001');
    $mismatchedLength = new Http2Session([]);
    $mismatchEvents = $mismatchedLength->receiveStreaming((string) file_get_contents($streamHeadersPath));
    $mismatchedLength->receiveStreaming((string) file_get_contents($streamBodyPath));
    assertSameValue(false, $mismatchedLength->isRequestBodyComplete($mismatchEvents[0]['stream_id']), 'mismatched request content-length is not reported as complete');
    assertSameValue(true, countHttp2Frames($mismatchedLength->drain(), 3) > 0, 'mismatched request content-length resets the stream');
    $resetNotices = $mismatchedLength->takeClosedStreams();
    assertSameValue(1, count($resetNotices), 'stream reset produces one terminal notice');
    assertSameValue(true, $resetNotices[0]['error_code'] !== 0, 'reset notice preserves nghttp2 error code');
    assertSameValue([], $mismatchedLength->takeClosedStreams(), 'terminal notices are dequeued exactly once');
    assertSameValue(true, $mismatchedLength->isRequestBodyCancelled($mismatchEvents[0]['stream_id']), 'reset marks the streamed request cancelled');
    assertSameValue(true, $mismatchedLength->releaseRequestStream($mismatchEvents[0]['stream_id']), 'closed reset stream releases native state');

    $closeHeadersPath = tempnam(sys_get_temp_dir(), 'h2-close-headers-');
    $closeResetsPath = tempnam(sys_get_temp_dir(), 'h2-close-resets-');
    if ($closeHeadersPath === false || $closeResetsPath === false) {
        throw new RuntimeException('Unable to create close-event fixtures.');
    }
    try {
        fixture($binary, 'close-requests', $closeHeadersPath, $closeResetsPath, '1');
        $closeQueue = new Http2Session([]);
        $closeRequestEvents = $closeQueue->receiveStreaming((string) file_get_contents($closeHeadersPath));
        assertSameValue(1, count($closeRequestEvents), 'close fixture delivers one request stream');
        foreach (str_split((string) file_get_contents($closeResetsPath), 65536) as $wirePart) {
            $closeQueue->receiveStreaming($wirePart);
        }
        assertSameValue(false, $closeQueue->hasClosedStreamOverflow(), 'single terminal notice stays below the close-event bound');
        $closeNotices = $closeQueue->takeClosedStreams();
        assertSameValue(1, count($closeNotices), 'peer reset produces one terminal event');
        assertSameValue(8, $closeNotices[0]['error_code'], 'peer reset reason is preserved');
        assertSameValue([], $closeQueue->takeClosedStreams(), 'peer reset event is dequeued once');
        assertSameValue(true, $closeQueue->releaseRequestStream($closeRequestEvents[0]['stream_id']), 'peer-reset request state is reclaimed');
    } finally {
        unlink($closeHeadersPath);
        unlink($closeResetsPath);
    }

    $limitedStream = new Http2Session(['max_body_bytes' => 4096]);
    $limitedEvents = $limitedStream->receiveStreaming($streamHeaders);
    $limitedStream->receiveStreaming($streamBodyFrames);
    assertSameValue(true, countHttp2Frames($limitedStream->drain(), 3) > 0, 'streaming body limit resets oversized request');

    $streamEgress = new Http2Session([]);
    $egressEvents = $streamEgress->receiveStreaming($requestBytes);
    $egressStreamId = null;
    foreach ($egressEvents as $egressEvent) {
        if ($egressEvent['path'] === '/first') {
            $egressStreamId = $egressEvent['stream_id'];
        }
    }
    if ($egressStreamId === null) {
        throw new RuntimeException('Streaming response fixture is missing /first request.');
    }
    $streamEgress->submitResponseStream($egressStreamId, 206, ['content-length' => '10']);
    $responseWire = '';
    while (($chunk = $streamEgress->drain(7)) !== '') {
        $responseWire .= $chunk;
    }
    assertSameValue(true, $streamEgress->responseWritableBytes($egressStreamId) > 0, 'deferred response provider exposes writable capacity');
    $lengthMismatchRejected = false;
    try {
        $streamEgress->finishResponseStream($egressStreamId);
    } catch (ValueError) {
        $lengthMismatchRejected = true;
    }
    assertSameValue(true, $lengthMismatchRejected, 'stream cannot finish before exact content-length is accepted');
    assertSameValue(10, $streamEgress->writeResponseChunk($egressStreamId, 'helloworld-extra'), 'writer accepts only bounded content-length prefix');
    assertSameValue(0, $streamEgress->responseWritableBytes($egressStreamId), 'content-length exhaustion applies backpressure');
    assertSameValue(true, $streamEgress->finishResponseStream($egressStreamId, ['x-stream' => 'done']), 'stream response finishes with trailers');
    while (($chunk = $streamEgress->drain(7)) !== '') {
        $responseWire .= $chunk;
    }
    assertSameValue(true, countHttp2Frames($responseWire, 0) > 0, 'streamed response emits DATA frames');
    $normalNotices = $streamEgress->takeClosedStreams();
    assertSameValue(1, count($normalNotices), 'normal stream close produces one terminal notice');
    assertSameValue(0, $normalNotices[0]['error_code'], 'normal close is reported with error code zero');
    assertSameValue([], $streamEgress->takeClosedStreams(), 'normal close notice is emitted only once');
    $streamResponsePath = tempnam(sys_get_temp_dir(), 'h2-stream-response-');
    if ($streamResponsePath === false) {
        throw new RuntimeException('Unable to create streaming response fixture.');
    }
    try {
        file_put_contents($streamResponsePath, $responseWire);
        fixture($binary, 'verify-stream', $streamResponsePath, 'helloworld');
    } finally {
        unlink($streamResponsePath);
    }
    assertSameValue(true, $streamEgress->releaseRequestStream($egressStreamId), 'normal closed request releases native state');

    $cancelResponse = new Http2Session([]);
    $cancelEvents = $cancelResponse->receiveStreaming($requestBytes);
    $cancelStreamId = $cancelEvents[0]['stream_id'];
    $cancelResponse->submitResponseStream($cancelStreamId, 200, []);
    $cancelResponse->writeResponseChunk($cancelStreamId, str_repeat('x', 1024));
    assertSameValue(true, $cancelResponse->cancelResponseStream($cancelStreamId), 'streaming response cancellation submits RST_STREAM');
    $cancelResponse->drain();
    $cancelledResponseEvents = $cancelResponse->takeClosedStreams();
    assertSameValue(1, count($cancelledResponseEvents), 'cancelled response produces one terminal event');
    assertSameValue(8, $cancelledResponseEvents[0]['error_code'], 'cancelled response uses HTTP/2 CANCEL');
    assertSameValue(true, $cancelResponse->releaseRequestStream($cancelStreamId), 'cancelled response releases native stream state');

    $boundedEgress = new Http2Session(['max_buffered_bytes' => 16384, 'max_input_bytes' => 16384]);
    $boundedEvents = $boundedEgress->receiveStreaming($requestBytes);
    $boundedStreamId = null;
    foreach ($boundedEvents as $boundedEvent) {
        if ($boundedEvent['path'] === '/first') {
            $boundedStreamId = $boundedEvent['stream_id'];
        }
    }
    if ($boundedStreamId === null) {
        throw new RuntimeException('Bounded response fixture is missing /first request.');
    }
    $boundedEgress->submitResponseStream($boundedStreamId, 200, []);
    $boundedEgress->drain();
    $capacity = $boundedEgress->responseWritableBytes($boundedStreamId);
    assertSameValue(true, $capacity > 0 && $capacity <= 16384, 'response writable capacity obeys session memory limit');
    assertSameValue($capacity, $boundedEgress->writeResponseChunk($boundedStreamId, str_repeat('z', 65536)), 'writer accepts only available bounded response capacity');
    assertSameValue(0, $boundedEgress->responseWritableBytes($boundedStreamId), 'full native response queue applies backpressure');
    $boundedEgress->drain(7);

    $cleanup = new Http2Session([]);
    $cleanupEvents = $cleanup->receiveStreaming($streamHeaders);
    $cleanup->receiveStreaming($streamBodyFrames);
    $cleanup->readRequestBody($cleanupEvents[0]['stream_id'], 1);
    unset($cleanup, $coalesced, $streamIngress, $cancelled, $streamEgress, $boundedEgress);
    gc_collect_cycles();
} finally {
    unlink($streamHeadersPath);
    unlink($streamBodyPath);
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
