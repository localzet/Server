"""Реальные IPv6 link-local пути с явным scope на UDP socket."""
import asyncio
import json
import os
import signal
import socket
import ssl
import sys
from contextlib import asynccontextmanager, AsyncExitStack
from pathlib import Path

from aioquic.asyncio import QuicConnectionProtocol
from aioquic.quic.configuration import QuicConfiguration
from aioquic.quic.connection import QuicConnection


async def run(address, trace, ready, master, workers):
    port = int(address.rsplit(":", 1)[1])
    scope = socket.if_nametoindex("lo")
    trace = Path(trace)
    ready = Path(ready)
    hosts = ("fe80::a1", "fe80::a2")

    @asynccontextmanager
    async def open_stream(target):
        source = hosts[1] if target == hosts[0] else hosts[0]
        sock = socket.socket(socket.AF_INET6, socket.SOCK_DGRAM)
        sock.setsockopt(socket.IPPROTO_IPV6, socket.IPV6_V6ONLY, 1)
        sock.bind((source, 0, 0, scope))
        sock.setblocking(False)
        observed = []

        class ScopedProtocol(QuicConnectionProtocol):
            def datagram_received(self, data, addr):
                observed.append((addr[0].split("%")[0], addr[1], addr[3]))
                super().datagram_received(data, addr)

        cfg = QuicConfiguration(is_client=True, alpn_protocols=["localzet-php-test/1"],
                                verify_mode=ssl.CERT_NONE, server_name="localhost")
        transport, protocol = await asyncio.get_running_loop().create_datagram_endpoint(
            lambda: ScopedProtocol(QuicConnection(configuration=cfg)), sock=sock)
        try:
            protocol.connect((target, port, 0, scope))
            await asyncio.wait_for(protocol.wait_connected(), 4)
            reader, writer = await protocol.create_stream()
            writer.write(b"before")
            assert await asyncio.wait_for(reader.readexactly(6), 4) == b"before"
            yield reader, writer
            assert observed and all(a == (target, port, scope) for a in observed), observed
        finally:
            protocol.close()
            try:
                await asyncio.wait_for(protocol.wait_closed(), 2)
            finally:
                transport.close()

    async def echo(target):
        async with open_stream(target) as (reader, writer):
            writer.write(b"\x00tail")
            writer.write_eof()
            assert await asyncio.wait_for(reader.read(), 4) == b"\x00tail"

    await asyncio.gather(*(echo(hosts[i % 2]) for i in range(12)))
    records = [row.split() for row in trace.read_text().splitlines() if row.startswith("connect ")]
    assert len(records) == 12
    assert len({row[2] for row in records}) == workers
    assert sorted(row[4] for row in records) == sorted(
        f"[{target}%{scope}]:{port}" for target in hosts for _ in range(6))
    assert Path(str(trace) + ".scope").read_text().splitlines() == [str(scope)] * 12
    print(f"SERVER_QUIC_SCOPED_WORKERS_{workers}=ok")
    if workers == 1:
        return

    first = int(Path(str(ready) + ".0").read_text().split()[0])
    second = int(Path(str(ready) + ".1").read_text().split()[0])
    status = Path(str(ready) + ".status")
    generation = json.loads(status.read_text())["generation"]
    async with AsyncExitStack() as held:
        for _ in range(32):
            async with AsyncExitStack() as attempt:
                reader, writer = await attempt.enter_async_context(open_stream(hosts[0]))
                owner = int(trace.read_text().splitlines()[-1].split()[2])
                if owner == first:
                    held = attempt.pop_all()
                    break
                writer.write_eof()
                assert await asyncio.wait_for(reader.read(), 4) == b""
        else:
            raise AssertionError("First worker did not accept scoped stream")
        async with held:
            os.kill(master, signal.SIGHUP)
            reload = Path(str(trace) + ".reload")
            for _ in range(200):
                if reload.exists() and f"0 {first}" in reload.read_text().splitlines():
                    break
                await asyncio.sleep(.01)
            else:
                raise AssertionError("Scoped hot upgrade did not enter drain")
            await echo(hosts[1])
            assert int(trace.read_text().splitlines()[-1].split()[2]) == second
            writer.write(b"after")
            writer.write_eof()
            assert await asyncio.wait_for(reader.read(), 4) == b"after"
    for _ in range(400):
        a = int(Path(str(ready) + ".0").read_text().split()[0])
        b = int(Path(str(ready) + ".1").read_text().split()[0])
        if a != first and b != second:
            break
        await asyncio.sleep(.025)
    else:
        raise AssertionError("Scoped worker replacement incomplete")
    current = json.loads(status.read_text())
    assert current["master_pid"] == master and current["generation"] == generation + 1
    await echo(hosts[0])
    print("SERVER_QUIC_SCOPED_HOT_UPGRADE=ok")


asyncio.run(asyncio.wait_for(run(sys.argv[1], sys.argv[2], sys.argv[3], *map(int, sys.argv[4:])), 35))
