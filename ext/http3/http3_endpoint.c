/*
 * Localzet Server HTTP/3 extension
 * Copyright © 2016-2026 Localzet Group. All rights reserved.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

#ifdef HAVE_CONFIG_H
# include "config.h"
#endif

#include "php.h"
#include "main/php_streams.h"
#include "php_localzet_http3.h"
#include "Zend/zend_exceptions.h"
#include "ext/spl/spl_exceptions.h"
#include "ext/standard/info.h"
#include <ngtcp2/ngtcp2.h>
#include <ngtcp2/ngtcp2_crypto.h>
#include <ngtcp2/ngtcp2_crypto_gnutls.h>
#include <nghttp3/nghttp3.h>
#include <gnutls/gnutls.h>
#include <gnutls/crypto.h>
#include <arpa/inet.h>
#include <sys/socket.h>
#include <fcntl.h>
#ifdef __linux__
# include <linux/errqueue.h>
# include <netinet/ip_icmp.h>
# include <netinet/icmp6.h>
#endif
#include <time.h>
#include <stdint.h>
#include <inttypes.h>
#include <stdatomic.h>
#include <errno.h>
#include <limits.h>
#include <stdlib.h>
#include <string.h>

#define H3_DEFAULT_MAX_CONNECTIONS 1024
#define H3_DEFAULT_MAX_HALF_OPEN 128
#define H3_DEFAULT_MAX_STREAMS 100
#define H3_DEFAULT_MAX_HEADER_BYTES (16U * 1024U)
#define H3_DEFAULT_MAX_HEADER_COUNT 100
#define H3_DEFAULT_MAX_BODY_BYTES (1024U * 1024U)
#define H3_DEFAULT_MAX_BUFFER_BYTES (8U * 1024U * 1024U)
#define H3_DEFAULT_IDLE_TIMEOUT_MS 30000
#define H3_DEFAULT_MAX_OUTPUT_BYTES (1024U * 1024U)
#define H3_MAX_CONNECTIONS 8192
#define H3_MAX_STREAMS 10000
#define H3_MAX_HEADER_BYTES (1024U * 1024U)
#define H3_MAX_HEADER_COUNT 4096
#define H3_MAX_BODY_BYTES (64U * 1024U * 1024U)
#define H3_MAX_BUFFER_BYTES (128U * 1024U * 1024U)
#define H3_MAX_OUTPUT_BYTES (1024U * 1024U)
#define H3_MAX_DATAGRAM_BYTES 65535
#define H3_MAX_TOTAL_BUFFER_BYTES (128U * 1024U * 1024U)
#define H3_MIN_INITIAL_DATAGRAM_BYTES 1200U
#define H3_QUIC_MAX_CID 18
#define H3_QUIC_DATAGRAM_CHUNK 65535
/* Консервативный лимит raw DATAGRAM: без фрагментации и зависимости от PMTUD. */
#define QUIC_RAW_MAX_UDP_PAYLOAD 1452U
#define QUIC_MAX_DATAGRAM_FRAME_SIZE 1452U
#define QUIC_DEFAULT_DATAGRAM_PAYLOAD 1100U
#define QUIC_MAX_DATAGRAM_PAYLOAD (QUIC_RAW_MAX_UDP_PAYLOAD - 64U)
#define QUIC_MAX_DATAGRAM_EVENT_BYTES (1024U * 1024U)
#define H3_RETRY_TOKEN_TTL_NS (10 * 60 * NGTCP2_SECONDS)

static atomic_int h3_random_failed = 0;

typedef struct _h3_connection h3_connection;
typedef struct _h3_stream h3_stream;

typedef struct _h3_header {
    struct _h3_header *next;
    zend_string *name;
    zend_string *value;
} h3_header;

struct _h3_stream {
    h3_stream *next;
    int64_t id;
    zend_string *method;
    zend_string *scheme;
    zend_string *authority;
    zend_string *path;
    zval headers;
    zval trailers;
    char *body;
    size_t body_len;
    size_t body_cap;
    size_t header_bytes;
    size_t header_count;
    size_t response_offset;
    size_t response_trailer_count;
    char *response_body;
    size_t response_len;
    size_t buffered_bytes;
    uint64_t content_length;
    uint64_t request_received;
    size_t request_unconsumed;
    zend_bool trailers_started;
    zend_bool complete;
    zend_bool response_submitted;
    zend_bool content_length_seen;
    zend_bool request_headers_dispatched;
    zend_bool request_reset_dispatched;
    zend_bool response_streaming;
    zend_bool response_body_forbidden;
    zend_bool response_finish_requested;
    zend_bool response_trailers_submitted;
    /* Клиентский исходящий буфер живёт отдельно от входящего ответа. */
    size_t request_retained_bytes;
    unsigned int response_status;
    zend_bool final_headers;
    zend_bool request_cancelled;
    zend_bool download_streaming;
    uint64_t download_received;
    zend_bool upload_streaming;
    zend_bool upload_finished;
    zend_bool upload_length_seen;
    uint64_t upload_length;
    uint64_t upload_accepted;
    size_t upload_acked;
    zend_bool raw_fin_sent;
    uint64_t raw_recv_offset;
    uint64_t raw_send_base;
    size_t raw_acked_bytes;
    zend_bool raw_incremental_write;
    zend_bool raw_finish_requested;
    zend_bool raw_read_cancelled;
    zend_bool raw_write_cancelled;
};

typedef struct _h3_output {
    struct _h3_output *next;
    uint64_t connection_id;
    char *address;
    size_t address_len;
    char local_address[INET6_ADDRSTRLEN + 21];
    size_t local_address_len;
    uint8_t *datagram;
    size_t datagram_len;
} h3_output;

typedef struct _h3_event {
    struct _h3_event *next;
    zval value;
    size_t buffered_bytes;
    uint64_t credit_connection_id;
    int64_t credit_stream_id;
    size_t credit_bytes;
    zend_bool raw_datagram;
} h3_event;

/* Учёт переданного приложению кредита живёт дольше native stream:
 * приложение может дочитать uni-поток уже после stream_close. */
typedef struct _quic_receive_credit {
    struct _quic_receive_credit *next;
    int64_t stream_id;
    size_t bytes;
} quic_receive_credit;

struct _h3_connection {
    h3_connection *next;
    struct _h3_endpoint *endpoint;
    uint64_t id;
    ngtcp2_conn *quic;
    nghttp3_conn *http;
    gnutls_session_t tls;
    zend_string *server_name;
    ngtcp2_crypto_conn_ref conn_ref;
    ngtcp2_cid initial_dcid;
    uint8_t initial_route_key[32];
    zend_bool initial_route_registered;
    ngtcp2_cid server_scid;
    ngtcp2_cid cids[8];
    size_t cid_count;
    struct sockaddr_storage remote;
    socklen_t remote_len;
    struct sockaddr_storage local;
    socklen_t local_len;
    struct sockaddr_storage pending_local;
    socklen_t pending_local_len;
    char remote_text[INET6_ADDRSTRLEN + 21];
    size_t output_bytes;
    size_t buffered_bytes;
    size_t streams_seen;
    size_t raw_pending_bytes;
    size_t raw_delivered_bytes;
    uint64_t raw_close_error;
    uint64_t last_tracked_datagram_id;
    quic_receive_credit *raw_receive_credits;
    zend_bool raw_credit_changed;
    h3_stream *streams;
    uint64_t created_at_ns;
    uint64_t shutdown_deadline_ns;
    zend_bool shutdown_notice_sent;
    zend_bool shutdown_started;
    zend_bool initial_keys_installed;
    zend_bool peer_goaway;
    int64_t peer_goaway_id;
    zend_bool connected;
    zend_bool closing;
};

typedef struct _h3_endpoint {
    gnutls_certificate_credentials_t credentials;
    size_t max_connections;
    size_t max_half_open_connections;
    size_t max_streams;
    size_t max_header_bytes;
    size_t max_header_count;
    size_t max_body_bytes;
    size_t max_buffer_bytes;
    size_t max_output_bytes;
    uint64_t idle_timeout_ms;
    size_t connection_count;
    size_t half_open_count;
    size_t output_bytes;
    size_t total_buffered_bytes;
    h3_connection *connections;
    HashTable cid_routes;
    HashTable initial_routes;
    HashTable id_routes;
    h3_output *output_head;
    h3_output *output_tail;
    h3_event *event_head;
    h3_event *event_tail;
    uint8_t reset_secret[32];
    uint8_t retry_secret[32];
    uint8_t routing_secret[32];
    uint8_t worker_route_key[32];
    size_t worker_id;
    zend_bool worker_routing;
    uint64_t next_connection_id;
    zend_bool initialized;
    zend_bool draining;
    zend_bool raw_mode;
    size_t allow_rebinding;
    size_t allow_ip_migration;
    size_t client_migration;
    size_t client_ipv6_scope;
    size_t local_address_metadata;
    zend_bool local_is_server;
    size_t streaming_requests;
    size_t streaming_receive;
    size_t manual_receive_credit;
    size_t max_datagram_frame_size;
    size_t max_datagram_payload_size;
    size_t max_tx_udp_payload_size;
    size_t pmtud;
    size_t datagram_event_bytes;
    zend_string *raw_alpn;
    zend_object std;
} h3_endpoint;

static zend_class_entry *h3_endpoint_ce;
static zend_class_entry *quic_endpoint_ce;
static zend_object_handlers h3_endpoint_handlers;
static void h3_connection_destroy(h3_connection *connection);
static int quic_stream_lifecycle_event(h3_connection *, const char *, int64_t, uint64_t, zend_bool);
static int h3_setup_http(h3_connection *connection);
static void h3_stream_destroy(h3_stream *stream);
static int h3_recv_body(nghttp3_conn *, int64_t, const uint8_t *, size_t, void *, void *);
static int h3_begin_headers(nghttp3_conn *, int64_t, void *, void *);
static int h3_recv_header(nghttp3_conn *, int64_t, int32_t, nghttp3_rcbuf *, nghttp3_rcbuf *, uint8_t, void *, void *);
static int h3_begin_trailers(nghttp3_conn *, int64_t, void *, void *);
static int h3_end_headers(nghttp3_conn *, int64_t, int, void *, void *);
static int h3_end_stream(nghttp3_conn *, int64_t, void *, void *);
static int h3_http_stream_close(nghttp3_conn *, int64_t, uint64_t, void *, void *);
static int h3_deferred_consume(nghttp3_conn *, int64_t, size_t, void *, void *);
static int h3_recv_stream_data(ngtcp2_conn *, uint32_t, int64_t, uint64_t, const uint8_t *, size_t, void *, void *);
static nghttp3_ssize h3_read_response_body(nghttp3_conn *, int64_t, nghttp3_vec *, size_t, uint32_t *, void *, void *);

static uint64_t h3_now_ns(void)
{
    struct timespec ts;
    if (clock_gettime(CLOCK_MONOTONIC, &ts) != 0) return 0;
    return (uint64_t)ts.tv_sec * NGTCP2_SECONDS + (uint64_t)ts.tv_nsec;
}

static int h3_parse_address(const char *text, size_t len, struct sockaddr_storage *out,
                            socklen_t *out_len)
{
    char host[INET6_ADDRSTRLEN + 12];
    const char *port_text;
    uint32_t scope_id = 0;
    size_t host_len;
    unsigned long port;
    char *end = NULL;
    if (len == 0 || len > INET6_ADDRSTRLEN + 19 || memchr(text, '\0', len) != NULL) return -1;
    if (text[0] == '[') {
        const char *close = memchr(text, ']', len);
        if (close == NULL || (size_t)(close - text + 1) >= len || close[1] != ':') return -1;
        host_len = (size_t)(close - text - 1);
        if (host_len == 0 || host_len >= sizeof(host)) return -1;
        memcpy(host, text + 1, host_len);
        port_text = close + 2;
    } else {
        const char *colon = NULL;
        size_t i;
        for (i = 0; i < len; i++) if (text[i] == ':') colon = text + i;
        if (colon == NULL || memchr(text, ':', (size_t)(colon - text)) != NULL) return -1;
        host_len = (size_t)(colon - text);
        if (host_len == 0 || host_len >= sizeof(host)) return -1;
        memcpy(host, text, host_len);
        port_text = colon + 1;
    }
    host[host_len] = '\0';
    {
        char *zone = strchr(host, '%');
        if (zone != NULL) {
            /* Числовой ifindex, без имён интерфейсов, знака и leading zero. */
            if (text[0] != '[' || zone[1] < '1' || zone[1] > '9') return -1;
            *zone++ = '\0';
            for (; *zone; ++zone) {
                unsigned int digit;
                if (*zone < '0' || *zone > '9') return -1;
                digit = (unsigned int)(*zone - '0');
                if (scope_id > ((uint32_t)INT_MAX - digit) / 10) return -1;
                scope_id = scope_id * 10 + digit;
            }
        }
    }
    if (*port_text == '\0') return -1;
    port = strtoul(port_text, &end, 10);
    if (end == port_text || *end != '\0' || port == 0 || port > 65535) return -1;
    memset(out, 0, sizeof(*out));
    if (inet_pton(AF_INET, host, &((struct sockaddr_in *)out)->sin_addr) == 1) {
        if (scope_id != 0) return -1;
        struct sockaddr_in *v4 = (struct sockaddr_in *)out;
        v4->sin_family = AF_INET;
        v4->sin_port = htons((uint16_t)port);
        *out_len = sizeof(*v4);
        return 0;
    }
    if (inet_pton(AF_INET6, host, &((struct sockaddr_in6 *)out)->sin6_addr) == 1) {
        struct sockaddr_in6 *v6 = (struct sockaddr_in6 *)out;
        /* Link-local всегда требует scope, global/loopback не имеют зоны. */
        if (!!IN6_IS_ADDR_LINKLOCAL(&v6->sin6_addr) != (scope_id != 0)) return -1;
        v6->sin6_family = AF_INET6;
        v6->sin6_port = htons((uint16_t)port);
        v6->sin6_scope_id = scope_id;
        *out_len = sizeof(*v6);
        return 0;
    }
    return -1;
}

static size_t h3_format_address(const struct sockaddr_storage *address, char *out, size_t cap)
{
    char host[INET6_ADDRSTRLEN];
    int n;
    if (address->ss_family == AF_INET) {
        const struct sockaddr_in *v4 = (const struct sockaddr_in *)address;
        if (inet_ntop(AF_INET, &v4->sin_addr, host, sizeof(host)) == NULL) return 0;
        n = snprintf(out, cap, "%s:%u", host, (unsigned)ntohs(v4->sin_port));
    } else if (address->ss_family == AF_INET6) {
        const struct sockaddr_in6 *v6 = (const struct sockaddr_in6 *)address;
        if (inet_ntop(AF_INET6, &v6->sin6_addr, host, sizeof(host)) == NULL) return 0;
        if (v6->sin6_scope_id)
            n = snprintf(out, cap, "[%s%%%u]:%u", host, (unsigned)v6->sin6_scope_id,
                         (unsigned)ntohs(v6->sin6_port));
        else n = snprintf(out, cap, "[%s]:%u", host, (unsigned)ntohs(v6->sin6_port));
    } else return 0;
    return n > 0 && (size_t)n < cap ? (size_t)n : 0;
}

static uint32_t quic_scope_id(const struct sockaddr_storage *addr)
{
    return addr->ss_family == AF_INET6 ? ((const struct sockaddr_in6 *)addr)->sin6_scope_id : 0;
}

/* Два link-local конца одного пути должны принадлежать одной зоне.
 * Global peer/source допустим, интерфейс в этом случае задаёт scoped конец. */
static zend_bool quic_scopes_compatible(const struct sockaddr_storage *a, const struct sockaddr_storage *b)
{
    uint32_t sa = quic_scope_id(a), sb = quic_scope_id(b);
    return !sa || !sb || sa == sb;
}

static ngtcp2_conn *h3_tls_get_conn(ngtcp2_crypto_conn_ref *ref)
{
    return ((h3_connection *)ref->user_data)->quic;
}

static void h3_event_enqueue(h3_endpoint *endpoint, const char *type,
                             h3_connection *connection, const char *reason)
{
    h3_event *event = ecalloc(1, sizeof(*event));
    array_init(&event->value);
    event->buffered_bytes = 0;
    add_assoc_string(&event->value, "type", (char *)type);
    add_assoc_long(&event->value, "connection_id", (zend_long)connection->id);
    add_assoc_string(&event->value, "remote_address", connection->remote_text);
    if (connection->endpoint->local_address_metadata) {
        char local[INET6_ADDRSTRLEN + 21];
        size_t len = h3_format_address(&connection->local, local, sizeof(local));
        if (len) add_assoc_stringl(&event->value, "local_address", local, len);
    }
    if (reason != NULL) add_assoc_string(&event->value, "reason", (char *)reason);
    event->next = NULL;
    if (endpoint->event_tail != NULL) endpoint->event_tail->next = event;
    else endpoint->event_head = event;
    endpoint->event_tail = event;
}

static int h3_output_enqueue_datagram(h3_endpoint *endpoint, uint64_t connection_id,
                                      const struct sockaddr_storage *remote,
                                      const uint8_t *data, size_t len)
{
    h3_output *output;
    size_t addr_len;
    if (len == 0 || len > H3_MAX_DATAGRAM_BYTES || len > endpoint->max_output_bytes
        || endpoint->output_bytes > endpoint->max_output_bytes - len) {
        return -1;
    }
    output = emalloc(sizeof(*output));
    output->datagram = emalloc(len);
    memcpy(output->datagram, data, len);
    output->datagram_len = len;
    output->connection_id = connection_id;
    output->address = emalloc(INET6_ADDRSTRLEN + 21);
    addr_len = h3_format_address(remote, output->address, INET6_ADDRSTRLEN + 21);
    if (addr_len == 0) {
        efree(output->address);
        efree(output->datagram);
        efree(output);
        return -1;
    }
    output->address_len = addr_len;
    output->local_address_len = 0;
    output->next = NULL;
    if (endpoint->output_tail != NULL) endpoint->output_tail->next = output;
    else endpoint->output_head = output;
    endpoint->output_tail = output;
    endpoint->output_bytes += len;
    return 0;
}

/* ngtcp2 возвращает путь конкретного пакета, включая PATH_CHALLENGE.
 * Используем отдельное storage: encoder не должен менять sockaddr соединения. */
static void h3_output_enqueue(h3_connection *connection, const ngtcp2_path *path, const uint8_t *data, size_t len)
{
    h3_endpoint *endpoint = connection->endpoint;
    struct sockaddr_storage remote, local;
    char local_address[INET6_ADDRSTRLEN + 21];
    size_t local_address_len = 0;
    if (path->remote.addr == NULL || path->remote.addrlen > sizeof(remote)
        || path->remote.addrlen == 0) {
        connection->closing = 1;
        return;
    }
    memset(&remote, 0, sizeof(remote));
    memcpy(&remote, path->remote.addr, path->remote.addrlen);
    if (endpoint->client_migration || endpoint->local_address_metadata) {
        if (path->local.addr == NULL || path->local.addrlen == 0
            || path->local.addrlen > sizeof(local)) {
            connection->closing = 1;
            return;
        }
        memset(&local, 0, sizeof(local));
        memcpy(&local, path->local.addr, path->local.addrlen);
        local_address_len = h3_format_address(&local, local_address, sizeof(local_address));
        if (!local_address_len) {
            connection->closing = 1;
            return;
        }
    }
    if (len > endpoint->max_output_bytes
        || connection->output_bytes > endpoint->max_output_bytes - len
        || h3_output_enqueue_datagram(endpoint, connection->id, &remote, data, len) != 0) {
        connection->closing = 1;
        return;
    }
    if (local_address_len) {
        memcpy(endpoint->output_tail->local_address, local_address, local_address_len + 1);
        endpoint->output_tail->local_address_len = local_address_len;
    }
    connection->output_bytes += len;
}

static void h3_emit_packets(h3_connection *connection)
{
    uint8_t packet[H3_QUIC_DATAGRAM_CHUNK];
    ngtcp2_pkt_info pi;
    ngtcp2_path_storage path;
    unsigned int emitted;
    if (connection->endpoint->local_is_server && !connection->initial_keys_installed) return;
    ngtcp2_path_storage_zero(&path);
    for (emitted = 0; emitted < 32; emitted++) {
        ngtcp2_ssize n;
        if (connection->http != NULL) {
            nghttp3_vec h3_vec[16];
            ngtcp2_vec q_vec[16];
            int64_t stream_id = -1;
            int fin = 0;
            nghttp3_ssize count = nghttp3_conn_writev_stream(connection->http, &stream_id,
                                                              &fin, h3_vec, 16);
            ngtcp2_ssize accepted = -1;
            /* Do not keep ngtcp2's packet encoder pending across event-loop reads. */
            uint32_t flags = NGTCP2_WRITE_STREAM_FLAG_NONE;
            size_t i;
            if (count < 0) { connection->closing = 1; break; }
            for (i = 0; i < (size_t)count; i++) {
                q_vec[i].base = h3_vec[i].base;
                q_vec[i].len = h3_vec[i].len;
            }
            if (fin) flags |= NGTCP2_WRITE_STREAM_FLAG_FIN;
            n = ngtcp2_conn_writev_stream(connection->quic, &path.path, &pi, packet, sizeof(packet),
                                           &accepted, flags, stream_id, q_vec, (size_t)count, h3_now_ns());
            if (n == NGTCP2_ERR_STREAM_DATA_BLOCKED) {
                nghttp3_conn_block_stream(connection->http, stream_id);
                continue;
            }
            if (n == NGTCP2_ERR_STREAM_SHUT_WR) {
                nghttp3_conn_shutdown_stream_write(connection->http, stream_id);
                continue;
            }
            if (n < 0) { connection->closing = 1; break; }
            if (accepted >= 0 && nghttp3_conn_add_write_offset(connection->http, stream_id,
                                                                (size_t)accepted) != 0) {
                connection->closing = 1;
                break;
            }
        } else if (connection->endpoint->raw_mode && connection->connected) {
            h3_stream *stream;
            n = 0;
            /* Буфер неизменяем до ACK либо stream_close: ngtcp2 может
             * ссылаться на него при повторной передаче. FIN только на хвосте. */
            for (stream = connection->streams; stream != NULL; stream = stream->next) {
                ngtcp2_vec vec;
                ngtcp2_ssize accepted = -1;
                size_t remaining;
                uint32_t flags;
                if ((!stream->response_submitted && !stream->raw_incremental_write)
                    || stream->raw_fin_sent || stream->raw_write_cancelled) continue;
                remaining = stream->response_len - stream->response_offset;
                flags = (stream->response_submitted || stream->raw_finish_requested)
                    ? NGTCP2_WRITE_STREAM_FLAG_FIN : NGTCP2_WRITE_STREAM_FLAG_NONE;
                if (remaining == 0 && flags == NGTCP2_WRITE_STREAM_FLAG_NONE) continue;
                vec.base = remaining != 0
                    ? (uint8_t *)stream->response_body + stream->response_offset : NULL;
                vec.len = remaining;
                n = ngtcp2_conn_writev_stream(connection->quic, &path.path, &pi, packet, sizeof(packet),
                    &accepted, flags, stream->id,
                    remaining != 0 ? &vec : NULL, remaining != 0 ? 1 : 0, h3_now_ns());
                if (n == NGTCP2_ERR_STREAM_DATA_BLOCKED) {
                    n = 0;
                    continue;
                }
                if (n == NGTCP2_ERR_STREAM_SHUT_WR || n == NGTCP2_ERR_STREAM_NOT_FOUND) {
                    stream->raw_write_cancelled = 1;
                    n = 0;
                    continue;
                }
                if (n < 0) { connection->closing = 1; break; }
                if (accepted >= 0) {
                    stream->response_offset += (size_t)accepted;
                    if ((size_t)accepted == remaining && (flags & NGTCP2_WRITE_STREAM_FLAG_FIN))
                        stream->raw_fin_sent = 1;
                }
                if (n > 0) break;
            }
            if (connection->closing) break;
            if (n == 0)
                n = ngtcp2_conn_write_pkt(connection->quic, &path.path, &pi,
                                          packet, sizeof(packet), h3_now_ns());
        } else {
            n = ngtcp2_conn_write_pkt(connection->quic, &path.path, &pi,
                                      packet, sizeof(packet), h3_now_ns());
        }
        if (n < 0 && !connection->endpoint->local_is_server) connection->closing = 1;
        if (n <= 0 || atomic_load(&h3_random_failed)) break;
        h3_output_enqueue(connection, &path.path, packet, (size_t)n);
        if (connection->closing) break;
    }
}

static void h3_emit_close_packet(h3_connection *connection)
{
    uint8_t packet[NGTCP2_MAX_UDP_PAYLOAD_SIZE];
    ngtcp2_pkt_info pi;
    ngtcp2_path_storage path;
    ngtcp2_ccerr error;
    ngtcp2_ssize n;
    if (!connection->initial_keys_installed) return;
    ngtcp2_path_storage_zero(&path);
    ngtcp2_ccerr_default(&error);
    ngtcp2_ccerr_set_application_error(&error, connection->endpoint->raw_mode ? connection->raw_close_error : NGHTTP3_H3_NO_ERROR, NULL, 0);
    n = ngtcp2_conn_write_connection_close(connection->quic, &path.path, &pi,
                                           packet, sizeof(packet), &error, h3_now_ns());
    if (n > 0) h3_output_enqueue(connection, &path.path, packet, (size_t)n);
}

static h3_stream *h3_stream_find(h3_connection *connection, int64_t stream_id)
{
    h3_stream *stream;
    for (stream = connection->streams; stream != NULL; stream = stream->next) {
        if (stream->id == stream_id) return stream;
    }
    return NULL;
}

static void h3_stream_destroy(h3_stream *stream)
{
    if (stream->method != NULL) zend_string_release(stream->method);
    if (stream->scheme != NULL) zend_string_release(stream->scheme);
    if (stream->authority != NULL) zend_string_release(stream->authority);
    if (stream->path != NULL) zend_string_release(stream->path);
    if (!Z_ISUNDEF(stream->headers)) zval_ptr_dtor(&stream->headers);
    if (!Z_ISUNDEF(stream->trailers)) zval_ptr_dtor(&stream->trailers);
    if (stream->body != NULL) efree(stream->body);
    if (stream->response_body != NULL) efree(stream->response_body);
    efree(stream);
}

static zend_bool h3_header_name_valid(zend_string *name)
{
    size_t i;
    if (ZSTR_LEN(name) == 0) return 0;
    for (i = 0; i < ZSTR_LEN(name); i++) {
        unsigned char ch = (unsigned char)ZSTR_VAL(name)[i];
        if (ch == 0) return 0;
        if (!(ch >= 'A' && ch <= 'Z') && !(ch >= 'a' && ch <= 'z')
            && !(ch >= '0' && ch <= '9') && strchr("!#$%&'*+-.^_`|~", ch) == NULL) return 0;
    }
    return 1;
}

static zend_bool h3_header_value_valid(zend_string *value)
{
    size_t i;
    for (i = 0; i < ZSTR_LEN(value); i++) {
        unsigned char ch = (unsigned char)ZSTR_VAL(value)[i];
        if (ch == 0 || ch == '\r' || ch == '\n' || (ch < 0x20 && ch != '\t') || ch == 0x7f) return 0;
    }
    return 1;
}

static h3_stream *h3_stream_get(h3_connection *connection, nghttp3_conn *http,
                                int64_t stream_id, void *stream_user_data)
{
    h3_stream *stream = (h3_stream *)stream_user_data;
    if (stream != NULL) return stream;
    /* На клиенте только submitRequest создаёт пользовательский stream. */
    if (!connection->endpoint->local_is_server) return NULL;
    stream = ecalloc(1, sizeof(*stream));
    stream->id = stream_id;
    array_init(&stream->headers);
    array_init(&stream->trailers);
    stream->next = connection->streams;
    connection->streams = stream;
    if (nghttp3_conn_set_stream_user_data(http, stream_id, stream) != 0) {
        connection->streams = stream->next;
        h3_stream_destroy(stream);
        return NULL;
    }
    return stream;
}

static int h3_parse_u64(const char *text, size_t len, uint64_t *value)
{
    uint64_t parsed = 0;
    size_t i;
    if (len == 0) return -1;
    for (i = 0; i < len; i++) {
        unsigned int digit;
        if (text[i] < '0' || text[i] > '9') return -1;
        digit = (unsigned int)(text[i] - '0');
        if (parsed > (UINT64_MAX - digit) / 10) return -1;
        parsed = parsed * 10 + digit;
    }
    *value = parsed;
    return 0;
}

/* Для HTTP/3 единый per-connection бюджет учитывает входящие DATA,
 * даже если они уже переданы PHP, но кредит ещё не возвращён. */
static size_t h3_available_buffer(h3_connection *connection)
{
    size_t limit = connection->endpoint->max_buffer_bytes;
    if (connection->buffered_bytes > limit
        || connection->raw_pending_bytes > limit - connection->buffered_bytes)
        return 0;
    return limit - connection->buffered_bytes - connection->raw_pending_bytes;
}

static int h3_store_field(h3_connection *connection, h3_stream *stream,
                          nghttp3_rcbuf *name_buf, nghttp3_rcbuf *value_buf, zend_bool trailer)
{
    nghttp3_vec name = nghttp3_rcbuf_get_buf(name_buf);
    nghttp3_vec value = nghttp3_rcbuf_get_buf(value_buf);
    h3_endpoint *endpoint = connection->endpoint;
    zval *headers = trailer ? &stream->trailers : &stream->headers;
    zend_string *key;
    zval *list;
    size_t bytes;
    size_t i;
    if (name.len > SIZE_MAX - value.len) return -1;
    bytes = name.len + value.len;
    if (stream->header_count >= endpoint->max_header_count
        || bytes > endpoint->max_header_bytes - stream->header_bytes
        || bytes > h3_available_buffer(connection)
        || bytes > H3_MAX_TOTAL_BUFFER_BYTES - endpoint->total_buffered_bytes) return -1;
    stream->header_count++;
    stream->header_bytes += bytes;
    connection->buffered_bytes += bytes;
    endpoint->total_buffered_bytes += bytes;
    stream->buffered_bytes += bytes;
    for (i = 0; i < name.len; i++) {
        unsigned char ch = name.base[i];
        if (ch == 0 || (ch >= 'A' && ch <= 'Z')) return -1;
        if (ch == ':' && i == 0) continue;
        if (!(ch >= 'a' && ch <= 'z') && !(ch >= '0' && ch <= '9')
            && strchr("!#$%&'*+-.^_`|~", ch) == NULL) return -1;
    }
    for (i = 0; i < value.len; i++) {
        if (value.base[i] == 0 || value.base[i] == '\r' || value.base[i] == '\n'
            || (value.base[i] < 0x20 && value.base[i] != '\t') || value.base[i] == 0x7f) return -1;
    }
    if (name.len > 0 && name.base[0] == ':') {
        zend_string **slot = NULL;
        if (trailer) return -1;
        if (!endpoint->local_is_server) {
            uint64_t status;
            if (stream->response_status != 0 || name.len != 7
                || memcmp(name.base, ":status", 7) != 0 || value.len != 3
                || h3_parse_u64((const char *)value.base, value.len, &status) != 0
                || status < 100 || status > 599 || status == 101) return -1;
            stream->response_status = (unsigned int)status;
            return 0;
        }
        if (name.len == 7 && memcmp(name.base, ":method", 7) == 0) slot = &stream->method;
        else if (name.len == 7 && memcmp(name.base, ":scheme", 7) == 0) slot = &stream->scheme;
        else if (name.len == 10 && memcmp(name.base, ":authority", 10) == 0) slot = &stream->authority;
        else if (name.len == 5 && memcmp(name.base, ":path", 5) == 0) slot = &stream->path;
        else return -1;
        if (*slot != NULL) return -1;
        *slot = zend_string_init((const char *)value.base, value.len, 0);
        return 0;
    }
    key = zend_string_init((const char *)name.base, name.len, 0);
    if (zend_string_equals_literal(key, "connection")
        || zend_string_equals_literal(key, "proxy-connection")
        || zend_string_equals_literal(key, "keep-alive")
        || zend_string_equals_literal(key, "transfer-encoding")
        || zend_string_equals_literal(key, "upgrade")) {
        zend_string_release(key);
        return -1;
    }
    if (zend_string_equals_literal(key, "te")
        && (value.len != 8 || memcmp(value.base, "trailers", 8) != 0)) {
        zend_string_release(key);
        return -1;
    }
    if (zend_string_equals_literal(key, "host") && !trailer && stream->authority != NULL
        && (ZSTR_LEN(stream->authority) != value.len
            || zend_binary_strcasecmp(ZSTR_VAL(stream->authority), ZSTR_LEN(stream->authority),
                                      (const char *)value.base, value.len) != 0)) {
        zend_string_release(key);
        return -1;
    }
    if (zend_string_equals_literal(key, "content-length")) {
        uint64_t parsed;
        if (trailer || stream->content_length_seen
            || h3_parse_u64((const char *)value.base, value.len, &parsed) != 0
            || (stream->download_streaming && parsed > UINT64_C(0x3fffffffffffffff))
            || (parsed > endpoint->max_body_bytes && !stream->download_streaming
                && !(endpoint->local_is_server && endpoint->streaming_requests)
                && (endpoint->local_is_server
                    || (!zend_string_equals_literal(stream->method, "HEAD")
                        && stream->response_status != 304)))) {
            zend_string_release(key);
            return -1;
        }
        stream->content_length_seen = 1;
        stream->content_length = parsed;
    }
    list = zend_hash_find(Z_ARRVAL_P(headers), key);
    if (list == NULL) {
        zval values;
        array_init(&values);
        add_next_index_stringl(&values, (const char *)value.base, value.len);
        zend_hash_add_new(Z_ARRVAL_P(headers), key, &values);
    } else {
        add_next_index_stringl(list, (const char *)value.base, value.len);
    }
    zend_string_release(key);
    return 0;
}

static int h3_begin_headers(nghttp3_conn *http, int64_t stream_id,
                            void *conn_user_data, void *stream_user_data)
{
    h3_connection *connection = (h3_connection *)conn_user_data;
    if (!connection->endpoint->local_is_server) {
        h3_stream *stream = (h3_stream *)stream_user_data;
        return stream != NULL && !stream->final_headers && !stream->complete
            ? 0 : NGHTTP3_ERR_CALLBACK_FAILURE;
    }
    return h3_stream_get(connection, http, stream_id, stream_user_data) != NULL ? 0 : NGHTTP3_ERR_CALLBACK_FAILURE;
}

static int h3_recv_header(nghttp3_conn *http, int64_t stream_id, int32_t token,
                          nghttp3_rcbuf *name, nghttp3_rcbuf *value, uint8_t flags,
                          void *conn_user_data, void *stream_user_data)
{
    h3_connection *connection = (h3_connection *)conn_user_data;
    h3_stream *stream = h3_stream_get(connection, http, stream_id, stream_user_data);
    (void)token;
    (void)flags;
    return stream != NULL && h3_store_field(connection, stream, name, value,
                                             stream->trailers_started) == 0
        ? 0 : NGHTTP3_ERR_CALLBACK_FAILURE;
}

static int h3_begin_trailers(nghttp3_conn *http, int64_t stream_id,
                             void *conn_user_data, void *stream_user_data)
{
    h3_connection *connection = (h3_connection *)conn_user_data;
    h3_stream *stream = h3_stream_get(connection, http, stream_id, stream_user_data);
    if (stream == NULL || (!connection->endpoint->local_is_server
        && (!stream->final_headers || stream->trailers_started || stream->complete)))
        return NGHTTP3_ERR_CALLBACK_FAILURE;
    stream->trailers_started = 1;
    return 0;
}

/* DATA не возвращает транспортный кредит до передачи события в PHP.
 * Объём очереди ограничен; FIN и trailers остаются отдельным terminal event. */
