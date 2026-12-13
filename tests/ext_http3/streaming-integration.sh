#!/usr/bin/env bash
# Copyright © 2016-2026 Localzet Group. All rights reserved.
# SPDX-License-Identifier: AGPL-3.0-or-later
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$ROOT"
EXTENSION="${1:?Pass the built HTTP/3 extension path}"
TEST_DIR="$(mktemp -d "${TMPDIR:-/tmp}/localzet-http3-streaming.XXXXXX")"
SERVER_PID=''
CLIENT_PID=''
cleanup() {
    local result=$?
    if [[ -n "$CLIENT_PID" ]] && kill -0 "$CLIENT_PID" >/dev/null 2>&1; then
        kill "$CLIENT_PID" >/dev/null 2>&1 || true
        wait "$CLIENT_PID" >/dev/null 2>&1 || true
    fi
    if [[ -n "$SERVER_PID" ]] && kill -0 "$SERVER_PID" >/dev/null 2>&1; then
        kill -TERM "$SERVER_PID" >/dev/null 2>&1 || true
        wait "$SERVER_PID" >/dev/null 2>&1 || true
    fi
    if [[ "$result" -ne 0 ]]; then
        [[ ! -f "$TEST_DIR/server.log" ]] || cat "$TEST_DIR/server.log" >&2
        [[ ! -f "$TEST_DIR/client.log" ]] || cat "$TEST_DIR/client.log" >&2
        [[ ! -f "$TEST_DIR/markers" ]] || cat "$TEST_DIR/markers" >&2
    fi
    rm -rf "$TEST_DIR"
    return "$result"
}
trap cleanup EXIT

PORT="$(php -r '$s=stream_socket_server("udp://127.0.0.1:0",$e,$m,STREAM_SERVER_BIND);if(!$s)exit(1);echo substr(strrchr(stream_socket_get_name($s,false),":"),1);fclose($s);')"
php -r '$k=openssl_pkey_new(["private_key_type"=>OPENSSL_KEYTYPE_RSA,"private_key_bits"=>2048]);$r=openssl_csr_new(["commonName"=>"localhost"],$k);$c=openssl_csr_sign($r,null,$k,1);if(!$k||!$r||!$c||!openssl_x509_export_to_file($c,$argv[1])||!openssl_pkey_export_to_file($k,$argv[2]))exit(1);' \
    "$TEST_DIR/cert.pem" "$TEST_DIR/key.pem"
export LOCALZET_H3_STREAM_PORT="$PORT"
export LOCALZET_H3_STREAM_CERT="$TEST_DIR/cert.pem"
export LOCALZET_H3_STREAM_KEY="$TEST_DIR/key.pem"
export LOCALZET_H3_STREAM_MARKER="$TEST_DIR/markers"
export LOCALZET_H3_STREAM_READY="$TEST_DIR/ready"
php -d"extension=$EXTENSION" tests/ext_http3/streaming-server.php >"$TEST_DIR/server.log" 2>&1 &
SERVER_PID=$!
for _ in $(seq 1 200); do
    [[ -s "$TEST_DIR/ready" ]] && break
    kill -0 "$SERVER_PID" >/dev/null 2>&1 || { cat "$TEST_DIR/server.log" >&2; exit 1; }
    sleep 0.025
done
[[ -s "$TEST_DIR/ready" ]] || { echo 'Streaming HTTP/3 server did not start.' >&2; exit 1; }
python3 -u tests/ext_http3/streaming-client.py 127.0.0.1 "$PORT" "$TEST_DIR/markers" >"$TEST_DIR/client.log" 2>&1 &
CLIENT_PID=$!
for _ in $(seq 1 400); do
    [[ -s "$TEST_DIR/markers.drain-ready" ]] && break
    if ! kill -0 "$CLIENT_PID" >/dev/null 2>&1 \
        || [[ "$(ps -o stat= -p "$CLIENT_PID" 2>/dev/null | tr -d ' ')" == Z* ]]; then
        wait "$CLIENT_PID" || true
        cat "$TEST_DIR/client.log" >&2
        exit 1
    fi
    sleep 0.025
done
[[ -s "$TEST_DIR/markers.drain-ready" ]] || { echo 'Streaming client did not reach drain scenario.' >&2; exit 1; }
kill -TERM "$SERVER_PID"
wait "$CLIENT_PID"
CLIENT_PID=''
wait "$SERVER_PID"
SERVER_PID=''
cat "$TEST_DIR/client.log"
echo 'HTTP3_SERVER_STREAMING_INTEGRATION=ok'
