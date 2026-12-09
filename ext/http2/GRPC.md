# Experimental gRPC unary server / Экспериментальный unary gRPC

The opt-in HTTP/2 server accepts unary RPCs using the standard five-byte gRPC message envelope and final status metadata. No extra PHP dependency is required to dispatch serialized protobuf bytes; use generated protobuf classes in the callback when required. Rebuild localzet_http2 with response trailers.

```php
use localzet\Server\Protocols\Grpc\UnaryServer;
use localzet\Server\Protocols\Http2Request;

$grpc = new UnaryServer();
$grpc->register('/example.Echo/Unary', static fn (string $protobuf): string => $protobuf);
$server->onHttpRequest = static function ($request, $connection) use ($grpc): void {
    if ($request instanceof Http2Request && $grpc->handle($request) !== null) {
        return;
    }
    $request->respond(404);
};
```

Scope: buffered unary only, identity encoding, raw protobuf bytes, no generated services, streaming, client, reflection, health service or gRPC-Web. Timeout is measured from dispatch (not from first headers); synchronous callbacks cannot be preempted. HTTP/2 native limits apply before the dispatcher, and HTTP/2 reset may prevent returning gRPC status. Application must configure auth and avoid blocking callbacks.

Русский: опциональный unary API использует стандартный пятибайтовый framing, HTTP/2 и завершающий grpc-status. Callback получает сериализованный protobuf и может использовать сгенерированные классы приложения. Пересоберите localzet_http2 с поддержкой response trailers. Пока только буферизованный unary, identity, без streaming, клиента, генерации сервисов, reflection, health и gRPC-Web. Deadline проверяется с момента dispatch, синхронный callback не прерывается. Нативные ограничения HTTP/2 действуют до dispatcher-а; при reset статус gRPC может не дойти. Аутентификация и авторизация остаются обязанностью приложения.
