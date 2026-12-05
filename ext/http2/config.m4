dnl Copyright © 2016-2026 Localzet Group. All rights reserved.
dnl SPDX-License-Identifier: AGPL-3.0-or-later

PHP_ARG_ENABLE([localzet_http2], [whether to enable Localzet HTTP/2 support],
  [AS_HELP_STRING([--enable-localzet-http2], [Enable the Localzet HTTP/2 extension])], [no])

if test "$PHP_LOCALZET_HTTP2" != "no"; then
  PKG_CHECK_MODULES([NGHTTP2], [libnghttp2 >= 1.41.0])
  PHP_EVAL_INCLINE([$NGHTTP2_CFLAGS])
  PHP_EVAL_LIBLINE([$NGHTTP2_LIBS], [LOCALZET_HTTP2_SHARED_LIBADD])
  PHP_SUBST([LOCALZET_HTTP2_SHARED_LIBADD])
  PHP_NEW_EXTENSION([localzet_http2], [http2_session.c], [$ext_shared])
fi
