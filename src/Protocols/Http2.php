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
            foreach ($session->receive($chunk) as $request) {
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

        self::flushOne($connection);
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

    public static function onWritable(TcpConnection $connection): void
    {
        if (($connection->context->localzetHttp2OutputPending ?? false) === true) {
            self::flushOne($connection);
        }
    }

    public static function onClose(TcpConnection $connection): void
    {
        unset(
            $connection->context->localzetHttp2Session,
            $connection->context->localzetHttp2OutputPending,
            $connection->context->localzetHttp2ResponsePending,
            $connection->context->localzetHttp2DeferredClose,
        );
    }

    private static function session(TcpConnection $connection): Http2Session
    {
        if (!isset($connection->context->localzetHttp2Session)) {
            $connection->context->localzetHttp2Session = new Http2Session([]);
        }
        return $connection->context->localzetHttp2Session;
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
}
