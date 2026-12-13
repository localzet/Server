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
    size_t goaway_count;
    int32_t last_stream_id[4];
    uint32_t error_code[4];
    size_t stream_trailer_count;
    char stream_trailer[32];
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
        int index = frame->hd.stream_id == 1 ? 1 : (frame->hd.stream_id == 3 ? 2 : 3);
        char status[4] = {0, 0, 0, 0};
        if (value_len == 3) {
            memcpy(status, value, 3);
            state->status[index] = atoi(status);
        }
    }
    if (frame->headers.cat == NGHTTP2_HCAT_RESPONSE && name_len == 7 && memcmp(name, "x-reply", 7) == 0) {
        int index = frame->hd.stream_id == 1 ? 1 : (frame->hd.stream_id == 3 ? 2 : 3);
        state->repeated_reply_headers[index]++;
    }
    if (frame->headers.cat == NGHTTP2_HCAT_HEADERS
        && (frame->hd.flags & NGHTTP2_FLAG_END_STREAM) != 0) {
        int index = frame->hd.stream_id == 1 ? 1 : (frame->hd.stream_id == 3 ? 2 : 3);
        if (name_len == 11 && memcmp(name, "grpc-status", 11) == 0 && value_len == 1) {
            state->grpc_status[index] = value[0] - '0' + 1;
        }
        if (name_len == 7 && memcmp(name, "x-final", 7) == 0) state->trailer_count[index]++;
        if (frame->hd.stream_id == 1 && name_len == 8 && memcmp(name, "x-stream", 8) == 0) {
            state->stream_trailer_count++;
            size_t copy = value_len < sizeof(state->stream_trailer) - 1 ? value_len : sizeof(state->stream_trailer) - 1;
            memcpy(state->stream_trailer, value, copy);
            state->stream_trailer[copy] = '\0';
        }
    }
    return 0;
}

static int on_data(nghttp2_session *session, uint8_t flags, int32_t stream_id,
                   const uint8_t *data, size_t length, void *user_data)
{
    response_state *state = (response_state *)user_data;
    int index = stream_id == 1 ? 1 : (stream_id == 3 ? 2 : 3);
    size_t remaining = sizeof(state->body[index]) - state->body_len[index];
    size_t count = length < remaining ? length : remaining;
    (void)session;
    (void)flags;
    memcpy(state->body[index] + state->body_len[index], data, count);
    state->body_len[index] += count;
    return 0;
}

static int on_frame_recv(nghttp2_session *session, const nghttp2_frame *frame, void *user_data)
{
    response_state *state = (response_state *)user_data;
    (void)session;
    if (frame->hd.type == NGHTTP2_GOAWAY && state->goaway_count < 4) {
        state->last_stream_id[state->goaway_count] = frame->goaway.last_stream_id;
        state->error_code[state->goaway_count] = frame->goaway.error_code;
        state->goaway_count++;
    }
    return 0;
}

static int make_client(nghttp2_session **session, nghttp2_session_callbacks **callbacks,
                       response_state *state, request_body *first, request_body *second,
                       int include_late_stream)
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
    nghttp2_nv late_headers[] = {
        {(uint8_t *)":method", (uint8_t *)"GET", 7, 3, NGHTTP2_NV_FLAG_NONE},
        {(uint8_t *)":scheme", (uint8_t *)"https", 7, 5, NGHTTP2_NV_FLAG_NONE},
        {(uint8_t *)":authority", (uint8_t *)"example.test", 10, 12, NGHTTP2_NV_FLAG_NONE},
        {(uint8_t *)":path", (uint8_t *)"/late", 5, 5, NGHTTP2_NV_FLAG_NONE},
    };
    nghttp2_nv refused_headers[] = {
        {(uint8_t *)":method", (uint8_t *)"GET", 7, 3, NGHTTP2_NV_FLAG_NONE},
        {(uint8_t *)":scheme", (uint8_t *)"https", 7, 5, NGHTTP2_NV_FLAG_NONE},
        {(uint8_t *)":authority", (uint8_t *)"example.test", 10, 12, NGHTTP2_NV_FLAG_NONE},
        {(uint8_t *)":path", (uint8_t *)"/refused", 5, 8, NGHTTP2_NV_FLAG_NONE},
    };
    nghttp2_data_provider first_provider, second_provider;
    if (nghttp2_session_callbacks_new(callbacks) != 0) return 1;
    nghttp2_session_callbacks_set_on_header_callback(*callbacks, on_header);
    nghttp2_session_callbacks_set_on_data_chunk_recv_callback(*callbacks, on_data);
    nghttp2_session_callbacks_set_on_frame_recv_callback(*callbacks, on_frame_recv);
    if (nghttp2_session_client_new(session, *callbacks, state) != 0) return 1;
    if (nghttp2_submit_settings(*session, NGHTTP2_FLAG_NONE, NULL, 0) != 0) return 1;
    first_provider.source.ptr = first;
    first_provider.read_callback = read_body;
    second_provider.source.ptr = second;
    second_provider.read_callback = read_body;
    if (nghttp2_submit_request(*session, NULL, first_headers, sizeof(first_headers) / sizeof(first_headers[0]), &first_provider, NULL) < 0) return 1;
    if (nghttp2_submit_request(*session, NULL, second_headers, sizeof(second_headers) / sizeof(second_headers[0]), &second_provider, NULL) < 0) return 1;
    if (include_late_stream && nghttp2_submit_request(*session, NULL, late_headers,
            sizeof(late_headers) / sizeof(late_headers[0]), NULL, NULL) < 0) return 1;
    if (include_late_stream && nghttp2_submit_request(*session, NULL, refused_headers,
            sizeof(refused_headers) / sizeof(refused_headers[0]), NULL, NULL) < 0) return 1;
    return 0;
}

