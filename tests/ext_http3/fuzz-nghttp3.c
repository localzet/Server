/* Copyright © 2016-2026 Localzet Group. All rights reserved.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
#include <nghttp3/nghttp3.h>

#include <stdint.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>

#define MAX_INPUT_SIZE 65536

static int fuzz_begin_headers(nghttp3_conn *conn, int64_t stream_id,
                              void *conn_user_data, void *stream_user_data)
{
    (void)conn;
    (void)stream_id;
    (void)conn_user_data;
    (void)stream_user_data;
    return 0;
}

static int fuzz_recv_header(nghttp3_conn *conn, int64_t stream_id, int32_t token,
                            nghttp3_rcbuf *name, nghttp3_rcbuf *value,
                            uint8_t flags, void *conn_user_data,
                            void *stream_user_data)
{
    (void)conn;
    (void)stream_id;
    (void)token;
    (void)name;
    (void)value;
    (void)flags;
    (void)conn_user_data;
    (void)stream_user_data;
    return 0;
}

static int fuzz_end_headers(nghttp3_conn *conn, int64_t stream_id, int fin,
                            void *conn_user_data, void *stream_user_data)
{
    (void)conn;
    (void)stream_id;
    (void)fin;
    (void)conn_user_data;
    (void)stream_user_data;
    return 0;
}

static int fuzz_recv_data(nghttp3_conn *conn, int64_t stream_id,
                          const uint8_t *data, size_t len,
                          void *conn_user_data, void *stream_user_data)
{
    (void)conn;
    (void)stream_id;
    (void)data;
    (void)len;
    (void)conn_user_data;
    (void)stream_user_data;
    return 0;
}

static int fuzz_end_stream(nghttp3_conn *conn, int64_t stream_id,
                           void *conn_user_data, void *stream_user_data)
{
    (void)conn;
    (void)stream_id;
    (void)conn_user_data;
    (void)stream_user_data;
    return 0;
}

static int fuzz_read_stream(nghttp3_conn *conn, int64_t stream_id,
                            const uint8_t *data, size_t len)
{
    return nghttp3_conn_read_stream(conn, stream_id, data, len, 0) < 0 ? -1 : 0;
}

int main(int argc, char **argv)
{
    static const uint8_t control_stream[] = {0x00, 0x04, 0x00};
    static const uint8_t qpack_encoder_stream[] = {0x02};
    static const uint8_t qpack_decoder_stream[] = {0x03};
    uint8_t input[MAX_INPUT_SIZE];
    size_t input_len;
    nghttp3_conn *conn = NULL;
    nghttp3_callbacks callbacks;
    nghttp3_settings settings;
    FILE *file;
    int trailing;
    int read_failed;

    if (argc != 2 || (file = fopen(argv[1], "rb")) == NULL) return 2;
    input_len = fread(input, 1, sizeof(input), file);
    trailing = fgetc(file);
    read_failed = ferror(file);
    fclose(file);
    if (read_failed || trailing != EOF || input_len == 0) return 0;

    memset(&callbacks, 0, sizeof(callbacks));
    callbacks.begin_headers = fuzz_begin_headers;
    callbacks.recv_header = fuzz_recv_header;
    callbacks.end_headers = fuzz_end_headers;
    callbacks.begin_trailers = fuzz_begin_headers;
    callbacks.recv_trailer = fuzz_recv_header;
    callbacks.end_trailers = fuzz_end_headers;
    callbacks.recv_data = fuzz_recv_data;
    callbacks.end_stream = fuzz_end_stream;
    nghttp3_settings_default(&settings);
    settings.qpack_max_dtable_capacity = 0;
    settings.qpack_blocked_streams = 0;

    if (nghttp3_conn_server_new(&conn, &callbacks, &settings,
                                nghttp3_mem_default(), NULL) != 0) return 0;
    if (nghttp3_conn_bind_control_stream(conn, 3) != 0
        || nghttp3_conn_bind_qpack_streams(conn, 7, 11) != 0) {
        nghttp3_conn_del(conn);
        return 0;
    }
    nghttp3_conn_set_max_client_streams_bidi(conn, 100);

    if (fuzz_read_stream(conn, 2, control_stream, sizeof(control_stream)) != 0
        || fuzz_read_stream(conn, 6, qpack_encoder_stream,
                            sizeof(qpack_encoder_stream)) != 0
        || fuzz_read_stream(conn, 10, qpack_decoder_stream,
                            sizeof(qpack_decoder_stream)) != 0) {
        nghttp3_conn_del(conn);
        return 0;
    }

    (void)nghttp3_conn_read_stream(conn, 0, input, input_len, 1);
    nghttp3_conn_del(conn);
    return 0;
}
