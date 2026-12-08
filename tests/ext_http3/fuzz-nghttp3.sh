#!/usr/bin/env sh
# Copyright © 2016-2026 Localzet Group. All rights reserved.
# SPDX-License-Identifier: AGPL-3.0-or-later
set -eu

ROOT="$(CDPATH='' cd -- "$(dirname -- "$0")/../.." && pwd)"
SECONDS_TO_RUN="${HTTP3_FUZZ_SECONDS:-120}"
NGHTTP3_COMMIT="8e3523d04bec12cc1fbfd6018d2dc0ef4210148d"

command -v afl-clang-fast >/dev/null 2>&1 || {
    echo 'AFL++ is required (afl-clang-fast and afl-fuzz).' >&2
    exit 2
}
command -v afl-fuzz >/dev/null 2>&1 || {
    echo 'AFL++ is required (afl-clang-fast and afl-fuzz).' >&2
    exit 2
}
for tool in git autoreconf libtoolize make pkg-config; do
    command -v "$tool" >/dev/null 2>&1 || {
        echo "The $tool build tool is required." >&2
        exit 2
    }
done
case "$SECONDS_TO_RUN" in
    ''|*[!0-9]*) echo 'HTTP3_FUZZ_SECONDS must be a positive integer.' >&2; exit 2 ;;
esac
if [ "$SECONDS_TO_RUN" -lt 1 ]; then
    echo 'HTTP3_FUZZ_SECONDS must be a positive integer.' >&2
    exit 2
fi

WORK_DIR="$(mktemp -d "${TMPDIR:-/tmp}/localzet-http3-fuzz.XXXXXX")"
cleanup() {
    result=$?
    if [ "$result" -ne 0 ]; then
        if [ -n "${HTTP3_FUZZ_ARTIFACT_DIR:-}" ]; then
            mkdir -p "$HTTP3_FUZZ_ARTIFACT_DIR"
            cp -a "$WORK_DIR/." "$HTTP3_FUZZ_ARTIFACT_DIR/"
            echo "HTTP3_FUZZ_ARTIFACTS=$HTTP3_FUZZ_ARTIFACT_DIR" >&2
        else
            echo "HTTP3_FUZZ_ARTIFACTS=$WORK_DIR" >&2
        fi
        return 0
    fi
    rm -rf "$WORK_DIR"
}
trap cleanup EXIT
export AFL_USE_ASAN=1 AFL_USE_UBSAN=1

git clone --quiet --depth 1 --branch v1.12.0 \
    https://github.com/ngtcp2/nghttp3.git "$WORK_DIR/nghttp3"
if [ "$(git -C "$WORK_DIR/nghttp3" rev-parse HEAD)" != "$NGHTTP3_COMMIT" ]; then
    echo 'The pinned nghttp3 source revision does not match.' >&2
    exit 1
fi

if ! (
    cd "$WORK_DIR/nghttp3"
    git submodule update --init --depth 1 --quiet
    autoreconf -i
    export CC=afl-clang-fast
    export CFLAGS='-O1 -g -fno-omit-frame-pointer'
    ./configure --enable-lib-only --disable-shared --enable-static \
        --prefix="$WORK_DIR/prefix"
    make -j2
    make install
) > "$WORK_DIR/build.log" 2>&1; then
    tail -n 60 "$WORK_DIR/build.log" >&2
    exit 1
fi

mkdir "$WORK_DIR/corpus"
printf '\001\020\000\000\321\327\301\120\011localhost' \
    > "$WORK_DIR/corpus/valid-static-qpack-request"

export PKG_CONFIG_PATH="$WORK_DIR/prefix/lib/pkgconfig"
pkg-config --atleast-version=1.8.0 libnghttp3
export ASAN_OPTIONS='detect_leaks=0:abort_on_error=1:symbolize=0'
export UBSAN_OPTIONS='halt_on_error=1'
# pkg-config emits compiler and linker argument lists that must be split into words.
# shellcheck disable=SC2046
afl-clang-fast -O1 -g -Wall -Wextra -Werror -fno-omit-frame-pointer \
    $(pkg-config --cflags libnghttp3) \
    "$ROOT/tests/ext_http3/fuzz-nghttp3.c" \
    $(pkg-config --libs libnghttp3) \
    -o "$WORK_DIR/fuzz-nghttp3"
unset AFL_USE_ASAN AFL_USE_UBSAN

AFL_NO_UI=1 AFL_SKIP_CPUFREQ=1 AFL_I_DONT_CARE_ABOUT_MISSING_CRASHES=1 \
    afl-fuzz -i "$WORK_DIR/corpus" -o "$WORK_DIR/output" \
    -V "$SECONDS_TO_RUN" -m none -t 1000 -- \
    "$WORK_DIR/fuzz-nghttp3" @@ > "$WORK_DIR/afl.log" 2>&1 || {
        tail -n 40 "$WORK_DIR/afl.log" >&2
        exit 1
    }

if [ -d "$WORK_DIR/output/default/crashes" ] \
    && [ -n "$(find "$WORK_DIR/output/default/crashes" -type f -print -quit)" ]; then
    echo 'AFL++ found crashing HTTP/3 parser input.' >&2
    exit 1
fi
if [ -d "$WORK_DIR/output/default/hangs" ] \
    && [ -n "$(find "$WORK_DIR/output/default/hangs" -type f -print -quit)" ]; then
    echo 'AFL++ found hanging HTTP/3 parser input.' >&2
    exit 1
fi
QUEUE_COUNT="$(find "$WORK_DIR/output/default/queue" -type f | wc -l | tr -d ' ')"
if [ "$QUEUE_COUNT" -le 1 ]; then
    echo 'AFL++ did not find new HTTP/3 parser coverage.' >&2
    tail -n 40 "$WORK_DIR/afl.log" >&2
    exit 1
fi

grep -E 'Statistics:|coverage achieved|crashes saved|timeouts saved' "$WORK_DIR/afl.log" | tail -n 1
echo "HTTP3_NGHTTP3_AFL_FUZZ=ok seconds=$SECONDS_TO_RUN queue=$QUEUE_COUNT"