static int h3_enqueue_response_data(h3_connection *connection, h3_stream *stream,
                                    const uint8_t *data, size_t len)
{
    h3_endpoint *endpoint = connection->endpoint;
    h3_event *event;
    size_t charge;
    if (len == 0) return 0;
    if (len > UINT64_C(0x3fffffffffffffff) - stream->download_received
        || (stream->content_length_seen
            && (stream->download_received > stream->content_length
                || len > stream->content_length - stream->download_received))
        || len > h3_available_buffer(connection)
        || len > SIZE_MAX - 256)
        return NGHTTP3_ERR_CALLBACK_FAILURE;
    charge = len + 256;
    if (charge > H3_MAX_TOTAL_BUFFER_BYTES - endpoint->total_buffered_bytes)
        return NGHTTP3_ERR_CALLBACK_FAILURE;
    event = ecalloc(1, sizeof(*event));
    event->buffered_bytes = charge;
    event->credit_connection_id = connection->id;
    event->credit_stream_id = stream->id;
    event->credit_bytes = len;
    array_init(&event->value);
    add_assoc_string(&event->value, "type", "response_data");
    add_assoc_long(&event->value, "connection_id", (zend_long)connection->id);
    add_assoc_long(&event->value, "stream_id", (zend_long)stream->id);
    /* QUIC varint может превышать zend_long на 32-bit PHP. */
    add_assoc_str(&event->value, "offset", strpprintf(0, "%" PRIu64, stream->download_received));
    add_assoc_stringl(&event->value, "data", (const char *)data, len);
    if (endpoint->event_tail != NULL) endpoint->event_tail->next = event;
    else endpoint->event_head = event;
    endpoint->event_tail = event;
    endpoint->total_buffered_bytes += charge;
    connection->raw_pending_bytes += len;
    stream->download_received += len;
    return 0;
}

static int h3_recv_body(nghttp3_conn *http, int64_t stream_id, const uint8_t *data,
                        size_t len, void *conn_user_data, void *stream_user_data)
{
    h3_connection *connection = (h3_connection *)conn_user_data;
    h3_stream *stream = h3_stream_get(connection, http, stream_id, stream_user_data);
    h3_endpoint *endpoint = connection->endpoint;
    size_t cap = endpoint->max_body_bytes < endpoint->max_buffer_bytes
        ? endpoint->max_body_bytes : endpoint->max_buffer_bytes;
    char *body;
    if (!endpoint->local_is_server && (stream == NULL || !stream->final_headers
        || stream->trailers_started || stream->complete
        || zend_string_equals_literal(stream->method, "HEAD")
        || stream->response_status == 204 || stream->response_status == 304))
        return NGHTTP3_ERR_CALLBACK_FAILURE;
    if (endpoint->local_is_server && endpoint->streaming_requests
        && stream != NULL && stream->request_headers_dispatched) {
        h3_event *event;
        size_t charge;
        if (stream->request_cancelled) {
            ngtcp2_conn_extend_max_offset(connection->quic, len);
            return 0;
        }
        if (len == 0) return 0;
        if (stream->request_received > UINT64_C(0x3fffffffffffffff)
            || len > UINT64_C(0x3fffffffffffffff) - stream->request_received
            || (stream->content_length_seen && (stream->request_received > stream->content_length
                || len > stream->content_length - stream->request_received))
            || stream->request_received > endpoint->max_body_bytes
            || len > endpoint->max_body_bytes - (size_t)stream->request_received
            || len > h3_available_buffer(connection) || len > SIZE_MAX - 256
            || len + 256 > H3_MAX_TOTAL_BUFFER_BYTES - endpoint->total_buffered_bytes)
            return NGHTTP3_ERR_CALLBACK_FAILURE;
        charge = len + 256;
        event = ecalloc(1, sizeof(*event));
        event->buffered_bytes = charge;
        event->credit_connection_id = connection->id;
        event->credit_stream_id = stream_id;
        event->credit_bytes = len;
        array_init(&event->value);
        add_assoc_string(&event->value, "type", "request_data");
        add_assoc_long(&event->value, "connection_id", (zend_long)connection->id);
        add_assoc_long(&event->value, "stream_id", (zend_long)stream_id);
        add_assoc_stringl(&event->value, "data", (const char *)data, len);
        if (endpoint->event_tail != NULL) endpoint->event_tail->next = event;
        else endpoint->event_head = event;
        endpoint->event_tail = event;
        endpoint->total_buffered_bytes += charge;
        connection->raw_pending_bytes += len;
        stream->request_received += len;
        stream->request_unconsumed += len;
        return 0;
    }
    if (stream != NULL && stream->download_streaming)
        return h3_enqueue_response_data(connection, stream, data, len);
    if (stream == NULL || stream->body_len > cap || len > cap - stream->body_len
        || len > h3_available_buffer(connection)
        || len > H3_MAX_TOTAL_BUFFER_BYTES - endpoint->total_buffered_bytes
        || (stream->content_length_seen && (stream->body_len > stream->content_length
            || len > stream->content_length - stream->body_len))) return NGHTTP3_ERR_CALLBACK_FAILURE;
    if (len > 0 && stream->body_len + len > stream->body_cap) {
        size_t new_cap = stream->body_cap == 0 ? 4096 : stream->body_cap;
        if (new_cap > cap) new_cap = cap;
        while (new_cap < stream->body_len + len) {
            if (new_cap > cap / 2) { new_cap = cap; break; }
            new_cap *= 2;
        }
        body = stream->body == NULL ? emalloc(new_cap) : erealloc(stream->body, new_cap);
        stream->body = body;
        stream->body_cap = new_cap;
    }
    if (len > 0) memcpy(stream->body + stream->body_len, data, len);
    stream->body_len += len;
    connection->buffered_bytes += len;
    endpoint->total_buffered_bytes += len;
    stream->buffered_bytes += len;
    ngtcp2_conn_extend_max_offset(connection->quic, len);
    stream->request_received += len;
    return ngtcp2_conn_extend_max_stream_offset(connection->quic, stream_id, len) == 0
        ? 0 : NGHTTP3_ERR_CALLBACK_FAILURE;
}

static int h3_valid_method(const zend_string *method)
{
    size_t i;
    if (ZSTR_LEN(method) == 0) return 0;
    for (i = 0; i < ZSTR_LEN(method); i++) {
        unsigned char ch = (unsigned char)ZSTR_VAL(method)[i];
        if (ch == 0 || !((ch >= 'A' && ch <= 'Z') || (ch >= 'a' && ch <= 'z')
            || (ch >= '0' && ch <= '9') || strchr("!#$%&'*+-.^_`|~", ch) != NULL)) return 0;
    }
    return 1;
}

static int h3_valid_path(const zend_string *path)
{
    size_t i;
    for (i = 0; i < ZSTR_LEN(path); i++) {
        unsigned char ch = (unsigned char)ZSTR_VAL(path)[i];
        if (ch <= 0x20 || ch >= 0x7f || ch == '#') return 0;
        if (ch == '%') {
            if (i + 2 >= ZSTR_LEN(path)
                || !((ZSTR_VAL(path)[i + 1] >= '0' && ZSTR_VAL(path)[i + 1] <= '9')
                    || (ZSTR_VAL(path)[i + 1] >= 'a' && ZSTR_VAL(path)[i + 1] <= 'f')
                    || (ZSTR_VAL(path)[i + 1] >= 'A' && ZSTR_VAL(path)[i + 1] <= 'F'))
                || !((ZSTR_VAL(path)[i + 2] >= '0' && ZSTR_VAL(path)[i + 2] <= '9')
                    || (ZSTR_VAL(path)[i + 2] >= 'a' && ZSTR_VAL(path)[i + 2] <= 'f')
                    || (ZSTR_VAL(path)[i + 2] >= 'A' && ZSTR_VAL(path)[i + 2] <= 'F'))) return 0;
            i += 2;
        }
    }
    return 1;
}

static int h3_valid_authority(const zend_string *authority)
{
    size_t i, host_start = 0, host_end = ZSTR_LEN(authority), port_start = ZSTR_LEN(authority);
    uint64_t port;
    if (ZSTR_LEN(authority) == 0) return 0;
    if (ZSTR_VAL(authority)[0] == '[') {
        char address[INET6_ADDRSTRLEN];
        size_t address_len;
        const char *close = memchr(ZSTR_VAL(authority) + 1, ']', ZSTR_LEN(authority) - 1);
        if (close == NULL) return 0;
        address_len = (size_t)(close - ZSTR_VAL(authority) - 1);
        if (address_len == 0 || address_len >= sizeof(address)) return 0;
        memcpy(address, ZSTR_VAL(authority) + 1, address_len);
        address[address_len] = '\0';
        {
            struct in6_addr parsed_address;
            if (inet_pton(AF_INET6, address, &parsed_address) != 1) return 0;
        }
        host_end = (size_t)(close - ZSTR_VAL(authority)) + 1;
        if (host_end < ZSTR_LEN(authority)) {
            if (ZSTR_VAL(authority)[host_end] != ':') return 0;
            port_start = host_end + 1;
        }
    } else {
        for (i = 0; i < ZSTR_LEN(authority); i++) {
            if (ZSTR_VAL(authority)[i] == ':') {
                if (port_start != ZSTR_LEN(authority)) return 0;
                host_end = i;
                port_start = i + 1;
            }
        }
        if (host_end == 0) return 0;
        for (i = host_start; i < host_end; i++) {
            unsigned char ch = (unsigned char)ZSTR_VAL(authority)[i];
            if (ch != 0 && ((ch >= 'A' && ch <= 'Z') || (ch >= 'a' && ch <= 'z')
                || (ch >= '0' && ch <= '9') || strchr("-._~!$&'()*+,;=", ch) != NULL)) continue;
            if (ch == '%' && i + 2 < host_end
                && ((ZSTR_VAL(authority)[i + 1] >= '0' && ZSTR_VAL(authority)[i + 1] <= '9')
                    || (ZSTR_VAL(authority)[i + 1] >= 'a' && ZSTR_VAL(authority)[i + 1] <= 'f')
                    || (ZSTR_VAL(authority)[i + 1] >= 'A' && ZSTR_VAL(authority)[i + 1] <= 'F'))
                && ((ZSTR_VAL(authority)[i + 2] >= '0' && ZSTR_VAL(authority)[i + 2] <= '9')
                    || (ZSTR_VAL(authority)[i + 2] >= 'a' && ZSTR_VAL(authority)[i + 2] <= 'f')
                    || (ZSTR_VAL(authority)[i + 2] >= 'A' && ZSTR_VAL(authority)[i + 2] <= 'F'))) {
                i += 2;
                continue;
            }
            return 0;
        }
    }
    if (host_end < ZSTR_LEN(authority)) {
        if (ZSTR_VAL(authority)[host_end] != ':'
            || port_start >= ZSTR_LEN(authority)
            || h3_parse_u64(ZSTR_VAL(authority) + port_start,
                            ZSTR_LEN(authority) - port_start, &port) != 0
            || port > 65535) return 0;
    }
    return 1;
}

static int h3_end_stream(nghttp3_conn *http, int64_t stream_id,
                         void *conn_user_data, void *stream_user_data)
{
    h3_connection *connection = (h3_connection *)conn_user_data;
    h3_stream *stream = h3_stream_get(connection, http, stream_id, stream_user_data);
    h3_event *event;
    zval value;
    if (!connection->endpoint->local_is_server) {
        if (stream != NULL && stream->request_cancelled) return 0;
        if (stream == NULL || !stream->final_headers || stream->complete
            || (stream->content_length_seen && stream->content_length
                    != (stream->download_streaming ? stream->download_received : stream->body_len)
                && !zend_string_equals_literal(stream->method, "HEAD")
                && stream->response_status != 304)) return NGHTTP3_ERR_CALLBACK_FAILURE;
    } else if (stream == NULL || stream->method == NULL || stream->scheme == NULL
        || stream->authority == NULL || stream->path == NULL || stream->complete
        || !h3_valid_method(stream->method)
        || zend_string_equals_literal(stream->method, "CONNECT")
        || !zend_string_equals_literal(stream->scheme, "https")
        || !h3_valid_authority(stream->authority)
        || (ZSTR_LEN(stream->path) == 0
            || (ZSTR_VAL(stream->path)[0] != '/' && !zend_string_equals_literal(stream->path, "*"))
            || (zend_string_equals_literal(stream->path, "*")
                && !zend_string_equals_literal(stream->method, "OPTIONS"))
            || !h3_valid_path(stream->path))
        || (stream->content_length_seen && stream->content_length
            != (connection->endpoint->streaming_requests ? stream->request_received : stream->body_len)
            && !stream->request_cancelled))
        return NGHTTP3_ERR_CALLBACK_FAILURE;
    if (connection->endpoint->local_is_server && connection->endpoint->streaming_requests
        && stream->request_cancelled) {
        stream->complete = 1;
        return 0;
    }
    if (connection->endpoint->local_is_server && connection->endpoint->streaming_requests) {
        h3_event *end_event;
        if (256 > H3_MAX_TOTAL_BUFFER_BYTES - connection->endpoint->total_buffered_bytes)
            return NGHTTP3_ERR_CALLBACK_FAILURE;
        end_event = ecalloc(1, sizeof(*end_event));
        end_event->buffered_bytes = 256;
        array_init(&end_event->value);
        add_assoc_string(&end_event->value, "type", "request_end");
        add_assoc_long(&end_event->value, "connection_id", (zend_long)connection->id);
        add_assoc_long(&end_event->value, "stream_id", (zend_long)stream_id);
        Z_TRY_ADDREF(stream->trailers);
        add_assoc_zval(&end_event->value, "trailers", &stream->trailers);
        if (connection->endpoint->event_tail != NULL) connection->endpoint->event_tail->next = end_event;
        else connection->endpoint->event_head = end_event;
        connection->endpoint->event_tail = end_event;
        connection->endpoint->total_buffered_bytes += 256;
        stream->complete = 1;
        return 0;
    }
    stream->complete = 1;
    event = ecalloc(1, sizeof(*event));
    /* Передаём входящий ответ в очередь, не снимая бюджет исходящего тела.
     * Резерв метаданных события был учтён при submitRequest. */
    event->buffered_bytes = stream->buffered_bytes;
    if (!connection->endpoint->local_is_server) {
        event->buffered_bytes -= stream->request_retained_bytes - 256;
        stream->request_retained_bytes -= 256;
    }
    array_init(&value);
    add_assoc_string(&value, "type", connection->endpoint->local_is_server ? "request" : "response");
    add_assoc_long(&value, "connection_id", (zend_long)connection->id);
    add_assoc_long(&value, "stream_id", (zend_long)stream_id);
    if (connection->endpoint->local_is_server) {
        add_assoc_str(&value, "method", zend_string_copy(stream->method));
        add_assoc_str(&value, "scheme", zend_string_copy(stream->scheme));
        add_assoc_str(&value, "authority", zend_string_copy(stream->authority));
        add_assoc_str(&value, "path", zend_string_copy(stream->path));
    } else {
        add_assoc_long(&value, "status", (zend_long)stream->response_status);
    }
    Z_TRY_ADDREF(stream->headers);
    add_assoc_zval(&value, "headers", &stream->headers);
    Z_TRY_ADDREF(stream->trailers);
    add_assoc_zval(&value, "trailers", &stream->trailers);
    add_assoc_stringl(&value, "body", stream->body != NULL ? stream->body : "", stream->body_len);
    if (stream->download_streaming)
        add_assoc_str(&value, "body_bytes", strpprintf(0, "%" PRIu64, stream->download_received));
    add_assoc_string(&value, "remote_address", connection->remote_text);
    event->value = value;
    event->next = NULL;
    if (connection->endpoint->event_tail != NULL) connection->endpoint->event_tail->next = event;
    else connection->endpoint->event_head = event;
    connection->endpoint->event_tail = event;
    connection->buffered_bytes -= event->buffered_bytes;
    stream->buffered_bytes -= event->buffered_bytes;
    if (stream->body != NULL) { efree(stream->body); stream->body = NULL; stream->body_cap = 0; stream->body_len = 0; }
    return 0;
}

/* Только успешный PATH_RESPONSE меняет публичный адрес peer-а.
 * ngtcp2 самостоятельно управляет anti-amplification и fallback. */
static zend_bool quic_same_ip(const struct sockaddr_storage *a, const struct sockaddr_storage *b);

static int quic_path_validated(ngtcp2_conn *conn, uint32_t flags,
                               const ngtcp2_path *path, const ngtcp2_path *old_path,
                               ngtcp2_path_validation_result result, void *user_data)
{
    h3_connection *connection = (h3_connection *)user_data;
    struct sockaddr_storage remote;
    char address[INET6_ADDRSTRLEN + 21];
    (void)conn; (void)flags; (void)old_path;
    if (!connection->endpoint->local_is_server) {
        h3_event *event;
        const char *type;
        size_t address_len;
        /* Один pending путь; не принимаем callback для постороннего адреса. */
        if (!connection->pending_local_len || path->local.addrlen != connection->pending_local_len
            || memcmp(path->local.addr, &connection->pending_local, connection->pending_local_len) != 0
            || path->remote.addrlen != connection->remote_len
            || memcmp(path->remote.addr, &connection->remote, connection->remote_len) != 0) return 0;
        address_len = h3_format_address(&connection->pending_local, address, sizeof(address));
        if (!address_len) return NGTCP2_ERR_CALLBACK_FAILURE;
        if (result == NGTCP2_PATH_VALIDATION_RESULT_SUCCESS) {
            connection->local = connection->pending_local;
            connection->local_len = connection->pending_local_len;
            type = "local_path_validated";
        } else {
            type = "local_path_failed";
        }
        connection->pending_local_len = 0;
        h3_event_enqueue(connection->endpoint, type, connection, NULL);
        event = connection->endpoint->event_tail;
        add_assoc_stringl(&event->value, "local_address", address, address_len);
        return 0;
    }
    if (result != NGTCP2_PATH_VALIDATION_RESULT_SUCCESS || !connection->connected
        || path->local.addrlen != connection->local_len
        || memcmp(path->local.addr, &connection->local, connection->local_len) != 0
        || path->remote.addrlen != connection->remote_len) return 0;
    memset(&remote, 0, sizeof(remote));
    memcpy(&remote, path->remote.addr, path->remote.addrlen);
    if (remote.ss_family != connection->remote.ss_family
        || quic_scope_id(&remote) != quic_scope_id(&connection->remote)
        || (!connection->endpoint->allow_ip_migration && !quic_same_ip(&connection->remote, &remote))
        || memcmp(&connection->remote, &remote, connection->remote_len) == 0
        || !h3_format_address(&remote, address, sizeof(address))) return 0;
    connection->remote = remote;
    memcpy(connection->remote_text, address, strlen(address) + 1);
    h3_event_enqueue(connection->endpoint, "path_validated", connection, NULL);
    return 0;
}

static int h3_handshake_completed(ngtcp2_conn *conn, void *user_data)
{
    h3_connection *connection = (h3_connection *)user_data;
    gnutls_datum_t alpn;
    (void)conn;
    const char *expected = connection->endpoint->raw_mode
        ? ZSTR_VAL(connection->endpoint->raw_alpn) : "h3";
    size_t expected_len = connection->endpoint->raw_mode
        ? ZSTR_LEN(connection->endpoint->raw_alpn) : 2;
    if (gnutls_alpn_get_selected_protocol(connection->tls, &alpn) != 0
        || alpn.size != expected_len || memcmp(alpn.data, expected, expected_len) != 0) {
        connection->closing = 1;
        return NGTCP2_ERR_CALLBACK_FAILURE;
    }
    if (!connection->endpoint->local_is_server
        && gnutls_session_get_verify_cert_status(connection->tls) != 0) {
        connection->closing = 1;
        return NGTCP2_ERR_CALLBACK_FAILURE;
    }
    if (!connection->endpoint->raw_mode && h3_setup_http(connection) != 0) {
        connection->closing = 1;
        return NGTCP2_ERR_CALLBACK_FAILURE;
    }
    connection->connected = 1;
    if (connection->endpoint->half_open_count > 0) connection->endpoint->half_open_count--;
    h3_event_enqueue(connection->endpoint, "connected", connection, NULL);
    return 0;
}

/* DATAGRAM не расходует stream receive credit и не требует надёжной
 * доставки. При перегрузке отбрасываем сообщение, а не соединение. */
static int quic_recv_datagram(ngtcp2_conn *conn, uint32_t flags,
                              const uint8_t *data, size_t datalen, void *user_data)
{
    h3_connection *connection = (h3_connection *)user_data;
    h3_endpoint *endpoint = connection->endpoint;
    h3_event *event;
    size_t charge;
    (void)conn;
    if (!connection->connected || connection->closing || !endpoint->max_datagram_frame_size
        || (flags & NGTCP2_DATAGRAM_FLAG_0RTT) != 0
        || datalen > endpoint->max_datagram_frame_size) return 0;
    charge = datalen + 256;
    if (charge > QUIC_MAX_DATAGRAM_EVENT_BYTES - endpoint->datagram_event_bytes
        || charge > H3_MAX_TOTAL_BUFFER_BYTES - endpoint->total_buffered_bytes) return 0;
    event = ecalloc(1, sizeof(*event));
    event->buffered_bytes = charge;
    event->raw_datagram = 1;
    array_init(&event->value);
    add_assoc_string(&event->value, "type", "datagram");
    add_assoc_long(&event->value, "connection_id", (zend_long)connection->id);
    add_assoc_string(&event->value, "remote_address", connection->remote_text);
    add_assoc_stringl(&event->value, "data", datalen ? (const char *)data : "", datalen);
    if (endpoint->event_tail != NULL) endpoint->event_tail->next = event;
    else endpoint->event_head = event;
    endpoint->event_tail = event;
    endpoint->datagram_event_bytes += charge;
    endpoint->total_buffered_bytes += charge;
    return 0;
}

/* ACK подтверждает пакет, а не обработку сообщения приложением peer-а.
 * LOST может быть ложной оценкой; последующий ACK допустим. ID=0 не отслеживаем.
 * События ограничены тем же бюджетом, что и входящие DATAGRAM. */
static int quic_datagram_feedback(h3_connection *connection, uint64_t id, const char *type)
{
    h3_endpoint *endpoint = connection->endpoint;
    h3_event *event;
    const size_t charge = 256;
    if (id == 0 || !connection->connected || connection->closing) return 0;
    if (charge > QUIC_MAX_DATAGRAM_EVENT_BYTES - endpoint->datagram_event_bytes
        || charge > H3_MAX_TOTAL_BUFFER_BYTES - endpoint->total_buffered_bytes) return 0;
    event = ecalloc(1, sizeof(*event));
    event->buffered_bytes = charge;
    event->raw_datagram = 1;
    array_init(&event->value);
    add_assoc_string(&event->value, "type", (char *)type);
    add_assoc_long(&event->value, "connection_id", (zend_long)connection->id);
    add_assoc_long(&event->value, "datagram_id", (zend_long)id);
    if (endpoint->event_tail != NULL) endpoint->event_tail->next = event;
    else endpoint->event_head = event;
    endpoint->event_tail = event;
    endpoint->datagram_event_bytes += charge;
    endpoint->total_buffered_bytes += charge;
    return 0;
}

static int quic_ack_datagram(ngtcp2_conn *conn, uint64_t id, void *user_data)
{
    (void)conn;
    return quic_datagram_feedback((h3_connection *)user_data, id, "datagram_acknowledged");
}

static int quic_lost_datagram(ngtcp2_conn *conn, uint64_t id, void *user_data)
{
    (void)conn;
    return quic_datagram_feedback((h3_connection *)user_data, id, "datagram_lost");
}

static void h3_rand(uint8_t *dest, size_t len, const ngtcp2_rand_ctx *ctx)
{
    (void)ctx;
    if (gnutls_rnd(GNUTLS_RND_RANDOM, dest, len) != 0) {
        atomic_store(&h3_random_failed, 1);
        memset(dest, 0, len);
    }
}

/* Собственные CID уникальны в пределах endpoint. Initial DCID выбирается
 * peer-ом, поэтому индексируем его отдельно с исходным UDP tuple и keyed
 * digest: произвольный DCID не должен перезаписать чужой маршрут. */
static int h3_initial_route_key(h3_endpoint *endpoint, const struct sockaddr_storage *remote,
                                const struct sockaddr_storage *local, const uint8_t *cid, size_t cid_len, uint8_t key[32])
{
    uint8_t input[sizeof(*remote) + sizeof(*local) + 1 + NGTCP2_MAX_CIDLEN];
    size_t offset = sizeof(*remote) + sizeof(*local);
    if (cid_len == 0 || cid_len > NGTCP2_MAX_CIDLEN) return -1;
    memcpy(input, remote, sizeof(*remote));
    memcpy(input + sizeof(*remote), local, sizeof(*local));
    input[offset] = (uint8_t)cid_len;
    memcpy(input + offset + 1, cid, cid_len);
    return gnutls_hmac_fast(GNUTLS_MAC_SHA256, endpoint->routing_secret, sizeof(endpoint->routing_secret),
                            input, offset + 1 + cid_len, key);
}

static h3_connection *h3_find_id(h3_endpoint *endpoint, uint64_t id)
{
    if (id == 0 || id > (uint64_t)ZEND_LONG_MAX) return NULL;
    return zend_hash_index_find_ptr(&endpoint->id_routes, (zend_ulong)id);
}

/* Формат CID v1 (18 байт): worker BE16, случайные 8 байт, HMAC tag 8 байт.
 * Маркер маршрутизации не аутентифицирует QUIC пакет и не заменяет AEAD.
 * Раздельные домены HMAC для выданных CID и первоначального выбора worker. */
static int quic_worker_cid_tag(const uint8_t key[32], const uint8_t *cid, uint8_t digest[32])
{
    uint8_t input[11];
    input[0] = 1;
    memcpy(input + 1, cid, 10);
    return gnutls_hmac_fast(GNUTLS_MAC_SHA256, key, 32, input, sizeof(input), digest);
}

static int quic_worker_cid_owner(const uint8_t key[32], const uint8_t *cid, size_t cidlen)
{
    uint8_t digest[32];
    if (cidlen != H3_QUIC_MAX_CID || quic_worker_cid_tag(key, cid, digest) != 0
        || gnutls_memcmp(cid + 10, digest, 8) != 0) return -1;
    return ((int)cid[0] << 8) | cid[1];
}

static int quic_generate_local_cid(h3_endpoint *endpoint, ngtcp2_cid *cid, size_t cidlen)
{
    uint8_t digest[32];
    cid->datalen = cidlen;
    if (!endpoint->worker_routing)
        return gnutls_rnd(GNUTLS_RND_RANDOM, cid->data, cidlen);
    if (cidlen != H3_QUIC_MAX_CID) return -1;
    cid->data[0] = (uint8_t)(endpoint->worker_id >> 8);
    cid->data[1] = (uint8_t)endpoint->worker_id;
    if (gnutls_rnd(GNUTLS_RND_RANDOM, cid->data + 2, 8) != 0
        || quic_worker_cid_tag(endpoint->worker_route_key, cid->data, digest) != 0) return -1;
    memcpy(cid->data + 10, digest, 8);
    return 0;
}

/* Initial без выданного CID стабильно распределяем по DCID, независимо
 * от NAT tuple. Только корректный v1 Initial может создать новый маршрут. */
static int quic_packet_worker(const uint8_t *packet, size_t len, const uint8_t key[32], size_t count,
                              const uint8_t *accepting)
{
    ngtcp2_version_cid vc;
    ngtcp2_pkt_hd hd;
    uint8_t input[1 + NGTCP2_MAX_CIDLEN], digest[32];
    uint32_t hash;
    int owner;
    zend_bool short_header;
    if (len == 0 || len > H3_MAX_DATAGRAM_BYTES
        || ngtcp2_pkt_decode_version_cid(&vc, packet, len, H3_QUIC_MAX_CID) != 0
        || vc.dcidlen == 0 || vc.dcidlen > NGTCP2_MAX_CIDLEN) return -1;
    short_header = (packet[0] & 0x80) == 0;
    if (!short_header && vc.version != NGTCP2_PROTO_VER_V1) return -1;
    owner = quic_worker_cid_owner(key, vc.dcid, vc.dcidlen);
    if (owner >= 0) return (size_t)owner < count ? owner : -1;
    if (short_header || len < H3_MIN_INITIAL_DATAGRAM_BYTES
        || ngtcp2_accept(&hd, packet, len) != 0 || hd.type != NGTCP2_PKT_INITIAL
        || hd.tokenlen != 0) return -1;
    input[0] = 2;
    memcpy(input + 1, vc.dcid, vc.dcidlen);
    if (gnutls_hmac_fast(GNUTLS_MAC_SHA256, key, 32, input, vc.dcidlen + 1, digest) != 0) return -1;
    hash = ((uint32_t)digest[0] << 24) | ((uint32_t)digest[1] << 16)
        | ((uint32_t)digest[2] << 8) | digest[3];
    /* Только Initial без выданного CID может выбрать другой слот.
     * Для уже выданных CID маска admission не меняет владельца. */
    owner = (int)(hash % count);
    if (accepting == NULL) return owner;
    for (size_t i = 0; i < count; ++i) {
        size_t candidate = ((size_t)owner + i) % count;
        if (accepting[candidate] == 1) return (int)candidate;
    }
    return -1;
}

static int h3_register_cid(h3_connection *connection, ngtcp2_cid *cid, size_t cidlen)
{
    unsigned int attempt;
    if (cidlen == 0 || cidlen > sizeof(cid->data) || connection->cid_count >= 8) return -1;
    cid->datalen = cidlen;
    for (attempt = 0; attempt < 4; attempt++) {
        if (quic_generate_local_cid(connection->endpoint, cid, cidlen) != 0) return -1;
        if (zend_hash_str_add_ptr(&connection->endpoint->cid_routes,
                (const char *)cid->data, cidlen, connection) != NULL) {
            connection->cids[connection->cid_count++] = *cid;
            return 0;
        }
    }
    return -1;
}

static void h3_unregister_cid(h3_connection *connection, const ngtcp2_cid *cid)
{
    HashTable *routes = &connection->endpoint->cid_routes;
    if (zend_hash_str_find_ptr(routes, (const char *)cid->data, cid->datalen) == connection)
        zend_hash_str_del(routes, (const char *)cid->data, cid->datalen);
}

static void h3_unregister_routes(h3_connection *connection)
{
    h3_endpoint *endpoint = connection->endpoint;
    size_t i;
    for (i = 0; i < connection->cid_count; i++)
        h3_unregister_cid(connection, &connection->cids[i]);
    if (connection->initial_route_registered) {
        zend_hash_str_del(&endpoint->initial_routes, (const char *)connection->initial_route_key,
                          sizeof(connection->initial_route_key));
        connection->initial_route_registered = 0;
    }
    if (h3_find_id(endpoint, connection->id) == connection)
        zend_hash_index_del(&endpoint->id_routes, (zend_ulong)connection->id);
}

static int h3_get_new_cid(ngtcp2_conn *conn, ngtcp2_cid *cid, uint8_t *token,
                          size_t cidlen, void *user_data)
{
    h3_connection *connection = (h3_connection *)user_data;
    int rv;
    if (connection == NULL || h3_register_cid(connection, cid, cidlen) != 0)
        return NGTCP2_ERR_CALLBACK_FAILURE;
    rv = ngtcp2_crypto_generate_stateless_reset_token(token, connection->endpoint->reset_secret,
                                                      sizeof(connection->endpoint->reset_secret), cid);
    if (rv != 0) {
        h3_unregister_cid(connection, cid);
        --connection->cid_count;
    }
    (void)conn;
    return rv == 0 ? 0 : NGTCP2_ERR_CALLBACK_FAILURE;
}

static int h3_remove_cid(ngtcp2_conn *conn, const ngtcp2_cid *cid, void *user_data)
{
    h3_connection *connection = (h3_connection *)user_data;
    size_t i;
    (void)conn;
    for (i = 0; i < connection->cid_count; i++) {
        if (connection->cids[i].datalen == cid->datalen
            && memcmp(connection->cids[i].data, cid->data, cid->datalen) == 0) {
            h3_unregister_cid(connection, cid);
            connection->cids[i] = connection->cids[--connection->cid_count];
            return 0;
        }
    }
    return 0;
}

static int quic_client_initial(ngtcp2_conn *conn, void *user_data)
{
    int rv = ngtcp2_crypto_client_initial_cb(conn, user_data);
    if (rv == 0) ((h3_connection *)user_data)->initial_keys_installed = 1;
    return rv;
}

static int h3_recv_client_initial(ngtcp2_conn *conn, const ngtcp2_cid *dcid, void *user_data)
{
    int rv = ngtcp2_crypto_recv_client_initial_cb(conn, dcid, NULL);
    if (rv == 0 && user_data != NULL) ((h3_connection *)user_data)->initial_keys_installed = 1;
    return rv;
}

static int h3_recv_crypto(ngtcp2_conn *conn, ngtcp2_encryption_level level, uint64_t offset,
                          const uint8_t *data, size_t len, void *user_data)
{
    (void)user_data;
    return ngtcp2_crypto_recv_crypto_data_cb(conn, level, offset, data, len, NULL);
}

static int h3_update_key(ngtcp2_conn *conn, uint8_t *rx_secret, uint8_t *tx_secret,
                         ngtcp2_crypto_aead_ctx *rx_ctx, uint8_t *rx_iv,
                         ngtcp2_crypto_aead_ctx *tx_ctx, uint8_t *tx_iv,
                         const uint8_t *current_rx, const uint8_t *current_tx,
                         size_t secretlen, void *user_data)
{
    (void)user_data;
    return ngtcp2_crypto_update_key_cb(conn, rx_secret, tx_secret, rx_ctx, rx_iv,
                                       tx_ctx, tx_iv, current_rx, current_tx, secretlen, user_data);
}

