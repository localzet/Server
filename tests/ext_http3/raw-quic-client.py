"""Независимый клиент aioquic, без HTTP/3."""
import asyncio
import hashlib
import json
import ssl
import sys
from pathlib import Path

from aioquic.asyncio import QuicConnectionProtocol, connect
from aioquic.quic.configuration import QuicConfiguration
from aioquic.quic.events import StreamDataReceived


class ServerStreamClient(QuicConnectionProtocol):
    def __init__(self, *args, **kwargs):
        super().__init__(*args, **kwargs)
        self.server_streams = {}
        self.server_finished = set()

    def quic_event_received(self, event):
        if isinstance(event, StreamDataReceived) and event.stream_id & 1:
            stream_id = event.stream_id
            self.server_streams[stream_id] = self.server_streams.get(stream_id, b"") + event.data
            if event.end_stream:
                self.server_finished.add(stream_id)
                if stream_id & 3 == 1:
                    self._quic.send_stream_data(stream_id, b"client-bidi-reply", end_stream=True)
                    self.transmit()
            return
        super().quic_event_received(event)


async def run(address, trace):
    host, port = address.rsplit(":", 1)
    config = QuicConfiguration(
        is_client=True,
        alpn_protocols=["localzet-raw-test/1"],
        verify_mode=ssl.CERT_NONE,  # Только временный сертификат тестового стенда.
    )
    async with connect(host, int(port), configuration=config, create_protocol=ServerStreamClient) as client:
        async def echo(payload):
            reader, writer = await client.create_stream()
            writer.write(payload)
            writer.write_eof()
            answer = await asyncio.wait_for(reader.read(), 10)
            assert answer == payload, (len(answer), len(payload))

        await echo(b"")
        await echo(bytes(range(256)) * 1024)
        await asyncio.gather(*(echo(bytes([i]) * (8192 + i)) for i in range(8)))
        _, uni_writer = await client.create_stream(is_unidirectional=True)
        uni_payload = b"unidirectional\x00test"
        uni_writer.write(uni_payload)
        uni_writer.write_eof()
        for _ in range(100):
            await asyncio.sleep(0.02)
            events = [json.loads(line) for line in Path(trace).read_text().splitlines()]
            if any(not e["bidirectional"] and e["sha256"] == hashlib.sha256(uni_payload).hexdigest() for e in events):
                break
        else:
            raise AssertionError("unidirectional stream missing")
        assert len([e for e in events if e["bidirectional"]]) == 10, events
        assert len({e["id"] for e in events}) == 11, events
        await echo(b"open-server-streams")
        for _ in range(150):
            await asyncio.sleep(0.02)
            events = [json.loads(line) for line in Path(trace).read_text().splitlines()]
            reply = any(
                e["id"] & 3 == 1 and e["sha256"] == hashlib.sha256(b"client-bidi-reply").hexdigest()
                for e in events
            )
            if len(client.server_finished) == 2 and reply:
                break
        else:
            raise AssertionError("server initiated streams did not finish")
        assert client.server_streams == {1: b"server-bidi\x00", 3: b"server-uni\x00"}, client.server_streams
    print("NATIVE_RAW_QUIC_BUFFERED_STREAMS=ok")
    print("NATIVE_RAW_QUIC_SERVER_INITIATED_STREAMS=ok")


asyncio.run(asyncio.wait_for(run(sys.argv[1], sys.argv[2]), 30))