static int emit_request(int reset_after)
{
    nghttp2_session *session = NULL;
    nghttp2_session_callbacks *callbacks = NULL;
    response_state state = {0};
    request_body first = {"ping", 4, 0}, second = {"pong", 4, 0};
    if (make_client(&session, &callbacks, &state, &first, &second, 0) != 0) return 2;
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

static int emit_split_request(const char *base_path, const char *late_path, const char *refused_path)
{
    nghttp2_session *session = NULL;
    nghttp2_session_callbacks *callbacks = NULL;
    response_state state = {0};
    request_body first = {"ping", 4, 0}, second = {"pong", 4, 0};
    nghttp2_nv late_headers[] = {
        {(uint8_t *)":method", (uint8_t *)"GET", 7, 3, NGHTTP2_NV_FLAG_NONE},
        {(uint8_t *)":scheme", (uint8_t *)"https", 7, 5, NGHTTP2_NV_FLAG_NONE},
        {(uint8_t *)":authority", (uint8_t *)"example.test", 10, 12, NGHTTP2_NV_FLAG_NONE},
        {(uint8_t *)":path", (uint8_t *)"/late", 5, 5, NGHTTP2_NV_FLAG_NONE},
    };
    nghttp2_nv refused_headers[] = {
        {(uint8_t *)":method", (uint8_t *)"GET", 7, 3, NGHTTP2_NV_FLAG_NONE},
        {(uint8_t *)":scheme", (uint8_t *)"https", 7, 5, NGHTTP2_NV_FLAG_NONE},
        {(uint8_t *)":authority", (uint8_t *)"example.test", 10, 12, NGHTTP2_NV_FLAG_NONE},
        {(uint8_t *)":path", (uint8_t *)"/refused", 5, 8, NGHTTP2_NV_FLAG_NONE},
    };
    FILE *base = NULL, *late = NULL;
    const uint8_t *data;
    ssize_t length;
    if (make_client(&session, &callbacks, &state, &first, &second, 0) != 0) return 2;
    base = fopen(base_path, "wb");
    if (base == NULL) return 3;
    while ((length = nghttp2_session_mem_send(session, &data)) > 0) {
        if (fwrite(data, 1, (size_t)length, base) != (size_t)length) return 4;
    }
    fclose(base);
    if (length < 0 || nghttp2_submit_request(session, NULL, late_headers,
            sizeof(late_headers) / sizeof(late_headers[0]), NULL, NULL) < 0) return 5;
    late = fopen(late_path, "wb");
    if (late == NULL) return 6;
    while ((length = nghttp2_session_mem_send(session, &data)) > 0) {
        if (fwrite(data, 1, (size_t)length, late) != (size_t)length) return 7;
    }
    fclose(late);
    if (length < 0 || nghttp2_submit_request(session, NULL, refused_headers,
            sizeof(refused_headers) / sizeof(refused_headers[0]), NULL, NULL) < 0) return 9;
    late = fopen(refused_path, "wb");
    if (late == NULL) return 10;
    while ((length = nghttp2_session_mem_send(session, &data)) > 0) {
        if (fwrite(data, 1, (size_t)length, late) != (size_t)length) return 11;
    }
    fclose(late);
    nghttp2_session_del(session);
    nghttp2_session_callbacks_del(callbacks);
    return length < 0 ? 12 : 0;
}

static int emit_stream_request(const char *headers_path, const char *body_path, size_t body_length, size_t declared_length)
{
    nghttp2_session *session = NULL;
    nghttp2_session_callbacks *callbacks = NULL;
    response_state state = {0};
    char *body = malloc(body_length == 0 ? 1 : body_length);
    char length_value[32];
    request_body source;
    nghttp2_data_provider provider;
    nghttp2_nv headers[5];
    FILE *wire_file = NULL, *headers_file = NULL, *body_file = NULL;
    long wire_length;
    uint8_t *wire = NULL;
    const uint8_t *data;
    ssize_t count;
    if (body == NULL) return 2;
    memset(body, 'x', body_length);
    snprintf(length_value, sizeof(length_value), "%zu", declared_length);
    source.body = body;
    source.body_len = body_length;
    source.offset = 0;
    headers[0] = (nghttp2_nv){(uint8_t *)":method", (uint8_t *)"POST", 7, 4, NGHTTP2_NV_FLAG_NONE};
    headers[1] = (nghttp2_nv){(uint8_t *)":scheme", (uint8_t *)"https", 7, 5, NGHTTP2_NV_FLAG_NONE};
    headers[2] = (nghttp2_nv){(uint8_t *)":authority", (uint8_t *)"example.test", 10, 12, NGHTTP2_NV_FLAG_NONE};
    headers[3] = (nghttp2_nv){(uint8_t *)":path", (uint8_t *)"/stream", 5, 7, NGHTTP2_NV_FLAG_NONE};
    headers[4] = (nghttp2_nv){(uint8_t *)"content-length", (uint8_t *)length_value, 14, strlen(length_value), NGHTTP2_NV_FLAG_NONE};
    if (nghttp2_session_callbacks_new(&callbacks) != 0 || nghttp2_session_client_new(&session, callbacks, &state) != 0) return 3;
    if (nghttp2_submit_settings(session, NGHTTP2_FLAG_NONE, NULL, 0) != 0) return 4;
    provider.source.ptr = &source;
    provider.read_callback = read_body;
    if (nghttp2_submit_request(session, NULL, headers, 5, &provider, NULL) < 0) return 5;
    wire_file = tmpfile();
    if (wire_file == NULL) return 6;
    while ((count = nghttp2_session_mem_send(session, &data)) > 0) {
        if (fwrite(data, 1, (size_t)count, wire_file) != (size_t)count) return 7;
    }
    if (count < 0 || fflush(wire_file) != 0 || fseek(wire_file, 0, SEEK_END) != 0 ||
        (wire_length = ftell(wire_file)) < 24 || fseek(wire_file, 0, SEEK_SET) != 0) return 8;
    wire = malloc((size_t)wire_length);
    if (wire == NULL || fread(wire, 1, (size_t)wire_length, wire_file) != (size_t)wire_length) return 9;
    headers_file = fopen(headers_path, "wb");
    body_file = fopen(body_path, "wb");
    if (headers_file == NULL || body_file == NULL || fwrite(wire, 1, 24, headers_file) != 24) return 10;
    size_t offset = 24;
    while (offset + 9 <= (size_t)wire_length) {
        size_t frame_length = ((size_t)wire[offset] << 16) | ((size_t)wire[offset + 1] << 8) | wire[offset + 2];
        size_t total = 9 + frame_length;
        if (offset + total > (size_t)wire_length) return 11;
        uint8_t type = wire[offset + 3];
        uint32_t stream_id = ((uint32_t)(wire[offset + 5] & 0x7f) << 24) |
            ((uint32_t)wire[offset + 6] << 16) | ((uint32_t)wire[offset + 7] << 8) | wire[offset + 8];
        FILE *target = type == NGHTTP2_DATA && stream_id == 1 ? body_file : headers_file;
        if (fwrite(wire + offset, 1, total, target) != total) return 12;
        offset += total;
    }
    fclose(headers_file);
    fclose(body_file);
    fclose(wire_file);
    free(wire);
    free(body);
    nghttp2_session_del(session);
    nghttp2_session_callbacks_del(callbacks);
    return 0;
}

static int emit_close_requests(const char *headers_path, const char *reset_path, size_t count)
{
    nghttp2_session *session = NULL;
    nghttp2_session_callbacks *callbacks = NULL;
    response_state state = {0};
    int32_t *stream_ids = malloc(count * sizeof(*stream_ids));
    nghttp2_nv headers[] = {
        {(uint8_t *)":method", (uint8_t *)"GET", 7, 3, NGHTTP2_NV_FLAG_NONE},
        {(uint8_t *)":scheme", (uint8_t *)"https", 7, 5, NGHTTP2_NV_FLAG_NONE},
        {(uint8_t *)":authority", (uint8_t *)"example.test", 10, 12, NGHTTP2_NV_FLAG_NONE},
        {(uint8_t *)":path", (uint8_t *)"/close/0", 5, 8, NGHTTP2_NV_FLAG_NONE},
    };
    FILE *file;
    const uint8_t *data;
    ssize_t length;
    if (stream_ids == NULL || nghttp2_session_callbacks_new(&callbacks) != 0 ||
        nghttp2_session_client_new(&session, callbacks, &state) != 0) return 2;
    if (nghttp2_submit_settings(session, NGHTTP2_FLAG_NONE, NULL, 0) != 0) return 3;
    for (size_t i = 0; i < count; i++) {
        char path[32];
        int path_length = snprintf(path, sizeof(path), "/close/%zu", i);
        if (path_length < 0 || (size_t)path_length >= sizeof(path)) return 4;
        headers[3].value = (uint8_t *)path;
        headers[3].valuelen = (size_t)path_length;
        stream_ids[i] = nghttp2_submit_request(session, NULL, headers, 4, NULL, NULL);
        if (stream_ids[i] < 0) return 5;
    }
    file = fopen(headers_path, "wb");
    if (file == NULL) return 6;
    while ((length = nghttp2_session_mem_send(session, &data)) > 0) {
        if (fwrite(data, 1, (size_t)length, file) != (size_t)length) return 7;
    }
    fclose(file);
    if (length < 0) return 8;
    for (size_t i = 0; i < count; i++) {
        if (nghttp2_submit_rst_stream(session, NGHTTP2_FLAG_NONE, stream_ids[i], NGHTTP2_CANCEL) != 0) return 9;
    }
    file = fopen(reset_path, "wb");
    if (file == NULL) return 10;
    while ((length = nghttp2_session_mem_send(session, &data)) > 0) {
        if (fwrite(data, 1, (size_t)length, file) != (size_t)length) return 11;
    }
    fclose(file);
    free(stream_ids);
    nghttp2_session_del(session);
    nghttp2_session_callbacks_del(callbacks);
    return length < 0 ? 12 : 0;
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

static int verify_response(const char *path, int expect_late_response)
{
    FILE *file;
    long file_size;
    uint8_t *data;
    nghttp2_session *session = NULL;
    nghttp2_session_callbacks *callbacks = NULL;
    response_state state = {0};
    request_body first = {"ping", 4, 0}, second = {"pong", 4, 0};
    if (make_client(&session, &callbacks, &state, &first, &second, expect_late_response) != 0) return 2;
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
    if (expect_late_response) {
        ok = ok && state.status[3] == 203 && state.body_len[3] == 4 && memcmp(state.body[3], "race", 4) == 0;
    }
    if (!ok) {
        fprintf(stderr, "statuses=%d,%d bodies=%zu/%.*s,%zu/%.*s repeated=%zu\n",
                state.status[1], state.status[2], state.body_len[1], (int)state.body_len[1], state.body[1],
                state.body_len[2], (int)state.body_len[2], state.body[2], state.repeated_reply_headers[1]);
    }
    nghttp2_session_del(session);
    nghttp2_session_callbacks_del(callbacks);
    return ok ? 0 : 6;
}

static int verify_stream_response(const char *path, const char *expected_body)
{
    FILE *file;
    long file_size;
    uint8_t *data;
    nghttp2_session *session = NULL;
    nghttp2_session_callbacks *callbacks = NULL;
    response_state state = {0};
    request_body first = {"ping", 4, 0}, second = {"pong", 4, 0};
    const uint8_t *outbound;
    if (make_client(&session, &callbacks, &state, &first, &second, 0) != 0) return 2;
    while (nghttp2_session_mem_send(session, &outbound) > 0) {
    }
    file = fopen(path, "rb");
    if (file == NULL || fseek(file, 0, SEEK_END) != 0 || (file_size = ftell(file)) < 0 || fseek(file, 0, SEEK_SET) != 0) return 3;
    data = malloc((size_t)file_size);
    if (data == NULL || fread(data, 1, (size_t)file_size, file) != (size_t)file_size) return 4;
    fclose(file);
    ssize_t consumed = nghttp2_session_mem_recv(session, data, (size_t)file_size);
    free(data);
    size_t expected_len = strlen(expected_body);
    int ok = consumed == file_size && state.status[1] == 206 && state.body_len[1] == expected_len &&
        memcmp(state.body[1], expected_body, expected_len) == 0 && state.stream_trailer_count == 1 &&
        strcmp(state.stream_trailer, "done") == 0;
    if (!ok) {
        fprintf(stderr, "stream status=%d body=%zu/%.*s trailer=%s count=%zu\n", state.status[1],
                state.body_len[1], (int)state.body_len[1], state.body[1], state.stream_trailer, state.stream_trailer_count);
    }
    nghttp2_session_del(session);
    nghttp2_session_callbacks_del(callbacks);
    return ok ? 0 : 5;
}

static int verify_goaway(const char *path, size_t expected_count, int32_t expected_last_stream_id)
{
    FILE *file;
    long file_size;
    uint8_t *data;
    nghttp2_session *session = NULL;
    nghttp2_session_callbacks *callbacks = NULL;
    response_state state = {0};
    request_body first = {"ping", 4, 0}, second = {"pong", 4, 0};
    const uint8_t *outbound;
    if (make_client(&session, &callbacks, &state, &first, &second, 1) != 0) return 2;
    while (nghttp2_session_mem_send(session, &outbound) > 0) {
    }

    file = fopen(path, "rb");
    if (file == NULL || fseek(file, 0, SEEK_END) != 0 || (file_size = ftell(file)) < 0 || fseek(file, 0, SEEK_SET) != 0) return 6;
    data = malloc((size_t)file_size);
    if (data == NULL || fread(data, 1, (size_t)file_size, file) != (size_t)file_size) return 7;
    fclose(file);
    ssize_t consumed = nghttp2_session_mem_recv(session, data, (size_t)file_size);
    free(data);
    int ok = consumed == file_size && state.goaway_count == expected_count && state.goaway_count > 0 &&
        state.last_stream_id[0] == INT32_MAX &&
        state.last_stream_id[state.goaway_count - 1] == expected_last_stream_id;
    for (size_t i = 0; i < state.goaway_count && i < 4; i++) {
        if (state.error_code[i] != NGHTTP2_NO_ERROR) ok = 0;
    }
    if (!ok) {
        fprintf(stderr, "GOAWAY count=%zu expected=%zu last=%d expected_last=%d\n",
                state.goaway_count, expected_count, state.goaway_count > 0 ? state.last_stream_id[state.goaway_count - 1] : -1,
                expected_last_stream_id);
    }
    nghttp2_session_del(session);
    nghttp2_session_callbacks_del(callbacks);
    return ok ? 0 : 8;
}

int main(int argc, char **argv)
{
    if (argc == 2 && strcmp(argv[1], "request") == 0) return emit_request(0);
    if (argc == 2 && strcmp(argv[1], "reset") == 0) return emit_request(1);
    if (argc == 5 && strcmp(argv[1], "request-split") == 0) return emit_split_request(argv[2], argv[3], argv[4]);
    if (argc == 6 && strcmp(argv[1], "stream-request") == 0) return emit_stream_request(argv[2], argv[3],
        (size_t)strtoul(argv[4], NULL, 10), (size_t)strtoul(argv[5], NULL, 10));
    if (argc == 5 && strcmp(argv[1], "close-requests") == 0) return emit_close_requests(argv[2], argv[3],
        (size_t)strtoul(argv[4], NULL, 10));
    if (argc == 2 && strcmp(argv[1], "te-invalid") == 0) return emit_te_request("gzip");
    if (argc == 2 && strcmp(argv[1], "te-valid") == 0) return emit_te_request("trailers");
    if (argc == 2 && strcmp(argv[1], "te-mixed-case") == 0) return emit_te_request("Trailers");
    if (argc == 3 && strcmp(argv[1], "verify") == 0) return verify_response(argv[2], 0);
    if (argc == 3 && strcmp(argv[1], "verify-drain") == 0) return verify_response(argv[2], 1);
    if (argc == 4 && strcmp(argv[1], "verify-stream") == 0) return verify_stream_response(argv[2], argv[3]);
    if (argc == 5 && strcmp(argv[1], "verify-goaway") == 0) {
        return verify_goaway(argv[2], (size_t)strtoul(argv[3], NULL, 10), (int32_t)strtol(argv[4], NULL, 10));
    }
    return 64;
}
