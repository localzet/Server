# Localzet Server HTTP/3 native extension

Copyright © 2016-2026 Localzet Group. All rights reserved.

This optional PHP extension provides the native QUIC and HTTP/3 endpoint used by Localzet Server's `h3://` listener. ngtcp2 handles QUIC, nghttp3 handles HTTP/3 and QPACK, and GnuTLS provides TLS 1.3. The extension requires PHP 8.1 or later.

## Build

Install PHP development headers, `phpize`, a C compiler, pkg-config, and development packages for ngtcp2 1.11.0 or later, ngtcp2's GnuTLS crypto backend 1.11.0 or later, nghttp3 1.8.0 or later, and GnuTLS 3.8.0 or later. The verified build used Debian trixie with ngtcp2 1.11, nghttp3 1.8, GnuTLS 3.8.9, and PHP 8.5.

From this directory, build and install the opt-in module:

```sh
phpize
./configure --enable-localzet-http3
make
make install
```

Enable `localzet_http3` in the target PHP configuration. The extension is not required for HTTP/1.x or HTTP/2 and is not built by Composer.

## Endpoint API

```php
$endpoint = new Localzet\Server\Native\Http3Endpoint([
    'certificate' => '/path/to/fullchain.pem',
    'private_key' => '/path/to/private-key.pem', // optional; defaults to certificate
    'private_key_password' => '...',              // optional
]);

$endpoint->receive($datagram, $remoteAddress, $localAddress);
$events = $endpoint->pollEvents();
$endpoint->submitResponse($connectionId, $streamId, 200, ['content-type' => 'text/plain'], 'ok');
$outbound = $endpoint->drainOutput();
$timeout = $endpoint->nextTimeout();
$endpoint->handleTimeout();
$endpoint->closeConnection($connectionId);
```

Addresses use `IPv4:port` or `[IPv6]:port`. `receive()` needs both remote and local socket addresses so ngtcp2 can keep the packet path. `drainOutput()` returns the full queued batch as `address` and `datagram` items. Callers should drain before accepting another batch; the configured cap applies to the whole endpoint queue.

`pollEvents()` returns an ordered list. A completed handshake produces `connected`. A completed request produces `request` with `connection_id`, `stream_id`, `method`, `scheme`, `authority`, `path`, `headers`, `trailers`, `body`, and `remote_address`. Header and trailer values are lists of strings. A connection teardown produces `closed` with its identifier, peer address, and reason. `nextTimeout()` returns seconds relative to the current monotonic time or `null` when no session timer is pending.

`submitResponse()` accepts one final status from 200 through 599, an associative header map (string values or lists of strings), and a buffered body string. Responses retain their body storage until nghttp3 reports stream closure. Request bodies are also buffered before a request event is emitted.

## Limits

All limits are finite and can be overridden using positive integer options (except `max_body_bytes`, which may be zero).

| Option | Default | Hard maximum / scope |
| --- | ---: | --- |
| `max_connections` | 1024 | 8192 endpoint connections |
| `max_half_open_connections` | 128 | cannot exceed `max_connections` |
| `max_streams` | 100 | 10,000 client bidirectional stream IDs per connection lifetime |
| `max_header_bytes` | 16 KiB | 1 MiB per request |
| `max_header_count` | 100 | 4096 fields per request |
| `max_body_bytes` | 1 MiB | 64 MiB per request or response |
| `max_buffer_bytes` | 8 MiB | 128 MiB per connection; endpoint also has a 128 MiB aggregate body/header ceiling |
| `idle_timeout_ms` | 30,000 | 24 hours |
| `max_output_bytes` | 1 MiB | 1 MiB aggregate pending endpoint output |

The QUIC library enforces packet anti-amplification before address validation. If ngtcp2 requests address validation, the endpoint sends a stateless Retry with a token bound to the peer address and valid for 10 minutes. A fresh random endpoint secret signs these tokens and is cleared when the endpoint is destroyed. Incoming packets are associated with a connection by destination Connection ID and peer address. Half-open and total connection counts cap endpoint state. HTTP/3 QPACK dynamic table capacity and blocked streams are set to zero. Invalid or oversized protocol input is rejected without letting a parse error escape as a PHP exception from the native callback.

## Supported scope and limits

- The PHP listener requires a single worker (`count = 1`) because connection state belongs to one process.
- TLS is restricted to TLS 1.3 with ALPN `h3`; session resumption and 0-RTT are not supported.
- Request and response bodies are buffered. Streaming bodies are not implemented.
- Client address or port migration is not supported. Datagrams from an unknown peer path are dropped; reconnect from the original path if the peer address changes.
- HTTP/3 does not provide gRPC, WebTransport, WebSocket-over-HTTP/3, or automatic `Alt-Svc` advertisement.
- The listener needs the actual local destination address for each datagram. Wildcard UDP listeners without destination-address packet information cannot safely provide that address and are not supported by this adapter.

## Verification

The native build and a local curl HTTP/3 POST round trip were verified in Debian trixie using TLS 1.3 and ALPN `h3`. The repository's `tests/ext_http3/build-and-test.sh` exercises the build, listener guards, TLS configuration, concurrent progress while a client slowly reads a 1 MiB response, a burst of 640 HTTP/3 requests in batches of 64 with up to 16 concurrent transfers, one dropped, one reordered, and one corrupted client datagram, observable Retry-token recovery, rejection of a token from another endpoint and from a different UDP address, three destination CIDs on one peer tuple followed by a successful response, the 1200-byte Initial minimum, a bounded Retry output-queue flood, 64 deterministic single-bit mutations distributed across a captured Initial packet plus a truncated packet, half-open idle-timeout cleanup, Retry response sizing against the triggering Initial, and the pre-validation 3x anti-amplification bound. `tests/ext_http3/fuzz-nghttp3.sh` builds nghttp3 v1.12.0 from the pinned upstream commit `8e3523d04bec12cc1fbfd6018d2dc0ef4210148d` with AFL++ instrumentation, AddressSanitizer, and UndefinedBehaviorSanitizer, then mutates HTTP/3 frame and static-QPACK inputs with the zero-capacity dynamic table used by this server. It requires `afl++`, Git, Autotools, libtool, `libclang-rt-dev`, `pkg-config`, and a C toolchain; set `HTTP3_FUZZ_SECONDS` to change the default 120-second run. This parser-level harness does not fuzz encrypted QUIC packets, TLS handshakes, callback glue in the PHP extension, or the full connection lifecycle. CI runs a 60-second coverage-guided parser smoke and preserves fuzz artifacts on failure. `tests/ext_http3/build-abi.sh` builds the extension and runs lifecycle/malformed-input smoke checks without requiring an HTTP/3-capable curl. In CI, the native extension and its integration suite are also built with UndefinedBehaviorSanitizer. These checks provide interoperability, flow-control regression, selected packet mutation, HTTP/3 parser fuzzing, and short parallel-burst evidence; they do not by themselves establish production readiness or broad cross-platform behavior.
