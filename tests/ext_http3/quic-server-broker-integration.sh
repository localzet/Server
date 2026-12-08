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
        cat "$DIR/server.log" "$DIR/ready.log" "$DIR/trace" >&2 || true
    fi
    rm -rf "$DIR"
    return "$rc"
}
trap cleanup EXIT
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=localhost \
    -keyout "$DIR/key.pem" -out "$DIR/cert.pem" >"$DIR/cert.log" 2>&1
# Расширение должно загружаться и после pcntl_exec, без CLI -d.
mkdir "$DIR/ini"
printf 'extension=%s\n' "$EXTENSION" >"$DIR/ini/99-quic.ini"
export PHP_INI_SCAN_DIR="${PHP_INI_SCAN_DIR:-}:$DIR/ini"
export LOCALZET_QUIC_TEST_CERT="$DIR/cert.pem"
export LOCALZET_QUIC_TEST_KEY="$DIR/key.pem"
export LOCALZET_QUIC_TEST_READY="$DIR/ready"
export LOCALZET_QUIC_TEST_TRACE="$DIR/trace"
php tests/ext_http3/quic-server-broker.php start >"$DIR/server.log" 2>&1 &
PID=$!
for _ in $(seq 1 200); do
    [[ ! -s "$DIR/ready.0" || ! -s "$DIR/ready.1" ]] || break
    kill -0 "$PID"
    sleep 0.05
done
read -r FIRST ADDRESS < <(cat "$DIR/ready.0"; echo)
read -r SECOND ADDRESS2 < <(cat "$DIR/ready.1"; echo)
[[ "$FIRST" != "$SECOND" && "$ADDRESS" == "$ADDRESS2" && "$FIRST" != "$PID" && "$SECOND" != "$PID" ]]
python3 tests/ext_http3/quic-ipc-client.py "$ADDRESS" "$DIR/trace"
if [[ "${LOCALZET_QUIC_BROKER_WILDCARD:-0}" != "6" ]]; then
    MIGRATION_ADDRESS="$ADDRESS"
    if [[ "${LOCALZET_QUIC_BROKER_WILDCARD:-0}" == "1" || "${LOCALZET_QUIC_BROKER_WILDCARD:-0}" == "dual" ]]; then
        MIGRATION_ADDRESS="127.0.0.2:${ADDRESS##*:}"
    fi
    python3 tests/ext_http3/quic-rebinding.py "$MIGRATION_ADDRESS" "$DIR/trace" --ip
    read -r OLD NEW < "$DIR/trace.path"
    awk -v old="$OLD" -v new="$NEW" '$1 == "connect" && $4 == old {owner=$2 ":" $3} $1 == "migrate" && $4 == new {if (owner != $2 ":" $3) exit 1; seen++} END {if (seen != 1) exit 1}' "$DIR/trace"
    echo SERVER_QUIC_BROKER_MIGRATION=ok
fi
python3 tests/ext_http3/quic-broker-reload.py "$ADDRESS" "$DIR/trace" "$DIR/ready" "$PID" "$FIRST" "$SECOND"
read -r FIRST ADDRESS < <(cat "$DIR/ready.0"; echo)
read -r SECOND ADDRESS2 < <(cat "$DIR/ready.1"; echo)
[[ "$ADDRESS" == "$ADDRESS2" ]]
if [[ "$(php tests/runtime_capabilities.php --print-hot-upgrade)" == 1 ]]; then
    LOCALZET_QUIC_UPGRADE=1 python3 tests/ext_http3/quic-broker-reload.py "$ADDRESS" "$DIR/trace" "$DIR/ready" "$PID" "$FIRST" "$SECOND"
    read -r FIRST ADDRESS < <(cat "$DIR/ready.0"; echo)
    read -r SECOND ADDRESS2 < <(cat "$DIR/ready.1"; echo)
    [[ "$ADDRESS" == "$ADDRESS2" ]]
else
    echo SERVER_QUIC_HOT_UPGRADE=unsupported
    exit 1
fi
kill -KILL "$FIRST"
REPLACEMENT="$FIRST"
for _ in $(seq 1 200); do
    read -r REPLACEMENT REPLACEMENT_ADDRESS < <(cat "$DIR/ready.0"; echo)
    [[ "$REPLACEMENT" == "$FIRST" ]] || break
    kill -0 "$PID"
    sleep 0.05
done
[[ "$REPLACEMENT" != "$FIRST" && "$ADDRESS" == "$REPLACEMENT_ADDRESS" ]]
read -r SURVIVOR SURVIVOR_ADDRESS < <(cat "$DIR/ready.1"; echo)
[[ "$SURVIVOR" == "$SECOND" && "$SURVIVOR_ADDRESS" == "$ADDRESS" ]]
kill -0 "$REPLACEMENT" "$SURVIVOR"
: >"$DIR/trace"
python3 tests/ext_http3/quic-ipc-client.py "$ADDRESS" "$DIR/trace"
awk -v a="$REPLACEMENT" -v b="$SURVIVOR" '$1 == "connect" {if ($3 != a && $3 != b) exit 1; seen++} END {if (seen != 24) exit 1}' "$DIR/trace"
echo SERVER_QUIC_BROKER_CRASH_RESTART=ok
kill -TERM "$PID"
for _ in $(seq 1 200); do
    if ! kill -0 "$PID" 2>/dev/null; then break; fi
    sleep 0.05
done
if kill -0 "$PID" 2>/dev/null; then
    echo 'QUIC supervisor failed to stop.' >&2
    exit 1
fi
wait "$PID"
PID=''
[[ ! -e "$DIR/ready.pid" ]]
! kill -0 "$REPLACEMENT" 2>/dev/null
! kill -0 "$SURVIVOR" 2>/dev/null
grep -Fxq "0 $REPLACEMENT" "$DIR/trace.stop"
grep -Fxq "1 $SURVIVOR" "$DIR/trace.stop"
echo SERVER_QUIC_BROKER_LIFECYCLE=ok
if [[ "${LOCALZET_QUIC_BROKER_WILDCARD:-0}" != "0" ]]; then
    echo SERVER_QUIC_BROKER_WILDCARD_LIFECYCLE=ok
fi
