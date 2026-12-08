#!/usr/bin/env bash
# Copyright © 2016-2026 Localzet Group. All rights reserved.
# SPDX-License-Identifier: AGPL-3.0-or-later
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
EXTENSION_DIR="$ROOT/ext/http3"
TMP_DIR="$(mktemp -d "${TMPDIR:-/tmp}/localzet-http3-abi.XXXXXX")"

cleanup() {
    cd "$EXTENSION_DIR"
    phpize --clean >/dev/null 2>&1 || true
    rm -rf modules .libs autom4te.cache build
    rm -f config.h.in~ configure~ http3_endpoint.dep http3_endpoint.lo localzet_http3.la
    rm -f Makefile Makefile.fragments Makefile.objects config.h config.log config.nice
    rm -f config.status configure configure.ac libtool run-tests.php
    rm -rf "$TMP_DIR"
}
trap cleanup EXIT

cd "$EXTENSION_DIR"
phpize
./configure --enable-localzet-http3
make -j2
php -d"extension=$EXTENSION_DIR/modules/localzet_http3.so" --ri localzet_http3 >/dev/null

openssl req -x509 -newkey rsa:2048 -nodes -days 1 \
    -subj '/CN=localhost' \
    -keyout "$TMP_DIR/server.key" \
    -out "$TMP_DIR/server.pem" >/dev/null 2>&1
php -d"extension=$EXTENSION_DIR/modules/localzet_http3.so" \
    "$ROOT/tests/ext_http3/native-smoke.php" "$TMP_DIR/server.pem" "$TMP_DIR/server.key"
