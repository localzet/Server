# Localzet Server HTTP/3 native extension

Copyright © 2016-2026 Localzet Group. All rights reserved.

This optional PHP extension adds HTTP/3 over QUIC to the same `https://` listener that serves HTTP/1.1 and HTTP/2. It does not expose a separate application listener scheme. ngtcp2 handles QUIC, nghttp3 handles HTTP/3 and QPACK, and GnuTLS provides TLS 1.3. The extension requires PHP 8.1 or later.

When `localzet_http3` is loaded and the listener's TLS policy is supported, `Server` binds TCP and UDP sockets to the same address and port. HTTPS clients negotiate HTTP/2 or HTTP/1.1 over TLS; HTTP/3 uses QUIC on the UDP socket. The server advertises `Alt-Svc` on HTTPS responses so capable clients can discover HTTP/3 and fall back to TCP-based HTTP when UDP is unavailable. The first request may use HTTP/2 or HTTP/1.1 while a client learns the alternative service.

```php
$server = new localzet\Server('https://0.0.0.0:443', [
    'ssl' => [
        'local_cert' => '/etc/ssl/local/fullchain.pem',
        'local_pk' => '/etc/ssl/local/private.key',
    ],
]);
$server->count = 4;
```

One worker owns QUIC connection state and reads HTTP/3 datagrams; the remaining workers continue to accept HTTPS/TCP connections. Specific and wildcard IP binds are supported. Automatic HTTP/3 requires a compatible TLS policy. The endpoint loads one server certificate/key and does not implement client-certificate authentication, custom trust stores, fingerprint checks, or arbitrary OpenSSL policy options. Incompatible options (including `ssl.verify_peer=true` and `ssl.SNI_server_certs`) disable the QUIC listener and automatic `Alt-Svc`; TCP HTTPS remains available.

## Build

Install PHP development headers, `phpize`, a C compiler, pkg-config, and development packages for ngtcp2 1.11.0 or later, ngtcp2's GnuTLS crypto backend 1.11.0 or later, nghttp3 1.8.0 or later, and GnuTLS 3.8.0 or later. The verified build used Debian trixie with ngtcp2 1.11, nghttp3 1.8, GnuTLS 3.8.9, and PHP 8.5.

From this directory, build and install the opt-in module:

```sh
phpize
./configure --enable-localzet-http3
make
make install
```

Enable `localzet_http3` in the target PHP configuration. The extension is not required for HTTP/1.x, HTTP/2, or plaintext HTTP and is not built by Composer. On `http://` listeners, HTTP/1.1 remains the default; with `localzet_http2` loaded, clients can also use cleartext HTTP/2 prior knowledge (h2c). HTTP/3 always uses TLS 1.3 over QUIC and is available only through `https://`.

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

For streamed request bodies, `max_body_bytes` limits the cumulative bytes received for that request, even as the application consumes chunks. The receive queue remains separately bounded by `max_buffer_bytes` and transport flow control. Streamed response bodies have the same cumulative per-response limit.

The QUIC library enforces packet anti-amplification before address validation. If ngtcp2 requests address validation, the endpoint sends a stateless Retry with a token bound to the peer address and valid for 10 minutes. A fresh random endpoint secret signs these tokens and is cleared when the endpoint is destroyed. Incoming packets are associated with a connection by destination Connection ID and peer address. Half-open and total connection counts cap endpoint state. HTTP/3 QPACK dynamic table capacity and blocked streams are set to zero. Invalid or oversized protocol input is rejected without letting a parse error escape as a PHP exception from the native callback.

## Supported scope and limits

- Graceful process shutdown stops new QUIC connections, sends HTTP/3 GOAWAY, and keeps the UDP socket active for accepted streams. Transport acknowledgments do not imply that the application has consumed the response; connections remain active until peer closure or the bounded shutdown deadline (`Server::$stopTimeout`). Rebuild the extension to enable this behavior.
- One worker handles HTTP/3 on each `https://` listener because QUIC connection state belongs to one process. Other configured workers continue handling TCP-based HTTP on that listener.
- TLS is restricted to TLS 1.3 with ALPN `h3`; session resumption and 0-RTT are not supported.
- The direct native endpoint API buffers complete request bodies and response strings. The Server adapter also supports bounded HTTP request/response body streaming through `onHttpStreamRequest`; see the root protocol guide.
- By default, unknown peer paths are dropped. Explicit same-IP rebinding or same-family migration is available as an opt-in; see the migration section below.
- HTTP/3 does not provide 0-RTT, gRPC, WebTransport, or WebSocket-over-HTTP/3. HTTPS responses advertise `Alt-Svc` automatically when this extension is active, provided the listener has a compatible TLS policy.
- Application callbacks receive `Http3Request`/`Http3Connection` for HTTP/3 and the existing HTTP/1.1 or HTTP/2 request types for TCP connections. The listener and port are shared, but response objects remain specific to the negotiated HTTP version.

## Verification

The native build and local curl HTTP/3 POST round trip were verified in Debian trixie using TLS 1.3 and ALPN `h3`. `tests/ext_http3/build-and-test.sh` builds both native HTTP extensions and verifies HTTP/1.1, HTTP/2, and HTTP/3 through one HTTPS listener, h2c and HTTP/1.1 through one plaintext listener, shared TCP/UDP port binding, multi-worker TCP handling with a single QUIC worker, TLS configuration, concurrent progress while a client slowly reads a 1 MiB response, a burst of 640 HTTP/3 requests in batches of 64 with up to 16 concurrent transfers, packet loss/reordering/corruption recovery, Retry-token validation, CID routing, Initial packet limits, malformed packets, idle cleanup, and anti-amplification limits. `tests/ext_http3/fuzz-nghttp3.sh` builds nghttp3 v1.12.0 from the pinned upstream commit `8e3523d04bec12cc1fbfd6018d2dc0ef4210148d` with AFL++ instrumentation, AddressSanitizer, and UndefinedBehaviorSanitizer, then mutates HTTP/3 frame and static-QPACK inputs with the zero-capacity dynamic table used by this server. It requires `afl++`, Git, Autotools, libtool, `libclang-rt-dev`, `pkg-config`, and a C toolchain; set `HTTP3_FUZZ_SECONDS` to change the default 120-second run. This parser-level harness does not fuzz encrypted QUIC packets, TLS handshakes, callback glue in the PHP extension, or the full connection lifecycle. CI runs a 60-second coverage-guided parser smoke and preserves fuzz artifacts on failure. `tests/ext_http3/build-abi.sh` builds the extension and runs lifecycle/malformed-input smoke checks without requiring an HTTP/3-capable curl. The native extension and integration scenarios are also built and executed with UndefinedBehaviorSanitizer. These checks provide interoperability, flow-control regression, selected packet mutation, parser fuzzing, and short parallel-burst evidence; they do not by themselves establish production readiness or broad cross-platform behavior.

