#!/usr/bin/env sh
# Copyright © 2016-2026 Localzet Group. All rights reserved.
# SPDX-License-Identifier: AGPL-3.0-or-later
set -eu

repo_root="$(CDPATH= cd -- "$(dirname -- "$0")/../.." && pwd)"
php_image="${HTTP3_TEST_IMAGE:-php:8.5-cli@sha256:e33c9c494e41d56e18c4e9609b98dbdeac68682916cd7d2917582492a6e15618}"

docker run --rm --cap-add=NET_ADMIN \
  -e HTTP3_TEST_UBSAN="${HTTP3_TEST_UBSAN:-0}" \
  -v "$repo_root:/source:ro" \
  -w /tmp \
  "$php_image" \
  sh -ec '
    mkdir -p /workspace
    tar -C /source --exclude=./.git --exclude=./.les -cf - . | tar -C /workspace -xf -
    cd /workspace
    cleanup() {
      cd /workspace/ext/http2 && phpize --clean >/dev/null 2>&1 || true
      rm -rf /workspace/ext/http2/modules /workspace/ext/http2/.libs /workspace/ext/http2/autom4te.cache
      rm -f /workspace/ext/http2/config.h.in~ /workspace/ext/http2/configure~ /workspace/ext/http2/http2_session.dep /workspace/ext/http2/http2_session.lo /workspace/ext/http2/localzet_http2.la /workspace/ext/http2/Makefile /workspace/ext/http2/config.h /workspace/ext/http2/config.log /workspace/ext/http2/config.status /workspace/ext/http2/libtool /workspace/ext/http2/run-tests.php
      cd /workspace/ext/http3 && phpize --clean >/dev/null 2>&1 || true
      rm -rf /workspace/ext/http3/modules /workspace/ext/http3/.libs /workspace/ext/http3/autom4te.cache
      rm -f /workspace/ext/http3/config.h.in~ /workspace/ext/http3/configure~ /workspace/ext/http3/http3_endpoint.dep /workspace/ext/http3/http3_endpoint.lo /workspace/ext/http3/localzet_http3.la /workspace/ext/http3/Makefile /workspace/ext/http3/config.h /workspace/ext/http3/config.log /workspace/ext/http3/config.status /workspace/ext/http3/libtool /workspace/ext/http3/run-tests.php
    }
    trap cleanup EXIT
    export DEBIAN_FRONTEND=noninteractive
    apt-get update -qq
    apt-get install -y --no-install-recommends $PHPIZE_DEPS pkg-config curl libnghttp2-dev nghttp2-client libngtcp2-dev libngtcp2-crypto-gnutls-dev libnghttp3-dev libgnutls28-dev python3 python3-grpcio python3-aioquic openssl iproute2
    # Для проверки сигналов и настоящего multi-worker режима нужен pcntl.
    if ! php -m | grep -qix pcntl; then
      docker-php-ext-install -j2 pcntl
    fi
    if ! php -m | grep -qix posix; then
      docker-php-ext-install -j2 posix
    fi
    if ! php -m | grep -qix sockets; then
      docker-php-ext-install -j2 sockets
    fi
    if [ "$HTTP3_TEST_UBSAN" = "1" ]; then
      export CFLAGS="-O2 -g -fsanitize=undefined -fno-sanitize-recover=all -fno-omit-frame-pointer"
      export LDFLAGS="-fsanitize=undefined"
      export UBSAN_OPTIONS="halt_on_error=1:print_stacktrace=1"
    fi
    cd /workspace/ext/http2
    phpize
    ./configure --enable-localzet-http2
    make -j2
    cd /workspace/ext/http3
    phpize
    ./configure --enable-localzet-http3
    make -j2
    cd /workspace
    cc -Wall -Wextra -Werror -O2 tests/ext_http2/client_fixture.c -lnghttp2 -o /tmp/http2-client-fixture
    php -dextension=/workspace/ext/http2/modules/localzet_http2.so tests/ext_http2/run.php /tmp/http2-client-fixture
    bash tests/ext_http2/server-integration.sh /workspace/ext/http2/modules/localzet_http2.so
    php -dextension=/workspace/ext/http3/modules/localzet_http3.so --ri localzet_http3 >/dev/null
    bash tests/ext_http3/server-integration.sh /workspace/ext/http3/modules/localzet_http3.so /workspace/ext/http2/modules/localzet_http2.so
    bash tests/ext_http3/streaming-integration.sh /workspace/ext/http3/modules/localzet_http3.so
    bash tests/ext_http3/raw-quic-integration.sh /workspace/ext/http3/modules/localzet_http3.so
    bash tests/ext_http3/native-client-integration.sh /workspace/ext/http3/modules/localzet_http3.so
    bash tests/ext_http3/quic-ipc-integration.sh /workspace/ext/http3/modules/localzet_http3.so
    bash tests/ext_http3/quic-server-broker-integration.sh /workspace/ext/http3/modules/localzet_http3.so
    LOCALZET_QUIC_BROKER_WILDCARD=1 bash tests/ext_http3/quic-server-broker-integration.sh /workspace/ext/http3/modules/localzet_http3.so
    LOCALZET_QUIC_STREAMING=1 bash tests/ext_http3/raw-quic-integration.sh /workspace/ext/http3/modules/localzet_http3.so
    LOCALZET_QUIC_STREAMING=1 LOCALZET_QUIC_MANUAL_CREDIT=1 bash tests/ext_http3/raw-quic-integration.sh /workspace/ext/http3/modules/localzet_http3.so
    LOCALZET_QUIC_PHP_API=1 bash tests/ext_http3/raw-quic-integration.sh /workspace/ext/http3/modules/localzet_http3.so
    LOCALZET_QUIC_PHP_API=1 LOCALZET_QUIC_SERVER_LISTENER=1 bash tests/ext_http3/raw-quic-integration.sh /workspace/ext/http3/modules/localzet_http3.so
    LOCALZET_QUIC_PHP_API=1 LOCALZET_QUIC_SERVER_LISTENER=1 LOCALZET_QUIC_WILDCARD=1 bash tests/ext_http3/raw-quic-integration.sh /workspace/ext/http3/modules/localzet_http3.so
    if php -r '\''$s=@stream_socket_server("udp://[::1]:0",$e,$m,STREAM_SERVER_BIND);exit(is_resource($s)?0:1);'\''; then
      # Link-local адреса только внутри disposable Docker network namespace.
      ip -6 addr add fe80::a1/64 dev lo nodad
      ip -6 addr add fe80::a2/64 dev lo nodad
      php -dextension=/workspace/ext/http3/modules/localzet_http3.so tests/ext_http3/udp-ipv6-scope.php
      bash tests/ext_http3/quic-scoped-integration.sh /workspace/ext/http3/modules/localzet_http3.so
      ip -6 addr del fe80::a1/64 dev lo
      ip -6 addr del fe80::a2/64 dev lo
      LOCALZET_QUIC_BROKER_WILDCARD=6 bash tests/ext_http3/quic-server-broker-integration.sh /workspace/ext/http3/modules/localzet_http3.so
      LOCALZET_QUIC_BROKER_WILDCARD=dual bash tests/ext_http3/quic-server-broker-integration.sh /workspace/ext/http3/modules/localzet_http3.so
      LOCALZET_QUIC_PHP_API=1 LOCALZET_QUIC_SERVER_LISTENER=1 LOCALZET_QUIC_WILDCARD=dual bash tests/ext_http3/raw-quic-integration.sh /workspace/ext/http3/modules/localzet_http3.so
      LOCALZET_QUIC_PHP_API=1 LOCALZET_QUIC_SERVER_LISTENER=1 LOCALZET_QUIC_WILDCARD=6 bash tests/ext_http3/raw-quic-integration.sh /workspace/ext/http3/modules/localzet_http3.so
    fi
  '
