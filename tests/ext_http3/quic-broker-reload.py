"""Graceful reload: старый поток живёт, новые Initial идут другому worker."""
import asyncio
import json
import os
import signal
import ssl
import sys
from contextlib import AsyncExitStack
from pathlib import Path

from aioquic.asyncio import connect
from aioquic.quic.configuration import QuicConfiguration


async def run(address, trace, ready, master, first, second):
    host, port = address.rsplit(":", 1)
    trace = Path(trace)
    ready = Path(ready)
    upgrade = os.environ.get('LOCALZET_QUIC_UPGRADE') == '1'
    status = Path(str(ready) + '.status')
    previous_generation = json.loads(status.read_text())['generation'] if upgrade else 0

    def config():
        return QuicConfiguration(is_client=True, alpn_protocols=["localzet-php-test/1"], verify_mode=ssl.CERT_NONE)

    async def open_stream(stack):
        protocol = await stack.enter_async_context(connect(host, int(port), configuration=config()))
        reader, writer = await protocol.create_stream()
        writer.write(b"before")
        assert await asyncio.wait_for(reader.readexactly(6), 3) == b"before"
        row = trace.read_text().splitlines()[-1].split()
        assert row[0] == "connect"
        return int(row[2]), reader, writer

    # Оставляем соединение именно у первого worker-а в очереди reload.
    async with AsyncExitStack() as held:
        for _ in range(32):
            async with AsyncExitStack() as attempt:
                pid, reader, writer = await open_stream(attempt)
                if pid == first:
                    held = attempt.pop_all()
                    break
                writer.write_eof()
                assert await asyncio.wait_for(reader.read(), 3) == b""
        else:
            raise AssertionError("First worker did not accept a stream")
        async with held:
            os.kill(master, signal.SIGHUP if upgrade else signal.SIGUSR2)
            marker = Path(str(trace) + ".reload")
            for _ in range(200):
                if marker.exists() and f"0 {first}" in marker.read_text().splitlines():
                    break
                await asyncio.sleep(.01)
            else:
                raise AssertionError("Reload target did not enter drain")
            if upgrade:
                current = json.loads(status.read_text())
                assert current['master_pid'] == master and current['generation'] == previous_generation + 1
            # Новый handshake не должен попадать в уходящий процесс.
            for _ in range(8):
                async with AsyncExitStack() as fresh:
                    pid, new_reader, new_writer = await open_stream(fresh)
                    assert pid == second, f"Initial routed to draining worker: {pid}"
                    new_writer.write_eof()
                    assert await asyncio.wait_for(new_reader.read(), 3) == b""
            # Старый worker всё ещё отвечает по первоначальному stream ID.
            writer.write(b"after")
            writer.write_eof()
            assert await asyncio.wait_for(reader.read(), 3) == b"after"
            os.kill(first, 0)
    # После закрытия QUIC соединения supervisor заменяет оба процесса.
    for _ in range(400):
        a = int(Path(str(ready) + ".0").read_text().split()[0])
        b = int(Path(str(ready) + ".1").read_text().split()[0])
        if a != first and b != second:
            break
        await asyncio.sleep(.025)
    else:
        raise AssertionError("Rolling reload did not finish")
    assert a != b
    if upgrade:
        current = json.loads(status.read_text())
        assert current['master_pid'] == master and current['generation'] == previous_generation + 1
        assert Path(str(ready) + '.0').read_text().split()[1] == address
        assert Path(str(ready) + '.1').read_text().split()[1] == address
        print("SERVER_QUIC_HOT_UPGRADE_STREAM=ok")
        print("SERVER_QUIC_HOT_UPGRADE_ADMISSION=ok")
    else:
        print("SERVER_QUIC_GRACEFUL_RELOAD_STREAM=ok")
        print("SERVER_QUIC_GRACEFUL_RELOAD_ADMISSION=ok")


asyncio.run(asyncio.wait_for(run(sys.argv[1], sys.argv[2], sys.argv[3], *map(int, sys.argv[4:])), 25))
