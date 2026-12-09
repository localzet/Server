/*
 * Localzet Server HTTP/2 extension
 * Copyright © 2016-2026 Localzet Group. All rights reserved.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

#ifdef HAVE_CONFIG_H
# include "config.h"
#endif

#include "php.h"
#include "php_localzet_http2.h"
#include "Zend/zend_exceptions.h"
#include "Zend/zend_smart_str.h"
#include "ext/spl/spl_exceptions.h"
#include <nghttp2/nghttp2.h>
#include <stdint.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>

#define H2_DEFAULT_MAX_HEADER_BYTES (64U * 1024U)
#define H2_DEFAULT_MAX_BODY_BYTES (10U * 1024U * 1024U)
#define H2_DEFAULT_MAX_STREAMS 100U
#define H2_DEFAULT_MAX_BUFFERED_BYTES (32U * 1024U * 1024U)
#define H2_DEFAULT_MAX_OUTPUT_BYTES (16U * 1024U * 1024U)
#define H2_DEFAULT_MAX_INPUT_BYTES (64U * 1024U)
#define H2_HARD_MAX_LIMIT (64U * 1024U * 1024U)
#define H2_MAX_CONCURRENT_STREAM_LIMIT 10000U
#define H2_MAX_HEADER_FIELDS 256U

typedef struct _h2_header {
    char *name;
    size_t name_len;
    char *value;
    size_t value_len;
    struct _h2_header *next;
} h2_header;

typedef struct _h2_stream {
    int32_t id;
    char *method;
    size_t method_len;
    char *scheme;
    size_t scheme_len;
    char *authority;
    size_t authority_len;
    char *path;
    size_t path_len;
    char *body;
    size_t body_len;
    size_t body_cap;
    size_t header_bytes;
    size_t header_count;
    size_t request_bytes;
    size_t response_offset;
    char *response_body;
    size_t response_len;
    size_t response_alloc_bytes;
    nghttp2_nv *response_trailers;
    size_t response_trailer_count;
    size_t response_trailer_bytes;
    h2_header *headers;
    h2_header *headers_tail;
    h2_header *trailers;
    h2_header *trailers_tail;
    zend_bool in_trailers;
    zend_bool regular_headers_seen;
    unsigned char pseudo_seen;
    zend_bool request_complete;
    zend_bool request_delivered;
    zend_bool rejected;
    zend_bool response_submitted;
    struct _h2_stream *next;
} h2_stream;

typedef struct _h2_session {
    nghttp2_session *session;
    h2_stream *streams;
    size_t active_streams;
    size_t buffered_bytes;
    size_t max_header_bytes;
    size_t max_body_bytes;
    size_t max_streams;
    size_t max_buffered_bytes;
    size_t max_output_bytes;
    size_t max_input_bytes;
    unsigned char *output;
    size_t output_len;
    size_t output_offset;
    zend_bool closed;
    zend_object std;
} h2_session;

static zend_class_entry *http2_session_ce;
static zend_object_handlers http2_session_handlers;
static int h2_valid_header_name(const char *name, size_t length);
static int h2_forbidden_header(const char *name, size_t length);
static int h2_valid_header_value(const char *value, size_t length);

static int h2_parse_content_length(const char *value, size_t length, size_t *parsed)
{
    size_t result = 0;
    size_t i;
    if (length == 0) return 0;
    for (i = 0; i < length; i++) {
        unsigned char c = (unsigned char)value[i];
        if (c < '0' || c > '9' || result > (SIZE_MAX - (size_t)(c - '0')) / 10) return 0;
        result = result * 10 + (size_t)(c - '0');
    }
    *parsed = result;
    return 1;
}

static int h2_ascii_equal_ignore_case(const char *left, const char *right, size_t length)
{
    size_t i;
    for (i = 0; i < length; i++) {
        unsigned char a = (unsigned char)left[i];
        unsigned char b = (unsigned char)right[i];
        if (a >= 'A' && a <= 'Z') a = (unsigned char)(a + ('a' - 'A'));
        if (b >= 'A' && b <= 'Z') b = (unsigned char)(b + ('a' - 'A'));
        if (a != b) return 0;
    }
    return 1;
}

static int h2_valid_scheme(const char *scheme, size_t length)
{
    size_t i;
    if (length == 0) return 0;
    for (i = 0; i < length; i++) {
        unsigned char c = (unsigned char)scheme[i];
        if (!((c >= 'a' && c <= 'z') || (c >= 'A' && c <= 'Z') ||
              (c >= '0' && c <= '9') || c == '+' || c == '.' || c == '-')) return 0;
    }
    return 1;
}

static int h2_valid_method(const char *method, size_t length)
{
    size_t i;
    if (length == 0) return 0;
    for (i = 0; i < length; i++) {
        unsigned char c = (unsigned char)method[i];
        if (!((c >= 'a' && c <= 'z') || (c >= 'A' && c <= 'Z') ||
              (c >= '0' && c <= '9') || c == '!' || c == '#' || c == '$' || c == '%' ||
              c == '&' || c == '\'' || c == '*' || c == '+' || c == '-' || c == '.' ||
              c == '^' || c == '_' || c == '`' || c == '|' || c == '~')) return 0;
    }
    return 1;
}

static int h2_valid_authority(const char *authority, size_t length)
{
    size_t i;
    if (length == 0) return 0;
    for (i = 0; i < length; i++) {
        unsigned char c = (unsigned char)authority[i];
        if (c <= 0x20 || c >= 0x7f || c == '#' || c == '/' || c == '?' || c == '@' || c == '\\') return 0;
    }
    return 1;
}

static int h2_valid_path(const h2_stream *stream)
{
    size_t i;
    if (stream->path == NULL || stream->path_len == 0) return 0;
    if (stream->path_len == 1 && stream->path[0] == '*') {
        return stream->method_len == 7 && memcmp(stream->method, "OPTIONS", 7) == 0;
    }
    if (stream->path[0] != '/') return 0;
    for (i = 0; i < stream->path_len; i++) {
        unsigned char c = (unsigned char)stream->path[i];
        if (c <= 0x20 || c == 0x7f || c == '#') return 0;
    }
    return 1;
}

static int h2_add_header_size(size_t *total, size_t name_len, size_t value_len, size_t limit)
{
    size_t added;
    if (value_len > SIZE_MAX - 2 || name_len > SIZE_MAX - value_len - 2) return 0;
    added = name_len + value_len + 2;
    if (*total > limit || added > limit - *total) return 0;
    *total += added;
    return 1;
}

static inline h2_session *h2_session_from_obj(zend_object *object)
{
    return (h2_session *)((char *)object - XtOffsetOf(h2_session, std));
}

#define Z_H2_SESSION_P(zv) h2_session_from_obj(Z_OBJ_P((zv)))

static void h2_throw(const char *message)
{
    zend_throw_exception(spl_ce_RuntimeException, message, 0);
}

static char *h2_memdup(const char *value, size_t length)
{
    char *copy = emalloc(length + 1);
    if (length > 0) {
        memcpy(copy, value, length);
    }
    copy[length] = '\0';
    return copy;
}

static void h2_free_headers(h2_header *header)
{
    while (header != NULL) {
        h2_header *next = header->next;
        efree(header->name);
        efree(header->value);
        efree(header);
        header = next;
    }
}

/* nghttp2 копирует trailer fields при submit; до этого владеет ими поток. */
static void h2_free_response_trailers(h2_session *owner, h2_stream *stream)
{
    size_t i;
    for (i = 0; i < stream->response_trailer_count; i++) {
        efree(stream->response_trailers[i].name);
        efree(stream->response_trailers[i].value);
    }
    if (stream->response_trailers != NULL) efree(stream->response_trailers);
    stream->response_trailers = NULL;
    stream->response_trailer_count = 0;
    owner->buffered_bytes -= stream->response_trailer_bytes;
    stream->response_trailer_bytes = 0;
}