## Experimental raw QUIC endpoint

The same optional extension now exposes `Localzet\Server\Native\QuicEndpoint` with an explicit non-HTTP/3 `alpn` option. It reuses the QUIC/TLS transport but never creates an nghttp3 connection. `pollEvents()` emits `stream` only after a bounded client-initiated stream reaches FIN (`connection_id`, `stream_id`, `bidirectional`, `data`, `remote_address`). `submitStream($connectionId, $streamId, $data)` sends one bounded response and FIN on a completed client bidirectional stream. Client unidirectional streams are receive-only. `openStream($connectionId, $bidirectional = true)` opens a server-initiated stream and returns its ID, or null when the peer's stream credit is exhausted. `submitStream` also sends one buffered block and FIN on locally opened streams. A server-initiated bidirectional stream can receive a separate buffered reply. Send buffers are retained until stream closure; receiving FIN does not release the outgoing buffer. `beginDrain()` rejects new connections, not new streams on existing connections. This is a buffered experimental native API, not a generic streaming API, not a `quic://` listener, and not an implementation of the multiplexed PHP contracts yet. Existing certificate and resource limit options apply. The test image uses independent aioquic for interoperability.

Set `streaming_receive` to integer `1` for incremental receive. Events are `stream_data` with `offset`, `fin`, and `data` (including an empty FIN). `max_body_bytes` becomes the initial stream receive window, not a lifetime receive limit; the connection receive window is `max_buffer_bytes`. `pollEvents()` transfers ownership of queued bytes to the application and replenishes transport credit. Applications must consume the returned batches without unbounded buffering. This mode permits one-shot buffered writes before inbound FIN; incremental writes are described below. The endpoint still uses finite lifetime stream limits and an aggregate queued-event budget.

`writeStream(connectionId, streamId, data)` incrementally accepts a prefix, up to `max_body_bytes` and available connection/global output budget. At most one immutable unacknowledged block per stream is retained; `0` means backpressure. A `stream_writable` event is emitted after that block is fully acknowledged. Budget exhaustion caused by other streams may require retry on other progress events; this is not yet a full writable subscription API. `finishStream` requests FIN after previously accepted bytes. The one-shot `submitStream` API cannot be mixed with incremental writes on the same stream. A transport ACK does not mean the peer application consumed the data.

`resetStream(connectionId, streamId, applicationErrorCode = 0)` cancels the send direction with RESET_STREAM; `stopReceiving(...)` cancels receive with STOP_SENDING. Already delivered or queued receive events are not revoked. Incoming RESET_STREAM produces `stream_reset`; final transport stream closure produces `stream_closed`, both with `error_code` and `error_set`. The ngtcp2 1.11 API does not expose a distinct incoming STOP_SENDING callback; write shutdown is detected through stream write results or closure. A canceled send buffer remains valid until ACK or final stream closure.

For an application-level read buffer, set `manual_receive_credit` to integer `1` together with `streaming_receive=1`. `pollEvents()` then transfers data without replenishing receive credit. Call `consumeStream(connectionId, streamId, bytes)` only after consuming/discarding that many delivered bytes. Partial consumption is allowed; excess or repeated consumption is rejected. Unconsumed delivered bytes stay charged to the endpoint budget, and the ledger survives stream closure until consumed or the connection closes. After connection closure the ledger is discarded and further consume calls fail. Automatic credit remains the default.

## PHP multiplexed transport API

`localzet\Server\Transport\Quic\QuicServerEngine` implements `PacketEngineInterface` and enables manual receive credit. Its `onConnection` callback receives a `QuicConnection` implementing `MultiplexedConnectionInterface`; `onStream` receives a `QuicStream` implementing `MultiplexedStreamInterface`. `read(n)` returns bytes, an empty string on would-block, or null on EOF; reset errors are exceptions after buffered data is read. `write()` accepts a prefix, `getWritableBytes()` queries the local native budget. Drive `dispatchEvents()` on receive/timeout and wire `onProgress` to `DatagramTransportRuntime::flushOutput()` and `refreshTimeout()` for asynchronous application operations. These are server-side objects for a caller-owned socket, not yet integrated with the `Server` listener facade. Native send buffers remain single-block, and stream limits remain finite lifetime limits.

## Server listener

`new localzet\Server('quic://127.0.0.1:4433', ['ssl' => ['local_cert' => $cert, 'local_pk' => $key], 'quic' => ['alpn' => 'my-protocol/1']])` binds a UDP socket and initializes the raw QUIC engine in the worker. Use `onQuicConnection`, `onQuicStream`, `onQuicClose`, `onQuicError` and `getQuicConnections()`. QUIC is not a byte-stream codec; the legacy `$server->connections` and `onMessage` remain unchanged. The listener currently requires one worker, a concrete numeric IP (no wildcard), and no SO_REUSEPORT; `maxRequests` is not applicable. During graceful stop new connections are rejected while existing connections may complete until the normal supervisor deadline. A reload does not transfer active QUIC state. The SSL policy allowlist is shared with HTTP/3; unsupported policies fail closed. No client-side `quic://` support is implied.

### Experimental outgoing raw QUIC

Create `QuicEndpoint(['client' => 1, 'alpn' => 'my-protocol/1', 'ca_file' => '/path/to/ca.pem'])` for client mode. Omitting `ca_file` loads system trust anchors. `connect($remoteAddress, $localAddress, $serverName)` returns an attempt ID and queues an Initial; send packets from `drainOutput()`, pass received datagrams to `receive()`, and drive timers with `nextTimeout()/handleTimeout()`. Streams become available only after a `connected` event; a preceding `closed` event indicates handshake failure. Socket addresses are numeric with ports, while the TLS identity is a separate ASCII DNS name (IDNA A-label). TLS 1.3 certificate-chain and hostname verification are mandatory, with SNI and ALPN. Client certificates, IP SAN identity, 0-RTT, migration and versions other than QUIC v1 are not supported yet. The caller owns the socket and event loop when using the native API directly.

