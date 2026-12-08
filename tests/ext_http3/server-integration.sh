#!/usr/bin/env bash
# Copyright © 2016-2026 Localzet Group. All rights reserved.
# SPDX-License-Identifier: AGPL-3.0-or-later
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$ROOT"
EXTENSION="${1:?Pass the built extension path}"
HTTP2_EXTENSION="${2:-}"
PHP_EXTENSIONS=(-d"extension=$EXTENSION")
if [[ -n "$HTTP2_EXTENSION" ]]; then
    PHP_EXTENSIONS=(-d"extension=$HTTP2_EXTENSION" -d"extension=$EXTENSION")
fi
php_with_extensions() { php "${PHP_EXTENSIONS[@]}" "$@"; }
TEST_DIR="$(mktemp -d "${TMPDIR:-/tmp}/localzet-http3.XXXXXX")"
SERVER_PID=''
PROXY_PID=''
SLOW_CURL_PID=''
cleanup() {
    local result=$?
    php_with_extensions tests/ext_http3/live_server.php stop >/dev/null 2>&1 || true
    if [[ -n "$SERVER_PID" ]] && kill -0 "$SERVER_PID" >/dev/null 2>&1; then
        kill "$SERVER_PID" >/dev/null 2>&1 || true
        wait "$SERVER_PID" >/dev/null 2>&1 || true
    fi
    if [[ -n "$PROXY_PID" ]] && kill -0 "$PROXY_PID" >/dev/null 2>&1; then
        kill "$PROXY_PID" >/dev/null 2>&1 || true
        wait "$PROXY_PID" >/dev/null 2>&1 || true
    fi
    if [[ -n "$SLOW_CURL_PID" ]] && kill -0 "$SLOW_CURL_PID" >/dev/null 2>&1; then
        kill "$SLOW_CURL_PID" >/dev/null 2>&1 || true
        wait "$SLOW_CURL_PID" >/dev/null 2>&1 || true
    fi
    if [[ "$result" -ne 0 ]]; then
        [[ ! -f "$TEST_DIR/drain-accepted.log" ]] || cat "$TEST_DIR/drain-accepted.log" >&2
        [[ ! -f "$TEST_DIR/worker-exits.log" ]] || cat "$TEST_DIR/worker-exits.log" >&2
        [[ ! -f "$TEST_DIR/server-output.log" ]] || cat "$TEST_DIR/server-output.log" >&2
        [[ ! -f "$TEST_DIR/server.log" ]] || cat "$TEST_DIR/server.log" >&2
        [[ ! -f "$TEST_DIR/http2-client.log" ]] || cat "$TEST_DIR/http2-client.log" >&2
        [[ ! -f "$TEST_DIR/curl.log" ]] || cat "$TEST_DIR/curl.log" >&2
        [[ ! -f "$TEST_DIR/loss-curl.log" ]] || cat "$TEST_DIR/loss-curl.log" >&2
        [[ ! -f "$TEST_DIR/reorder-curl.log" ]] || cat "$TEST_DIR/reorder-curl.log" >&2
        [[ ! -f "$TEST_DIR/udp-proxy.log" ]] || cat "$TEST_DIR/udp-proxy.log" >&2
        [[ ! -f "$TEST_DIR/udp-proxy-reorder.log" ]] || cat "$TEST_DIR/udp-proxy-reorder.log" >&2
        [[ ! -f "$TEST_DIR/udp-proxy-corrupt.log" ]] || cat "$TEST_DIR/udp-proxy-corrupt.log" >&2
    fi
    rm -rf "$TEST_DIR"
    return "$result"
}
trap cleanup EXIT

curl --version | grep -qw HTTP3 || { echo 'curl lacks HTTP/3 support.' >&2; exit 1; }
echo 'HTTP3_CURL_SUPPORT=ok'

# Без pcntl PHP CLI переходит в single-process режим и SIGTERM не дренирует worker.
php_with_extensions -r 'if(!function_exists("pcntl_fork")||!function_exists("pcntl_async_signals")||!function_exists("posix_kill")){fwrite(STDERR,"Native integration requires pcntl and posix.\n");exit(1);}'
echo 'HTTP3_PROCESS_CONTROL_AVAILABLE=ok'

