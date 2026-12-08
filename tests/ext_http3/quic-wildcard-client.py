"""Проверка двух локальных IP на одном raw QUIC listener."""
import asyncio
import ssl
import sys
from pathlib import Path

from aioquic.asyncio import connect, QuicConnectionProtocol
from aioquic.quic.configuration import QuicConfiguration


async def run(address, trace):
    port = int(address.rsplit(":", 1)[1])
    ipv6 = address.startswith("[")
    hosts = ("::1",) if ipv6 else ("127.0.0.1", "127.0.0.2")

    async def echo(host, index):
        observed = []

        class SourceCheckingProtocol(QuicConnectionProtocol):
            def datagram_received(self, data, addr):
                # aioquic может использовать IPv4-mapped IPv6 UDP socket.
                actual = addr[0].removeprefix("::ffff:")
                observed.append((actual, addr[1]))
                super().datagram_received(data, addr)

        config = QuicConfiguration(is_client=True, alpn_protocols=["localzet-php-test/1"], verify_mode=ssl.CERT_NONE)
        async with connect(host, port, configuration=config, create_protocol=SourceCheckingProtocol) as client:
            reader, writer = await client.create_stream()
            data = f"{host}:{index}".encode()
            writer.write(data)
            assert await asyncio.wait_for(reader.readexactly(len(data)), 4) == data
            writer.write(b"\x00tail")
            writer.write_eof()
            assert await asyncio.wait_for(reader.read(), 4) == b"\x00tail"
        assert observed and all(source == (host, port) for source in observed), observed

    await asyncio.gather(*(echo(host, i) for host in hosts for i in range(4)))
    local = Path(trace + ".local").read_text().splitlines()
    expected = [f"[{host}]:{port}" if ipv6 else f"{host}:{port}" for host in hosts for _ in range(4)]
    assert sorted(local) == sorted(expected), local
    print("SERVER_QUIC_WILDCARD_SOURCE_SYMMETRY=ok")
    print("SERVER_QUIC_WILDCARD_LOCAL_ADDRESS=ok")
    if ipv6:
        print("SERVER_QUIC_WILDCARD_IPV6=ok")


asyncio.run(asyncio.wait_for(run(sys.argv[1], sys.argv[2]), 15))
