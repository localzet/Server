#!/usr/bin/env bash
# Copyright © 2016-2026 Localzet Group. All rights reserved.
# SPDX-License-Identifier: AGPL-3.0-or-later
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$ROOT"
EXTENSION="${1:?Pass the built extension path}"
TEST_DIR="$(mktemp -d "${TMPDIR:-/tmp}/localzet-http2.XXXXXX")"
SERVER_PID=''
STREAM_SERVER_PID=''
cleanup() {
    local result=$?
    php -d"extension=$EXTENSION" tests/ext_http2/live_server.php stop >/dev/null 2>&1 || true
    if [[ -n "$SERVER_PID" ]] && kill -0 "$SERVER_PID" >/dev/null 2>&1; then
        kill "$SERVER_PID" >/dev/null 2>&1 || true
        wait "$SERVER_PID" >/dev/null 2>&1 || true
    fi
    if [[ -n "$STREAM_SERVER_PID" ]] && kill -0 "$STREAM_SERVER_PID" >/dev/null 2>&1; then
        kill "$STREAM_SERVER_PID" >/dev/null 2>&1 || true
        wait "$STREAM_SERVER_PID" >/dev/null 2>&1 || true
    fi
    if [[ "$result" -ne 0 ]]; then
        [[ ! -f "$TEST_DIR/server-output.log" ]] || cat "$TEST_DIR/server-output.log" >&2
        [[ ! -f "$TEST_DIR/server.log" ]] || cat "$TEST_DIR/server.log" >&2
        for log in "$TEST_DIR"/*-client.log; do
            [[ ! -f "$log" ]] || cat "$log" >&2
        done
    fi
    rm -rf "$TEST_DIR"
    return "$result"
}
trap cleanup EXIT

PORT="$(php -r '$s=stream_socket_server("tcp://127.0.0.1:0",$e,$m); if(!$s) exit(1); echo substr(strrchr(stream_socket_get_name($s,false),":"),1); fclose($s);')"
export LOCALZET_TEST_HTTP2_PORT="$PORT"
export LOCALZET_TEST_HTTP2_PID_FILE="$TEST_DIR/server.pid"
export LOCALZET_TEST_HTTP2_STATUS_FILE="$TEST_DIR/server.status"
export LOCALZET_TEST_HTTP2_LOG_FILE="$TEST_DIR/server.log"
php -r '
$key = openssl_pkey_new(["private_key_type" => OPENSSL_KEYTYPE_RSA, "private_key_bits" => 2048]);
$request = openssl_csr_new(["commonName" => "localhost"], $key);
$certificate = openssl_csr_sign($request, null, $key, 1);
if (!$key || !$request || !$certificate
    || !openssl_x509_export_to_file($certificate, $argv[1])
    || !openssl_pkey_export_to_file($key, $argv[2])) {
    fwrite(STDERR, "Unable to create the temporary TLS certificate.\n");
    exit(1);
}
' "$TEST_DIR/server.pem" "$TEST_DIR/server.key"
export LOCALZET_SSL_CERT="$TEST_DIR/server.pem"
export LOCALZET_SSL_CERT_KEY="$TEST_DIR/server.key"
php -d"extension=$EXTENSION" tests/ext_http2/live_server.php start >"$TEST_DIR/server-output.log" 2>&1 &
SERVER_PID=$!
READY=0
for _ in $(seq 1 100); do
    if [[ -s "$LOCALZET_TEST_HTTP2_STATUS_FILE" ]] \
        && php -r '$s=@stream_socket_client("tls://127.0.0.1:".(int)$argv[1],$e,$m,0.2,STREAM_CLIENT_CONNECT,stream_context_create(["ssl"=>["verify_peer"=>false,"verify_peer_name"=>false,"alpn_protocols"=>"h2"]])); if($s){$p=stream_get_meta_data($s)["crypto"]["alpn_protocol"]??""; fclose($s); exit($p==="h2"?0:1);} exit(1);' "$PORT"; then
        READY=1
        break
    fi
    if ! kill -0 "$SERVER_PID" >/dev/null 2>&1; then
        cat "$TEST_DIR/server-output.log" >&2
        exit 1
    fi
    sleep 0.05
done
if [[ "$READY" -ne 1 ]]; then
    cat "$TEST_DIR/server-output.log" >&2
    echo 'The unified HTTPS listener did not negotiate HTTP/2.' >&2
    exit 1
fi

nghttp -y -nv "https://127.0.0.1:$PORT/first" "https://127.0.0.1:$PORT/second" >"$TEST_DIR/client.log" 2>&1
FIRST_STREAM="$(awk '/send HEADERS frame/ {stream=$0} /:path: \/first/ {sub(/.*stream_id=/,"",stream); sub(/[^0-9].*/,"",stream); print stream; exit}' "$TEST_DIR/client.log")"
SECOND_STREAM="$(awk '/send HEADERS frame/ {stream=$0} /:path: \/second/ {sub(/.*stream_id=/,"",stream); sub(/[^0-9].*/,"",stream); print stream; exit}' "$TEST_DIR/client.log")"
[[ -n "$FIRST_STREAM" && -n "$SECOND_STREAM" ]]
grep -q "recv (stream_id=$FIRST_STREAM) :status: 201" "$TEST_DIR/client.log"
grep -q "recv (stream_id=$SECOND_STREAM) :status: 202" "$TEST_DIR/client.log"
grep -q 'recv DATA frame' "$TEST_DIR/client.log"
SECOND_RESPONSE_LINE="$(grep -n "recv (stream_id=$SECOND_STREAM) :status: 202" "$TEST_DIR/client.log" | cut -d: -f1)"
FIRST_RESPONSE_LINE="$(grep -n "recv (stream_id=$FIRST_STREAM) :status: 201" "$TEST_DIR/client.log" | cut -d: -f1)"
if (( SECOND_RESPONSE_LINE >= FIRST_RESPONSE_LINE )); then
    echo 'HTTP/2 responses were not delivered out of request order.' >&2
    exit 1
