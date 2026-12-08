"""Graceful reload: старый поток живёт, новые Initial идут другому worker."""
import asyncio
import json
import os
import signal
import ssl
import sys
from contextlib import AsyncExitStack
from pathlib import Path

from aioquic.asyncio import connect, QuicConnectionProtocol
from aioquic.quic.configuration import QuicConfiguration


async def run(address, trace, ready, master, first, second):
    host, port = address.rsplit(":", 1)
    host = host.strip("[]")
    dual = os.environ.get("LOCALZET_QUIC_BROKER_WILDCARD") == "dual"
    held_host = "127.0.0.2" if host == "0.0.0.0" or dual else ("::1" if host == "::" else host)
    fresh_host = "::1" if dual else ("127.0.0.1" if host == "0.0.0.0" else held_host)
    trace = Path(trace)
    ready = Path(ready)
    upgrade = os.environ.get('LOCALZET_QUIC_UPGRADE') == '1'
    status = Path(str(ready) + '.status')
    previous_generation = json.loads(status.read_text())['generation'] if upgrade else 0

    def config():
        return QuicConfiguration(is_client=True, alpn_protocols=["localzet-php-test/1"], verify_mode=ssl.CERT_NONE)

    async def open_stream(stack, target):
        class SourceCheckingProtocol(QuicConnectionProtocol):
            def datagram_received(self, data, addr):
                # Сохраняем нарушение для проверки после echo, исключение из UDP
                # callback само по себе не завершает asyncio test.
                if (addr[0].removeprefix("::ffff:"), addr[1]) != (target, int(port)):
                    self.wrong_source = True
                super().datagram_received(data, addr)

        protocol = await stack.enter_async_context(connect(target, int(port), configuration=config(), create_protocol=SourceCheckingProtocol))
        reader, writer = await protocol.create_stream()
        writer.write(b"before")
        assert await asyncio.wait_for(reader.readexactly(6), 3) == b"before"
        row = trace.read_text().splitlines()[-1].split()
        assert row[0] == "connect"
        assert not getattr(protocol, "wrong_source", False)
        if len(row) == 5:
            assert row[4] == (f"[{target}]:{port}" if ":" in target else f"{target}:{port}")
        return int(row[2]), reader, writer, protocol

    # Оставляем соединение именно у первого worker-а в очереди reload.
    async with AsyncExitStack() as held:
        for _ in range(32):
            async with AsyncExitStack() as attempt:
                pid, reader, writer, held_protocol = await open_stream(attempt, held_host)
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
                    pid, new_reader, new_writer, new_protocol = await open_stream(fresh, fresh_host)
                    assert pid == second, f"Initial routed to draining worker: {pid}"
                    new_writer.write_eof()
                    assert await asyncio.wait_for(new_reader.read(), 3) == b""
                    assert not getattr(new_protocol, "wrong_source", False)
            # Старый worker всё ещё отвечает по первоначальному stream ID.
            writer.write(b"after")
            writer.write_eof()
            assert await asyncio.wait_for(reader.read(), 3) == b"after"
            assert not getattr(held_protocol, "wrong_source", False)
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
        if host in ("0.0.0.0", "::"):
            print("SERVER_QUIC_BROKER_WILDCARD_HOT_UPGRADE=ok")
        if dual:
            print("SERVER_QUIC_BROKER_DUAL_STACK_HOT_UPGRADE=ok")
    else:
        print("SERVER_QUIC_GRACEFUL_RELOAD_STREAM=ok")
        print("SERVER_QUIC_GRACEFUL_RELOAD_ADMISSION=ok")
        if host in ("0.0.0.0", "::"):
            print("SERVER_QUIC_BROKER_WILDCARD_RELOAD=ok")
        if dual:
            print("SERVER_QUIC_BROKER_DUAL_STACK_RELOAD=ok")


asyncio.run(asyncio.wait_for(run(sys.argv[1], sys.argv[2], sys.argv[3], *map(int, sys.argv[4:])), 25))
