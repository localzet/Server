<?php

declare(strict_types=1);

/**
 * @package     Localzet Server
 * @link        https://github.com/localzet/Server
 * @author      Ivan Zorin <creator@localzet.com>
 * @copyright   Copyright © 2016-2026 Localzet Group. All rights reserved.
 * @license     https://www.gnu.org/licenses/agpl-3.0 GNU Affero General Public License v3.0
 */

namespace localzet\Server\Protocols;

use InvalidArgumentException;
use LogicException;
use localzet\Server\Connection\ConnectionInterface;
use localzet\Server\Connection\TcpConnection;
use Localzet\Server\Native\Http2Session;
use RuntimeException;

/** Opt-in TLS HTTP/2 transport backed by the localzet_http2 native extension. */
final class Http2 implements ProtocolInterface
{
    private const MAX_INPUT_CHUNK = 64 * 1024;
    private const MAX_OUTPUT_CHUNK = 64 * 1024;

    public static function input(string $buffer, ConnectionInterface $connection): int
    {
        if (!extension_loaded('localzet_http2') || !class_exists(Http2Session::class)) {
            throw new RuntimeException('HTTP/2 requires the localzet_http2 PHP extension.');
        }
        if (!$connection instanceof TcpConnection) {
            throw new InvalidArgumentException('HTTP/2 requires TcpConnection.');
        }
        $tls = $connection->transport === 'ssl' && $connection->getTlsNegotiatedProtocol() === 'h2';
        $cleartext = $connection->transport === 'tcp'
            && ($connection->context->localzetHttp2PriorKnowledge ?? false) === true;
        if (!$tls && !$cleartext) {
            $connection->destroy();
            return 0;
        }

        return strlen($buffer);
    }

    public static function decode(string $buffer, ConnectionInterface $connection): mixed
    {
        if (!$connection instanceof TcpConnection) {
            throw new InvalidArgumentException('HTTP/2 requires TcpConnection.');
        }

        $session = self::session($connection);
        $requests = [];
        foreach (str_split($buffer, self::MAX_INPUT_CHUNK) as $chunk) {
            $streaming = $connection->server?->onHttpStreamRequest !== null;
            foreach ($streaming ? $session->receiveStreaming($chunk) : $session->receive($chunk) as $request) {
                if ($streaming) {
                    $streamId = (int)$request['stream_id'];
                    $streamKey = (string)$streamId;
                    $body = Http2Request::createBodyStream(
                        static fn (int $maxBytes): ?string => self::readRequestBody($connection, $streamId, $maxBytes),
                        (bool)($request['body_complete'] ?? false),
                        static fn (): mixed => self::session($connection)->cancelRequestBody($streamId),
                    );
                    $streamRequest = new Http2Request(
                        $connection,
                        $streamId,
                        (string)$request['method'],
                        (string)$request['scheme'],
                        (string)$request['authority'],
                        (string)$request['path'],
                        (array)$request['headers'],
                        [],
                        '',
                        $body,
                    );
                    $connection->context->localzetHttp2Requests[$streamKey] = $streamRequest;
                    $requests[] = $streamRequest;
                    continue;
                }
                $requests[] = new Http2Request(
                    $connection,
                    (int)$request['stream_id'],
                    (string)$request['method'],
                    (string)$request['scheme'],
                    (string)$request['authority'],
                    (string)$request['path'],
                    (array)$request['headers'],
                    (array)$request['trailers'],
                    (string)$request['body'],
                );
            }
        }

        // Reset/close events must become visible before readable callbacks can touch native state.
        self::collectClosedStreams($connection, $session);
        if ($requests !== []) {
            $requests = array_values(array_filter(
                $requests,
                static fn (Http2Request $request): bool => !$request->getBodyStream()->isCancelled(),
            ));
        }
        if (($connection->context->localzetHttp2Requests ?? []) !== []) {
            foreach ($connection->context->localzetHttp2Requests as $streamRequest) {
                $streamRequest->nativeReadable();
            }
        }
        self::collectClosedStreams($connection, $session);

        self::advanceDrain($connection, $session);

        self::flushOne($connection);
        foreach ($connection->context->localzetHttp2Responses ?? [] as $response) {
            $response->nativeWritable();
        }
        self::collectClosedStreams($connection, $session);
        self::finishDrainIfReady($connection, $session);
        $connection->completeDeferredProtocolCloseIfDrained();
        return $requests === [] ? null : new ProtocolMessageBatch($requests);
    }

