"""Независимый HTTP/3 peer для проверки TLS и control/QPACK handshake."""
import asyncio
import hashlib
import sys
from pathlib import Path

from aioquic.asyncio import QuicConnectionProtocol, serve
from aioquic.buffer import encode_uint_var
from aioquic.h3.connection import FrameType, H3Connection, encode_frame
from aioquic.h3.events import HeadersReceived, DataReceived
from aioquic.quic.configuration import QuicConfiguration
from aioquic.quic.events import ProtocolNegotiated, StopSendingReceived


async def run(certificate, key, ready, settings):
    class Http3Protocol(QuicConnectionProtocol):
        def __init__(self, *args, **kwargs):
            super().__init__(*args, **kwargs)
            self.http = None
            self.requests = {}
            self.cancel_observed = False
            self.waiting_for_cancel = []

        def quic_event_received(self, event):
            if isinstance(event, ProtocolNegotiated) and event.alpn_protocol == "h3":
                self.http = H3Connection(self._quic)
            if self.http is not None:
                if isinstance(event, StopSendingReceived) and event.error_code == 0x10c:
                    self.cancel_observed = True
                    # Независимый peer отвечает на другой запрос только после
                    # получения реального STOP_SENDING / H3_REQUEST_CANCELLED.
                    for stream_id in self.waiting_for_cancel:
                        self.respond_ok(stream_id)
                    self.waiting_for_cancel.clear()
                for http_event in self.http.handle_event(event):
                    if isinstance(http_event, HeadersReceived):
                        self.requests[http_event.stream_id] = (dict(http_event.headers), bytearray())
                        if http_event.stream_ended:
                            self.respond(http_event.stream_id)
                    elif isinstance(http_event, DataReceived):
                        self.requests[http_event.stream_id][1].extend(http_event.data)
                        if http_event.stream_ended:
                            self.respond(http_event.stream_id)
                if self.http.received_settings is not None:
                    Path(settings).write_text("ok")
                self.transmit()

        def respond_ok(self, stream_id):
            self.http.send_headers(stream_id, [(b":status", b"200"), (b"content-length", b"2")])
            self.http.send_data(stream_id, b"ok", end_stream=True)

        def respond(self, stream_id):
            headers, body = self.requests.pop(stream_id)
            path = headers[b":path"]
            if path == b"/head":
                self.http.send_headers(stream_id, [(b":status", b"200"), (b"content-length", b"9999999")], end_stream=True)
            elif path == b"/empty":
                self.http.send_headers(stream_id, [(b":status", b"204")], end_stream=True)
            elif path == b"/cached":
                self.http.send_headers(stream_id, [(b":status", b"304"), (b"content-length", b"9999999")], end_stream=True)
            elif path == b"/echo":
                # aioquic 1.2 считает вторую секцию HEADERS трейлерами,
                # даже после 1xx. Формируем корректную промежуточную секцию
                # через QPACK и HEADERS frame, не меняя state финального ответа.
                hint = self.http._encode_headers(
                    stream_id, [(b":status", b"103"), (b"link", b"</hint>; rel=preload")]
                )
                self._quic.send_stream_data(stream_id, encode_frame(FrameType.HEADERS, hint), end_stream=False)
                self.http.send_headers(stream_id, [(b":status", b"200"), (b"content-length", str(len(body)).encode()), (b"set-cookie", b"a=1"), (b"set-cookie", b"b=2")])
                self.http.send_data(stream_id, bytes(body), end_stream=False)
                self.http.send_headers(stream_id, [(b"x-trailer", b"done")], end_stream=True)
            elif path == b"/download":
                data = b"0123456789abcdef\x00" * 4096
                self.http.send_headers(stream_id, [(b":status", b"200"), (b"content-length", str(len(data)).encode()), (b"x-stream", b"yes")])
                self.http.send_data(stream_id, data, end_stream=False)
                self.http.send_headers(stream_id, [(b"x-trailer", b"done")], end_stream=True)
            elif path == b"/upload-digest":
                digest = hashlib.sha256(body).hexdigest().encode()
                self.http.send_headers(stream_id, [(b":status", b"200"), (b"content-length", str(len(digest)).encode())])
                self.http.send_data(stream_id, digest, end_stream=True)
            elif path == b"/goaway":
                # Двухфазный GOAWAY по RFC 9114: сначала shutdown notice,
                # затем исключаем следующий request stream, оставляя текущий.
                control = self.http._local_control_stream_id
                self._quic.send_stream_data(control, encode_frame(FrameType.GOAWAY, encode_uint_var((1 << 62) - 4)))
                self._quic.send_stream_data(control, encode_frame(FrameType.GOAWAY, encode_uint_var(stream_id + 4)))
                # Ответ принятому запросу приходит после GOAWAY.
                def finish():
                    self.respond_ok(stream_id)
                    self.transmit()
                asyncio.get_running_loop().call_later(0.1, finish)
            elif path == b"/stall":
                # Проверяем deadline приложения без искусственной задержки loop.
                return
            elif path == b"/after-cancel":
                if self.cancel_observed:
                    self.respond_ok(stream_id)
                else:
                    self.waiting_for_cancel.append(stream_id)
            elif path == b"/get":
                self.respond_ok(stream_id)
            else:
                self.http.send_headers(stream_id, [(b":status", b"404")], end_stream=True)

    config = QuicConfiguration(is_client=False, alpn_protocols=["h3"])
    config.load_cert_chain(certificate, key)
    server = await serve("127.0.0.1", 0, configuration=config, create_protocol=Http3Protocol, retry=True)
    Path(ready).write_text(f"127.0.0.1:{server._transport.get_extra_info('sockname')[1]}")
    try:
        await asyncio.Event().wait()
    finally:
        server.close()


asyncio.run(run(*sys.argv[1:]))
