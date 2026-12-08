"""Проверка PHP transport contracts через независимый QUIC-клиент."""
import asyncio
import ssl
import sys
from pathlib import Path

from aioquic.asyncio import connect
from aioquic.quic.configuration import QuicConfiguration


async def run(address, trace):
    host, port = address.rsplit(":", 1)
    config = QuicConfiguration(
        is_client=True, alpn_protocols=["localzet-php-test/1"], verify_mode=ssl.CERT_NONE
    )
    async with connect(host, int(port), configuration=config) as client:
        async def echo(payload):
            reader, writer = await client.create_stream()
            writer.write(payload)
            writer.write_eof()
            answer = await asyncio.wait_for(reader.read(), 15)
            assert answer == payload, (len(answer), len(payload))

        await asyncio.gather(echo(bytes(range(256)) * 512), echo(b"other-stream" * 2048), echo(b""))
        assert sum(map(int, Path(trace).read_text().splitlines())) == 131072 + 12 * 2048
    print("PHP_QUIC_MULTIPLEXED_STREAMS=ok")


asyncio.run(asyncio.wait_for(run(sys.argv[1], sys.argv[2]), 30))