static void h2_free_stream(h2_session *owner, h2_stream *stream)
{
    h2_stream **cursor = &owner->streams;
    while (*cursor != NULL && *cursor != stream) {
        cursor = &(*cursor)->next;
    }
    if (*cursor == stream) {
        *cursor = stream->next;
        if (owner->active_streams > 0) {
            owner->active_streams--;
        }
    }
    if (owner->buffered_bytes >= stream->request_bytes) {
        owner->buffered_bytes -= stream->request_bytes;
    } else {
        owner->buffered_bytes = 0;
    }
    if (owner->buffered_bytes >= stream->response_alloc_bytes) {
        owner->buffered_bytes -= stream->response_alloc_bytes;
    } else {
        owner->buffered_bytes = 0;
    }
    if (stream->method != NULL) efree(stream->method);
    if (stream->scheme != NULL) efree(stream->scheme);
    if (stream->authority != NULL) efree(stream->authority);
    if (stream->path != NULL) efree(stream->path);
    if (stream->body != NULL) efree(stream->body);
    if (stream->response_body != NULL) efree(stream->response_body);
    h2_free_headers(stream->headers);
    h2_free_headers(stream->trailers);
    h2_free_response_trailers(owner, stream);
    efree(stream);
}

static h2_stream *h2_find_stream(h2_session *owner, int32_t stream_id)
{
    h2_stream *stream = owner->streams;
    while (stream != NULL) {
        if (stream->id == stream_id) {
            return stream;
        }
        stream = stream->next;
    }
    return NULL;
}

static void h2_replace_field(char **field, size_t *field_len, const uint8_t *value, size_t value_len)
{
    if (*field != NULL) {
        efree(*field);
    }
    *field = h2_memdup((const char *)value, value_len);
    *field_len = value_len;
}

static void h2_reset_stream(h2_session *owner, h2_stream *stream, uint32_t error_code)
{
    if (stream == NULL || stream->rejected) {
        return;
    }
    stream->rejected = 1;
    nghttp2_submit_rst_stream(owner->session, NGHTTP2_FLAG_NONE, stream->id, error_code);
}

static int h2_on_begin_headers(nghttp2_session *session, const nghttp2_frame *frame, void *user_data)
{
    h2_session *owner = (h2_session *)user_data;
    h2_stream *stream;

    if (frame->hd.type != NGHTTP2_HEADERS) {
        return 0;
    }
    stream = h2_find_stream(owner, frame->hd.stream_id);
    if (stream == NULL) {
        if (frame->headers.cat != NGHTTP2_HCAT_REQUEST) {
            return 0;
        }
        if (owner->active_streams >= owner->max_streams) {
            nghttp2_submit_rst_stream(session, NGHTTP2_FLAG_NONE, frame->hd.stream_id, NGHTTP2_ENHANCE_YOUR_CALM);
            return 0;
        }
        stream = ecalloc(1, sizeof(*stream));
        stream->id = frame->hd.stream_id;
        stream->next = owner->streams;
        owner->streams = stream;
        owner->active_streams++;
    } else if (frame->headers.cat == NGHTTP2_HCAT_HEADERS || stream->request_complete) {
        stream->in_trailers = 1;
    }
    return 0;
}

