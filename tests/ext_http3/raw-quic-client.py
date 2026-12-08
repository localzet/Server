"""Независимый клиент aioquic, без HTTP/3."""
import asyncio
import hashlib
import json
import ssl
import sys
from pathlib import Path

from aioquic.asyncio import connect
from aioquic.quic.configuration import QuicConfiguration


async def run(address, trace):
    host, port = address.rsplit(":", 1)
    config = QuicConfiguration(
        is_client=True,
        alpn_protocols=["localzet-raw-test/1"],
        verify_mode=ssl.CERT_NONE,  # Только временный сертификат тестового стенда.
    )
    async with connect(host, int(port), configuration=config) as client:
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
    print("NATIVE_RAW_QUIC_BUFFERED_STREAMS=ok")


asyncio.run(asyncio.wait_for(run(sys.argv[1], sys.argv[2]), 30))
