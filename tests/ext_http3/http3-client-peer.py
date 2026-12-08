"""Независимый HTTP/3 peer для проверки TLS и control/QPACK handshake."""
import asyncio
import sys
from pathlib import Path

from aioquic.asyncio import QuicConnectionProtocol, serve
from aioquic.h3.connection import H3Connection
from aioquic.h3.events import HeadersReceived, DataReceived
from aioquic.quic.configuration import QuicConfiguration
from aioquic.quic.events import ProtocolNegotiated


async def run(certificate, key, ready, settings):
    class Http3Protocol(QuicConnectionProtocol):
        def __init__(self, *args, **kwargs):
            super().__init__(*args, **kwargs)
            self.http = None
            self.requests = {}

        def quic_event_received(self, event):
            if isinstance(event, ProtocolNegotiated) and event.alpn_protocol == "h3":
                self.http = H3Connection(self._quic)
            if self.http is not None:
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
                self.http.send_headers(stream_id, [(b":status", b"103"), (b"link", b"</hint>; rel=preload")])
                self.http.send_headers(stream_id, [(b":status", b"200"), (b"content-length", str(len(body)).encode()), (b"set-cookie", b"a=1"), (b"set-cookie", b"b=2")])
                self.http.send_data(stream_id, bytes(body))
                self.http.send_headers(stream_id, [(b"x-trailer", b"done")], end_stream=True)
            elif path == b"/get":
                self.http.send_headers(stream_id, [(b":status", b"200"), (b"content-length", b"2")])
                self.http.send_data(stream_id, b"ok", end_stream=True)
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