    public static function encode(mixed $data, ConnectionInterface $connection): string
    {
        if (!$connection instanceof TcpConnection || !$data instanceof Http2Response) {
            throw new InvalidArgumentException('HTTP/2 accepts Http2Response values only.');
        }

        $headers = $data->headers;
        $altSvc = $connection->server?->getHttp3AltSvcHeader();
        if ($altSvc !== null && !self::hasHeader($headers, 'alt-svc')) {
            $headers['alt-svc'] = $altSvc;
        }
        $session = self::session($connection);
        if ($data->trailers === []) {
            // Старое расширение продолжает обслуживать обычные ответы.
            $session->submitResponse($data->streamId, $data->status, $headers, $data->body);
        } else {
            $session->submitResponse($data->streamId, $data->status, $headers, $data->body, $data->trailers);
        }
        return self::drainOne($connection);
    }

    /** @internal */
    public static function respondStream(TcpConnection $connection, int $streamId, int $status, array $headers): Http2ResponseStream
    {
        $session = self::session($connection);
        $session->submitResponseStream($streamId, $status, $headers);
        $response = new Http2ResponseStream(
            static function (string $data) use ($connection, $session, $streamId): int {
                $accepted = $session->writeResponseChunk($streamId, $data);
                self::flushOne($connection);
                return $accepted;
            },
            static function (array $trailers) use ($connection, $session, $streamId): bool {
                $session->finishResponseStream($streamId, $trailers);
                self::flushOne($connection);
                return true;
            },
            static function () use ($connection, $session, $streamId): void {
                $session->cancelResponseStream($streamId);
                self::flushOne($connection);
            },
        );
        $connection->context->localzetHttp2Responses[(string)$streamId] = $response;
        self::flushOne($connection);
        return $response;
    }

    /** @internal */
    public static function requestTrailers(TcpConnection $connection, int $streamId): array
    {
        return self::session($connection)->requestTrailers($streamId);
    }

    /** @internal */
    public static function isRequestBodyComplete(TcpConnection $connection, int $streamId): bool
    {
        return self::session($connection)->isRequestBodyComplete($streamId);
    }

    /** @internal */
    public static function cancelRequestBody(TcpConnection $connection, int $streamId): void
    {
        self::session($connection)->cancelRequestBody($streamId);
    }

    public static function onWritable(TcpConnection $connection): void
    {
        if (($connection->context->localzetHttp2OutputPending ?? false) === true) {
            self::flushOne($connection);
        }
        self::finishDrainIfReady($connection, self::session($connection));
        foreach ($connection->context->localzetHttp2Responses ?? [] as $response) {
            $response->nativeWritable();
        }
        self::collectClosedStreams($connection, self::session($connection));
    }

    /** Starts a two-stage GOAWAY drain and keeps the connection readable until completion. */
    public static function gracefulClose(TcpConnection $connection): void
    {
        $session = self::session($connection);
        if (($connection->context->localzetHttp2Draining ?? false) !== true) {
            $connection->context->localzetHttp2Draining = true;
            $session->beginDrain();
            self::attachDrainCallback($connection);
        }

        self::advanceDrain($connection, $session);
        self::flushOne($connection);
        self::finishDrainIfReady($connection, $session);
    }

    public static function onClose(TcpConnection $connection): void
    {
        self::detachDrainCallback($connection);
        unset(
            $connection->context->localzetHttp2Session,
            $connection->context->localzetHttp2OutputPending,
            $connection->context->localzetHttp2ResponsePending,
            $connection->context->localzetHttp2DeferredClose,
            $connection->context->localzetHttp2Draining,
            $connection->context->localzetHttp2DrainFinalized,
            $connection->context->localzetHttp2DrainPreviousBufferDrain,
            $connection->context->localzetHttp2DrainBufferDrain,
            $connection->context->localzetHttp2Requests,
            $connection->context->localzetHttp2Responses,
        );
    }

    private static function session(TcpConnection $connection): Http2Session
    {
        if (!isset($connection->context->localzetHttp2Session)) {
            $connection->context->localzetHttp2Session = new Http2Session([]);
        }
        return $connection->context->localzetHttp2Session;
    }

    private static function readRequestBody(TcpConnection $connection, int $streamId, int $maxBytes): ?string
    {
        $session = self::session($connection);
        $data = $session->readRequestBody($streamId, min($maxBytes, self::MAX_INPUT_CHUNK));
        self::flushOne($connection);
        return $data;
    }

