<!-- Copyright © 2016-2026 Localzet Group. All rights reserved. -->
<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->

# gRPC server

The gRPC server handles HTTP/2 RPC requests through the same stream callback used by HTTP. It implements the gRPC five-byte message envelope and finishes responses with `grpc-status` and optional `grpc-message` trailers. The application owns protobuf serialization and service policy.

## Requirements

- PHP 8.1+ and the optional `localzet_http2` extension built for the active PHP ABI.
- nghttp2 1.41+.
- The extension integration build also needs Python grpcio for independent client interoperability checks.

Build and run the complete H2, GOAWAY, streaming-body and gRPC interoperability suite with:

```sh
sh tests/ext_http2/build-and-test.sh
```

## Streaming RPCs

Register RPC methods on `localzet\Server\Protocols\Grpc\Server` and pass requests from `onHttpStreamRequest`:

```php
use localzet\Server;
use localzet\Server\Protocols\Grpc\RequestStream;
use localzet\Server\Protocols\Grpc\ResponseWriter;
use localzet\Server\Protocols\Grpc\Server as GrpcServer;
use localzet\Server\Protocols\HttpStreamRequestInterface;

$grpc = new GrpcServer();
$grpc->unary('/example.Echo/Unary', static fn (string $message): string => $message);
$grpc->serverStreaming('/example.Echo/Expand', static function (string $message, ResponseWriter $response): void {
    $response->writeMessage($message . '-part-1');
    $response->writeMessage($message . '-part-2');
    $response->finish();
});
$grpc->clientStreaming('/example.Echo/Collect', static function (RequestStream $request, ResponseWriter $response): void {
    $messages = [];
    $request->onMessage(static function (string $message) use (&$messages): void { $messages[] = $message; });
    $request->onEnd(static function () use (&$messages, $response): void {
        $response->writeMessage(implode(',', $messages));
        $response->finish();
    });
});
$grpc->bidiStreaming('/example.Echo/Chat', static function (RequestStream $request, ResponseWriter $response): void {
    $request->onMessage(static fn (string $message) => $response->writeMessage($message));
    $request->onEnd(static fn () => $response->finish());
});

$server = new Server('https://0.0.0.0:8443');
$server->onHttpStreamRequest = static function (HttpStreamRequestInterface $request) use ($grpc): void {
    if ($grpc->handle($request) !== null) return;
    // Handle non-gRPC streaming HTTP requests here.
};
Server::runAll();
```

The `unary()` callback receives one serialized protobuf message and returns one serialized response. `serverStreaming()` receives that message and a `ResponseWriter`. `clientStreaming()` and `bidiStreaming()` receive a `RequestStream` and `ResponseWriter`; register `onMessage()`/`onEnd()` before the request body pump starts. A streaming handler that produces data later should retain the writer and call `finish()` when the RPC is complete.

`RequestStream` parses gRPC messages incrementally even when an envelope is split across HTTP DATA frames or multiple envelopes share one frame. Message and queued-byte limits are finite. `ResponseWriter::writeMessage()` returns `false` when its bounded queue cannot accept a message; retry after its `onWritable()` callback. HTTP transport backpressure is handled through the response stream. `CallContext` exposes request metadata, cancellation state and deadlines; use `onCancel()` to stop application work and release associated resources. Binary metadata values retain their HTTP header representation and are not decoded by the dispatcher.

## Unary convenience API

`localzet\Server\Protocols\Grpc\UnaryServer` remains available for applications using the complete-request callback. It buffers the incoming RPC body, invokes a registered unary method, and sends a trailers-only response for errors. Prefer the streaming server when request bodies need to remain bounded independently of HTTP/2's configured body limit.

## Supported scope

- HTTP/2 over the shared HTTPS listener. The server does not implement gRPC over HTTP/3.
- Unary, client-streaming, server-streaming and bidirectional streaming RPCs.
- Identity message encoding. Requests using another `grpc-encoding` receive an unsupported-encoding status.
- Serialized protobuf bytes supplied by application handlers; no generated service classes are required by the dispatcher.
- `grpc-timeout`, cancellation, deadlines, message-size limits, gRPC status and trailers.
- `application/grpc` and `application/grpc+proto` content types.

