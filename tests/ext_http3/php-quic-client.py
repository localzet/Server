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
            stream_id = writer.get_extra_info("stream_id")
            answer = bytearray()
            while True:
                try:
                    chunk = await asyncio.wait_for(reader.read(8192), 5)
                except TimeoutError as exc:
                    raise AssertionError(f"stream {stream_id}: received {len(answer)}/{len(payload)} bytes; missing data or FIN") from exc
                if not chunk:
                    break
                answer.extend(chunk)
            assert answer == payload, (stream_id, len(answer), len(payload))
            return stream_id, len(payload)

        expected = dict(await asyncio.gather(echo(bytes(range(256)) * 512), echo(b"other-stream" * 2048), echo(b"")))
        reads = dict.fromkeys(expected, 0)
        writes = dict.fromkeys(expected, 0)
        finished = []
        for line in Path(trace).read_text().splitlines():
            kind, stream_id, *rest = line.split()
            stream_id = int(stream_id)
            if kind == "read":
                reads[stream_id] += int(rest[0])
            elif kind == "write":
                writes[stream_id] += int(rest[0])
            elif kind == "finish":
                finished.append(stream_id)
        assert reads == expected and writes == expected, (reads, writes, expected)
        assert sorted(finished) == sorted(expected), (finished, expected)
    print("PHP_QUIC_MULTIPLEXED_STREAMS=ok")


asyncio.run(asyncio.wait_for(run(sys.argv[1], sys.argv[2]), 30))
