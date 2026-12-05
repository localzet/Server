dnl Copyright © 2016-2026 Localzet Group. All rights reserved.
dnl SPDX-License-Identifier: AGPL-3.0-or-later

PHP_ARG_ENABLE([localzet_http3], [whether to enable Localzet HTTP/3 support],
  [AS_HELP_STRING([--enable-localzet-http3], [Enable the Localzet HTTP/3 extension])], [no])

if test "$PHP_LOCALZET_HTTP3" != "no"; then
  PKG_CHECK_MODULES([LOCALZET_HTTP3], [libngtcp2 >= 1.11.0 libnghttp3 >= 1.8.0 libngtcp2_crypto_gnutls >= 1.11.0 gnutls >= 3.8.0])
  PHP_EVAL_INCLINE([$LOCALZET_HTTP3_CFLAGS])
  PHP_EVAL_LIBLINE([$LOCALZET_HTTP3_LIBS], [LOCALZET_HTTP3_SHARED_LIBADD])
  PHP_SUBST([LOCALZET_HTTP3_SHARED_LIBADD])
  PHP_NEW_EXTENSION([localzet_http3], [http3_endpoint.c], [$ext_shared])
fi