The `tests/ext_http3/native-client-integration.sh` integration test uses an independent aioquic server with Retry, checking echo and rejection of an incorrect hostname, untrusted CA and incompatible ALPN.

### Asynchronous PHP client

`localzet\Server\Transport\Quic\QuicClient` owns the UDP socket, outgoing queue and watchers, sharing `QuicEngine` with the server. Construct it with a numeric socket address (IPv4 or bracketed IPv6), a separate TLS DNS identity, native options (including `alpn` and optional `ca_file`), an `EventInterface` loop and optional handshake timeout in seconds (default 10). Resolve DNS outside the facade. Set `onConnect(QuicConnection)`, `onStream(QuicStream)`, `onClose(?QuicConnection, string $reason)` and optionally `onError(Throwable)`, then call `connect()` and run the loop. Startup errors throw synchronously; connect does not wait for handshake. The close callback runs once after cleanup, with a null connection if the handshake never completed. Runtime/callback errors go to onError or the loop. `close($applicationErrorCode = 0)` sends CONNECTION_CLOSE best effort and releases watchers, timers and socket. One facade represents one attempt; create another for reconnection. `bytesRead/bytesWritten` count UDP payload bytes. DNS resolution, migration and HTTP/3 client functionality are not implemented by this facade.

### Raw QUIC DATAGRAM (RFC 9221)

Set `max_datagram_frame_size` on either native raw `QuicEndpoint` role to opt in (default 0, maximum 1452). `getMaxDatagramSize($connectionId)` returns a conservative outgoing payload limit (1100 bytes by default, up to 1388 with an explicit larger limit), or 0 without negotiated support. `sendDatagram($connectionId, $data)` submits one whole message; true means ngtcp2 encoded it into an outgoing packet, not that the peer received it. False indicates unsupported or temporarily unavailable transmission; the application payload is neither queued nor retransmitted. Oversized payloads with negotiated support throw ValueError. Incoming messages, including empty ones, produce a `datagram` event with `connection_id`, `remote_address` and `data`. There is no stream ID or stream receive credit; messages may be lost or reordered. A 1 MiB endpoint-wide event budget (including overhead and subject to the global native budget) drops excess messages without closing the connection. 0-RTT data is ignored. This is raw QUIC only, not HTTP/3 DATAGRAM or WebTransport. 

For the PHP facade, set `max_datagram_frame_size` in the `QuicClient` options or the `quic` context of `Server('quic://...')`. After handshake use `QuicConnection::getMaxDatagramSize()` and `sendDatagram($data)`. Incoming messages are dispatched to `QuicConnection::$onDatagram`, `QuicClient::$onDatagram` or `Server::$onQuicDatagram` (connection, string payload). Messages without a callback are discarded. Sending on a closed connection is prohibited. Older native extensions remain compatible with DATAGRAM disabled; opting in requires a compatible extension.

#### Tracked DATAGRAM feedback

Use `QuicConnection::sendTrackedDatagram($data, $id)` (native: `QuicEndpoint::sendTrackedDatagram($connectionId, $data, $id)`) with a positive local ID strictly increasing relative to the last accepted tracked message on that connection. A false result allows retrying the same ID until a later ID is accepted. IDs are not transmitted on the wire. Ordinary sendDatagram remains untracked. Native events `datagram_acknowledged` and `datagram_lost` contain connection_id and datagram_id; PHP callbacks `QuicConnection::$onDatagramStatus`, `QuicClient::$onDatagramStatus`, `Server::$onQuicDatagramStatus` receive the connection, ID and bool (true=ACK, false=declared lost). ACK confirms a packet, not peer application processing. Loss can be spurious and followed by a late ACK. No payload is retransmitted or retained by this API. Notifications are best effort, sharing the bounded DATAGRAM event budget, and may be dropped under load or during closure. Applications must bound pending IDs and implement their own deadlines. A compatible native extension is required for tracked sends.

#### UDP payload size and PMTUD

Raw QUIC options: `max_tx_udp_payload_size` (1200–1452, default 1452), `pmtud` (0/1, default 1), and `max_datagram_payload_size` (1–1388, default 1100). The encoder ceiling is additionally bounded by the output budget. A 1200 ceiling disables PMTUD. `QuicConnection::getPathMaxUdpPayloadSize()` (native method takes connectionId) exposes the current path UDP payload estimate, constrained by local policy and peer parameters; 0 for pending/closed connections or older extensions. `getMaxDatagramSize()` additionally accounts for the peer DATAGRAM frame limit, application ceiling and 64 bytes reserved for QUIC overhead. Larger messages require the corresponding current path estimate. HTTP/3 settings are unchanged. 

#### Linux UDP socket policy

Set `pmtu_socket=1` in QuicClient options or the Server quic context to enable IP_PMTUDISC_PROBE / IPV6_PMTUDISC_PROBE. Default 0 preserves compatibility; opting in requires Linux and a compatible native extension. Standalone runtimes can call the static `QuicEndpoint::configurePmtuSocket($socket)` and `sendUdpPacket($socket, $address, $data)` methods. PROBE prevents local IP fragmentation while allowing ngtcp2 to control probe sizes independently of the kernel PMTU cache. The sender returns byte count, null on would-block/EINTR, false on EMSGSIZE. Runtime discards the oversized packet without counting it as sent and leaves loss detection to ngtcp2. QuicClient::$droppedOutputPackets counts these drops. Other errors retain normal handling. The caller retains socket ownership. ICMP error-queue processing, dynamic PMTU reduction after path changes, and migration are not implemented; fragmentation elsewhere along the path is not ruled out.

#### Linux UDP error queue / ICMP

