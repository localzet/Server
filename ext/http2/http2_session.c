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

typedef struct _h2_chunk {
    char *data;
    size_t length;
    size_t offset;
    struct _h2_chunk *next;
} h2_chunk;

typedef struct _h2_closed_stream {
    int32_t stream_id;
    uint32_t error_code;
    struct _h2_closed_stream *next;
} h2_closed_stream;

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
    size_t body_received;
    size_t body_queued;
    size_t request_unconsumed_bytes;
    h2_chunk *body_head;
    h2_chunk *body_tail;
    size_t header_bytes;
    size_t header_count;
    size_t request_bytes;
    size_t response_offset;
    size_t response_accepted;
    size_t response_sent;
    size_t response_queued;
    size_t response_expected_length;
    zend_long response_status;
    h2_chunk *response_head;
    h2_chunk *response_tail;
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
    zend_bool request_headers_complete;
    zend_bool request_delivered;
    zend_bool request_body_cancelled;
    zend_bool response_streaming;
    zend_bool response_finish_requested;
    zend_bool response_deferred;
    zend_bool response_headers_sent;
    zend_bool response_trailers_submitted;
    zend_bool response_has_content_length;
    zend_bool response_body_forbidden;
    zend_bool native_closed;
    zend_bool close_notified;
    uint32_t close_error_code;
    zend_bool rejected;
    zend_bool response_submitted;
    struct _h2_stream *next;
} h2_stream;

typedef struct _h2_session {
    nghttp2_session *session;
    h2_stream *streams;
    size_t active_streams;
    size_t buffered_bytes;
    size_t connection_unconsumed_bytes;
    size_t closed_event_count;
    h2_closed_stream *closed_events_head;
    h2_closed_stream *closed_events_tail;
    zend_bool closed_event_overflow;
    size_t max_header_bytes;
    size_t max_body_bytes;
    size_t max_streams;
    size_t max_buffered_bytes;
    size_t max_output_bytes;
    size_t max_input_bytes;
    unsigned char *output;
    size_t output_len;
    size_t output_offset;
    int32_t last_processed_stream_id;
    uint8_t drain_ping_token[8];
    zend_bool draining;
    zend_bool drain_probe_queued;
    zend_bool drain_ping_pending;
    zend_bool drain_grace_elapsed;
    zend_bool drain_finalized;
    zend_bool closed;
    zend_bool streaming_mode;
    zend_bool mode_selected;
    zend_object std;
} h2_session;

#define H2_STREAM_CHUNK_LIMIT (64U * 1024U)
#define H2_CLOSED_STREAM_EVENT_LIMIT 4096U

static void h2_free_chunks(h2_chunk *chunk)
{
    while (chunk != NULL) {
        h2_chunk *next = chunk->next;
        efree(chunk->data);
        efree(chunk);
        chunk = next;
    }
}

static size_t h2_chunk_queue_allocation(const h2_chunk *chunk)
{
    size_t total = 0;
    while (chunk != NULL) {
        size_t remaining = chunk->length - chunk->offset;
        if (SIZE_MAX - total < sizeof(*chunk) + remaining) return SIZE_MAX;
        total += sizeof(*chunk) + remaining;
        chunk = chunk->next;
    }
    return total;
}

static int h2_queue_drain_probe(h2_session *owner)
{
    uint8_t frames[34] = {
        0x00, 0x00, 0x08, NGHTTP2_GOAWAY, 0x00, 0x00, 0x00, 0x00, 0x00,
        0x7f, 0xff, 0xff, 0xff, 0x00, 0x00, 0x00, 0x00,
        0x00, 0x00, 0x08, NGHTTP2_PING, 0x00, 0x00, 0x00, 0x00, 0x00
    };
    size_t new_len;

    if (sizeof(frames) > owner->max_output_bytes ||
        sizeof(frames) > owner->max_output_bytes - owner->output_len ||
        sizeof(frames) > owner->max_buffered_bytes - (owner->buffered_bytes > owner->max_buffered_bytes ? owner->max_buffered_bytes : owner->buffered_bytes)) {
        return -1;
    }
    memcpy(frames + 26, owner->drain_ping_token, sizeof(owner->drain_ping_token));
    new_len = owner->output_len + sizeof(frames);
    owner->output = owner->output == NULL ? emalloc(new_len) : erealloc(owner->output, new_len);
    memcpy(owner->output + owner->output_len, frames, sizeof(frames));
    owner->output_len = new_len;
    owner->buffered_bytes += sizeof(frames);
    owner->drain_probe_queued = 1;
    owner->drain_ping_pending = 1;
    return 0;
}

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

