"""Независимый QUIC-сервер для проверки исходящего native handshake."""
import asyncio
import sys
from pathlib import Path

from aioquic.asyncio import QuicConnectionProtocol, serve
from aioquic.quic.configuration import QuicConfiguration
from aioquic.quic.events import DatagramFrameReceived, StreamDataReceived


class EchoProtocol(QuicConnectionProtocol):
    def quic_event_received(self, event):
        if isinstance(event, DatagramFrameReceived):
            self._quic.send_datagram_frame(event.data)
            self.transmit()
        elif isinstance(event, StreamDataReceived) and event.stream_id & 2 == 0:
            self._quic.send_stream_data(event.stream_id, event.data, end_stream=event.end_stream)
            self.transmit()


async def run(certificate, key, ready):
    config = QuicConfiguration(is_client=False, alpn_protocols=["localzet-native-client/1"], max_datagram_frame_size=1452, max_datagram_size=1452)
    config.load_cert_chain(certificate, key)
    # Обязательный Retry проверяет повторную установку initial keys.
    server = await serve("127.0.0.1", 0, configuration=config, create_protocol=EchoProtocol, retry=True)
    port = server._transport.get_extra_info("sockname")[1]
    Path(ready).write_text(f"127.0.0.1:{port}")
    try:
        await asyncio.Event().wait()
    finally:
        server.close()


asyncio.run(run(*sys.argv[1:]))