static int h3_end_headers(nghttp3_conn *http, int64_t stream_id, int fin,
                         void *conn_user_data, void *stream_user_data)
{
    h3_connection *connection = (h3_connection *)conn_user_data;
    h3_stream *stream = (h3_stream *)stream_user_data;
    if (connection->endpoint->local_is_server) {
        h3_endpoint *endpoint = connection->endpoint;
        h3_event *event;
        size_t charge;
        (void)http;
        if (!endpoint->streaming_requests || stream == NULL || stream->trailers_started
            || stream->request_headers_dispatched) return 0;
        if (stream->method == NULL || stream->scheme == NULL || stream->authority == NULL
            || stream->path == NULL || !h3_valid_method(stream->method)
            || zend_string_equals_literal(stream->method, "CONNECT")
            || !zend_string_equals_literal(stream->scheme, "https")
            || !h3_valid_authority(stream->authority)
            || ZSTR_LEN(stream->path) == 0
            || (ZSTR_VAL(stream->path)[0] != '/' && !zend_string_equals_literal(stream->path, "*"))
            || (zend_string_equals_literal(stream->path, "*")
                && !zend_string_equals_literal(stream->method, "OPTIONS"))
            || !h3_valid_path(stream->path)) return NGHTTP3_ERR_CALLBACK_FAILURE;
        charge = stream->header_bytes + 256;
        if (charge < stream->header_bytes || charge > H3_MAX_TOTAL_BUFFER_BYTES - endpoint->total_buffered_bytes)
            return NGHTTP3_ERR_CALLBACK_FAILURE;
        event = ecalloc(1, sizeof(*event));
        event->buffered_bytes = charge;
        array_init(&event->value);
        add_assoc_string(&event->value, "type", "request_headers");
        add_assoc_long(&event->value, "connection_id", (zend_long)connection->id);
        add_assoc_long(&event->value, "stream_id", (zend_long)stream_id);
        add_assoc_str(&event->value, "method", zend_string_copy(stream->method));
        add_assoc_str(&event->value, "scheme", zend_string_copy(stream->scheme));
        add_assoc_str(&event->value, "authority", zend_string_copy(stream->authority));
        add_assoc_str(&event->value, "path", zend_string_copy(stream->path));
        Z_TRY_ADDREF(stream->headers);
        add_assoc_zval(&event->value, "headers", &stream->headers);
        if (endpoint->event_tail != NULL) endpoint->event_tail->next = event;
        else endpoint->event_head = event;
        endpoint->event_tail = event;
        endpoint->total_buffered_bytes += charge;
        stream->request_headers_dispatched = 1;
        (void)fin;
        return 0;
    }
    (void)http;
    (void)stream_id;
    if (stream == NULL || stream->complete) return NGHTTP3_ERR_CALLBACK_FAILURE;
    if (stream->trailers_started) return stream->final_headers ? 0 : NGHTTP3_ERR_CALLBACK_FAILURE;
    if (stream->final_headers || stream->response_status == 0) return NGHTTP3_ERR_CALLBACK_FAILURE;
    if (stream->response_status < 200) {
        size_t bytes = stream->buffered_bytes - stream->request_retained_bytes;
        if (fin || stream->content_length_seen) return NGHTTP3_ERR_CALLBACK_FAILURE;
        /* 1xx не завершает запрос. Освобождаем поля секции, сохраняя
         * накопленные header_count/header_bytes как lifetime лимит. */
        zval_ptr_dtor(&stream->headers);
        array_init(&stream->headers);
        stream->buffered_bytes -= bytes;
        connection->buffered_bytes -= bytes;
        connection->endpoint->total_buffered_bytes -= bytes;
        stream->response_status = 0;
        return 0;
    }
    if (stream->response_status == 204 && stream->content_length_seen)
        return NGHTTP3_ERR_CALLBACK_FAILURE;
    stream->final_headers = 1;
    if (stream->download_streaming) {
        h3_endpoint *endpoint = connection->endpoint;
        h3_event *event;
        /* Ранние заголовки нужны приложению до DATA. Секция остаётся
         * также в итоговом response; учитываем дополнительную очередь. */
        size_t charge = stream->header_bytes + 256;
        if (charge > H3_MAX_TOTAL_BUFFER_BYTES - endpoint->total_buffered_bytes)
            return NGHTTP3_ERR_CALLBACK_FAILURE;
        event = ecalloc(1, sizeof(*event));
        event->buffered_bytes = charge;
        array_init(&event->value);
        add_assoc_string(&event->value, "type", "response_headers");
        add_assoc_long(&event->value, "connection_id", (zend_long)connection->id);
        add_assoc_long(&event->value, "stream_id", (zend_long)stream->id);
        add_assoc_long(&event->value, "status", (zend_long)stream->response_status);
        Z_TRY_ADDREF(stream->headers);
        add_assoc_zval(&event->value, "headers", &stream->headers);
        if (endpoint->event_tail != NULL) endpoint->event_tail->next = event;
        else endpoint->event_head = event;
        endpoint->event_tail = event;
        endpoint->total_buffered_bytes += charge;
    }
    return 0;
}

static int h3_deferred_consume(nghttp3_conn *http, int64_t stream_id, size_t consumed,
                               void *conn_user_data, void *stream_user_data)
{
    h3_connection *connection = (h3_connection *)conn_user_data;
    (void)http;
    (void)stream_user_data;
    ngtcp2_conn_extend_max_offset(connection->quic, consumed);
    return ngtcp2_conn_extend_max_stream_offset(connection->quic, stream_id, consumed) == 0
        ? 0 : NGHTTP3_ERR_CALLBACK_FAILURE;
}

static int h3_http_stream_close(nghttp3_conn *http, int64_t stream_id, uint64_t app_error_code,
                                void *conn_user_data, void *stream_user_data)
{
    h3_connection *connection = (h3_connection *)conn_user_data;
    h3_stream **link = &connection->streams;
    (void)http;
    (void)app_error_code;
    (void)stream_user_data;
    while (*link != NULL) {
        h3_stream *stream = *link;
        if (stream->id == stream_id) {
            *link = stream->next;
            if (stream->buffered_bytes > 0) {
                connection->buffered_bytes -= stream->buffered_bytes;
                connection->endpoint->total_buffered_bytes -= stream->buffered_bytes;
            }
            if (connection->endpoint->local_is_server && connection->endpoint->streaming_requests) {
                int rv = 0;
                if (!stream->request_reset_dispatched) {
                    rv = quic_stream_lifecycle_event(connection,
                        !stream->request_cancelled && app_error_code != NGHTTP3_H3_NO_ERROR
                            ? "request_reset" : "request_closed",
                        stream_id, app_error_code, app_error_code != NGHTTP3_H3_NO_ERROR);
                }
                h3_stream_destroy(stream);
                return rv == 0 ? 0 : NGHTTP3_ERR_CALLBACK_FAILURE;
            }
            if (!connection->endpoint->raw_mode && !connection->endpoint->local_is_server
                && !stream->complete && !stream->request_cancelled) {
                /* Ответа не будет: освобождаем бюджет до постановки error event. */
                int rv = quic_stream_lifecycle_event(connection, "request_failed", stream_id,
                    app_error_code, app_error_code != NGHTTP3_H3_NO_ERROR);
                h3_stream_destroy(stream);
                return rv == 0 ? 0 : NGHTTP3_ERR_CALLBACK_FAILURE;
            }
            h3_stream_destroy(stream);
            return 0;
        }
        link = &(*link)->next;
    }
    return 0;
}

/* Передаём подтверждённые QUIC-байты в HTTP/3: буферы нельзя освобождать
 * до подтверждения доставки или окончательного закрытия потока. */
static int h3_acked_stream_data(ngtcp2_conn *conn, int64_t stream_id,
                                uint64_t offset, uint64_t datalen,
                                void *user_data, void *stream_user_data)
{
    h3_connection *connection = (h3_connection *)user_data;
    (void)conn;
    (void)stream_user_data;
    if (connection->endpoint->raw_mode) {
        h3_stream *stream = h3_stream_find(connection, stream_id);
        h3_endpoint *endpoint = connection->endpoint;
        if (stream == NULL || !stream->raw_incremental_write || datalen == 0) return 0;
        /* ACK ranges не перекрываются. Освобождаем весь неизменяемый блок
         * только когда подтверждены все его байты, включая возможные gaps. */
        if (offset < stream->raw_send_base
            || offset - stream->raw_send_base > stream->response_offset
            || datalen > stream->response_offset - (offset - stream->raw_send_base)
            || datalen > stream->response_len - stream->raw_acked_bytes)
            return NGTCP2_ERR_CALLBACK_FAILURE;
        stream->raw_acked_bytes += (size_t)datalen;
        if (stream->raw_acked_bytes == stream->response_len) {
            size_t len = stream->response_len;
            stream->raw_send_base += len;
            efree(stream->response_body);
            stream->response_body = NULL;
            stream->response_len = stream->response_offset = stream->raw_acked_bytes = 0;
            stream->buffered_bytes -= len;
            connection->buffered_bytes -= len;
            endpoint->total_buffered_bytes -= len;
            if (!stream->raw_finish_requested && !stream->raw_fin_sent && !stream->raw_write_cancelled) {
                h3_event *event;
                if (256 > H3_MAX_TOTAL_BUFFER_BYTES - endpoint->total_buffered_bytes)
                    return NGTCP2_ERR_CALLBACK_FAILURE;
                event = ecalloc(1, sizeof(*event));
                event->buffered_bytes = 256;
                array_init(&event->value);
                add_assoc_string(&event->value, "type", "stream_writable");
                add_assoc_long(&event->value, "connection_id", (zend_long)connection->id);
                add_assoc_long(&event->value, "stream_id", (zend_long)stream_id);
                if (endpoint->event_tail != NULL) endpoint->event_tail->next = event;
                else endpoint->event_head = event;
                endpoint->event_tail = event;
                endpoint->total_buffered_bytes += 256;
            }
        }
        return 0;
    }
    if (connection->http == NULL) return 0;
    return nghttp3_conn_add_ack_offset(connection->http, stream_id, datalen) == 0
        ? 0 : NGTCP2_ERR_CALLBACK_FAILURE;
}

/* События отмены не содержат payload, но тоже учитываются в общем лимите. */
static int quic_stream_lifecycle_event(h3_connection *connection, const char *type,
                                        int64_t stream_id, uint64_t error_code,
                                        zend_bool error_set)
{
    h3_endpoint *endpoint = connection->endpoint;
    h3_event *event;
    if (256 > H3_MAX_TOTAL_BUFFER_BYTES - endpoint->total_buffered_bytes)
        return NGTCP2_ERR_CALLBACK_FAILURE;
    event = ecalloc(1, sizeof(*event));
    event->buffered_bytes = 256;
    array_init(&event->value);
    add_assoc_string(&event->value, "type", (char *)type);
    add_assoc_long(&event->value, "connection_id", (zend_long)connection->id);
    add_assoc_long(&event->value, "stream_id", (zend_long)stream_id);
    add_assoc_long(&event->value, "error_code", (zend_long)error_code);
    add_assoc_bool(&event->value, "error_set", error_set);
    if (endpoint->event_tail != NULL) endpoint->event_tail->next = event;
    else endpoint->event_head = event;
    endpoint->event_tail = event;
    endpoint->total_buffered_bytes += 256;
    return 0;
}

/* Входящее тело в buffered режиме больше не понадобится после отмены.
 * Исходящий буфер освобождается только по ACK/stream_close. */
static void quic_discard_buffered_input(h3_connection *connection, h3_stream *stream)
{
    if (stream->body != NULL) {
        efree(stream->body);
        stream->body = NULL;
    }
    connection->buffered_bytes -= stream->body_len;
    connection->endpoint->total_buffered_bytes -= stream->body_len;
    stream->buffered_bytes -= stream->body_len;
    stream->body_len = stream->body_cap = 0;
}

/* RESET_STREAM от peer-а закрывает только входящее направление. */
static int quic_peer_stream_reset(ngtcp2_conn *conn, int64_t stream_id,
                                   uint64_t final_size, uint64_t app_error_code,
                                   void *user_data, void *stream_user_data)
{
    h3_connection *connection = (h3_connection *)user_data;
    h3_stream *stream = h3_stream_find(connection, stream_id);
    zend_bool notify_request_reset = 0;
    int rv;
    (void)conn;
    (void)final_size;
    (void)stream_user_data;
    if (stream != NULL) {
        stream->raw_read_cancelled = 1;
        quic_discard_buffered_input(connection, stream);
        if (connection->endpoint->local_is_server && connection->endpoint->streaming_requests
            && stream->request_headers_dispatched && !stream->request_cancelled
            && !stream->request_reset_dispatched) {
            stream->request_reset_dispatched = 1;
            notify_request_reset = 1;
        }
    }
    if (notify_request_reset) {
        rv = quic_stream_lifecycle_event(connection, "request_reset", stream_id, app_error_code, 1);
        if (rv != 0) return rv;
    } else if (connection->endpoint->raw_mode) {
        rv = quic_stream_lifecycle_event(connection, "stream_reset", stream_id, app_error_code, 1);
        if (rv != 0) return rv;
    }
    if (!connection->endpoint->raw_mode && connection->http != NULL
        && nghttp3_conn_shutdown_stream_read(connection->http, stream_id) != 0)
        return NGTCP2_ERR_CALLBACK_FAILURE;
    return 0;
}

static int h3_quic_stream_close(ngtcp2_conn *conn, uint32_t flags,
                                int64_t stream_id, uint64_t app_error_code,
                                void *user_data, void *stream_user_data)
{
    h3_connection *connection = (h3_connection *)user_data;
    int rv;
    (void)conn;
    (void)stream_user_data;
    if (connection->endpoint->raw_mode) {
        /* stream_close гарантирует, что ngtcp2 больше не использует send buffer. */
        rv = quic_stream_lifecycle_event(connection, "stream_closed", stream_id, app_error_code,
            (flags & NGTCP2_STREAM_CLOSE_FLAG_APP_ERROR_CODE_SET) != 0);
        h3_http_stream_close(NULL, stream_id, app_error_code, connection, NULL);
        return rv;
    }
    if (connection->http == NULL) return 0;
    if (!(flags & NGTCP2_STREAM_CLOSE_FLAG_APP_ERROR_CODE_SET) || app_error_code == 0)
        app_error_code = NGHTTP3_H3_NO_ERROR;
    rv = nghttp3_conn_close_stream(connection->http, stream_id, app_error_code);
    return rv == 0 || rv == NGHTTP3_ERR_STREAM_NOT_FOUND ? 0 : NGTCP2_ERR_CALLBACK_FAILURE;
}

/* nghttp3 отклоняет новые запросы после GOAWAY через эти callbacks.
 * Передаём отмену в QUIC отдельно для каждого направления потока. */
static int h3_stop_sending(nghttp3_conn *http, int64_t stream_id,
                           uint64_t app_error_code, void *user_data, void *stream_user_data)
{
    h3_connection *connection = (h3_connection *)user_data;
    (void)http;
    (void)stream_user_data;
    return ngtcp2_conn_shutdown_stream_read(connection->quic, 0, stream_id, app_error_code) == 0
        ? 0 : NGHTTP3_ERR_CALLBACK_FAILURE;
}

static int h3_reset_stream(nghttp3_conn *http, int64_t stream_id,
                           uint64_t app_error_code, void *user_data, void *stream_user_data)
{
    h3_connection *connection = (h3_connection *)user_data;
    (void)http;
    (void)stream_user_data;
    return ngtcp2_conn_shutdown_stream_write(connection->quic, 0, stream_id, app_error_code) == 0
        ? 0 : NGHTTP3_ERR_CALLBACK_FAILURE;
}

/* Raw API буферизует входящее направление до FIN, независимо от отправки.
 * Он не разбирает HTTP/3 и пока не предоставляет streaming flow control. */
/* В режиме streaming_receive событие владеет копией входящих байтов.
 * До pollEvents() кредит не возвращается: очередь ограничена окнами QUIC. */
static int quic_enqueue_stream_data(h3_connection *connection, h3_stream *stream,
                                    uint32_t flags, uint64_t offset,
                                    const uint8_t *data, size_t len)
{
    h3_endpoint *endpoint = connection->endpoint;
    h3_event *event;
    size_t charge;
    zend_bool fin = (flags & NGTCP2_STREAM_DATA_FLAG_FIN) != 0;
    if (stream->complete || offset != stream->raw_recv_offset
        || len > UINT64_C(0x3fffffffffffffff) - offset
        || connection->raw_pending_bytes > endpoint->max_buffer_bytes
        || len > endpoint->max_buffer_bytes - connection->raw_pending_bytes
        || len > SIZE_MAX - 256)
        return NGTCP2_ERR_CALLBACK_FAILURE;
    if (len == 0 && !fin) return 0;
    charge = len + 256;
    if (charge > H3_MAX_TOTAL_BUFFER_BYTES - endpoint->total_buffered_bytes)
        return NGTCP2_ERR_CALLBACK_FAILURE;

    event = ecalloc(1, sizeof(*event));
    event->buffered_bytes = charge;
    event->credit_connection_id = connection->id;
    event->credit_stream_id = stream->id;
    event->credit_bytes = len;
    array_init(&event->value);
    add_assoc_string(&event->value, "type", "stream_data");
    add_assoc_long(&event->value, "connection_id", (zend_long)connection->id);
    add_assoc_long(&event->value, "stream_id", (zend_long)stream->id);
    add_assoc_bool(&event->value, "bidirectional", (stream->id & 2) == 0);
    add_assoc_long(&event->value, "offset", (zend_long)offset);
    add_assoc_bool(&event->value, "fin", fin);
    add_assoc_stringl(&event->value, "data", len != 0 ? (const char *)data : "", len);
    add_assoc_string(&event->value, "remote_address", connection->remote_text);
    if (endpoint->event_tail != NULL) endpoint->event_tail->next = event;
    else endpoint->event_head = event;
    endpoint->event_tail = event;
    endpoint->total_buffered_bytes += charge;
    connection->raw_pending_bytes += len;
    stream->raw_recv_offset += len;
    stream->complete = fin;
    return 0;
}

/* Биты QUIC stream ID определяют инициатора и направление независимо
 * от роли endpoint-а. Общая проверка применяется к чтению, записи и reset. */
static zend_bool quic_stream_is_local(const h3_endpoint *endpoint, int64_t stream_id)
{
    return ((stream_id & 1) != 0) == endpoint->local_is_server;
}

static zend_bool quic_stream_allows_send(const h3_endpoint *endpoint, int64_t stream_id)
{
    return stream_id >= 0 && ((stream_id & 2) == 0 || quic_stream_is_local(endpoint, stream_id));
}

static zend_bool quic_stream_allows_receive(const h3_endpoint *endpoint, int64_t stream_id)
{
    return stream_id >= 0 && ((stream_id & 2) == 0 || !quic_stream_is_local(endpoint, stream_id));
}

static int quic_recv_raw_stream(h3_connection *connection, uint32_t flags,
                                int64_t stream_id, uint64_t offset,
                                const uint8_t *data, size_t len)
{
    h3_endpoint *endpoint = connection->endpoint;
    h3_stream *stream = h3_stream_find(connection, stream_id);
    size_t cap = endpoint->max_body_bytes < endpoint->max_buffer_bytes
        ? endpoint->max_body_bytes : endpoint->max_buffer_bytes;
    size_t extra = (flags & NGTCP2_STREAM_DATA_FLAG_FIN) != 0 ? 256 : 0;
    if (!connection->connected || !quic_stream_allows_receive(endpoint, stream_id))
        return NGTCP2_ERR_CALLBACK_FAILURE;
    if (stream == NULL) {
        /* Локальный bidi-поток должен существовать до получения ответа peer-а. */
        if (quic_stream_is_local(endpoint, stream_id) || connection->streams_seen >= endpoint->max_streams * 2 || offset != 0)
            return NGTCP2_ERR_CALLBACK_FAILURE;
        stream = ecalloc(1, sizeof(*stream));
        stream->id = stream_id;
        ZVAL_UNDEF(&stream->headers);
        ZVAL_UNDEF(&stream->trailers);
        stream->next = connection->streams;
        connection->streams = stream;
        connection->streams_seen++;
    }
    if (stream->raw_read_cancelled) return 0;
    if (endpoint->streaming_receive)
        return quic_enqueue_stream_data(connection, stream, flags, offset, data, len);
    if (stream->complete || offset != stream->body_len || stream->body_len > cap
        || len > cap - stream->body_len
        || len > endpoint->max_buffer_bytes - connection->buffered_bytes
        || extra > H3_MAX_TOTAL_BUFFER_BYTES - endpoint->total_buffered_bytes
        || len > H3_MAX_TOTAL_BUFFER_BYTES - endpoint->total_buffered_bytes - extra)
        return NGTCP2_ERR_CALLBACK_FAILURE;
    if (len > 0) {
        size_t required = stream->body_len + len;
        if (required > stream->body_cap) {
            size_t new_cap = stream->body_cap == 0 ? 4096 : stream->body_cap;
            if (new_cap > cap) new_cap = cap;
            while (new_cap < required) {
                if (new_cap > cap / 2) { new_cap = cap; break; }
                new_cap *= 2;
            }
            stream->body = stream->body == NULL ? emalloc(new_cap) : erealloc(stream->body, new_cap);
            stream->body_cap = new_cap;
        }
        memcpy(stream->body + stream->body_len, data, len);
        stream->body_len += len;
        stream->buffered_bytes += len;
        connection->buffered_bytes += len;
        endpoint->total_buffered_bytes += len;
    }
    if ((flags & NGTCP2_STREAM_DATA_FLAG_FIN) != 0) {
        h3_event *event = ecalloc(1, sizeof(*event));
        stream->complete = 1;
        /* В событие переносится только входящее тело. Буфер отправки может
         * оставаться занят до ACK/stream_close на локальном bidi-потоке. */
        event->buffered_bytes = stream->body_len + extra;
        array_init(&event->value);
        add_assoc_string(&event->value, "type", "stream");
        add_assoc_long(&event->value, "connection_id", (zend_long)connection->id);
        add_assoc_long(&event->value, "stream_id", (zend_long)stream_id);
        add_assoc_bool(&event->value, "bidirectional", (stream_id & 2) == 0);
        add_assoc_stringl(&event->value, "data", stream->body != NULL ? stream->body : "", stream->body_len);
        add_assoc_string(&event->value, "remote_address", connection->remote_text);
        event->next = NULL;
        if (endpoint->event_tail != NULL) endpoint->event_tail->next = event;
        else endpoint->event_head = event;
        endpoint->event_tail = event;
        endpoint->total_buffered_bytes += extra;
        connection->buffered_bytes -= stream->body_len;
        stream->buffered_bytes -= stream->body_len;
        if (stream->body != NULL) efree(stream->body);
        stream->body = NULL;
        stream->body_cap = stream->body_len = 0;
    }
    /* Лимит тела — абсолютный для потока. Кредит возвращается только
     * на уровне соединения, чтобы другие потоки могли завершиться. */
    ngtcp2_conn_extend_max_offset(connection->quic, len);
    return 0;
}

static int h3_recv_stream_data(ngtcp2_conn *conn, uint32_t flags, int64_t stream_id,
                               uint64_t offset, const uint8_t *data, size_t len,
                               void *user_data, void *stream_user_data)
{
    h3_connection *connection = (h3_connection *)user_data;
    nghttp3_ssize consumed;
    (void)conn;
    if ((flags & NGTCP2_STREAM_DATA_FLAG_0RTT) != 0)
        return NGTCP2_ERR_CALLBACK_FAILURE;
    if (connection->endpoint->raw_mode)
        return quic_recv_raw_stream(connection, flags, stream_id, offset, data, len);
    if (connection->http == NULL) return NGTCP2_ERR_CALLBACK_FAILURE;
    consumed = nghttp3_conn_read_stream(connection->http, stream_id, data, len,
        (flags & NGTCP2_STREAM_DATA_FLAG_FIN) != 0);
    if (consumed < 0) return NGTCP2_ERR_CALLBACK_FAILURE;
    if (consumed > 0) {
        ngtcp2_conn_extend_max_offset(connection->quic, (uint64_t)consumed);
        if (ngtcp2_conn_extend_max_stream_offset(connection->quic, stream_id,
                                                 (uint64_t)consumed) != 0)
            return NGTCP2_ERR_CALLBACK_FAILURE;
    }
    (void)stream_user_data;
    return 0;
}

static int h3_extend_max_stream_data(ngtcp2_conn *conn, int64_t stream_id,
                                     uint64_t max_data, void *user_data,
                                     void *stream_user_data)
{
    h3_connection *connection = (h3_connection *)user_data;
    (void)conn;
    (void)max_data;
    (void)stream_user_data;
    if (connection->http != NULL
        && nghttp3_conn_unblock_stream(connection->http, stream_id) != 0) {
        return NGTCP2_ERR_CALLBACK_FAILURE;
    }
    return 0;
}

static nghttp3_ssize h3_read_response_body(nghttp3_conn *http, int64_t stream_id,
                                          nghttp3_vec *vec, size_t veccnt, uint32_t *pflags,
                                          void *conn_user_data, void *stream_user_data)
{
    h3_stream *stream = (h3_stream *)stream_user_data;
    size_t remaining;
    (void)http;
    (void)stream_id;
    (void)conn_user_data;
    if (stream == NULL || veccnt == 0) return NGHTTP3_ERR_CALLBACK_FAILURE;
    remaining = stream->response_len - stream->response_offset;
    if (stream->response_streaming) {
        if (remaining == 0) {
            if (!stream->response_finish_requested || !stream->response_trailers_submitted)
                return NGHTTP3_ERR_WOULDBLOCK;
            *pflags |= NGHTTP3_DATA_FLAG_EOF;
            if (stream->response_trailer_count > 0)
                *pflags |= NGHTTP3_DATA_FLAG_NO_END_STREAM;
            return 0;
        }
        vec[0].base = (uint8_t *)stream->response_body + stream->response_offset;
        vec[0].len = remaining;
        stream->response_offset += remaining;
        if (stream->response_finish_requested && stream->response_trailers_submitted
            && stream->response_offset == stream->response_len) {
            *pflags |= NGHTTP3_DATA_FLAG_EOF;
            if (stream->response_trailer_count > 0)
                *pflags |= NGHTTP3_DATA_FLAG_NO_END_STREAM;
        }
        return 1;
    }
    if (remaining == 0) {
        if (stream->upload_streaming && !stream->upload_finished)
            return NGHTTP3_ERR_WOULDBLOCK;
        *pflags |= NGHTTP3_DATA_FLAG_EOF;
        return 0;
    }
    vec[0].base = (uint8_t *)stream->response_body + stream->response_offset;
    vec[0].len = remaining;
    stream->response_offset += remaining;
    if (!stream->upload_streaming || stream->upload_finished)
        *pflags |= NGHTTP3_DATA_FLAG_EOF;
    return 1;
}

/* nghttp3 сообщает ACK только для DATA payload, исключая framing и HEADERS.
 * Один неизменяемый блок можно освободить после подтверждения всех его байтов. */
static int h3_upload_acked(nghttp3_conn *http, int64_t stream_id, uint64_t len,
                           void *conn_user_data, void *stream_user_data)
{
    h3_connection *connection = (h3_connection *)conn_user_data;
    h3_stream *stream = (h3_stream *)stream_user_data;
    (void)http;
    (void)stream_id;
    if (stream == NULL || (!stream->upload_streaming && !stream->response_streaming) || len == 0) return 0;
    if (stream->response_body == NULL || stream->upload_acked > stream->response_offset
        || len > stream->response_offset - stream->upload_acked)
        return NGHTTP3_ERR_CALLBACK_FAILURE;
    stream->upload_acked += (size_t)len;
    if (stream->upload_acked == stream->response_len) {
        size_t bytes = stream->response_len;
        efree(stream->response_body);
        stream->response_body = NULL;
        stream->response_len = stream->response_offset = stream->upload_acked = 0;
        if (stream->upload_streaming) stream->request_retained_bytes -= bytes;
        stream->buffered_bytes -= bytes;
        connection->buffered_bytes -= bytes;
        connection->endpoint->total_buffered_bytes -= bytes;
        if (stream->response_streaming) {
            if (!stream->response_finish_requested
                && quic_stream_lifecycle_event(connection, "response_writable", stream_id, 0, 0) != 0)
                return NGHTTP3_ERR_CALLBACK_FAILURE;
        } else if (!stream->upload_finished && !stream->request_cancelled && !stream->complete
            && quic_stream_lifecycle_event(connection, "request_writable", stream_id, 0, 0) != 0)
            return NGHTTP3_ERR_CALLBACK_FAILURE;
    }
    return 0;
}

/* GOAWAY не закрывает принятые потоки. Новые запросы запрещаем сразу,
 * ещё до выдачи события приложению; границу проверяет также nghttp3. */
static int h3_peer_shutdown(nghttp3_conn *http, int64_t id, void *conn_user_data)
{
    h3_connection *connection = (h3_connection *)conn_user_data;
    h3_endpoint *endpoint = connection->endpoint;
    h3_event *event;
    (void)http;
    /* Клиентский GOAWAY на сервере относится к push, который не поддерживаем. */
    if (endpoint->local_is_server) return 0;
    if (id < 0 || (id & 3) != 0
        || (connection->peer_goaway && id > connection->peer_goaway_id))
        return NGHTTP3_ERR_CALLBACK_FAILURE;
    if (connection->peer_goaway && id == connection->peer_goaway_id) return 0;
    connection->peer_goaway = 1;
    connection->peer_goaway_id = id;
    if (256 > H3_MAX_TOTAL_BUFFER_BYTES - endpoint->total_buffered_bytes)
        return NGHTTP3_ERR_CALLBACK_FAILURE;
    event = ecalloc(1, sizeof(*event));
    event->buffered_bytes = 256;
    array_init(&event->value);
    add_assoc_string(&event->value, "type", "goaway");
    add_assoc_long(&event->value, "connection_id", (zend_long)connection->id);
    add_assoc_str(&event->value, "first_rejected_stream_id", strpprintf(0, "%" PRIu64, (uint64_t)id));
    if (endpoint->event_tail != NULL) endpoint->event_tail->next = event;
    else endpoint->event_head = event;
    endpoint->event_tail = event;
    endpoint->total_buffered_bytes += 256;
    return 0;
}

static int h3_setup_http(h3_connection *connection)
{
    nghttp3_callbacks callbacks;
    nghttp3_settings settings;
    int64_t ctrl, qenc, qdec;
    int rv;
    memset(&callbacks, 0, sizeof(callbacks));
    callbacks.shutdown = h3_peer_shutdown;
    callbacks.acked_stream_data = h3_upload_acked;
    callbacks.stream_close = h3_http_stream_close;
    callbacks.stop_sending = h3_stop_sending;
    callbacks.reset_stream = h3_reset_stream;
    callbacks.recv_data = h3_recv_body;
    callbacks.deferred_consume = h3_deferred_consume;
    callbacks.begin_headers = h3_begin_headers;
    callbacks.recv_header = h3_recv_header;
    callbacks.end_headers = h3_end_headers;
    callbacks.begin_trailers = h3_begin_trailers;
    callbacks.recv_trailer = h3_recv_header;
    callbacks.end_trailers = h3_end_headers;
    callbacks.end_stream = h3_end_stream;
    nghttp3_settings_default(&settings);
    settings.qpack_max_dtable_capacity = 0;
    settings.qpack_blocked_streams = 0;
    /* Один HTTP/3 движок, но разные роли и пространства stream ID. */
    rv = connection->endpoint->local_is_server
        ? nghttp3_conn_server_new(&connection->http, &callbacks, &settings,
                                  nghttp3_mem_default(), connection)
        : nghttp3_conn_client_new(&connection->http, &callbacks, &settings,
                                  nghttp3_mem_default(), connection);
    if (rv != 0) return -1;
    nghttp3_conn_set_max_concurrent_streams(connection->http, connection->endpoint->max_streams);
    if (ngtcp2_conn_get_streams_uni_left(connection->quic) < 3) return -1;
    if (ngtcp2_conn_open_uni_stream(connection->quic, &ctrl, NULL) != 0
        || nghttp3_conn_bind_control_stream(connection->http, ctrl) != 0
        || ngtcp2_conn_open_uni_stream(connection->quic, &qenc, NULL) != 0
        || ngtcp2_conn_open_uni_stream(connection->quic, &qdec, NULL) != 0
        || nghttp3_conn_bind_qpack_streams(connection->http, qenc, qdec) != 0) return -1;
    if (connection->endpoint->local_is_server)
        nghttp3_conn_set_max_client_streams_bidi(connection->http, connection->endpoint->max_streams);
    return 0;
}

/* Первый этап rebinding ограничен сменой порта на том же IP. */
static zend_bool quic_same_ip(const struct sockaddr_storage *a, const struct sockaddr_storage *b)
{
    if (a->ss_family != b->ss_family) return 0;
    if (a->ss_family == AF_INET) {
        const struct sockaddr_in *v4a = (const struct sockaddr_in *)a;
        const struct sockaddr_in *v4b = (const struct sockaddr_in *)b;
        return memcmp(&v4a->sin_addr, &v4b->sin_addr, sizeof(v4a->sin_addr)) == 0;
    }
    if (a->ss_family == AF_INET6) {
        const struct sockaddr_in6 *v6a = (const struct sockaddr_in6 *)a;
        const struct sockaddr_in6 *v6b = (const struct sockaddr_in6 *)b;
        return v6a->sin6_scope_id == v6b->sin6_scope_id
            && memcmp(&v6a->sin6_addr, &v6b->sin6_addr, sizeof(v6a->sin6_addr)) == 0;
    }
    return 0;
}

static h3_connection *h3_find_connection(h3_endpoint *endpoint,
                                         const struct sockaddr_storage *remote,
                                         socklen_t remote_len,
                                         const struct sockaddr_storage *local,
                                         const uint8_t *dcid, size_t dcid_len, zend_bool short_header)
{
    h3_connection *connection;
    uint8_t key[32];
    if (dcid_len == 0 || dcid_len > NGTCP2_MAX_CIDLEN) return NULL;
    connection = zend_hash_str_find_ptr(&endpoint->cid_routes, (const char *)dcid, dcid_len);
    if (connection != NULL) {
        zend_bool same_remote = connection->remote_len == remote_len
            && memcmp(&connection->remote, remote, remote_len) == 0;
        if (same_remote || (endpoint->local_is_server
            && endpoint->allow_rebinding && connection->connected && short_header
            && connection->remote.ss_family == remote->ss_family
            && quic_scope_id(&connection->remote) == quic_scope_id(remote)
            && (endpoint->allow_ip_migration || quic_same_ip(&connection->remote, remote))))
            return connection;
    }
    /* Initial alias никогда не даёт разрешения на rebinding. */
    if (!short_header && endpoint->local_is_server
        && h3_initial_route_key(endpoint, remote, local, dcid, dcid_len, key) == 0) {
        connection = zend_hash_str_find_ptr(&endpoint->initial_routes, (const char *)key, sizeof(key));
        if (connection != NULL && connection->remote_len == remote_len
            && memcmp(&connection->remote, remote, remote_len) == 0) return connection;
    }
    return NULL;
}

static void h3_close_connection(h3_endpoint *endpoint, h3_connection *connection, const char *reason)
{
    h3_connection **link;
    if (!atomic_load(&h3_random_failed)) h3_emit_close_packet(connection);
    h3_event_enqueue(endpoint, "closed", connection, reason);
    for (link = &endpoint->connections; *link != NULL; link = &(*link)->next) {
        if (*link == connection) {
            *link = connection->next;
            endpoint->connection_count--;
            if (!connection->connected && endpoint->half_open_count > 0) endpoint->half_open_count--;
            h3_connection_destroy(connection);
            return;
        }
    }
}

static void h3_discard_connection(h3_endpoint *endpoint, h3_connection *connection)
{
    h3_connection **link;
    for (link = &endpoint->connections; *link != NULL; link = &(*link)->next) {
        if (*link == connection) {
            *link = connection->next;
            endpoint->connection_count--;
            if (!connection->connected && endpoint->half_open_count > 0) endpoint->half_open_count--;
            h3_connection_destroy(connection);
            return;
        }
    }
}

/* ngtcp2 Retry token may not include sin6_scope_id in its address encoding.
 * Для scoped paths дополнительно привязываем секрет к local tuple и remote scope.
 * Для обычных адресов формат/секрет остаются прежними. */
static int quic_retry_key(h3_endpoint *endpoint, const struct sockaddr_storage *remote,
                          const struct sockaddr_storage *local, uint8_t key[32])
{
    if (!quic_scope_id(remote) && !quic_scope_id(local)) {
        memcpy(key, endpoint->retry_secret, 32);
        return 0;
    }
    uint8_t input[sizeof(*local) + 4];
    uint32_t scope = htonl(quic_scope_id(remote));
    memcpy(input, local, sizeof(*local));
    memcpy(input + sizeof(*local), &scope, sizeof(scope));
    return gnutls_hmac_fast(GNUTLS_MAC_SHA256, endpoint->retry_secret,
                            sizeof(endpoint->retry_secret), input, sizeof(input), key);
}

static int h3_emit_retry(h3_endpoint *endpoint, const ngtcp2_pkt_hd *hd,
                         const struct sockaddr_storage *remote, socklen_t remote_len,
                         const struct sockaddr_storage *local, size_t received_len)
{
    uint8_t token[NGTCP2_CRYPTO_MAX_RETRY_TOKENLEN], retry_key[32];
    uint8_t packet[NGTCP2_MAX_UDP_PAYLOAD_SIZE];
    ngtcp2_cid retry_scid;
    ngtcp2_ssize token_len;
    ngtcp2_ssize packet_len;
    memset(&retry_scid, 0, sizeof(retry_scid));
    retry_scid.datalen = H3_QUIC_MAX_CID;
    if (quic_generate_local_cid(endpoint, &retry_scid, H3_QUIC_MAX_CID) != 0) {
        atomic_store(&h3_random_failed, 1);
        return -1;
    }
    if (quic_retry_key(endpoint, remote, local, retry_key) != 0) return -1;
    token_len = ngtcp2_crypto_generate_retry_token(token, retry_key,
        sizeof(retry_key), hd->version,
        (const ngtcp2_sockaddr *)remote, remote_len, &retry_scid, &hd->dcid, h3_now_ns());
    if (token_len < 0) return -1;
    packet_len = ngtcp2_crypto_write_retry(packet, sizeof(packet), hd->version,
        &hd->scid, &retry_scid, &hd->dcid, token, (size_t)token_len);
    if (packet_len <= 0 || (size_t)packet_len >= received_len
        || (size_t)packet_len > received_len * 3) return -1;
    if (h3_output_enqueue_datagram(endpoint, 0, remote, packet, (size_t)packet_len) != 0) return -1;
    if (endpoint->local_address_metadata) {
        h3_output *output = endpoint->output_tail;
        output->local_address_len = h3_format_address(local, output->local_address, sizeof(output->local_address));
    }
    return 0;
}