static int h2_on_header(nghttp2_session *session, const nghttp2_frame *frame,
                        const uint8_t *name, size_t name_len,
                        const uint8_t *value, size_t value_len,
                        uint8_t flags, void *user_data)
{
    h2_session *owner = (h2_session *)user_data;
    h2_stream *stream = h2_find_stream(owner, frame->hd.stream_id);
    size_t added;
    h2_header **head;
    h2_header **tail;

    if (stream == NULL || stream->rejected) {
        return 0;
    }
    if (!h2_valid_header_value((const char *)value, value_len)) {
        h2_reset_stream(owner, stream, NGHTTP2_PROTOCOL_ERROR);
        return 0;
    }
    if (name_len > SIZE_MAX - value_len) {
        h2_reset_stream(owner, stream, NGHTTP2_ENHANCE_YOUR_CALM);
        return 0;
    }
    if (stream->header_count >= H2_MAX_HEADER_FIELDS) {
        h2_reset_stream(owner, stream, NGHTTP2_ENHANCE_YOUR_CALM);
        return 0;
    }
    added = name_len + value_len;
    if (added > owner->max_header_bytes - (stream->header_bytes > owner->max_header_bytes ? owner->max_header_bytes : stream->header_bytes)) {
        h2_reset_stream(owner, stream, NGHTTP2_ENHANCE_YOUR_CALM);
        return 0;
    }
    if (value_len > SIZE_MAX - 2 || name_len > SIZE_MAX - value_len - 2 ||
        sizeof(h2_header) > SIZE_MAX - name_len - value_len - 2) {
        h2_reset_stream(owner, stream, NGHTTP2_ENHANCE_YOUR_CALM);
        return 0;
    }
    size_t allocation = name_len + value_len + 2;
    if (name_len == 0 || name[0] != ':') allocation += sizeof(h2_header);
    if (allocation > owner->max_buffered_bytes - (owner->buffered_bytes > owner->max_buffered_bytes ? owner->max_buffered_bytes : owner->buffered_bytes)) {
        h2_reset_stream(owner, stream, NGHTTP2_ENHANCE_YOUR_CALM);
        return 0;
    }
    stream->header_bytes += added;
    stream->header_count++;
    stream->request_bytes += allocation;
    owner->buffered_bytes += allocation;

    if (name_len > 0 && name[0] == ':') {
        if (stream->in_trailers) {
            h2_reset_stream(owner, stream, NGHTTP2_PROTOCOL_ERROR);
            return 0;
        }
        if (name_len == 7 && memcmp(name, ":method", 7) == 0) {
            if (stream->regular_headers_seen || (stream->pseudo_seen & 1U) != 0) { h2_reset_stream(owner, stream, NGHTTP2_PROTOCOL_ERROR); return 0; }
            stream->pseudo_seen |= 1U;
            h2_replace_field(&stream->method, &stream->method_len, value, value_len);
        } else if (name_len == 7 && memcmp(name, ":scheme", 7) == 0) {
            if (stream->regular_headers_seen || (stream->pseudo_seen & 2U) != 0) { h2_reset_stream(owner, stream, NGHTTP2_PROTOCOL_ERROR); return 0; }
            stream->pseudo_seen |= 2U;
            h2_replace_field(&stream->scheme, &stream->scheme_len, value, value_len);
        } else if (name_len == 10 && memcmp(name, ":authority", 10) == 0) {
            if (stream->regular_headers_seen || (stream->pseudo_seen & 4U) != 0) { h2_reset_stream(owner, stream, NGHTTP2_PROTOCOL_ERROR); return 0; }
            stream->pseudo_seen |= 4U;
            h2_replace_field(&stream->authority, &stream->authority_len, value, value_len);
        } else if (name_len == 5 && memcmp(name, ":path", 5) == 0) {
            if (stream->regular_headers_seen || (stream->pseudo_seen & 8U) != 0) { h2_reset_stream(owner, stream, NGHTTP2_PROTOCOL_ERROR); return 0; }
            stream->pseudo_seen |= 8U;
            h2_replace_field(&stream->path, &stream->path_len, value, value_len);
        } else if (name_len == 9 && memcmp(name, ":protocol", 9) == 0) {
            stream->pseudo_seen |= 0x10U;
        } else {
            h2_reset_stream(owner, stream, NGHTTP2_PROTOCOL_ERROR);
        }
        return 0;
    }

    if (!h2_valid_header_name((const char *)name, name_len) || h2_forbidden_header((const char *)name, name_len)) {
        h2_reset_stream(owner, stream, NGHTTP2_PROTOCOL_ERROR);
        return 0;
    }
    if (name_len == 2 && memcmp(name, "te", 2) == 0
        && (stream->in_trailers || value_len != 8
            || !h2_ascii_equal_ignore_case((const char *)value, "trailers", 8))) {
        h2_reset_stream(owner, stream, NGHTTP2_PROTOCOL_ERROR);
        return 0;
    }
    if (stream->in_trailers && name_len == 14 && memcmp(name, "content-length", 14) == 0) {
        h2_reset_stream(owner, stream, NGHTTP2_PROTOCOL_ERROR);
        return 0;
    }
    if (!stream->in_trailers) stream->regular_headers_seen = 1;

    head = stream->in_trailers ? &stream->trailers : &stream->headers;
    tail = stream->in_trailers ? &stream->trailers_tail : &stream->headers_tail;
    h2_header *header = emalloc(sizeof(*header));
    header->name = h2_memdup((const char *)name, name_len);
    header->name_len = name_len;
    header->value = h2_memdup((const char *)value, value_len);
    header->value_len = value_len;
    header->next = NULL;
    if (*tail != NULL) {
        (*tail)->next = header;
    } else {
        *head = header;
    }
    *tail = header;
    return 0;
}

static int h2_on_data_chunk(nghttp2_session *session, uint8_t flags, int32_t stream_id,
                            const uint8_t *data, size_t len, void *user_data)
{
    h2_session *owner = (h2_session *)user_data;
    h2_stream *stream = h2_find_stream(owner, stream_id);
    size_t new_len;

    if (stream == NULL || stream->rejected) {
        return 0;
    }
    if (len == 0) {
        return 0;
    }
    if (len > owner->max_body_bytes - (stream->body_len > owner->max_body_bytes ? owner->max_body_bytes : stream->body_len)) {
        h2_reset_stream(owner, stream, NGHTTP2_ENHANCE_YOUR_CALM);
        return 0;
    }
    new_len = stream->body_len + len;
    if (new_len > stream->body_cap) {
        size_t cap = stream->body_cap == 0 ? 4096 : stream->body_cap;
        while (cap < new_len) {
            if (cap > owner->max_body_bytes / 2) {
                cap = owner->max_body_bytes;
                break;
            }
            cap *= 2;
        }
        size_t growth = cap - stream->body_cap;
        if (growth > owner->max_buffered_bytes - (owner->buffered_bytes > owner->max_buffered_bytes ? owner->max_buffered_bytes : owner->buffered_bytes)) {
            h2_reset_stream(owner, stream, NGHTTP2_ENHANCE_YOUR_CALM);
            return 0;
        }
        stream->body = stream->body == NULL ? emalloc(cap) : erealloc(stream->body, cap);
        stream->body_cap = cap;
        stream->request_bytes += growth;
        owner->buffered_bytes += growth;
    }
    memcpy(stream->body + stream->body_len, data, len);
    stream->body_len = new_len;
    return 0;
}

static int h2_request_is_valid(const h2_stream *stream)
{
    h2_header *header;
    zend_bool content_length_seen = 0;
    zend_bool host_seen = 0;
    size_t declared_length = 0;

    if (stream->method == NULL || !h2_valid_method(stream->method, stream->method_len) || stream->authority == NULL ||
        !h2_valid_authority(stream->authority, stream->authority_len)) return 0;
    if (stream->method_len == 7 && memcmp(stream->method, "CONNECT", 7) == 0) return 0;
    if (stream->scheme == NULL || stream->scheme_len == 0 || stream->path == NULL || stream->path_len == 0) {
        return 0;
    }
    if (stream->scheme != NULL && !h2_valid_scheme(stream->scheme, stream->scheme_len)) return 0;
    if (stream->path != NULL && !h2_valid_path(stream)) return 0;
    if (stream->pseudo_seen & 0x10U) return 0;

    for (header = stream->headers; header != NULL; header = header->next) {
        size_t value = 0;
        if (header->name_len == 4 && memcmp(header->name, "host", 4) == 0) {
            if (host_seen || header->value_len != stream->authority_len ||
                !h2_ascii_equal_ignore_case(header->value, stream->authority, header->value_len)) return 0;
            host_seen = 1;
        }
        if (header->name_len != 14 || memcmp(header->name, "content-length", 14) != 0) continue;
        if (content_length_seen || !h2_parse_content_length(header->value, header->value_len, &value)) return 0;
        content_length_seen = 1;
        declared_length = value;
    }
    return !content_length_seen || declared_length == stream->body_len;
}

static int h2_on_frame_recv(nghttp2_session *session, const nghttp2_frame *frame, void *user_data)
{
    h2_session *owner = (h2_session *)user_data;
    h2_stream *stream;
    if (frame->hd.type != NGHTTP2_HEADERS && frame->hd.type != NGHTTP2_DATA) {
        return 0;
    }
    if ((frame->hd.flags & NGHTTP2_FLAG_END_STREAM) == 0) {
        return 0;
    }
    stream = h2_find_stream(owner, frame->hd.stream_id);
    if (stream != NULL && !stream->rejected && !stream->request_complete) {
        if (!h2_request_is_valid(stream)) {
            h2_reset_stream(owner, stream, NGHTTP2_PROTOCOL_ERROR);
        } else {
            stream->request_complete = 1;
        }
    }
    return 0;
}

