# Localzet Server

[Русская документация](README.ru.md)

High-performance event-driven server runtime for PHP with TCP, UDP, HTTP/1.1, WebSocket, timers, long-lived connections
and multi-process workers.

Version 7.3.0 introduced the opt-in `h2://` TLS listener backed by the optional native nghttp2 extension.
See [GitHub Releases](https://github.com/localzet/Server/releases) for published versions. The incremental HTTP parser bounds
memory use, and multipart requests are limited to 1,024 parts. Packages from version 4.x have a different public API;
see the [compatibility guide](https://server.localzet.com/current/compatibility) for the changes and migration notes.

Since version 7.4.0, Localzet Server can serve HTTP/1.1, HTTP/2, and HTTP/3 from one `https://` listener. With the optional
`localzet_http2` and `localzet_http3` native extensions installed, TLS negotiates HTTP/2 or HTTP/1.1 and QUIC serves
HTTP/3 on UDP at the same port; responses advertise HTTP/3 with `Alt-Svc`. `http://` remains available without TLS
for private backends such as Traefik, serving HTTP/1.1 and optionally h2c prior knowledge when `localzet_http2` is
loaded. HTTP/3 is available only through HTTPS/QUIC. The unified listener is available in the published 7.4.0 release,
not the 7.3.0 package. See the [protocol guide](https://server.localzet.com/current/protocols) for setup and boundaries.

The 7.4 line also provides experimental raw QUIC v1 listeners and asynchronous clients with explicit ALPN,
stream I/O, opt-in DATAGRAM, path diagnostics and Linux-specific multi-worker UDP routing. Raw QUIC is separate
from HTTP/3; its capabilities and limitations are documented in [the native extension guide](ext/http3/README.md).
See the [changelog](CHANGELOG.md) for the release scope.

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

For development of this branch:

```bash
composer install
composer check
composer test:integration
composer release:audit
composer analyze
composer benchmark -- --smoke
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

- The declared runtime floor is PHP 8.1. CI exercises PHP 8.1–8.5 on Linux; Windows is documented for single-process
  use, but is not part of this CI matrix. Optional extension/backend combinations require separate validation.
- On Unix, multi-process supervision depends on `pcntl` and `posix`. Hot upgrade requires PHP 8.4+ with `ext-sockets`
  close-on-exec socket flags and descriptor passing support. PHP 8.1–8.3 can run the server without hot upgrade;
  check `php server.php capabilities --json` on the target host before relying on it.
- Keep HTTP header/frame/connection limits and timeouts appropriate to the deployment. Configure trusted proxies
  explicitly before consuming forwarded client-IP headers. For a private Traefik backend, use `http://` without TLS;
  for direct client traffic, configure the HTTPS listener and allow both TCP and UDP on its port for HTTP/3. Use
  graceful `SIGTERM` shutdown in orchestrators.
- For mutual TLS, set `LOCALZET_SSL_VERIFY_PEER=true` and point `LOCALZET_SSL_CAFILE` at the CA that issued client
  certificates. The listener also needs its server certificate and private key; keep the key readable only by the
  service account. Client-certificate validation gates the TLS connection and does not replace application-level
  identity mapping or authorization. The built-in HTTP and WebSocket codecs close a TLS connection when ALPN selects a
  protocol other than `http/1.1`; they never parse another protocol as HTTP/1.x.
- Optional HTTP/2 is negotiated on the unified `https://` listener when the native nghttp2 extension is installed.
  Plain `http://` can also accept h2c prior knowledge. The source branch adds `Server::$onHttpRequest`, a shared
  complete-request callback for HTTP/1.1, HTTP/2 and HTTP/3; it receives an `HttpRequestInterface` and its connection,
  and exposes common request metadata and `respond()`. Existing `onMessage` callbacks remain available when the new callback is unset. Request bodies are
  still buffered, so this API does not provide streaming.
  Build and test with `sh tests/ext_http2/build-and-test.sh`; see [HTTP/2 extension setup](ext/http2/README.md).
- Optional HTTP/3 uses QUIC on the same port as the HTTPS TCP listener and is discovered through `Alt-Svc`. One
  worker owns QUIC connection state while the configured workers continue handling TCP-based HTTP. Server request and
  response bodies remain buffered. The 7.5 development branch adds an experimental asynchronous HTTP/3 client with
  incremental upload/download, cancellation, GOAWAY and a bounded single-origin pool, plus opt-in same-family path
  migration on concrete listener addresses. 0-RTT, gRPC, WebTransport, and WebSocket over HTTP/3 remain unsupported. Build and test
  with `sh tests/ext_http3/build-and-test.sh`; see [HTTP/3 extension setup](ext/http3/README.md).
  HTTP/3 is enabled automatically only when the native endpoint supports the listener's TLS policy. Listeners requiring
  client certificates or unsupported TLS options continue to serve TCP HTTPS without a QUIC socket or automatic `Alt-Svc`.
- The gateway is an HTTP/1.x and raw TCP proxy, not a general-purpose API gateway. Route only to trusted upstreams,
  review forwarded-header policy, and size connection/time limits for expected traffic.
- Pin and test the exact package version used by applications. Do not assume code written for version 4.x works with
  version 7.x; the [compatibility guide](https://server.localzet.com/current/compatibility) describes the differences.

## Development setup

See [contribution guidelines](.github/CONTRIBUTING.md) before submitting changes. Repository settings are provided for
PhpStorm and VS Code; VS Code recommends Intelephense, EditorConfig and Xdebug. Install Composer dev dependencies, then
use the Composer commands listed above or the VS Code task palette. The test suite consists of PHP scripts rather than
PHPUnit test cases.

For security reports, follow the [security policy](.github/SECURITY.md). Do not put vulnerability details in public issues.

## Performance measurement

Run the repeatable parser microbenchmark with `composer benchmark`. It prints JSON including PHP version, OS,
architecture, warm-up, iteration count, elapsed time, throughput and peak memory. For a quick harness check use
`composer benchmark -- --smoke`; smoke numbers are not performance results. Use the same host, PHP build, extensions,
and configuration when comparing revisions. This microbenchmark measures HTTP request parsing only; it does not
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

// Production guardrails are opt-in and can be tuned per endpoint.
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
php server.php status
php server.php status --json
php server.php connections
php server.php connections --json
php server.php reload
php server.php reload -g
php server.php upgrade
php server.php capabilities
php server.php capabilities --json
php server.php restart
php server.php restart -g
php server.php stop
php server.php stop -g
php server.php version
php server.php help
```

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