static int h3_create_connection(h3_endpoint *endpoint, const ngtcp2_pkt_hd *hd,
                                const struct sockaddr_storage *remote, socklen_t remote_len,
                                const struct sockaddr_storage *local, socklen_t local_len,
                                const ngtcp2_cid *original_dcid, zend_bool retried,
                                zend_string *server_name, h3_connection **result)
{
    h3_connection *connection;
    ngtcp2_callbacks callbacks;
    ngtcp2_settings settings;
    ngtcp2_transport_params params;
    ngtcp2_path path;
    ngtcp2_cid dcid, scid;
    gnutls_datum_t alpn;
    static unsigned char alpn_data[] = "h3";
    const char *priority_error = NULL;
    int rv;
    if (endpoint->connection_count >= endpoint->max_connections
        || endpoint->half_open_count >= endpoint->max_half_open_connections
        || endpoint->next_connection_id > (uint64_t)ZEND_LONG_MAX) return -1;
    connection = ecalloc(1, sizeof(*connection));
    connection->endpoint = endpoint;
    connection->id = endpoint->next_connection_id++;
    connection->remote = *remote;
    connection->remote_len = remote_len;
    connection->local = *local;
    connection->local_len = local_len;
    connection->created_at_ns = h3_now_ns();
    if (h3_format_address(remote, connection->remote_text, sizeof(connection->remote_text)) == 0) goto failed;
    if (endpoint->local_is_server) {
        dcid = hd->scid;
        connection->initial_dcid = hd->dcid;
    } else {
        /* Начальный DCID клиента случаен, входящий трафик маршрутизируется
         * только по собственным CID. Имя TLS живёт до уничтожения сессии. */
        dcid.datalen = H3_QUIC_MAX_CID;
        if (gnutls_rnd(GNUTLS_RND_RANDOM, dcid.data, dcid.datalen) != 0) goto failed;
        connection->server_name = zend_string_copy(server_name);
    }
    if (endpoint->local_is_server) {
        if (h3_initial_route_key(endpoint, remote, local, hd->dcid.data, hd->dcid.datalen,
                                 connection->initial_route_key) != 0
            || zend_hash_str_add_ptr(&endpoint->initial_routes, (const char *)connection->initial_route_key,
                    sizeof(connection->initial_route_key), connection) == NULL) goto failed;
        connection->initial_route_registered = 1;
    }
    if (h3_register_cid(connection, &scid, H3_QUIC_MAX_CID) != 0) goto failed;
    connection->server_scid = scid;
    memset(&path, 0, sizeof(path));
    path.local.addr = (struct sockaddr *)&connection->local;
    path.local.addrlen = connection->local_len;
    path.remote.addr = (struct sockaddr *)&connection->remote;
    path.remote.addrlen = connection->remote_len;
    memset(&callbacks, 0, sizeof(callbacks));
    if (endpoint->local_is_server) {
        callbacks.recv_client_initial = h3_recv_client_initial;
    } else {
        callbacks.client_initial = quic_client_initial;
        callbacks.recv_retry = ngtcp2_crypto_recv_retry_cb;
    }
    callbacks.recv_crypto_data = h3_recv_crypto;
    callbacks.handshake_completed = h3_handshake_completed;
    callbacks.recv_stream_data = h3_recv_stream_data;
    callbacks.acked_stream_data_offset = h3_acked_stream_data;
    callbacks.stream_close = h3_quic_stream_close;
    callbacks.stream_reset = quic_peer_stream_reset;
    if (endpoint->raw_mode) {
        if (endpoint->max_datagram_frame_size) {
            callbacks.recv_datagram = quic_recv_datagram;
            callbacks.ack_datagram = quic_ack_datagram;
            callbacks.lost_datagram = quic_lost_datagram;
        }
    }
    callbacks.extend_max_stream_data = h3_extend_max_stream_data;
    callbacks.encrypt = ngtcp2_crypto_encrypt_cb;
    callbacks.decrypt = ngtcp2_crypto_decrypt_cb;
    callbacks.hp_mask = ngtcp2_crypto_hp_mask_cb;
    callbacks.rand = h3_rand;
    callbacks.get_new_connection_id = h3_get_new_cid;
    callbacks.remove_connection_id = h3_remove_cid;
    callbacks.get_path_challenge_data = ngtcp2_crypto_get_path_challenge_data_cb;
    if ((endpoint->local_is_server && endpoint->allow_rebinding)
        || (!endpoint->local_is_server && endpoint->client_migration))
        callbacks.path_validation = quic_path_validated;
    callbacks.update_key = h3_update_key;
    callbacks.delete_crypto_aead_ctx = ngtcp2_crypto_delete_crypto_aead_ctx_cb;
    callbacks.delete_crypto_cipher_ctx = ngtcp2_crypto_delete_crypto_cipher_ctx_cb;
    ngtcp2_settings_default(&settings);
    settings.initial_ts = connection->created_at_ns;
    settings.max_tx_udp_payload_size = endpoint->raw_mode
        ? endpoint->max_tx_udp_payload_size : H3_MAX_DATAGRAM_BYTES;
    if (endpoint->raw_mode) {
        settings.no_pmtud = !endpoint->pmtud || endpoint->max_tx_udp_payload_size == 1200;
    }
    if (retried) {
        settings.token = hd->token;
        settings.tokenlen = hd->tokenlen;
        settings.token_type = NGTCP2_TOKEN_TYPE_RETRY;
    }
    ngtcp2_transport_params_default(&params);
    if (endpoint->local_is_server) {
        params.original_dcid = *original_dcid;
        params.original_dcid_present = 1;
    }
    if (retried) {
        params.retry_scid = hd->dcid;
        params.retry_scid_present = 1;
    }
    params.initial_max_data = endpoint->max_buffer_bytes;
    params.initial_max_stream_data_bidi_local = endpoint->max_body_bytes;
    params.initial_max_stream_data_bidi_remote = endpoint->max_body_bytes;
    params.initial_max_stream_data_uni = endpoint->raw_mode ? endpoint->max_body_bytes : endpoint->max_header_bytes;
    if (endpoint->streaming_receive) {
        uint64_t window = endpoint->max_body_bytes < endpoint->max_buffer_bytes
            ? endpoint->max_body_bytes : endpoint->max_buffer_bytes;
        params.initial_max_stream_data_bidi_local = window;
        params.initial_max_stream_data_bidi_remote = window;
        params.initial_max_stream_data_uni = window;
    }
    /* HTTP/3 не допускает серверных bidi-потоков; raw QUIC сохраняет обе роли. */
    params.initial_max_streams_bidi = endpoint->raw_mode || endpoint->local_is_server
        ? endpoint->max_streams : 0;
    params.initial_max_streams_uni = endpoint->raw_mode ? endpoint->max_streams : 3;
    params.max_idle_timeout = endpoint->idle_timeout_ms * NGTCP2_MILLISECONDS;
    params.active_connection_id_limit = 8;
    if (endpoint->local_is_server)
        params.disable_active_migration = !endpoint->allow_ip_migration;
    params.max_datagram_frame_size = endpoint->max_datagram_frame_size;
    rv = endpoint->local_is_server
        ? ngtcp2_conn_server_new(&connection->quic, &dcid, &scid, &path, hd->version,
                                &callbacks, &settings, &params, NULL, connection)
        : ngtcp2_conn_client_new(&connection->quic, &dcid, &scid, &path, NGTCP2_PROTO_VER_V1,
                                &callbacks, &settings, &params, NULL, connection);
    if (rv != 0) goto failed;
    if (gnutls_init(&connection->tls, (endpoint->local_is_server ? GNUTLS_SERVER : GNUTLS_CLIENT) | GNUTLS_NO_TICKETS) != 0) goto failed;
    connection->conn_ref.get_conn = h3_tls_get_conn;
    connection->conn_ref.user_data = connection;
    gnutls_session_set_ptr(connection->tls, &connection->conn_ref);
    if ((endpoint->local_is_server
            ? ngtcp2_crypto_gnutls_configure_server_session(connection->tls)
            : ngtcp2_crypto_gnutls_configure_client_session(connection->tls)) != 0
        || gnutls_priority_set_direct(connection->tls, "NORMAL:-VERS-ALL:+VERS-TLS1.3", &priority_error) != 0
        || gnutls_credentials_set(connection->tls, GNUTLS_CRD_CERTIFICATE, endpoint->credentials) != 0) goto failed;
    alpn.data = endpoint->raw_mode ? (unsigned char *)ZSTR_VAL(endpoint->raw_alpn) : alpn_data;
    alpn.size = endpoint->raw_mode ? (unsigned int)ZSTR_LEN(endpoint->raw_alpn) : 2;
    if (gnutls_alpn_set_protocols(connection->tls, &alpn, 1,
            endpoint->local_is_server ? GNUTLS_ALPN_SERVER_PRECEDENCE : 0) != 0) goto failed;
    if (!endpoint->local_is_server) {
        if (gnutls_server_name_set(connection->tls, GNUTLS_NAME_DNS,
                ZSTR_VAL(connection->server_name), ZSTR_LEN(connection->server_name)) != 0) goto failed;
        /* Проверка цепочки и имени обязательна; режима verify=false нет. */
        gnutls_session_set_verify_cert(connection->tls, ZSTR_VAL(connection->server_name), 0);
    }
    ngtcp2_conn_set_tls_native_handle(connection->quic, connection->tls);
    if (zend_hash_index_add_ptr(&endpoint->id_routes, (zend_ulong)connection->id, connection) == NULL)
        goto failed;
    connection->next = endpoint->connections;
    endpoint->connections = connection;
    endpoint->connection_count++;
    endpoint->half_open_count++;
    *result = connection;
    return 0;
failed:
    if (connection->tls != NULL) gnutls_deinit(connection->tls);
    if (connection->quic != NULL) ngtcp2_conn_del(connection->quic);
    h3_unregister_routes(connection);
    if (connection->server_name != NULL) zend_string_release(connection->server_name);
    efree(connection);
    return -1;
}

static void h3_string_wipe_release(zend_string *value)
{
    volatile unsigned char *p;
    size_t i;
    if (value == NULL) return;
    p = (volatile unsigned char *)ZSTR_VAL(value);
    for (i = 0; i < ZSTR_LEN(value); i++) p[i] = 0;
    zend_string_release(value);
}

static inline h3_endpoint *h3_endpoint_from_obj(zend_object *obj)
{
    return (h3_endpoint *)((char *)obj - XtOffsetOf(h3_endpoint, std));
}

#define Z_H3_ENDPOINT_P(zv) h3_endpoint_from_obj(Z_OBJ_P((zv)))

static zend_object *h3_endpoint_create_object(zend_class_entry *ce)
{
    h3_endpoint *endpoint = zend_object_alloc(sizeof(*endpoint), ce);
    endpoint->credentials = NULL;
    endpoint->raw_mode = ce == quic_endpoint_ce;
    endpoint->local_is_server = 1;
    endpoint->max_connections = H3_DEFAULT_MAX_CONNECTIONS;
    endpoint->max_half_open_connections = H3_DEFAULT_MAX_HALF_OPEN;
    endpoint->max_streams = H3_DEFAULT_MAX_STREAMS;
    endpoint->max_header_bytes = H3_DEFAULT_MAX_HEADER_BYTES;
    endpoint->max_header_count = H3_DEFAULT_MAX_HEADER_COUNT;
    endpoint->max_body_bytes = H3_DEFAULT_MAX_BODY_BYTES;
    endpoint->max_buffer_bytes = H3_DEFAULT_MAX_BUFFER_BYTES;
    endpoint->max_output_bytes = H3_DEFAULT_MAX_OUTPUT_BYTES;
    endpoint->idle_timeout_ms = 30000;
    endpoint->next_connection_id = 1;
    zend_hash_init(&endpoint->cid_routes, 8, NULL, NULL, 0);
    zend_hash_init(&endpoint->initial_routes, 8, NULL, NULL, 0);
    zend_hash_init(&endpoint->id_routes, 8, NULL, NULL, 0);
    zend_object_std_init(&endpoint->std, ce);
    object_properties_init(&endpoint->std, ce);
    endpoint->std.handlers = &h3_endpoint_handlers;
    return &endpoint->std;
}

static void h3_connection_destroy(h3_connection *connection)
{
    h3_stream *stream = connection->streams;
    quic_receive_credit *credit = connection->raw_receive_credits;
    while (credit != NULL) {
        quic_receive_credit *next = credit->next;
        efree(credit);
        credit = next;
    }
    connection->endpoint->total_buffered_bytes -= connection->raw_delivered_bytes;
    if (connection->buffered_bytes <= connection->endpoint->total_buffered_bytes)
        connection->endpoint->total_buffered_bytes -= connection->buffered_bytes;
    /* Сначала уничтожаем движки, которые могут удерживать указатели на буферы. */
    if (connection->http != NULL) nghttp3_conn_del(connection->http);
    if (connection->quic != NULL) ngtcp2_conn_del(connection->quic);
    h3_unregister_routes(connection);
    while (stream != NULL) {
        h3_stream *next = stream->next;
        h3_stream_destroy(stream);
        stream = next;
    }
    if (connection->tls != NULL) gnutls_deinit(connection->tls);
    if (connection->server_name != NULL) zend_string_release(connection->server_name);
    efree(connection);
}

static void h3_endpoint_free_object(zend_object *obj)
{
    h3_endpoint *endpoint = h3_endpoint_from_obj(obj);
    h3_connection *connection = endpoint->connections;
    h3_output *output = endpoint->output_head;
    h3_event *event = endpoint->event_head;
    while (connection != NULL) {
        h3_connection *next = connection->next;
        h3_connection_destroy(connection);
        connection = next;
    }
    zend_hash_destroy(&endpoint->cid_routes);
    zend_hash_destroy(&endpoint->initial_routes);
    zend_hash_destroy(&endpoint->id_routes);
    while (output != NULL) {
        h3_output *next = output->next;
        efree(output->address);
        efree(output->datagram);
        efree(output);
        output = next;
    }
    while (event != NULL) {
        h3_event *next = event->next;
        zval_ptr_dtor(&event->value);
        efree(event);
        event = next;
    }
    if (endpoint->credentials != NULL) {
        gnutls_certificate_free_credentials(endpoint->credentials);
        endpoint->credentials = NULL;
    }
    if (endpoint->raw_alpn != NULL) zend_string_release(endpoint->raw_alpn);
    memset(endpoint->reset_secret, 0, sizeof(endpoint->reset_secret));
    memset(endpoint->retry_secret, 0, sizeof(endpoint->retry_secret));
    memset(endpoint->routing_secret, 0, sizeof(endpoint->routing_secret));
    memset(endpoint->worker_route_key, 0, sizeof(endpoint->worker_route_key));
    zend_object_std_dtor(&endpoint->std);
}

static zend_bool h3_read_limit(HashTable *options, const char *name, size_t name_len,
                               size_t *value, size_t default_value, size_t minimum,
                               size_t maximum)
{
    zval *item = zend_hash_str_find(options, name, name_len);
    zend_long parsed;
    if (item == NULL) {
        *value = default_value;
        return 1;
    }
    if (Z_TYPE_P(item) != IS_LONG) {
        zend_value_error("HTTP/3 option '%s' must be an integer.", name);
        return 0;
    }
    parsed = Z_LVAL_P(item);
    if (parsed < 0 || (uint64_t)parsed < minimum || (uint64_t)parsed > maximum) {
        zend_value_error("HTTP/3 option '%s' is outside the supported finite range.", name);
        return 0;
    }
    *value = (size_t)parsed;
    return 1;
}

static zend_bool h3_read_string(HashTable *options, const char *name, size_t name_len,
                                zend_string **value, zend_bool required)
{
    zval *item = zend_hash_str_find(options, name, name_len);
    if (item == NULL) {
        if (required) {
            zend_value_error("HTTP/3 option '%s' is required.", name);
            return 0;
        }
        *value = NULL;
        return 1;
    }
    if (Z_TYPE_P(item) != IS_STRING || Z_STRLEN_P(item) == 0
        || memchr(Z_STRVAL_P(item), '\0', Z_STRLEN_P(item)) != NULL) {
        zend_value_error("HTTP/3 option '%s' must be a non-empty string without NUL bytes.", name);
        return 0;
    }
    *value = zend_string_copy(Z_STR_P(item));
    return 1;
}

