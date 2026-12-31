# Localzet Server

[Русская документация](README.ru.md)

Event-driven PHP server runtime for long-lived TCP, UDP, WebSocket and HTTP services. It combines HTTP/1.1, HTTP/2 and HTTP/3 on the same HTTPS address, with plain HTTP available for internal backends.

## What it provides

- One `https://` listener for HTTP/1.1 and HTTP/2 over TCP and HTTP/3 over QUIC/UDP. HTTP/2 and HTTP/3 are optional native extensions; clients negotiate the best transport they support. HTTP/3 discovery uses `Alt-Svc` when the listener's TLS policy supports QUIC.
- Plain `http://` without TLS, including HTTP/1.1 and optional h2c prior knowledge. A reverse proxy such as Traefik is optional; it can forward cleartext HTTP to a private backend listener.
- An opt-in non-blocking request/response body streaming API with bounded queues, backpressure, trailers and cancellation across HTTP/1.1, HTTP/2 and HTTP/3. Existing complete-body callbacks remain available.
- Graceful HTTP/2 and HTTP/3 connection draining, plus TCP, UDP, timers, multi-process workers, lifecycle hooks and runtime controls.
- A gRPC server for unary, client-streaming, server-streaming and bidirectional streaming RPCs over HTTP/2. It passes serialized protobuf bytes to application handlers and does not generate service code.
- Raw QUIC and asynchronous HTTP/3 client APIs, documented separately from the HTTP server listener.

HTTP/3 requires TLS 1.3 and a compatible QUIC TLS policy. Native protocol extensions must be built for the PHP ABI in use. The core runtime has no mandatory third-party PHP package dependency.

