<!-- Copyright © 2016-2026 Localzet Group. All rights reserved. -->
<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->

# Native HTTP/2 session binding

This directory contains an optional PHP extension that wraps one nghttp2 server session. The Server adapter uses it to negotiate HTTP/2 on the unified `https://` listener and to accept h2c prior knowledge on `http://`; the extension alone does not open sockets, perform TLS, select ALPN, or run the Server event loop.

## Requirements and build

- PHP development headers for the exact PHP ABI used by the process (PHP 8.1 or later).
- `phpize`, a C compiler, `pkg-config`, and nghttp2 development headers (libnghttp2 1.41 or later).

Build using the normal PHP extension toolchain:

```sh
cd ext/http2
phpize
./configure --enable-localzet-http2
make
php -dextension="$PWD/modules/localzet_http2.so" -r 'var_dump(class_exists(Localzet\\Server\\Native\\Http2Session::class));'
```

Protocol and live TLS server integration tests use a disposable official PHP container, nghttp2, and an HTTP/2 client:

```sh
sh tests/ext_http2/build-and-test.sh
```

The script compiles the extension, verifies fragmented and multiplexed protocol traffic, starts a TLS `https://` Server
listener, negotiates ALPN `h2`, and checks multiplexed responses including delayed out-of-order replies and 512 KiB
responses that call `close()` or `end()`. It removes generated PHP build files on exit.

## PHP API

```php
use Localzet\Server\Native\Http2Session;

$session = new Http2Session([
    'max_header_bytes' => 64 * 1024,
    'max_body_bytes' => 10 * 1024 * 1024,
    'max_streams' => 100,
    'max_buffered_bytes' => 32 * 1024 * 1024,
    'max_output_bytes' => 16 * 1024 * 1024,
    'max_input_bytes' => 64 * 1024,
]);

foreach ($session->receive($tcpBytes) as $request) {
    $session->submitResponse($request['stream_id'], 200, ['content-type' => 'text/plain'], 'ok');
}
$wireBytes = $session->drain(65536);
```

`receive()` accepts one bounded byte chunk and returns only complete requests. Each request includes `stream_id`, `method`, `scheme`, `authority`, `path`, a `headers` map whose values are arrays (so repeated fields are preserved), a separate `trailers` map, and the complete buffered body. `submitResponse()` accepts a final status, validated headers and one buffered response body. `drain($maxBytes)` returns no more than the requested number of encoded bytes and retains any remaining output internally. `isClosed()` indicates a fatal session error; a rejected stream does not by itself close the connection.

`hasPendingResponses()` stays true while a submitted response stream is still open, including when flow control temporarily prevents `drain()` from producing bytes. Continue reading the connection for `WINDOW_UPDATE` and call `drain()` again after input; a zero-length drain does not prove that the response is complete.

Limits must be finite. Defaults are shown above. `max_streams` cannot exceed 10,000, each request/response body is bounded by `max_body_bytes`, and request, response and pending wire buffers share `max_buffered_bytes`; pending wire output also has its own `max_output_bytes` ceiling. Invalid or over-limit streams are reset. A fatal framing or output-limit error closes the native session.

## Server integration boundary

The Server adapter owns TLS and ALPN, per-connection sessions, callback dispatch, and bounded output draining. Use
`https://host:port` to negotiate HTTP/2 through ALPN. A plain `http://host:port` listener accepts h2c prior knowledge
when this extension is loaded; HTTP/1.1 remains available on the same plain listener. The legacy `h2://` scheme remains
supported for compatibility. Each HTTP/2 callback receives an `Http2Request`; call `respond($status, $headers, $body)`
to reply on that request's stream, including when a response is delayed. HTTPS can negotiate HTTP/1.1 as a fallback.

The legacy `receive()`/`submitResponse()` API remains buffered. The Server adapter also uses the native streaming APIs
for bounded request and response bodies, flow-control credit, trailers, resets, and graceful GOAWAY. The gRPC server
is implemented in PHP over this adapter; it supports identity-encoded protobuf payloads and does not provide a gRPC
client, code generation, reflection, health checks, gRPC-Web, or gRPC over HTTP/3. Review deployment limits and run the
live integration script against the same PHP ABI and nghttp2 version used in production. See [gRPC scope](GRPC.md).