PORT="$(php -r '$s=stream_socket_server("udp://127.0.0.1:0",$e,$m,STREAM_SERVER_BIND); if(!$s)exit(1); echo substr(strrchr(stream_socket_get_name($s,false),":"),1); fclose($s);')"
HTTP_PORT="$(php -r '$s=stream_socket_server("tcp://127.0.0.1:0",$e,$m,STREAM_SERVER_BIND|STREAM_SERVER_LISTEN); if(!$s)exit(1); echo substr(strrchr(stream_socket_get_name($s,false),":"),1); fclose($s);')"
export LOCALZET_TEST_HTTP3_PORT="$PORT"
export LOCALZET_TEST_HTTP_PORT="$HTTP_PORT"
export LOCALZET_TEST_HTTP3_PID_FILE="$TEST_DIR/server.pid"
export LOCALZET_TEST_HTTP3_STATUS_FILE="$TEST_DIR/server.status"
export LOCALZET_TEST_HTTP3_LOG_FILE="$TEST_DIR/server.log"
export LOCALZET_TEST_HTTP3_NEGATIVE_FILE="$TEST_DIR/rejected-responses.log"
export LOCALZET_TEST_HTTP3_HANDSHAKE_FILE="$TEST_DIR/handshakes.log"
export LOCALZET_TEST_HTTP3_AUTHORITY_FILE="$TEST_DIR/invalid-authorities.log"
export LOCALZET_TEST_HTTP3_DRAIN_FILE="$TEST_DIR/drain-accepted.log"
export LOCALZET_TEST_HTTP3_EXIT_FILE="$TEST_DIR/worker-exits.log"
php -r '$k=openssl_pkey_new(["private_key_type"=>OPENSSL_KEYTYPE_RSA,"private_key_bits"=>2048]); $r=openssl_csr_new(["commonName"=>"localhost"],$k); $c=openssl_csr_sign($r,null,$k,1); if(!$k||!$r||!$c||!openssl_x509_export_to_file($c,$argv[1])||!openssl_pkey_export_to_file($k,$argv[2])){fwrite(STDERR,"Unable to create temporary TLS certificate.\n");exit(1);}' "$TEST_DIR/server.pem" "$TEST_DIR/server.key"
export LOCALZET_TEST_HTTP3_CERT="$TEST_DIR/server.pem"
export LOCALZET_TEST_HTTP3_KEY="$TEST_DIR/server.key"
php_with_extensions -r 'require "vendor/autoload.php"; try{$s=new localzet\Server("https://127.0.0.1:0");$s->listen();}catch(InvalidArgumentException $e){if(str_contains($e->getMessage(),"local_cert"))exit(0);throw $e;} fwrite(STDERR,"HTTPS listener accepted missing TLS certificate.\n"); exit(1);'
echo 'HTTP3_CERTIFICATE_REQUIRED=ok'
php_with_extensions -r 'require "vendor/autoload.php"; $s=new localzet\Server("https://127.0.0.1:0",["ssl"=>["local_cert"=>getenv("LOCALZET_TEST_HTTP3_CERT"),"local_pk"=>getenv("LOCALZET_TEST_HTTP3_KEY")]]); $s->count=2; $s->listen(); if($s->getHttp3AltSvcHeader()===null)exit(1); $s->unlisten();'
echo 'HTTP3_SHARED_HTTPS_LISTENER_AND_MULTIWORKER=ok'
# При несовместимой TLS-политике остаётся только TCP listener.
php_with_extensions -r 'require "vendor/autoload.php"; $s=new localzet\Server("https://127.0.0.1:0",["ssl"=>["local_cert"=>getenv("LOCALZET_TEST_HTTP3_CERT"),"local_pk"=>getenv("LOCALZET_TEST_HTTP3_KEY"),"verify_peer"=>true,"cafile"=>getenv("LOCALZET_TEST_HTTP3_CERT")]]); $s->listen(); if($s->getHttp3AltSvcHeader()!==null)exit(1); $s->unlisten();'
echo 'HTTPS_TLS_POLICY_COMPATIBILITY=ok'
php_with_extensions tests/ext_http3/native-smoke.php "$TEST_DIR/server.pem" "$TEST_DIR/server.key"

php_with_extensions tests/ext_http3/live_server.php start >"$TEST_DIR/server-output.log" 2>&1 &
SERVER_PID=$!
READY=0
for _ in $(seq 1 100); do
    if [[ -s "$LOCALZET_TEST_HTTP3_STATUS_FILE" ]] && kill -0 "$SERVER_PID" >/dev/null 2>&1; then READY=1; break; fi
    if ! kill -0 "$SERVER_PID" >/dev/null 2>&1; then cat "$TEST_DIR/server-output.log" >&2; exit 1; fi
    sleep 0.05
done
if [[ "$READY" -ne 1 ]]; then cat "$TEST_DIR/server-output.log" >&2; echo 'HTTP/3 server did not become ready.' >&2; exit 1; fi
# Убеждаемся, что в status есть реальные PID обоих HTTPS workers, а не только count=2.
for _ in $(seq 1 100); do
    if php -r '$s=json_decode(file_get_contents($argv[1]),true);foreach($s["servers"]??[] as $server){if($server["name"]==="integration-http3" && count($server["workers"])===2 && count(array_unique(array_column($server["workers"],"pid")))===2)exit(0);}exit(1);' "$LOCALZET_TEST_HTTP3_STATUS_FILE"; then
        READY=2
        break
    fi
    sleep 0.05
done
[[ "$READY" -eq 2 ]] || { cat "$LOCALZET_TEST_HTTP3_STATUS_FILE" >&2; echo 'HTTP/3 workers were not actually forked.' >&2; exit 1; }
echo 'HTTP3_REAL_MULTIWORKER=ok'

curl --http1.1 --insecure --silent --show-error --dump-header "$TEST_DIR/http1.headers" \
    --output "$TEST_DIR/http1.body" "https://127.0.0.1:$PORT/http1"
[[ "$(cat "$TEST_DIR/http1.body")" == 'HTTP/1.1:/http1' ]]
grep -Fqi "alt-svc: h3=\":$PORT\"; ma=86400" "$TEST_DIR/http1.headers"
echo 'HTTP1_HTTPS_FALLBACK_AND_HTTP3_ADVERTISEMENT=ok'

nghttp -y -nv "https://127.0.0.1:$PORT/http2" >"$TEST_DIR/http2-client.log" 2>&1
grep -q 'recv.*:status: 200' "$TEST_DIR/http2-client.log"
grep -Fq "alt-svc: h3=\":$PORT\"; ma=86400" "$TEST_DIR/http2-client.log"
curl --http2 --insecure --silent --show-error --output "$TEST_DIR/http2.body" "https://127.0.0.1:$PORT/http2"
[[ "$(cat "$TEST_DIR/http2.body")" == 'HTTP/2:/http2' ]]
echo 'HTTP2_HTTPS_ALPN_AND_HTTP3_ADVERTISEMENT=ok'

