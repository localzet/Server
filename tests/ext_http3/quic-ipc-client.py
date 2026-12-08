"""Независимые TLS-клиенты через один UDP broker и два реальных процесса."""
import asyncio
import os
import ssl
import sys
from pathlib import Path

from aioquic.asyncio import connect, QuicConnectionProtocol
from aioquic.quic.configuration import QuicConfiguration


async def run(address, trace):
    host, port = address.rsplit(":", 1)
    host = host.strip("[]")
    dual = os.environ.get("LOCALZET_QUIC_BROKER_WILDCARD") == "dual"
    hosts = ("127.0.0.1", "::1", "127.0.0.2") if dual else (("127.0.0.1", "127.0.0.2") if host == "0.0.0.0" else (("::1",) if host == "::" else (host,)))

    async def echo(index):
        target = hosts[index % len(hosts)]
        observed = []

        class SourceCheckingProtocol(QuicConnectionProtocol):
            def datagram_received(self, data, addr):
                observed.append((addr[0].removeprefix('::ffff:'), addr[1]))
                super().datagram_received(data, addr)
        config = QuicConfiguration(is_client=True, alpn_protocols=["localzet-php-test/1"], verify_mode=ssl.CERT_NONE)
        async with connect(target, int(port), configuration=config, create_protocol=SourceCheckingProtocol) as client:
            reader, writer = await client.create_stream()
            data = ("worker-%d" % index).encode()
            writer.write(data)
            writer.write_eof()
            assert await asyncio.wait_for(reader.read(), 5) == data
        assert observed and all(source == (target, int(port)) for source in observed), observed

    await asyncio.gather(*(echo(i) for i in range(24)))
    records = [line.split() for line in Path(trace).read_text().splitlines() if line.startswith("connect ")]
    assert len(records) == 24
    assert {row[1] for row in records} == {"0", "1"}
    assert len({row[2] for row in records}) == 2
    print("QUIC_IPC_REAL_WORKERS=ok")
    if host in ("0.0.0.0", "::"):
        expected = [f"[{target}]:{port}" if ":" in target else f"{target}:{port}" for target in hosts for _ in range(24 // len(hosts))]
        assert sorted(row[4] for row in records) == sorted(expected), records
        print("SERVER_QUIC_BROKER_WILDCARD_SOURCE=ok")
        print("SERVER_QUIC_BROKER_WILDCARD_LOCAL_ADDRESS=ok")
        if dual:
            print("SERVER_QUIC_BROKER_DUAL_STACK=ok")


asyncio.run(asyncio.wait_for(run(sys.argv[1], sys.argv[2]), 20))
