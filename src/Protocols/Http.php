<?php

declare(strict_types=1);

/**
 * @package     Localzet Server
 * @link        https://github.com/localzet/Server
 *
 * @author      Ivan Zorin <creator@localzet.com>
 * @copyright   Copyright © 2016-2026 Localzet Group. All rights reserved.
 * @license     https://www.gnu.org/licenses/agpl-3.0 GNU Affero General Public License v3.0
 *
 *              This program is free software: you can redistribute it and/or modify
 *              it under the terms of the GNU Affero General Public License as published
 *              by the Free Software Foundation, either version 3 of the License, or
 *              (at your option) any later version.
 *
 *              This program is distributed in the hope that it will be useful,
 *              but WITHOUT ANY WARRANTY; without even the implied warranty of
 *              MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 *              GNU Affero General Public License for more details.
 *
 *              You should have received a copy of the GNU Affero General Public License
 *              along with this program. If not, see <https://www.gnu.org/licenses/>.
 *
 *              For any questions, please contact <creator@localzet.com>
 */

namespace localzet\Server\Protocols;

use localzet\Server\Connection\ConnectionInterface;
use localzet\Server\Connection\TcpConnection;
use localzet\Server\Protocols\Http\Request;
use localzet\Server\Protocols\Http\Response;
use localzet\Server\Protocols\Http\Chunk;
use localzet\Server\Protocols\Http\Http1BodyStream;
use localzet\Server\Protocols\Http\Http1StreamRequest;

/**
 * HTTP/1.0 + HTTP/1.1 protocol codec.
 *
 * Основной принцип framing: до передачи запроса приложению транспорт должен
 * однозначно определить границы сообщения. Неоднозначные CL/TE комбинации и
 * синтаксически неверные заголовки закрываются до decode().
 */
class Http implements ProtocolInterface
{
    protected static string $requestClass = Request::class;
    protected static string $uploadTmpDir = '';
    protected static int $maxHeaderLength = 16 * 1024;
    protected static int $maxHeaderCount = 100;

    protected const HTTP_400 = "HTTP/1.1 400 Bad Request\r\nConnection: close\r\nContent-Length: 0\r\n\r\n";
    protected const HTTP_417 = "HTTP/1.1 417 Expectation Failed\r\nConnection: close\r\nContent-Length: 0\r\n\r\n";
    protected const HTTP_413 = "HTTP/1.1 413 Payload Too Large\r\nConnection: close\r\nContent-Length: 0\r\n\r\n";
    protected const HTTP_431 = "HTTP/1.1 431 Request Header Fields Too Large\r\nConnection: close\r\nContent-Length: 0\r\n\r\n";

    public static function requestClass(?string $className = null): string
    {
        if ($className !== null) {
            if (!is_a($className, Request::class, true)) {
                throw new \InvalidArgumentException('HTTP request class must extend ' . Request::class);
            }
            static::$requestClass = $className;
        }
        return static::$requestClass;
    }

    public static function uploadTmpDir(?string $dir = null): string
    {
        if ($dir !== null) {
            if (!is_dir($dir) || !is_writable($dir)) {
                throw new \InvalidArgumentException('Upload tmp dir must exist and be writable.');
            }
            static::$uploadTmpDir = rtrim($dir, '/\\');
        }
        return static::$uploadTmpDir ?: sys_get_temp_dir();
    }

    public static function maxHeaderLength(?int $bytes = null): int
    {
        if ($bytes !== null) {
            if ($bytes < 1024) {
                throw new \InvalidArgumentException('HTTP max header length must be >= 1024 bytes.');
            }
            static::$maxHeaderLength = $bytes;
        }
        return static::$maxHeaderLength;
    }

    public static function maxHeaderCount(?int $count = null): int
    {
        if ($count !== null) {
            if ($count < 1) {
                throw new \InvalidArgumentException('HTTP max header count must be >= 1.');
            }
            static::$maxHeaderCount = $count;
        }
        return static::$maxHeaderCount;
    }