curl --silent --show-error --output "$TEST_DIR/http-plain.body" "http://127.0.0.1:$HTTP_PORT/plain"
[[ "$(cat "$TEST_DIR/http-plain.body")" == 'HTTP/1.1:/plain' ]]
curl --http2-prior-knowledge --silent --show-error --output "$TEST_DIR/h2c.body" \
    "http://127.0.0.1:$HTTP_PORT/h2c"
[[ "$(cat "$TEST_DIR/h2c.body")" == 'HTTP/2:/h2c' ]]
echo 'HTTP_PLAINTEXT_HTTP1_AND_H2C=ok'

php -r '$s=stream_socket_client("udp://127.0.0.1:".(int)$argv[1],$e,$m,1); if(!$s)exit(1); foreach(["x",str_repeat("\0",1200),str_repeat("\xff",65535)] as $packet){@fwrite($s,$packet); usleep(10000);} fclose($s);' "$PORT"
kill -0 "$SERVER_PID" || { echo 'HTTP/3 server exited after malformed UDP datagrams.' >&2; exit 1; }
echo 'HTTP3_MALFORMED_DATAGRAMS_DROPPED=ok'

curl --http3-only --insecure --connect-timeout 2 --max-time 3 --silent --show-error \
    --header 'Host: example.com/path' --output /dev/null \
    "https://127.0.0.1:$PORT/invalid-authority" >/dev/null 2>&1 || true
for _ in $(seq 1 40); do
    [[ -s "$LOCALZET_TEST_HTTP3_HANDSHAKE_FILE" ]] && break
    sleep 0.05
done
[[ -s "$LOCALZET_TEST_HTTP3_HANDSHAKE_FILE" ]] || {
    echo 'The malformed-authority test did not complete a QUIC handshake.' >&2
    exit 1
}
if [[ -f "$LOCALZET_TEST_HTTP3_AUTHORITY_FILE" ]]; then
    echo 'HTTP/3 dispatched a request with an invalid :authority.' >&2
    exit 1
fi
echo 'HTTP3_INVALID_AUTHORITY_REJECTED=ok'

for path in /invalid-response-header /invalid-content-length /invalid-header-name; do
    curl --http3-only --insecure --connect-timeout 2 --max-time 3 --silent --show-error \
        --output /dev/null "https://127.0.0.1:$PORT$path" >/dev/null 2>&1 || true
    for _ in $(seq 1 40); do
        grep -Fqx "$path=0" "$LOCALZET_TEST_HTTP3_NEGATIVE_FILE" 2>/dev/null && break
        sleep 0.05
    done
    grep -Fqx "$path=0" "$LOCALZET_TEST_HTTP3_NEGATIVE_FILE" || {
        echo "HTTP/3 accepted invalid response for $path." >&2
        exit 1
    }
done
echo 'HTTP3_INVALID_RESPONSE_HEADERS_AND_LENGTH_REJECTED=ok'

# Проверяем точные имена и порядок повторяющихся значений после нормализации.
curl --http3-only --insecure --connect-timeout 2 --max-time 5 --fail --silent --show-error \
    --dump-header "$TEST_DIR/response-headers.txt" --output "$TEST_DIR/response-headers.body" \
    "https://127.0.0.1:$PORT/response-headers"