The package does not include a gRPC client, protobuf code generator, gzip message compression, reflection, health checking, gRPC-Web, automatic retries or load balancing. Synchronous PHP callbacks cannot be preempted; check `CallContext::isCancelled()` in long-running work and avoid blocking the event loop. Applications must implement authentication, authorization, metadata policy, protobuf serialization and any retry/idempotency behavior. A client reset can prevent delivery of a final gRPC status.

## gRPC specification

The wire format follows the gRPC HTTP/2 protocol specification. HTTP/2 stream framing, flow control, TLS and connection shutdown follow the corresponding HTTP specifications and the implementation of the optional nghttp2 extension. This guide describes the tested implementation scope; it is not a claim of full gRPC ecosystem feature parity.

---

# gRPC-сервер

gRPC-сервер обрабатывает RPC через HTTP/2 и тот же streaming callback, что и обычный HTTP. Он использует пятибайтовый gRPC framing и завершает ответы trailers с `grpc-status` и опциональным `grpc-message`. Сериализацию protobuf и политику сервиса задаёт приложение.

## Требования

- PHP 8.1+ и необязательное расширение `localzet_http2`, собранное под активный PHP ABI.
- nghttp2 1.41+.
- Для полной интеграционной сборки и независимого клиента нужен Python grpcio.

Сборка запускает проверки H2, GOAWAY, потоковых тел и gRPC interop:

```sh
sh tests/ext_http2/build-and-test.sh
```

## Streaming RPC

Зарегистрируйте RPC-методы на `localzet\Server\Protocols\Grpc\Server` и передайте запросы из `onHttpStreamRequest`. Полный пример приведён выше. `unary()` получает сериализованный protobuf и возвращает один ответ. `serverStreaming()` получает запрос и `ResponseWriter`. `clientStreaming()` и `bidiStreaming()` получают `RequestStream` и `ResponseWriter`; обработчики сообщений и EOF зарегистрируйте до запуска чтения тела.

`RequestStream` разбирает сообщения по мере поступления данных, в том числе когда envelope разделён между HTTP DATA кадрами. Размер одного сообщения и очередь байтов ограничены. `ResponseWriter::writeMessage()` возвращает `false`, если его очередь заполнена; повторите попытку после `onWritable()`. Транспортный backpressure обрабатывается HTTP response stream. `CallContext` содержит metadata запроса, состояние отмены и deadline; через `onCancel()` остановите работу приложения и освободите связанные ресурсы. Бинарные metadata остаются в wire-представлении HTTP-заголовков; dispatcher их не декодирует.

## Удобный unary API

`localzet\Server\Protocols\Grpc\UnaryServer` остаётся доступен для полного callback запроса. Он буферизует тело RPC, вызывает unary-метод и для ошибок отправляет trailers-only ответ. Если нужно ограничивать память отдельно от общего лимита тела HTTP/2, используйте streaming server.

## Границы поддержки

- HTTP/2 через общий HTTPS listener. gRPC поверх HTTP/3 не реализован.
- Unary, client-streaming, server-streaming и bidirectional streaming RPC.
- Identity encoding сообщений. Для другого `grpc-encoding` сервер возвращает статус неподдерживаемого кодирования.
- Обработчики работают с сериализованными protobuf-байтами; dispatcher не требует сгенерированных классов сервиса.
- `grpc-timeout`, отмена, deadline, ограничения размера сообщения, gRPC status и trailers.
- Content-Type `application/grpc` и `application/grpc+proto`.

В пакет не входят gRPC-клиент, генератор protobuf-кода, gzip-сжатие сообщений, reflection, health checking, gRPC-Web, автоматические retries и балансировка. Синхронный PHP callback нельзя принудительно прервать; проверяйте `CallContext::isCancelled()` в долгой операции и не блокируйте event loop. Приложение отвечает за аутентификацию, авторизацию, политику metadata, сериализацию protobuf и поведение повторных вызовов. После client reset сервер может не успеть отправить завершающий gRPC status.

## Спецификация gRPC

Формат сообщений следует спецификации gRPC поверх HTTP/2. Кадрирование HTTP/2, flow control, TLS и завершение соединений реализуются соответствующими HTTP-спецификациями и необязательным расширением nghttp2. Документ описывает фактически проверенную область реализации и не заявляет полного покрытия экосистемы gRPC.