fi
for path in close end; do
    nghttp -y -nv -n "https://127.0.0.1:$PORT/$path" >"$TEST_DIR/$path-client.log" 2>&1
    php -r '$log = file_get_contents($argv[1]); preg_match_all("/recv DATA frame <length=(\\d+),.*stream_id=\\d+>/", $log, $matches); if (array_sum(array_map("intval", $matches[1])) !== 512 * 1024) { fwrite(STDERR, "Truncated HTTP/2 body after graceful close/end.\n"); exit(1); }' "$TEST_DIR/$path-client.log"
done
python3 tests/ext_http2/grpc-unary-client.py "$PORT" "$TEST_DIR/server.pem"
nghttp -y -nv -n "https://127.0.0.1:$PORT/shutdown" "https://127.0.0.1:$PORT/hold" >"$TEST_DIR/shutdown-client.log" 2>&1
if [[ "$(grep -c 'recv GOAWAY frame' "$TEST_DIR/shutdown-client.log")" -lt 2 ]]; then
    echo 'HTTP/2 graceful stop did not deliver both GOAWAY stages while an accepted stream was active.' >&2
    exit 1
fi

export LOCALZET_TEST_HTTP2_STREAMING=1
PORT="$(php -r '$s=stream_socket_server("tcp://127.0.0.1:0",$e,$m); if(!$s) exit(1); echo substr(strrchr(stream_socket_get_name($s,false),":"),1); fclose($s);')"
export LOCALZET_TEST_HTTP2_PORT="$PORT"
rm -f "$LOCALZET_TEST_HTTP2_STATUS_FILE" "$LOCALZET_TEST_HTTP2_PID_FILE"
php -d"extension=$EXTENSION" tests/ext_http2/live_server.php start >"$TEST_DIR/stream-server-output.log" 2>&1 &
STREAM_SERVER_PID=$!
READY=0
for _ in $(seq 1 100); do
    if [[ -s "$LOCALZET_TEST_HTTP2_STATUS_FILE" ]] \
        && php -r '$s=@stream_socket_client("tls://127.0.0.1:".(int)$argv[1],$e,$m,0.2,STREAM_CLIENT_CONNECT,stream_context_create(["ssl"=>["verify_peer"=>false,"verify_peer_name"=>false,"alpn_protocols"=>"h2"]])); if($s){$p=stream_get_meta_data($s)["crypto"]["alpn_protocol"]??""; fclose($s); exit($p==="h2"?0:1);} exit(1);' "$PORT"; then
        READY=1
        break
    fi
    if ! kill -0 "$STREAM_SERVER_PID" >/dev/null 2>&1; then
        cat "$TEST_DIR/stream-server-output.log" >&2
        exit 1
    fi
    sleep 0.05
done
if [[ "$READY" -ne 1 ]]; then
    cat "$TEST_DIR/stream-server-output.log" >&2
    echo 'The HTTP/2 streaming listener did not become ready.' >&2
    exit 1
fi
dd if=/dev/zero of="$TEST_DIR/stream-input" bs=1024 count=512 status=none
sha256sum "$TEST_DIR/stream-input" | cut -d' ' -f1 | tr -d '\n' >"$TEST_DIR/stream-expected"
nghttp -y -d "$TEST_DIR/stream-input" "https://127.0.0.1:$PORT/stream" >"$TEST_DIR/stream-response"
cmp "$TEST_DIR/stream-expected" "$TEST_DIR/stream-response"
python3 tests/ext_http2/grpc-streaming-client.py "$PORT" "$TEST_DIR/server.pem"
php tests/ext_http2/live_server.php stop >/dev/null 2>&1 || true
echo 'HTTP2_TLS_SERVER_MULTIPLEXING=ok'
echo 'HTTP2_TLS_DEFERRED_CLOSE_END=ok'
echo 'HTTP2_TLS_GRACEFUL_GOAWAY=ok'
echo 'HTTP2_TLS_STREAMING_ADAPTER=ok'