Standalone packet runtimes may call `QuicEndpoint::configureUdpErrorQueue($socket, true)` and `pollUdpErrors($socket, $maxEvents = 32)` (1–64 records per call). Enabling IP_RECVERR/IPV6_RECVERR explicitly changes UDP error semantics; disable with false. Native polling uses MSG_ERRQUEUE|MSG_DONTWAIT, does not consume normal incoming datagrams, expose quoted payload or take socket ownership. Records contain original destination address (or null), errno, origin, type, code, packet_too_big and mtu (IP MTU, not UDP payload, null if absent). PTB classification requires EMSGSIZE with matching IPv4/IPv6 ICMP type/code or local origin. These are diagnostic, not QUIC-authenticated signals: never identify connections solely by destination or automatically lower PMTU/close connections. ngtcp2 1.11 exposes no public setter to reduce active path PMTU. QuicClient/Server expose an opt-in udp_error_queue option, disabled by default. CI exercises real local Port Unreachable, not injected PTB.

Set `udp_error_queue=1` in QuicClient options or the Server quic context to enable Linux diagnostics independently of pmtu_socket. `QuicClient::$onUdpError` or `Server::$onQuicUdpError` receives the record array, without a connection object. QuicClient::$udpErrorCount counts delivered records. The monitor polls up to 32 records before readable processing and on a fallback 50 ms timer, cancelled on close. Native receiveUdpPacket and sendUdpPacket(..., true) treat ECONNREFUSED, EHOSTUNREACH, ENETUNREACH, ENETDOWN and EMSGSIZE as nonfatal path errors: receive returns null, send drops the packet (false). QUIC loss detection handles reliable/control data; DATAGRAM is not retransmitted. Other system errors retain normal handling. ICMP does not close connections or modify PMTU; applications should bound their logging. Routed-network PTB and adaptation to decreasing MTU remain unverified.

#### NAT rebinding (raw QUIC server)

Set `allow_rebinding=1` to allow a remote UDP port change while retaining the IP and local address of an established raw QUIC connection. Default off. Only a short-header packet with a known active CID is routed to ngtcp2 from another port; that is not packet authentication. ngtcp2 validates AEAD, PATH_CHALLENGE/PATH_RESPONSE, anti-amplification and fallback. Output uses the path returned by ngtcp2; the public remote_address changes only after successful validation. Native path_validated contains connection_id and new remote_address. PHP `QuicConnection::$onPathValidated` / `Server::$onQuicPathValidated` receive the connection and previous validated address. CID and streams are retained. Local socket changes, native client-initiated migration, multi-worker routing and HTTP/3 rebinding are not yet supported. Standalone engines can use allow_rebinding; requires native ABI with supportsRebinding().

Set `allow_ip_migration=1` together with `allow_rebinding=1` to allow a peer IP change within the same address family and fixed local socket. With IP migration disabled, raw servers advertise disable_active_migration; same-IP NAT port rebinding is still permitted when enabled. ngtcp2 authenticates packets and validates paths with PATH_CHALLENGE/PATH_RESPONSE before the public address is updated. Requires supportsPeerIpMigration() ABI. A test UDP relay switches from 127.0.0.1 to 127.0.0.2 during an active stream and first submits an altered packet with a known CID that must not trigger path_validated. Cross-family, wildcard listener, local socket and worker migration are not supported.

#### Native client local UDP path migration

The raw native client supports opt-in `client_migration=1`. `migrateLocalAddress($connectionId, $localAddress)` starts ngtcp2_conn_initiate_migration to a new concrete local address and port in the same IP family with the same server. True means validation started, false indicates unavailable connection, incomplete handshake, peer migration prohibition, exhausted CID availability or an existing pending migration. Only one candidate is allowed. All drainOutput packets in this mode include local_address; the caller must send on that socket and pass the actual local tuple to receive. Keep the old socket open until local_path_validated (new local_address); local_path_failed leaves the prior path active. No new TLS connection is created. Connection closure cancels pending migration without guaranteeing a separate event. QuicClient also supports this option and owns the sockets itself. Server address changes and cross-family migration are unsupported.


#### Asynchronous QuicClient migration

Enable `client_migration=1` and call `$client->migrate('192.168.1.15', 0)` after establishment (port 0 lets the OS select a port). True means validation started. Callback `onMigration(QuicConnection $connection, string $candidateAddress, bool $success)` reports the result; getLocalAddress() is already updated on success. At most two sockets, one native deadline and bounded FIFO. Retired-path packets are discarded instead of rerouted. PMTU/ICMP options apply per socket; timers and watchers are released on close. Disabled by default. Server address, IP family and TLS identity remain unchanged.

#### Native endpoint routing index

Active locally issued CIDs and internal connection IDs use separate hash tables (expected O(1) lookup instead of a linear list scan). Initial DCIDs use a separate HMAC-SHA256 key over the original UDP tuple and DCID with an endpoint secret, so peer-controlled Initial aliases cannot overwrite locally issued CIDs. Initial aliases never authorize rebinding. Address and migration-policy checks remain; ngtcp2 authenticates packets. Routes are registered on creation/issuance and removed on retirement and teardown, including failed handshakes. Native Http3Endpoint/QuicEndpoint `getRoutingStats()` returns connections, active_cids, initial_aliases without disclosing keys. Timer and drain iteration still traverse connections; no performance measurement or multi-worker routing is claimed.

#### CID-aware worker routing (native groundwork)

Optional native raw server options worker_id (0–65535) and worker_route_key (exactly 32 random bytes, shared generation secret) enable an internal 18-byte CID format: BE16 worker, 8 random bytes, 8 HMAC-SHA256 tag bytes. HMAC domain 0x01 for issued CIDs and 0x02 for Initial DCID worker selection. Initial SCID, NEW_CONNECTION_ID and Retry SCID use this format. QuicEndpoint::routePacket($datagram, $key, $workerCount) returns a worker index or null. Unknown short headers and long headers other than new tokenless v1 Initial are dropped; issued CIDs are verified independently of UDP tuple. Initial selection is stable by DCID, not address. A valid tag does not authenticate a QUIC packet: ngtcp2 still validates AEAD and state. Native endpoints reject a valid CID tagged for another worker. Keep the key secret, use random_bytes(32), a distinct key per generation and fixed worker IDs. This is an internal format, not RFC 9368; the worker ID is visible and the 64-bit tag is not connection authentication. Do not change key or worker count while connections are active without orchestration. This is native groundwork only: no interprocess delivery, socket broker, reuseport eBPF, failover or Server worker integration; tests use four separate endpoints in one process.

#### UDP socket broker and Unix IPC

