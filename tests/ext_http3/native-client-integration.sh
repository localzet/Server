#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/../.."
EXTENSION="${1:?Pass the built extension path}"
DIR="$(mktemp -d)"
PID=''
cleanup() {
    local rc=$?
    if [[ -n "$PID" ]]; then
        kill "$PID" >/dev/null 2>&1 || true
        wait "$PID" >/dev/null 2>&1 || true
    fi
    if [[ "$rc" -ne 0 ]]; then
        cat "$DIR/server.log" >&2 || true
    fi
    rm -rf "$DIR"
    return "$rc"
}
trap cleanup EXIT
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=localhost \
    -addext subjectAltName=DNS:localhost -keyout "$DIR/key.pem" -out "$DIR/cert.pem" >"$DIR/cert.log" 2>&1
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=unrelated \
    -keyout "$DIR/other-key.pem" -out "$DIR/other-cert.pem" >>"$DIR/cert.log" 2>&1
python3 tests/ext_http3/native-client-peer.py "$DIR/cert.pem" "$DIR/key.pem" "$DIR/ready" >"$DIR/server.log" 2>&1 &
PID=$!
for _ in $(seq 1 100); do
    [[ ! -s "$DIR/ready" ]] || break
    kill -0 "$PID"
    sleep 0.05
done
[[ -s "$DIR/ready" ]]
php -d"extension=$EXTENSION" tests/ext_http3/native-quic-client.php "$(cat "$DIR/ready")" "$DIR/cert.pem" "$DIR/other-cert.pem"
php -d"extension=$EXTENSION" tests/ext_http3/async-quic-client.php "$(cat "$DIR/ready")" "$DIR/cert.pem" "$DIR/other-cert.pem"
kill -0 "$PID"
php -d"extension=$EXTENSION" tests/ext_http3/native-path-mtu.php "$(cat "$DIR/ready")" "$DIR/cert.pem"
kill -0 "$PID"
php -d"extension=$EXTENSION" tests/ext_http3/udp-pmtu-socket.php
php -d"extension=$EXTENSION" tests/ext_http3/udp-error-queue.php
php -d"extension=$EXTENSION" tests/ext_http3/native-client-migration.php "$(cat "$DIR/ready")" "$DIR/cert.pem"
