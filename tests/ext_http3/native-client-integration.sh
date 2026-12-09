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
        cat "$DIR/server.log" "$DIR/http3.log" "$DIR/migration.log" "$DIR/http3-migration.log" >&2 || true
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
# Независимый HTTP/3 peer проверяет не только TLS, но и control SETTINGS.
kill "$PID"
wait "$PID" || true
PID=''
python3 tests/ext_http3/http3-client-peer.py "$DIR/cert.pem" "$DIR/key.pem" "$DIR/http3-ready" "$DIR/http3-settings" >"$DIR/http3.log" 2>&1 &
PID=$!
for _ in $(seq 1 100); do
    [[ ! -s "$DIR/http3-ready" ]] || break
    kill -0 "$PID"
    sleep 0.05
done
[[ -s "$DIR/http3-ready" ]]
php -d"extension=$EXTENSION" tests/ext_http3/native-http3-handshake.php "$(cat "$DIR/http3-ready")" "$DIR/cert.pem" "$DIR/other-cert.pem" "$DIR/http3-settings"
php -d"extension=$EXTENSION" tests/ext_http3/async-http3-client.php "$(cat "$DIR/http3-ready")" "$DIR/cert.pem" "$DIR/other-cert.pem"
php -d"extension=$EXTENSION" tests/ext_http3/async-http3-streaming.php "$(cat "$DIR/http3-ready")" "$DIR/cert.pem"
php -d"extension=$EXTENSION" tests/ext_http3/async-http3-goaway.php "$(cat "$DIR/http3-ready")" "$DIR/cert.pem"
php -d"extension=$EXTENSION" tests/ext_http3/async-http3-pool.php "$(cat "$DIR/http3-ready")" "$DIR/cert.pem"
kill -0 "$PID"
# aioquic 1.2 не отправляет PATH_RESPONSE на новый чисто probing путь.
# Для active migration используем отдельный ngtcp2 peer; остальные тесты — aioquic.
kill "$PID"
wait "$PID" || true
PID=''
php -d"extension=$EXTENSION" tests/ext_http3/native-migration-peer.php "$DIR/cert.pem" "$DIR/key.pem" "$DIR/migration-ready" >"$DIR/migration.log" 2>&1 &
PID=$!
for _ in $(seq 1 100); do
    [[ ! -s "$DIR/migration-ready" ]] || break
    kill -0 "$PID"
    sleep 0.05
done
[[ -s "$DIR/migration-ready" ]]
php -d"extension=$EXTENSION" tests/ext_http3/native-client-migration.php "$(cat "$DIR/migration-ready")" "$DIR/cert.pem"
kill -0 "$PID"
php -d"extension=$EXTENSION" tests/ext_http3/async-client-migration.php "$(cat "$DIR/migration-ready")" "$DIR/cert.pem"
kill -0 "$PID"
# Отдельный native HTTP/3 peer: active migration с проверкой PATH_RESPONSE.
kill "$PID"
wait "$PID" || true
PID=''
php -d"extension=$EXTENSION" tests/ext_http3/native-http3-migration-peer.php "$DIR/cert.pem" "$DIR/key.pem" "$DIR/http3-migration-ready" >"$DIR/http3-migration.log" 2>&1 &
PID=$!
for _ in $(seq 1 100); do
    [[ ! -s "$DIR/http3-migration-ready" ]] || break
    kill -0 "$PID"
    sleep 0.05
done
[[ -s "$DIR/http3-migration-ready" ]]
php -d"extension=$EXTENSION" tests/ext_http3/native-http3-migration.php "$(cat "$DIR/http3-migration-ready")" "$DIR/cert.pem"
php -d"extension=$EXTENSION" tests/ext_http3/async-http3-migration.php "$(cat "$DIR/http3-migration-ready")" "$DIR/cert.pem"
kill -0 "$PID"
php -d"extension=$EXTENSION" tests/ext_http3/native-routing-index.php "$DIR/cert.pem" "$DIR/key.pem"
php -d"extension=$EXTENSION" tests/ext_http3/native-worker-routing.php "$DIR/cert.pem" "$DIR/key.pem"
php -d"extension=$EXTENSION" tests/ext_http3/quic-supervisor-slots.php
php -d"extension=$EXTENSION" tests/ext_http3/quic-broker-udp-errors.php
php -d"extension=$EXTENSION" tests/ext_http3/udp-pktinfo.php
php -d"extension=$EXTENSION" tests/ext_http3/quic-broker-pktinfo.php