QuicSocketBroker owns readable watchers on a concrete UDP listener, classifies packets with routePacket and forwards them to the selected worker via private AF_UNIX/SOCK_DGRAM pairs. QuicWorkerRuntime uses a separate QuicServerEngine with worker_id and shared worker_route_key, without accessing the public UDP descriptor. Broker sends replies from the same listener. QuicIpcChannel encodes a versioned frame (23-byte header, binary IPv4/IPv6, port and length, up to 65535 bytes of UDP payload) and validates lengths and format. At most 32 incoming packets per callback; no additional unbounded queues, IPC/UDP pressure causes drops with counters. Channels are trusted, unnamed, and the supervisor must close unrelated inherited descriptors after fork. close removes watchers/timers without closing borrowed descriptors. Standalone runtime only, not yet integrated with Server::runAll, rolling reload, crash recovery, broker PMTU/ICMP policy or wildcard/pktinfo. Integration tests exercise two separate processes, 24 independent aioquic clients and peer IP migration on an active stream.

QuicSupervisorSlots prepares a fresh IPC pair before every fork, parent commit closes the worker end, takeChild closes inherited broker ends. retire removes the channel and its queue before restart. Manual broker readableSockets()/dispatchReadable() enable a single stream_select in the supervisor waitpid loop; event-loop start() mode remains available, but mutable slots require manual mode. Key and slot count are fixed. Existing QUIC connections of a dead worker cannot be recovered. Server supervisor wiring is a separate step.

#### Multi-worker raw QUIC in Server

Set quic worker_broker=1 and $server->count to 2..64. Requires Unix supervisor, pcntl, posix and native routePacket. Master owns the UDP listener and polls broker descriptors via stream_select alongside waitpid; each worker receives only its IPC descriptor, so getMainSocket() returns null in broker workers. getQuicBoundAddress() returns the actual listener address including OS-assigned port. Existing onQuic* callbacks execute in workers; connection/buffer limits apply per worker. Slots are replaced after reap without transferring old QUIC state. pauseAccept/resumeAccept control the IPC reader; graceful stop retains the reader for drain. Master hot upgrade supports unchanged broker topology; rolling replacement does not migrate connections of the replaced worker. pmtu_socket and udp_error_queue are supported on the master-owned broker socket on Linux and validated before bind; native PMTUD remains available. No SO_REUSEPORT, wildcard or HTTP/3 broker support. Single-worker behavior is unchanged.

With worker_broker=1 and udp_error_queue=1, `Server::$onQuicBrokerUdpError` receives diagnostic records in master, not workers. `onQuicUdpError` remains the single-worker callback. Avoid long-running master callbacks. `getQuicBrokerStats()` returns forwarded, sent, dropped, malformed, udp_errors, packet_too_big in master and null in workers. Master status snapshots include quic_broker at snapshot time, not per packet. MSG_ERRQUEUE polling is bounded to 32 records per invocation on readability and a 50 ms fallback. Errors are not attributed to workers or connections and do not automatically modify PMTU. Closing a forked broker copy does not disable IP_RECVERR on the shared socket. Tests exercise IPv4/IPv6 Port Unreachable and normal output afterwards; routed PTB and PMTU reduction are unverified.

#### QUIC broker graceful rolling reload

Before signaling a replacement, master excludes its slot from new tokenless Initial admission. Native routePacket accepts an optional binary acceptingWorkers mask (exactly workerCount bytes, each 0 or 1). Issued server CID ownership is unaffected; new Initial chooses the first eligible slot cyclically from the keyed hash position. When no slot is available, new Initial is dropped. Reap destroys the old IPC queue and replacement reopens admission. Shutdown closes admission for all slots. A draining worker retains its IPC reader and services established connections until completion or stopTimeout. Half-open handshakes may be canceled, tokenless Initial affinity may change when the mask changes, and active state is not transferred between PIDs. Retry with an issued CID retains its owner even if draining; reconnect may be needed. This is bounded graceful reload, not a zero-downtime guarantee for arbitrarily long connections. Master hot upgrade supports unchanged broker topology. Integration holds a stream on the retiring PID, opens fresh TLS connections on the second worker and finishes the stream before replacement.

#### QUIC broker hot upgrade

On Unix with the existing HotUpgradeBroker capability (PHP 8.4+, ext-sockets, SCM_RIGHTS and close-on-exec), upgrade / SIGHUP transfers the public UDP descriptor, master IPC ends, fixed worker IDs and existing 32-byte routing key over the private authenticated control channel. The key is never included in status or logs. Native markBrokerSocketCloseOnExec validates datagram descriptors and sets FD_CLOEXEC; the new master adopts the pool without rebinding, keeps its PID, increments generation and performs the existing graceful rolling reload. All slots must be present, with no pending fork/reload, unchanged worker count, listen address and UDP policy (pmtu_socket/udp_error_queue). Incompatible topology uses the existing restart fallback, which cannot guarantee QUIC stream drainage. Load the native extension through INI so it survives exec, not only CLI -d. QUIC/TLS state stays inside old workers until connection completion or stopTimeout, not serialized or migrated across worker PIDs. Broker counters reset after exec. Kernel UDP/IPC queues remain bounded during the brief re-exec pause; overload may cause drops. Tests use SIGHUP and check generation, unchanged master PID/UDP address, an active stream and new handshakes on the other worker.

#### Native UDP PKTINFO (Linux)

`QuicEndpoint::configureUdpPacketInfo($socket, true)` enables IP_PKTINFO / IPV6_RECVPKTINFO on an already bound datagram socket. `receiveUdpPacketInfo($socket)` returns address (peer), datagram, local_address (actual destination IP and bound port), interface_index. Nonblocking recvmsg returns null for missing/truncated ancillary data, unsupported addresses and transient/path errors; it never guesses a wildcard source. `sendUdpPacketFrom($socket, $address, $data, $localAddress, $interfaceIndex = 0, $toleratePathErrors = false)` uses sendmsg with explicit source IP; source port must match the bound port. Concrete binds cannot override their source IP. Index 0 lets the kernel select an interface; a nonzero index selects the outgoing interface. Returns bytes (including 0 for an empty datagram), null for temporary write pressure, false for EMSGSIZE and optional path errors. Borrowed descriptors are not closed. Supports IPv4, IPv6-only and dual-stack wildcard sockets; kernel IPv4-mapped addresses are normalized to IPv4. IPv6 link-local/scope IDs, mapped binds, multicast and broadcast are unsupported. PMTU/ICMP options can be combined with PKTINFO. Tests cover two IPv4 destination IPs on one wildcard socket, IPv6 loopback, binary/empty payload, source validation, disabled PKTINFO and oversize. Wildcard quic:// is supported through udp_pktinfo in both single- and multi-worker modes.

