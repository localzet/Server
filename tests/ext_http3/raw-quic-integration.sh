#!/usr/bin/env bash
# Copyright © 2016-2026 Localzet Group. All rights reserved.
# SPDX-License-Identifier: AGPL-3.0-or-later
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$ROOT"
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
        cat "$DIR/trace" >&2 || true
    fi
    rm -rf "$DIR"
    return "$rc"
}
trap cleanup EXIT
php -r '$k=openssl_pkey_new(["private_key_type"=>OPENSSL_KEYTYPE_RSA,"private_key_bits"=>2048]);$r=openssl_csr_new(["commonName"=>"localhost"],$k);$c=openssl_csr_sign($r,null,$k,1);if(!openssl_x509_export_to_file($c,$argv[1])||!openssl_pkey_export_to_file($k,$argv[2]))exit(1);' "$DIR/cert.pem" "$DIR/key.pem"
touch "$DIR/trace"
FIXTURE=raw-quic
if [[ "${LOCALZET_QUIC_PHP_API:-0}" == "1" ]]; then FIXTURE=php-quic; fi
if [[ "${LOCALZET_QUIC_SERVER_LISTENER:-0}" == "1" ]]; then
    php -d"extension=$EXTENSION" tests/ext_http3/php-quic-server.php "$DIR/cert.pem" "$DIR/key.pem" "$DIR/ready" "$DIR/trace" --validate-listener
fi
php -d"extension=$EXTENSION" "tests/ext_http3/$FIXTURE-server.php" "$DIR/cert.pem" "$DIR/key.pem" "$DIR/ready" "$DIR/trace" >"$DIR/server.log" 2>&1 &
PID=$!
for _ in $(seq 1 100); do
    [[ ! -s "$DIR/ready" ]] || break
    kill -0 "$PID"
    sleep 0.05
done
[[ -s "$DIR/ready" ]]
if [[ "${LOCALZET_QUIC_WILDCARD:-0}" != "0" ]]; then
    python3 tests/ext_http3/quic-wildcard-client.py "$(cat "$DIR/ready")" "$DIR/trace"
else
    python3 "tests/ext_http3/$FIXTURE-client.py" "$(cat "$DIR/ready")" "$DIR/trace"
fi
kill -0 "$PID"

if [[ "${LOCALZET_QUIC_SERVER_LISTENER:-0}" == "1" ]]; then
    if [[ "${LOCALZET_QUIC_WILDCARD:-0}" == "1" || "${LOCALZET_QUIC_WILDCARD:-0}" == "dual" ]]; then
        BOUND="$(cat "$DIR/ready")"
        python3 tests/ext_http3/quic-rebinding.py "127.0.0.2:${BOUND##*:}" "$DIR/trace" --ip
    elif [[ "${LOCALZET_QUIC_WILDCARD:-0}" == "0" ]]; then
        python3 tests/ext_http3/quic-rebinding.py "$(cat "$DIR/ready")" "$DIR/trace"
        python3 tests/ext_http3/quic-rebinding.py "$(cat "$DIR/ready")" "$DIR/trace" --ip
    fi
    kill -TERM "$PID"
    for _ in $(seq 1 100); do
        if ! kill -0 "$PID" 2>/dev/null; then break; fi
        sleep 0.05
    done
    if kill -0 "$PID" 2>/dev/null; then
        echo 'QUIC listener failed to stop by deadline.' >&2
        exit 1
    fi
    wait "$PID"
    PID=''
    grep -Fxq clean "$DIR/trace.stop"
    [[ ! -e "$DIR/ready.pid" ]]
    echo 'SERVER_QUIC_LISTENER_LIFECYCLE=ok'
fi