static void h2_queue_closed_stream(h2_session *owner, h2_stream *stream, uint32_t error_code)
{
    h2_closed_stream *event;
    if (stream->close_notified || (!stream->request_delivered && !stream->response_submitted)) return;
    stream->close_notified = 1;
    if (owner->closed_event_count >= H2_CLOSED_STREAM_EVENT_LIMIT ||
        sizeof(*event) > owner->max_buffered_bytes - (owner->buffered_bytes > owner->max_buffered_bytes ? owner->max_buffered_bytes : owner->buffered_bytes)) {
        owner->closed_event_overflow = 1;
        return;
    }
    event = emalloc(sizeof(*event));
    event->stream_id = stream->id;
    event->error_code = error_code;
    event->next = NULL;
    if (owner->closed_events_tail != NULL) owner->closed_events_tail->next = event;
    else owner->closed_events_head = event;
    owner->closed_events_tail = event;
    owner->closed_event_count++;
    owner->buffered_bytes += sizeof(*event);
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
        if (!stream->native_closed && owner->active_streams > 0) {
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
    h2_free_chunks(stream->body_head);
    if (stream->response_body != NULL) efree(stream->response_body);
    h2_free_chunks(stream->response_head);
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
    if (stream->request_unconsumed_bytes > 0) {
        owner->connection_unconsumed_bytes += stream->request_unconsumed_bytes;
        stream->request_unconsumed_bytes = 0;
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
        if (owner->drain_finalized && frame->hd.stream_id > owner->last_processed_stream_id) {
            nghttp2_submit_rst_stream(session, NGHTTP2_FLAG_NONE, frame->hd.stream_id, NGHTTP2_REFUSED_STREAM);
            return 0;
        }
        if (owner->active_streams >= owner->max_streams) {
            nghttp2_submit_rst_stream(session, NGHTTP2_FLAG_NONE, frame->hd.stream_id, NGHTTP2_ENHANCE_YOUR_CALM);
            return 0;
        }
        if (frame->hd.stream_id > owner->last_processed_stream_id) {
            owner->last_processed_stream_id = frame->hd.stream_id;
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
        owner->connection_unconsumed_bytes += len;
        return 0;
    }
    if (len == 0) {
        return 0;
    }
    if (!stream->request_body_cancelled && len > owner->max_body_bytes - (stream->body_received > owner->max_body_bytes ? owner->max_body_bytes : stream->body_received)) {
        owner->connection_unconsumed_bytes += len;
        h2_reset_stream(owner, stream, NGHTTP2_ENHANCE_YOUR_CALM);
        return 0;
    }
    if (SIZE_MAX - stream->body_received < len) {
        owner->connection_unconsumed_bytes += len;
        h2_reset_stream(owner, stream, NGHTTP2_ENHANCE_YOUR_CALM);
        return 0;
    }
    stream->body_received += len;
    if (owner->streaming_mode) {
        stream->request_unconsumed_bytes += len;
        if (stream->request_body_cancelled) {
            return 0;
        }
        size_t allocation = sizeof(h2_chunk) + len;
        if (allocation > owner->max_buffered_bytes - (owner->buffered_bytes > owner->max_buffered_bytes ? owner->max_buffered_bytes : owner->buffered_bytes)) {
            owner->connection_unconsumed_bytes += len;
            h2_reset_stream(owner, stream, NGHTTP2_ENHANCE_YOUR_CALM);
            return 0;
        }
        h2_chunk *chunk = emalloc(sizeof(*chunk));
        chunk->data = emalloc(len);
        memcpy(chunk->data, data, len);
        chunk->length = len;
        chunk->offset = 0;
        chunk->next = NULL;
        if (stream->body_tail != NULL) stream->body_tail->next = chunk;
        else stream->body_head = chunk;
        stream->body_tail = chunk;
        stream->body_queued += len;
        stream->request_bytes += allocation;
        owner->buffered_bytes += allocation;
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
    stream->request_unconsumed_bytes += len;
    stream->body_received = new_len;
    return 0;
}

static int h2_request_headers_are_valid(const h2_stream *stream)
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
    (void)content_length_seen;
    (void)declared_length;
    return 1;
}

static int h2_request_is_valid(const h2_stream *stream)
{
    h2_header *header;
    zend_bool content_length_seen = 0;
    size_t declared_length = 0;
    if (!h2_request_headers_are_valid(stream)) return 0;
    for (header = stream->headers; header != NULL; header = header->next) {
        size_t value = 0;
        if (header->name_len != 14 || memcmp(header->name, "content-length", 14) != 0) continue;
        if (content_length_seen || !h2_parse_content_length(header->value, header->value_len, &value)) return 0;
        content_length_seen = 1;
        declared_length = value;
    }
    return !content_length_seen || declared_length == stream->body_received;
}

static int h2_on_frame_recv(nghttp2_session *session, const nghttp2_frame *frame, void *user_data)
{
    h2_session *owner = (h2_session *)user_data;
    h2_stream *stream;
    if (frame->hd.type == NGHTTP2_PING && (frame->hd.flags & NGHTTP2_FLAG_ACK) != 0 &&
        owner->drain_ping_pending && memcmp(frame->ping.opaque_data, owner->drain_ping_token, sizeof(owner->drain_ping_token)) == 0) {
        owner->drain_ping_pending = 0;
        owner->drain_grace_elapsed = 1;
    }
    if (frame->hd.type != NGHTTP2_HEADERS && frame->hd.type != NGHTTP2_DATA) {
        return 0;
    }
    stream = h2_find_stream(owner, frame->hd.stream_id);
    if (stream != NULL && !stream->rejected && frame->hd.type == NGHTTP2_HEADERS &&
        frame->headers.cat == NGHTTP2_HCAT_REQUEST) {
        stream->request_headers_complete = 1;
    }
    if ((frame->hd.flags & NGHTTP2_FLAG_END_STREAM) == 0) return 0;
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
        if (owner->streaming_mode && !stream->native_closed) {
            stream->native_closed = 1;
            stream->close_error_code = error_code;
            if (owner->active_streams > 0) owner->active_streams--;
            if (error_code != NGHTTP2_NO_ERROR) stream->request_body_cancelled = 1;
            h2_queue_closed_stream(owner, stream, error_code);
        } else {
            h2_free_stream(owner, stream);
        }
    }
    return 0;
}

static int h2_consume_buffered_input(h2_session *owner)
{
    h2_stream *stream = owner->streams;
    if (owner->connection_unconsumed_bytes > 0) {
        int result = nghttp2_session_consume_connection(owner->session, owner->connection_unconsumed_bytes);
        if (result != 0) return result;
        owner->connection_unconsumed_bytes = 0;
    }
    while (stream != NULL) {
        h2_stream *next = stream->next;
        if (stream->request_unconsumed_bytes > 0 &&
            (!owner->streaming_mode || stream->request_body_cancelled)) {
            size_t consumed = stream->request_unconsumed_bytes;
            int result = stream->native_closed
                ? nghttp2_session_consume_connection(owner->session, consumed)
                : nghttp2_session_consume(owner->session, stream->id, consumed);
            if (result != 0) return result;
            stream->request_unconsumed_bytes = 0;
        }
        stream = next;
    }
    return 0;
}

static ssize_t h2_read_response(nghttp2_session *session, int32_t stream_id, uint8_t *buffer,
                               size_t length, uint32_t *data_flags,
                               nghttp2_data_source *source, void *user_data)
{
    h2_stream *stream = (h2_stream *)source->ptr;
    h2_session *owner = (h2_session *)user_data;
    size_t remaining;
    size_t count;
    if (stream == NULL) {
        *data_flags |= NGHTTP2_DATA_FLAG_EOF;
        return 0;
    }
    if (stream->response_streaming) {
        count = 0;
        while (stream->response_head != NULL && count < length) {
            h2_chunk *chunk = stream->response_head;
            size_t available = chunk->length - chunk->offset;
            size_t take = available < length - count ? available : length - count;
            memcpy(buffer + count, chunk->data + chunk->offset, take);
            chunk->offset += take;
            count += take;
            stream->response_sent += take;
            stream->response_queued -= take;
            stream->response_alloc_bytes -= take;
            owner->buffered_bytes -= take;
            if (chunk->offset == chunk->length) {
                stream->response_head = chunk->next;
                if (stream->response_head == NULL) stream->response_tail = NULL;
                stream->response_alloc_bytes -= sizeof(*chunk);
                owner->buffered_bytes -= sizeof(*chunk);
                efree(chunk->data);
                efree(chunk);
            } else {
                size_t left = chunk->length - chunk->offset;
                memmove(chunk->data, chunk->data + chunk->offset, left);
                chunk->data = erealloc(chunk->data, left);
                chunk->length = left;
                chunk->offset = 0;
            }
        }
        if (stream->response_head == NULL && stream->response_finish_requested) {
            if (stream->response_has_content_length && stream->response_body_forbidden == 0 &&
                stream->response_accepted != stream->response_expected_length) {
                return NGHTTP2_ERR_TEMPORAL_CALLBACK_FAILURE;
            }
            *data_flags |= NGHTTP2_DATA_FLAG_EOF;
            if (stream->response_trailer_count != 0 && !stream->response_trailers_submitted) {
                if (nghttp2_submit_trailer(session, stream_id, stream->response_trailers,
                                           stream->response_trailer_count) != 0) {
                    return NGHTTP2_ERR_TEMPORAL_CALLBACK_FAILURE;
                }
                stream->response_trailers_submitted = 1;
                *data_flags |= NGHTTP2_DATA_FLAG_NO_END_STREAM;
            }
        } else if (count == 0) {
            stream->response_deferred = 1;
            return NGHTTP2_ERR_DEFERRED;
        }
        return (ssize_t)count;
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

static void h2_add_streaming_request_event(zval *events, h2_stream *stream)
{
    h2_add_request_event(events, stream);
    zval *event = zend_hash_index_find(Z_ARRVAL_P(events), zend_hash_num_elements(Z_ARRVAL_P(events)) - 1);
    add_assoc_bool(event, "body_complete", stream->request_complete);
    add_assoc_bool(event, "body_cancelled", stream->request_body_cancelled);
}

static void h2_collect_request_events(h2_session *owner, zval *events, zend_bool streaming)
{
    h2_stream *stream = owner->streams;
    while (stream != NULL) {
        h2_stream *next = stream->next;
        if (streaming && stream->request_headers_complete && !stream->request_delivered && !stream->rejected) {
            if (!h2_request_headers_are_valid(stream)) {
                h2_reset_stream(owner, stream, NGHTTP2_PROTOCOL_ERROR);
            } else {
                h2_add_streaming_request_event(events, stream);
                stream->request_delivered = 1;
            }
        } else if (!streaming && stream->request_complete && !stream->request_delivered && !stream->rejected) {
            if (!h2_request_is_valid(stream)) {
                h2_reset_stream(owner, stream, NGHTTP2_PROTOCOL_ERROR);
            } else {
                h2_add_request_event(events, stream);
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
        stream = next;
    }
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
    h2_closed_stream *closed_event;
    while (owner->streams != NULL) {
        h2_free_stream(owner, owner->streams);
    }
    if (owner->session != NULL) {
        nghttp2_session_del(owner->session);
    }
    if (owner->output != NULL) {
        efree(owner->output);
    }
    while ((closed_event = owner->closed_events_head) != NULL) {
        owner->closed_events_head = closed_event->next;
        efree(closed_event);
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
    nghttp2_option_set_no_auto_window_update(option, 1);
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
    ssize_t consumed;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_STR(bytes)
    ZEND_PARSE_PARAMETERS_END();
    if (owner->session == NULL || owner->closed) {
        zend_throw_exception(spl_ce_LogicException, "HTTP/2 session is not open.", 0);
        RETURN_THROWS();
    }
    if (owner->mode_selected && owner->streaming_mode) {
        zend_throw_exception(spl_ce_LogicException, "Buffered and streaming HTTP/2 receive APIs cannot be mixed.", 0);
        RETURN_THROWS();
    }
    owner->mode_selected = 1;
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
    if (h2_consume_buffered_input(owner) != 0) {
        owner->closed = 1;
        h2_throw("Failed to restore HTTP/2 receive flow-control credit.");
        RETURN_THROWS();
    }
    array_init(return_value);
    h2_collect_request_events(owner, return_value, 0);
}

ZEND_BEGIN_ARG_INFO_EX(arginfo_h2_receive_streaming, 0, 0, 1)
    ZEND_ARG_TYPE_INFO(0, bytes, IS_STRING, 0)
ZEND_END_ARG_INFO()

PHP_METHOD(Http2Session, receiveStreaming)
{
    zend_string *bytes;
    h2_session *owner = Z_H2_SESSION_P(ZEND_THIS);
    ssize_t consumed;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_STR(bytes)
    ZEND_PARSE_PARAMETERS_END();
    if (owner->session == NULL || owner->closed) {
        zend_throw_exception(spl_ce_LogicException, "HTTP/2 session is not open.", 0);
        RETURN_THROWS();
    }
    if (owner->mode_selected && !owner->streaming_mode) {
        zend_throw_exception(spl_ce_LogicException, "Buffered and streaming HTTP/2 receive APIs cannot be mixed.", 0);
        RETURN_THROWS();
    }
    owner->mode_selected = 1;
    owner->streaming_mode = 1;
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
    if (h2_consume_buffered_input(owner) != 0) {
        owner->closed = 1;
        h2_throw("Failed to restore HTTP/2 receive flow-control credit.");
        RETURN_THROWS();
    }
    array_init(return_value);
    h2_collect_request_events(owner, return_value, 1);
}

ZEND_BEGIN_ARG_INFO_EX(arginfo_h2_read_request_body, 0, 0, 2)
    ZEND_ARG_TYPE_INFO(0, streamId, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, maxBytes, IS_LONG, 0)
ZEND_END_ARG_INFO()

PHP_METHOD(Http2Session, readRequestBody)
{
    zend_long stream_id, max_bytes;
    h2_session *owner = Z_H2_SESSION_P(ZEND_THIS);
    h2_stream *stream;
    smart_str output = {0};
    size_t remaining;
    size_t consumed = 0;
    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_LONG(stream_id)
        Z_PARAM_LONG(max_bytes)
    ZEND_PARSE_PARAMETERS_END();
    if (owner->session == NULL || owner->closed) {
        zend_throw_exception(spl_ce_LogicException, "HTTP/2 session is not open.", 0);
        RETURN_THROWS();
    }
    if (!owner->streaming_mode || stream_id <= 0 || stream_id > INT32_MAX || max_bytes <= 0 || (size_t)max_bytes > H2_STREAM_CHUNK_LIMIT) {
        zend_value_error("readRequestBody requires streaming mode, a valid stream id, and maxBytes from 1 to 65536.");
        RETURN_THROWS();
    }
    stream = h2_find_stream(owner, (int32_t)stream_id);
    /* A reset may release the native stream before a queued PHP callback runs. */
    if (stream == NULL) RETURN_NULL();
    if (stream->native_closed && (stream->request_complete || stream->request_body_cancelled)) RETURN_NULL();
    if (!stream->request_delivered) {
        zend_throw_exception(spl_ce_LogicException, "HTTP/2 request body stream is unavailable.", 0);
        RETURN_THROWS();
    }
    remaining = (size_t)max_bytes;
    while (stream->body_head != NULL && remaining > 0) {
        h2_chunk *chunk = stream->body_head;
        size_t available = chunk->length - chunk->offset;
        size_t take = available < remaining ? available : remaining;
        smart_str_appendl(&output, chunk->data + chunk->offset, take);
        chunk->offset += take;
        remaining -= take;
        consumed += take;
        stream->body_queued -= take;
        stream->request_bytes -= take;
        owner->buffered_bytes -= take;
        if (chunk->offset == chunk->length) {
            stream->body_head = chunk->next;
            if (stream->body_head == NULL) stream->body_tail = NULL;
            stream->request_bytes -= sizeof(*chunk);
            owner->buffered_bytes -= sizeof(*chunk);
            efree(chunk->data);
            efree(chunk);
        } else {
            size_t left = chunk->length - chunk->offset;
            memmove(chunk->data, chunk->data + chunk->offset, left);
            chunk->data = erealloc(chunk->data, left);
            chunk->length = left;
            chunk->offset = 0;
        }
    }
    if (consumed > 0) {
        int result = stream->native_closed
            ? nghttp2_session_consume_connection(owner->session, consumed)
            : nghttp2_session_consume(owner->session, stream->id, consumed);
        if (result != 0) {
            smart_str_free(&output);
            h2_throw("Failed to restore HTTP/2 receive flow-control credit.");
            RETURN_THROWS();
        }
        stream->request_unconsumed_bytes = stream->request_unconsumed_bytes >= consumed
            ? stream->request_unconsumed_bytes - consumed
            : 0;
    }
    if (output.s != NULL) {
        smart_str_0(&output);
        RETURN_STR(output.s);
    }
    if (stream->request_complete || stream->request_body_cancelled) RETURN_NULL();
    RETURN_EMPTY_STRING();
}

ZEND_BEGIN_ARG_INFO_EX(arginfo_h2_request_body_state, 0, 0, 1)
    ZEND_ARG_TYPE_INFO(0, streamId, IS_LONG, 0)
ZEND_END_ARG_INFO()

PHP_METHOD(Http2Session, isRequestBodyComplete)
{
    zend_long stream_id;
    h2_session *owner = Z_H2_SESSION_P(ZEND_THIS);
    h2_stream *stream;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_LONG(stream_id)
    ZEND_PARSE_PARAMETERS_END();
    stream = stream_id > 0 && stream_id <= INT32_MAX ? h2_find_stream(owner, (int32_t)stream_id) : NULL;
    RETURN_BOOL(stream != NULL && stream->request_complete);
}

PHP_METHOD(Http2Session, isRequestBodyCancelled)
{
    zend_long stream_id;
    h2_session *owner = Z_H2_SESSION_P(ZEND_THIS);
    h2_stream *stream;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_LONG(stream_id)
    ZEND_PARSE_PARAMETERS_END();
    stream = stream_id > 0 && stream_id <= INT32_MAX ? h2_find_stream(owner, (int32_t)stream_id) : NULL;
    RETURN_BOOL(stream != NULL && stream->request_body_cancelled);
}

PHP_METHOD(Http2Session, cancelRequestBody)
{
    zend_long stream_id;
    h2_session *owner = Z_H2_SESSION_P(ZEND_THIS);
    h2_stream *stream;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_LONG(stream_id)
    ZEND_PARSE_PARAMETERS_END();
    stream = stream_id > 0 && stream_id <= INT32_MAX ? h2_find_stream(owner, (int32_t)stream_id) : NULL;
    /* A peer reset can close and release the stream before the PHP cancellation callback runs. */
    if (stream == NULL || stream->native_closed || stream->request_body_cancelled) {
        RETURN_TRUE;
    }
    if (owner->session == NULL || owner->closed || !owner->streaming_mode || !stream->request_delivered) {
        zend_throw_exception(spl_ce_LogicException, "HTTP/2 request body stream is unavailable.", 0);
        RETURN_THROWS();
    }
    stream->request_body_cancelled = 1;
    size_t allocation = h2_chunk_queue_allocation(stream->body_head);
    h2_free_chunks(stream->body_head);
    stream->body_head = NULL;
    stream->body_tail = NULL;
    if (stream->request_bytes >= allocation) stream->request_bytes -= allocation;
    else stream->request_bytes = 0;
    if (owner->buffered_bytes >= allocation) owner->buffered_bytes -= allocation;
    else owner->buffered_bytes = 0;
    stream->body_queued = 0;
    if (stream->request_unconsumed_bytes > 0) {
        size_t consumed = stream->request_unconsumed_bytes;
        int result = stream->native_closed
            ? nghttp2_session_consume_connection(owner->session, consumed)
            : nghttp2_session_consume(owner->session, stream->id, consumed);
        if (result != 0) {
            h2_throw("Failed to restore HTTP/2 receive flow-control credit.");
            RETURN_THROWS();
        }
        stream->request_unconsumed_bytes = 0;
    }
    RETURN_TRUE;
}

ZEND_BEGIN_ARG_INFO_EX(arginfo_h2_take_closed_streams, 0, 0, 0)
ZEND_END_ARG_INFO()

PHP_METHOD(Http2Session, takeClosedStreams)
{
    h2_session *owner = Z_H2_SESSION_P(ZEND_THIS);
    h2_closed_stream *event;
    ZEND_PARSE_PARAMETERS_NONE();
    array_init(return_value);
    while ((event = owner->closed_events_head) != NULL) {
        zval item;
        owner->closed_events_head = event->next;
        if (owner->closed_events_head == NULL) owner->closed_events_tail = NULL;
        if (owner->closed_event_count > 0) owner->closed_event_count--;
        owner->buffered_bytes = owner->buffered_bytes >= sizeof(*event)
            ? owner->buffered_bytes - sizeof(*event)
            : 0;
        array_init(&item);
        add_assoc_long(&item, "stream_id", event->stream_id);
        add_assoc_long(&item, "error_code", event->error_code);
        add_next_index_zval(return_value, &item);
        efree(event);
    }
}

ZEND_BEGIN_ARG_INFO_EX(arginfo_h2_closed_stream_overflow, 0, 0, 0)
ZEND_END_ARG_INFO()

PHP_METHOD(Http2Session, hasClosedStreamOverflow)
{
    ZEND_PARSE_PARAMETERS_NONE();
    RETURN_BOOL(Z_H2_SESSION_P(ZEND_THIS)->closed_event_overflow);
}

ZEND_BEGIN_ARG_INFO_EX(arginfo_h2_release_request_stream, 0, 0, 1)
    ZEND_ARG_TYPE_INFO(0, streamId, IS_LONG, 0)
ZEND_END_ARG_INFO()

PHP_METHOD(Http2Session, releaseRequestStream)
{
    zend_long stream_id;
    h2_session *owner = Z_H2_SESSION_P(ZEND_THIS);
    h2_stream *stream;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_LONG(stream_id)
    ZEND_PARSE_PARAMETERS_END();
    stream = stream_id > 0 && stream_id <= INT32_MAX ? h2_find_stream(owner, (int32_t)stream_id) : NULL;
    if (!owner->streaming_mode || stream == NULL || !stream->native_closed) {
        zend_throw_exception(spl_ce_LogicException, "Only a closed HTTP/2 streaming request can be released.", 0);
        RETURN_THROWS();
    }
    if (stream->request_unconsumed_bytes > 0 && owner->session != NULL && !owner->closed) {
        int result = nghttp2_session_consume_connection(owner->session, stream->request_unconsumed_bytes);
        if (result != 0) {
            owner->closed = 1;
            h2_throw("Failed to restore HTTP/2 connection receive credit while releasing a closed stream.");
            RETURN_THROWS();
        }
        stream->request_unconsumed_bytes = 0;
    }
    h2_free_stream(owner, stream);
    RETURN_TRUE;
}

PHP_METHOD(Http2Session, requestTrailers)
{
    zend_long stream_id;
    h2_session *owner = Z_H2_SESSION_P(ZEND_THIS);
    h2_stream *stream;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_LONG(stream_id)
    ZEND_PARSE_PARAMETERS_END();
    stream = stream_id > 0 && stream_id <= INT32_MAX ? h2_find_stream(owner, (int32_t)stream_id) : NULL;
    if (owner->session == NULL || owner->closed || !owner->streaming_mode || stream == NULL || !stream->request_delivered) {
        zend_throw_exception(spl_ce_LogicException, "HTTP/2 request stream is unavailable.", 0);
        RETURN_THROWS();
    }
    array_init(return_value);
    if (!stream->request_complete) return;
    h2_add_headers_to_array(return_value, stream->trailers);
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

ZEND_BEGIN_ARG_INFO_EX(arginfo_h2_submit_response_stream, 0, 0, 3)
    ZEND_ARG_TYPE_INFO(0, streamId, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, status, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, headers, IS_ARRAY, 0)
ZEND_END_ARG_INFO()

PHP_METHOD(Http2Session, submitResponseStream)
{
    zend_long stream_id, status;
    HashTable *headers;
    h2_session *owner = Z_H2_SESSION_P(ZEND_THIS);
    h2_stream *stream;
    zend_string *key;
    zend_ulong numeric_key;
    zval *value;
    nghttp2_nv *nva = NULL, *all_headers = NULL;
    nghttp2_data_provider provider;
    size_t count = 0, index = 0, header_bytes = 12;
    size_t declared_length = 0;
    zend_bool content_length_seen = 0;
    int result;

    ZEND_PARSE_PARAMETERS_START(3, 3)
        Z_PARAM_LONG(stream_id)
        Z_PARAM_LONG(status)
        Z_PARAM_ARRAY_HT(headers)
    ZEND_PARSE_PARAMETERS_END();
    if (owner->session == NULL || owner->closed) {
        zend_throw_exception(spl_ce_LogicException, "HTTP/2 session is not open.", 0);
        RETURN_THROWS();
    }
    if (!owner->streaming_mode || stream_id <= 0 || stream_id > INT32_MAX || status < 200 || status > 599) {
        zend_value_error("submitResponseStream requires streaming mode, a valid stream id, and final status 200-599.");
        RETURN_THROWS();
    }
    stream = h2_find_stream(owner, (int32_t)stream_id);
    if (stream == NULL || !stream->request_delivered || stream->rejected || stream->response_submitted) {
        zend_throw_exception(spl_ce_LogicException, "HTTP/2 request stream is unavailable or already answered.", 0);
        RETURN_THROWS();
    }
    ZEND_HASH_FOREACH_KEY_VAL(headers, numeric_key, key, value) {
        if (key == NULL || !h2_valid_header_name(ZSTR_VAL(key), ZSTR_LEN(key)) ||
            h2_forbidden_header(ZSTR_VAL(key), ZSTR_LEN(key)) || h2_is_te_header(ZSTR_VAL(key), ZSTR_LEN(key))) {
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
                    !h2_add_header_size(&header_bytes, ZSTR_LEN(key), Z_STRLEN_P(item), owner->max_header_bytes) ||
                    count >= H2_MAX_HEADER_FIELDS - 1) {
                    zend_value_error("HTTP/2 response headers exceed configured limits or contain invalid values.");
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
                count++;
            } ZEND_HASH_FOREACH_END();
        } else {
            size_t parsed_length;
            if (Z_TYPE_P(value) != IS_STRING || !h2_valid_header_value(Z_STRVAL_P(value), Z_STRLEN_P(value)) ||
                !h2_add_header_size(&header_bytes, ZSTR_LEN(key), Z_STRLEN_P(value), owner->max_header_bytes) ||
                count >= H2_MAX_HEADER_FIELDS - 1) {
                zend_value_error("HTTP/2 response headers exceed configured limits or contain invalid values.");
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
            count++;
        }
    } ZEND_HASH_FOREACH_END();

    nva = count == 0 ? NULL : ecalloc(count, sizeof(*nva));
    ZEND_HASH_FOREACH_STR_KEY_VAL(headers, key, value) {
        zval *item;
        if (Z_TYPE_P(value) == IS_ARRAY) {
            ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(value), item) {
                nva[index].name = (uint8_t *)ZSTR_VAL(key);
                nva[index].namelen = ZSTR_LEN(key);
                nva[index].value = (uint8_t *)Z_STRVAL_P(item);
                nva[index].valuelen = Z_STRLEN_P(item);
                nva[index].flags = NGHTTP2_NV_FLAG_NONE;
                index++;
            } ZEND_HASH_FOREACH_END();
        } else {
            nva[index].name = (uint8_t *)ZSTR_VAL(key);
            nva[index].namelen = ZSTR_LEN(key);
            nva[index].value = (uint8_t *)Z_STRVAL_P(value);
            nva[index].valuelen = Z_STRLEN_P(value);
            nva[index].flags = NGHTTP2_NV_FLAG_NONE;
            index++;
        }
    } ZEND_HASH_FOREACH_END();

    all_headers = safe_emalloc(count + 1, sizeof(*all_headers), 0);
    char status_value[4];
    snprintf(status_value, sizeof(status_value), "%03ld", status);
    all_headers[0] = (nghttp2_nv){(uint8_t *)":status", (uint8_t *)status_value, 7, 3, NGHTTP2_NV_FLAG_NONE};
    if (count > 0) memcpy(all_headers + 1, nva, count * sizeof(*all_headers));
    provider.source.ptr = stream;
    provider.read_callback = h2_read_response;
    result = nghttp2_submit_response(owner->session, (int32_t)stream_id, all_headers, count + 1, &provider);
    efree(all_headers);
    if (nva != NULL) efree(nva);
    if (result != 0) {
        h2_throw("nghttp2 rejected the HTTP/2 streaming response.");
        RETURN_THROWS();
    }
    stream->response_submitted = 1;
    stream->response_streaming = 1;
    stream->response_status = status;
    stream->response_has_content_length = content_length_seen && status != 304 &&
        !(stream->method_len == 4 && memcmp(stream->method, "HEAD", 4) == 0);
    stream->response_expected_length = declared_length;
    stream->response_body_forbidden = status == 204 || status == 205 || status == 304 ||
        (stream->method_len == 4 && memcmp(stream->method, "HEAD", 4) == 0);
}

ZEND_BEGIN_ARG_INFO_EX(arginfo_h2_response_stream_capacity, 0, 0, 1)
    ZEND_ARG_TYPE_INFO(0, streamId, IS_LONG, 0)
ZEND_END_ARG_INFO()

PHP_METHOD(Http2Session, responseWritableBytes)
{
    zend_long stream_id;
    h2_session *owner = Z_H2_SESSION_P(ZEND_THIS);
    h2_stream *stream;
    size_t available;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_LONG(stream_id)
    ZEND_PARSE_PARAMETERS_END();
    stream = stream_id > 0 && stream_id <= INT32_MAX ? h2_find_stream(owner, (int32_t)stream_id) : NULL;
    if (owner->session == NULL || owner->closed || !owner->streaming_mode || stream == NULL || !stream->response_streaming || stream->response_finish_requested) {
        zend_throw_exception(spl_ce_LogicException, "HTTP/2 streaming response is unavailable or finished.", 0);
        RETURN_THROWS();
    }
    available = owner->buffered_bytes < owner->max_buffered_bytes
        ? owner->max_buffered_bytes - owner->buffered_bytes
        : 0;
    if (available <= sizeof(h2_chunk)) available = 0;
    else available -= sizeof(h2_chunk);
    if (available > H2_STREAM_CHUNK_LIMIT) available = H2_STREAM_CHUNK_LIMIT;
    if (stream->response_body_forbidden) available = 0;
    if (available > owner->max_body_bytes - (stream->response_accepted > owner->max_body_bytes ? owner->max_body_bytes : stream->response_accepted)) {
        available = owner->max_body_bytes - (stream->response_accepted > owner->max_body_bytes ? owner->max_body_bytes : stream->response_accepted);
    }
    if (stream->response_has_content_length && available > stream->response_expected_length - stream->response_accepted) {
        available = stream->response_expected_length - stream->response_accepted;
    }
    RETURN_LONG((zend_long)available);
}

ZEND_BEGIN_ARG_INFO_EX(arginfo_h2_write_response_chunk, 0, 0, 2)
    ZEND_ARG_TYPE_INFO(0, streamId, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, chunk, IS_STRING, 0)
ZEND_END_ARG_INFO()

PHP_METHOD(Http2Session, writeResponseChunk)
{
    zend_long stream_id;
    zend_string *data;
    h2_session *owner = Z_H2_SESSION_P(ZEND_THIS);
    h2_stream *stream;
    size_t capacity, accepted;
    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_LONG(stream_id)
        Z_PARAM_STR(data)
    ZEND_PARSE_PARAMETERS_END();
    stream = stream_id > 0 && stream_id <= INT32_MAX ? h2_find_stream(owner, (int32_t)stream_id) : NULL;
    if (owner->session == NULL || owner->closed || !owner->streaming_mode || stream == NULL || !stream->response_streaming || stream->response_finish_requested) {
        zend_throw_exception(spl_ce_LogicException, "HTTP/2 streaming response is unavailable or finished.", 0);
        RETURN_THROWS();
    }
    if (stream->response_body_forbidden && ZSTR_LEN(data) > 0) {
        zend_value_error("This HTTP/2 response does not allow a body.");
        RETURN_THROWS();
    }
    capacity = owner->buffered_bytes < owner->max_buffered_bytes
        ? owner->max_buffered_bytes - owner->buffered_bytes
        : 0;
    if (capacity <= sizeof(h2_chunk)) capacity = 0;
    else capacity -= sizeof(h2_chunk);
    if (capacity > H2_STREAM_CHUNK_LIMIT) capacity = H2_STREAM_CHUNK_LIMIT;
    if (stream->response_body_forbidden) capacity = 0;
    if (capacity > owner->max_body_bytes - (stream->response_accepted > owner->max_body_bytes ? owner->max_body_bytes : stream->response_accepted)) {
        capacity = owner->max_body_bytes - (stream->response_accepted > owner->max_body_bytes ? owner->max_body_bytes : stream->response_accepted);
    }
    if (stream->response_has_content_length) {
        if (stream->response_accepted >= stream->response_expected_length) capacity = 0;
        else if (capacity > stream->response_expected_length - stream->response_accepted) capacity = stream->response_expected_length - stream->response_accepted;
    }
    accepted = ZSTR_LEN(data) < capacity ? ZSTR_LEN(data) : capacity;
    if (accepted > 0) {
        h2_chunk *chunk = emalloc(sizeof(*chunk));
        chunk->data = emalloc(accepted);
        memcpy(chunk->data, ZSTR_VAL(data), accepted);
        chunk->length = accepted;
        chunk->offset = 0;
        chunk->next = NULL;
        if (stream->response_tail != NULL) stream->response_tail->next = chunk;
        else stream->response_head = chunk;
        stream->response_tail = chunk;
        stream->response_queued += accepted;
        stream->response_accepted += accepted;
        stream->response_alloc_bytes += sizeof(*chunk) + accepted;
        owner->buffered_bytes += sizeof(*chunk) + accepted;
        if (stream->response_deferred) {
            int result = nghttp2_session_resume_data(owner->session, stream->id);
            if (result != 0) {
                owner->closed = 1;
                h2_throw("Failed to resume HTTP/2 response data provider.");
                RETURN_THROWS();
            }
            stream->response_deferred = 0;
        }
    }
    RETURN_LONG((zend_long)accepted);
}

ZEND_BEGIN_ARG_INFO_EX(arginfo_h2_finish_response_stream, 0, 0, 1)
    ZEND_ARG_TYPE_INFO(0, streamId, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, trailers, IS_ARRAY, 0, "[]")
ZEND_END_ARG_INFO()

PHP_METHOD(Http2Session, finishResponseStream)
{
    zend_long stream_id;
    HashTable *trailers = NULL;
    h2_session *owner = Z_H2_SESSION_P(ZEND_THIS);
    h2_stream *stream;
    size_t trailer_count = 0, trailer_bytes = 0;
    zend_string *key;
    zval *value;
    ZEND_PARSE_PARAMETERS_START(1, 2)
        Z_PARAM_LONG(stream_id)
        Z_PARAM_OPTIONAL
        Z_PARAM_ARRAY_HT(trailers)
    ZEND_PARSE_PARAMETERS_END();
    stream = stream_id > 0 && stream_id <= INT32_MAX ? h2_find_stream(owner, (int32_t)stream_id) : NULL;
    if (owner->session == NULL || owner->closed || !owner->streaming_mode || stream == NULL || !stream->response_streaming || stream->response_finish_requested) {
        zend_throw_exception(spl_ce_LogicException, "HTTP/2 streaming response is unavailable or already finished.", 0);
        RETURN_THROWS();
    }
    if (stream->response_has_content_length && stream->response_accepted != stream->response_expected_length) {
        zend_value_error("HTTP/2 response content-length does not match the streamed body.");
        RETURN_THROWS();
    }
    if (!h2_validate_response_trailers(trailers, owner, &trailer_count, &trailer_bytes) ||
        trailer_count > H2_MAX_HEADER_FIELDS || trailer_bytes > owner->max_header_bytes ||
        (trailer_count != 0 && stream->response_body_forbidden)) {
        zend_value_error("Invalid or oversized HTTP/2 response trailers.");
        RETURN_THROWS();
    }
    if (trailer_count > 0) {
        trailer_bytes = 2 * (trailer_bytes + trailer_count * sizeof(nghttp2_nv));
        if (trailer_bytes > owner->max_buffered_bytes - (owner->buffered_bytes > owner->max_buffered_bytes ? owner->max_buffered_bytes : owner->buffered_bytes)) {
            zend_value_error("HTTP/2 response trailers exceed session memory limit.");
            RETURN_THROWS();
        }
        stream->response_trailers = ecalloc(trailer_count, sizeof(nghttp2_nv));
        ZEND_HASH_FOREACH_STR_KEY_VAL(trailers, key, value) {
            if (Z_TYPE_P(value) == IS_ARRAY) {
                zval *item;
                ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(value), item) {
                    h2_copy_trailer(&stream->response_trailers[stream->response_trailer_count++], key, item);
                } ZEND_HASH_FOREACH_END();
            } else {
                h2_copy_trailer(&stream->response_trailers[stream->response_trailer_count++], key, value);
            }
        } ZEND_HASH_FOREACH_END();
        stream->response_trailer_bytes = trailer_bytes;
        owner->buffered_bytes += trailer_bytes;
    }
    stream->response_finish_requested = 1;
    if (stream->response_deferred) {
        int result = nghttp2_session_resume_data(owner->session, stream->id);
        if (result != 0) {
            owner->closed = 1;
            h2_throw("Failed to resume HTTP/2 response data provider.");
            RETURN_THROWS();
        }
        stream->response_deferred = 0;
    }
    RETURN_TRUE;
}

ZEND_BEGIN_ARG_INFO_EX(arginfo_h2_cancel_response_stream, 0, 0, 1)
    ZEND_ARG_TYPE_INFO(0, streamId, IS_LONG, 0)
ZEND_END_ARG_INFO()

PHP_METHOD(Http2Session, cancelResponseStream)
{
    zend_long stream_id;
    h2_session *owner = Z_H2_SESSION_P(ZEND_THIS);
    h2_stream *stream;
    int result;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_LONG(stream_id)
    ZEND_PARSE_PARAMETERS_END();
    stream = stream_id > 0 && stream_id <= INT32_MAX ? h2_find_stream(owner, (int32_t)stream_id) : NULL;
    if (owner->session == NULL || owner->closed || !owner->streaming_mode || stream == NULL || !stream->response_streaming || stream->native_closed) {
        zend_throw_exception(spl_ce_LogicException, "HTTP/2 streaming response is unavailable.", 0);
        RETURN_THROWS();
    }
    if (stream->response_finish_requested) RETURN_TRUE;
    result = nghttp2_submit_rst_stream(owner->session, NGHTTP2_FLAG_NONE, stream->id, NGHTTP2_CANCEL);
    if (result != 0) {
        h2_throw("Failed to cancel the HTTP/2 streaming response.");
        RETURN_THROWS();
    }
    stream->response_finish_requested = 1;
    stream->response_deferred = 0;
    if (stream->response_alloc_bytes > 0) {
        owner->buffered_bytes = owner->buffered_bytes >= stream->response_alloc_bytes
            ? owner->buffered_bytes - stream->response_alloc_bytes
            : 0;
        stream->response_alloc_bytes = 0;
    }
    h2_free_chunks(stream->response_head);
    stream->response_head = NULL;
    stream->response_tail = NULL;
    stream->response_queued = 0;
    RETURN_TRUE;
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
        if (wire_len == 0) {
            if (owner->draining && !owner->drain_probe_queued) {
                if (h2_queue_drain_probe(owner) != 0) {
                    owner->closed = 1;
                    smart_str_free(&output);
                    h2_throw("HTTP/2 drain probe exceeded the configured output limit.");
                    RETURN_THROWS();
                }
                continue;
            }
            break;
        }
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

ZEND_BEGIN_ARG_INFO_EX(arginfo_h2_begin_drain, 0, 0, 0)
ZEND_END_ARG_INFO()

PHP_METHOD(Http2Session, beginDrain)
{
    h2_session *owner = Z_H2_SESSION_P(ZEND_THIS);
    uint64_t token;

    ZEND_PARSE_PARAMETERS_NONE();
    if (owner->session == NULL || owner->closed) {
        zend_throw_exception(spl_ce_LogicException, "HTTP/2 session is not open.", 0);
        RETURN_THROWS();
    }
    if (owner->draining) {
        RETURN_TRUE;
    }

    owner->draining = 1;
    token = (uint64_t)(uintptr_t)owner ^ ((uint64_t)(uintptr_t)owner->session << 19);
    for (size_t i = 0; i < sizeof(owner->drain_ping_token); i++) {
        owner->drain_ping_token[i] = (uint8_t)(token >> ((sizeof(owner->drain_ping_token) - 1 - i) * 8));
    }
    RETURN_TRUE;
}

ZEND_BEGIN_ARG_INFO_EX(arginfo_h2_finish_drain, 0, 0, 0)
ZEND_END_ARG_INFO()

PHP_METHOD(Http2Session, finishDrain)
{
    h2_session *owner = Z_H2_SESSION_P(ZEND_THIS);
    h2_stream *stream;
    int result;

    ZEND_PARSE_PARAMETERS_NONE();
    if (owner->session == NULL || owner->closed) {
        zend_throw_exception(spl_ce_LogicException, "HTTP/2 session is not open.", 0);
        RETURN_THROWS();
    }
    if (!owner->draining) {
        zend_throw_exception(spl_ce_LogicException, "HTTP/2 drain has not been started.", 0);
        RETURN_THROWS();
    }
    if (owner->drain_finalized) {
        RETURN_TRUE;
    }
    if (!owner->drain_grace_elapsed) {
        zend_throw_exception(spl_ce_LogicException, "HTTP/2 drain grace period has not elapsed.", 0);
        RETURN_THROWS();
    }

    result = nghttp2_submit_goaway(owner->session, NGHTTP2_FLAG_NONE, owner->last_processed_stream_id,
                                   NGHTTP2_NO_ERROR, NULL, 0);
    if (result != 0) {
        h2_throw("Failed to submit the final HTTP/2 GOAWAY frame.");
        RETURN_THROWS();
    }
    owner->drain_finalized = 1;
    for (stream = owner->streams; stream != NULL; stream = stream->next) {
        if (stream->id > owner->last_processed_stream_id) {
            h2_reset_stream(owner, stream, NGHTTP2_REFUSED_STREAM);
        }
    }
    RETURN_TRUE;
}

ZEND_BEGIN_ARG_INFO_EX(arginfo_h2_pending_streams, 0, 0, 0)
ZEND_END_ARG_INFO()

PHP_METHOD(Http2Session, hasPendingStreams)
{
    h2_session *owner = Z_H2_SESSION_P(ZEND_THIS);
    ZEND_PARSE_PARAMETERS_NONE();
    RETURN_BOOL(owner->active_streams != 0);
}

ZEND_BEGIN_ARG_INFO_EX(arginfo_h2_drain_complete, 0, 0, 0)
ZEND_END_ARG_INFO()

PHP_METHOD(Http2Session, isDrainComplete)
{
    h2_session *owner = Z_H2_SESSION_P(ZEND_THIS);
    ZEND_PARSE_PARAMETERS_NONE();
    RETURN_BOOL(owner->drain_finalized && owner->active_streams == 0 &&
                owner->output_len == 0 && owner->output_offset == 0 &&
                (owner->session == NULL || nghttp2_session_want_write(owner->session) == 0));
}

ZEND_BEGIN_ARG_INFO_EX(arginfo_h2_drain_grace_elapsed, 0, 0, 0)
ZEND_END_ARG_INFO()

PHP_METHOD(Http2Session, isDrainGracePeriodElapsed)
{
    ZEND_PARSE_PARAMETERS_NONE();
    RETURN_BOOL(Z_H2_SESSION_P(ZEND_THIS)->drain_grace_elapsed);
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
    PHP_ME(Http2Session, receiveStreaming, arginfo_h2_receive_streaming, ZEND_ACC_PUBLIC)
    PHP_ME(Http2Session, readRequestBody, arginfo_h2_read_request_body, ZEND_ACC_PUBLIC)
    PHP_ME(Http2Session, isRequestBodyComplete, arginfo_h2_request_body_state, ZEND_ACC_PUBLIC)
    PHP_ME(Http2Session, isRequestBodyCancelled, arginfo_h2_request_body_state, ZEND_ACC_PUBLIC)
    PHP_ME(Http2Session, cancelRequestBody, arginfo_h2_request_body_state, ZEND_ACC_PUBLIC)
    PHP_ME(Http2Session, takeClosedStreams, arginfo_h2_take_closed_streams, ZEND_ACC_PUBLIC)
    PHP_ME(Http2Session, hasClosedStreamOverflow, arginfo_h2_closed_stream_overflow, ZEND_ACC_PUBLIC)
    PHP_ME(Http2Session, releaseRequestStream, arginfo_h2_release_request_stream, ZEND_ACC_PUBLIC)
    PHP_ME(Http2Session, requestTrailers, arginfo_h2_request_body_state, ZEND_ACC_PUBLIC)
    PHP_ME(Http2Session, submitResponse, arginfo_h2_response, ZEND_ACC_PUBLIC)
    PHP_ME(Http2Session, submitResponseStream, arginfo_h2_submit_response_stream, ZEND_ACC_PUBLIC)
    PHP_ME(Http2Session, responseWritableBytes, arginfo_h2_response_stream_capacity, ZEND_ACC_PUBLIC)
    PHP_ME(Http2Session, writeResponseChunk, arginfo_h2_write_response_chunk, ZEND_ACC_PUBLIC)
    PHP_ME(Http2Session, finishResponseStream, arginfo_h2_finish_response_stream, ZEND_ACC_PUBLIC)
    PHP_ME(Http2Session, cancelResponseStream, arginfo_h2_cancel_response_stream, ZEND_ACC_PUBLIC)
    PHP_ME(Http2Session, drain, arginfo_h2_drain, ZEND_ACC_PUBLIC)
    PHP_ME(Http2Session, beginDrain, arginfo_h2_begin_drain, ZEND_ACC_PUBLIC)
    PHP_ME(Http2Session, finishDrain, arginfo_h2_finish_drain, ZEND_ACC_PUBLIC)
    PHP_ME(Http2Session, isClosed, arginfo_h2_closed, ZEND_ACC_PUBLIC)
    PHP_ME(Http2Session, hasPendingResponses, arginfo_h2_pending, ZEND_ACC_PUBLIC)
    PHP_ME(Http2Session, hasPendingStreams, arginfo_h2_pending_streams, ZEND_ACC_PUBLIC)
    PHP_ME(Http2Session, isDrainComplete, arginfo_h2_drain_complete, ZEND_ACC_PUBLIC)
    PHP_ME(Http2Session, isDrainGracePeriodElapsed, arginfo_h2_drain_grace_elapsed, ZEND_ACC_PUBLIC)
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
