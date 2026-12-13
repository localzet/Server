# Changelog

## 7.6.0 (2026-12-13)

### English

- One `https://` listener serves HTTP/1.1 and HTTP/2 over TCP and HTTP/3 over QUIC/UDP. Plain `http://` remains available, including optional h2c prior knowledge.
- Added the backwards-compatible `onHttpStreamRequest` API for non-blocking request and response body streaming across HTTP/1.1, HTTP/2 and HTTP/3. Body queues are bounded; partial reads/writes, flow-control credit, trailers, cancellation and backpressure are exposed to applications.
- Added HTTP/2 graceful GOAWAY draining and completed HTTP/3 GOAWAY handling for accepted and refused request streams.
- Added a gRPC server for unary, client-streaming, server-streaming and bidirectional streaming calls over HTTP/2. Handlers exchange serialized protobuf bytes; identity message encoding is supported.
- Added independent-client integration coverage for gRPC status/trailers, deadlines, cancellation, all RPC shapes and continued connection use after cancellation.
- Retained optional native protocol extensions and PHP 8.1+ core runtime support.

### Русский

- Один listener `https://` обслуживает HTTP/1.1 и HTTP/2 поверх TCP, а HTTP/3 — поверх QUIC/UDP. Обычный `http://` остаётся доступен, включая опциональный h2c prior knowledge.
- Добавлен совместимый с прежним API callback `onHttpStreamRequest` для неблокирующей потоковой передачи тел запросов и ответов в HTTP/1.1, HTTP/2 и HTTP/3. Очереди ограничены; приложение управляет частичным чтением и записью, flow-control credit, trailers, отменой и backpressure.
- Добавлено корректное завершение HTTP/2 через GOAWAY; обработка HTTP/3 GOAWAY охватывает принятые и отклоняемые потоки.
- Добавлен gRPC-сервер поверх HTTP/2 для unary, client-streaming, server-streaming и двунаправленных streaming-вызовов. Обработчики передают сериализованные protobuf-байты; поддерживается identity encoding сообщений.
- Добавлены интеграционные проверки независимым клиентом: gRPC status/trailers, deadlines, отмена, все формы RPC и продолжение работы соединения после отмены.
- Сохранены опциональные нативные расширения и поддержка ядром PHP 8.1+.

### Scope

The gRPC server does not generate protobuf services and does not provide a gRPC client, health/reflection services, gRPC-Web, gzip message compression, or gRPC over HTTP/3. Applications provide authentication, authorization and protobuf serialization. Optional HTTP/2 and HTTP/3 extensions must match the installed PHP ABI. Windows, all native extension combinations and routed-network QUIC behavior are not covered by the Linux CI matrix.