#### Wildcard raw QUIC listener (single worker)

On Linux set `quic.udp_pktinfo=1` and `$server->count=1` for `quic://0.0.0.0:4433` or `quic://[::]:4433`. Server defaults to ipv6_v6only=true before IPv6 bind; dual-stack is an explicit opt-in. Concrete binds are supported too. Native local_address_metadata=1 preserves local_address in connected events and outgoing packets including Retry/close/DATAGRAM. Initial alias HMAC includes both UDP tuples and DCID. Each QuicConnection::getLocalAddress() returns the actual destination rather than wildcard. DatagramTransportRuntime preserves metadata in the shared FIFO and uses a packet-aware sender with explicit source IP; interface_index=0 leaves outgoing interface selection to the kernel, explicit per-path ifindex routing is not implemented. Known CID packets on the wrong local tuple are dropped without closing the connection. Established server local address migration is unsupported; peer migration remains available. PMTU/ICMP are compatible. Worker broker and dual-stack support are described below; scope IDs and HTTP/3 remain unsupported. Tests exercise independent TLS streams on two IPv4 destinations, IPv6-only loopback when available, every reply source IP, Initial isolation and wrong-destination CID.

#### Multi-worker wildcard QUIC

On Linux `quic.udp_pktinfo=1` works with `worker_broker=1` and count 2..64. The master receives the concrete destination via recvmsg on its public UDP descriptor, forwards it to the worker in IPC v2, and uses sendmsg with the selected source IP for replies. IPC v1 (23 bytes) is unchanged for non-PKTINFO concrete listeners; v2 (42 bytes) adds local address family/port/16-byte IP. Both validate length, family, port and IPv4 padding; v2 requires matching families. Broker and worker reject frames from the wrong mode; master rejects invalid bound ports or wildcard source without sending. The local address survives native QUIC state and the output FIFO; IPC does not carry ifindex, so the kernel selects the outgoing interface. PMTU/ICMP stay in master. Hot upgrade transfers IPC and routing key if udp_pktinfo and other UDP policy are unchanged; v1 is compatible with the previous generation. Changing the mode requires restart fallback; QUIC state is not transferred between PIDs. CI exercises 24 clients on two IPv4 destinations and two PIDs, peer IP migration, reload and master exec with an active stream on the other local IP, worker restart and cleanup; IPv6-only loopback when available. IPv6 scope IDs and explicit outgoing ifindex selection remain unsupported.

#### Dual-stack raw QUIC (Linux)

`quic://[::]:4433` with `quic.udp_pktinfo=1` and `quic.udp_dual_stack=1` serves IPv4 and IPv6 on one UDP descriptor, with one worker or worker_broker=1 and count 2..64. Server sets IPV6_V6ONLY=0; IPv6-only remains the default. Conflicting socket context, IPv4/concrete IPv6 bind or missing udp_pktinfo are rejected before bind. Native supportsUdpDualStack() reports compile-time capability; IPv6 availability is checked at bind. Incoming mapped IPv4 is converted to AF_INET before QUIC path/IPC/Initial routing; outgoing IPv4 is mapped only for sendmsg with IP_PKTINFO. PKTINFO, PMTU probe socket policy and error queues configure both families on dual-stack descriptors; diagnostic mapped peers are normalized as well. The port is shared. Legacy receiveUdpPacket/sendUdpPacket are not dual-stack source-aware APIs; use receiveUdpPacketInfo/sendUdpPacketFrom. Hot upgrade requires unchanged dual-stack mode, otherwise restart fallback. Cross-family migration of a single connection, IPv6 zone IDs, link-local and explicit per-path ifindex remain unsupported. CI exercises alternating IPv4/IPv6, both ICMP families, mixed TLS clients via one/two workers, and an IPv4 stream during reload/hot upgrade with fresh IPv6 handshakes.

#### Native scoped IPv6 paths

Numeric IPv6 link-local scope IDs use `[fe80::1%3]:4433`, 1..INT_MAX. Interface names, empty/zero scope, scope on global/loopback and conflicting peer/local zones are rejected. Native raw server with local_address_metadata=1 preserves scope in sockaddr, output and events; Initial aliases include both zones, and the scoped Retry secret is additionally bound to local tuple and remote scope. Established connections cannot migrate between zones. `receiveUdpPacketInfo($socket, true)` explicitly enables scoped metadata; without the second argument scoped packets are dropped for legacy runtime/IPC compatibility. `sendUdpPacketFrom` selects the interface from scope when interfaceIndex=0 and rejects a conflicting explicit index. Initial isolation/validation tests use synthetic ifindices; a real IPv6 link-local UDP test adds two addresses to lo inside a disposable Docker namespace (NET_ADMIN only for tests). Scoped Server/IPC and fixed-path scoped client are described below. Real cross-interface migration and scoped Retry integration remain unverified.

#### Scoped QUIC listener and IPC v3

On Linux `quic://[::]:4433` with `quic.udp_pktinfo=1` and `quic.udp_ipv6_scope=1` accepts IPv6 link-local paths with one or multiple workers. Legacy behavior is unchanged without opt-in. `QuicAddress` validates and canonicalizes numeric IP, port and scope. `QuicConnection::getRemoteAddress()/getLocalAddress()` preserve %scope, IP getters return bare IP, and `getRemoteScopeId()/getLocalScopeId()` return numeric scope (0 for unscoped). IPC v3 (50 bytes) appends two network-order uint32 values to v2; v1/v2 stay unchanged for ordinary paths. Scoped frames require local metadata and compatible zones; broker and worker reject them in legacy mode. Hot upgrade requires unchanged udp_ipv6_scope policy, otherwise restart fallback. Native sendmsg selects interface from scope. Tests cover malformed frames, real TLS echo on two link-local IPs with one/two workers, and an active scoped stream across master exec. Wildcard binds only (not concrete scoped URIs), numeric zones only, no cross-zone migration or explicit global IPv6/IPv4 ifindex yet.

#### Scoped asynchronous QUIC client (Linux)

