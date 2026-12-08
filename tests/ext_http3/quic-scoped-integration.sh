#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/../.."
EXTENSION="${1:?Pass built extension path}"
DIR="$(mktemp -d)"
PID=''
cleanup() {
    local rc=$?
    if [[ -n "$PID" ]]; then
        kill -TERM "$PID" >/dev/null 2>&1 || true
        wait "$PID" >/dev/null 2>&1 || true
    fi
    if [[ "$rc" -ne 0 ]]; then
        cat "$DIR"/server*.log "$DIR"/ready*.log "$DIR"/trace* >&2 || true
    fi
    rm -rf "$DIR"
    return "$rc"
}
trap cleanup EXIT
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=localhost \
    -keyout "$DIR/key.pem" -out "$DIR/cert.pem" >"$DIR/cert.log" 2>&1
mkdir "$DIR/ini"
printf 'extension=%s\n' "$EXTENSION" >"$DIR/ini/99-quic.ini"
export PHP_INI_SCAN_DIR="${PHP_INI_SCAN_DIR:-}:$DIR/ini"
export LOCALZET_QUIC_TEST_CERT="$DIR/cert.pem"
export LOCALZET_QUIC_TEST_KEY="$DIR/key.pem"
export LOCALZET_QUIC_BROKER_WILDCARD=scope
for WORKERS in 1 2; do
    export LOCALZET_QUIC_SCOPED_WORKERS="$WORKERS"
    export LOCALZET_QUIC_TEST_READY="$DIR/ready$WORKERS"
    export LOCALZET_QUIC_TEST_TRACE="$DIR/trace$WORKERS"
    php tests/ext_http3/quic-server-broker.php start >"$DIR/server$WORKERS.log" 2>&1 &
    PID=$!
    for _ in $(seq 1 200); do
        if [[ -s "$LOCALZET_QUIC_TEST_READY.0" ]] && [[ "$WORKERS" == 1 || -s "$LOCALZET_QUIC_TEST_READY.1" ]]; then break; fi
        kill -0 "$PID"
        sleep 0.05
    done
    read -r FIRST ADDRESS < <(cat "$LOCALZET_QUIC_TEST_READY.0"; echo)
    python3 tests/ext_http3/quic-scoped-client.py "$ADDRESS" "$LOCALZET_QUIC_TEST_TRACE" "$LOCALZET_QUIC_TEST_READY" "$PID" "$WORKERS"
    php tests/ext_http3/async-quic-scoped-client.php "$ADDRESS" "$DIR/cert.pem"
    kill -TERM "$PID"
    for _ in $(seq 1 200); do
        if ! kill -0 "$PID" 2>/dev/null; then break; fi
        sleep 0.05
    done
    ! kill -0 "$PID" 2>/dev/null
    wait "$PID"
    PID=''
    [[ ! -e "$LOCALZET_QUIC_TEST_READY.pid" ]]
done
echo SERVER_QUIC_SCOPED_LIFECYCLE=ok
