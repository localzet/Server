"""Независимый HTTP/3 peer для проверки TLS и control/QPACK handshake."""
import asyncio
import sys
from pathlib import Path

from aioquic.asyncio import QuicConnectionProtocol, serve
from aioquic.h3.connection import H3Connection
from aioquic.quic.configuration import QuicConfiguration
from aioquic.quic.events import ProtocolNegotiated


async def run(certificate, key, ready, settings):
    class Http3Protocol(QuicConnectionProtocol):
        def __init__(self, *args, **kwargs):
            super().__init__(*args, **kwargs)
            self.http = None

        def quic_event_received(self, event):
            if isinstance(event, ProtocolNegotiated) and event.alpn_protocol == "h3":
                self.http = H3Connection(self._quic)
            if self.http is not None:
                self.http.handle_event(event)
                if self.http.received_settings is not None:
                    Path(settings).write_text("ok")
                self.transmit()

    config = QuicConfiguration(is_client=False, alpn_protocols=["h3"])
    config.load_cert_chain(certificate, key)
    server = await serve("127.0.0.1", 0, configuration=config, create_protocol=Http3Protocol, retry=True)
    Path(ready).write_text(f"127.0.0.1:{server._transport.get_extra_info('sockname')[1]}")
    try:
        await asyncio.Event().wait()
    finally:
        server.close()


asyncio.run(run(*sys.argv[1:]))
