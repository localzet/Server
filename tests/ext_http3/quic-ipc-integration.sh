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
        kill "$PID" >/dev/null 2>&1 || true
        wait "$PID" >/dev/null 2>&1 || true
    fi
    if [[ "$rc" -ne 0 ]]; then
        cat "$DIR/server.log" "$DIR/trace" >&2 || true
    fi
    rm -rf "$DIR"
    return "$rc"
}
trap cleanup EXIT
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=localhost \
    -keyout "$DIR/key.pem" -out "$DIR/cert.pem" >"$DIR/cert.log" 2>&1
php -d"extension=$EXTENSION" tests/ext_http3/quic-ipc-broker.php "$DIR/cert.pem" "$DIR/key.pem" "$DIR/ready" "$DIR/trace" >"$DIR/server.log" 2>&1 &
PID=$!
for _ in $(seq 1 100); do
    [[ ! -s "$DIR/ready" ]] || break
    kill -0 "$PID"
    sleep 0.05
done
[[ -s "$DIR/ready" ]]
python3 tests/ext_http3/quic-ipc-client.py "$(cat "$DIR/ready")" "$DIR/trace"
python3 tests/ext_http3/quic-rebinding.py "$(cat "$DIR/ready")" "$DIR/trace" --ip
# Проверяем, что миграция осталась в том же процессе, который принял соединение.
read -r OLD NEW < "$DIR/trace.path"
awk -v old="$OLD" -v new="$NEW" '$1 == "connect" && $4 == old {owner=$2 ":" $3} $1 == "migrate" && $4 == new {if (owner != $2 ":" $3) exit 1; seen++} END {if (seen != 1) exit 1}' "$DIR/trace"
kill -TERM "$PID"
for _ in $(seq 1 100); do
    if ! kill -0 "$PID" 2>/dev/null; then break; fi
    sleep 0.05
done
if kill -0 "$PID" 2>/dev/null; then
    echo 'QUIC broker failed to stop.' >&2
    exit 1
fi
wait "$PID"
PID=''
grep -Fx QUIC_SUPERVISOR_MANUAL_POLL=ok "$DIR/server.log"
grep -Fx QUIC_IPC_BROKER_FORWARDING=ok "$DIR/server.log"
grep -Fx QUIC_IPC_WORKERS_CLEANUP=ok "$DIR/server.log"
echo QUIC_IPC_MIGRATION_AFFINITY=ok