[[ "$(cat "$TEST_DIR/response-headers.body")" == 'headers-ok' ]]
tr -d '\r' <"$TEST_DIR/response-headers.txt" >"$TEST_DIR/response-headers.normalized"
grep -Fxq 'x-trace-alpha: alpha' "$TEST_DIR/response-headers.normalized"
grep -Fxq 'x-trace-bravo: bravo' "$TEST_DIR/response-headers.normalized"
[[ "$(grep '^x-trace-repeat:' "$TEST_DIR/response-headers.normalized")" == 

RESULT="$(curl --http3-only --insecure --connect-timeout 2 --max-time 10 --silent --show-error --data-binary 'request-body' --output "$TEST_DIR/response.body" --write-out '%{http_version} %{http_code}' "https://127.0.0.1:$PORT/integration" 2>"$TEST_DIR/curl.log")"
[[ "$RESULT" == '3 200' ]] || { echo "Expected HTTP/3 status 200; curl reported: $RESULT" >&2; exit 1; }
[[ "$(cat "$TEST_DIR/response.body")" == 'POST:/integration:request-body' ]] || { echo 'Unexpected HTTP/3 response body.' >&2; exit 1; }
echo 'HTTP3_UDP_TLS13_ROUND_TRIP=ok'

curl --http3-only --insecure --connect-timeout 2 --max-time 20 --limit-rate 256K \
    --silent --show-error --output "$TEST_DIR/slow-response.body" \
    "https://127.0.0.1:$PORT/slow-response" >"$TEST_DIR/slow-curl.log" 2>&1 &
SLOW_CURL_PID=$!
for _ in $(seq 1 200); do
    [[ -f "$TEST_DIR/slow-response.body" ]] && [[ "$(wc -c <"$TEST_DIR/slow-response.body")" -ge 65536 ]] && break
    kill -0 "$SLOW_CURL_PID" >/dev/null 2>&1 || { cat "$TEST_DIR/slow-curl.log" >&2; exit 1; }
    sleep 0.05
done
[[ -f "$TEST_DIR/slow-response.body" ]] && [[ "$(wc -c <"$TEST_DIR/slow-response.body")" -ge 65536 ]] \
    || { echo 'Slow HTTP/3 response did not begin streaming.' >&2; exit 1; }
FAST_RESULT="$(curl --http3-only --insecure --connect-timeout 2 --max-time 5 --silent --show-error \
    --data-binary 'during-slow-response' --output "$TEST_DIR/parallel-response.body" \
    --write-out '%{http_version} %{http_code}' "https://127.0.0.1:$PORT/during-slow-response")"
wait "$SLOW_CURL_PID" || { cat "$TEST_DIR/slow-curl.log" >&2; exit 1; }
SLOW_CURL_PID=''
[[ "$FAST_RESULT" == '3 200' ]] || { echo "HTTP/3 request stalled behind slow response: $FAST_RESULT" >&2; exit 1; }
[[ "$(wc -c <"$TEST_DIR/slow-response.body")" -eq 1048576 ]] || { echo 'Slow HTTP/3 response was truncated.' >&2; exit 1; }
[[ "$(cat "$TEST_DIR/parallel-response.body")" == 'POST:/during-slow-response:during-slow-response' ]] || { echo 'Concurrent HTTP/3 response was corrupted.' >&2; exit 1; }
echo 'HTTP3_SLOW_READER_CONCURRENT_REQUEST=ok'

for round in $(seq 1 10); do
    load_args=()
    for request in $(seq 1 64); do
        load_args+=(--output /dev/null "https://127.0.0.1:$PORT/load/$round/$request")
    done
    curl --http3-only --insecure --parallel --parallel-immediate --parallel-max 16 \
        --connect-timeout 2 --max-time 20 --fail --silent --show-error \
        --output /dev/null --write-out '%{http_version} %{http_code}\n' \
        "${load_args[@]}" >"$TEST_DIR/load-round-$round.log"
    [[ "$(wc -l <"$TEST_DIR/load-round-$round.log")" -eq 64 ]] \
        || { echo "HTTP/3 load round $round returned an incomplete result set." >&2; exit 1; }
    [[ "$(sort -u "$TEST_DIR/load-round-$round.log")" == '3 200' ]] \
        || { echo "HTTP/3 load round $round returned a non-HTTP/3 or non-200 response:" >&2; sort -u "$TEST_DIR/load-round-$round.log" >&2; exit 1; }
done
echo 'HTTP3_PARALLEL_LOAD_BURST=ok requests=640 concurrency=16'

php tests/ext_http3/udp_proxy.php 0 "$PORT" "$TEST_DIR/udp-proxy.ready" drop-first "$TEST_DIR/client-initial.datagram" "$TEST_DIR/client-retry-initial.datagram" "$TEST_DIR/client-cids.tsv" >"$TEST_DIR/udp-proxy.log" 2>&1 &
PROXY_PID=$!
for _ in $(seq 1 100); do
    [[ -s "$TEST_DIR/udp-proxy.ready" ]] && break
    if ! kill -0 "$PROXY_PID" >/dev/null 2>&1; then cat "$TEST_DIR/udp-proxy.log" >&2; exit 1; fi
    sleep 0.01
done
[[ -s "$TEST_DIR/udp-proxy.ready" ]] || { echo 'UDP loss proxy did not become ready.' >&2; exit 1; }
PROXY_PORT="$(cat "$TEST_DIR/udp-proxy.ready")"
LOSS_PROXY_PORT="$PROXY_PORT"
RESULT="$(curl --http3-only --insecure --connect-timeout 5 --max-time 12 --silent --show-error --data-binary 'loss-recovery' --output "$TEST_DIR/loss-response.body" --write-out '%{http_version} %{http_code}' "https://127.0.0.1:$PROXY_PORT/loss-recovery" 2>"$TEST_DIR/loss-curl.log")"
[[ "$RESULT" == '3 200' ]] || { echo "Expected HTTP/3 recovery after a dropped initial datagram; curl reported: $RESULT" >&2; exit 1; }
[[ "$(cat "$TEST_DIR/loss-response.body")" == 'POST:/loss-recovery:loss-recovery' ]] || { echo 'Unexpected HTTP/3 response after datagram loss.' >&2; exit 1; }
grep -Fqx 'DROPPED_FIRST_CLIENT_DATAGRAM' "$TEST_DIR/udp-proxy.log" || { echo 'UDP loss proxy did not drop the initial client datagram.' >&2; exit 1; }
grep -Fqx 'RETRY_WITHIN_AMPLIFICATION_LIMIT' "$TEST_DIR/udp-proxy.log" || { echo 'HTTP/3 Retry was not observed within the packet amplification limit.' >&2; exit 1; }
! grep -Eq '^RETRY_(AMPLIFICATION_LIMIT_VIOLATED|TRIGGER_UNMATCHED)$' "$TEST_DIR/udp-proxy.log" || { echo 'HTTP/3 Retry could not be matched to its triggering Initial or exceeded its size limit.' >&2; exit 1; }
php -r '$byPeer=[]; foreach(file($argv[1], FILE_IGNORE_NEW_LINES) as $line){$parts=explode("\t",$line,2); if(count($parts)===2)$byPeer[$parts[0]][$parts[1]]=true;} foreach($byPeer as $cids){if(count($cids)>=3){echo "HTTP3_ACTIVE_CID_ROUTING=ok\n";exit(0);}} fwrite(STDERR,"HTTP/3 traffic did not use three distinct destination CIDs on one UDP path.\n"); exit(1);' "$TEST_DIR/client-cids.tsv"
echo 'HTTP3_INITIAL_DATAGRAM_LOSS_RECOVERED=ok'
echo 'HTTP3_RETRY_TOKEN_AND_AMPLIFICATION_LIMIT=ok'
php tests/ext_http3/retry-address-binding.php "$TEST_DIR/client-retry-initial.datagram" "127.0.0.1:$PORT"

kill "$PROXY_PID" >/dev/null 2>&1 || true
wait "$PROXY_PID" >/dev/null 2>&1 || true
PROXY_PID=''
php -d"extension=$EXTENSION" tests/ext_http3/native-connection-limits.php \
    "$TEST_DIR/server.pem" "$TEST_DIR/server.key" "$TEST_DIR/client-initial.datagram" "$LOSS_PROXY_PORT" "$PORT" "$TEST_DIR/client-retry-initial.datagram"

php tests/ext_http3/udp_proxy.php 0 "$PORT" "$TEST_DIR/udp-proxy-reorder.ready" reorder-first-retry >"$TEST_DIR/udp-proxy-reorder.log" 2>&1 &
PROXY_PID=$!
for _ in $(seq 1 100); do
    [[ -s "$TEST_DIR/udp-proxy-reorder.ready" ]] && break
    if ! kill -0 "$PROXY_PID" >/dev/null 2>&1; then cat "$TEST_DIR/udp-proxy-reorder.log" >&2; exit 1; fi
    sleep 0.01
done
[[ -s "$TEST_DIR/udp-proxy-reorder.ready" ]] || { echo 'UDP reorder proxy did not become ready.' >&2; exit 1; }
PROXY_PORT="$(cat "$TEST_DIR/udp-proxy-reorder.ready")"
RESULT="$(curl --http3-only --insecure --connect-timeout 5 --max-time 12 --silent --show-error --data-binary 'reordered-packets' --output "$TEST_DIR/reorder-response.body" --write-out '%{http_version} %{http_code}' "https://127.0.0.1:$PROXY_PORT/reorder" 2>"$TEST_DIR/reorder-curl.log")"
[[ "$RESULT" == '3 200' ]] || { echo "Expected HTTP/3 recovery after reordered datagrams; curl reported: $RESULT" >&2; exit 1; }
[[ "$(cat "$TEST_DIR/reorder-response.body")" == 'POST:/reorder:reordered-packets' ]] || { echo 'Unexpected HTTP/3 response after datagram reordering.' >&2; exit 1; }
grep -Fqx 'REORDERED_NEXT_CLIENT_DATAGRAM_BEFORE_INITIAL' "$TEST_DIR/udp-proxy-reorder.log" || { echo 'UDP reorder proxy did not deliver the next client datagram before the held initial datagram.' >&2; exit 1; }
grep -Fqx 'RETRY_WITHIN_AMPLIFICATION_LIMIT' "$TEST_DIR/udp-proxy-reorder.log" || { echo 'Reordered Initial did not exercise Retry within its amplification limit.' >&2; exit 1; }
! grep -Eq '^RETRY_(AMPLIFICATION_LIMIT_VIOLATED|TRIGGER_UNMATCHED)$' "$TEST_DIR/udp-proxy-reorder.log" || { echo 'Reordered Retry could not be matched to its triggering Initial or exceeded its size limit.' >&2; exit 1; }
echo 'HTTP3_REORDERED_INITIAL_RECOVERED=ok'

kill "$PROXY_PID" >/dev/null 2>&1 || true
wait "$PROXY_PID" >/dev/null 2>&1 || true
PROXY_PID=''
php tests/ext_http3/udp_proxy.php 0 "$PORT" "$TEST_DIR/udp-proxy-corrupt.ready" corrupt-first >"$TEST_DIR/udp-proxy-corrupt.log" 2>&1 &
PROXY_PID=$!
for _ in $(seq 1 100); do
    [[ -s "$TEST_DIR/udp-proxy-corrupt.ready" ]] && break
    if ! kill -0 "$PROXY_PID" >/dev/null 2>&1; then cat "$TEST_DIR/udp-proxy-corrupt.log" >&2; exit 1; fi
    sleep 0.01
done
[[ -s "$TEST_DIR/udp-proxy-corrupt.ready" ]] || { echo 'UDP corruption proxy did not become ready.' >&2; exit 1; }
PROXY_PORT="$(cat "$TEST_DIR/udp-proxy-corrupt.ready")"
RESULT="$(curl --http3-only --insecure --connect-timeout 5 --max-time 12 --silent --show-error --data-binary 'corrupt-recovery' --output "$TEST_DIR/corrupt-response.body" --write-out '%{http_version} %{http_code}' "https://127.0.0.1:$PROXY_PORT/corrupt-recovery" 2>"$TEST_DIR/corrupt-curl.log")"
[[ "$RESULT" == '3 200' ]] || { echo "Expected HTTP/3 recovery after a corrupted Initial datagram; curl reported: $RESULT" >&2; exit 1; }
[[ "$(cat "$TEST_DIR/corrupt-response.body")" == 'POST:/corrupt-recovery:corrupt-recovery' ]] || { echo 'Unexpected HTTP/3 response after Initial corruption.' >&2; exit 1; }
grep -Fqx 'CORRUPTED_FIRST_CLIENT_DATAGRAM' "$TEST_DIR/udp-proxy-corrupt.log" || { echo 'UDP corruption proxy did not corrupt the first datagram.' >&2; exit 1; }
echo 'HTTP3_CORRUPTED_INITIAL_RECOVERED=ok'

# SIGTERM приходит после принятия запроса, но до постановки ответа в QUIC.
curl --http3-only --insecure --connect-timeout 2 --max-time 12 --limit-rate 512K \
    --fail --silent --show-error --output "$TEST_DIR/drain-response.body" \
    "https://127.0.0.1:$PORT/drain-response" >"$TEST_DIR/drain-curl.log" 2>&1 &
SLOW_CURL_PID=$!
for _ in $(seq 1 100); do
    [[ -s "$LOCALZET_TEST_HTTP3_DRAIN_FILE" ]] && break
    kill -0 "$SLOW_CURL_PID" >/dev/null 2>&1 || { cat "$TEST_DIR/drain-curl.log" >&2; exit 1; }
    sleep 0.02
done
[[ -s "$LOCALZET_TEST_HTTP3_DRAIN_FILE" ]] || { echo 'Drain request was not accepted.' >&2; exit 1; }
kill -TERM "$(cat "$LOCALZET_TEST_HTTP3_PID_FILE")"
sleep 0.25
if curl --http3-only --insecure --connect-timeout 1 --max-time 2 --fail --silent \
    --output /dev/null "https://127.0.0.1:$PORT/new-after-drain"; then
    echo 'HTTP/3 accepted a new connection during graceful shutdown.' >&2
    exit 1
fi
wait "$SLOW_CURL_PID" || { cat "$TEST_DIR/drain-curl.log" >&2; exit 1; }
SLOW_CURL_PID=''
php -r 'if(file_get_contents($argv[1]) !== str_repeat("d", 1024*1024))exit(1);' "$TEST_DIR/drain-response.body"
wait "$SERVER_PID"
SERVER_PID=''
grep -Fqx 'response=1;stopping=1' "$LOCALZET_TEST_HTTP3_DRAIN_FILE"
[[ "$(wc -l <"$LOCALZET_TEST_HTTP3_EXIT_FILE")" -eq 3 ]]
[[ "$(sort -u "$LOCALZET_TEST_HTTP3_EXIT_FILE")" == 'clean' ]]
echo 'HTTP3_GRACEFUL_SHUTDOWN_DRAINS_ACCEPTED_RESPONSE=ok'
x-trace-repeat: first\nx-trace-repeat: second' ]]
! grep -q '^x-trace-empty:' "$TEST_DIR/response-headers.normalized"
echo 'HTTP3_RESPONSE_HEADER_NORMALIZATION=ok'

RESULT="$(curl --http3-only --insecure --connect-timeout 2 --max-time 10 --silent --show-error --data-binary 'request-body' --output "$TEST_DIR/response.body" --write-out '%{http_version} %{http_code}' "https://127.0.0.1:$PORT/integration" 2>"$TEST_DIR/curl.log")"
[[ "$RESULT" == '3 200' ]] || { echo "Expected HTTP/3 status 200; curl reported: $RESULT" >&2; exit 1; }
[[ "$(cat "$TEST_DIR/response.body")" == 'POST:/integration:request-body' ]] || { echo 'Unexpected HTTP/3 response body.' >&2; exit 1; }
echo 'HTTP3_UDP_TLS13_ROUND_TRIP=ok'

curl --http3-only --insecure --connect-timeout 2 --max-time 20 --limit-rate 256K \
    --silent --show-error --output "$TEST_DIR/slow-response.body" \
    "https://127.0.0.1:$PORT/slow-response" >"$TEST_DIR/slow-curl.log" 2>&1 &
SLOW_CURL_PID=$!
for _ in $(seq 1 200); do
    [[ -f "$TEST_DIR/slow-response.body" ]] && [[ "$(wc -c <"$TEST_DIR/slow-response.body")" -ge 65536 ]] && break
    kill -0 "$SLOW_CURL_PID" >/dev/null 2>&1 || { cat "$TEST_DIR/slow-curl.log" >&2; exit 1; }
    sleep 0.05
done
[[ -f "$TEST_DIR/slow-response.body" ]] && [[ "$(wc -c <"$TEST_DIR/slow-response.body")" -ge 65536 ]] \
    || { echo 'Slow HTTP/3 response did not begin streaming.' >&2; exit 1; }
FAST_RESULT="$(curl --http3-only --insecure --connect-timeout 2 --max-time 5 --silent --show-error \
    --data-binary 'during-slow-response' --output "$TEST_DIR/parallel-response.body" \
    --write-out '%{http_version} %{http_code}' "https://127.0.0.1:$PORT/during-slow-response")"
wait "$SLOW_CURL_PID" || { cat "$TEST_DIR/slow-curl.log" >&2; exit 1; }
SLOW_CURL_PID=''
[[ "$FAST_RESULT" == '3 200' ]] || { echo "HTTP/3 request stalled behind slow response: $FAST_RESULT" >&2; exit 1; }
[[ "$(wc -c <"$TEST_DIR/slow-response.body")" -eq 1048576 ]] || { echo 'Slow HTTP/3 response was truncated.' >&2; exit 1; }
[[ "$(cat "$TEST_DIR/parallel-response.body")" == 'POST:/during-slow-response:during-slow-response' ]] || { echo 'Concurrent HTTP/3 response was corrupted.' >&2; exit 1; }
echo 'HTTP3_SLOW_READER_CONCURRENT_REQUEST=ok'

for round in $(seq 1 10); do
    load_args=()
    for request in $(seq 1 64); do
        load_args+=(--output /dev/null "https://127.0.0.1:$PORT/load/$round/$request")
    done
    curl --http3-only --insecure --parallel --parallel-immediate --parallel-max 16 \
        --connect-timeout 2 --max-time 20 --fail --silent --show-error \
        --output /dev/null --write-out '%{http_version} %{http_code}\n' \
        "${load_args[@]}" >"$TEST_DIR/load-round-$round.log"
    [[ "$(wc -l <"$TEST_DIR/load-round-$round.log")" -eq 64 ]] \
        || { echo "HTTP/3 load round $round returned an incomplete result set." >&2; exit 1; }
    [[ "$(sort -u "$TEST_DIR/load-round-$round.log")" == '3 200' ]] \
        || { echo "HTTP/3 load round $round returned a non-HTTP/3 or non-200 response:" >&2; sort -u "$TEST_DIR/load-round-$round.log" >&2; exit 1; }
done
echo 'HTTP3_PARALLEL_LOAD_BURST=ok requests=640 concurrency=16'

php tests/ext_http3/udp_proxy.php 0 "$PORT" "$TEST_DIR/udp-proxy.ready" drop-first "$TEST_DIR/client-initial.datagram" "$TEST_DIR/client-retry-initial.datagram" "$TEST_DIR/client-cids.tsv" >"$TEST_DIR/udp-proxy.log" 2>&1 &
PROXY_PID=$!
for _ in $(seq 1 100); do
    [[ -s "$TEST_DIR/udp-proxy.ready" ]] && break
    if ! kill -0 "$PROXY_PID" >/dev/null 2>&1; then cat "$TEST_DIR/udp-proxy.log" >&2; exit 1; fi
    sleep 0.01
done
[[ -s "$TEST_DIR/udp-proxy.ready" ]] || { echo 'UDP loss proxy did not become ready.' >&2; exit 1; }
PROXY_PORT="$(cat "$TEST_DIR/udp-proxy.ready")"
LOSS_PROXY_PORT="$PROXY_PORT"
RESULT="$(curl --http3-only --insecure --connect-timeout 5 --max-time 12 --silent --show-error --data-binary 'loss-recovery' --output "$TEST_DIR/loss-response.body" --write-out '%{http_version} %{http_code}' "https://127.0.0.1:$PROXY_PORT/loss-recovery" 2>"$TEST_DIR/loss-curl.log")"
[[ "$RESULT" == '3 200' ]] || { echo "Expected HTTP/3 recovery after a dropped initial datagram; curl reported: $RESULT" >&2; exit 1; }
[[ "$(cat "$TEST_DIR/loss-response.body")" == 'POST:/loss-recovery:loss-recovery' ]] || { echo 'Unexpected HTTP/3 response after datagram loss.' >&2; exit 1; }
grep -Fqx 'DROPPED_FIRST_CLIENT_DATAGRAM' "$TEST_DIR/udp-proxy.log" || { echo 'UDP loss proxy did not drop the initial client datagram.' >&2; exit 1; }
grep -Fqx 'RETRY_WITHIN_AMPLIFICATION_LIMIT' "$TEST_DIR/udp-proxy.log" || { echo 'HTTP/3 Retry was not observed within the packet amplification limit.' >&2; exit 1; }
! grep -Eq '^RETRY_(AMPLIFICATION_LIMIT_VIOLATED|TRIGGER_UNMATCHED)$' "$TEST_DIR/udp-proxy.log" || { echo 'HTTP/3 Retry could not be matched to its triggering Initial or exceeded its size limit.' >&2; exit 1; }
php -r '$byPeer=[]; foreach(file($argv[1], FILE_IGNORE_NEW_LINES) as $line){$parts=explode("\t",$line,2); if(count($parts)===2)$byPeer[$parts[0]][$parts[1]]=true;} foreach($byPeer as $cids){if(count($cids)>=3){echo "HTTP3_ACTIVE_CID_ROUTING=ok\n";exit(0);}} fwrite(STDERR,"HTTP/3 traffic did not use three distinct destination CIDs on one UDP path.\n"); exit(1);' "$TEST_DIR/client-cids.tsv"
echo 'HTTP3_INITIAL_DATAGRAM_LOSS_RECOVERED=ok'
echo 'HTTP3_RETRY_TOKEN_AND_AMPLIFICATION_LIMIT=ok'
php tests/ext_http3/retry-address-binding.php "$TEST_DIR/client-retry-initial.datagram" "127.0.0.1:$PORT"

kill "$PROXY_PID" >/dev/null 2>&1 || true
wait "$PROXY_PID" >/dev/null 2>&1 || true
PROXY_PID=''
php -d"extension=$EXTENSION" tests/ext_http3/native-connection-limits.php \
    "$TEST_DIR/server.pem" "$TEST_DIR/server.key" "$TEST_DIR/client-initial.datagram" "$LOSS_PROXY_PORT" "$PORT" "$TEST_DIR/client-retry-initial.datagram"

php tests/ext_http3/udp_proxy.php 0 "$PORT" "$TEST_DIR/udp-proxy-reorder.ready" reorder-first-retry >"$TEST_DIR/udp-proxy-reorder.log" 2>&1 &
PROXY_PID=$!
for _ in $(seq 1 100); do
    [[ -s "$TEST_DIR/udp-proxy-reorder.ready" ]] && break
    if ! kill -0 "$PROXY_PID" >/dev/null 2>&1; then cat "$TEST_DIR/udp-proxy-reorder.log" >&2; exit 1; fi
    sleep 0.01
done
[[ -s "$TEST_DIR/udp-proxy-reorder.ready" ]] || { echo 'UDP reorder proxy did not become ready.' >&2; exit 1; }
PROXY_PORT="$(cat "$TEST_DIR/udp-proxy-reorder.ready")"
RESULT="$(curl --http3-only --insecure --connect-timeout 5 --max-time 12 --silent --show-error --data-binary 'reordered-packets' --output "$TEST_DIR/reorder-response.body" --write-out '%{http_version} %{http_code}' "https://127.0.0.1:$PROXY_PORT/reorder" 2>"$TEST_DIR/reorder-curl.log")"
[[ "$RESULT" == '3 200' ]] || { echo "Expected HTTP/3 recovery after reordered datagrams; curl reported: $RESULT" >&2; exit 1; }
[[ "$(cat "$TEST_DIR/reorder-response.body")" == 'POST:/reorder:reordered-packets' ]] || { echo 'Unexpected HTTP/3 response after datagram reordering.' >&2; exit 1; }
grep -Fqx 'REORDERED_NEXT_CLIENT_DATAGRAM_BEFORE_INITIAL' "$TEST_DIR/udp-proxy-reorder.log" || { echo 'UDP reorder proxy did not deliver the next client datagram before the held initial datagram.' >&2; exit 1; }
grep -Fqx 'RETRY_WITHIN_AMPLIFICATION_LIMIT' "$TEST_DIR/udp-proxy-reorder.log" || { echo 'Reordered Initial did not exercise Retry within its amplification limit.' >&2; exit 1; }
! grep -Eq '^RETRY_(AMPLIFICATION_LIMIT_VIOLATED|TRIGGER_UNMATCHED)$' "$TEST_DIR/udp-proxy-reorder.log" || { echo 'Reordered Retry could not be matched to its triggering Initial or exceeded its size limit.' >&2; exit 1; }
echo 'HTTP3_REORDERED_INITIAL_RECOVERED=ok'

kill "$PROXY_PID" >/dev/null 2>&1 || true
wait "$PROXY_PID" >/dev/null 2>&1 || true
PROXY_PID=''
php tests/ext_http3/udp_proxy.php 0 "$PORT" "$TEST_DIR/udp-proxy-corrupt.ready" corrupt-first >"$TEST_DIR/udp-proxy-corrupt.log" 2>&1 &
PROXY_PID=$!
for _ in $(seq 1 100); do
    [[ -s "$TEST_DIR/udp-proxy-corrupt.ready" ]] && break
    if ! kill -0 "$PROXY_PID" >/dev/null 2>&1; then cat "$TEST_DIR/udp-proxy-corrupt.log" >&2; exit 1; fi
    sleep 0.01
done
[[ -s "$TEST_DIR/udp-proxy-corrupt.ready" ]] || { echo 'UDP corruption proxy did not become ready.' >&2; exit 1; }
PROXY_PORT="$(cat "$TEST_DIR/udp-proxy-corrupt.ready")"
RESULT="$(curl --http3-only --insecure --connect-timeout 5 --max-time 12 --silent --show-error --data-binary 'corrupt-recovery' --output "$TEST_DIR/corrupt-response.body" --write-out '%{http_version} %{http_code}' "https://127.0.0.1:$PROXY_PORT/corrupt-recovery" 2>"$TEST_DIR/corrupt-curl.log")"
[[ "$RESULT" == '3 200' ]] || { echo "Expected HTTP/3 recovery after a corrupted Initial datagram; curl reported: $RESULT" >&2; exit 1; }
[[ "$(cat "$TEST_DIR/corrupt-response.body")" == 'POST:/corrupt-recovery:corrupt-recovery' ]] || { echo 'Unexpected HTTP/3 response after Initial corruption.' >&2; exit 1; }
grep -Fqx 'CORRUPTED_FIRST_CLIENT_DATAGRAM' "$TEST_DIR/udp-proxy-corrupt.log" || { echo 'UDP corruption proxy did not corrupt the first datagram.' >&2; exit 1; }
echo 'HTTP3_CORRUPTED_INITIAL_RECOVERED=ok'

# SIGTERM приходит после принятия запроса, но до постановки ответа в QUIC.
curl --http3-only --insecure --connect-timeout 2 --max-time 12 --limit-rate 512K \
    --fail --silent --show-error --output "$TEST_DIR/drain-response.body" \
    "https://127.0.0.1:$PORT/drain-response" >"$TEST_DIR/drain-curl.log" 2>&1 &
SLOW_CURL_PID=$!
for _ in $(seq 1 100); do
    [[ -s "$LOCALZET_TEST_HTTP3_DRAIN_FILE" ]] && break
    kill -0 "$SLOW_CURL_PID" >/dev/null 2>&1 || { cat "$TEST_DIR/drain-curl.log" >&2; exit 1; }
    sleep 0.02
done
[[ -s "$LOCALZET_TEST_HTTP3_DRAIN_FILE" ]] || { echo 'Drain request was not accepted.' >&2; exit 1; }
kill -TERM "$(cat "$LOCALZET_TEST_HTTP3_PID_FILE")"
sleep 0.25
if curl --http3-only --insecure --connect-timeout 1 --max-time 2 --fail --silent \
    --output /dev/null "https://127.0.0.1:$PORT/new-after-drain"; then
    echo 'HTTP/3 accepted a new connection during graceful shutdown.' >&2
    exit 1
fi
wait "$SLOW_CURL_PID" || { cat "$TEST_DIR/drain-curl.log" >&2; exit 1; }
SLOW_CURL_PID=''
php -r 'if(file_get_contents($argv[1]) !== str_repeat("d", 1024*1024))exit(1);' "$TEST_DIR/drain-response.body"
wait "$SERVER_PID"
SERVER_PID=''
grep -Fqx 'response=1;stopping=1' "$LOCALZET_TEST_HTTP3_DRAIN_FILE"
[[ "$(wc -l <"$LOCALZET_TEST_HTTP3_EXIT_FILE")" -eq 3 ]]
[[ "$(sort -u "$LOCALZET_TEST_HTTP3_EXIT_FILE")" == 'clean' ]]
echo 'HTTP3_GRACEFUL_SHUTDOWN_DRAINS_ACCEPTED_RESPONSE=ok'