static int h2_on_stream_close(nghttp2_session *session, int32_t stream_id, uint32_t error_code, void *user_data)
{
    h2_session *owner = (h2_session *)user_data;
    h2_stream *stream = h2_find_stream(owner, stream_id);
    if (stream != NULL) {
        h2_free_stream(owner, stream);
    }
    return 0;
}

static ssize_t h2_read_response(nghttp2_session *session, int32_t stream_id, uint8_t *buffer,
                               size_t length, uint32_t *data_flags,
                               nghttp2_data_source *source, void *user_data)
{
    h2_stream *stream = (h2_stream *)source->ptr;
    size_t remaining;
    size_t count;
    (void)session;
    (void)stream_id;
    (void)user_data;
    if (stream == NULL) {
        *data_flags |= NGHTTP2_DATA_FLAG_EOF;
        return 0;
    }
    remaining = stream->response_offset < stream->response_len
        ? stream->response_len - stream->response_offset
        : 0;
    count = remaining < length ? remaining : length;
    if (count > 0) {
        memcpy(buffer, stream->response_body + stream->response_offset, count);
        stream->response_offset += count;
    }
    if (stream->response_offset >= stream->response_len) {
        *data_flags |= NGHTTP2_DATA_FLAG_EOF;
        if (stream->response_trailer_count != 0) {
            /* END_STREAM принадлежит завершающему HEADERS, не DATA. */
            if (nghttp2_submit_trailer(session, stream_id, stream->response_trailers,
                                       stream->response_trailer_count) != 0) {
                return NGHTTP2_ERR_TEMPORAL_CALLBACK_FAILURE;
            }
            *data_flags |= NGHTTP2_DATA_FLAG_NO_END_STREAM;
            // Удерживаем учтённый бюджет до stream close, пока nghttp2 хранит копию.
        }
    }
    return (ssize_t)count;
}

static int h2_valid_header_name(const char *name, size_t length)
{
    size_t i;
    if (length == 0 || name[0] == ':') return 0;
    for (i = 0; i < length; i++) {
        unsigned char c = (unsigned char)name[i];
        if (!((c >= 'a' && c <= 'z') || (c >= '0' && c <= '9') ||
              c == '!' || c == '#' || c == '$' || c == '%' || c == '&' || c == '\'' ||
              c == '*' || c == '+' || c == '-' || c == '.' || c == '^' || c == '_' ||
              c == '`' || c == '|' || c == '~')) return 0;
    }
    return 1;
}

static int h2_forbidden_header(const char *name, size_t length)
{
    static const char *forbidden[] = {"connection", "keep-alive", "proxy-connection", "transfer-encoding", "upgrade"};
    size_t i;
    for (i = 0; i < sizeof(forbidden) / sizeof(forbidden[0]); i++) {
        if (strlen(forbidden[i]) == length && memcmp(name, forbidden[i], length) == 0) return 1;
    }
    return 0;
}

static int h2_is_te_header(const char *name, size_t length)
{
    return length == 2 && memcmp(name, "te", 2) == 0;
}

static int h2_valid_header_value(const char *value, size_t length)
{
    size_t i;
    for (i = 0; i < length; i++) {
        unsigned char c = (unsigned char)value[i];
        if ((c < 0x20 && c != '\t') || c == 0x7f) return 0;
    }
    return 1;
}

static void h2_add_headers_to_array(zval *result, h2_header *header)
{
    h2_header *item;
    for (item = header; item != NULL; item = item->next) {
        zval *values = zend_hash_str_find(Z_ARRVAL_P(result), item->name, item->name_len);
        if (values == NULL) {
            zval new_values;
            array_init(&new_values);
            add_next_index_stringl(&new_values, item->value, item->value_len);
            zend_hash_str_update(Z_ARRVAL_P(result), item->name, item->name_len, &new_values);
        } else {
            add_next_index_stringl(values, item->value, item->value_len);
        }
    }
}

static void h2_add_request_event(zval *events, h2_stream *stream)
{
    zval event, headers, trailers;
    array_init(&event);
    add_assoc_long(&event, "stream_id", stream->id);
    add_assoc_stringl(&event, "method", stream->method != NULL ? stream->method : "", stream->method_len);
    add_assoc_stringl(&event, "scheme", stream->scheme != NULL ? stream->scheme : "", stream->scheme_len);
    add_assoc_stringl(&event, "authority", stream->authority != NULL ? stream->authority : "", stream->authority_len);
    add_assoc_stringl(&event, "path", stream->path != NULL ? stream->path : "", stream->path_len);
    array_init(&headers);
    h2_add_headers_to_array(&headers, stream->headers);
    add_assoc_zval(&event, "headers", &headers);
    array_init(&trailers);
    h2_add_headers_to_array(&trailers, stream->trailers);
    add_assoc_zval(&event, "trailers", &trailers);
    add_assoc_stringl(&event, "body", stream->body != NULL ? stream->body : "", stream->body_len);
    add_next_index_zval(events, &event);
}

static zend_object *h2_create_object(zend_class_entry *ce)
{
    h2_session *owner = zend_object_alloc(sizeof(*owner), ce);
    memset(owner, 0, XtOffsetOf(h2_session, std));
    zend_object_std_init(&owner->std, ce);
    object_properties_init(&owner->std, ce);
    owner->max_header_bytes = H2_DEFAULT_MAX_HEADER_BYTES;
    owner->max_body_bytes = H2_DEFAULT_MAX_BODY_BYTES;
    owner->max_streams = H2_DEFAULT_MAX_STREAMS;
    owner->max_buffered_bytes = H2_DEFAULT_MAX_BUFFERED_BYTES;
    owner->max_output_bytes = H2_DEFAULT_MAX_OUTPUT_BYTES;
    owner->max_input_bytes = H2_DEFAULT_MAX_INPUT_BYTES;
    owner->std.handlers = &http2_session_handlers;
    return &owner->std;
}

static void h2_free_object(zend_object *object)
{
    h2_session *owner = h2_session_from_obj(object);
    while (owner->streams != NULL) {
        h2_free_stream(owner, owner->streams);
    }
    if (owner->session != NULL) {
        nghttp2_session_del(owner->session);
    }
    if (owner->output != NULL) {
        efree(owner->output);
    }
    zend_object_std_dtor(&owner->std);
}

static size_t h2_get_limit(HashTable *limits, const char *key, size_t fallback, zend_bool allow_zero)
{
    zval *value = zend_hash_str_find(limits, key, strlen(key));
    zend_long parsed;
    if (value == NULL) return fallback;
    if (Z_TYPE_P(value) != IS_LONG) {
        zend_value_error("HTTP/2 limits must be integers.");
        return 0;
    }
    parsed = Z_LVAL_P(value);
    if (parsed < 0 || (!allow_zero && parsed == 0) || (uint64_t)parsed > H2_HARD_MAX_LIMIT) {
        zend_value_error("HTTP/2 limit is outside the supported finite range.");
        return 0;
    }
    return (size_t)parsed;
}