`new QuicClient('[fe80::1%3]:4433', 'localhost', ['client_ipv6_scope' => 1, 'alpn' => 'my-protocol/1', 'ca_file' => $ca], $loop)` uses a numeric link-local destination and explicit scope with mandatory TLS DNS hostname/CA verification. Native `connectScopedUdpSocket($socket, $address)` connects a borrowed IPv6-only wildcard UDP descriptor, obtains the actual local tuple via getsockname and checks the same scope. PHP owns the resource and closes it on failure. No DNS lookup or interface-name parsing. Native client_ipv6_scope=1 requires scoped local/remote link-local addresses in the same zone and is incompatible with client_migration. Native UDP recv/send preserves scope; PMTU and ICMP queues remain optional. Tests cover a native PHP client with mandatory TLS verification, two concurrent streams on two link-local destinations via single/multiworker Server, hostname rejection, invalid configuration and connect failure cleanup. Scoped migration, choosing a different local IP within a zone, and cross-family migration remain separate steps.

## Experimental native HTTP/3 client handshake

`new Http3Endpoint(['client' => 1, 'ca_file' => $ca])` selects the outgoing role. Without `ca_file` the system trust store is used. `connect($remoteAddress, $localAddress, $serverName)` starts QUIC v1 with mandatory certificate-chain and DNS-name verification and fixed ALPN `h3`. Drive UDP output, input and timers using the existing endpoint methods. A `connected` event means TLS was verified and the local HTTP/3 control and QPACK streams were initialized. The caller still owns the UDP socket and event loop. Buffered request/response exchange is described below. Server push, migration, client certificates and 0-RTT remain unsupported. `submitResponse()` is server-only. The independent aioquic integration test checks peer receipt of SETTINGS and rejects invalid TLS identity and trust.

### Buffered native HTTP/3 requests

After `connected`, call `submitRequest($connectionId, $method, $authority, $path, $headers, $body): ?int`. The authority must match the verified TLS DNS name (an optional origin port is allowed); CONNECT and caller-supplied Host are not supported. Regular headers are strings or lists of strings, Content-Length must match the body, and connection-specific fields are rejected. The return value is the request stream ID, or null when the peer has no stream credit. The local lifetime limit is `max_streams` requests per connection. Multiple requests may be outstanding. `response` events contain connection_id, stream_id, final status, headers, trailers, body and remote_address; informational 1xx sections are validated and discarded. A stream closed without a complete response emits `request_failed` with error_code and error_set; connection closure fails all outstanding requests. Submission failure after opening a stream closes the connection. Request storage remains charged until stream closure, including when a response arrives early. Bodies are buffered and bounded by default. Optional streaming, cancellation and pooling are described below; no automatic retries.


### Asynchronous PHP client

```php
use localzet\Server\Events\Select;
use localzet\Server\Protocols\Http3Client;
use localzet\Server\Protocols\Http3ClientResponse;

$loop = new Select();
$client = new Http3Client('127.0.0.1:4433', 'example.com', [], $loop);
$client->onConnect = static function (Http3Client $client): void {
    $streamId = $client->request('GET', 'example.com', '/', [], '',
        static function (?Http3ClientResponse $response, ?Throwable $error) use ($client): void {
            if ($error !== null) {
                throw $error;
            }
            echo $response->body;
            $client->close();
        });
    if ($streamId === null) {
        $client->close();
    }
};
$client->onClose = static function () use ($loop): void {
    $loop->stop();
};
$client->connect();
$loop->run();
```

The client owns its connected UDP socket(s), uses the common DatagramTransportRuntime and verifies TLS before onConnect. Use numeric addresses and pass the DNS identity separately. Each accepted request registers a completion callback (response or error); null means no peer stream credit and no callback. The request deadline defaults to 30 seconds. A timeout cancels only its request stream with H3_REQUEST_CANCELLED; other requests continue. Call cancelRequest($streamId) to cancel explicitly; true means the completion callback has received an error, false means no active cancellable request. Cancellation does not guarantee that the server has not already processed the request. Handshake timeout defaults to 10 seconds. close() is idempotent and releases watchers, timers and pending requests before onClose. Startup failures are synchronous; onError receives asynchronous runtime/callback failures or they propagate to the loop. No built-in DNS resolver or automatic retry; the optional pool and migration APIs are described below. A synchronous exception from request submission means the caller must handle the error; a transport failure during output can also terminate previously accepted callbacks.

Native callers may use `Http3Endpoint::cancelRequest($connectionId, $streamId): bool`: true means local cancellation was accepted and the caller owns the terminal notification; no response/request_failed follows for that stream. False preserves any already queued terminal event. Retained buffers remain charged until native stream closure. A failure during cancellation closes the connection and throws.

### Experimental native streaming upload

The optional seventh argument `streaming: true` of `submitRequest` selects incremental request DATA; the initial body must be empty. `writeRequestBody($connectionId, $streamId, $data): int` accepts a prefix of at most 64 KiB, subject to max_body_bytes and remaining connection/endpoint buffer budget. Retain the unaccepted suffix. Only one unacknowledged block is held per stream; 0 means backpressure. The `request_writable` event reports ACK of a block (not a guarantee of other available buffer capacity). Retry after processing network input/timers, not in a busy loop. `finishRequestBody($connectionId, $streamId)` queues EOF and is idempotent while the stream exists; if Content-Length was provided, accepted bytes must match it exactly. A response remains buffered unless streamResponse is enabled. An early final response stops further writes; close the connection if an unfinished upload cannot be finished. The asynchronous PHP facade also supports upload streaming as described below; native cancellation and connection closure are unchanged.

### Experimental native streaming download

Set the eighth `submitRequest` argument `streamResponse: true` independently of the upload mode. `response_headers` carries the final status and headers before DATA; `response_data` carries nonempty `data` and the decimal string byte `offset`. The final `response` carries status, headers, trailers, an empty body and decimal string `body_bytes`. Process events in order; a failure or cancellation can leave a partial body, and already queued nonterminal events are not revoked. Incoming DATA is not accumulated in the stream. Native queue memory is bounded by the connection and endpoint budgets; By default DATA receive credit is returned on `pollEvents()` (not when PHP eventually processes the returned array), so drain output after polling and process chunks promptly. A buffered request remains the default. The PHP async facade supports streaming responses as described below. Explicit consumption credit is described below; stream-scoped handling of protocol/resource-limit violations remains separate work.