    public static function input(string $buffer, ConnectionInterface $connection): int
    {
        if (!$connection instanceof TcpConnection) {
            throw new \InvalidArgumentException('HTTP requires TcpConnection.');
        }

        if (isset($connection->context->http1StreamState)) {
            return static::inputStreamBody($buffer, $connection);
        }

        if ($connection->transport === 'tcp'
            && extension_loaded('localzet_http2')
            && class_exists(\Localzet\Server\Native\Http2Session::class)) {
            $preface = "PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n";
            if (strlen($buffer) < strlen($preface) && str_starts_with($preface, $buffer)) {
                return 0;
            }
            if (str_starts_with($buffer, $preface)) {
                $connection->context->localzetHttp2PriorKnowledge = true;
                $connection->protocol = Http2::class;
                return Http2::input($buffer, $connection);
            }
        }

        $negotiatedProtocol = $connection->getTlsNegotiatedProtocol();
        if ($negotiatedProtocol !== null && $negotiatedProtocol !== 'http/1.1') {
            $connection->destroy();
            return 0;
        }

        $headerEnd = strpos($buffer, "\r\n\r\n");
        if ($headerEnd === false) {
            if (strlen($buffer) >= static::$maxHeaderLength) {
                static::reject($connection, static::HTTP_431);
            }
            return 0;
        }

        if ($headerEnd >= static::$maxHeaderLength) {
            static::reject($connection, static::HTTP_431);
            return 0;
        }

        $headerLength = $headerEnd + 4;
        $rawHead = substr($buffer, 0, $headerEnd);
        $firstLineEnd = strpos($rawHead, "\r\n");
        // HTTP/1.0 may contain only request-line + the terminating empty
        // header section. No synthetic header line is required.
        $requestLine = $firstLineEnd === false ? $rawHead : substr($rawHead, 0, $firstLineEnd);
        // HTTP method — token, а не закрытый список известных verbs. Это важно
        // для WebDAV, RPC/gateway extensions и пользовательских HTTP methods.
        if (!preg_match(
            '/^(?<method>[!#$%&\x27*+.^_`|~0-9A-Za-z-]+) ([^\x00-\x20\x7f]+) HTTP\/1\.(?<minor>[01])$/D',
            $requestLine,
            $matches
        )) {
            static::reject($connection, static::HTTP_400);
            return 0;
        }

        $headers = static::parseFramingHeaders(
            $firstLineEnd === false ? '' : substr($rawHead, $firstLineEnd + 2)
        );
        if ($headers === null) {
            static::reject($connection, static::HTTP_400);
            return 0;
        }

        // HTTP/1.1 требует ровно один Host; duplicate Host запрещён и в 1.0.
        $host = $headers['host'] ?? [];
        if (count($host) > 1 || ((int)$matches['minor'] === 1 && count($host) !== 1)) {
            static::reject($connection, static::HTTP_400);
            return 0;
        }
        if ($host && !static::validHost($host[0])) {
            static::reject($connection, static::HTTP_400);
            return 0;
        }

        $transferEncoding = $headers['transfer-encoding'] ?? [];
        $contentLength = $headers['content-length'] ?? [];
        $expect = $headers['expect'] ?? [];
        if ($expect && ((int)$matches['minor'] !== 1 || count($expect) !== 1
            || strtolower(trim($expect[0])) !== '100-continue')) {
            static::reject($connection, static::HTTP_417);
            return 0;
        }

        if ($connection->server?->onHttpStreamRequest !== null) {
            if ($headerLength > $connection->maxPackageSize) {
                static::reject($connection, static::HTTP_413);
                return 0;
            }
            if ($transferEncoding && ($contentLength || count($transferEncoding) !== 1
                || array_map('trim', explode(',', strtolower($transferEncoding[0]))) !== ['chunked'])) {
                static::reject($connection, static::HTTP_400);
                return 0;
            }
            $length = null;
            if ($contentLength) {
                if (count($contentLength) !== 1 || !ctype_digit($contentLength[0])) {
                    static::reject($connection, static::HTTP_400);
                    return 0;
                }
                $length = (int)$contentLength[0];
                if ($length > $connection->maxPackageSize - $headerLength) {
                    static::reject($connection, static::HTTP_413);
                    return 0;
                }
            }
            if ($expect && ($transferEncoding || ($length ?? 0) > 0)) {
                static::sendContinueOnce($connection);
            }
            $connection->context->http1StreamState = [
                'phase' => 'headers',
                'mode' => $transferEncoding ? 'chunked' : 'length',
                'remaining' => $length ?? 0,
                'chunkMode' => 'size',
                'chunkRemaining' => 0,
                'wireBytes' => $headerLength,
                'trailers' => [],
                'trailerCount' => 0,
                'trailerBytes' => 0,
                'discard' => false,
                'bodyDone' => false,
            ];
            return $headerLength;
        }

        // RFC 9112: request с TE и CL одновременно считается подозрительным и отклоняется.
        if ($transferEncoding) {
            if ($contentLength || count($transferEncoding) !== 1) {
                static::reject($connection, static::HTTP_400);
                return 0;
            }
            $codings = array_map('trim', explode(',', strtolower($transferEncoding[0])));
            if ($codings !== ['chunked']) {
                static::reject($connection, static::HTTP_400);
                return 0;
            }
            if ($expect) {
                static::sendContinueOnce($connection);
            }
            return static::inputChunked($buffer, $connection, $headerLength);
        }

        if ($contentLength) {
            if (count($contentLength) !== 1 || !ctype_digit($contentLength[0])) {
                static::reject($connection, static::HTTP_400);
                return 0;
            }
            $bodyLength = (int)$contentLength[0];
            if ($bodyLength > $connection->maxPackageSize - $headerLength) {
                static::reject($connection, static::HTTP_413);
                return 0;
            }
            $total = $headerLength + $bodyLength;
            if ($expect && $bodyLength > 0 && strlen($buffer) < $total) {
                static::sendContinueOnce($connection);
            }
            return $total <= $connection->maxPackageSize ? $total : 0;
        }

        return $headerLength;
    }