ZEND_BEGIN_ARG_INFO_EX(arginfo_h2_construct, 0, 0, 1)
    ZEND_ARG_TYPE_INFO(0, limits, IS_ARRAY, 0)
ZEND_END_ARG_INFO()

PHP_METHOD(Http2Session, __construct)
{
    HashTable *limits;
    h2_session *owner = Z_H2_SESSION_P(ZEND_THIS);
    nghttp2_session_callbacks *callbacks = NULL;
    nghttp2_option *option = NULL;
    nghttp2_settings_entry settings[2];
    int result;

    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_ARRAY_HT(limits)
    ZEND_PARSE_PARAMETERS_END();
    if (owner->session != NULL) {
        zend_throw_exception(spl_ce_LogicException, "HTTP/2 session is already initialized.", 0);
        RETURN_THROWS();
    }

    if (limits != NULL) {
        owner->max_header_bytes = h2_get_limit(limits, "max_header_bytes", owner->max_header_bytes, 0);
        if (EG(exception)) RETURN_THROWS();
        owner->max_body_bytes = h2_get_limit(limits, "max_body_bytes", owner->max_body_bytes, 1);
        if (EG(exception)) RETURN_THROWS();
        owner->max_streams = h2_get_limit(limits, "max_streams", owner->max_streams, 0);
        if (EG(exception)) RETURN_THROWS();
        if (owner->max_streams > H2_MAX_CONCURRENT_STREAM_LIMIT) {
            zend_value_error("max_streams cannot exceed 10000.");
            RETURN_THROWS();
        }
        owner->max_buffered_bytes = h2_get_limit(limits, "max_buffered_bytes", owner->max_buffered_bytes, 0);
        if (EG(exception)) RETURN_THROWS();
        owner->max_output_bytes = h2_get_limit(limits, "max_output_bytes", owner->max_output_bytes, 0);
        if (EG(exception)) RETURN_THROWS();
        owner->max_input_bytes = h2_get_limit(limits, "max_input_bytes", owner->max_input_bytes, 0);
        if (EG(exception)) RETURN_THROWS();
    }
    if (owner->max_output_bytes < 16384 || owner->max_buffered_bytes < 16384 || owner->max_input_bytes > owner->max_buffered_bytes) {
        zend_value_error("HTTP/2 output and buffer limits must be finite and internally consistent.");
        RETURN_THROWS();
    }

    if ((result = nghttp2_session_callbacks_new(&callbacks)) != 0) {
        h2_throw("Failed to allocate nghttp2 callbacks.");
        RETURN_THROWS();
    }
    nghttp2_session_callbacks_set_on_begin_headers_callback(callbacks, h2_on_begin_headers);
    nghttp2_session_callbacks_set_on_header_callback(callbacks, h2_on_header);
    nghttp2_session_callbacks_set_on_data_chunk_recv_callback(callbacks, h2_on_data_chunk);
    nghttp2_session_callbacks_set_on_frame_recv_callback(callbacks, h2_on_frame_recv);
    nghttp2_session_callbacks_set_on_stream_close_callback(callbacks, h2_on_stream_close);

    result = nghttp2_option_new(&option);
    if (result != 0) {
        nghttp2_session_callbacks_del(callbacks);
        h2_throw("Failed to allocate nghttp2 options.");
        RETURN_THROWS();
    }
    nghttp2_option_set_max_settings(option, 32);
    result = nghttp2_session_server_new2(&owner->session, callbacks, owner, option);
    nghttp2_option_del(option);
    nghttp2_session_callbacks_del(callbacks);
    if (result != 0) {
        h2_throw("Failed to create nghttp2 server session.");
        RETURN_THROWS();
    }

    settings[0].settings_id = NGHTTP2_SETTINGS_MAX_CONCURRENT_STREAMS;
    settings[0].value = (uint32_t)owner->max_streams;
    settings[1].settings_id = NGHTTP2_SETTINGS_MAX_HEADER_LIST_SIZE;
    settings[1].value = (uint32_t)(owner->max_header_bytes > UINT32_MAX ? UINT32_MAX : owner->max_header_bytes);
    if (nghttp2_submit_settings(owner->session, NGHTTP2_FLAG_NONE, settings, 2) != 0) {
        nghttp2_session_del(owner->session);
        owner->session = NULL;
        h2_throw("Failed to submit initial HTTP/2 settings.");
        RETURN_THROWS();
    }
}

ZEND_BEGIN_ARG_INFO_EX(arginfo_h2_receive, 0, 0, 1)
    ZEND_ARG_TYPE_INFO(0, bytes, IS_STRING, 0)
ZEND_END_ARG_INFO()

PHP_METHOD(Http2Session, receive)
{
    zend_string *bytes;
    h2_session *owner = Z_H2_SESSION_P(ZEND_THIS);
    h2_stream *stream;
    ssize_t consumed;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_STR(bytes)
    ZEND_PARSE_PARAMETERS_END();
    if (owner->session == NULL || owner->closed) {
        zend_throw_exception(spl_ce_LogicException, "HTTP/2 session is not open.", 0);
        RETURN_THROWS();
    }
    if (ZSTR_LEN(bytes) > owner->max_input_bytes) {
        zend_value_error("HTTP/2 input chunk exceeds max_input_bytes.");
        RETURN_THROWS();
    }
    consumed = nghttp2_session_mem_recv(owner->session, (const uint8_t *)ZSTR_VAL(bytes), ZSTR_LEN(bytes));
    if (consumed < 0 || (size_t)consumed != ZSTR_LEN(bytes)) {
        owner->closed = 1;
        h2_throw("Invalid or incomplete HTTP/2 input.");
        RETURN_THROWS();
    }
    array_init(return_value);
    for (stream = owner->streams; stream != NULL; stream = stream->next) {
        if (stream->request_complete && !stream->request_delivered && !stream->rejected) {
            if (!h2_request_is_valid(stream)) {
                h2_reset_stream(owner, stream, NGHTTP2_PROTOCOL_ERROR);
                continue;
            }
            h2_add_request_event(return_value, stream);
            stream->request_delivered = 1;
            if (owner->buffered_bytes >= stream->request_bytes) owner->buffered_bytes -= stream->request_bytes;
            else owner->buffered_bytes = 0;
            stream->request_bytes = 0;
            stream->header_bytes = 0;
            if (stream->method != NULL) { efree(stream->method); stream->method = NULL; stream->method_len = 0; }
            if (stream->scheme != NULL) { efree(stream->scheme); stream->scheme = NULL; stream->scheme_len = 0; }
            if (stream->authority != NULL) { efree(stream->authority); stream->authority = NULL; stream->authority_len = 0; }
            if (stream->path != NULL) { efree(stream->path); stream->path = NULL; stream->path_len = 0; }
            if (stream->body != NULL) { efree(stream->body); stream->body = NULL; stream->body_len = 0; stream->body_cap = 0; }
            h2_free_headers(stream->headers); stream->headers = NULL; stream->headers_tail = NULL;
            h2_free_headers(stream->trailers); stream->trailers = NULL; stream->trailers_tail = NULL;
        }
    }
}

