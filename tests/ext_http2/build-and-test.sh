#!/usr/bin/env sh
# Copyright © 2016-2026 Localzet Group. All rights reserved.
# SPDX-License-Identifier: AGPL-3.0-or-later
set -eu

repo_root="$(CDPATH= cd -- "$(dirname -- "$0")/../.." && pwd)"
php_image="${HTTP2_TEST_IMAGE:-php:8.5-cli@sha256:e33c9c494e41d56e18c4e9609b98dbdeac68682916cd7d2917582492a6e15618}"

docker run --rm \
  -v "$repo_root:/workspace" \
  -w /workspace \
  "$php_image" \
  sh -ec '
    cleanup() {
      cd /workspace/ext/http2 && phpize --clean >/dev/null 2>&1 || true
      rm -rf /workspace/ext/http2/modules /workspace/ext/http2/.libs /workspace/ext/http2/autom4te.cache
      rm -f /workspace/ext/http2/config.h.in~ /workspace/ext/http2/configure~ /workspace/ext/http2/http2_session.dep /workspace/ext/http2/http2_session.lo /workspace/ext/http2/localzet_http2.la /workspace/ext/http2/Makefile /workspace/ext/http2/config.h /workspace/ext/http2/config.log /workspace/ext/http2/config.status /workspace/ext/http2/libtool /workspace/ext/http2/run-tests.php
    }
    trap cleanup EXIT
    export DEBIAN_FRONTEND=noninteractive
    apt-get update -qq
    apt-get install -y --no-install-recommends $PHPIZE_DEPS libnghttp2-dev nghttp2-client python3 python3-grpcio
    cd ext/http2
    phpize
    ./configure --enable-localzet-http2
    make -j2
    cd /workspace
    cc -Wall -Wextra -Werror -O2 tests/ext_http2/client_fixture.c -lnghttp2 -o /tmp/http2-client-fixture
    php -dextension=/workspace/ext/http2/modules/localzet_http2.so tests/ext_http2/run.php /tmp/http2-client-fixture
    bash tests/ext_http2/server-integration.sh /workspace/ext/http2/modules/localzet_http2.so
  '