    public static function decode(string $buffer, ConnectionInterface $connection): mixed
    {
        if (!$connection instanceof TcpConnection) {
            throw new \InvalidArgumentException('HTTP requires TcpConnection.');
        }

        if (isset($connection->context->http1StreamState)) {
            $state = &$connection->context->http1StreamState;
            if (($state['phase'] ?? '') === 'headers') {
                unset($connection->context->httpContinueSent);
                $class = static::$requestClass;
                /** @var Request $request */
                $request = new $class($buffer);
                $request->connection = $connection;
                $tokens = array_filter(array_map('trim', explode(',', strtolower((string)$request->header('connection', '')))));
                $version = $request->protocolVersion();
                $connection->context->httpRequestVersion = $version;
                $connection->context->httpShouldCloseAfterResponse = $version === '1.1'
                    ? in_array('close', $tokens, true)
                    : !in_array('keep-alive', $tokens, true);
                $bodyStream = new Http1BodyStream(
                    static function () use ($connection): void {
                        if (($connection->context->http1StreamState['paused'] ?? false) === true) {
                            $connection->context->http1StreamState['paused'] = false;
                            $connection->resumeRecv();
                        }
                    },
                    static function () use ($connection): void {
                        $connection->context->http1StreamState['discard'] = true;
                        if (($connection->context->http1StreamState['mode'] ?? '') === 'length'
                            && ($connection->context->http1StreamState['remaining'] ?? 0) === 0) {
                            $connection->context->http1StreamState['bodyDone'] = true;
                        }
                        if (($connection->context->http1StreamState['bodyDone'] ?? false) === true) {
                            $connection->pauseRecv();
                        } else {
                            $connection->resumeRecv();
                        }
                    },
                );
                $state['phase'] = 'body';
                $state['request'] = $request;
                $state['bodyStream'] = $bodyStream;
                $state['bodyDone'] = $state['mode'] === 'length' && $state['remaining'] === 0;
                $state['paused'] = false;
                $connection->context->http1ActiveStream = true;
                if ($state['bodyDone']) {
                    $bodyStream->finish();
                    $connection->pauseRecv();
                    $state['paused'] = true;
                }
                return new Http1StreamRequest($connection, $request, $bodyStream);
            }

            if (($state['phase'] ?? '') === 'body') {
                if (($state['deliver'] ?? false) === true && !($state['discard'] ?? false)) {
                    $state['bodyStream']->append($buffer);
                }
                if (($state['bodyDone'] ?? false) === true) {
                    $bodyStream = $state['bodyStream'];
                    $trailers = $state['trailers'] ?? [];
                    unset($state['deliver']);
                    $connection->pauseRecv();
                    $state['paused'] = true;
                    $bodyStream->finish($trailers);
                    if (!isset($connection->context->http1StreamState)) {
                        return null;
                    }
                    if (($state['responseDone'] ?? false) === true) {
                        unset($connection->context->http1StreamState, $connection->context->http1ActiveStream);
                        unset($connection->context->httpRequestVersion, $connection->context->httpShouldCloseAfterResponse);
                        $connection->resumeRecv();
                        return null;
                    }
                }
                return null;
            }
        }

        unset($connection->context->httpContinueSent);
        $trailers = [];
        if (($connection->context->httpChunked ?? false) === true) {
            unset($connection->context->httpChunked);
            unset($connection->context->httpChunkedParserState);
            [$buffer, $trailers] = static::decodeChunked($buffer);
        }

        $class = static::$requestClass;
        /** @var Request $request */
        $request = new $class($buffer);
        $request->connection = $connection;
        if ($trailers) {
            $request->setChunkTrailers($trailers);
        }

        // Keep-alive belongs to the HTTP transport lifecycle, not to every
        // application callback. HTTP/1.1 persists by default, HTTP/1.0 closes
        // unless the peer explicitly negotiated keep-alive.
        $connectionTokens = array_filter(array_map(
            'trim',
            explode(',', strtolower((string)$request->header('connection', '')))
        ));
        $version = $request->protocolVersion();
        $connection->context->httpRequestVersion = $version;
        $connection->context->httpShouldCloseAfterResponse = $version === '1.1'
            ? in_array('close', $connectionTokens, true)
            : !in_array('keep-alive', $connectionTokens, true);

        return $request;
    }

    /** Completes the HTTP/1 streaming request/response pair and resumes pipelining. */
    public static function streamResponseFinished(TcpConnection $connection, bool $closeAfterResponse = false): void
    {
        if (!isset($connection->context->http1StreamState)) {
            return;
        }
        if ($closeAfterResponse) {
            return;
        }
        if (($connection->context->http1StreamState['bodyDone'] ?? false) !== true) {
            $connection->context->http1StreamState['discard'] = true;
            $connection->context->http1StreamState['responseDone'] = true;
            $connection->context->http1StreamState['bodyStream']->cancel();
            if (($connection->context->http1StreamState['mode'] ?? '') === 'length'
                && ($connection->context->http1StreamState['remaining'] ?? 0) === 0) {
                $connection->context->http1StreamState['bodyDone'] = true;
            }
            if (($connection->context->http1StreamState['bodyDone'] ?? false) !== true) {
                return;
            }
        }
        unset($connection->context->http1StreamState, $connection->context->http1ActiveStream);
        unset($connection->context->httpRequestVersion, $connection->context->httpShouldCloseAfterResponse);
        $connection->resumeRecv();
    }