/* Проверяем весь блок до submit_response: ошибка не меняет состояние потока. */
static int h2_validate_response_trailers(HashTable *trailers, h2_session *owner,
                                         size_t *count, size_t *bytes)
{
    zend_string *key;
    zval *value;
    *count = 0;
    *bytes = 0;
    if (trailers == NULL) return 1;
    ZEND_HASH_FOREACH_STR_KEY_VAL(trailers, key, value) {
        if (key == NULL || !h2_valid_header_name(ZSTR_VAL(key), ZSTR_LEN(key))
            || h2_forbidden_header(ZSTR_VAL(key), ZSTR_LEN(key))
            || h2_is_te_header(ZSTR_VAL(key), ZSTR_LEN(key))
            || zend_string_equals_literal(key, "content-length")
            || zend_string_equals_literal(key, "host")
            || zend_string_equals_literal(key, "trailer")) return 0;
        if (Z_TYPE_P(value) == IS_ARRAY) {
            zval *item;
            if (zend_hash_num_elements(Z_ARRVAL_P(value)) == 0) return 0;
            ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(value), item) {
                if (Z_TYPE_P(item) != IS_STRING || !h2_valid_header_value(Z_STRVAL_P(item), Z_STRLEN_P(item))
                    || *count >= H2_MAX_HEADER_FIELDS
                    || !h2_add_header_size(bytes, ZSTR_LEN(key), Z_STRLEN_P(item), owner->max_header_bytes)) return 0;
                ++*count;
            } ZEND_HASH_FOREACH_END();
        } else {
            if (Z_TYPE_P(value) != IS_STRING || !h2_valid_header_value(Z_STRVAL_P(value), Z_STRLEN_P(value))
                || *count >= H2_MAX_HEADER_FIELDS
                || !h2_add_header_size(bytes, ZSTR_LEN(key), Z_STRLEN_P(value), owner->max_header_bytes)) return 0;
            ++*count;
        }
    } ZEND_HASH_FOREACH_END();
    return 1;
}

static void h2_copy_trailer(nghttp2_nv *nv, zend_string *key, zval *value)
{
    nv->name = (uint8_t *)h2_memdup(ZSTR_VAL(key), ZSTR_LEN(key));
    nv->namelen = ZSTR_LEN(key);
    nv->value = (uint8_t *)h2_memdup(Z_STRVAL_P(value), Z_STRLEN_P(value));
    nv->valuelen = Z_STRLEN_P(value);
    nv->flags = NGHTTP2_NV_FLAG_NO_INDEX;
}