    private static function collectClosedStreams(TcpConnection $connection, Http2Session $session): void
    {
        if ($session->hasClosedStreamOverflow()) {
            $connection->destroy();
            return;
        }
        foreach ($session->takeClosedStreams() as $closed) {
            $streamId = (int)$closed['stream_id'];
            $key = (string)$streamId;
            $request = $connection->context->localzetHttp2Requests[$key] ?? null;
            $response = $connection->context->localzetHttp2Responses[$key] ?? null;
            if ($response !== null) {
                $response->nativeClosed((int)$closed['error_code']);
            }
            // Mark the response terminal before notifying the request reader; its cancellation hook may finish the RPC.
            if ($request !== null) {
                $request->nativeClosed((int)$closed['error_code']);
            }
            unset($connection->context->localzetHttp2Requests[$key], $connection->context->localzetHttp2Responses[$key]);
            $session->releaseRequestStream($streamId);
        }
    }

    private static function hasHeader(array $headers, string $name): bool
    {
        foreach (array_keys($headers) as $header) {
            if (strcasecmp((string)$header, $name) === 0) {
                return true;
            }
        }
        return false;
    }

    private static function drainOne(TcpConnection $connection): string
    {
        $session = self::session($connection);
        $connection->context->localzetHttp2ResponsePending = $session->hasPendingResponses();
        $available = $connection->maxSendBufferSize - $connection->getSendBufferQueueSize();
        if ($available <= 0) {
            $connection->context->localzetHttp2OutputPending = true;
            $connection->scheduleProtocolWrite();
            return '';
        }

        $limit = min(self::MAX_OUTPUT_CHUNK, $available);
        $bytes = $session->drain($limit);
        $connection->context->localzetHttp2OutputPending = strlen($bytes) === $limit;
        $connection->context->localzetHttp2ResponsePending = $session->hasPendingResponses();
        if ($connection->context->localzetHttp2OutputPending) {
            $connection->scheduleProtocolWrite();
        }

        return $bytes;
    }

    private static function flushOne(TcpConnection $connection): void
    {
        $bytes = self::drainOne($connection);
        if ($bytes !== '' && $connection->send($bytes, true) === false) {
            throw new RuntimeException('Unable to queue HTTP/2 protocol output.');
        }
    }

    private static function advanceDrain(TcpConnection $connection, Http2Session $session): void
    {
        if (($connection->context->localzetHttp2Draining ?? false) !== true
            || ($connection->context->localzetHttp2DrainFinalized ?? false) === true
            || !$session->isDrainGracePeriodElapsed()) {
            return;
        }

        $session->finishDrain();
        $connection->context->localzetHttp2DrainFinalized = true;
    }

    private static function finishDrainIfReady(TcpConnection $connection, Http2Session $session): void
    {
        if (($connection->context->localzetHttp2Draining ?? false) !== true) {
            return;
        }

        self::advanceDrain($connection, $session);
        if (($connection->context->localzetHttp2DrainFinalized ?? false) !== true
            || !$session->isDrainComplete()
            || ($connection->context->localzetHttp2OutputPending ?? false) === true
            || ($connection->context->localzetHttp2ResponsePending ?? false) === true
            || $connection->getSendBufferQueueSize() > 0) {
            return;
        }

        self::detachDrainCallback($connection);
        unset($connection->context->localzetHttp2Draining);
        $connection->end();
    }

    private static function attachDrainCallback(TcpConnection $connection): void
    {
        if (($connection->context->localzetHttp2DrainBufferDrain ?? null) !== null) {
            return;
        }

        $previous = $connection->onBufferDrain;
        $wrapper = static function (TcpConnection $connection) use ($previous): void {
            if ($previous !== null) {
                $previous($connection);
            }
            self::finishDrainIfReady($connection, self::session($connection));
        };
        $connection->context->localzetHttp2DrainPreviousBufferDrain = $previous;
        $connection->context->localzetHttp2DrainBufferDrain = $wrapper;
        $connection->onBufferDrain = $wrapper;
    }

    private static function detachDrainCallback(TcpConnection $connection): void
    {
        $wrapper = $connection->context->localzetHttp2DrainBufferDrain ?? null;
        if ($wrapper !== null && $connection->onBufferDrain === $wrapper) {
            $connection->onBufferDrain = $connection->context->localzetHttp2DrainPreviousBufferDrain ?? null;
        }
    }
}