    public static function onClose(TcpConnection $connection): void
    {
        $state = $connection->context->http1StreamState ?? null;
        if (!is_array($state)) {
            return;
        }
        if (($state['response'] ?? null) instanceof \localzet\Server\Protocols\HttpResponseStreamInterface
            && !$state['response']->isComplete()) {
            $state['response']->cancel();
        }
        if (($state['bodyStream'] ?? null) instanceof Http1BodyStream
            && !$state['bodyStream']->isComplete()) {
            $state['bodyStream']->fail(new \RuntimeException('HTTP connection closed before request body completed.'));
        }
        unset($connection->context->http1StreamState, $connection->context->http1ActiveStream);
    }

    private static function inputStreamBody(string $buffer, TcpConnection $connection): int
    {
        $state = &$connection->context->http1StreamState;
        if (($state['phase'] ?? '') !== 'body') {
            return 0;
        }
        if (($state['bodyDone'] ?? false) === true) {
            $connection->pauseRecv();
            $state['paused'] = true;
            return 0;
        }
        $discard = ($state['discard'] ?? false) === true;
        if ($state['mode'] === 'length') {
            $remaining = (int)$state['remaining'];
            if ($remaining === 0) {
                $state['bodyDone'] = true;
                $state['deliver'] = false;
                return 0;
            }
            $available = $discard ? strlen($buffer) : $state['bodyStream']->getAvailableBytes();
            if ($available === 0) {
                $connection->pauseRecv();
                $state['paused'] = true;
                return 0;
            }
            $take = min($remaining, $available, 65_536, strlen($buffer));
            $state['remaining'] -= $take;
            $state['deliver'] = !$discard;
            if ($state['remaining'] === 0) {
                $state['bodyDone'] = true;
            }
            return $take;
        }

        $mode = $state['chunkMode'];
        $maxTotal = $connection->maxPackageSize;
        if ($state['wireBytes'] >= $maxTotal) {
            static::rejectStreamBody($connection, static::HTTP_413);
            return 0;
        }
        if ($mode === 'size' || $mode === 'trailers') {
            $end = strpos($buffer, "\r\n");
            if ($end === false) {
                if (strlen($buffer) + $state['wireBytes'] >= $maxTotal) {
                    static::rejectStreamBody($connection, static::HTTP_413);
                }
                return 0;
            }
            $line = substr($buffer, 0, $end);
            $frame = $end + 2;
            $state['wireBytes'] += $frame;
            $state['deliver'] = false;
            if ($mode === 'size') {
                $semi = strpos($line, ';');
                $hex = $semi === false ? $line : substr($line, 0, $semi);
                if ($hex === '' || strlen($hex) > 16 || !ctype_xdigit($hex)) {
                    static::rejectStreamBody($connection, static::HTTP_400);
                    return 0;
                }
                $size = hexdec($hex);
                if (!is_int($size) || $size > $maxTotal - $state['wireBytes']) {
                    static::rejectStreamBody($connection, static::HTTP_413);
                    return 0;
                }
                if ($size === 0) {
                    $state['chunkMode'] = 'trailers';
                    $state['trailers'] = [];
                    $state['trailerCount'] = 0;
                    $state['trailerBytes'] = 0;
                } else {
                    $state['chunkRemaining'] = $size;
                    $state['chunkMode'] = 'data';
                }
                return $frame;
            }
            if ($line === '') {
                $state['bodyDone'] = true;
                $state['chunkMode'] = 'done';
                return $frame;
            }
            $state['trailerCount']++;
            $state['trailerBytes'] += $frame;
            if ($state['trailerCount'] > static::$maxHeaderCount || $state['trailerBytes'] > static::$maxHeaderLength
                || !preg_match("/^[!#$%&'*+.^_`|~0-9A-Za-z-]+:[^\\r\\n]*$/D", $line)) {
                static::rejectStreamBody($connection, static::HTTP_400);
                return 0;
            }
            [$name, $value] = explode(':', $line, 2);
            if (!static::validFieldValue($value)) {
                static::rejectStreamBody($connection, static::HTTP_400);
                return 0;
            }
            $lower = strtolower($name);
            if (static::forbiddenTrailerField($lower)) {
                static::rejectStreamBody($connection, static::HTTP_400);
                return 0;
            }
            $state['trailers'][$lower] = isset($state['trailers'][$lower])
                ? $state['trailers'][$lower] . ', ' . trim($value)
                : trim($value);
            return $frame;
        }
        if ($mode === 'data') {
            $room = $discard ? strlen($buffer) : $state['bodyStream']->getAvailableBytes();
            if ($room === 0) {
                $connection->pauseRecv();
                $state['paused'] = true;
                return 0;
            }
            $take = min((int)$state['chunkRemaining'], $room, 65_536, strlen($buffer));
            $state['chunkRemaining'] -= $take;
            $state['wireBytes'] += $take;
            $state['deliver'] = !$discard;
            if ($state['chunkRemaining'] === 0) {
                $state['chunkMode'] = 'data-crlf';
            }
            return $take;
        }
        if ($mode === 'data-crlf') {
            if (strlen($buffer) < 2) {
                return 0;
            }
            if (substr($buffer, 0, 2) !== "\r\n") {
                static::rejectStreamBody($connection, static::HTTP_400);
                return 0;
            }
            $state['wireBytes'] += 2;
            $state['chunkMode'] = 'size';
            $state['deliver'] = false;
            return 2;
        }
        return 0;
    }