ZEND_BEGIN_ARG_INFO_EX(arginfo_h3_construct, 0, 0, 1)
    ZEND_ARG_TYPE_INFO(0, options, IS_ARRAY, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_INFO_EX(arginfo_h3_receive, 0, 0, 3)
    ZEND_ARG_TYPE_INFO(0, datagram, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, remoteAddress, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, localAddress, IS_STRING, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_INFO_EX(arginfo_h3_none, 0, 0, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_INFO_EX(arginfo_h3_close, 0, 0, 1)
    ZEND_ARG_TYPE_INFO(0, connectionId, IS_LONG, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_INFO_EX(arginfo_quic_route_packet, 0, 0, 3)
    ZEND_ARG_TYPE_INFO(0, datagram, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, key, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, workerCount, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, acceptingWorkers, IS_STRING, 1, "null")
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_INFO_EX(arginfo_quic_migrate, 0, 0, 2)
    ZEND_ARG_TYPE_INFO(0, connectionId, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, localAddress, IS_STRING, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_INFO_EX(arginfo_quic_connect, 0, 0, 3)
    ZEND_ARG_TYPE_INFO(0, remoteAddress, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, localAddress, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, serverName, IS_STRING, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_INFO_EX(arginfo_quic_abort, 0, 0, 1)
    ZEND_ARG_TYPE_INFO(0, connectionId, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, applicationErrorCode, IS_LONG, 0, "0")
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_INFO_EX(arginfo_quic_open, 0, 0, 1)
    ZEND_ARG_TYPE_INFO(0, connectionId, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, bidirectional, _IS_BOOL, 0, "true")
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_INFO_EX(arginfo_quic_consume, 0, 0, 3)
    ZEND_ARG_TYPE_INFO(0, connectionId, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, streamId, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, bytes, IS_LONG, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_INFO_EX(arginfo_quic_cancel, 0, 0, 2)
    ZEND_ARG_TYPE_INFO(0, connectionId, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, streamId, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, applicationErrorCode, IS_LONG, 0, "0")
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_INFO_EX(arginfo_quic_finish, 0, 0, 2)
    ZEND_ARG_TYPE_INFO(0, connectionId, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, streamId, IS_LONG, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_INFO_EX(arginfo_quic_datagram, 0, 0, 2)
    ZEND_ARG_TYPE_INFO(0, connectionId, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, data, IS_STRING, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_INFO_EX(arginfo_quic_udp_socket, 0, 0, 1)
    ZEND_ARG_INFO(0, socket)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_INFO_EX(arginfo_quic_udp_connect_scoped, 0, 0, 2)
    ZEND_ARG_INFO(0, socket)
    ZEND_ARG_TYPE_INFO(0, address, IS_STRING, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_INFO_EX(arginfo_quic_udp_pktinfo_receive, 0, 0, 1)
    ZEND_ARG_INFO(0, socket)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, allowScoped, _IS_BOOL, 0, "false")
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_INFO_EX(arginfo_quic_udp_error_queue, 0, 0, 2)
    ZEND_ARG_INFO(0, socket)
    ZEND_ARG_TYPE_INFO(0, enabled, _IS_BOOL, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_INFO_EX(arginfo_quic_udp_poll_errors, 0, 0, 1)
    ZEND_ARG_INFO(0, socket)
    ZEND_ARG_TYPE_INFO(0, maxEvents, IS_LONG, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_INFO_EX(arginfo_quic_udp_send_from, 0, 0, 4)
    ZEND_ARG_INFO(0, socket)
    ZEND_ARG_TYPE_INFO(0, address, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, data, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, localAddress, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, interfaceIndex, IS_LONG, 0, "0")
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, toleratePathErrors, _IS_BOOL, 0, "false")
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_INFO_EX(arginfo_quic_udp_send, 0, 0, 3)
    ZEND_ARG_INFO(0, socket)
    ZEND_ARG_TYPE_INFO(0, address, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, data, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, toleratePathErrors, _IS_BOOL, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_INFO_EX(arginfo_quic_tracked_datagram, 0, 0, 3)
    ZEND_ARG_TYPE_INFO(0, connectionId, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, data, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, datagramId, IS_LONG, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_INFO_EX(arginfo_quic_submit, 0, 0, 3)
    ZEND_ARG_TYPE_INFO(0, connectionId, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, streamId, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, data, IS_STRING, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_INFO_EX(arginfo_h3_cancel_request, 0, 0, 2)
    ZEND_ARG_TYPE_INFO(0, connectionId, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, streamId, IS_LONG, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_INFO_EX(arginfo_h3_request, 0, 0, 6)
    ZEND_ARG_TYPE_INFO(0, connectionId, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, method, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, authority, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, path, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, headers, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO(0, body, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, streaming, _IS_BOOL, 0, "false")
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, streamResponse, _IS_BOOL, 0, "false")
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_INFO_EX(arginfo_h3_write_request, 0, 0, 3)
    ZEND_ARG_TYPE_INFO(0, connectionId, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, streamId, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, data, IS_STRING, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_INFO_EX(arginfo_h3_response, 0, 0, 5)
    ZEND_ARG_TYPE_INFO(0, connectionId, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, streamId, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, status, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, headers, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO(0, body, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, streaming, _IS_BOOL, 0, "false")
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_INFO_EX(arginfo_h3_consume_request, 0, 0, 3)
    ZEND_ARG_TYPE_INFO(0, connectionId, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, streamId, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, bytes, IS_LONG, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_INFO_EX(arginfo_h3_finish_response, 0, 0, 3)
    ZEND_ARG_TYPE_INFO(0, connectionId, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, streamId, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, trailers, IS_ARRAY, 0)
ZEND_END_ARG_INFO()

/* Инициирует QUIC v1 на уже выбранном UDP пути. Возвращаем ID попытки,
 * а готовность к потокам подтверждает только событие connected. */
PHP_METHOD(QuicEndpoint, connect)
{
    h3_endpoint *endpoint = Z_H3_ENDPOINT_P(ZEND_THIS);
    zend_string *remote_text, *local_text, *server_name;
    struct sockaddr_storage remote, local;
    socklen_t remote_len, local_len;
    h3_connection *connection;
    size_t i;
    uint8_t ip[16];
    ZEND_PARSE_PARAMETERS_START(3, 3)
        Z_PARAM_STR(remote_text)
        Z_PARAM_STR(local_text)
        Z_PARAM_STR(server_name)
    ZEND_PARSE_PARAMETERS_END();
    if (!endpoint->initialized || endpoint->local_is_server || endpoint->draining) {
        zend_throw_exception(spl_ce_LogicException, "QUIC client endpoint is unavailable.", 0);
        RETURN_THROWS();
    }
    if (ZSTR_LEN(server_name) == 0 || ZSTR_LEN(server_name) > 253
        || inet_pton(AF_INET, ZSTR_VAL(server_name), ip) == 1
        || inet_pton(AF_INET6, ZSTR_VAL(server_name), ip) == 1
        || h3_parse_address(ZSTR_VAL(remote_text), ZSTR_LEN(remote_text), &remote, &remote_len) != 0
        || h3_parse_address(ZSTR_VAL(local_text), ZSTR_LEN(local_text), &local, &local_len) != 0
        || remote.ss_family != local.ss_family
        || (endpoint->client_ipv6_scope
            ? (!quic_scope_id(&remote) || quic_scope_id(&remote) != quic_scope_id(&local))
            : (quic_scope_id(&remote) || quic_scope_id(&local)))) {
        zend_value_error("QUIC client requires numeric socket addresses, compatible scopes and a DNS server name.");
        RETURN_THROWS();
    }
    for (i = 0; i < ZSTR_LEN(server_name); i++) {
        unsigned char ch = (unsigned char)ZSTR_VAL(server_name)[i];
        if (!((ch >= 'a' && ch <= 'z') || (ch >= 'A' && ch <= 'Z')
            || (ch >= '0' && ch <= '9') || ch == '-' || ch == '.')) {
            zend_value_error("Invalid QUIC TLS DNS server name.");
            RETURN_THROWS();
        }
    }
    if (atomic_load(&h3_random_failed)
        || h3_create_connection(endpoint, NULL, &remote, remote_len, &local, local_len,
                                NULL, 0, server_name, &connection) != 0) {
        zend_throw_exception(spl_ce_RuntimeException, "Unable to initialize QUIC client connection.", 0);
        RETURN_THROWS();
    }
    h3_emit_packets(connection);
    if (connection->closing || atomic_load(&h3_random_failed) || !connection->initial_keys_installed) {
        h3_close_connection(endpoint, connection, "client_initial_error");
        zend_throw_exception(spl_ce_RuntimeException, "Unable to emit QUIC client Initial.", 0);
        RETURN_THROWS();
    }
    RETURN_LONG((zend_long)connection->id);
}

PHP_METHOD(Http3Endpoint, receive)
{
    zend_string *datagram, *remote_text, *local_text;
    h3_endpoint *endpoint = Z_H3_ENDPOINT_P(ZEND_THIS);
    struct sockaddr_storage remote, local;
    socklen_t remote_len, local_len;
    h3_connection *connection;
    ngtcp2_pkt_hd hd;
    ngtcp2_version_cid version_cid;
    ngtcp2_pkt_info pi;
    ngtcp2_path path;
    ngtcp2_cid original_dcid;
    int rv;
    zend_bool created = 0;
    zend_bool retried = 0;
    ZEND_PARSE_PARAMETERS_START(3, 3)
        Z_PARAM_STR(datagram)
        Z_PARAM_STR(remote_text)
        Z_PARAM_STR(local_text)
    ZEND_PARSE_PARAMETERS_END();
    if (!endpoint->initialized) {
        zend_throw_exception(spl_ce_LogicException, "HTTP/3 endpoint is not initialized.", 0);
        RETURN_THROWS();
    }
    if (atomic_load(&h3_random_failed)) {
        zend_throw_exception(spl_ce_RuntimeException, "The HTTP/3 cryptographic random source failed.", 0);
        RETURN_THROWS();
    }
    if (ZSTR_LEN(datagram) == 0 || ZSTR_LEN(datagram) > H3_MAX_DATAGRAM_BYTES
        || h3_parse_address(ZSTR_VAL(remote_text), ZSTR_LEN(remote_text), &remote, &remote_len) != 0
        || h3_parse_address(ZSTR_VAL(local_text), ZSTR_LEN(local_text), &local, &local_len) != 0
        || remote.ss_family != local.ss_family) {
        zend_value_error("HTTP/3 datagram or endpoint address is invalid.");
        RETURN_THROWS();
    }
    if (!quic_scopes_compatible(&local, &remote)) {
        zend_value_error("QUIC path scope IDs differ.");
        RETURN_THROWS();
    }
    /* Scoped raw client работает только с фиксированным link-local путём.
     * Legacy HTTP/3 и клиенты без явного opt-in остаются unscoped. */
    if ((quic_scope_id(&local) || quic_scope_id(&remote))
        && (!endpoint->raw_mode || (endpoint->local_is_server
            ? !endpoint->local_address_metadata
            : (!endpoint->client_ipv6_scope || !quic_scope_id(&local) || !quic_scope_id(&remote))))) {
        zend_value_error("Scoped IPv6 paths require raw QUIC scoped mode.");
        RETURN_THROWS();
    }
    if (endpoint->local_address_metadata) {
        /* На wildcard listener передаётся конкретный destination, не bind IP. */
        if ((local.ss_family == AF_INET && (((struct sockaddr_in *)&local)->sin_addr.s_addr == INADDR_ANY
                || ((struct sockaddr_in *)&local)->sin_addr.s_addr == INADDR_BROADCAST
                || IN_MULTICAST(ntohl(((struct sockaddr_in *)&local)->sin_addr.s_addr))))
            || (local.ss_family == AF_INET6 && (IN6_IS_ADDR_UNSPECIFIED(&((struct sockaddr_in6 *)&local)->sin6_addr)
                || IN6_IS_ADDR_V4MAPPED(&((struct sockaddr_in6 *)&local)->sin6_addr)
                || IN6_IS_ADDR_MULTICAST(&((struct sockaddr_in6 *)&local)->sin6_addr)))) {
            zend_value_error("QUIC local path must be a concrete unicast address.");
            RETURN_THROWS();
        }
    }
    rv = ngtcp2_pkt_decode_version_cid(&version_cid,
        (const uint8_t *)ZSTR_VAL(datagram), ZSTR_LEN(datagram), H3_QUIC_MAX_CID);
    if (rv != 0 || version_cid.dcidlen == 0) RETURN_NULL();
    if (endpoint->worker_routing) {
        int owner = quic_worker_cid_owner(endpoint->worker_route_key, version_cid.dcid, version_cid.dcidlen);
        if (owner >= 0 && (size_t)owner != endpoint->worker_id) RETURN_NULL();
    }
    connection = h3_find_connection(endpoint, &remote, remote_len, &local,
                                     version_cid.dcid, version_cid.dcidlen,
                                     (((uint8_t)ZSTR_VAL(datagram)[0]) & 0x80) == 0);
    if (connection == NULL) {
        /* Во время остановки обрабатываем пакеты только известных соединений. */
        if (endpoint->draining || !endpoint->local_is_server) RETURN_NULL();
        rv = ngtcp2_accept(&hd, (const uint8_t *)ZSTR_VAL(datagram), ZSTR_LEN(datagram));
        if (rv != 0 || hd.type != NGTCP2_PKT_INITIAL
            || ZSTR_LEN(datagram) < H3_MIN_INITIAL_DATAGRAM_BYTES) RETURN_NULL();
        original_dcid = hd.dcid;
        if (hd.tokenlen != 0) {
            uint8_t retry_key[32];
            if (quic_retry_key(endpoint, &remote, &local, retry_key) != 0
                || ngtcp2_crypto_verify_retry_token(&original_dcid, hd.token, hd.tokenlen,
                    retry_key, sizeof(retry_key), hd.version,
                    (const ngtcp2_sockaddr *)&remote, remote_len, &hd.dcid,
                    H3_RETRY_TOKEN_TTL_NS, h3_now_ns()) != 0) RETURN_NULL();
            retried = 1;
        }
        if (h3_create_connection(endpoint, &hd, &remote, remote_len, &local, local_len,
                                 &original_dcid, retried, NULL, &connection) != 0)
            RETURN_NULL();
        created = 1;
    } else if (connection->local_len != local_len
               || memcmp(&connection->local, &local, local_len) != 0) {
        /* Клиентский runtime владеет обоими сокетами. Не принимаем трафик
         * с неизвестного local tuple даже при совпадающем CID. */
        if (!(endpoint->client_migration && connection->connected
            && connection->pending_local_len == local_len
            && memcmp(&connection->pending_local, &local, local_len) == 0
            && (((uint8_t)ZSTR_VAL(datagram)[0]) & 0x80) == 0)) {
            if (!(endpoint->allow_rebinding || endpoint->client_migration
                || endpoint->local_address_metadata || endpoint->client_ipv6_scope))
                h3_close_connection(endpoint, connection, "local_path_changed");
            RETURN_NULL();
        }
    }
    memset(&path, 0, sizeof(path));
    path.local.addr = (struct sockaddr *)&local;
    path.local.addrlen = local_len;
    path.remote.addr = (struct sockaddr *)&remote;
    path.remote.addrlen = remote_len;
    memset(&pi, 0, sizeof(pi));
    rv = ngtcp2_conn_read_pkt(connection->quic, &path, &pi,
                              (const uint8_t *)ZSTR_VAL(datagram), ZSTR_LEN(datagram), h3_now_ns());
    if (rv == NGTCP2_ERR_RETRY && endpoint->local_is_server) {
        if (ngtcp2_accept(&hd, (const uint8_t *)ZSTR_VAL(datagram), ZSTR_LEN(datagram)) == 0
            && hd.type == NGTCP2_PKT_INITIAL && hd.tokenlen == 0) {
            h3_emit_retry(endpoint, &hd, &remote, remote_len, &local, ZSTR_LEN(datagram));
        }
        h3_discard_connection(endpoint, connection);
        RETURN_NULL();
    }
    if (rv == NGTCP2_ERR_DROP_CONN || (rv == NGTCP2_ERR_DISCARD_PKT && created)) {
        if (!endpoint->local_is_server) h3_event_enqueue(endpoint, "closed", connection, "peer_drop");
        h3_discard_connection(endpoint, connection);
        RETURN_NULL();
    }
    if (created && rv != 0) {
        h3_discard_connection(endpoint, connection);
        RETURN_NULL();
    }
    if (rv == NGTCP2_ERR_DRAINING) {
        /* Peer уже закрыл QUIC. Не посылаем встречный CONNECTION_CLOSE. */
        h3_event_enqueue(endpoint, "closed", connection, "peer_close");
        h3_discard_connection(endpoint, connection);
        RETURN_NULL();
    }
    if (rv != 0 && rv != NGTCP2_ERR_DISCARD_PKT
        && (!endpoint->local_is_server || ngtcp2_err_is_fatal(rv))) {
        connection->closing = 1;
    }
    h3_emit_packets(connection);
    if (atomic_load(&h3_random_failed)) {
        h3_close_connection(endpoint, connection, "cryptographic_random_failure");
        zend_throw_exception(spl_ce_RuntimeException, "The HTTP/3 cryptographic random source failed.", 0);
        RETURN_THROWS();
    }
    if (connection->closing) {
        h3_close_connection(endpoint, connection, "protocol_or_output_error");
    }
    RETURN_NULL();
}

/* Возвращаем кредит только за байты, уже доставленные в приложение.
 * Для закрытого/отменённого потока остаётся лишь кредит соединения. */
static void quic_return_receive_credit(h3_connection *connection, int64_t stream_id, size_t bytes)
{
    h3_stream *stream = h3_stream_find(connection, stream_id);
    connection->raw_pending_bytes -= bytes;
    ngtcp2_conn_extend_max_offset(connection->quic, bytes);
    if (stream != NULL && !stream->raw_read_cancelled && !stream->request_cancelled
        && ngtcp2_conn_extend_max_stream_offset(connection->quic, stream_id, bytes) != 0)
        connection->closing = 1;
    connection->raw_credit_changed = 1;
}

static void quic_record_delivered_credit(h3_connection *connection, int64_t stream_id, size_t bytes)
{
    quic_receive_credit *credit = connection->raw_receive_credits;
    while (credit != NULL && credit->stream_id != stream_id) credit = credit->next;
    if (credit == NULL) {
        credit = ecalloc(1, sizeof(*credit));
        credit->stream_id = stream_id;
        credit->next = connection->raw_receive_credits;
        connection->raw_receive_credits = credit;
    }
    credit->bytes += bytes;
    connection->raw_delivered_bytes += bytes;
    /* Payload по-прежнему учитывается в общем бюджете до consumeStream(). */
    connection->endpoint->total_buffered_bytes += bytes;
}

PHP_METHOD(Http3Endpoint, pollEvents)
{
    h3_endpoint *endpoint = Z_H3_ENDPOINT_P(ZEND_THIS);
    h3_event *event;
    ZEND_PARSE_PARAMETERS_NONE();
    array_init(return_value);
    while ((event = endpoint->event_head) != NULL) {
        endpoint->event_head = event->next;
        if (endpoint->event_head == NULL) endpoint->event_tail = NULL;
        if (event->buffered_bytes <= endpoint->total_buffered_bytes)
            endpoint->total_buffered_bytes -= event->buffered_bytes;
        if (event->raw_datagram) endpoint->datagram_event_bytes -= event->buffered_bytes;
        if (event->credit_connection_id != 0 && event->credit_bytes != 0) {
            h3_connection *connection = h3_find_id(endpoint, event->credit_connection_id);
            if (connection != NULL) {
                zval *type = zend_hash_str_find(Z_ARRVAL(event->value), "type", sizeof("type") - 1);
                if ((type != NULL && Z_TYPE_P(type) == IS_STRING
                    && zend_string_equals_literal(Z_STR_P(type), "request_data"))
                    || endpoint->manual_receive_credit)
                    quic_record_delivered_credit(connection, event->credit_stream_id, event->credit_bytes);
                else
                    quic_return_receive_credit(connection, event->credit_stream_id, event->credit_bytes);
            }
        }
        add_next_index_zval(return_value, &event->value);
        efree(event);
    }
    if (endpoint->streaming_receive || !endpoint->local_is_server) {
        h3_connection *connection = endpoint->connections;
        while (connection != NULL) {
            h3_connection *next = connection->next;
            if (connection->raw_credit_changed) {
                connection->raw_credit_changed = 0;
                if (!connection->closing) h3_emit_packets(connection);
                if (connection->closing)
                    h3_close_connection(endpoint, connection, "stream_credit_error");
            }
            connection = next;
        }
    }
}

/* PHP confirms request DATA only after its stream reader consumes or drops it. */
PHP_METHOD(Http3Endpoint, consumeRequestBody)
{
    zend_long connection_id, stream_id, bytes;
    h3_endpoint *endpoint = Z_H3_ENDPOINT_P(ZEND_THIS);
    h3_connection *connection;
    h3_stream *stream;
    quic_receive_credit **link, *credit;
    ZEND_PARSE_PARAMETERS_START(3, 3)
        Z_PARAM_LONG(connection_id)
        Z_PARAM_LONG(stream_id)
        Z_PARAM_LONG(bytes)
    ZEND_PARSE_PARAMETERS_END();
    if (!endpoint->local_is_server || !endpoint->streaming_requests
        || connection_id <= 0 || stream_id < 0 || (stream_id & 3) != 0 || bytes < 0) {
        zend_value_error("Invalid HTTP/3 request body credit.");
        RETURN_THROWS();
    }
    connection = h3_find_id(endpoint, (uint64_t)connection_id);
    if (connection == NULL || connection->closing) {
        zend_throw_exception(spl_ce_LogicException, "HTTP/3 connection is unavailable.", 0);
        RETURN_THROWS();
    }
    stream = h3_stream_find(connection, stream_id);
    if (bytes == 0) RETURN_NULL();
    link = &connection->raw_receive_credits;
    while (*link != NULL && (*link)->stream_id != stream_id) link = &(*link)->next;
    credit = *link;
    if (credit == NULL || (uint64_t)bytes > credit->bytes) {
        zend_value_error("Cannot consume more HTTP/3 request bytes than delivered.");
        RETURN_THROWS();
    }
    credit->bytes -= (size_t)bytes;
    connection->raw_delivered_bytes -= (size_t)bytes;
    endpoint->total_buffered_bytes -= (size_t)bytes;
    if (stream != NULL) {
        stream->request_unconsumed = (size_t)bytes > stream->request_unconsumed
            ? 0 : stream->request_unconsumed - (size_t)bytes;
    }
    if (credit->bytes == 0) {
        *link = credit->next;
        efree(credit);
    }
    quic_return_receive_credit(connection, stream_id, (size_t)bytes);
    connection->raw_credit_changed = 0;
    if (!connection->closing) h3_emit_packets(connection);
    if (connection->closing) {
        h3_close_connection(endpoint, connection, "stream_credit_error");
        zend_throw_exception(spl_ce_RuntimeException, "HTTP/3 request credit error closed the connection.", 0);
        RETURN_THROWS();
    }
    RETURN_NULL();
}

PHP_METHOD(Http3Endpoint, drainOutput)
{
    h3_endpoint *endpoint = Z_H3_ENDPOINT_P(ZEND_THIS);
    h3_output *output;
    ZEND_PARSE_PARAMETERS_NONE();
    if (atomic_load(&h3_random_failed)) {
        zend_throw_exception(spl_ce_RuntimeException, "The HTTP/3 cryptographic random source failed.", 0);
        RETURN_THROWS();
    }
    array_init(return_value);
    while ((output = endpoint->output_head) != NULL) {
        h3_connection *connection;
        zval item;
        endpoint->output_head = output->next;
        if (endpoint->output_head == NULL) endpoint->output_tail = NULL;
        endpoint->output_bytes -= output->datagram_len;
        connection = h3_find_id(endpoint, output->connection_id);
        if (connection != NULL && connection->output_bytes >= output->datagram_len)
            connection->output_bytes -= output->datagram_len;
        array_init(&item);
        add_assoc_stringl(&item, "address", output->address, output->address_len);
        if (output->local_address_len)
            add_assoc_stringl(&item, "local_address", output->local_address, output->local_address_len);
        add_assoc_stringl(&item, "datagram", (char *)output->datagram, output->datagram_len);
        add_next_index_zval(return_value, &item);
        efree(output->address);
        efree(output->datagram);
        efree(output);
    }
}

/* GOAWAY fixes the boundary for new requests; accepted streams remain usable. */
PHP_METHOD(Http3Endpoint, beginDrain)
{
    h3_endpoint *endpoint = Z_H3_ENDPOINT_P(ZEND_THIS);
    h3_connection *connection, *next;
    ZEND_PARSE_PARAMETERS_NONE();
    if (endpoint->draining) RETURN_NULL();
    endpoint->draining = 1;
    for (connection = endpoint->connections; connection != NULL; connection = next) {
        next = connection->next;
        if (!connection->connected || (!endpoint->raw_mode && connection->http == NULL)) {
            h3_close_connection(endpoint, connection, "graceful_handshake_cancel");
            continue;
        }
        if (!endpoint->raw_mode && nghttp3_conn_submit_shutdown_notice(connection->http) != 0) {
            h3_close_connection(endpoint, connection, "goaway_error");
            continue;
        }
        if (!endpoint->raw_mode) {
            ngtcp2_conn_info info;
            uint64_t delay, now;
            memset(&info, 0, sizeof(info));
            ngtcp2_conn_get_conn_info(connection->quic, &info);
            delay = info.smoothed_rtt;
            if (delay == 0) delay = ngtcp2_conn_get_pto(connection->quic);
            if (delay == 0) delay = NGTCP2_SECONDS;
            delay = delay > UINT64_MAX / 2 ? UINT64_MAX : delay * 2;
            connection->shutdown_notice_sent = 1;
            now = h3_now_ns();
            connection->shutdown_deadline_ns = now > UINT64_MAX - delay ? UINT64_MAX : now + delay;
        }
        h3_emit_packets(connection);
        if (connection->closing)
            h3_close_connection(endpoint, connection, "goaway_output_error");
    }
}

PHP_METHOD(Http3Endpoint, hasPendingDrain)
{
    h3_endpoint *endpoint = Z_H3_ENDPOINT_P(ZEND_THIS);
    ZEND_PARSE_PARAMETERS_NONE();
    RETURN_BOOL(endpoint->draining && (endpoint->connections != NULL || endpoint->output_head != NULL));
}

PHP_METHOD(Http3Endpoint, nextTimeout)
{
    h3_endpoint *endpoint = Z_H3_ENDPOINT_P(ZEND_THIS);
    h3_connection *connection;
    ngtcp2_tstamp nearest = UINT64_MAX;
    uint64_t now = h3_now_ns();
    ZEND_PARSE_PARAMETERS_NONE();
    for (connection = endpoint->connections; connection != NULL; connection = connection->next) {
        ngtcp2_tstamp expiry = ngtcp2_conn_get_expiry(connection->quic);
        if (connection->shutdown_notice_sent && !connection->shutdown_started
            && connection->shutdown_deadline_ns < expiry)
            expiry = connection->shutdown_deadline_ns;
        if (expiry < nearest) nearest = expiry;
    }
    if (nearest == UINT64_MAX) RETURN_NULL();
    if (nearest <= now) RETURN_DOUBLE(0.0);
    RETURN_DOUBLE((double)(nearest - now) / (double)NGTCP2_SECONDS);
}

PHP_METHOD(Http3Endpoint, handleTimeout)
{
    h3_endpoint *endpoint = Z_H3_ENDPOINT_P(ZEND_THIS);
    h3_connection **link = &endpoint->connections;
    ngtcp2_tstamp now = h3_now_ns();
    ZEND_PARSE_PARAMETERS_NONE();
    while (*link != NULL) {
        h3_connection *connection = *link;
        if (connection->shutdown_notice_sent && !connection->shutdown_started
            && connection->shutdown_deadline_ns <= now) {
            if (nghttp3_conn_shutdown(connection->http) != 0) connection->closing = 1;
            else connection->shutdown_started = 1;
        }
        if (ngtcp2_conn_get_expiry(connection->quic) <= now
            && ngtcp2_conn_handle_expiry(connection->quic, now) != 0) connection->closing = 1;
        if (connection->closing) {
            h3_event_enqueue(endpoint, "closed", connection, "timeout_or_output_limit");
            *link = connection->next;
            endpoint->connection_count--;
            if (!connection->connected && endpoint->half_open_count > 0) endpoint->half_open_count--;
            h3_connection_destroy(connection);
        } else {
            h3_emit_packets(connection);
            link = &connection->next;
        }
    }
}

/* Диагностика количества маршрутов, без раскрытия CID или адресов. */
PHP_METHOD(Http3Endpoint, getRoutingStats)
{
    h3_endpoint *endpoint = Z_H3_ENDPOINT_P(ZEND_THIS);
    ZEND_PARSE_PARAMETERS_NONE();
    array_init(return_value);
    add_assoc_long(return_value, "connections", (zend_long)zend_hash_num_elements(&endpoint->id_routes));
    add_assoc_long(return_value, "active_cids", (zend_long)zend_hash_num_elements(&endpoint->cid_routes));
    add_assoc_long(return_value, "initial_aliases", (zend_long)zend_hash_num_elements(&endpoint->initial_routes));
}

PHP_METHOD(Http3Endpoint, closeConnection)
{
    zend_long connection_id;
    h3_endpoint *endpoint = Z_H3_ENDPOINT_P(ZEND_THIS);
    h3_connection *connection;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_LONG(connection_id)
    ZEND_PARSE_PARAMETERS_END();
    connection = h3_find_id(endpoint, (uint64_t)connection_id);
    if (connection != NULL) {
        h3_close_connection(endpoint, connection, "local_close");
        RETURN_NULL();
    }
    zend_value_error("Unknown HTTP/3 connection id.");
    RETURN_THROWS();
}


/* Authority привязана к проверенному TLS DNS-имени. Порт origin может
 * отличаться от физического UDP endpoint (например, Alt-Svc). */
static zend_bool h3_client_authority_matches(h3_connection *connection, zend_string *authority)
{
    const char *colon = memchr(ZSTR_VAL(authority), ':', ZSTR_LEN(authority));
    size_t len = colon == NULL ? ZSTR_LEN(authority) : (size_t)(colon - ZSTR_VAL(authority));
    return h3_valid_authority(authority) && connection->server_name != NULL
        && zend_binary_strcasecmp(ZSTR_VAL(authority), len, ZSTR_VAL(connection->server_name),
                                  ZSTR_LEN(connection->server_name)) == 0;
}

static void h3_client_nv(nghttp3_nv *nv, const char *name, size_t namelen,
                         const char *value, size_t valuelen, uint8_t flags)
{
    nv->name = (uint8_t *)name;
    nv->namelen = namelen;
    nv->value = (uint8_t *)value;
    nv->valuelen = valuelen;
    nv->flags = flags;
}

PHP_METHOD(Http3Endpoint, submitRequest)
{
    h3_endpoint *endpoint = Z_H3_ENDPOINT_P(ZEND_THIS);
    zend_long connection_id;
    zend_string *method, *authority, *path, *body, *key;
    HashTable *headers;
    zval *value, *field;
    h3_connection *connection;
    h3_stream *stream;
    nghttp3_nv *nva;
    nghttp3_data_reader reader;
    nghttp3_data_reader *reader_ptr = NULL;
    size_t count = 4, bytes, retained, index = 4, name_offset = 0;
    uint8_t *names;
    uint64_t content_length = 0;
    zend_bool cl_seen = 0, streaming = 0, stream_response = 0;
    int64_t stream_id;
    int rv;

    ZEND_PARSE_PARAMETERS_START(6, 8)
        Z_PARAM_LONG(connection_id)
        Z_PARAM_STR(method)
        Z_PARAM_STR(authority)
        Z_PARAM_STR(path)
        Z_PARAM_ARRAY_HT(headers)
        Z_PARAM_STR(body)
        Z_PARAM_OPTIONAL
        Z_PARAM_BOOL(streaming)
        Z_PARAM_BOOL(stream_response)
    ZEND_PARSE_PARAMETERS_END();
    connection = h3_find_id(endpoint, (uint64_t)connection_id);
    if (endpoint->local_is_server || !connection || !connection->connected
        || !connection->http || connection->closing || endpoint->draining) {
        zend_throw_exception(spl_ce_LogicException, "HTTP/3 client connection is unavailable.", 0);
        RETURN_THROWS();
    }
    if (connection->peer_goaway) {
        zend_throw_exception(spl_ce_LogicException, "HTTP/3 peer is draining (GOAWAY).", 0);
        RETURN_THROWS();
    }
    if (connection->streams_seen >= endpoint->max_streams) {
        zend_throw_exception(spl_ce_LogicException, "HTTP/3 client lifetime request limit exhausted.", 0);
        RETURN_THROWS();
    }
    if (ZSTR_LEN(method) > 256 || !h3_valid_method(method)
        || zend_string_equals_literal(method, "CONNECT")
        || ZSTR_LEN(authority) > endpoint->max_header_bytes
        || ZSTR_LEN(path) > endpoint->max_header_bytes || ZSTR_LEN(path) == 0
        || !h3_client_authority_matches(connection, authority)
        || (ZSTR_VAL(path)[0] != '/' && !(zend_string_equals_literal(path, "*")
            && zend_string_equals_literal(method, "OPTIONS"))) || !h3_valid_path(path)) {
        zend_value_error("HTTP/3 method, verified authority or request target is invalid.");
        RETURN_THROWS();
    }
    bytes = 7 + ZSTR_LEN(method) + 7 + 5 + 10 + ZSTR_LEN(authority) + 5 + ZSTR_LEN(path);
    if (count > endpoint->max_header_count || bytes > endpoint->max_header_bytes
        || ZSTR_LEN(body) > endpoint->max_body_bytes
        || (streaming && ZSTR_LEN(body) != 0)) {
        zend_value_error("HTTP/3 request exceeds configured limits or streaming initial body is not empty.");
        RETURN_THROWS();
    }
    /* Валидация до открытия stream: ошибочный ввод не расходует peer credit. */
    ZEND_HASH_FOREACH_STR_KEY_VAL(headers, key, value) {
        if (!key || ZSTR_LEN(key) > 256 || !h3_header_name_valid(key)
            || zend_string_equals_literal_ci(key, "connection")
            || zend_string_equals_literal_ci(key, "proxy-connection")
            || zend_string_equals_literal_ci(key, "keep-alive")
            || zend_string_equals_literal_ci(key, "transfer-encoding")
            || zend_string_equals_literal_ci(key, "upgrade")
            || zend_string_equals_literal_ci(key, "host")
            || (Z_TYPE_P(value) != IS_STRING && Z_TYPE_P(value) != IS_ARRAY)
            || (Z_TYPE_P(value) == IS_ARRAY && !zend_array_is_list(Z_ARRVAL_P(value)))) {
            zend_value_error("Invalid HTTP/3 request field name or value type.");
            RETURN_THROWS();
        }
        /* Одинаковая проверка строк и элементов списка. */
        size_t fields = Z_TYPE_P(value) == IS_STRING ? 1 : zend_hash_num_elements(Z_ARRVAL_P(value));
        for (size_t i = 0; i < fields; ++i) {
            field = Z_TYPE_P(value) == IS_STRING ? value : zend_hash_index_find(Z_ARRVAL_P(value), i);
            if (!field || Z_TYPE_P(field) != IS_STRING || !h3_header_value_valid(Z_STR_P(field))
                || count >= endpoint->max_header_count || ZSTR_LEN(key) > endpoint->max_header_bytes - bytes
                || Z_STRLEN_P(field) > endpoint->max_header_bytes - bytes - ZSTR_LEN(key)) {
                zend_value_error("Invalid HTTP/3 request field or header limit exceeded.");
                RETURN_THROWS();
            }
            if (zend_string_equals_literal_ci(key, "content-length")) {
                if (cl_seen || h3_parse_u64(Z_STRVAL_P(field), Z_STRLEN_P(field), &content_length) != 0
                    || content_length > UINT64_C(0x3fffffffffffffff)
                    || (!streaming && content_length != ZSTR_LEN(body))) {
                    zend_value_error("HTTP/3 request Content-Length is invalid, duplicated or mismatched.");
                    RETURN_THROWS();
                }
                cl_seen = 1;
            }
            if (zend_string_equals_literal_ci(key, "te")
                && zend_binary_strcasecmp(Z_STRVAL_P(field), Z_STRLEN_P(field), "trailers", 8) != 0) {
                zend_value_error("HTTP/3 request TE may only contain trailers.");
                RETURN_THROWS();
            }
            bytes += ZSTR_LEN(key) + Z_STRLEN_P(field);
            ++count;
        }
    } ZEND_HASH_FOREACH_END();
    /* Бюджет удерживается до закрытия потока, включая копии полей в nghttp3
     * и резерв на terminal event. Не освобождаем body при получении FIN. */
    retained = bytes + count * 64 + ZSTR_LEN(body) + 256;
    if (retained > h3_available_buffer(connection)
        || retained > H3_MAX_TOTAL_BUFFER_BYTES - endpoint->total_buffered_bytes) {
        zend_value_error("HTTP/3 request exceeds the available buffer budget.");
        RETURN_THROWS();
    }
    rv = ngtcp2_conn_open_bidi_stream(connection->quic, &stream_id, NULL);
    if (rv == NGTCP2_ERR_STREAM_ID_BLOCKED) RETURN_NULL();
    if (rv != 0) {
        zend_throw_exception_ex(spl_ce_RuntimeException, 0, "Unable to open HTTP/3 request stream: %s.", ngtcp2_strerror(rv));
        RETURN_THROWS();
    }
    stream = ecalloc(1, sizeof(*stream));
    stream->id = stream_id;
    stream->method = zend_string_copy(method);
    array_init(&stream->headers);
    array_init(&stream->trailers);
    stream->next = connection->streams;
    connection->streams = stream;
    ++connection->streams_seen;
    stream->request_retained_bytes = stream->buffered_bytes = retained;
    stream->download_streaming = stream_response;
    stream->upload_streaming = streaming;
    stream->upload_length_seen = cl_seen;
    stream->upload_length = content_length;
    connection->buffered_bytes += retained;
    endpoint->total_buffered_bytes += retained;
    nva = ecalloc(count, sizeof(*nva));
    names = emalloc(bytes);
    h3_client_nv(&nva[0], ":method", 7, ZSTR_VAL(method), ZSTR_LEN(method), NGHTTP3_NV_FLAG_NONE);
    h3_client_nv(&nva[1], ":scheme", 7, "https", 5, NGHTTP3_NV_FLAG_NONE);
    h3_client_nv(&nva[2], ":authority", 10, ZSTR_VAL(authority), ZSTR_LEN(authority), NGHTTP3_NV_FLAG_NONE);
    h3_client_nv(&nva[3], ":path", 5, ZSTR_VAL(path), ZSTR_LEN(path), NGHTTP3_NV_FLAG_NONE);
    ZEND_HASH_FOREACH_STR_KEY_VAL(headers, key, value) {
        size_t fields = Z_TYPE_P(value) == IS_STRING ? 1 : zend_hash_num_elements(Z_ARRVAL_P(value));
        if (fields == 0) continue;
        char *lower = (char *)names + name_offset;
        size_t len = ZSTR_LEN(key);
        name_offset += len;
        for (size_t i = 0; i < len; ++i) {
            unsigned char ch = (unsigned char)ZSTR_VAL(key)[i];
            lower[i] = ch >= 'A' && ch <= 'Z' ? (char)(ch + ('a' - 'A')) : (char)ch;
        }
        uint8_t flags = zend_string_equals_literal_ci(key, "authorization")
            || zend_string_equals_literal_ci(key, "proxy-authorization")
            || zend_string_equals_literal_ci(key, "cookie") ? NGHTTP3_NV_FLAG_NEVER_INDEX : NGHTTP3_NV_FLAG_NONE;
        for (size_t i = 0; i < fields; ++i) {
            field = Z_TYPE_P(value) == IS_STRING ? value : zend_hash_index_find(Z_ARRVAL_P(value), i);
            h3_client_nv(&nva[index++], lower, len, Z_STRVAL_P(field), Z_STRLEN_P(field), flags);
        }
    } ZEND_HASH_FOREACH_END();
    if (ZSTR_LEN(body) > 0) {
        stream->response_len = ZSTR_LEN(body);
        stream->response_body = emalloc(stream->response_len);
        memcpy(stream->response_body, ZSTR_VAL(body), stream->response_len);
    }
    if (streaming || ZSTR_LEN(body) > 0) {
        reader.read_data = h3_read_response_body;
        reader_ptr = &reader;
    }
    rv = nghttp3_conn_submit_request(connection->http, stream_id, nva, count, reader_ptr, stream);
    efree(names);
    efree(nva);
    if (rv != 0) {
        /* После открытия QUIC stream ошибку submit нельзя безопасно откатить
         * в общий пул ID. Закрываем соединение, исключая висячие буферы. */
        h3_close_connection(endpoint, connection, "request_submit_error");
        zend_throw_exception_ex(spl_ce_RuntimeException, 0, "Unable to submit HTTP/3 request: %s.", nghttp3_strerror(rv));
        RETURN_THROWS();
    }
    h3_emit_packets(connection);
    if (connection->closing) {
        h3_close_connection(endpoint, connection, "output_limit");
        zend_throw_exception(spl_ce_RuntimeException, "HTTP/3 output limit closed the connection.", 0);
        RETURN_THROWS();
    }
    RETURN_LONG((zend_long)stream_id);
}

/* Один незавершённый DATA блок на поток. Ограничения буфера распространяются
 * на фактически удерживаемые байты, а не на суммарный размер upload. */
static h3_stream *h3_get_upload(h3_endpoint *endpoint, zend_long connection_id,
                                zend_long stream_id, h3_connection **result)
{
    h3_connection *connection = connection_id > 0 ? h3_find_id(endpoint, (uint64_t)connection_id) : NULL;
    h3_stream *stream = connection != NULL ? h3_stream_find(connection, (int64_t)stream_id) : NULL;
    if (endpoint->local_is_server || connection == NULL || connection->closing
        || connection->http == NULL || stream == NULL || !stream->upload_streaming
        || stream->request_cancelled) {
        zend_throw_exception(spl_ce_LogicException, "HTTP/3 streaming request is unavailable.", 0);
        return NULL;
    }
    *result = connection;
    return stream;
}

static zend_bool h3_resume_upload(h3_connection *connection, int64_t stream_id)
{
    h3_endpoint *endpoint = connection->endpoint;
    if (nghttp3_conn_resume_stream(connection->http, stream_id) != 0) {
        h3_close_connection(endpoint, connection, "upload_resume_error");
        zend_throw_exception(spl_ce_RuntimeException, "Unable to resume HTTP/3 request body.", 0);
        return 0;
    }
    h3_emit_packets(connection);
    if (connection->closing) {
        h3_close_connection(endpoint, connection, "output_limit");
        zend_throw_exception(spl_ce_RuntimeException, "HTTP/3 request body output failed.", 0);
        return 0;
    }
    return 1;
}

PHP_METHOD(Http3Endpoint, writeRequestBody)
{
    h3_endpoint *endpoint = Z_H3_ENDPOINT_P(ZEND_THIS);
    zend_long connection_id, stream_id;
    zend_string *data;
    h3_connection *connection;
    h3_stream *stream;
    size_t len, available;
    ZEND_PARSE_PARAMETERS_START(3, 3)
        Z_PARAM_LONG(connection_id)
        Z_PARAM_LONG(stream_id)
        Z_PARAM_STR(data)
    ZEND_PARSE_PARAMETERS_END();
    stream = h3_get_upload(endpoint, connection_id, stream_id, &connection);
    if (stream == NULL) RETURN_THROWS();
    if (stream->upload_finished || stream->complete) {
        zend_throw_exception(spl_ce_LogicException, "HTTP/3 request body is already finished or answered.", 0);
        RETURN_THROWS();
    }
    if (ZSTR_LEN(data) > UINT64_C(0x3fffffffffffffff) - stream->upload_accepted
        || (stream->upload_length_seen && ZSTR_LEN(data) > stream->upload_length - stream->upload_accepted)) {
        zend_value_error("HTTP/3 request body exceeds declared or protocol length.");
        RETURN_THROWS();
    }
    if (stream->response_body != NULL) RETURN_LONG(0);
    available = h3_available_buffer(connection);
    if (available > H3_MAX_TOTAL_BUFFER_BYTES - endpoint->total_buffered_bytes)
        available = H3_MAX_TOTAL_BUFFER_BYTES - endpoint->total_buffered_bytes;
    if (available > endpoint->max_body_bytes) available = endpoint->max_body_bytes;
    if (available > 65536) available = 65536;
    len = ZSTR_LEN(data) < available ? ZSTR_LEN(data) : available;
    if (len == 0) RETURN_LONG(0);
    stream->response_body = emalloc(len);
    memcpy(stream->response_body, ZSTR_VAL(data), len);
    stream->response_len = len;
    stream->upload_accepted += len;
    stream->request_retained_bytes += len;
    stream->buffered_bytes += len;
    connection->buffered_bytes += len;
    endpoint->total_buffered_bytes += len;
    if (!h3_resume_upload(connection, stream_id)) RETURN_THROWS();
    RETURN_LONG((zend_long)len);
}

PHP_METHOD(Http3Endpoint, finishRequestBody)
{
    h3_endpoint *endpoint = Z_H3_ENDPOINT_P(ZEND_THIS);
    zend_long connection_id, stream_id;
    h3_connection *connection;
    h3_stream *stream;
    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_LONG(connection_id)
        Z_PARAM_LONG(stream_id)
    ZEND_PARSE_PARAMETERS_END();
    stream = h3_get_upload(endpoint, connection_id, stream_id, &connection);
    if (stream == NULL) RETURN_THROWS();
    if (stream->upload_finished) RETURN_NULL();
    if (stream->upload_length_seen && stream->upload_length != stream->upload_accepted) {
        zend_value_error("HTTP/3 request body does not match Content-Length.");
        RETURN_THROWS();
    }
    stream->upload_finished = 1;
    if (!h3_resume_upload(connection, stream_id)) RETURN_THROWS();
    RETURN_NULL();
}

/* Отменяем только request stream. Не уничтожаем nghttp3/QUIC stream
 * вручную: буферы могут ещё использоваться до ACK/stream_close.
 * true передаёт ответственность за terminal notification вызывающей стороне. */
PHP_METHOD(Http3Endpoint, cancelRequest)
{
    zend_long connection_id, stream_id;
    h3_endpoint *endpoint = Z_H3_ENDPOINT_P(ZEND_THIS);
    h3_connection *connection;
    h3_stream *stream;
    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_LONG(connection_id)
        Z_PARAM_LONG(stream_id)
    ZEND_PARSE_PARAMETERS_END();
    if (endpoint->local_is_server || connection_id <= 0 || stream_id < 0
        || (stream_id & 3) != 0 || (uint64_t)stream_id > UINT64_C(0x3fffffffffffffff)) {
        zend_value_error("Invalid HTTP/3 client request stream.");
        RETURN_THROWS();
    }
    connection = h3_find_id(endpoint, (uint64_t)connection_id);
    stream = connection != NULL ? h3_stream_find(connection, (int64_t)stream_id) : NULL;
    if (connection == NULL || !connection->connected || connection->http == NULL
        || connection->closing || stream == NULL || stream->complete || stream->request_cancelled)
        RETURN_FALSE;

    stream->request_cancelled = 1;
    /* Сначала прекращаем HTTP framing и QPACK, затем оба направления QUIC.
     * Ни один из shutdown вызовов не разрешает освободить send buffer. */
    if (nghttp3_conn_shutdown_stream_read(connection->http, stream_id) != 0) {
        h3_close_connection(endpoint, connection, "request_cancel_error");
        zend_throw_exception(spl_ce_RuntimeException, "Unable to cancel HTTP/3 read stream.", 0);
        RETURN_THROWS();
    }
    nghttp3_conn_shutdown_stream_write(connection->http, stream_id);
    if (ngtcp2_conn_shutdown_stream(connection->quic, 0, stream_id, NGHTTP3_H3_REQUEST_CANCELLED) != 0) {
        h3_close_connection(endpoint, connection, "request_cancel_error");
        zend_throw_exception(spl_ce_RuntimeException, "Unable to cancel HTTP/3 QUIC stream.", 0);
        RETURN_THROWS();
    }
    h3_emit_packets(connection);
    if (connection->closing) {
        h3_close_connection(endpoint, connection, "output_limit");
        zend_throw_exception(spl_ce_RuntimeException, "HTTP/3 cancellation output failed.", 0);
        RETURN_THROWS();
    }
    RETURN_TRUE;
}

PHP_METHOD(Http3Endpoint, submitResponse)
{
    zend_long connection_id, stream_id, status;
    HashTable *headers;
    zend_string *body;
    h3_endpoint *endpoint = Z_H3_ENDPOINT_P(ZEND_THIS);
    h3_connection *connection;
    h3_stream *stream;
    nghttp3_nv *nva;
    size_t nvlen = 1, field_count = 0, total_bytes = 0, index = 1;
    size_t name_offset = 0;
    uint8_t *name_storage;
    zend_bool response_cl_seen = 0;
    zend_bool streaming = 0;
    uint64_t response_cl = 0;
    zend_string *status_value;
    nghttp3_data_reader reader;
    nghttp3_data_reader *reader_ptr = NULL;
    int rv;
    zend_string *key;
    zval *value;
    ZEND_PARSE_PARAMETERS_START(5, 6)
        Z_PARAM_LONG(connection_id)
        Z_PARAM_LONG(stream_id)
        Z_PARAM_LONG(status)
        Z_PARAM_ARRAY_HT(headers)
        Z_PARAM_STR(body)
        Z_PARAM_OPTIONAL
        Z_PARAM_BOOL(streaming)
    ZEND_PARSE_PARAMETERS_END();
    if (!endpoint->local_is_server) {
        zend_throw_exception(spl_ce_LogicException, "HTTP/3 responses can only be submitted by a server.", 0);
        RETURN_THROWS();
    }
    if (status < 200 || status > 599 || stream_id < 0 || connection_id <= 0) {
        zend_value_error("HTTP/3 response status or stream identifier is invalid.");
        RETURN_THROWS();
    }
    connection = h3_find_id(endpoint, (uint64_t)connection_id);
    stream = connection != NULL ? h3_stream_find(connection, (int64_t)stream_id) : NULL;
    if (connection == NULL || stream == NULL
        || (!stream->complete && !(streaming && stream->request_headers_dispatched))
        || stream->response_submitted) {
        zend_throw_exception(spl_ce_LogicException, "HTTP/3 request stream is unavailable for a response.", 0);
        RETURN_THROWS();
    }
    if (ZSTR_LEN(body) > endpoint->max_body_bytes
        || ZSTR_LEN(body) > h3_available_buffer(connection)
        || ZSTR_LEN(body) > H3_MAX_TOTAL_BUFFER_BYTES - endpoint->total_buffered_bytes) {
        zend_value_error("HTTP/3 response body exceeds the configured buffer limit.");
        RETURN_THROWS();
    }
    ZEND_HASH_FOREACH_STR_KEY_VAL(headers, key, value) {
        zval *header_value;
        if (key == NULL || ZSTR_LEN(key) > 256 || !h3_header_name_valid(key)) {
            zend_value_error("HTTP/3 response header names must be non-empty regular field names.");
            RETURN_THROWS();
        }
        if (Z_TYPE_P(value) != IS_STRING && Z_TYPE_P(value) != IS_ARRAY) {
            zend_value_error("HTTP/3 response header values must be strings or lists of strings.");
            RETURN_THROWS();
        }
        if (zend_string_equals_literal_ci(key, "connection")
            || zend_string_equals_literal_ci(key, "proxy-connection")
            || zend_string_equals_literal_ci(key, "keep-alive")
            || zend_string_equals_literal_ci(key, "transfer-encoding")
            || zend_string_equals_literal_ci(key, "upgrade")) {
            zend_value_error("HTTP/3 response cannot contain connection-specific headers.");
            RETURN_THROWS();
        }
        if (Z_TYPE_P(value) == IS_STRING) {
            header_value = value;
            if (!h3_header_value_valid(Z_STR_P(header_value))) {
                zend_value_error("HTTP/3 response header value contains a forbidden control byte.");
                RETURN_THROWS();
            }
            if (ZSTR_LEN(key) > endpoint->max_header_bytes - total_bytes
                || ZSTR_LEN(Z_STR_P(header_value)) > endpoint->max_header_bytes - total_bytes - ZSTR_LEN(key)) {
                zend_value_error("HTTP/3 response headers exceed the configured byte limit.");
                RETURN_THROWS();
            }
            total_bytes += ZSTR_LEN(key) + ZSTR_LEN(Z_STR_P(header_value));
            field_count++;
            if (zend_string_equals_literal_ci(key, "content-length")) {
                if (response_cl_seen || h3_parse_u64(ZSTR_VAL(Z_STR_P(header_value)), ZSTR_LEN(Z_STR_P(header_value)), &response_cl) != 0) {
                    zend_value_error("HTTP/3 response Content-Length is invalid or duplicated.");
                    RETURN_THROWS();
                }
                response_cl_seen = 1;
            }
            if (zend_string_equals_literal_ci(key, "te")
                && zend_binary_strcasecmp(ZSTR_VAL(Z_STR_P(header_value)), ZSTR_LEN(Z_STR_P(header_value)), "trailers", 8) != 0) {
                zend_value_error("HTTP/3 response TE may only contain trailers.");
                RETURN_THROWS();
            }
        } else {
            ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(value), header_value) {
                if (Z_TYPE_P(header_value) != IS_STRING || !h3_header_value_valid(Z_STR_P(header_value))) {
                    zend_value_error("HTTP/3 response header lists must contain safe strings.");
                    RETURN_THROWS();
                }
                if (ZSTR_LEN(key) > endpoint->max_header_bytes - total_bytes
                    || ZSTR_LEN(Z_STR_P(header_value)) > endpoint->max_header_bytes - total_bytes - ZSTR_LEN(key)) {
                    zend_value_error("HTTP/3 response headers exceed the configured byte limit.");
                    RETURN_THROWS();
                }
                total_bytes += ZSTR_LEN(key) + ZSTR_LEN(Z_STR_P(header_value));
                field_count++;
                if (zend_string_equals_literal_ci(key, "content-length")) {
                    if (response_cl_seen || h3_parse_u64(ZSTR_VAL(Z_STR_P(header_value)), ZSTR_LEN(Z_STR_P(header_value)), &response_cl) != 0) {
                        zend_value_error("HTTP/3 response Content-Length is invalid or duplicated.");
                        RETURN_THROWS();
                    }
                    response_cl_seen = 1;
                }
            } ZEND_HASH_FOREACH_END();
        }
        if (field_count > endpoint->max_header_count || field_count >= SIZE_MAX - 1) {
            zend_value_error("HTTP/3 response has too many header fields.");
            RETURN_THROWS();
        }
        nvlen = field_count + 1;
    } ZEND_HASH_FOREACH_END();
    if (streaming && response_cl_seen) {
        zend_value_error("A streaming HTTP/3 response cannot declare Content-Length.");
        RETURN_THROWS();
    }
    if (zend_string_equals_literal(stream->method, "HEAD") || status == 204 || status == 205 || status == 304) {
        if (ZSTR_LEN(body) != 0 || (status == 204 && response_cl_seen)) {
            zend_value_error("HTTP/3 response body or Content-Length is forbidden for this method/status.");
            RETURN_THROWS();
        }
    } else if (response_cl_seen && response_cl != ZSTR_LEN(body)) {
        zend_value_error("HTTP/3 response Content-Length does not match the body.");
        RETURN_THROWS();
    }
    nva = ecalloc(nvlen, sizeof(*nva));
    /* nghttp3 копирует поля только при submit_response. Храним нормализованные
     * имена в одном ограниченном буфере, который живёт до завершения вызова. */
    name_storage = emalloc(total_bytes > 0 ? total_bytes : 1);
    status_value = strpprintf(0, "%ld", status);
    nva[0].name = (uint8_t *)":status";
    nva[0].namelen = sizeof(":status") - 1;
    nva[0].value = (uint8_t *)ZSTR_VAL(status_value);
    nva[0].valuelen = ZSTR_LEN(status_value);
    nva[0].flags = NGHTTP3_NV_FLAG_NONE;
    ZEND_HASH_FOREACH_STR_KEY_VAL(headers, key, value) {
        zval *header_value;
        uint8_t *lower;
        size_t i, name_len = ZSTR_LEN(key);
        /* Все типы, имена и длины уже проверены первым проходом.
         * Пустой список не создаёт полей и не занимает место в буфере. */
        if (Z_TYPE_P(value) == IS_ARRAY && zend_hash_num_elements(Z_ARRVAL_P(value)) == 0)
            continue;
        lower = name_storage + name_offset;
        name_offset += name_len;
        for (i = 0; i < name_len; i++) {
            unsigned char ch = (unsigned char)ZSTR_VAL(key)[i];
            lower[i] = ch >= 'A' && ch <= 'Z' ? (uint8_t)(ch + ('a' - 'A')) : ch;
        }
        if (Z_TYPE_P(value) == IS_STRING) {
            nva[index].name = lower;
            nva[index].namelen = name_len;
            nva[index].value = (uint8_t *)Z_STRVAL_P(value);
            nva[index].valuelen = Z_STRLEN_P(value);
            nva[index++].flags = NGHTTP3_NV_FLAG_NONE;
        } else {
            ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(value), header_value) {
                nva[index].name = lower;
                nva[index].namelen = name_len;
                nva[index].value = (uint8_t *)Z_STRVAL_P(header_value);
                nva[index].valuelen = Z_STRLEN_P(header_value);
                nva[index++].flags = NGHTTP3_NV_FLAG_NONE;
            } ZEND_HASH_FOREACH_END();
        }
    } ZEND_HASH_FOREACH_END();
    if (ZSTR_LEN(body) > 0) {
        stream->response_body = emalloc(ZSTR_LEN(body));
        memcpy(stream->response_body, ZSTR_VAL(body), ZSTR_LEN(body));
        stream->response_len = ZSTR_LEN(body);
        connection->buffered_bytes += stream->response_len;
        endpoint->total_buffered_bytes += stream->response_len;
        stream->buffered_bytes += stream->response_len;
        reader.read_data = h3_read_response_body;
        reader_ptr = &reader;
    }
    if (streaming) {
        stream->response_streaming = 1;
        stream->response_finish_requested = 0;
        stream->response_trailers_submitted = 0;
        stream->response_trailer_count = 0;
        reader.read_data = h3_read_response_body;
        reader_ptr = &reader;
    }
    rv = nghttp3_conn_submit_response(connection->http, stream->id, nva, nvlen, reader_ptr);
    efree(name_storage);
    efree(nva);
    zend_string_release(status_value);
    if (rv != 0) {
        stream->response_streaming = 0;
        if (stream->response_body != NULL) {
            connection->buffered_bytes -= stream->response_len;
            endpoint->total_buffered_bytes -= stream->response_len;
            stream->buffered_bytes -= stream->response_len;
            stream->response_offset = 0;
            efree(stream->response_body);
            stream->response_body = NULL;
            stream->response_len = 0;
        }
        zend_throw_exception_ex(spl_ce_RuntimeException, 0, "Unable to submit HTTP/3 response: %s.", nghttp3_strerror(rv));
        RETURN_THROWS();
    }
    stream->response_submitted = 1;
    stream->response_status = (unsigned int)status;
    stream->response_body_forbidden = zend_string_equals_literal(stream->method, "HEAD")
        || status == 204 || status == 205 || status == 304;
    if (streaming && !stream->complete) {
        stream->request_cancelled = 1;
        /* Stop QUIC receive first; nghttp3 is informed after the transport reset. */
        if (ngtcp2_conn_shutdown_stream_read(connection->quic, 0, stream->id,
                                              NGHTTP3_H3_NO_ERROR) != 0
            || nghttp3_conn_shutdown_stream_read(connection->http, stream->id) != 0) {
            h3_close_connection(endpoint, connection, "request_stop_error");
            zend_throw_exception(spl_ce_RuntimeException, "Unable to stop the HTTP/3 request body after a final response.", 0);
            RETURN_THROWS();
        }
    }
    h3_emit_packets(connection);
    if (connection->closing) {
        h3_close_connection(endpoint, connection, "output_limit");
        zend_throw_exception(spl_ce_RuntimeException, "HTTP/3 output limit closed the connection.", 0);
        RETURN_THROWS();
    }
    if (streaming && stream->request_cancelled) RETURN_TRUE;
    if (streaming) RETURN_FALSE;
    RETURN_NULL();
}

PHP_METHOD(Http3Endpoint, writeResponseBody)
{
    zend_long connection_id, stream_id;
    zend_string *data;
    h3_endpoint *endpoint = Z_H3_ENDPOINT_P(ZEND_THIS);
    h3_connection *connection;
    h3_stream *stream;
    size_t accepted;
    ZEND_PARSE_PARAMETERS_START(3, 3)
        Z_PARAM_LONG(connection_id)
        Z_PARAM_LONG(stream_id)
        Z_PARAM_STR(data)
    ZEND_PARSE_PARAMETERS_END();
    connection = h3_find_id(endpoint, connection_id > 0 ? (uint64_t)connection_id : 0);
    stream = connection != NULL ? h3_stream_find(connection, stream_id) : NULL;
    if (!endpoint->local_is_server || stream == NULL || connection->closing
        || !stream->response_streaming || !stream->response_submitted
        || stream->response_finish_requested) {
        zend_throw_exception(spl_ce_LogicException, "HTTP/3 response stream is unavailable for writing.", 0);
        RETURN_THROWS();
    }
    if (ZSTR_LEN(data) == 0) RETURN_LONG(0);
    if (stream->response_body_forbidden) {
        zend_value_error("This HTTP/3 response does not allow a body.");
        RETURN_THROWS();
    }
    if (stream->response_body != NULL) RETURN_LONG(0);
    accepted = ZSTR_LEN(data);
    if (accepted > 64 * 1024) accepted = 64 * 1024;
    if (accepted > endpoint->max_body_bytes) accepted = endpoint->max_body_bytes;
    if (accepted > h3_available_buffer(connection)) accepted = h3_available_buffer(connection);
    if (accepted == 0) RETURN_LONG(0);
    if (accepted > H3_MAX_TOTAL_BUFFER_BYTES - endpoint->total_buffered_bytes) {
        accepted = H3_MAX_TOTAL_BUFFER_BYTES - endpoint->total_buffered_bytes;
        if (accepted > 64 * 1024) accepted = 64 * 1024;
        if (accepted > endpoint->max_body_bytes) accepted = endpoint->max_body_bytes;
    }
    if (accepted == 0) RETURN_LONG(0);
    stream->response_body = emalloc(accepted);
    memcpy(stream->response_body, ZSTR_VAL(data), accepted);
    stream->response_len = accepted;
    stream->response_offset = stream->upload_acked = 0;
    stream->buffered_bytes += accepted;
    connection->buffered_bytes += accepted;
    endpoint->total_buffered_bytes += accepted;
    if (nghttp3_conn_resume_stream(connection->http, stream_id) != 0) {
        stream->buffered_bytes -= accepted;
        connection->buffered_bytes -= accepted;
        endpoint->total_buffered_bytes -= accepted;
        efree(stream->response_body);
        stream->response_body = NULL;
        stream->response_len = 0;
        zend_throw_exception(spl_ce_RuntimeException, "Unable to resume HTTP/3 response stream.", 0);
        RETURN_THROWS();
    }
    h3_emit_packets(connection);
    if (connection->closing) {
        h3_close_connection(endpoint, connection, "output_limit");
        zend_throw_exception(spl_ce_RuntimeException, "HTTP/3 output limit closed the connection.", 0);
        RETURN_THROWS();
    }
    RETURN_LONG((zend_long)accepted);
}

PHP_METHOD(Http3Endpoint, finishResponse)
{
    zend_long connection_id, stream_id;
    HashTable *trailers;
    h3_endpoint *endpoint = Z_H3_ENDPOINT_P(ZEND_THIS);
    h3_connection *connection;
    h3_stream *stream;
    zend_string *key;
    zval *value;
    nghttp3_nv *nva;
    uint8_t *storage;
    size_t count = 0, bytes = 0, index = 0, offset = 0;
    int rv;
    ZEND_PARSE_PARAMETERS_START(3, 3)
        Z_PARAM_LONG(connection_id)
        Z_PARAM_LONG(stream_id)
        Z_PARAM_ARRAY_HT(trailers)
    ZEND_PARSE_PARAMETERS_END();
    connection = h3_find_id(endpoint, connection_id > 0 ? (uint64_t)connection_id : 0);
    stream = connection != NULL ? h3_stream_find(connection, stream_id) : NULL;
    if (!endpoint->local_is_server || stream == NULL || connection->closing
        || !stream->response_streaming || !stream->response_submitted || stream->response_finish_requested) {
        zend_throw_exception(spl_ce_LogicException, "HTTP/3 response stream cannot be finished.", 0);
        RETURN_THROWS();
    }
    if (stream->response_body_forbidden && zend_hash_num_elements(trailers) != 0) {
        zend_value_error("This HTTP/3 response does not allow trailers.");
        RETURN_THROWS();
    }
    ZEND_HASH_FOREACH_STR_KEY_VAL(trailers, key, value) {
        if (key == NULL || !h3_header_name_valid(key)
            || zend_string_equals_literal_ci(key, "content-length")
            || zend_string_equals_literal_ci(key, "host")
            || zend_string_equals_literal_ci(key, "connection")
            || zend_string_equals_literal_ci(key, "transfer-encoding")
            || zend_string_equals_literal_ci(key, "trailer")) {
            zend_value_error("HTTP/3 trailer field name is invalid or forbidden.");
            RETURN_THROWS();
        }
        if (Z_TYPE_P(value) != IS_STRING && Z_TYPE_P(value) != IS_ARRAY) {
            zend_value_error("HTTP/3 trailer values must be strings or lists of strings.");
            RETURN_THROWS();
        }
        if (Z_TYPE_P(value) == IS_STRING) {
            if (!h3_header_value_valid(Z_STR_P(value))) { zend_value_error("HTTP/3 trailer value is invalid."); RETURN_THROWS(); }
            if (ZSTR_LEN(key) > endpoint->max_header_bytes - bytes
                || ZSTR_LEN(Z_STR_P(value)) > endpoint->max_header_bytes - bytes - ZSTR_LEN(key)
                || bytes > SIZE_MAX - ZSTR_LEN(key) - ZSTR_LEN(Z_STR_P(value))) {
                zend_value_error("HTTP/3 trailers exceed the configured size limit."); RETURN_THROWS();
            }
            bytes += ZSTR_LEN(key) + ZSTR_LEN(Z_STR_P(value)); count++;
        } else {
            zval *item;
            ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(value), item) {
                if (Z_TYPE_P(item) != IS_STRING || !h3_header_value_valid(Z_STR_P(item))) {
                    zend_value_error("HTTP/3 trailer lists must contain safe strings."); RETURN_THROWS();
                }
                if (ZSTR_LEN(key) > endpoint->max_header_bytes - bytes
                    || ZSTR_LEN(Z_STR_P(item)) > endpoint->max_header_bytes - bytes - ZSTR_LEN(key)
                    || bytes > SIZE_MAX - ZSTR_LEN(key) - ZSTR_LEN(Z_STR_P(item))) {
                    zend_value_error("HTTP/3 trailers exceed the configured size limit."); RETURN_THROWS();
                }
                bytes += ZSTR_LEN(key) + ZSTR_LEN(Z_STR_P(item)); count++;
            } ZEND_HASH_FOREACH_END();
        }
    } ZEND_HASH_FOREACH_END();
    if (count > endpoint->max_header_count || count > SIZE_MAX / sizeof(*nva)) {
        zend_value_error("HTTP/3 response has too many trailer fields."); RETURN_THROWS();
    }
    if (count > 0) {
        nva = ecalloc(count, sizeof(*nva));
        storage = emalloc(bytes > 0 ? bytes : 1);
        ZEND_HASH_FOREACH_STR_KEY_VAL(trailers, key, value) {
            size_t name_len = ZSTR_LEN(key), i;
            for (i = 0; i < name_len; i++) {
                unsigned char ch = (unsigned char)ZSTR_VAL(key)[i];
                storage[offset + i] = ch >= 'A' && ch <= 'Z' ? (uint8_t)(ch + ('a' - 'A')) : ch;
            }
            if (Z_TYPE_P(value) == IS_STRING) {
                nva[index].name = storage + offset; nva[index].namelen = name_len;
                nva[index].value = (uint8_t *)Z_STRVAL_P(value); nva[index].valuelen = Z_STRLEN_P(value);
                nva[index++].flags = NGHTTP3_NV_FLAG_NONE; offset += name_len;
            } else {
                zval *item;
                ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(value), item) {
                    nva[index].name = storage + offset; nva[index].namelen = name_len;
                    nva[index].value = (uint8_t *)Z_STRVAL_P(item); nva[index].valuelen = Z_STRLEN_P(item);
                    nva[index++].flags = NGHTTP3_NV_FLAG_NONE;
                } ZEND_HASH_FOREACH_END();
                offset += name_len;
            }
        } ZEND_HASH_FOREACH_END();
        rv = nghttp3_conn_submit_trailers(connection->http, stream_id, nva, count);
        efree(storage); efree(nva);
        if (rv != 0) {
            zend_throw_exception_ex(spl_ce_RuntimeException, 0, "Unable to submit HTTP/3 trailers: %s.", nghttp3_strerror(rv));
            RETURN_THROWS();
        }
    }
    stream->response_finish_requested = 1;
    stream->response_trailers_submitted = 1;
    stream->response_trailer_count = count;
    if (nghttp3_conn_resume_stream(connection->http, stream_id) != 0) {
        zend_throw_exception(spl_ce_RuntimeException, "Unable to resume finished HTTP/3 response stream.", 0);
        RETURN_THROWS();
    }
    h3_emit_packets(connection);
    if (connection->closing) {
        h3_close_connection(endpoint, connection, "output_limit");
        zend_throw_exception(spl_ce_RuntimeException, "HTTP/3 output limit closed the connection.", 0);
        RETURN_THROWS();
    }
    RETURN_TRUE;
}

PHP_METHOD(Http3Endpoint, cancelResponse)
{
    zend_long connection_id, stream_id;
    h3_endpoint *endpoint = Z_H3_ENDPOINT_P(ZEND_THIS);
    h3_connection *connection;
    h3_stream *stream;
    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_LONG(connection_id)
        Z_PARAM_LONG(stream_id)
    ZEND_PARSE_PARAMETERS_END();
    connection = h3_find_id(endpoint, connection_id > 0 ? (uint64_t)connection_id : 0);
    stream = connection != NULL ? h3_stream_find(connection, stream_id) : NULL;
    if (!endpoint->local_is_server || stream == NULL || connection->closing || !stream->response_streaming) {
        zend_throw_exception(spl_ce_LogicException, "HTTP/3 response stream is unavailable for cancellation.", 0);
        RETURN_THROWS();
    }
    stream->response_finish_requested = 1;
    if (ngtcp2_conn_shutdown_stream_write(connection->quic, 0, stream_id, NGHTTP3_H3_REQUEST_CANCELLED) != 0) {
        zend_throw_exception(spl_ce_RuntimeException, "Unable to cancel HTTP/3 response stream.", 0);
        RETURN_THROWS();
    }
    h3_emit_packets(connection);
    if (connection->closing) {
        h3_close_connection(endpoint, connection, "output_limit");
        zend_throw_exception(spl_ce_RuntimeException, "HTTP/3 output limit closed the connection.", 0);
        RETURN_THROWS();
    }
    RETURN_NULL();
}

/* Локальное открытие потока не выдаёт ID, пока peer не предоставил кредит. */
/* Размер прикладного payload ограничен параметром peer-а и текущим
 * сетевым путём. Резервируем место для типа/длины кадра и QUIC overhead. */
static size_t quic_max_datagram_size(h3_connection *connection)
{
    const ngtcp2_transport_params *peer;
    size_t path_size, size = connection->endpoint->max_datagram_payload_size;
    if (!connection->connected || connection->closing
        || !connection->endpoint->max_datagram_frame_size) return 0;
    peer = ngtcp2_conn_get_remote_transport_params(connection->quic);
    if (peer == NULL || peer->max_datagram_frame_size <= 3) return 0;
    if (peer->max_datagram_frame_size - 3 < size)
        size = (size_t)(peer->max_datagram_frame_size - 3);
    path_size = ngtcp2_conn_get_path_max_tx_udp_payload_size(connection->quic);
    if (peer->max_udp_payload_size < path_size) path_size = (size_t)peer->max_udp_payload_size;
    if (path_size <= 64) return 0;
    if (path_size - 64 < size) size = path_size - 64;
    return size;
}

/* Возвращаем именно оценку UDP payload текущего пути, не IP MTU. */
/* Заимствуем descriptor PHP stream только на время системного вызова.
 * Не закрываем его и не меняем владельца ресурса. */
/* Передача через SCM_RIGHTS должна быть единственным источником descriptors
 * после exec. Проверяем тип сокета и устанавливаем FD_CLOEXEC на исходный fd. */
PHP_METHOD(QuicEndpoint, markBrokerSocketCloseOnExec)
{
    zval *resource;
    php_stream *stream;
    int fd, type = 0, flags;
    struct sockaddr_storage local;
    socklen_t local_len = sizeof(local), type_len = sizeof(type);
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_RESOURCE(resource)
    ZEND_PARSE_PARAMETERS_END();
    php_stream_from_zval_no_verify(stream, resource);
    if (stream == NULL || php_stream_cast(stream, PHP_STREAM_AS_SOCKETD, (void **)&fd, 0) != SUCCESS
        || getsockname(fd, (struct sockaddr *)&local, &local_len) != 0
        || getsockopt(fd, SOL_SOCKET, SO_TYPE, &type, &type_len) != 0
        || type != SOCK_DGRAM
        || (local.ss_family != AF_UNIX && local.ss_family != AF_INET && local.ss_family != AF_INET6)) {
        zend_throw_exception(spl_ce_LogicException, "Expected a broker datagram socket.", 0);
        RETURN_THROWS();
    }
    flags = fcntl(fd, F_GETFD);
    if (flags < 0 || fcntl(fd, F_SETFD, flags | FD_CLOEXEC) < 0
        || ((flags = fcntl(fd, F_GETFD)) < 0) || !(flags & FD_CLOEXEC)) {
        zend_throw_exception(spl_ce_RuntimeException, "Unable to set broker socket close-on-exec.", 0);
        RETURN_THROWS();
    }
}

static int quic_udp_fd(zval *resource, int *fd, int *family)
{
    php_stream *stream;
    struct sockaddr_storage local;
    socklen_t local_len = sizeof(local), type_len = sizeof(int);
    int type = 0;
    php_stream_from_zval_no_verify(stream, resource);
    if (stream == NULL || php_stream_cast(stream, PHP_STREAM_AS_SOCKETD, (void **)fd, 0) != SUCCESS
        || getsockname(*fd, (struct sockaddr *)&local, &local_len) != 0
        || getsockopt(*fd, SOL_SOCKET, SO_TYPE, &type, &type_len) != 0
        || type != SOCK_DGRAM || (local.ss_family != AF_INET && local.ss_family != AF_INET6)) {
        zend_throw_exception(spl_ce_LogicException, "Expected an IPv4 or IPv6 UDP stream.", 0);
        return -1;
    }
    *family = local.ss_family;
    return 0;
}

#ifdef __linux__
/* IPV6_V6ONLY — свойство сокета, не адреса очередной датаграммы. */
static int quic_udp_dual_stack(int fd, int family)
{
    int only;
    socklen_t len = sizeof(only);
    if (family != AF_INET6) return 0;
    if (getsockopt(fd, IPPROTO_IPV6, IPV6_V6ONLY, &only, &len) != 0) {
        zend_throw_exception(spl_ce_RuntimeException, "Unable to determine UDP dual-stack mode.", 0);
        return -1;
    }
    return !only;
}

/* Для dual-stack меняем обе IP политики; при ошибке восстанавливаем
 * прежние значения, чтобы не оставить наполовину настроенный сокет. */
static int quic_udp_set_policy(int fd, int family, int v4_option, int v6_option,
                               int v4_value, int v6_value)
{
    int dual = quic_udp_dual_stack(fd, family);
    int level = family == AF_INET ? IPPROTO_IP : IPPROTO_IPV6;
    int option = family == AF_INET ? v4_option : v6_option;
    int value = family == AF_INET ? v4_value : v6_value;
    int old = 0, old4 = 0, actual = -1;
    socklen_t len = sizeof(old);
    if (dual < 0) return -1;
    if (getsockopt(fd, level, option, &old, &len) != 0) return -1;
    len = sizeof(old4);
    if (dual && getsockopt(fd, IPPROTO_IP, v4_option, &old4, &len) != 0) return -1;
    if (setsockopt(fd, level, option, &value, sizeof(value)) != 0) return -1;
    len = sizeof(actual);
    if (getsockopt(fd, level, option, &actual, &len) != 0 || actual != value) goto rollback;
    if (dual) {
        if (setsockopt(fd, IPPROTO_IP, v4_option, &v4_value, sizeof(v4_value)) != 0) goto rollback;
        len = sizeof(actual);
        if (getsockopt(fd, IPPROTO_IP, v4_option, &actual, &len) != 0 || actual != v4_value) {
            (void)setsockopt(fd, IPPROTO_IP, v4_option, &old4, sizeof(old4));
            goto rollback;
        }
    }
    return 0;
rollback:
    (void)setsockopt(fd, level, option, &old, sizeof(old));
    return -1;
}

/* Внутри QUIC/IPC IPv4 всегда AF_INET; mapped IPv6 существует только
 * на границе системного вызова dual-stack socket. */
static void quic_udp_unmap(struct sockaddr_storage *address)
{
    struct sockaddr_in6 *v6 = (struct sockaddr_in6 *)address;
    if (address->ss_family == AF_INET6 && IN6_IS_ADDR_V4MAPPED(&v6->sin6_addr)) {
        struct sockaddr_in v4;
        memset(&v4, 0, sizeof(v4));
        v4.sin_family = AF_INET;
        v4.sin_port = v6->sin6_port;
        memcpy(&v4.sin_addr, &v6->sin6_addr.s6_addr[12], sizeof(v4.sin_addr));
        memset(address, 0, sizeof(*address));
        memcpy(address, &v4, sizeof(v4));
    }
}

static void quic_udp_map(struct sockaddr_storage *address)
{
    struct sockaddr_in *v4 = (struct sockaddr_in *)address;
    struct sockaddr_in6 v6;
    memset(&v6, 0, sizeof(v6));
    v6.sin6_family = AF_INET6;
    v6.sin6_port = v4->sin_port;
    v6.sin6_addr.s6_addr[10] = 0xff;
    v6.sin6_addr.s6_addr[11] = 0xff;
    memcpy(&v6.sin6_addr.s6_addr[12], &v4->sin_addr, sizeof(v4->sin_addr));
    memset(address, 0, sizeof(*address));
    memcpy(address, &v6, sizeof(v6));
}
#endif

/* Linux PROBE: запрещаем локальную IP-фрагментацию, но оставляем
 * размер проб под управлением ngtcp2, а не кэша ICMP в ядре. */
PHP_METHOD(QuicEndpoint, configurePmtuSocket)
{
    zval *resource;
    int fd, family;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_RESOURCE(resource)
    ZEND_PARSE_PARAMETERS_END();
    if (quic_udp_fd(resource, &fd, &family) != 0) RETURN_THROWS();
#if defined(__linux__) && defined(IP_MTU_DISCOVER) && defined(IP_PMTUDISC_PROBE) && defined(IPV6_MTU_DISCOVER) && defined(IPV6_PMTUDISC_PROBE)
    {
        if (quic_udp_set_policy(fd, family, IP_MTU_DISCOVER, IPV6_MTU_DISCOVER,
                                IP_PMTUDISC_PROBE, IPV6_PMTUDISC_PROBE) != 0) {
            if (EG(exception)) RETURN_THROWS();
            zend_throw_exception(spl_ce_RuntimeException, "Unable to enable UDP PMTU probe socket policy.", 0);
            RETURN_THROWS();
        }
    }
#else
    zend_throw_exception(spl_ce_RuntimeException, "UDP PMTU probe socket policy is unavailable on this platform.", 0);
    RETURN_THROWS();
#endif
}

/* null: временно недоступна запись; false: пакет слишком велик, его
 * следует отбросить и позволить QUIC обнаружить потерю по таймеру.
 * Не считаем такой пакет успешно записанным и не повторяем его в UDP FIFO. */
/* Ошибка пути может относиться к предыдущему пакету или другому peer-у.
 * Только в opt-in режиме оставляем её обработку таймерам QUIC и error queue. */
static zend_bool quic_udp_path_error(int error)
{
    return error == ECONNREFUSED || error == EHOSTUNREACH || error == ENETUNREACH
        || error == ENETDOWN || error == EMSGSIZE;
}

/* PHP stream_socket_get_name не гарантирует сохранение sin6_scope_id.
 * Настраиваем уже созданный IPv6 UDP descriptor напрямую, без DNS.
 * Владение ресурсом остаётся у PHP; при ошибке вызывающий закрывает сокет. */
PHP_METHOD(QuicEndpoint, connectScopedUdpSocket)
{
    zval *resource;
    zend_string *remote_text;
    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_RESOURCE(resource)
        Z_PARAM_STR(remote_text)
    ZEND_PARSE_PARAMETERS_END();
#ifdef __linux__
    {
        struct sockaddr_storage remote, local, existing;
        socklen_t remote_len, local_len = sizeof(local), existing_len = sizeof(existing);
        int fd, family, only = 0;
        socklen_t only_len = sizeof(only);
        char address[INET6_ADDRSTRLEN + 21];
        size_t address_len;
        if (quic_udp_fd(resource, &fd, &family) != 0) RETURN_THROWS();
        memset(&local, 0, sizeof(local));
        if (family != AF_INET6
            || getsockopt(fd, IPPROTO_IPV6, IPV6_V6ONLY, &only, &only_len) != 0 || !only
            || getsockname(fd, (struct sockaddr *)&local, &local_len) != 0
            || !IN6_IS_ADDR_UNSPECIFIED(&((struct sockaddr_in6 *)&local)->sin6_addr)
            || ((struct sockaddr_in6 *)&local)->sin6_port == 0
            || getpeername(fd, (struct sockaddr *)&existing, &existing_len) == 0 || errno != ENOTCONN) {
            zend_throw_exception(spl_ce_LogicException, "Expected an unconnected IPv6-only wildcard UDP socket.", 0);
            RETURN_THROWS();
        }
        if (h3_parse_address(ZSTR_VAL(remote_text), ZSTR_LEN(remote_text), &remote, &remote_len) != 0
            || remote.ss_family != AF_INET6 || !quic_scope_id(&remote)) {
            zend_value_error("Expected a numeric IPv6 link-local destination with scope.");
            RETURN_THROWS();
        }
        if (connect(fd, (struct sockaddr *)&remote, remote_len) != 0) {
            int error = errno;
            zend_throw_exception_ex(spl_ce_RuntimeException, error, "Scoped UDP connect failed (errno %d).", error);
            RETURN_THROWS();
        }
        memset(&local, 0, sizeof(local));
        local_len = sizeof(local);
        if (getsockname(fd, (struct sockaddr *)&local, &local_len) != 0
            || local.ss_family != AF_INET6
            || !IN6_IS_ADDR_LINKLOCAL(&((struct sockaddr_in6 *)&local)->sin6_addr)
            || quic_scope_id(&local) != quic_scope_id(&remote)) {
            zend_throw_exception(spl_ce_RuntimeException, "Kernel did not select a compatible scoped local address.", 0);
            RETURN_THROWS();
        }
        address_len = h3_format_address(&local, address, sizeof(address));
        if (!address_len) {
            zend_throw_exception(spl_ce_RuntimeException, "Unable to format scoped local address.", 0);
            RETURN_THROWS();
        }
        RETURN_STRINGL(address, address_len);
    }
#else
    zend_throw_exception(spl_ce_RuntimeException, "Scoped UDP client is unavailable on this platform.", 0);
    RETURN_THROWS();
#endif
}

PHP_METHOD(QuicEndpoint, receiveUdpPacket)
{
    zval *resource;
    struct sockaddr_storage remote;
    socklen_t remote_len = sizeof(remote);
    uint8_t packet[H3_MAX_DATAGRAM_BYTES];
    char address[INET6_ADDRSTRLEN + 21];
    size_t address_len;
    int fd, family;
    ssize_t n;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_RESOURCE(resource)
    ZEND_PARSE_PARAMETERS_END();
    if (quic_udp_fd(resource, &fd, &family) != 0) RETURN_THROWS();
    memset(&remote, 0, sizeof(remote));
    n = recvfrom(fd, packet, sizeof(packet), MSG_DONTWAIT,
                 (struct sockaddr *)&remote, &remote_len);
    if (n < 0) {
        int error = errno;
        if (error == EAGAIN || error == EWOULDBLOCK || error == EINTR
            || quic_udp_path_error(error)) RETURN_NULL();
        zend_throw_exception_ex(spl_ce_RuntimeException, error, "UDP recvfrom failed (errno %d).", error);
        RETURN_THROWS();
    }
    address_len = h3_format_address(&remote, address, sizeof(address));
    if (address_len == 0) RETURN_NULL();
    array_init(return_value);
    add_assoc_stringl(return_value, "address", address, address_len);
    add_assoc_stringl(return_value, "datagram", (const char *)packet, (size_t)n);
}

PHP_METHOD(QuicEndpoint, sendUdpPacket)
{
    zval *resource;
    zend_string *address, *data;
    struct sockaddr_storage remote;
    socklen_t remote_len;
    int fd, family;
    ssize_t sent;
    zend_bool tolerate_path_errors = 0;
    ZEND_PARSE_PARAMETERS_START(3, 4)
        Z_PARAM_RESOURCE(resource)
        Z_PARAM_STR(address)
        Z_PARAM_STR(data)
        Z_PARAM_OPTIONAL
        Z_PARAM_BOOL(tolerate_path_errors)
    ZEND_PARSE_PARAMETERS_END();
    if (quic_udp_fd(resource, &fd, &family) != 0) RETURN_THROWS();
    if (ZSTR_LEN(data) > H3_MAX_DATAGRAM_BYTES
        || h3_parse_address(ZSTR_VAL(address), ZSTR_LEN(address), &remote, &remote_len) != 0
        || remote.ss_family != family) {
        zend_value_error("Invalid UDP packet or destination address.");
        RETURN_THROWS();
    }
    sent = sendto(fd, ZSTR_VAL(data), ZSTR_LEN(data), MSG_DONTWAIT,
                  (struct sockaddr *)&remote, remote_len);
    if (sent < 0) {
        int error = errno;
        if (error == EAGAIN || error == EWOULDBLOCK || error == EINTR) RETURN_NULL();
        if (error == EMSGSIZE || (tolerate_path_errors && quic_udp_path_error(error))) RETURN_FALSE;
        zend_throw_exception_ex(spl_ce_RuntimeException, error, "UDP sendto failed (errno %d).", error);
        RETURN_THROWS();
    }
    if ((size_t)sent != ZSTR_LEN(data)) {
        zend_throw_exception(spl_ce_RuntimeException, "Partial UDP packet write.", 0);
        RETURN_THROWS();
    }
    RETURN_LONG((zend_long)sent);
}

/* PKTINFO даёт фактический адрес назначения UDP на wildcard listener.
 * IPv4 и IPv6 unicast, числовой scope ID для link-local; dual-stack [::] нормализует
 * mapped IPv4 до AF_INET при чтении и обратно только для sendmsg. */
#if defined(__linux__) && defined(IP_PKTINFO) && defined(IPV6_RECVPKTINFO) && defined(IPV6_PKTINFO)
static int quic_pktinfo_bound(zval *resource, int *fd, int *family,
                              struct sockaddr_storage *bound, int *dual)
{
    socklen_t len = sizeof(*bound);
    if (quic_udp_fd(resource, fd, family) != 0) return -1;
    memset(bound, 0, sizeof(*bound));
    if (getsockname(*fd, (struct sockaddr *)bound, &len) != 0) {
        zend_throw_exception(spl_ce_RuntimeException, "Unable to determine bound UDP address.", 0);
        return -1;
    }
    *dual = quic_udp_dual_stack(*fd, *family);
    if (*dual < 0) return -1;
    if (*family == AF_INET6 && IN6_IS_ADDR_V4MAPPED(&((struct sockaddr_in6 *)bound)->sin6_addr)) {
        zend_throw_exception(spl_ce_LogicException, "UDP PKTINFO does not support mapped IPv4 binds.", 0);
        return -1;
    }
    if ((*family == AF_INET ? ((struct sockaddr_in *)bound)->sin_port :
         ((struct sockaddr_in6 *)bound)->sin6_port) == 0) {
        zend_throw_exception(spl_ce_LogicException, "UDP PKTINFO requires a bound socket.", 0);
        return -1;
    }
    return 0;
}

static int quic_pktinfo_concrete(const struct sockaddr_storage *address)
{
    if (address->ss_family == AF_INET) {
        uint32_t ip = ntohl(((const struct sockaddr_in *)address)->sin_addr.s_addr);
        return ip != INADDR_ANY && ip != INADDR_BROADCAST && !IN_MULTICAST(ip);
    }
    if (address->ss_family == AF_INET6) {
        const struct sockaddr_in6 *v6 = (const struct sockaddr_in6 *)address;
        return (!!IN6_IS_ADDR_LINKLOCAL(&v6->sin6_addr) == (v6->sin6_scope_id != 0))
            && v6->sin6_scope_id <= INT_MAX && !IN6_IS_ADDR_UNSPECIFIED(&v6->sin6_addr)
            && !IN6_IS_ADDR_MULTICAST(&v6->sin6_addr) && !IN6_IS_ADDR_V4MAPPED(&v6->sin6_addr);
    }
    return 0;
}

static int quic_pktinfo_source_allowed(const struct sockaddr_storage *bound,
                                      const struct sockaddr_storage *source, int dual)
{
    if (!quic_pktinfo_concrete(source)) return 0;
    if (dual && bound->ss_family == AF_INET6 && source->ss_family == AF_INET) {
        const struct sockaddr_in6 *b = (const struct sockaddr_in6 *)bound;
        return IN6_IS_ADDR_UNSPECIFIED(&b->sin6_addr) && b->sin6_scope_id == 0
            && b->sin6_port == ((const struct sockaddr_in *)source)->sin_port;
    }
    if (bound->ss_family != source->ss_family) return 0;
    if (bound->ss_family == AF_INET) {
        const struct sockaddr_in *b = (const struct sockaddr_in *)bound;
        const struct sockaddr_in *s = (const struct sockaddr_in *)source;
        return b->sin_port == s->sin_port
            && (b->sin_addr.s_addr == INADDR_ANY || b->sin_addr.s_addr == s->sin_addr.s_addr);
    }
    {
        const struct sockaddr_in6 *b = (const struct sockaddr_in6 *)bound;
        const struct sockaddr_in6 *s = (const struct sockaddr_in6 *)source;
        return b->sin6_port == s->sin6_port
            && ((IN6_IS_ADDR_UNSPECIFIED(&b->sin6_addr) && b->sin6_scope_id == 0)
                || (b->sin6_scope_id == s->sin6_scope_id
                    && memcmp(&b->sin6_addr, &s->sin6_addr, sizeof(s->sin6_addr)) == 0));
    }
}
#endif

PHP_METHOD(QuicEndpoint, supportsUdpDualStack)
{
    ZEND_PARSE_PARAMETERS_NONE();
#if defined(__linux__) && defined(IP_PKTINFO) && defined(IPV6_RECVPKTINFO) && defined(IPV6_PKTINFO)
    RETURN_TRUE;
#else
    RETURN_FALSE;
#endif
}

PHP_METHOD(QuicEndpoint, configureUdpPacketInfo)
{
    zval *resource;
    zend_bool enabled;
    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_RESOURCE(resource)
        Z_PARAM_BOOL(enabled)
    ZEND_PARSE_PARAMETERS_END();
#if defined(__linux__) && defined(IP_PKTINFO) && defined(IPV6_RECVPKTINFO) && defined(IPV6_PKTINFO)
    {
        struct sockaddr_storage bound;
        int fd, family, dual, value = enabled ? 1 : 0;
        if (quic_pktinfo_bound(resource, &fd, &family, &bound, &dual) != 0) RETURN_THROWS();
        if (quic_udp_set_policy(fd, family, IP_PKTINFO, IPV6_RECVPKTINFO, value, value) != 0) {
            if (EG(exception)) RETURN_THROWS();
            zend_throw_exception(spl_ce_RuntimeException, "Unable to configure UDP packet info.", 0);
            RETURN_THROWS();
        }
    }
#else
    zend_throw_exception(spl_ce_RuntimeException, "UDP packet info is unavailable on this platform.", 0);
    RETURN_THROWS();
#endif
}

PHP_METHOD(QuicEndpoint, receiveUdpPacketInfo)
{
    zval *resource;
    zend_bool allow_scoped = 0;
    ZEND_PARSE_PARAMETERS_START(1, 2)
        Z_PARAM_RESOURCE(resource)
        Z_PARAM_OPTIONAL
        Z_PARAM_BOOL(allow_scoped)
    ZEND_PARSE_PARAMETERS_END();
#if defined(__linux__) && defined(IP_PKTINFO) && defined(IPV6_RECVPKTINFO) && defined(IPV6_PKTINFO)
    {
        struct sockaddr_storage bound, remote, local;
        struct msghdr msg;
        struct iovec iov;
        struct cmsghdr *cmsg;
        union {
            struct cmsghdr alignment;
            unsigned char bytes[256];
        } control;
        uint8_t packet[H3_MAX_DATAGRAM_BYTES];
        char address[INET6_ADDRSTRLEN + 21], local_address[INET6_ADDRSTRLEN + 21];
        size_t address_len, local_len;
        int fd, family, dual, packet_family, found = 0;
        unsigned int ifindex = 0;
        ssize_t n;
        if (quic_pktinfo_bound(resource, &fd, &family, &bound, &dual) != 0) RETURN_THROWS();
        memset(&remote, 0, sizeof(remote));
        memset(&local, 0, sizeof(local));
        memset(&msg, 0, sizeof(msg));
        memset(&control, 0, sizeof(control));
        iov.iov_base = packet;
        iov.iov_len = sizeof(packet);
        msg.msg_name = &remote;
        msg.msg_namelen = sizeof(remote);
        msg.msg_iov = &iov;
        msg.msg_iovlen = 1;
        msg.msg_control = control.bytes;
        msg.msg_controllen = sizeof(control.bytes);
        n = recvmsg(fd, &msg, MSG_DONTWAIT);
        if (n < 0) {
            int error = errno;
            if (error == EAGAIN || error == EWOULDBLOCK || error == EINTR
                || quic_udp_path_error(error)) RETURN_NULL();
            zend_throw_exception_ex(spl_ce_RuntimeException, error, "UDP recvmsg failed (errno %d).", error);
            RETURN_THROWS();
        }
        if ((msg.msg_flags & (MSG_TRUNC | MSG_CTRUNC)) || (size_t)n > sizeof(packet)
            || remote.ss_family != family) RETURN_NULL();
        if (dual) quic_udp_unmap(&remote);
        if (!quic_pktinfo_concrete(&remote)) RETURN_NULL();
        packet_family = remote.ss_family;
        for (cmsg = CMSG_FIRSTHDR(&msg); cmsg != NULL; cmsg = CMSG_NXTHDR(&msg, cmsg)) {
            if (packet_family == AF_INET && cmsg->cmsg_level == IPPROTO_IP && cmsg->cmsg_type == IP_PKTINFO
                && cmsg->cmsg_len >= CMSG_LEN(sizeof(struct in_pktinfo))) {
                struct in_pktinfo info;
                struct sockaddr_in *v4 = (struct sockaddr_in *)&local;
                memcpy(&info, CMSG_DATA(cmsg), sizeof(info));
                /* Broadcast destination отличается от локального unicast source. */
                if (found || info.ipi_ifindex <= 0 || info.ipi_addr.s_addr != info.ipi_spec_dst.s_addr) RETURN_NULL();
                v4->sin_family = AF_INET;
                v4->sin_port = family == AF_INET ? ((struct sockaddr_in *)&bound)->sin_port
                    : ((struct sockaddr_in6 *)&bound)->sin6_port;
                /* ipi_addr — destination из IP header, не адрес интерфейса. */
                v4->sin_addr = info.ipi_addr;
                ifindex = (unsigned int)info.ipi_ifindex;
                found = 1;
            } else if (packet_family == AF_INET6 && cmsg->cmsg_level == IPPROTO_IPV6
                && cmsg->cmsg_type == IPV6_PKTINFO && cmsg->cmsg_len >= CMSG_LEN(sizeof(struct in6_pktinfo))) {
                struct in6_pktinfo info;
                struct sockaddr_in6 *v6 = (struct sockaddr_in6 *)&local;
                memcpy(&info, CMSG_DATA(cmsg), sizeof(info));
                if (found || info.ipi6_ifindex == 0) RETURN_NULL();
                v6->sin6_family = AF_INET6;
                v6->sin6_port = ((struct sockaddr_in6 *)&bound)->sin6_port;
                v6->sin6_addr = info.ipi6_addr;
                ifindex = info.ipi6_ifindex;
                if (IN6_IS_ADDR_LINKLOCAL(&v6->sin6_addr)) v6->sin6_scope_id = ifindex;
                if (quic_scope_id(&remote) && quic_scope_id(&remote) != ifindex) RETURN_NULL();
                found = 1;
            }
        }
        if (!found || ifindex > INT_MAX || !quic_pktinfo_source_allowed(&bound, &local, dual)
            || !quic_scopes_compatible(&local, &remote)
            || (!allow_scoped && (quic_scope_id(&local) || quic_scope_id(&remote)))) RETURN_NULL();
        address_len = h3_format_address(&remote, address, sizeof(address));
        local_len = h3_format_address(&local, local_address, sizeof(local_address));
        if (!address_len || !local_len) RETURN_NULL();
        array_init(return_value);
        add_assoc_stringl(return_value, "address", address, address_len);
        add_assoc_stringl(return_value, "datagram", (const char *)packet, (size_t)n);
        add_assoc_stringl(return_value, "local_address", local_address, local_len);
        add_assoc_long(return_value, "interface_index", (zend_long)ifindex);
    }
#else
    zend_throw_exception(spl_ce_RuntimeException, "UDP packet info is unavailable on this platform.", 0);
    RETURN_THROWS();
#endif
}

/* Явно выбираем source IP, а не маршрут по умолчанию. Port принадлежит
 * bound socket. ifindex=0 оставляет выбор интерфейса ядру. */
PHP_METHOD(QuicEndpoint, sendUdpPacketFrom)
{
    zval *resource;
    zend_string *address, *data, *local_text;
    zend_long ifindex = 0;
    zend_bool tolerate_path_errors = 0;
    ZEND_PARSE_PARAMETERS_START(4, 6)
        Z_PARAM_RESOURCE(resource)
        Z_PARAM_STR(address)
        Z_PARAM_STR(data)
        Z_PARAM_STR(local_text)
        Z_PARAM_OPTIONAL
        Z_PARAM_LONG(ifindex)
        Z_PARAM_BOOL(tolerate_path_errors)
    ZEND_PARSE_PARAMETERS_END();
#if defined(__linux__) && defined(IP_PKTINFO) && defined(IPV6_RECVPKTINFO) && defined(IPV6_PKTINFO)
    {
        struct sockaddr_storage bound, remote, local;
        socklen_t remote_len, local_len;
        struct msghdr msg;
        struct iovec iov;
        struct cmsghdr *cmsg;
        union {
            struct cmsghdr alignment;
            unsigned char bytes[256];
        } control;
        int fd, family, dual, packet_family;
        ssize_t sent;
        if (quic_pktinfo_bound(resource, &fd, &family, &bound, &dual) != 0) RETURN_THROWS();
        if (ifindex < 0 || ifindex > INT_MAX || ZSTR_LEN(data) > H3_MAX_DATAGRAM_BYTES
            || h3_parse_address(ZSTR_VAL(address), ZSTR_LEN(address), &remote, &remote_len) != 0
            || h3_parse_address(ZSTR_VAL(local_text), ZSTR_LEN(local_text), &local, &local_len) != 0
            || remote.ss_family != local.ss_family || !quic_pktinfo_concrete(&remote)
            || !quic_pktinfo_source_allowed(&bound, &local, dual)) {
            zend_value_error("Invalid UDP packet, source, destination or interface index.");
            RETURN_THROWS();
        }
        if (!quic_scopes_compatible(&remote, &local)
            || (ifindex && ((quic_scope_id(&remote) && quic_scope_id(&remote) != (uint32_t)ifindex)
                || (quic_scope_id(&local) && quic_scope_id(&local) != (uint32_t)ifindex)))) {
            zend_value_error("UDP scope and interface index differ.");
            RETURN_THROWS();
        }
        if (!ifindex) ifindex = quic_scope_id(&local) ? quic_scope_id(&local) : quic_scope_id(&remote);
        packet_family = remote.ss_family;
        if (dual && packet_family == AF_INET) {
            quic_udp_map(&remote);
            remote_len = sizeof(struct sockaddr_in6);
        }
        memset(&msg, 0, sizeof(msg));
        memset(&control, 0, sizeof(control));
        iov.iov_base = ZSTR_VAL(data);
        iov.iov_len = ZSTR_LEN(data);
        msg.msg_name = &remote;
        msg.msg_namelen = remote_len;
        msg.msg_iov = &iov;
        msg.msg_iovlen = 1;
        msg.msg_control = control.bytes;
        if (packet_family == AF_INET) {
            struct in_pktinfo info;
            msg.msg_controllen = CMSG_SPACE(sizeof(info));
            cmsg = CMSG_FIRSTHDR(&msg);
            cmsg->cmsg_level = IPPROTO_IP;
            cmsg->cmsg_type = IP_PKTINFO;
            cmsg->cmsg_len = CMSG_LEN(sizeof(info));
            memset(&info, 0, sizeof(info));
            info.ipi_spec_dst = ((struct sockaddr_in *)&local)->sin_addr;
            info.ipi_ifindex = (int)ifindex;
            memcpy(CMSG_DATA(cmsg), &info, sizeof(info));
        } else {
            struct in6_pktinfo info;
            msg.msg_controllen = CMSG_SPACE(sizeof(info));
            cmsg = CMSG_FIRSTHDR(&msg);
            cmsg->cmsg_level = IPPROTO_IPV6;
            cmsg->cmsg_type = IPV6_PKTINFO;
            cmsg->cmsg_len = CMSG_LEN(sizeof(info));
            memset(&info, 0, sizeof(info));
            info.ipi6_addr = ((struct sockaddr_in6 *)&local)->sin6_addr;
            info.ipi6_ifindex = (unsigned int)ifindex;
            memcpy(CMSG_DATA(cmsg), &info, sizeof(info));
        }
        sent = sendmsg(fd, &msg, MSG_DONTWAIT);
        if (sent < 0) {
            int error = errno;
            if (error == EAGAIN || error == EWOULDBLOCK || error == EINTR) RETURN_NULL();
            if (error == EMSGSIZE || (tolerate_path_errors && (quic_udp_path_error(error)
                || error == EADDRNOTAVAIL || error == ENODEV))) RETURN_FALSE;
            zend_throw_exception_ex(spl_ce_RuntimeException, error, "UDP sendmsg failed (errno %d).", error);
            RETURN_THROWS();
        }
        if ((size_t)sent != ZSTR_LEN(data)) {
            zend_throw_exception(spl_ce_RuntimeException, "Partial UDP packet write.", 0);
            RETURN_THROWS();
        }
        RETURN_LONG((zend_long)sent);
    }
#else
    zend_throw_exception(spl_ce_RuntimeException, "UDP packet info is unavailable on this platform.", 0);
    RETURN_THROWS();
#endif
}

/* Включение error queue меняет семантику recv/send UDP. Поэтому это
 * отдельная явная операция владельца сокета, не часть configurePmtuSocket. */
PHP_METHOD(QuicEndpoint, configureUdpErrorQueue)
{
    zval *resource;
    zend_bool enabled;
    int fd, family;
    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_RESOURCE(resource)
        Z_PARAM_BOOL(enabled)
    ZEND_PARSE_PARAMETERS_END();
    if (quic_udp_fd(resource, &fd, &family) != 0) RETURN_THROWS();
#if defined(__linux__) && defined(IP_RECVERR) && defined(IPV6_RECVERR)
    {
        int value = enabled ? 1 : 0;
        if (quic_udp_set_policy(fd, family, IP_RECVERR, IPV6_RECVERR, value, value) != 0) {
            if (EG(exception)) RETURN_THROWS();
            zend_throw_exception(spl_ce_RuntimeException, "Unable to configure UDP error queue.", 0);
            RETURN_THROWS();
        }
    }
#else
    zend_throw_exception(spl_ce_RuntimeException, "UDP error queue is unavailable on this platform.", 0);
    RETURN_THROWS();
#endif
}

PHP_METHOD(QuicEndpoint, pollUdpErrors)
{
    zval *resource;
    zend_long max_events = 32;
    int fd, family;
    ZEND_PARSE_PARAMETERS_START(1, 2)
        Z_PARAM_RESOURCE(resource)
        Z_PARAM_OPTIONAL
        Z_PARAM_LONG(max_events)
    ZEND_PARSE_PARAMETERS_END();
    if (max_events < 1 || max_events > 64) {
        zend_value_error("UDP error queue batch must contain 1..64 records.");
        RETURN_THROWS();
    }
    if (quic_udp_fd(resource, &fd, &family) != 0) RETURN_THROWS();
#if defined(__linux__) && defined(IP_RECVERR) && defined(IPV6_RECVERR) && defined(MSG_ERRQUEUE)
    array_init(return_value);
    for (zend_long i = 0; i < max_events; ++i) {
        struct sockaddr_storage remote;
        struct msghdr msg;
        struct iovec iov;
        struct cmsghdr *cmsg;
        struct sock_extended_err error;
        union {
            struct cmsghdr alignment;
            unsigned char bytes[512];
        } control;
        unsigned char quoted[1];
        char address[INET6_ADDRSTRLEN + 21];
        size_t address_len;
        ssize_t n;
        zend_bool found = 0, ptb = 0;
        zval item;
        memset(&remote, 0, sizeof(remote));
        memset(&msg, 0, sizeof(msg));
        memset(&control, 0, sizeof(control));
        memset(&error, 0, sizeof(error));
        iov.iov_base = quoted;
        iov.iov_len = sizeof(quoted);
        msg.msg_name = &remote;
        msg.msg_namelen = sizeof(remote);
        msg.msg_iov = &iov;
        msg.msg_iovlen = 1;
        msg.msg_control = control.bytes;
        msg.msg_controllen = sizeof(control.bytes);
        /* Не читаем обычные UDP datagram и не копируем quoted payload в PHP. */
        n = recvmsg(fd, &msg, MSG_ERRQUEUE | MSG_DONTWAIT | MSG_TRUNC);
        if (n < 0) {
            int code = errno;
            if (code == EAGAIN || code == EWOULDBLOCK) break;
            if (code == EINTR) continue;
            zend_throw_exception_ex(spl_ce_RuntimeException, code, "UDP error queue recvmsg failed (errno %d).", code);
            RETURN_THROWS();
        }
        if (msg.msg_flags & MSG_CTRUNC) continue;
        for (cmsg = CMSG_FIRSTHDR(&msg); cmsg != NULL; cmsg = CMSG_NXTHDR(&msg, cmsg)) {
            if (((cmsg->cmsg_level == IPPROTO_IP && cmsg->cmsg_type == IP_RECVERR)
                || (cmsg->cmsg_level == IPPROTO_IPV6 && cmsg->cmsg_type == IPV6_RECVERR))
                && cmsg->cmsg_len >= CMSG_LEN(sizeof(error))) {
                memcpy(&error, CMSG_DATA(cmsg), sizeof(error));
                found = 1;
                break;
            }
        }
        if (!found) continue;
        if (error.ee_errno == EMSGSIZE) {
            ptb = error.ee_origin == SO_EE_ORIGIN_LOCAL
                || (error.ee_origin == SO_EE_ORIGIN_ICMP && error.ee_type == ICMP_DEST_UNREACH
                    && error.ee_code == ICMP_FRAG_NEEDED)
                || (error.ee_origin == SO_EE_ORIGIN_ICMP6 && error.ee_type == ICMP6_PACKET_TOO_BIG
                    && error.ee_code == 0);
        }
        quic_udp_unmap(&remote);
        address_len = h3_format_address(&remote, address, sizeof(address));
        array_init(&item);
        if (address_len) add_assoc_stringl(&item, "address", address, address_len);
        else add_assoc_null(&item, "address");
        add_assoc_long(&item, "errno", (zend_long)error.ee_errno);
        add_assoc_long(&item, "origin", (zend_long)error.ee_origin);
        add_assoc_long(&item, "type", (zend_long)error.ee_type);
        add_assoc_long(&item, "code", (zend_long)error.ee_code);
        add_assoc_bool(&item, "packet_too_big", ptb);
        if (ptb && error.ee_info > 0) add_assoc_long(&item, "mtu", (zend_long)error.ee_info);
        else add_assoc_null(&item, "mtu");
        /* Это диагностическая подсказка, а не аутентифицированный QUIC ACK.
         * Не меняем PMTU, не закрываем connection и не ищем его только по IP. */
        add_next_index_zval(return_value, &item);
    }
#else
    zend_throw_exception(spl_ce_RuntimeException, "UDP error queue is unavailable on this platform.", 0);
    RETURN_THROWS();
#endif
}

/* Сначала validate, затем migrate. Вызывающая сторона обязана оставить
 * старый сокет открытым и направлять output по local_address. */
PHP_METHOD(QuicEndpoint, migrateLocalAddress)
{
    zend_long connection_id;
    zend_string *local_text;
    h3_endpoint *endpoint = Z_H3_ENDPOINT_P(ZEND_THIS);
    h3_connection *connection = endpoint->connections;
    struct sockaddr_storage local;
    socklen_t local_len;
    ngtcp2_path path;
    int rv;
    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_LONG(connection_id)
        Z_PARAM_STR(local_text)
    ZEND_PARSE_PARAMETERS_END();
    if (!endpoint->initialized || endpoint->local_is_server || !endpoint->client_migration || endpoint->draining) {
        zend_throw_exception(spl_ce_LogicException, "QUIC client migration is unavailable.", 0);
        RETURN_THROWS();
    }
    if (connection_id <= 0) RETURN_FALSE;
    connection = h3_find_id(endpoint, (uint64_t)connection_id);
    if (connection == NULL || !connection->connected || connection->closing || connection->pending_local_len)
        RETURN_FALSE;
    if (h3_parse_address(ZSTR_VAL(local_text), ZSTR_LEN(local_text), &local, &local_len) != 0
        || local.ss_family != connection->local.ss_family || quic_scope_id(&local)
        || (local.ss_family == AF_INET && ((struct sockaddr_in *)&local)->sin_addr.s_addr == INADDR_ANY)
        || (local.ss_family == AF_INET6 && IN6_IS_ADDR_UNSPECIFIED(&((struct sockaddr_in6 *)&local)->sin6_addr))) {
        zend_value_error("Migration requires a concrete local address in the same IP family.");
        RETURN_THROWS();
    }
    if (local_len == connection->local_len && memcmp(&connection->local, &local, local_len) == 0)
        RETURN_FALSE;
    memset(&path, 0, sizeof(path));
    path.local.addr = (struct sockaddr *)&local;
    path.local.addrlen = local_len;
    path.remote.addr = (struct sockaddr *)&connection->remote;
    path.remote.addrlen = connection->remote_len;
    rv = ngtcp2_conn_initiate_migration(connection->quic, &path, h3_now_ns());
    if (rv == NGTCP2_ERR_INVALID_STATE || rv == NGTCP2_ERR_CONN_ID_BLOCKED
        || rv == NGTCP2_ERR_INVALID_ARGUMENT) RETURN_FALSE;
    if (rv != 0) {
        h3_close_connection(endpoint, connection, "migration_error");
        zend_throw_exception(spl_ce_RuntimeException, "QUIC migration initialization failed.", 0);
        RETURN_THROWS();
    }
    connection->pending_local = local;
    connection->pending_local_len = local_len;
    h3_emit_packets(connection);
    if (connection->closing || atomic_load(&h3_random_failed)) {
        h3_close_connection(endpoint, connection, "migration_output_error");
        zend_throw_exception(spl_ce_RuntimeException, "QUIC migration output failed.", 0);
        RETURN_THROWS();
    }
    RETURN_TRUE;
}

PHP_METHOD(QuicEndpoint, routePacket)
{
    zend_string *datagram, *key, *accepting = NULL;
    zend_long count;
    int worker;
    ZEND_PARSE_PARAMETERS_START(3, 4)
        Z_PARAM_STR(datagram)
        Z_PARAM_STR(key)
        Z_PARAM_LONG(count)
        Z_PARAM_OPTIONAL
        Z_PARAM_STR_OR_NULL(accepting)
    ZEND_PARSE_PARAMETERS_END();
    if (ZSTR_LEN(key) != 32 || count < 1 || count > 65536) {
        zend_value_error("QUIC routing requires a 32-byte key and 1..65536 workers.");
        RETURN_THROWS();
    }
    if (accepting != NULL) {
        if (ZSTR_LEN(accepting) != (size_t)count) {
            zend_value_error("QUIC admission mask must contain one byte per worker.");
            RETURN_THROWS();
        }
        for (size_t i = 0; i < (size_t)count; ++i) {
            if ((unsigned char)ZSTR_VAL(accepting)[i] > 1) {
                zend_value_error("QUIC admission mask bytes must be 0 or 1.");
                RETURN_THROWS();
            }
        }
    }
    worker = quic_packet_worker((const uint8_t *)ZSTR_VAL(datagram), ZSTR_LEN(datagram),
                                (const uint8_t *)ZSTR_VAL(key), (size_t)count,
                                accepting != NULL ? (const uint8_t *)ZSTR_VAL(accepting) : NULL);
    if (worker < 0) RETURN_NULL();
    RETURN_LONG(worker);
}

PHP_METHOD(QuicEndpoint, supportsLocalAddressMetadata)
{
    ZEND_PARSE_PARAMETERS_NONE();
    RETURN_TRUE;
}

PHP_METHOD(QuicEndpoint, supportsPeerIpMigration)
{
    ZEND_PARSE_PARAMETERS_NONE();
    RETURN_TRUE;
}

PHP_METHOD(QuicEndpoint, supportsRebinding)
{
    ZEND_PARSE_PARAMETERS_NONE();
    RETURN_TRUE;
}

PHP_METHOD(QuicEndpoint, getPathMaxUdpPayloadSize)
{
    zend_long connection_id;
    h3_endpoint *endpoint = Z_H3_ENDPOINT_P(ZEND_THIS);
    h3_connection *connection;
    size_t size;
    const ngtcp2_transport_params *peer;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_LONG(connection_id)
    ZEND_PARSE_PARAMETERS_END();
    if (connection_id <= 0) RETURN_LONG(0);
    connection = h3_find_id(endpoint, (uint64_t)connection_id);
    if (connection == NULL || !connection->connected || connection->closing) RETURN_LONG(0);
    size = ngtcp2_conn_get_path_max_tx_udp_payload_size(connection->quic);
    peer = ngtcp2_conn_get_remote_transport_params(connection->quic);
    if (peer != NULL && peer->max_udp_payload_size < size)
        size = (size_t)peer->max_udp_payload_size;
    if (endpoint->max_tx_udp_payload_size < size) size = endpoint->max_tx_udp_payload_size;
    RETURN_LONG((zend_long)size);
}

PHP_METHOD(QuicEndpoint, getMaxDatagramSize)
{
    zend_long connection_id;
    h3_endpoint *endpoint = Z_H3_ENDPOINT_P(ZEND_THIS);
    h3_connection *connection;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_LONG(connection_id)
    ZEND_PARSE_PARAMETERS_END();
    if (connection_id <= 0) RETURN_LONG(0);
    connection = h3_find_id(endpoint, (uint64_t)connection_id);
    RETURN_LONG(connection != NULL ? (zend_long)quic_max_datagram_size(connection) : 0);
}

/* Не храним прикладной payload после вызова и не повторяем DATAGRAM.
 * false означает, что ngtcp2 не принял сообщение (например, congestion). */
static void quic_send_datagram(INTERNAL_FUNCTION_PARAMETERS, zend_long connection_id,
                               zend_string *data, zend_long datagram_id, zend_bool tracked)
{
    h3_endpoint *endpoint = Z_H3_ENDPOINT_P(ZEND_THIS);
    h3_connection *connection;
    uint8_t packet[H3_QUIC_DATAGRAM_CHUNK];
    ngtcp2_path_storage path;
    ngtcp2_pkt_info pi;
    ngtcp2_vec vec;
    ngtcp2_ssize n;
    size_t limit, path_size;
    int accepted = 0;
    if (connection_id <= 0) {
        zend_value_error("QUIC connection ID must be positive.");
        RETURN_THROWS();
    }
    connection = h3_find_id(endpoint, (uint64_t)connection_id);
    if (connection == NULL || !connection->connected || connection->closing) {
        zend_throw_exception(spl_ce_LogicException, "QUIC connection is unavailable.", 0);
        RETURN_THROWS();
    }
    if (tracked && (datagram_id <= 0 || (uint64_t)datagram_id <= connection->last_tracked_datagram_id)) {
        zend_value_error("Tracked QUIC DATAGRAM IDs must increase after each accepted message.");
        RETURN_THROWS();
    }
    limit = quic_max_datagram_size(connection);
    if (limit == 0) RETURN_FALSE;
    if (ZSTR_LEN(data) > limit) {
        zend_value_error("QUIC DATAGRAM payload exceeds the negotiated local limit.");
        RETURN_THROWS();
    }
    /* Не вызываем encoder, если готовый UDP пакет не поместится в очередь. */
    path_size = ngtcp2_conn_get_path_max_tx_udp_payload_size(connection->quic);
    if (path_size > endpoint->max_output_bytes - endpoint->output_bytes) RETURN_FALSE;
    ngtcp2_path_storage_zero(&path);
    memset(&pi, 0, sizeof(pi));
    vec.base = (uint8_t *)ZSTR_VAL(data);
    vec.len = ZSTR_LEN(data);
    n = ngtcp2_conn_writev_datagram(connection->quic, &path.path, &pi, packet, sizeof(packet),
        &accepted, NGTCP2_WRITE_DATAGRAM_FLAG_NONE, (uint64_t)datagram_id,
        vec.len ? &vec : NULL, vec.len ? 1 : 0, h3_now_ns());
    if (n == NGTCP2_ERR_INVALID_STATE || n == NGTCP2_ERR_INVALID_ARGUMENT) RETURN_FALSE;
    if (n < 0 || atomic_load(&h3_random_failed)) {
        h3_close_connection(endpoint, connection, "datagram_write_error");
        zend_throw_exception(spl_ce_RuntimeException, "QUIC DATAGRAM write failed.", 0);
        RETURN_THROWS();
    }
    if (n > 0) h3_output_enqueue(connection, &path.path, packet, (size_t)n);
    if (connection->closing) {
        h3_close_connection(endpoint, connection, "datagram_output_limit");
        zend_throw_exception(spl_ce_RuntimeException, "QUIC DATAGRAM output queue failed.", 0);
        RETURN_THROWS();
    }
    if (accepted && tracked) connection->last_tracked_datagram_id = (uint64_t)datagram_id;
    RETURN_BOOL(accepted != 0);
}

PHP_METHOD(QuicEndpoint, sendDatagram)
{
    zend_long connection_id;
    zend_string *data;
    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_LONG(connection_id)
        Z_PARAM_STR(data)
    ZEND_PARSE_PARAMETERS_END();
    quic_send_datagram(INTERNAL_FUNCTION_PARAM_PASSTHRU, connection_id, data, 0, 0);
}

PHP_METHOD(QuicEndpoint, sendTrackedDatagram)
{
    zend_long connection_id, datagram_id;
    zend_string *data;
    ZEND_PARSE_PARAMETERS_START(3, 3)
        Z_PARAM_LONG(connection_id)
        Z_PARAM_STR(data)
        Z_PARAM_LONG(datagram_id)
    ZEND_PARSE_PARAMETERS_END();
    quic_send_datagram(INTERNAL_FUNCTION_PARAM_PASSTHRU, connection_id, data, datagram_id, 1);
}

PHP_METHOD(QuicEndpoint, openStream)
{
    zend_long connection_id;
    zend_bool bidirectional = 1;
    h3_endpoint *endpoint = Z_H3_ENDPOINT_P(ZEND_THIS);
    h3_connection *connection;
    h3_stream *stream;
    int64_t stream_id;
    int rv;
    ZEND_PARSE_PARAMETERS_START(1, 2)
        Z_PARAM_LONG(connection_id)
        Z_PARAM_OPTIONAL
        Z_PARAM_BOOL(bidirectional)
    ZEND_PARSE_PARAMETERS_END();
    if (connection_id <= 0) {
        zend_value_error("QUIC connection ID must be positive.");
        RETURN_THROWS();
    }
    connection = h3_find_id(endpoint, (uint64_t)connection_id);
    if (connection == NULL || !connection->connected || connection->closing || endpoint->draining) {
        zend_throw_exception(spl_ce_LogicException, "QUIC connection is unavailable for new streams.", 0);
        RETURN_THROWS();
    }
    if (connection->streams_seen >= endpoint->max_streams * 2) {
        zend_throw_exception(spl_ce_LogicException, "QUIC lifetime stream limit exhausted.", 0);
        RETURN_THROWS();
    }
    rv = bidirectional
        ? ngtcp2_conn_open_bidi_stream(connection->quic, &stream_id, NULL)
        : ngtcp2_conn_open_uni_stream(connection->quic, &stream_id, NULL);
    if (rv == NGTCP2_ERR_STREAM_ID_BLOCKED) RETURN_NULL();
    if (rv != 0) {
        zend_throw_exception_ex(spl_ce_RuntimeException, 0, "Unable to open QUIC stream: %s.", ngtcp2_strerror(rv));
        RETURN_THROWS();
    }
    stream = ecalloc(1, sizeof(*stream));
    stream->id = stream_id;
    ZVAL_UNDEF(&stream->headers);
    ZVAL_UNDEF(&stream->trailers);
    stream->next = connection->streams;
    connection->streams = stream;
    connection->streams_seen++;
    RETURN_LONG((zend_long)stream_id);
}

/* Явное подтверждение чтения. Нельзя вернуть больше выданного кредита
 * или использовать один и тот же кредит повторно. */
PHP_METHOD(QuicEndpoint, consumeStream)
{
    zend_long connection_id, stream_id, bytes;
    h3_endpoint *endpoint = Z_H3_ENDPOINT_P(ZEND_THIS);
    h3_connection *connection;
    quic_receive_credit **link, *credit;
    ZEND_PARSE_PARAMETERS_START(3, 3)
        Z_PARAM_LONG(connection_id)
        Z_PARAM_LONG(stream_id)
        Z_PARAM_LONG(bytes)
    ZEND_PARSE_PARAMETERS_END();
    if (!endpoint->manual_receive_credit) {
        zend_throw_exception(spl_ce_LogicException, "Manual receive credit is disabled.", 0);
        RETURN_THROWS();
    }
    /* HTTP/3 DATA приходит только на локальных request bidi-потоках.
     * Запись кредита может пережить stream_close, но не connection_close. */
    if (connection_id <= 0 || !quic_stream_allows_receive(endpoint, stream_id) || bytes < 0
        || (!endpoint->raw_mode && (endpoint->local_is_server || (stream_id & 3) != 0))) {
        zend_value_error("Invalid QUIC receive credit.");
        RETURN_THROWS();
    }
    connection = h3_find_id(endpoint, (uint64_t)connection_id);
    if (connection == NULL || connection->closing) {
        zend_throw_exception(spl_ce_LogicException, "QUIC connection is unavailable.", 0);
        RETURN_THROWS();
    }
    if (bytes == 0) RETURN_NULL();
    link = &connection->raw_receive_credits;
    while (*link != NULL && (*link)->stream_id != stream_id) link = &(*link)->next;
    credit = *link;
    if (credit == NULL || (uint64_t)bytes > credit->bytes) {
        zend_value_error("Cannot consume more QUIC bytes than delivered.");
        RETURN_THROWS();
    }
    credit->bytes -= (size_t)bytes;
    connection->raw_delivered_bytes -= (size_t)bytes;
    endpoint->total_buffered_bytes -= (size_t)bytes;
    if (credit->bytes == 0) {
        *link = credit->next;
        efree(credit);
    }
    quic_return_receive_credit(connection, stream_id, (size_t)bytes);
    connection->raw_credit_changed = 0;
    if (!connection->closing) h3_emit_packets(connection);
    if (connection->closing) {
        h3_close_connection(endpoint, connection, "stream_credit_error");
        zend_throw_exception(spl_ce_RuntimeException, "QUIC receive credit error closed the connection.", 0);
        RETURN_THROWS();
    }
    RETURN_NULL();
}

/* Проверяем направление и режим до выделения памяти под новый блок. */
static h3_stream *quic_get_incremental_writer(h3_endpoint *endpoint, zend_long connection_id,
                                              zend_long stream_id, h3_connection **result)
{
    h3_connection *connection;
    h3_stream *stream;
    if (connection_id <= 0 || !quic_stream_allows_send(endpoint, stream_id)) {
        zend_value_error("QUIC stream does not permit local writes.");
        return NULL;
    }
    connection = h3_find_id(endpoint, (uint64_t)connection_id);
    stream = connection != NULL ? h3_stream_find(connection, (int64_t)stream_id) : NULL;
    if (stream == NULL || connection->closing || stream->response_submitted
        || stream->raw_fin_sent || stream->raw_write_cancelled) {
        zend_throw_exception(spl_ce_LogicException, "QUIC stream is unavailable for incremental write.", 0);
        return NULL;
    }
    *result = connection;
    return stream;
}

/* Единый расчёт доступной ёмкости для запроса readiness и записи. */
static size_t quic_writable_bytes(h3_connection *connection, h3_stream *stream)
{
    h3_endpoint *endpoint = connection->endpoint;
    size_t available = endpoint->max_body_bytes;
    if (connection->closing || !quic_stream_allows_send(endpoint, stream->id) || stream->response_submitted
        || stream->raw_fin_sent || stream->raw_finish_requested || stream->raw_write_cancelled
        || stream->response_body != NULL) return 0;
    if (available > endpoint->max_buffer_bytes - connection->buffered_bytes)
        available = endpoint->max_buffer_bytes - connection->buffered_bytes;
    if (available > H3_MAX_TOTAL_BUFFER_BYTES - endpoint->total_buffered_bytes)
        available = H3_MAX_TOTAL_BUFFER_BYTES - endpoint->total_buffered_bytes;
    if (available > UINT64_C(0x3fffffffffffffff) - stream->raw_send_base)
        available = (size_t)(UINT64_C(0x3fffffffffffffff) - stream->raw_send_base);
    return available;
}

PHP_METHOD(QuicEndpoint, getWritableBytes)
{
    zend_long connection_id, stream_id;
    h3_endpoint *endpoint = Z_H3_ENDPOINT_P(ZEND_THIS);
    h3_connection *connection;
    h3_stream *stream;
    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_LONG(connection_id)
        Z_PARAM_LONG(stream_id)
    ZEND_PARSE_PARAMETERS_END();
    if (connection_id <= 0 || stream_id < 0) RETURN_LONG(0);
    connection = h3_find_id(endpoint, (uint64_t)connection_id);
    stream = connection != NULL ? h3_stream_find(connection, stream_id) : NULL;
    RETURN_LONG(stream != NULL ? (zend_long)quic_writable_bytes(connection, stream) : 0);
}

PHP_METHOD(QuicEndpoint, abortConnection)
{
    zend_long connection_id, error_code = 0;
    h3_endpoint *endpoint = Z_H3_ENDPOINT_P(ZEND_THIS);
    h3_connection *connection;
    ZEND_PARSE_PARAMETERS_START(1, 2)
        Z_PARAM_LONG(connection_id)
        Z_PARAM_OPTIONAL
        Z_PARAM_LONG(error_code)
    ZEND_PARSE_PARAMETERS_END();
    if (connection_id <= 0 || error_code < 0 || (uint64_t)error_code > UINT64_C(0x3fffffffffffffff)) {
        zend_value_error("Invalid QUIC connection identifier or application error code.");
        RETURN_THROWS();
    }
    connection = h3_find_id(endpoint, (uint64_t)connection_id);
    if (connection == NULL) RETURN_NULL();
    connection->raw_close_error = (uint64_t)error_code;
    h3_close_connection(endpoint, connection, "local_abort");
    RETURN_NULL();
}

/* Один outstanding блок на поток. Непринятый хвост остаётся у приложения. */
PHP_METHOD(QuicEndpoint, writeStream)
{
    zend_long connection_id, stream_id;
    zend_string *data;
    h3_endpoint *endpoint = Z_H3_ENDPOINT_P(ZEND_THIS);
    h3_connection *connection;
    h3_stream *stream;
    size_t len, available;
    ZEND_PARSE_PARAMETERS_START(3, 3)
        Z_PARAM_LONG(connection_id)
        Z_PARAM_LONG(stream_id)
        Z_PARAM_STR(data)
    ZEND_PARSE_PARAMETERS_END();
    stream = quic_get_incremental_writer(endpoint, connection_id, stream_id, &connection);
    if (stream == NULL) RETURN_THROWS();
    if (stream->raw_finish_requested) {
        zend_throw_exception(spl_ce_LogicException, "QUIC stream FIN was already requested.", 0);
        RETURN_THROWS();
    }
    available = quic_writable_bytes(connection, stream);
    len = ZSTR_LEN(data) < available ? ZSTR_LEN(data) : available;
    if (len == 0) RETURN_LONG(0);
    stream->raw_incremental_write = 1;
    stream->response_body = emalloc(len);
    memcpy(stream->response_body, ZSTR_VAL(data), len);
    stream->response_len = len;
    stream->buffered_bytes += len;
    connection->buffered_bytes += len;
    endpoint->total_buffered_bytes += len;
    h3_emit_packets(connection);
    if (connection->closing) {
        h3_close_connection(endpoint, connection, "output_limit");
        zend_throw_exception(spl_ce_RuntimeException, "QUIC output error closed the connection.", 0);
        RETURN_THROWS();
    }
    RETURN_LONG((zend_long)len);
}

PHP_METHOD(QuicEndpoint, finishStream)
{
    zend_long connection_id, stream_id;
    h3_endpoint *endpoint = Z_H3_ENDPOINT_P(ZEND_THIS);
    h3_connection *connection;
    h3_stream *stream;
    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_LONG(connection_id)
        Z_PARAM_LONG(stream_id)
    ZEND_PARSE_PARAMETERS_END();
    stream = quic_get_incremental_writer(endpoint, connection_id, stream_id, &connection);
    if (stream == NULL) RETURN_THROWS();
    stream->raw_incremental_write = 1;
    stream->raw_finish_requested = 1;
    h3_emit_packets(connection);
    if (connection->closing) {
        h3_close_connection(endpoint, connection, "output_limit");
        zend_throw_exception(spl_ce_RuntimeException, "QUIC output error closed the connection.", 0);
        RETURN_THROWS();
    }
    RETURN_NULL();
}

/* Отмена направления не уничтожает противоположное направление и соединение. */
static void quic_cancel_direction(INTERNAL_FUNCTION_PARAMETERS, zend_bool write)
{
    zend_long connection_id, stream_id, error_code = 0;
    h3_endpoint *endpoint = Z_H3_ENDPOINT_P(ZEND_THIS);
    h3_connection *connection;
    h3_stream *stream;
    int rv;
    ZEND_PARSE_PARAMETERS_START(2, 3)
        Z_PARAM_LONG(connection_id)
        Z_PARAM_LONG(stream_id)
        Z_PARAM_OPTIONAL
        Z_PARAM_LONG(error_code)
    ZEND_PARSE_PARAMETERS_END();
    if (connection_id <= 0 || stream_id < 0 || error_code < 0
        || (uint64_t)error_code > UINT64_C(0x3fffffffffffffff)
        || (write ? !quic_stream_allows_send(endpoint, stream_id) : !quic_stream_allows_receive(endpoint, stream_id))) {
        zend_value_error("Invalid QUIC stream direction or application error code.");
        RETURN_THROWS();
    }
    connection = h3_find_id(endpoint, (uint64_t)connection_id);
    stream = connection != NULL ? h3_stream_find(connection, stream_id) : NULL;
    if (stream == NULL || connection->closing) {
        zend_throw_exception(spl_ce_LogicException, "QUIC stream is unavailable.", 0);
        RETURN_THROWS();
    }
    if (write) {
        if (stream->raw_write_cancelled) RETURN_NULL();
        stream->raw_write_cancelled = 1;
        rv = ngtcp2_conn_shutdown_stream_write(connection->quic, 0, stream_id, (uint64_t)error_code);
    } else {
        if (stream->raw_read_cancelled || stream->complete) RETURN_NULL();
        stream->raw_read_cancelled = 1;
        quic_discard_buffered_input(connection, stream);
        rv = ngtcp2_conn_shutdown_stream_read(connection->quic, 0, stream_id, (uint64_t)error_code);
    }
    /* shutdown может вызвать stream_close синхронно: stream больше не используем. */
    if (rv != 0) {
        h3_close_connection(endpoint, connection, "stream_cancel_error");
        zend_throw_exception_ex(spl_ce_RuntimeException, 0, "Unable to cancel QUIC stream: %s.", ngtcp2_strerror(rv));
        RETURN_THROWS();
    }
    h3_emit_packets(connection);
    if (connection->closing) {
        h3_close_connection(endpoint, connection, "output_limit");
        zend_throw_exception(spl_ce_RuntimeException, "QUIC output error closed the connection.", 0);
        RETURN_THROWS();
    }
    RETURN_NULL();
}

PHP_METHOD(QuicEndpoint, resetStream)
{
    quic_cancel_direction(INTERNAL_FUNCTION_PARAM_PASSTHRU, 1);
}

PHP_METHOD(QuicEndpoint, stopReceiving)
{
    quic_cancel_direction(INTERNAL_FUNCTION_PARAM_PASSTHRU, 0);
}

/* Однократная запись ограниченного блока и FIN на доступном направлении. */
PHP_METHOD(QuicEndpoint, submitStream)
{
    zend_long connection_id, stream_id;
    zend_string *data;
    h3_endpoint *endpoint = Z_H3_ENDPOINT_P(ZEND_THIS);
    h3_connection *connection;
    h3_stream *stream;
    size_t len;
    ZEND_PARSE_PARAMETERS_START(3, 3)
        Z_PARAM_LONG(connection_id)
        Z_PARAM_LONG(stream_id)
        Z_PARAM_STR(data)
    ZEND_PARSE_PARAMETERS_END();
    if (!endpoint->raw_mode || connection_id <= 0 || !quic_stream_allows_send(endpoint, stream_id)) {
        zend_value_error("QUIC stream does not permit local writes.");
        RETURN_THROWS();
    }
    connection = h3_find_id(endpoint, (uint64_t)connection_id);
    stream = connection != NULL ? h3_stream_find(connection, (int64_t)stream_id) : NULL;
    if (stream == NULL || connection->closing || stream->response_submitted || stream->raw_incremental_write
        || stream->raw_write_cancelled
        || (!quic_stream_is_local(endpoint, stream_id) && !stream->complete && !endpoint->streaming_receive && !stream->raw_read_cancelled)) {
        zend_throw_exception(spl_ce_LogicException, "QUIC stream is unavailable for a buffered write.", 0);
        RETURN_THROWS();
    }
    len = ZSTR_LEN(data);
    if (len > endpoint->max_body_bytes
        || len > endpoint->max_buffer_bytes - connection->buffered_bytes
        || len > H3_MAX_TOTAL_BUFFER_BYTES - endpoint->total_buffered_bytes) {
        zend_value_error("QUIC response exceeds the configured buffer limit.");
        RETURN_THROWS();
    }
    if (len != 0) {
        stream->response_body = emalloc(len);
        memcpy(stream->response_body, ZSTR_VAL(data), len);
    }
    stream->response_len = len;
    stream->response_submitted = 1;
    stream->buffered_bytes += len;
    connection->buffered_bytes += len;
    endpoint->total_buffered_bytes += len;
    h3_emit_packets(connection);
    if (connection->closing) {
        h3_close_connection(endpoint, connection, "output_limit");
        zend_throw_exception(spl_ce_RuntimeException, "QUIC output error closed the connection.", 0);
        RETURN_THROWS();
    }
    RETURN_NULL();
}

PHP_METHOD(Http3Endpoint, __construct)
{
    HashTable *options;
    h3_endpoint *endpoint = Z_H3_ENDPOINT_P(ZEND_THIS);
    zend_string *certificate = NULL;
    zend_string *private_key = NULL;
    zend_string *password = NULL;
    zend_string *raw_alpn = NULL;
    zend_string *ca_file = NULL;
    size_t client_mode = 0;
    zval *worker_key, *worker_id;
    size_t idle_timeout_ms;
    int rv;

    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_ARRAY_HT(options)
    ZEND_PARSE_PARAMETERS_END();

    if (endpoint->initialized) {
        zend_throw_exception(spl_ce_LogicException, "HTTP/3 endpoint is already initialized.", 0);
        RETURN_THROWS();
    }

    if (!h3_read_limit(options, "client", sizeof("client") - 1, &client_mode, 0, 0, 1)) goto failed;
    if (!endpoint->raw_mode && client_mode
        && zend_hash_str_exists(options, "alpn", sizeof("alpn") - 1)) {
        zend_value_error("HTTP/3 client ALPN is fixed to h3.");
        goto failed;
    }
    if (!endpoint->raw_mode) {
        /* Opt-in только для фиксированного server socket и unscoped пути.
         * TLS/HTTP state остаются в том же соединении. */
        if (!h3_read_limit(options, "allow_rebinding", sizeof("allow_rebinding") - 1,
                           &endpoint->allow_rebinding, 0, 0, 1)
            || !h3_read_limit(options, "allow_ip_migration", sizeof("allow_ip_migration") - 1,
                              &endpoint->allow_ip_migration, 0, 0, 1)
            || !h3_read_limit(options, "client_migration", sizeof("client_migration") - 1,
                              &endpoint->client_migration, 0, 0, 1)) goto failed;
        if ((endpoint->allow_ip_migration && !endpoint->allow_rebinding)
            || (client_mode && endpoint->allow_rebinding)
            || (!client_mode && endpoint->client_migration)) {
            zend_value_error("Invalid HTTP/3 migration role or option combination.");
            goto failed;
        }
        if (!h3_read_limit(options, "manual_response_credit", sizeof("manual_response_credit") - 1,
                           &endpoint->manual_receive_credit, 0, 0, 1)) goto failed;
        if (endpoint->manual_receive_credit && !client_mode) {
            zend_value_error("Manual HTTP/3 response credit requires client mode.");
            goto failed;
        }
        if (!client_mode && !h3_read_limit(options, "streaming_requests", sizeof("streaming_requests") - 1,
                                           &endpoint->streaming_requests, 0, 0, 1)) goto failed;
    }
    if (endpoint->raw_mode) {
        if (!h3_read_limit(options, "allow_rebinding", sizeof("allow_rebinding") - 1,
                           &endpoint->allow_rebinding, 0, 0, 1)) goto failed;
        if (!h3_read_limit(options, "allow_ip_migration", sizeof("allow_ip_migration") - 1,
                           &endpoint->allow_ip_migration, 0, 0, 1)) goto failed;
        if (endpoint->allow_ip_migration && !endpoint->allow_rebinding) {
            zend_value_error("allow_ip_migration requires allow_rebinding.");
            goto failed;
        }
        if (!h3_read_limit(options, "client_migration", sizeof("client_migration") - 1,
                           &endpoint->client_migration, 0, 0, 1)) goto failed;
        if (!h3_read_limit(options, "client_ipv6_scope", sizeof("client_ipv6_scope") - 1,
                           &endpoint->client_ipv6_scope, 0, 0, 1)) goto failed;
        if (endpoint->client_ipv6_scope && (!client_mode || endpoint->client_migration)) {
            zend_value_error("client_ipv6_scope requires fixed-path raw QUIC client mode.");
            goto failed;
        }
        if (!h3_read_limit(options, "local_address_metadata", sizeof("local_address_metadata") - 1,
                           &endpoint->local_address_metadata, 0, 0, 1)) goto failed;
        if (client_mode && endpoint->local_address_metadata) {
            zend_value_error("local_address_metadata requires raw QUIC server mode.");
            goto failed;
        }
        if (!client_mode && endpoint->client_migration) {
            zend_value_error("client_migration requires raw QUIC client mode.");
            goto failed;
        }
        if (client_mode && endpoint->allow_rebinding) {
            zend_value_error("allow_rebinding is a raw QUIC server option.");
            goto failed;
        }
        if (!h3_read_limit(options, "max_datagram_frame_size", sizeof("max_datagram_frame_size") - 1,
                           &endpoint->max_datagram_frame_size, 0, 0, QUIC_MAX_DATAGRAM_FRAME_SIZE)) goto failed;
        if (!h3_read_limit(options, "max_tx_udp_payload_size", sizeof("max_tx_udp_payload_size") - 1,
                           &endpoint->max_tx_udp_payload_size, QUIC_RAW_MAX_UDP_PAYLOAD, 1200, QUIC_RAW_MAX_UDP_PAYLOAD)
            || !h3_read_limit(options, "max_datagram_payload_size", sizeof("max_datagram_payload_size") - 1,
                              &endpoint->max_datagram_payload_size, QUIC_DEFAULT_DATAGRAM_PAYLOAD, 1, QUIC_MAX_DATAGRAM_PAYLOAD)
            || !h3_read_limit(options, "pmtud", sizeof("pmtud") - 1,
                              &endpoint->pmtud, 1, 0, 1)) goto failed;
        if (!h3_read_limit(options, "streaming_receive", sizeof("streaming_receive") - 1,
                           &endpoint->streaming_receive, 0, 0, 1)) goto failed;
        if (!h3_read_limit(options, "manual_receive_credit", sizeof("manual_receive_credit") - 1,
                           &endpoint->manual_receive_credit, 0, 0, 1)) goto failed;
        if (endpoint->manual_receive_credit && !endpoint->streaming_receive) {
            zend_value_error("Manual QUIC receive credit requires streaming_receive.");
            goto failed;
        }
        if (!h3_read_string(options, "alpn", sizeof("alpn") - 1, &raw_alpn, 1)) goto failed;
        if (ZSTR_LEN(raw_alpn) > 255 || zend_string_equals_literal(raw_alpn, "h3")
            || (ZSTR_LEN(raw_alpn) >= 3 && memcmp(ZSTR_VAL(raw_alpn), "h3-", 3) == 0)) {
            zend_value_error("QUIC ALPN must be 1..255 bytes and must not identify HTTP/3.");
            goto failed;
        }
    }

    worker_key = zend_hash_str_find(options, "worker_route_key", sizeof("worker_route_key") - 1);
    worker_id = zend_hash_str_find(options, "worker_id", sizeof("worker_id") - 1);
    if (worker_key != NULL || worker_id != NULL) {
        if (!endpoint->raw_mode || client_mode || worker_key == NULL || worker_id == NULL
            || Z_TYPE_P(worker_key) != IS_STRING || Z_STRLEN_P(worker_key) != 32
            || Z_TYPE_P(worker_id) != IS_LONG || Z_LVAL_P(worker_id) < 0 || Z_LVAL_P(worker_id) > 65535) {
            zend_value_error("QUIC worker routing requires a raw server, 32-byte key and worker_id 0..65535.");
            goto failed;
        }
        memcpy(endpoint->worker_route_key, Z_STRVAL_P(worker_key), 32);
        endpoint->worker_id = (size_t)Z_LVAL_P(worker_id);
        endpoint->worker_routing = 1;
    }

    endpoint->local_is_server = !client_mode;
    if (client_mode) {
        if (zend_hash_str_exists(options, "certificate", sizeof("certificate") - 1)
            || zend_hash_str_exists(options, "private_key", sizeof("private_key") - 1)
            || zend_hash_str_exists(options, "private_key_password", sizeof("private_key_password") - 1)) {
            zend_value_error("Client certificate authentication is not supported by this QUIC endpoint.");
            goto failed;
        }
        if (!h3_read_string(options, "ca_file", sizeof("ca_file") - 1, &ca_file, 0)) goto failed;
    } else if (!h3_read_string(options, "certificate", sizeof("certificate") - 1, &certificate, 1)
        || !h3_read_string(options, "private_key", sizeof("private_key") - 1, &private_key, 0)
        || !h3_read_string(options, "private_key_password", sizeof("private_key_password") - 1, &password, 0)) {
        goto failed;
    }

    if (!h3_read_limit(options, "max_connections", sizeof("max_connections") - 1,
                       &endpoint->max_connections, H3_DEFAULT_MAX_CONNECTIONS, 1, H3_MAX_CONNECTIONS)
        || !h3_read_limit(options, "max_half_open_connections", sizeof("max_half_open_connections") - 1,
                          &endpoint->max_half_open_connections, H3_DEFAULT_MAX_HALF_OPEN, 1, H3_MAX_CONNECTIONS)
        || !h3_read_limit(options, "max_streams", sizeof("max_streams") - 1,
                          &endpoint->max_streams, H3_DEFAULT_MAX_STREAMS, 1, H3_MAX_STREAMS)
        || !h3_read_limit(options, "max_header_bytes", sizeof("max_header_bytes") - 1,
                          &endpoint->max_header_bytes, H3_DEFAULT_MAX_HEADER_BYTES, 1024, H3_MAX_HEADER_BYTES)
        || !h3_read_limit(options, "max_header_count", sizeof("max_header_count") - 1,
                          &endpoint->max_header_count, H3_DEFAULT_MAX_HEADER_COUNT, 1, H3_MAX_HEADER_COUNT)
        || !h3_read_limit(options, "max_body_bytes", sizeof("max_body_bytes") - 1,
                          &endpoint->max_body_bytes, H3_DEFAULT_MAX_BODY_BYTES, 0, H3_MAX_BODY_BYTES)
        || !h3_read_limit(options, "max_buffer_bytes", sizeof("max_buffer_bytes") - 1,
                          &endpoint->max_buffer_bytes, H3_DEFAULT_MAX_BUFFER_BYTES, 1024, H3_MAX_BUFFER_BYTES)
        || !h3_read_limit(options, "idle_timeout_ms", sizeof("idle_timeout_ms") - 1,
                          &idle_timeout_ms, H3_DEFAULT_IDLE_TIMEOUT_MS, 1000, 24U * 60U * 60U * 1000U)
        || !h3_read_limit(options, "max_output_bytes", sizeof("max_output_bytes") - 1,
                          &endpoint->max_output_bytes, H3_DEFAULT_MAX_OUTPUT_BYTES, 1200, H3_MAX_OUTPUT_BYTES)) {
        goto failed;
    }
    endpoint->idle_timeout_ms = (uint64_t)idle_timeout_ms;
    /* Не генерируем пакет, заведомо превышающий весь output budget. */
    if (endpoint->raw_mode && endpoint->max_tx_udp_payload_size > endpoint->max_output_bytes)
        endpoint->max_tx_udp_payload_size = endpoint->max_output_bytes;

    if (gnutls_rnd(GNUTLS_RND_RANDOM, endpoint->reset_secret, sizeof(endpoint->reset_secret)) != 0) {
        zend_throw_exception(spl_ce_RuntimeException, "Unable to initialize HTTP/3 reset-token secret.", 0);
        goto failed;
    }
    if (gnutls_rnd(GNUTLS_RND_RANDOM, endpoint->retry_secret, sizeof(endpoint->retry_secret)) != 0) {
        zend_throw_exception(spl_ce_RuntimeException, "Unable to initialize HTTP/3 retry-token secret.", 0);
        goto failed;
    }

    if (!client_mode && gnutls_rnd(GNUTLS_RND_RANDOM, endpoint->routing_secret, sizeof(endpoint->routing_secret)) != 0) {
        zend_throw_exception(spl_ce_RuntimeException, "Unable to initialize QUIC routing secret.", 0);
        goto failed;
    }

    if (endpoint->max_half_open_connections > endpoint->max_connections) {
        zend_value_error("HTTP/3 max_half_open_connections cannot exceed max_connections.");
        goto failed;
    }

    if (!client_mode && private_key == NULL) {
        private_key = zend_string_copy(certificate);
    }

    rv = gnutls_certificate_allocate_credentials(&endpoint->credentials);
    if (rv < 0) {
        zend_throw_exception_ex(spl_ce_RuntimeException, 0,
                                "Unable to allocate HTTP/3 TLS credentials: %s.", gnutls_strerror(rv));
        goto failed;
    }
    if (client_mode) {
        rv = ca_file != NULL
            ? gnutls_certificate_set_x509_trust_file(endpoint->credentials, ZSTR_VAL(ca_file), GNUTLS_X509_FMT_PEM)
            : gnutls_certificate_set_x509_system_trust(endpoint->credentials);
        if (rv <= 0) {
            zend_throw_exception(spl_ce_RuntimeException, "Unable to load QUIC client trust anchors.", 0);
            goto failed;
        }
    } else {
    rv = gnutls_certificate_set_x509_key_file2(
        endpoint->credentials,
        ZSTR_VAL(certificate),
        ZSTR_VAL(private_key),
        GNUTLS_X509_FMT_PEM,
        password != NULL ? ZSTR_VAL(password) : NULL,
        0
    );
    if (rv < 0) {
        zend_throw_exception_ex(spl_ce_RuntimeException, 0,
                                "Unable to load HTTP/3 PEM certificate and private key: %s.", gnutls_strerror(rv));
        goto failed;
    }

    }
    endpoint->raw_alpn = raw_alpn;
    endpoint->initialized = 1;
    if (certificate != NULL) zend_string_release(certificate);
    if (private_key != NULL) zend_string_release(private_key);
    if (ca_file != NULL) zend_string_release(ca_file);
    if (password != NULL) {
        h3_string_wipe_release(password);
    }
    RETURN_NULL();

failed:
    if (endpoint->credentials != NULL) {
        gnutls_certificate_free_credentials(endpoint->credentials);
        endpoint->credentials = NULL;
    }
    if (raw_alpn != NULL) zend_string_release(raw_alpn);
    if (ca_file != NULL) zend_string_release(ca_file);
    if (certificate != NULL) zend_string_release(certificate);
    if (private_key != NULL) zend_string_release(private_key);
    if (password != NULL) h3_string_wipe_release(password);
    memset(endpoint->worker_route_key, 0, sizeof(endpoint->worker_route_key));
    endpoint->worker_routing = 0;
    RETURN_THROWS();
}

static const zend_function_entry h3_endpoint_methods[] = {
    PHP_ME(Http3Endpoint, __construct, arginfo_h3_construct, ZEND_ACC_PUBLIC)
    PHP_ME(Http3Endpoint, receive, arginfo_h3_receive, ZEND_ACC_PUBLIC)
    PHP_ME(Http3Endpoint, pollEvents, arginfo_h3_none, ZEND_ACC_PUBLIC)
    PHP_ME(Http3Endpoint, drainOutput, arginfo_h3_none, ZEND_ACC_PUBLIC)
    PHP_ME(Http3Endpoint, getRoutingStats, arginfo_h3_none, ZEND_ACC_PUBLIC)
    PHP_ME(Http3Endpoint, beginDrain, arginfo_h3_none, ZEND_ACC_PUBLIC)
    PHP_ME(Http3Endpoint, hasPendingDrain, arginfo_h3_none, ZEND_ACC_PUBLIC)
    PHP_ME(Http3Endpoint, nextTimeout, arginfo_h3_none, ZEND_ACC_PUBLIC)
    PHP_ME(Http3Endpoint, handleTimeout, arginfo_h3_none, ZEND_ACC_PUBLIC)
    PHP_ME(Http3Endpoint, closeConnection, arginfo_h3_close, ZEND_ACC_PUBLIC)
    PHP_ME(QuicEndpoint, connect, arginfo_quic_connect, ZEND_ACC_PUBLIC)
    PHP_ME(QuicEndpoint, migrateLocalAddress, arginfo_quic_migrate, ZEND_ACC_PUBLIC)
    PHP_ME(Http3Endpoint, submitRequest, arginfo_h3_request, ZEND_ACC_PUBLIC)
    PHP_ME(Http3Endpoint, cancelRequest, arginfo_h3_cancel_request, ZEND_ACC_PUBLIC)
    PHP_ME(Http3Endpoint, consumeRequestBody, arginfo_h3_consume_request, ZEND_ACC_PUBLIC)
    PHP_ME(Http3Endpoint, writeRequestBody, arginfo_h3_write_request, ZEND_ACC_PUBLIC)
    PHP_ME(Http3Endpoint, finishRequestBody, arginfo_h3_cancel_request, ZEND_ACC_PUBLIC)
    PHP_MALIAS(QuicEndpoint, consumeResponseBody, consumeStream, arginfo_quic_consume, ZEND_ACC_PUBLIC)
    PHP_ME(Http3Endpoint, submitResponse, arginfo_h3_response, ZEND_ACC_PUBLIC)
    PHP_ME(Http3Endpoint, writeResponseBody, arginfo_h3_write_request, ZEND_ACC_PUBLIC)
    PHP_ME(Http3Endpoint, finishResponse, arginfo_h3_finish_response, ZEND_ACC_PUBLIC)
    PHP_ME(Http3Endpoint, cancelResponse, arginfo_h3_cancel_request, ZEND_ACC_PUBLIC)
    PHP_FE_END
};

/* Общие transport методы используют тот же native ABI и ресурсную модель,
 * но HTTP submitResponse не доступен у raw QUIC endpoint. */
static const zend_function_entry quic_endpoint_methods[] = {
    PHP_ME(Http3Endpoint, __construct, arginfo_h3_construct, ZEND_ACC_PUBLIC)
    PHP_ME(Http3Endpoint, receive, arginfo_h3_receive, ZEND_ACC_PUBLIC)
    PHP_ME(Http3Endpoint, pollEvents, arginfo_h3_none, ZEND_ACC_PUBLIC)
    PHP_ME(Http3Endpoint, drainOutput, arginfo_h3_none, ZEND_ACC_PUBLIC)
    PHP_ME(Http3Endpoint, getRoutingStats, arginfo_h3_none, ZEND_ACC_PUBLIC)
    PHP_ME(Http3Endpoint, beginDrain, arginfo_h3_none, ZEND_ACC_PUBLIC)
    PHP_ME(Http3Endpoint, hasPendingDrain, arginfo_h3_none, ZEND_ACC_PUBLIC)
    PHP_ME(Http3Endpoint, nextTimeout, arginfo_h3_none, ZEND_ACC_PUBLIC)
    PHP_ME(Http3Endpoint, handleTimeout, arginfo_h3_none, ZEND_ACC_PUBLIC)
    PHP_ME(Http3Endpoint, closeConnection, arginfo_h3_close, ZEND_ACC_PUBLIC)
    PHP_ME(QuicEndpoint, connect, arginfo_quic_connect, ZEND_ACC_PUBLIC)
    PHP_ME(QuicEndpoint, migrateLocalAddress, arginfo_quic_migrate, ZEND_ACC_PUBLIC)
    PHP_ME(QuicEndpoint, getMaxDatagramSize, arginfo_h3_close, ZEND_ACC_PUBLIC)
    PHP_ME(QuicEndpoint, getPathMaxUdpPayloadSize, arginfo_h3_close, ZEND_ACC_PUBLIC)
    PHP_ME(QuicEndpoint, supportsRebinding, arginfo_h3_none, ZEND_ACC_PUBLIC | ZEND_ACC_STATIC)
    PHP_ME(QuicEndpoint, supportsPeerIpMigration, arginfo_h3_none, ZEND_ACC_PUBLIC | ZEND_ACC_STATIC)
    PHP_ME(QuicEndpoint, supportsLocalAddressMetadata, arginfo_h3_none, ZEND_ACC_PUBLIC | ZEND_ACC_STATIC)
    PHP_ME(QuicEndpoint, routePacket, arginfo_quic_route_packet, ZEND_ACC_PUBLIC | ZEND_ACC_STATIC)
    PHP_ME(QuicEndpoint, configurePmtuSocket, arginfo_quic_udp_socket, ZEND_ACC_PUBLIC | ZEND_ACC_STATIC)
    PHP_ME(QuicEndpoint, markBrokerSocketCloseOnExec, arginfo_quic_udp_socket, ZEND_ACC_PUBLIC | ZEND_ACC_STATIC)
    PHP_ME(QuicEndpoint, sendUdpPacket, arginfo_quic_udp_send, ZEND_ACC_PUBLIC | ZEND_ACC_STATIC)
    PHP_ME(QuicEndpoint, connectScopedUdpSocket, arginfo_quic_udp_connect_scoped, ZEND_ACC_PUBLIC | ZEND_ACC_STATIC)
    PHP_ME(QuicEndpoint, receiveUdpPacket, arginfo_quic_udp_socket, ZEND_ACC_PUBLIC | ZEND_ACC_STATIC)
    PHP_ME(QuicEndpoint, supportsUdpDualStack, arginfo_h3_none, ZEND_ACC_PUBLIC | ZEND_ACC_STATIC)
    PHP_ME(QuicEndpoint, configureUdpPacketInfo, arginfo_quic_udp_error_queue, ZEND_ACC_PUBLIC | ZEND_ACC_STATIC)
    PHP_ME(QuicEndpoint, receiveUdpPacketInfo, arginfo_quic_udp_pktinfo_receive, ZEND_ACC_PUBLIC | ZEND_ACC_STATIC)
    PHP_ME(QuicEndpoint, sendUdpPacketFrom, arginfo_quic_udp_send_from, ZEND_ACC_PUBLIC | ZEND_ACC_STATIC)
    PHP_ME(QuicEndpoint, configureUdpErrorQueue, arginfo_quic_udp_error_queue, ZEND_ACC_PUBLIC | ZEND_ACC_STATIC)
    PHP_ME(QuicEndpoint, pollUdpErrors, arginfo_quic_udp_poll_errors, ZEND_ACC_PUBLIC | ZEND_ACC_STATIC)
    PHP_ME(QuicEndpoint, sendDatagram, arginfo_quic_datagram, ZEND_ACC_PUBLIC)
    PHP_ME(QuicEndpoint, sendTrackedDatagram, arginfo_quic_tracked_datagram, ZEND_ACC_PUBLIC)
    PHP_ME(QuicEndpoint, openStream, arginfo_quic_open, ZEND_ACC_PUBLIC)
    PHP_ME(QuicEndpoint, submitStream, arginfo_quic_submit, ZEND_ACC_PUBLIC)
    PHP_ME(QuicEndpoint, writeStream, arginfo_quic_submit, ZEND_ACC_PUBLIC)
    PHP_ME(QuicEndpoint, finishStream, arginfo_quic_finish, ZEND_ACC_PUBLIC)
    PHP_ME(QuicEndpoint, resetStream, arginfo_quic_cancel, ZEND_ACC_PUBLIC)
    PHP_ME(QuicEndpoint, stopReceiving, arginfo_quic_cancel, ZEND_ACC_PUBLIC)
    PHP_ME(QuicEndpoint, consumeStream, arginfo_quic_consume, ZEND_ACC_PUBLIC)
    PHP_ME(QuicEndpoint, getWritableBytes, arginfo_quic_finish, ZEND_ACC_PUBLIC)
    PHP_ME(QuicEndpoint, abortConnection, arginfo_quic_abort, ZEND_ACC_PUBLIC)
    PHP_FE_END
};

static PHP_MINIT_FUNCTION(localzet_http3)
{
    zend_class_entry ce;
    if (gnutls_global_init() < 0) {
        return FAILURE;
    }
    INIT_NS_CLASS_ENTRY(ce, "Localzet\\Server\\Native", "Http3Endpoint", h3_endpoint_methods);
    h3_endpoint_ce = zend_register_internal_class(&ce);
    h3_endpoint_ce->create_object = h3_endpoint_create_object;
    memcpy(&h3_endpoint_handlers, zend_get_std_object_handlers(), sizeof(zend_object_handlers));
    h3_endpoint_handlers.offset = XtOffsetOf(h3_endpoint, std);
    h3_endpoint_handlers.free_obj = h3_endpoint_free_object;
    h3_endpoint_handlers.clone_obj = NULL;
    INIT_NS_CLASS_ENTRY(ce, "Localzet\\Server\\Native", "QuicEndpoint", quic_endpoint_methods);
    quic_endpoint_ce = zend_register_internal_class(&ce);
    quic_endpoint_ce->ce_flags |= ZEND_ACC_FINAL;
    quic_endpoint_ce->create_object = h3_endpoint_create_object;
    return SUCCESS;
}

static PHP_MSHUTDOWN_FUNCTION(localzet_http3)
{
    gnutls_global_deinit();
    return SUCCESS;
}

PHP_MINFO_FUNCTION(localzet_http3)
{
    php_info_print_table_start();
    php_info_print_table_row(2, "Localzet HTTP/3 support", "enabled");
    php_info_print_table_row(2, "QUIC backend", "ngtcp2");
    php_info_print_table_row(2, "HTTP/3 backend", "nghttp3");
    php_info_print_table_row(2, "TLS backend", "GnuTLS");
    php_info_print_table_end();
}

zend_module_entry localzet_http3_module_entry = {
    STANDARD_MODULE_HEADER,
    "localzet_http3",
    NULL,
    PHP_MINIT(localzet_http3),
    PHP_MSHUTDOWN(localzet_http3),
    NULL,
    NULL,
    PHP_MINFO(localzet_http3),
    PHP_LOCALZET_HTTP3_VERSION,
    STANDARD_MODULE_PROPERTIES
};

#ifdef COMPILE_DL_LOCALZET_HTTP3
# ifdef ZTS
ZEND_TSRMLS_CACHE_DEFINE()
# endif
ZEND_GET_MODULE(localzet_http3)
#endif
