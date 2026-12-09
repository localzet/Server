/*
 * Localzet Server HTTP/2 extension test fixture
 * Copyright © 2016-2026 Localzet Group. All rights reserved.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

#include <nghttp2/nghttp2.h>
#include <stdint.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>

typedef struct {
    const char *body;
    size_t body_len;
    size_t offset;
} request_body;

typedef struct {
    int status[4];
    char body[4][32];
    size_t body_len[4];
    size_t repeated_reply_headers[4];
    int grpc_status[4];
    size_t trailer_count[4];
} response_state;

static ssize_t read_body(nghttp2_session *session, int32_t stream_id, uint8_t *buffer,
                         size_t length, uint32_t *flags, nghttp2_data_source *source, void *user_data)
{
    request_body *body = (request_body *)source->ptr;
    size_t remain = body->body_len - body->offset;
    size_t count = remain < length ? remain : length;
    (void)session;
    (void)stream_id;
    (void)user_data;
    if (count > 0) {
        memcpy(buffer, body->body + body->offset, count);
        body->offset += count;
    }
    if (body->offset >= body->body_len) *flags |= NGHTTP2_DATA_FLAG_EOF;
    return (ssize_t)count;
}

static int on_header(nghttp2_session *session, const nghttp2_frame *frame,
                     const uint8_t *name, size_t name_len, const uint8_t *value,
                     size_t value_len, uint8_t flags, void *user_data)
{
    response_state *state = (response_state *)user_data;
    (void)session;
    (void)flags;
    (void)value_len;
    if (frame->headers.cat == NGHTTP2_HCAT_RESPONSE && name_len == 7 && memcmp(name, ":status", 7) == 0) {
        int index = frame->hd.stream_id == 1 ? 1 : 2;
        char status[4] = {0, 0, 0, 0};
        if (value_len == 3) {
            memcpy(status, value, 3);
            state->status[index] = atoi(status);
        }
    }
    if (frame->headers.cat == NGHTTP2_HCAT_RESPONSE && name_len == 7 && memcmp(name, "x-reply", 7) == 0) {
        int index = frame->hd.stream_id == 1 ? 1 : 2;
        state->repeated_reply_headers[index]++;
    }
    if (frame->headers.cat == NGHTTP2_HCAT_HEADERS
        && (frame->hd.flags & NGHTTP2_FLAG_END_STREAM) != 0) {
        int index = frame->hd.stream_id == 1 ? 1 : 2;
        if (name_len == 11 && memcmp(name, "grpc-status", 11) == 0 && value_len == 1) {
            state->grpc_status[index] = value[0] - '0' + 1;
        }
        if (name_len == 7 && memcmp(name, "x-final", 7) == 0) state->trailer_count[index]++;
    }
    return 0;
}

static int on_data(nghttp2_session *session, uint8_t flags, int32_t stream_id,
                   const uint8_t *data, size_t length, void *user_data)
{
    response_state *state = (response_state *)user_data;
    int index = stream_id == 1 ? 1 : 2;
    size_t remaining = sizeof(state->body[index]) - state->body_len[index];
    size_t count = length < remaining ? length : remaining;
    (void)session;
    (void)flags;
    memcpy(state->body[index] + state->body_len[index], data, count);
    state->body_len[index] += count;
    return 0;
}

static int make_client(nghttp2_session **session, nghttp2_session_callbacks **callbacks,
                       response_state *state, request_body *first, request_body *second)
{
    nghttp2_nv first_headers[] = {
        {(uint8_t *)":method", (uint8_t *)"POST", 7, 4, NGHTTP2_NV_FLAG_NONE},
        {(uint8_t *)":scheme", (uint8_t *)"https", 7, 5, NGHTTP2_NV_FLAG_NONE},
        {(uint8_t *)":authority", (uint8_t *)"example.test", 10, 12, NGHTTP2_NV_FLAG_NONE},
        {(uint8_t *)":path", (uint8_t *)"/first", 5, 6, NGHTTP2_NV_FLAG_NONE},
        {(uint8_t *)"content-length", (uint8_t *)"4", 14, 1, NGHTTP2_NV_FLAG_NONE},
        {(uint8_t *)"x-repeat", (uint8_t *)"one", 8, 3, NGHTTP2_NV_FLAG_NONE},
        {(uint8_t *)"x-repeat", (uint8_t *)"two", 8, 3, NGHTTP2_NV_FLAG_NONE},
    };
    nghttp2_nv second_headers[] = {
        {(uint8_t *)":method", (uint8_t *)"POST", 7, 4, NGHTTP2_NV_FLAG_NONE},
        {(uint8_t *)":scheme", (uint8_t *)"https", 7, 5, NGHTTP2_NV_FLAG_NONE},
        {(uint8_t *)":authority", (uint8_t *)"example.test", 10, 12, NGHTTP2_NV_FLAG_NONE},
        {(uint8_t *)":path", (uint8_t *)"/second", 5, 7, NGHTTP2_NV_FLAG_NONE},
        {(uint8_t *)"content-length", (uint8_t *)"4", 14, 1, NGHTTP2_NV_FLAG_NONE},
    };
    nghttp2_data_provider first_provider, second_provider;
    if (nghttp2_session_callbacks_new(callbacks) != 0) return 1;
    nghttp2_session_callbacks_set_on_header_callback(*callbacks, on_header);
    nghttp2_session_callbacks_set_on_data_chunk_recv_callback(*callbacks, on_data);
    if (nghttp2_session_client_new(session, *callbacks, state) != 0) return 1;
    if (nghttp2_submit_settings(*session, NGHTTP2_FLAG_NONE, NULL, 0) != 0) return 1;
    first_provider.source.ptr = first;
    first_provider.read_callback = read_body;
    second_provider.source.ptr = second;
    second_provider.read_callback = read_body;
    if (nghttp2_submit_request(*session, NULL, first_headers, sizeof(first_headers) / sizeof(first_headers[0]), &first_provider, NULL) < 0) return 1;
    if (nghttp2_submit_request(*session, NULL, second_headers, sizeof(second_headers) / sizeof(second_headers[0]), &second_provider, NULL) < 0) return 1;
    return 0;
}

static int emit_request(int reset_after)
{
    nghttp2_session *session = NULL;
    nghttp2_session_callbacks *callbacks = NULL;
    response_state state = {0};
    request_body first = {"ping", 4, 0}, second = {"pong", 4, 0};
    if (make_client(&session, &callbacks, &state, &first, &second) != 0) return 2;
    const uint8_t *data;
    ssize_t length;
    while ((length = nghttp2_session_mem_send(session, &data)) > 0) {
        if (fwrite(data, 1, (size_t)length, stdout) != (size_t)length) return 3;
    }
    if (length < 0) return 4;
    if (reset_after && nghttp2_submit_rst_stream(session, NGHTTP2_FLAG_NONE, 1, NGHTTP2_CANCEL) != 0) return 5;
    if (reset_after) {
        while ((length = nghttp2_session_mem_send(session, &data)) > 0) {
            if (fwrite(data, 1, (size_t)length, stdout) != (size_t)length) return 6;
        }
        if (length < 0) return 7;
    }
    nghttp2_session_del(session);
    nghttp2_session_callbacks_del(callbacks);
    return 0;
}

static int emit_te_request(const char *value)
{
    nghttp2_session *session = NULL;
    nghttp2_session_callbacks *callbacks = NULL;
    response_state state = {0};
    nghttp2_nv headers[] = {
        {(uint8_t *)":method", (uint8_t *)"GET", 7, 3, NGHTTP2_NV_FLAG_NONE},
        {(uint8_t *)":scheme", (uint8_t *)"https", 7, 5, NGHTTP2_NV_FLAG_NONE},
        {(uint8_t *)":authority", (uint8_t *)"example.test", 10, 12, NGHTTP2_NV_FLAG_NONE},
        {(uint8_t *)":path", (uint8_t *)"/te", 5, 3, NGHTTP2_NV_FLAG_NONE},
        {(uint8_t *)"te", (uint8_t *)value, 2, 0, NGHTTP2_NV_FLAG_NONE},
    };
    const uint8_t *data;
    ssize_t length;
    headers[4].valuelen = strlen(value);
    if (nghttp2_session_callbacks_new(&callbacks) != 0) return 2;
    if (nghttp2_session_client_new(&session, callbacks, &state) != 0) return 3;
    if (nghttp2_submit_settings(session, NGHTTP2_FLAG_NONE, NULL, 0) != 0) return 4;
    if (nghttp2_submit_request(session, NULL, headers, sizeof(headers) / sizeof(headers[0]), NULL, NULL) < 0) return 5;
    while ((length = nghttp2_session_mem_send(session, &data)) > 0) {
        if (fwrite(data, 1, (size_t)length, stdout) != (size_t)length) return 6;
    }
    nghttp2_session_del(session);
    nghttp2_session_callbacks_del(callbacks);
    return length < 0 ? 7 : 0;
}

static int verify_response(const char *path)
{
    FILE *file;
    long file_size;
    uint8_t *data;
    nghttp2_session *session = NULL;
    nghttp2_session_callbacks *callbacks = NULL;
    response_state state = {0};
    request_body first = {"ping", 4, 0}, second = {"pong", 4, 0};
    if (make_client(&session, &callbacks, &state, &first, &second) != 0) return 2;
    const uint8_t *outbound;
    while (nghttp2_session_mem_send(session, &outbound) > 0) {
    }
    file = fopen(path, "rb");
    if (file == NULL || fseek(file, 0, SEEK_END) != 0 || (file_size = ftell(file)) < 0 || fseek(file, 0, SEEK_SET) != 0) return 3;
    data = malloc((size_t)file_size);
    if (data == NULL || fread(data, 1, (size_t)file_size, file) != (size_t)file_size) return 4;
    fclose(file);
    ssize_t consumed = nghttp2_session_mem_recv(session, data, (size_t)file_size);
    free(data);
    if (consumed != file_size) return 5;
    int ok = state.status[1] == 201 && state.status[2] == 202 &&
        state.body_len[1] == 2 && memcmp(state.body[1], "ok", 2) == 0 &&
        state.body_len[2] == 0 &&
        state.repeated_reply_headers[1] == 2 &&
        state.grpc_status[1] == 1 && state.grpc_status[2] == 8 &&
        state.trailer_count[1] == 2;
    if (!ok) {
        fprintf(stderr, "statuses=%d,%d bodies=%zu/%.*s,%zu/%.*s repeated=%zu\n",
                state.status[1], state.status[2], state.body_len[1], (int)state.body_len[1], state.body[1],
                state.body_len[2], (int)state.body_len[2], state.body[2], state.repeated_reply_headers[1]);
    }
    nghttp2_session_del(session);
    nghttp2_session_callbacks_del(callbacks);
    return ok ? 0 : 6;
}

int main(int argc, char **argv)
{
    if (argc == 2 && strcmp(argv[1], "request") == 0) return emit_request(0);
    if (argc == 2 && strcmp(argv[1], "reset") == 0) return emit_request(1);
    if (argc == 2 && strcmp(argv[1], "te-invalid") == 0) return emit_te_request("gzip");
    if (argc == 2 && strcmp(argv[1], "te-valid") == 0) return emit_te_request("trailers");
    if (argc == 2 && strcmp(argv[1], "te-mixed-case") == 0) return emit_te_request("Trailers");
    if (argc == 3 && strcmp(argv[1], "verify") == 0) return verify_response(argv[2]);
    return 64;
}