    private static function rejectStreamBody(TcpConnection $connection, string $badRequest): void
    {
        $response = $connection->context->http1StreamState['response'] ?? null;
        if ($response instanceof \localzet\Server\Protocols\HttpResponseStreamInterface) {
            if (!$response->isComplete()) {
                $response->cancel();
            } else {
                $connection->destroy();
            }
            return;
        }
        static::reject($connection, $badRequest);
    }

    public static function encode(mixed $data, ConnectionInterface $connection): string
    {
        if (!$connection instanceof TcpConnection) {
            throw new \InvalidArgumentException('HTTP requires TcpConnection.');
        }

        // Chunk objects sent through the protocol (raw=false) let HTTP own the
        // end-of-stream lifecycle. This is preferable to raw writes because the
        // final zero chunk can honor a pending `Connection: close` request.
        if ($data instanceof Chunk) {
            if (($connection->context->httpChunkedResponseOpen ?? false) !== true) {
                throw new \RuntimeException('HTTP Chunk sent without an active chunked response.');
            }

            $encodedChunk = (string)$data;
            if ($data->buffer === '') {
                unset($connection->context->httpChunkedResponseOpen);
                if (($connection->context->httpCloseAfterChunkedResponse ?? false) === true) {
                    unset($connection->context->httpCloseAfterChunkedResponse);
                    $connection->context->closeAfterProtocolSend = true;
                }
            }
            return $encodedChunk;
        }

        if (!$data instanceof Response) {
            $body = (string)$data;
            $response = new Response(200, ['Content-Type' => 'text/html; charset=utf-8'], $body);
        } else {
            $response = $data;
        }

        $altSvc = $connection->server?->getHttp3AltSvcHeader();
        if ($response->getStatusCode() >= 200
            && $altSvc !== null
            && $response->getHeader('Alt-Svc') === null) {
            $response->withHeader('Alt-Svc', $altSvc);
        }

        if ($connection->headers) {
            $response->withHeaders($connection->headers);
            $connection->headers = [];
        }

        $isFinalResponse = $response->getStatusCode() >= 200;
        if ($isFinalResponse) {
            $requestVersion = (string)($connection->context->httpRequestVersion ?? '1.1');
            if (in_array($requestVersion, ['1.0', '1.1'], true)) {
                $response->withProtocolVersion($requestVersion);
            }

            $responseConnection = $response->getHeader('Connection');
            $responseTokens = array_filter(array_map(
                'trim',
                explode(',', strtolower(implode(',', (array)($responseConnection ?? ''))))
            ));
            $shouldClose = (bool)($connection->context->httpShouldCloseAfterResponse ?? false)
                || in_array('close', $responseTokens, true);

            if ($shouldClose) {
                $response->withHeader('Connection', 'close');

                $transferEncoding = strtolower(implode(',', (array)($response->getHeader('Transfer-Encoding') ?? '')));
                $isChunkedStream = in_array('chunked', array_filter(array_map('trim', explode(',', $transferEncoding))), true);
                if ($isChunkedStream) {
                    // Header block is only the beginning of the response. Closing
                    // here would discard subsequent Chunk objects. Defer the
                    // transport close until the terminating zero chunk.
                    $connection->context->httpChunkedResponseOpen = true;
                    $connection->context->httpCloseAfterChunkedResponse = true;
                } else {
                    // TcpConnection::send() переводит socket в graceful ENDING
                    // только после попадания encoded response в send path.
                    $connection->context->closeAfterProtocolSend = true;
                }
            } elseif ($requestVersion === '1.0' && $responseConnection === null) {
                $response->withHeader('Connection', 'keep-alive');
            }

            if (!$shouldClose) {
                $transferEncoding = strtolower(implode(',', (array)($response->getHeader('Transfer-Encoding') ?? '')));
                if (in_array('chunked', array_filter(array_map('trim', explode(',', $transferEncoding))), true)) {
                    $connection->context->httpChunkedResponseOpen = true;
                    unset($connection->context->httpCloseAfterChunkedResponse);
                }
            }

            unset(
                $connection->context->httpRequestVersion,
                $connection->context->httpShouldCloseAfterResponse
            );
        }

        if ($response->file !== null) {
            return static::encodeFile($response, $connection);
        }

        return (string)$response;
    }

    /** @return array<string,list<string>>|null */
    protected static function parseFramingHeaders(string $head): ?array
    {
        $headers = [];
        if ($head === '') {
            return $headers;
        }

        $lines = explode("\r\n", $head);
        if (count($lines) > static::$maxHeaderCount) {
            return null;
        }
        foreach ($lines as $line) {
            if ($line === '' || $line[0] === ' ' || $line[0] === "\t") {
                // obs-fold больше не поддерживается: он создаёт неоднозначность parser'ов.
                return null;
            }
            $parts = explode(':', $line, 2);
            if (count($parts) !== 2) {
                return null;
            }
            $name = $parts[0];
            if (!preg_match("/^[!#$%&'*+.^_`|~0-9A-Za-z-]+$/D", $name)) {
                return null;
            }
            $value = trim($parts[1], " \t");
            if (!static::validFieldValue($value)) {
                return null;
            }
            $headers[strtolower($name)][] = $value;
        }
        return $headers;
    }