#### Manual response credit

Set `manual_response_credit => 1` when constructing a native HTTP/3 client endpoint. For requests using `streamResponse: true`, `pollEvents()` delivers DATA without returning its QUIC payload credit. After processing or intentionally discarding delivered DATA, call `consumeResponseBody($connectionId, $streamId, $bytes)`. Partial consumption is allowed; acknowledging undelivered or already consumed bytes fails. Unconsumed bytes remain charged to the connection/endpoint budgets and the ledger survives stream closure, including a terminal response or local cancellation; consume any delivered/queued DATA even if the request has been cancelled, unless closing the entire connection. Connection closure releases the ledger. Headers/framing and buffered response bodies retain their existing credit behavior. Default streaming receive credit remains automatic on poll. This is native API only; applications must drive the event loop and output after consuming bytes.

### Asynchronous streaming API

`Http3Client::request()` keeps its existing buffered defaults. Supply `onData: Closure(int $streamId, string $data, string $offset): void` to stream the response, and optionally `onHeaders: Closure(int $streamId, int $status, array $headers): void`. The facade returns DATA receive credit after the callback returns; consume synchronously, rather than queueing unbounded data in the callback. Terminal `Http3ClientResponse` has an empty `body` and decimal string `bodyBytes` in streaming mode (null for buffered responses). For upload, set `streamUpload: true`, pass an empty initial body, and optionally provide `onWritable: Closure(int $streamId): void`. Start writing after request returns the stream ID, use `writeRequestBody($streamId, $data)` and retain any unaccepted suffix, continue after ACK notifications, then call `finishRequestBody($streamId)`. A writable notification is a hint, not a guarantee of available shared budget. Cancellation suppresses later nonterminal callbacks and returns credit for discarded DATA while the connection remains open. Callback exceptions follow the existing connection-level error policy. This is synchronous consumption inside asynchronous callbacks, not a deferred manual-credit PHP API.

### Peer GOAWAY

A native client emits `goaway` with decimal string `first_rejected_stream_id` and immediately refuses all new requests without opening a stream. The boundary can decrease; duplicate notifications are suppressed. Native callers must cancel outstanding requests with IDs at or above the boundary and continue driving accepted streams. `Http3Client` exposes `onGoaway(Http3Client $client, string $boundary)`, `getGoawayBoundary()` and `isAcceptingRequests()`. The facade cancels affected pending requests with `request_rejected_goaway` after the notification, preserving already queued terminal events. `isConnected()` remains true while the transport drains. Applications may open a replacement connection; no automatic retry or replay is performed. Connection pooling and automatic drain closure remain separate work.

### Bounded connection pool

`Http3ClientPool($remoteAddress, $serverName, $options, $loop, $maxConnections = 2, $maxPendingPerConnection = 16, $handshakeTimeout = 10.0)` owns one endpoint/TLS identity configuration. `acquire(): ?Http3Client` selects the least-loaded accepting client, or starts one handshake on demand and returns null. `onAvailable(Http3ClientPool $pool)` signals a completed handshake; call acquire again. At most one handshake is in flight, and the physical cap includes draining connections. The pending threshold is an admission hint, not a reservation: submit immediately and handle null from request (peer stream credit). The pool owns client lifecycle callbacks; do not overwrite them. `onConnectionClosed` signals removal; no automatic reconnect after failure, queued requests, or replay. `isAcceptingRequests()` now excludes exhausted native lifetime request budgets; idle exhausted/GOAWAY clients are retired. Call acquire on demand, including after request completion. `close()` releases every client and is idempotent. Origin-wide pooling, explicit leases, waiting queues, idle expiry policy beyond native timeout and automatic retries are not implemented.

### Experimental native HTTP/3 path migration

Native server endpoints may opt into same-IP rebinding with `allow_rebinding => 1`, or same-family IP migration with `allow_ip_migration => 1` as well. Default servers advertise disable_active_migration and retain fixed-path routing. A native client with `client_migration => 1` can call `migrateLocalAddress($connectionId, $localAddress): bool` after the verified handshake. Use a second concrete unscoped same-family UDP socket and keep the original until `local_path_validated`; `local_path_failed` means retain the original. Route every output by its `local_address` and drive both paths during validation. TLS, HTTP/3 and active stream state are retained; the server emits `path_validated` after validation, not on initial packet receipt. The native API is also exposed by the opt-in asynchronous client described below. The PHP server listener can opt in as described below. Tests use two native ngtcp2 endpoints on loopback because aioquic 1.2 does not answer pure probing paths; real routed networks, NAT rebinding and independent migration interoperability remain unverified. No scoped, cross-family or server-address migration.

#### Asynchronous client migration

Set `client_migration => 1` in Http3Client options (also passed through Http3ClientPool). Call `migrate($localIp, $port = 0): bool` once connected; false means not started (e.g. handshake confirmation/CID unavailable), true means validation started. `onMigration(Http3Client $client, string $address, bool $success)` reports the result; `getLocalAddress()` returns the validated address until close. Local validation does not imply that the peer has validated its reverse path; the peer may still report the previous address. The shared UDP runtime owns output routing while the client retains both sockets until validation finishes, retires the unused path, and releases both paths on close. Active HTTP streams and deadlines stay unchanged. Local UDP I/O exceptions retain the existing connection-level error policy. No automatic migration on network change, no cross-family/scoped migration, and no automatic migration on the server side. Native blackhole fallback and asynchronous successful migration are tested separately.

#### PHP server listener migration

For a concrete numeric unscoped HTTPS/HTTP/3 listener, set `$server->http3Options = ['allow_rebinding' => 1, 'allow_ip_migration' => 1];` before listen/runAll. Both default to disabled; same-IP rebinding can be enabled alone. Other options, incompatible TLS/transport and wildcard addresses are rejected rather than silently ignored. `$server->onHttp3PathValidated = function (Http3Connection $connection, string $previousAddress): void { ... };` runs after native path validation and after the existing wrapper's remote address has been updated. Public connection ID and context are unchanged; no second onConnect. The sole HTTP/3-owning worker continues handling CID routes, including with count > 1. Wildcard/pktinfo, scoped and cross-family migration remain out of scope. Integration uses two HTTPS workers on loopback and the native client, not independent routed-network migration.