ZEND_BEGIN_ARG_INFO_EX(arginfo_h2_response, 0, 0, 4)
    ZEND_ARG_TYPE_INFO(0, streamId, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, status, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, headers, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO(0, body, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, trailers, IS_ARRAY, 0, "[]")
ZEND_END_ARG_INFO()

PHP_METHOD(Http2Session, submitResponse)
{
    zend_long stream_id, status;
    HashTable *headers, *trailers = NULL;
    size_t trailer_count = 0, trailer_bytes = 0;
    zend_string *body;
    h2_session *owner = Z_H2_SESSION_P(ZEND_THIS);
    h2_stream *stream;
    nghttp2_nv *nva = NULL;
    size_t count = 0, index = 0, response_bytes;
    size_t response_header_bytes = 12;
    size_t declared_length = 0;
    zend_bool content_length_seen = 0;
    zend_string *key;
    zend_ulong numeric_key;
    zval *value;
    nghttp2_data_provider provider;
    nghttp2_data_provider *provider_ptr = NULL;
    int result;

    ZEND_PARSE_PARAMETERS_START(4, 5)
        Z_PARAM_LONG(stream_id)
        Z_PARAM_LONG(status)
        Z_PARAM_ARRAY_HT(headers)
        Z_PARAM_STR(body)
        Z_PARAM_OPTIONAL
        Z_PARAM_ARRAY_HT(trailers)
    ZEND_PARSE_PARAMETERS_END();

    if (owner->session == NULL || owner->closed) {
        zend_throw_exception(spl_ce_LogicException, "HTTP/2 session is not open.", 0);
        RETURN_THROWS();
    }
    if (stream_id <= 0 || stream_id > INT32_MAX || status < 200 || status > 599) {
        zend_value_error("HTTP/2 response requires a valid stream id and final status 200-599.");
        RETURN_THROWS();
    }
    stream = h2_find_stream(owner, (int32_t)stream_id);
    if (stream == NULL || !stream->request_complete || !stream->request_delivered || stream->rejected || stream->response_submitted) {
        zend_throw_exception(spl_ce_LogicException, "HTTP/2 request stream is unavailable or already answered.", 0);
        RETURN_THROWS();
    }
    response_bytes = ZSTR_LEN(body);
    if ((status == 204 || status == 205 || status == 304) && response_bytes > 0) {
        zend_value_error("HTTP/2 status 204, 205 and 304 responses cannot contain a body.");
        RETURN_THROWS();
    }
    if (response_bytes > owner->max_body_bytes || response_bytes == SIZE_MAX || response_bytes + 1 > owner->max_buffered_bytes - (owner->buffered_bytes > owner->max_buffered_bytes ? owner->max_buffered_bytes : owner->buffered_bytes)) {
        zend_value_error("HTTP/2 response body exceeds the configured session memory limits.");
        RETURN_THROWS();
    }
    ZEND_HASH_FOREACH_KEY_VAL(headers, numeric_key, key, value) {
        if (key == NULL || !h2_valid_header_name(ZSTR_VAL(key), ZSTR_LEN(key)) || h2_forbidden_header(ZSTR_VAL(key), ZSTR_LEN(key)) || h2_is_te_header(ZSTR_VAL(key), ZSTR_LEN(key))) {
            zend_value_error("Invalid or forbidden HTTP/2 response header name.");
            RETURN_THROWS();
        }
        if (Z_TYPE_P(value) == IS_ARRAY) {
            zval *item;
            size_t entries = zend_hash_num_elements(Z_ARRVAL_P(value));
            if (ZSTR_LEN(key) == 14 && memcmp(ZSTR_VAL(key), "content-length", 14) == 0 && entries > 1) {
                zend_value_error("HTTP/2 content-length must appear once.");
                RETURN_THROWS();
            }
            ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(value), item) {
                size_t parsed_length;
                if (Z_TYPE_P(item) != IS_STRING || !h2_valid_header_value(Z_STRVAL_P(item), Z_STRLEN_P(item)) ||
                    !h2_add_header_size(&response_header_bytes, ZSTR_LEN(key), Z_STRLEN_P(item), owner->max_header_bytes)) {
                    zend_value_error("HTTP/2 response headers exceed the configured size or contain invalid values.");
                    RETURN_THROWS();
                }
                if (ZSTR_LEN(key) == 14 && memcmp(ZSTR_VAL(key), "content-length", 14) == 0) {
                    if (content_length_seen || !h2_parse_content_length(Z_STRVAL_P(item), Z_STRLEN_P(item), &parsed_length)) {
                        zend_value_error("Invalid HTTP/2 response content-length.");
                        RETURN_THROWS();
                    }
                    content_length_seen = 1;
                    declared_length = parsed_length;
                }
                if (count >= H2_MAX_HEADER_FIELDS - 1) {
                    zend_value_error("HTTP/2 response contains too many header fields.");
                    RETURN_THROWS();
                }
                count++;
            } ZEND_HASH_FOREACH_END();
        } else {
            size_t parsed_length;
            if (Z_TYPE_P(value) != IS_STRING || !h2_valid_header_value(Z_STRVAL_P(value), Z_STRLEN_P(value)) ||
                !h2_add_header_size(&response_header_bytes, ZSTR_LEN(key), Z_STRLEN_P(value), owner->max_header_bytes)) {
                zend_value_error("HTTP/2 response headers exceed the configured size or contain invalid values.");
                RETURN_THROWS();
            }
            if (ZSTR_LEN(key) == 14 && memcmp(ZSTR_VAL(key), "content-length", 14) == 0) {
                if (content_length_seen || !h2_parse_content_length(Z_STRVAL_P(value), Z_STRLEN_P(value), &parsed_length)) {
                    zend_value_error("Invalid HTTP/2 response content-length.");
                    RETURN_THROWS();
                }
                content_length_seen = 1;
                declared_length = parsed_length;
            }
            if (count >= H2_MAX_HEADER_FIELDS - 1) {
                zend_value_error("HTTP/2 response contains too many header fields.");
                RETURN_THROWS();
            }
            count++;
        }
    } ZEND_HASH_FOREACH_END();
    if (content_length_seen && status != 304 && declared_length != response_bytes) {
        zend_value_error("HTTP/2 response content-length does not match the body.");
        RETURN_THROWS();
    }
    if (!h2_validate_response_trailers(trailers, owner, &trailer_count, &trailer_bytes)
        || trailer_count > H2_MAX_HEADER_FIELDS - count - 1
        || response_header_bytes > owner->max_header_bytes
        || trailer_bytes > owner->max_header_bytes - response_header_bytes
        || (trailer_count != 0 && (status == 204 || status == 205 || status == 304
            || (stream->method_len == 4 && memcmp(stream->method, "HEAD", 4) == 0)))) {
        zend_value_error("Invalid or oversized HTTP/2 response trailers.");
        RETURN_THROWS();
    }
    // Учитываем собственные копии, nv-структуры и резерв копии nghttp2.
    trailer_bytes = 2 * (trailer_bytes + trailer_count * sizeof(nghttp2_nv));
    if (trailer_bytes > owner->max_buffered_bytes - owner->buffered_bytes - response_bytes - 1) {
        zend_value_error("HTTP/2 response trailers exceed session memory limit.");
        RETURN_THROWS();
    }
    nva = count == 0 ? NULL : ecalloc(count, sizeof(*nva));
    ZEND_HASH_FOREACH_STR_KEY_VAL(headers, key, value) {
        zval *header_value;
        if (key == NULL || !h2_valid_header_name(ZSTR_VAL(key), ZSTR_LEN(key)) || h2_forbidden_header(ZSTR_VAL(key), ZSTR_LEN(key)) || h2_is_te_header(ZSTR_VAL(key), ZSTR_LEN(key))) {
            if (nva != NULL) efree(nva);
            zend_value_error("Invalid or forbidden HTTP/2 response header name.");
            RETURN_THROWS();
        }
        if (Z_TYPE_P(value) == IS_ARRAY) {
            ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(value), header_value) {
                if (Z_TYPE_P(header_value) != IS_STRING || !h2_valid_header_value(Z_STRVAL_P(header_value), Z_STRLEN_P(header_value))) {
                    efree(nva);
                    zend_value_error("HTTP/2 response header values must be safe strings.");
                    RETURN_THROWS();
                }
                nva[index].name = (uint8_t *)ZSTR_VAL(key);
                nva[index].namelen = ZSTR_LEN(key);
                nva[index].value = (uint8_t *)Z_STRVAL_P(header_value);
                nva[index].valuelen = Z_STRLEN_P(header_value);
                nva[index].flags = NGHTTP2_NV_FLAG_NONE;
                index++;
            } ZEND_HASH_FOREACH_END();
        } else {
            if (Z_TYPE_P(value) != IS_STRING || !h2_valid_header_value(Z_STRVAL_P(value), Z_STRLEN_P(value))) {
                if (nva != NULL) efree(nva);
                zend_value_error("HTTP/2 response header values must be safe strings.");
                RETURN_THROWS();
            }
            nva[index].name = (uint8_t *)ZSTR_VAL(key);
            nva[index].namelen = ZSTR_LEN(key);
            nva[index].value = (uint8_t *)Z_STRVAL_P(value);
            nva[index].valuelen = Z_STRLEN_P(value);
            nva[index].flags = NGHTTP2_NV_FLAG_NONE;
            index++;
        }
    } ZEND_HASH_FOREACH_END();

    if (trailer_count != 0) {
        size_t ti = 0;
        stream->response_trailers = ecalloc(trailer_count, sizeof(nghttp2_nv));
        ZEND_HASH_FOREACH_STR_KEY_VAL(trailers, key, value) {
            if (Z_TYPE_P(value) == IS_ARRAY) {
                zval *item;
                ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(value), item) {
                    h2_copy_trailer(&stream->response_trailers[ti++], key, item);
                } ZEND_HASH_FOREACH_END();
            } else {
                h2_copy_trailer(&stream->response_trailers[ti++], key, value);
            }
        } ZEND_HASH_FOREACH_END();
        stream->response_trailer_count = trailer_count;
        stream->response_trailer_bytes = trailer_bytes;
        owner->buffered_bytes += trailer_bytes;
    }
    if (response_bytes > 0 || trailer_count != 0) {
        stream->response_body = h2_memdup(ZSTR_VAL(body), response_bytes);
        stream->response_len = response_bytes;
        stream->response_alloc_bytes = response_bytes + 1;
        owner->buffered_bytes += stream->response_alloc_bytes;
        provider.source.ptr = stream;
        provider.read_callback = h2_read_response;
        provider_ptr = &provider;
    }
    char status_value[4];
    snprintf(status_value, sizeof(status_value), "%03ld", status);
    nghttp2_nv *all_headers = safe_emalloc(count + 1, sizeof(*all_headers), 0);
    all_headers[0].name = (uint8_t *)":status";
    all_headers[0].namelen = 7;
    all_headers[0].value = (uint8_t *)status_value;
    all_headers[0].valuelen = 3;
    all_headers[0].flags = NGHTTP2_NV_FLAG_NONE;
    if (count > 0) memcpy(all_headers + 1, nva, count * sizeof(*all_headers));
    result = nghttp2_submit_response(owner->session, (int32_t)stream_id, all_headers, count + 1, provider_ptr);
    efree(all_headers);
    if (nva != NULL) efree(nva);
    if (result != 0) {
        if (stream->response_body != NULL) {
            efree(stream->response_body);
            stream->response_body = NULL;
            stream->response_len = 0;
            if (owner->buffered_bytes >= stream->response_alloc_bytes) owner->buffered_bytes -= stream->response_alloc_bytes;
            stream->response_alloc_bytes = 0;
        }
        h2_free_response_trailers(owner, stream);
        h2_throw("nghttp2 rejected the HTTP/2 response.");
        RETURN_THROWS();
    }
    stream->response_submitted = 1;
}