    protected static function sendContinueOnce(TcpConnection $connection): void
    {
        if (($connection->context->httpContinueSent ?? false) === true) {
            return;
        }
        $connection->context->httpContinueSent = true;
        $connection->send("HTTP/1.1 100 Continue\r\n\r\n", true);
    }

    protected static function validHost(string $host): bool
    {
        if ($host === '' || preg_match('/\s/', $host) || str_contains($host, '/') || str_contains($host, '@') || str_contains($host, '\\')) {
            return false;
        }

        // IPv6 literal: [::1] или [::1]:8080. Проверяем сам IPv6 через PHP,
        // а port — отдельно, чтобы `:99999` не проходил только из-за пяти цифр.
        if ($host[0] === '[') {
            if (!preg_match('/^\[([^]]+)](?::([0-9]{1,5}))?$/D', $host, $match)) {
                return false;
            }
            if (filter_var($match[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
                return false;
            }
            return !isset($match[2]) || static::validPort($match[2]);
        }

        if (!preg_match('/^([A-Za-z0-9._-]+)(?::([0-9]{1,5}))?$/D', $host, $match)) {
            return false;
        }
        return !isset($match[2]) || static::validPort($match[2]);
    }

    protected static function validPort(string $port): bool
    {
        return $port !== '' && ctype_digit($port) && (int)$port <= 65535;
    }

    protected static function inputChunked(string $buffer, TcpConnection $connection, int $headerLength): int
    {
        $connection->context->httpChunked = true;
        $bufferLength = strlen($buffer);
        $state = $connection->context->httpChunkedParserState ?? null;
        if (!is_array($state) || ($state['headerLength'] ?? null) !== $headerLength) {
            $state = static::newChunkedParserState($headerLength);
        }

        while (true) {
            if ($state['mode'] === 'size') {
                if (!static::readChunkedSizeLine($buffer, $connection, $state, $bufferLength)) {
                    return 0;
                }
                continue;
            }

            if ($state['mode'] === 'data') {
                if (!static::readChunkedData($buffer, $connection, $state, $bufferLength)) {
                    return 0;
                }
                continue;
            }

            $completeLength = null;
            if (!static::readChunkedTrailer($buffer, $connection, $state, $bufferLength, $completeLength)) {
                return 0;
            }
            if ($completeLength !== null) {
                return $completeLength;
            }
        }
    }

    /** @return array{headerLength: int, mode: string, pos: int, scanOffset: int, chunkSize: int, trailerCount: int, trailerBytes: int} */
    private static function newChunkedParserState(int $headerLength): array
    {
        return [
            'headerLength' => $headerLength,
            'mode' => 'size',
            'pos' => $headerLength,
            'scanOffset' => $headerLength,
            'chunkSize' => 0,
            'trailerCount' => 0,
            'trailerBytes' => 0,
        ];
    }

    /** @param array<string, int|string> $state */
    private static function readChunkedSizeLine(string $buffer, TcpConnection $connection, array &$state, int $bufferLength): bool
    {
        $lineEnd = strpos($buffer, "\r\n", $state['scanOffset']);
        if ($lineEnd === false) {
            $state['scanOffset'] = max($state['pos'], $bufferLength - 1);
            $connection->context->httpChunkedParserState = $state;
            return false;
        }

        $sizeLine = substr($buffer, $state['pos'], $lineEnd - $state['pos']);
        $semicolon = strpos($sizeLine, ';');
        $hex = $semicolon === false ? $sizeLine : substr($sizeLine, 0, $semicolon);
        if ($hex === '' || strlen($hex) > 16 || !ctype_xdigit($hex)) {
            static::reject($connection, static::HTTP_400);
            return false;
        }

        $size = hexdec($hex);
        if (!is_int($size)) {
            static::reject($connection, static::HTTP_400);
            return false;
        }
        $state['pos'] = $lineEnd + 2;

        if ($size === 0) {
            $state['mode'] = 'trailers';
            $state['scanOffset'] = $state['pos'];
            $state['trailerCount'] = 0;
            $state['trailerBytes'] = 0;
            return true;
        }

        if ($size > $connection->maxPackageSize || $state['pos'] + $size + 2 > $connection->maxPackageSize) {
            static::reject($connection, static::HTTP_413);
            return false;
        }
        $state['chunkSize'] = $size;
        $state['mode'] = 'data';
        return true;
    }

    /** @param array<string, int|string> $state */
    private static function readChunkedData(string $buffer, TcpConnection $connection, array &$state, int $bufferLength): bool
    {
        $dataEnd = $state['pos'] + $state['chunkSize'];
        if ($dataEnd + 2 > $bufferLength) {
            $connection->context->httpChunkedParserState = $state;
            return false;
        }
        if (substr($buffer, $dataEnd, 2) !== "\r\n") {
            static::reject($connection, static::HTTP_400);
            return false;
        }

        $state['pos'] = $dataEnd + 2;
        $state['scanOffset'] = $state['pos'];
        $state['mode'] = 'size';
        return true;
    }

    /** @param array<string, int|string> $state */
    private static function readChunkedTrailer(
        string $buffer,
        TcpConnection $connection,
        array &$state,
        int $bufferLength,
        ?int &$completeLength
    ): bool {
        $trailerEnd = strpos($buffer, "\r\n", $state['scanOffset']);
        if ($trailerEnd === false) {
            $state['scanOffset'] = max($state['pos'], $bufferLength - 1);
            $connection->context->httpChunkedParserState = $state;
            return false;
        }
        if ($trailerEnd === $state['pos']) {
            $completeLength = $state['pos'] + 2;
            if ($completeLength > $connection->maxPackageSize) {
                static::reject($connection, static::HTTP_413);
                return false;
            }
            unset($connection->context->httpChunkedParserState);
            return true;
        }

        $trailerLine = substr($buffer, $state['pos'], $trailerEnd - $state['pos']);
        $state['trailerCount']++;
        $state['trailerBytes'] += strlen($trailerLine) + 2;
        if ($state['trailerCount'] > static::$maxHeaderCount || $state['trailerBytes'] > static::$maxHeaderLength) {
            static::reject($connection, static::HTTP_431);
            return false;
        }
        if (!preg_match("/^[!#$%&'*+.^_`|~0-9A-Za-z-]+:[^\\r\\n]*$/D", $trailerLine)) {
            static::reject($connection, static::HTTP_400);
            return false;
        }

        [$trailerName, $trailerValue] = explode(':', $trailerLine, 2);
        if (!static::validFieldValue($trailerValue)) {
            static::reject($connection, static::HTTP_400);
            return false;
        }
        if (static::forbiddenTrailerField(strtolower($trailerName))) {
            static::reject($connection, static::HTTP_400);
            return false;
        }
        $state['pos'] = $trailerEnd + 2;
        $state['scanOffset'] = $state['pos'];
        return true;
    }

    /**
     * Fields that affect framing/routing/connection semantics cannot arrive late
     * in trailers after the server has already made those decisions.
     */
    protected static function forbiddenTrailerField(string $name): bool
    {
        return in_array($name, [
            'content-length',
            'transfer-encoding',
            'host',
            'connection',
            'trailer',
            'upgrade',
            'te',
            'expect',
        ], true);
    }

    /** Field values permit HTAB, visible ASCII and obs-text, but no other CTLs. */
    protected static function validFieldValue(string $value): bool
    {
        return preg_match('/^[\x09\x20-\x7e\x80-\xff]*$/D', $value) === 1;
    }

    /** @return array{0:string,1:array<string,string>} */
    protected static function decodeChunked(string $buffer): array
    {
        $headEnd = strpos($buffer, "\r\n\r\n");
        if ($headEnd === false) {
            throw new \RuntimeException('Chunked request has no complete header.');
        }

        $head = substr($buffer, 0, $headEnd);
        // Удаляем TE и нормализуем body в обычный Content-Length request.
        $head = preg_replace('/\r\nTransfer-Encoding\s*:[^\r\n]*/i', '', "\r\n" . $head);
        $head = ltrim((string)$head, "\r\n");

        $pos = $headEnd + 4;
        $body = '';
        $trailers = [];

        while (true) {
            $lineEnd = strpos($buffer, "\r\n", $pos);
            if ($lineEnd === false) {
                break;
            }
            $sizeLine = substr($buffer, $pos, $lineEnd - $pos);
            $semicolon = strpos($sizeLine, ';');
            $hex = $semicolon === false ? $sizeLine : substr($sizeLine, 0, $semicolon);
            $size = hexdec($hex);
            $pos = $lineEnd + 2;

            if ($size === 0) {
                while (($trailerEnd = strpos($buffer, "\r\n", $pos)) !== false && $trailerEnd !== $pos) {
                    $line = substr($buffer, $pos, $trailerEnd - $pos);
                    $parts = explode(':', $line, 2);
                    if (count($parts) !== 2 || !static::validFieldValue($parts[1])) {
                        throw new \RuntimeException('Chunked request has an invalid trailer field value.');
                    }
                    [$name, $value] = $parts;
                    $trailers[strtolower($name)] = trim($value, " \t");
                    $pos = $trailerEnd + 2;
                }
                break;
            }

            $body .= substr($buffer, $pos, $size);
            $pos += $size + 2;
        }

        $head = preg_replace('/\r\nContent-Length\s*:[^\r\n]*/i', '', "\r\n" . $head);
        $head = ltrim((string)$head, "\r\n");
        return [$head . "\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body, $trailers];
    }

    protected static function encodeFile(Response $response, TcpConnection $connection): string
    {
        $info = $response->file;
        $file = $info['file'];
        clearstatcache(true, $file);
        $size = filesize($file);
        if ($size === false) {
            return (string)(new Response(404, [], '404 Not Found'));
        }

        $offset = max(0, (int)($info['offset'] ?? 0));
        $length = max(0, (int)($info['length'] ?? 0));
        if ($offset > $size) {
            return (string)(new Response(416, ['Content-Range' => 'bytes */' . $size]));
        }

        $bodyLength = $length > 0 ? min($length, $size - $offset) : $size - $offset;
        $response->withHeader('Accept-Ranges', 'bytes')->withHeader('Content-Length', (string)$bodyLength);

        if ($offset !== 0 || $length !== 0) {
            $response->withStatus(206);
            $lastByte = $bodyLength > 0 ? $offset + $bodyLength - 1 : $offset;
            $response->withHeader('Content-Range', 'bytes ' . $offset . '-' . $lastByte . '/' . $size);
        }

        // HEAD должен вернуть те же representation headers, но не читать файл с диска.
        if ($response->isBodySuppressed()) {
            $response->file = null;
            $response->withBody('');
            return (string)$response;
        }

        // Маленький файл дешевле отправить одним HTTP message без отдельного stream lifecycle.
        if ($bodyLength <= 2 * 1024 * 1024) {
            $body = $bodyLength === 0 ? '' : file_get_contents($file, false, null, $offset, $bodyLength);
            if ($body === false || strlen($body) !== $bodyLength) {
                // Head ещё не ушёл в socket, поэтому здесь можно безопасно вернуть
                // полноценную ошибку вместо response с ложным Content-Length.
                return (string)(new Response(500, ['Connection' => 'close'], '500 Internal Server Error'));
            }
            $response->file = null;
            $response->withBody($body);
            return (string)$response;
        }

        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            return (string)(new Response(403, [], '403 Forbidden'));
        }
        if ($offset > 0 && fseek($handle, $offset) !== 0) {
            fclose($handle);
            return (string)(new Response(416, ['Content-Range' => 'bytes */' . $size]));
        }

        $remaining = $bodyLength;
        $previousDrain = $connection->onBufferDrain;
        $connection->context->streamSending = true;
        $connection->context->closeAfterStream = null;

        $drainCallback = null;
        $cleanup = null;
        $pump = null;

        /**
         * Завершает владение file stream и восстанавливает callback приложения.
         * $complete=false используется из TcpConnection::destroy(): там нельзя
         * повторно инициировать close/end.
         */
        $cleanup = function (bool $complete = true) use (
            $connection,
            $handle,
            $previousDrain,
            &$drainCallback
        ): void {
            if (is_resource($handle)) {
                fclose($handle);
            }

            if ($connection->onBufferDrain === $drainCallback) {
                $connection->onBufferDrain = $previousDrain;
            }

            $connection->context->streamSending = false;
            unset($connection->context->streamCleanup);

            if (!$complete) {
                unset($connection->context->closeAfterStream);
                return;
            }

            $after = $connection->context->closeAfterStream ?? null;
            unset($connection->context->closeAfterStream);
            if (!is_array($after)) {
                return;
            }

            if (($after['mode'] ?? 'close') === 'end') {
                $connection->end($after['data'] ?? null, (bool)($after['raw'] ?? false));
            } else {
                $connection->close($after['data'] ?? null, (bool)($after['raw'] ?? false));
            }
        };
        $connection->context->streamCleanup = $cleanup;

        // Читаем только тогда, когда предыдущий кусок полностью принят socket layer.
        // Если fwrite частичный, TcpConnection буферизует хвост и onBufferDrain
        // возобновит этот pump после опустошения очереди.
        $pump = function () use ($connection, $handle, &$remaining, &$cleanup): void {
            $sentThisTurn = 0;
            while ($remaining > 0 && is_resource($handle)) {
                $chunkSize = min(1024 * 1024, $remaining);
                $chunk = fread($handle, $chunkSize);
                if ($chunk === false || $chunk === '') {
                    // Headers уже могли уйти с исходным Content-Length. Продолжать
                    // соединение после premature EOF нельзя: клиент иначе примет
                    // следующий HTTP response за хвост текущего body.
                    $remaining = 0;
                    $cleanup(false);
                    $connection->destroy();
                    return;
                }

                $remaining -= strlen($chunk);
                $result = $connection->send($chunk, true);
                if ($result === false) {
                    $cleanup(false);
                    $connection->destroy();
                    return;
                }
                if ($result === null) {
                    return;
                }

                $sentThisTurn += strlen($chunk);
                // Даже если kernel buffer очень большой, не монополизируем loop.
                if ($sentThisTurn >= 4 * 1024 * 1024 && $remaining > 0) {
                    $connection->getEventLoop()->delay(0.0, static function () use (&$pump): void {
                        $pump();
                    });
                    return;
                }
            }

            if ($remaining <= 0) {
                $cleanup(true);
            }
        };

        $drainCallback = function (TcpConnection $drainedConnection) use ($previousDrain, &$pump): void {
            try {
                if ($previousDrain !== null) {
                    $previousDrain($drainedConnection);
                }
            } finally {
                $pump();
            }
        };
        $connection->onBufferDrain = $drainCallback;

        // Head обязан предшествовать телу. Если head буферизовался частично,
        // первый chunk будет запущен onBufferDrain; иначе стартуем сразу.
        $headResult = $connection->send((string)$response, true);
        if ($headResult === false) {
            $cleanup(false);
            return '';
        }
        if ($headResult === true) {
            $pump();
        }
        return '';
    }

    protected static function reject(TcpConnection $connection, string $response): void
    {
        unset($connection->context->httpChunkedParserState);
        $connection->close($response, true);
    }
}
