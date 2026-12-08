"""Независимые TLS-клиенты через один UDP broker и два реальных процесса."""
import asyncio
import ssl
import sys
from pathlib import Path

from aioquic.asyncio import connect
from aioquic.quic.configuration import QuicConfiguration


async def run(address, trace):
    host, port = address.rsplit(":", 1)

    async def echo(index):
        config = QuicConfiguration(is_client=True, alpn_protocols=["localzet-php-test/1"], verify_mode=ssl.CERT_NONE)
        async with connect(host, int(port), configuration=config) as client:
            reader, writer = await client.create_stream()
            data = ("worker-%d" % index).encode()
            writer.write(data)
            writer.write_eof()
            assert await asyncio.wait_for(reader.read(), 5) == data

    await asyncio.gather(*(echo(i) for i in range(24)))
    records = [line.split() for line in Path(trace).read_text().splitlines() if line.startswith("connect ")]
    assert len(records) == 24
    assert {row[1] for row in records} == {"0", "1"}
    assert len({row[2] for row in records}) == 2
    print("QUIC_IPC_REAL_WORKERS=ok")


asyncio.run(asyncio.wait_for(run(sys.argv[1], sys.argv[2]), 20))