See the [protocol guide](https://server.localzet.com/current/protocols), [installation guide](https://server.localzet.com/current/installation), [gRPC guide](ext/http2/GRPC.md), and native [HTTP/2](ext/http2/README.md) and [HTTP/3/QUIC](ext/http3/README.md) notes. The [changelog](CHANGELOG.md) describes the current release contents.

## Requirements

- PHP 8.1+
- Composer is required for package installation, but the runtime core has no mandatory third-party PHP package
  dependency
- Unix: `pcntl` and `posix` are recommended for multi-process mode
- Windows works in single-process mode
- The core CI matrix covers PHP 8.1 through 8.5; optional extension combinations are not all covered by that matrix

Optional integrations such as `revolt/event-loop`, `localzet/events`, `sockets`, `event`, `ev`, `swoole`, `swow`, Redis
and MongoDB add event-loop, lifecycle, hot-upgrade and session capabilities. Portable `Select` remains available without
Revolt.

## Install

```bash
composer require localzet/server
```

For local development and release validation:

```bash
composer install
composer check
composer test:all
composer test:integration
composer release:audit
composer analyze
composer benchmark -- --smoke
sh tests/ext_http2/build-and-test.sh
sh tests/ext_http3/build-and-test.sh
```

`composer analyze` performs basic PHPStan level-0 analysis of the core. Optional Swow and MongoDB adapters are excluded
from this check because their extension/package declarations are not installed in the core environment. Higher-level
type analysis and separate optional-adapter validation remain follow-up work.

The core keeps `composer.lock` out of version control because this is a library: consuming applications resolve and lock
their own dependency graph. CI resolves one PHP 8.1-compatible toolchain for the PHP matrix and separately resolves and
tests the latest allowed dev dependencies in its weekly update job. The project uses PHPStan for static analysis and
script-based PHP smoke/integration tests; PHPUnit is not installed because the current test suite does not use it. Run
`composer audit` when reviewing dependency updates.

## Support and operations

- PHP 8.1+ is required. Linux CI covers PHP 8.1–8.5; Windows supports single-process operation and is outside that CI matrix. Optional extension and event-loop combinations require validation on the target environment.
- Unix multi-process supervision uses `pcntl` and `posix`. Hot upgrade requires PHP 8.4+, `ext-sockets`, close-on-exec socket flags and descriptor passing; check `php server.php capabilities --json` before relying on it.
- Tune header, frame, connection and stream queue limits for the application. Configure trusted proxies explicitly before using forwarded client-IP headers. For a private Traefik backend, use `http://`; for direct HTTPS/HTTP/3, allow TCP and UDP on the listener port. Send `SIGTERM` for graceful shutdown.
- Mutual TLS uses PHP's TLS stream context. Set `LOCALZET_SSL_VERIFY_PEER=true` and `LOCALZET_SSL_CAFILE` to require client certificates. Certificate validation does not replace mapping a certificate identity to an application account or authorizing its actions.
- HTTP/2 needs nghttp2 1.41+ and HTTP/3 needs ngtcp2 1.11+, nghttp3 1.8+ and GnuTLS 3.8+. HTTP/3 listener support is disabled when its QUIC endpoint cannot honor the configured TLS policy; HTTPS over TCP remains available.
- The built-in gateway handles HTTP/1.x and raw TCP proxying. It is not a general-purpose API gateway. Route only to trusted upstreams and set connection and time limits.
- Worker state is process-local unless the application uses shared storage or IPC. A worker crash cannot restore in-memory connection state; graceful drain is bounded by the configured shutdown timeout.

The `onHttpStreamRequest` callback receives a request after headers are parsed. `read($maxBytes)` returns available bytes, an empty string when data is not available yet, and `null` at EOF. `write($bytes)` reports how many bytes the transport accepted; when it returns zero, wait for `onWritable()` and retry the remaining data. HTTP/2 and HTTP/3 return receive credit as the application consumes body bytes. HTTP/1 pauses socket reads when its bounded body queue fills.

For HTTP/2 gRPC, `localzet\Server\Protocols\Grpc\Server` supports all four RPC shapes with identity message encoding and serialized protobuf payloads. Application code supplies authentication, authorization, protobuf serialization and handler policy. See [gRPC scope and examples](ext/http2/GRPC.md).

## Development setup

See [contribution guidelines](.github/CONTRIBUTING.md) before submitting changes. Repository settings are provided for
PhpStorm and VS Code; VS Code recommends Intelephense, EditorConfig and Xdebug. Install Composer dev dependencies, then
use the Composer commands listed above or the VS Code task palette. The test suite consists of PHP scripts rather than
PHPUnit test cases.

For security reports, follow the [security policy](.github/SECURITY.md). Do not put vulnerability details in public issues.

## Performance measurement

Run the repeatable parser microbenchmark with `composer benchmark`. It prints JSON including PHP version, OS,
architecture, warm-up, iteration count, elapsed time, throughput and peak memory. For a quick harness check use
`composer benchmark -- --smoke`; smoke numbers are not performance results. Keep the host, PHP build, extensions, and configuration fixed for repeatable measurements. This microbenchmark measures HTTP request parsing only; it does not
represent end-to-end throughput, latency under load, or multi-worker capacity.

## HTTP example

```php
<?php

use localzet\Server;
use localzet\Server\Connection\TcpConnection;
use localzet\Server\Protocols\Http\Request;
use localzet\Server\Protocols\Http\Response;

require __DIR__ . '/vendor/autoload.php';

$server = new Server('http://0.0.0.0:8080');
$server->name = 'api';
$server->count = 4;

// Optional worker recycling thresholds.
$server->maxRequests = 10_000;
$server->maxLifetime = 3600;
$server->maxMemory = 256 * 1024 * 1024;
$server->maxConnections = 10_000;
$server->idleTimeout = 60;
$server->frameTimeout = 15;
$server->tlsHandshakeTimeout = 10;

$server->onMessage = static function (TcpConnection $connection, Request $request): void {
    $connection->send(new Response(200, [
        'Content-Type' => 'application/json; charset=utf-8',
    ], json_encode([
        'ok' => true,
        'path' => $request->path(),
    ], JSON_THROW_ON_ERROR)));
};

Server::runAll();
```

The example is intended for supervised Unix workers. `maxRequests` counts dispatched messages per worker (not only successful HTTP responses); `maxLifetime` is in seconds. `maxMemory` is a PHP allocated-memory threshold in bytes (`memory_get_usage(true)`), not a hard RSS or container limit. Lifetime and memory are checked approximately once per second; reaching an enabled threshold requests graceful worker recycling. Set a worker recycling limit to `0` to disable it.

In single-process mode (Windows or a PHP runtime without `pcntl_fork`), the `count` setting does not create multiple workers and recycling stops the server runtime instead of replacing a worker. For a service that must stay running in this mode, leave these limits disabled or arrange restart through an external supervisor.

HTTP keep-alive and `Connection: close` are handled by the HTTP protocol/transport layer. Application code does not need
to close every ordinary HTTP connection manually.

## Mutual TLS

The HTTPS listener uses PHP's TLS stream context. To require a client certificate issued by a trusted CA, configure the
server certificate/key and the client CA before starting the process:

```sh
export LOCALZET_SSL_CERT=/etc/localzet/server.pem
export LOCALZET_SSL_CERT_KEY=/etc/localzet/server.key
export LOCALZET_SSL_VERIFY_PEER=true
export LOCALZET_SSL_CAFILE=/etc/localzet/client-ca.pem
php server.php start
```

The client must present its certificate and private key during the TLS handshake. Connections with a missing or
untrusted client certificate are rejected before `onConnect` and the HTTP callback run. For TLS listeners, `onConnect`
runs only after a successful handshake. Protect the server private key and distribute client private keys through your
normal secret-management process. This verifies the certificate chain; map client certificates to application
identities and permissions separately.

## External protocol registration

Register external codecs during bootstrap with `localzet\Server\Protocols\ProtocolRegistry`. The registry separates listener and client roles and the transport (`tcp`, `ssl`, `udp`, or `unix` for listeners). It does not implement a protocol automatically.

```php
use localzet\Server\Protocols\ProtocolRegistry;

ProtocolRegistry::register('my-protocol', 'tcp', MyServerCodec::class, MyClientCodec::class);
$server = new \localzet\Server('my-protocol://127.0.0.1:9000');
```

Codecs registered explicitly must implement `ProtocolInterface`. Existing built-in schemes and legacy class discovery remain available. Register before constructing endpoints and before forking workers. A client role on `unix` is not supported by registered aliases yet; use `unix://` and assign the codec explicitly. QUIC requires its own transport implementation.

## Process control

Use the same entry file to control the master process:

```bash
php server.php start
php server.php start -d
php server.php start --daemon
php server.php status
php server.php status --json
php server.php connections
php server.php connections --json
php server.php reload
php server.php reload -g
php server.php reload --graceful
php server.php upgrade
php server.php capabilities
php server.php capabilities --json
php server.php restart
php server.php restart -g
php server.php restart --graceful
php server.php stop
php server.php stop -g
php server.php stop --graceful
php server.php version
php server.php help
```

The short flags `-d` and `-g` are also available as `--daemon` and `--graceful`.
To open the interactive status dashboard, install the optional `localzet/console` package (PHP 8.4.1+) and add this
dispatch to the same entrypoint, after configuring the servers and before `Server::runAll()`:

```php
$arguments = $_SERVER['argv'] ?? ($argv ?? []);
$watchStatus = ($arguments[1] ?? null) === 'status'
    && (in_array('--watch', $arguments, true) || in_array('--live', $arguments, true));

if ($watchStatus) {
    if (!class_exists(\localzet\Console::class)) {
        fwrite(STDERR, "Install localzet/console on PHP 8.4.1+ to use status --watch.\n");
        exit(2);
    }

    $console = new \localzet\Console(['name' => 'Localzet Server'], false);
    $console->add(new \localzet\Console\Commands\StatusCommand());
    exit($console->run());
}

Server::runAll();
```

The Console dashboard is opt-in through `status --watch` (`status --live` remains compatible); all other commands and
the regular `status` output stay with the Server CLI. Use the same entrypoint that started the master so the dashboard
reads the correct runtime snapshot. Monitoring with `status --json` does not require Console.

`reload` performs a rolling worker replacement: one worker is replaced and restored before the next one is touched.
`reload -g` drains connections through the graceful path. Because reload forks from the already loaded master image,
definitions already resident in master are inherited unchanged.

`upgrade` is the code-deployment operation on supported Unix runtimes. The master performs `pcntl_exec()` without
changing its PID, restores the startup lock/listening sockets through authenticated `SCM_RIGHTS` descriptor passing,
rereads the application bootstrap and then rolling-replaces old worker images. If listener topology changes, use
`restart -g`.

`capabilities [--json]` reports whether the host can hot-upgrade and which event-loop backends are actually available.
Hot upgrade needs PHP 8.4+; on PHP 8.1–8.3 the server runs without that capability. Explicitly selecting an unavailable
event-loop backend fails fast instead of silently degrading.

Concurrent `start` commands are protected by a startup `flock`, preventing a second master from racing the PID file or
listener bind. External `SIGTERM` (the normal Docker/systemd/Kubernetes stop signal) uses graceful draining; `SIGINT`
remains the fast-stop signal.

## HTTP file serving

`Response::withFileForRequest()` understands common HTTP cache and range semantics:

```php
$connection->send(
    (new Response())->withFileForRequest($request, __DIR__ . '/public/archive.zip')
);
```

It supports `HEAD`, `ETag` / `If-None-Match`, `Last-Modified` / `If-Modified-Since`, `If-Match`, `If-Unmodified-Since`,
single byte ranges and `If-Range`. Large files are streamed with backpressure instead of being loaded wholly into
memory. Multipart byte ranges are deliberately not implemented yet.

HTTP request limits are configurable globally when an application needs stricter bounds:

```php
use localzet\Server\Protocols\Http;
use localzet\Server\Protocols\Http\Request;

Http::maxHeaderLength(16 * 1024);
Http::maxHeaderCount(100);
Request::$maxMultipartParts = 256;
```

Multipart parsing is limited to 1,024 parts per request by default. Lower `Request::$maxMultipartParts` for the
application; exceeding the configured limit throws `LengthException` when the request body is first parsed. The parser
also handles `Expect: 100-continue`, validates HTTP/1.1 `Host`, rejects ambiguous request framing and accepts
standards-compliant extension methods such as WebDAV verbs rather than using a fixed method whitelist.

## Transport contracts

The legacy `ConnectionInterface` abstract class and existing send/close callbacks remain compatible. Protocol modules can now use capability interfaces under `localzet\Server\Transport`:

- `EndpointInterface` — address and close lifecycle; includes TCP, UDP and HTTP/3 endpoints.
- `ByteStreamInterface` — ordered bytes, raw send, read pause/resume, queue sizes and graceful end; implemented by TCP and async TCP (including TLS and Unix stream sockets).
- `DatagramEndpointInterface` — explicit raw `sendDatagram(string): bool` and `getMaxDatagramSize()`; implemented by UDP and async UDP. Empty datagrams are valid. Async UDP discards oversized incoming datagrams in full instead of passing truncated data to a codec.

- `MultiplexedConnectionInterface` and `MultiplexedStreamInterface` — contracts for independent logical streams, partial writes, read/write readiness, FIN, reset and receive cancellation. These are extension points, not a claim that the current native HTTP/3 endpoint implements generic QUIC. The QUIC stream ID helper models the four RFC 9000 stream types and requires 64-bit PHP.

A successful send is not a delivery acknowledgment from the remote application. HTTP/3 exposes endpoint capabilities only; its response-oriented API does not claim support for generic QUIC streams or raw QUIC datagrams.

## Gateway

The 6.4 line adds a deliberately small programmable gateway layer without coupling it to `Server.php`:

- `Upstream` / `UpstreamPool` with weighted round-robin, least-connections and random selection;
- passive quarantine and active TCP health checks;
- raw TCP proxying with downstream-capacity-aware backpressure and safe connect-time failover; each raw read is bounded by the destination send queue's available capacity (use a positive `maxSendBufferSize` for buffered forwarding). Failed forwarding terminates both endpoints rather than continuing a truncated byte stream. `RawStreamRelay::attach($source, $destination)` can be used by other raw TCP relays; it installs forwarding and flow-control callbacks but leaves connection ownership and close handling to the caller;
- streaming HTTP/1.x reverse proxying with host/path-prefix routing, optional path rewrite, `Forwarded`/`X-Forwarded-*`,
  upstream keep-alive and WebSocket Upgrade tunneling;
- retries only before an upstream connection is established, avoiding unsafe replay after bytes may have been consumed.

Gateway acceptance tests cover dead-first upstream failover, byte-exact L4 payloads, streaming request bodies, chunked
requests, keep-alive and WebSocket tunneling.

## License and provenance

Localzet Server is distributed under GNU AGPL-3.0-or-later.

Documentation: https://server.localzet.com

## Attribution

Copyright © 2016-2026 [Localzet Group](https://www.localzet.com/). All rights reserved. Original authorship and third-party licenses remain applicable. See [AUTHORS](.github/AUTHORS.md).