ZEND_BEGIN_ARG_INFO_EX(arginfo_h2_drain, 0, 0, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, maxBytes, IS_LONG, 0, "65536")
ZEND_END_ARG_INFO()

PHP_METHOD(Http2Session, drain)
{
    zend_long max_bytes = 65536;
    h2_session *owner = Z_H2_SESSION_P(ZEND_THIS);
    smart_str output = {0};
    ZEND_PARSE_PARAMETERS_START(0, 1)
        Z_PARAM_OPTIONAL
        Z_PARAM_LONG(max_bytes)
    ZEND_PARSE_PARAMETERS_END();
    if (owner->session == NULL || owner->closed) {
        zend_throw_exception(spl_ce_LogicException, "HTTP/2 session is not open.", 0);
        RETURN_THROWS();
    }
    if (max_bytes <= 0 || (size_t)max_bytes > owner->max_output_bytes) {
        zend_value_error("drain(maxBytes) must be positive and no larger than max_output_bytes.");
        RETURN_THROWS();
    }
    while ((output.s == NULL ? 0 : ZSTR_LEN(output.s)) < (size_t)max_bytes) {
        if (owner->output_offset < owner->output_len) {
            size_t available = owner->output_len - owner->output_offset;
            size_t wanted = (size_t)max_bytes - (output.s == NULL ? 0 : ZSTR_LEN(output.s));
            size_t take = available < wanted ? available : wanted;
            smart_str_appendl(&output, (char *)owner->output + owner->output_offset, take);
            owner->output_offset += take;
            if (owner->output_offset == owner->output_len) {
                owner->buffered_bytes = owner->buffered_bytes >= owner->output_len
                    ? owner->buffered_bytes - owner->output_len
                    : 0;
                efree(owner->output);
                owner->output = NULL;
                owner->output_len = 0;
                owner->output_offset = 0;
            }
            if (ZSTR_LEN(output.s) >= (size_t)max_bytes) break;
            continue;
        }
        const uint8_t *wire = NULL;
        ssize_t wire_len = nghttp2_session_mem_send(owner->session, &wire);
        if (wire_len < 0) {
            owner->closed = 1;
            smart_str_free(&output);
            h2_throw("nghttp2 failed while producing output.");
            RETURN_THROWS();
        }
        if (wire_len == 0) break;
        if ((size_t)wire_len > owner->max_output_bytes ||
            (size_t)wire_len > owner->max_output_bytes - owner->output_len ||
            (size_t)wire_len > owner->max_buffered_bytes - (owner->buffered_bytes > owner->max_buffered_bytes ? owner->max_buffered_bytes : owner->buffered_bytes)) {
            owner->closed = 1;
            smart_str_free(&output);
            h2_throw("HTTP/2 pending output exceeded the configured finite memory limit.");
            RETURN_THROWS();
        }
        size_t new_len = owner->output_len + (size_t)wire_len;
        owner->output = owner->output == NULL ? emalloc(new_len) : erealloc(owner->output, new_len);
        memcpy(owner->output + owner->output_len, wire, (size_t)wire_len);
        owner->output_len = new_len;
        owner->buffered_bytes += (size_t)wire_len;
    }
    smart_str_0(&output);
    if (output.s == NULL) RETURN_EMPTY_STRING();
    RETURN_STR(output.s);
}

ZEND_BEGIN_ARG_INFO_EX(arginfo_h2_closed, 0, 0, 0)
ZEND_END_ARG_INFO()

PHP_METHOD(Http2Session, isClosed)
{
    ZEND_PARSE_PARAMETERS_NONE();
    RETURN_BOOL(Z_H2_SESSION_P(ZEND_THIS)->closed);
}

ZEND_BEGIN_ARG_INFO_EX(arginfo_h2_pending, 0, 0, 0)
ZEND_END_ARG_INFO()

PHP_METHOD(Http2Session, hasPendingResponses)
{
    h2_session *owner = Z_H2_SESSION_P(ZEND_THIS);
    h2_stream *stream = owner->streams;
    ZEND_PARSE_PARAMETERS_NONE();
    while (stream != NULL) {
        if (stream->response_submitted) {
            RETURN_TRUE;
        }
        stream = stream->next;
    }
    RETURN_FALSE;
}

static const zend_function_entry http2_session_methods[] = {
    PHP_ME(Http2Session, __construct, arginfo_h2_construct, ZEND_ACC_PUBLIC)
    PHP_ME(Http2Session, receive, arginfo_h2_receive, ZEND_ACC_PUBLIC)
    PHP_ME(Http2Session, submitResponse, arginfo_h2_response, ZEND_ACC_PUBLIC)
    PHP_ME(Http2Session, drain, arginfo_h2_drain, ZEND_ACC_PUBLIC)
    PHP_ME(Http2Session, isClosed, arginfo_h2_closed, ZEND_ACC_PUBLIC)
    PHP_ME(Http2Session, hasPendingResponses, arginfo_h2_pending, ZEND_ACC_PUBLIC)
    PHP_FE_END
};

PHP_MINIT_FUNCTION(localzet_http2)
{
    zend_class_entry ce;
    INIT_NS_CLASS_ENTRY(ce, "Localzet\\Server\\Native", "Http2Session", http2_session_methods);
    http2_session_ce = zend_register_internal_class(&ce);
    http2_session_ce->create_object = h2_create_object;
    memcpy(&http2_session_handlers, zend_get_std_object_handlers(), sizeof(zend_object_handlers));
    http2_session_handlers.offset = XtOffsetOf(h2_session, std);
    http2_session_handlers.free_obj = h2_free_object;
    http2_session_handlers.clone_obj = NULL;
    return SUCCESS;
}

zend_module_entry localzet_http2_module_entry = {
    STANDARD_MODULE_HEADER,
    "localzet_http2",
    NULL,
    PHP_MINIT(localzet_http2),
    NULL,
    NULL,
    NULL,
    NULL,
    PHP_LOCALZET_HTTP2_VERSION,
    STANDARD_MODULE_PROPERTIES
};

#ifdef COMPILE_DL_LOCALZET_HTTP2
# ifdef ZTS
ZEND_TSRMLS_CACHE_DEFINE()
# endif
ZEND_GET_MODULE(localzet_http2)
#endif
