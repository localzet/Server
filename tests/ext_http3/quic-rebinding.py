"""Проверка NAT rebinding через два UDP порта, без изменения QUIC-клиента."""
import asyncio
import ssl
import sys
from pathlib import Path

from aioquic.asyncio import connect
from aioquic.quic.configuration import QuicConfiguration


class Front(asyncio.DatagramProtocol):
    def __init__(self):
        self.transport = None
        self.client = None
        self.backend = None
        self.last_short = None

    def connection_made(self, transport):
        self.transport = transport

    def datagram_received(self, data, addr):
        self.client = addr
        if data and not data[0] & 0x80:
            self.last_short = data
        self.backend.sendto(data)


class Back(asyncio.DatagramProtocol):
    def __init__(self, front):
        self.front = front

    def datagram_received(self, data, addr):
        if self.front.client is not None:
            self.front.transport.sendto(data, self.front.client)


async def run(address, trace, migrate_ip=False):
    host, port = address.rsplit(":", 1)
    loop = asyncio.get_running_loop()
    front = Front()
    frontend, _ = await loop.create_datagram_endpoint(lambda: front, local_addr=("127.0.0.1", 0))
    first, _ = await loop.create_datagram_endpoint(lambda: Back(front), remote_addr=(host, int(port)))
    second, _ = await loop.create_datagram_endpoint(lambda: Back(front), local_addr=("127.0.0.2" if migrate_ip else "127.0.0.1", 0), remote_addr=(host, int(port)))
    front.backend = first
    old = "%s:%d" % first.get_extra_info("sockname")[:2]
    new = "%s:%d" % second.get_extra_info("sockname")[:2]
    assert old != new
    config = QuicConfiguration(is_client=True, alpn_protocols=["localzet-php-test/1"], verify_mode=ssl.CERT_NONE)
    try:
        async with connect("127.0.0.1", frontend.get_extra_info("sockname")[1], configuration=config) as client:
            reader, writer = await client.create_stream()
            writer.write(b"before-rebinding")
            assert await asyncio.wait_for(reader.readexactly(16), 5) == b"before-rebinding"
            validated = Path(trace + ".path")
            previous = validated.read_text().splitlines() if validated.exists() else []
            # Изменённый AEAD tag при прежнем CID не должен менять адрес.
            assert front.last_short is not None
            forged = front.last_short[:-1] + bytes([front.last_short[-1] ^ 1])
            second.sendto(forged)
            await asyncio.sleep(0.15)
            assert (validated.read_text().splitlines() if validated.exists() else []) == previous
            # Старый порт больше не доставляет входящие данные серверу.
            front.backend = second
            first.close()
            writer.write(b"after-rebinding")
            assert await asyncio.wait_for(reader.readexactly(15), 5) == b"after-rebinding"
            for _ in range(250):
                if validated.exists() and f"{old} {new}" in validated.read_text().splitlines():
                    break
                await asyncio.sleep(0.02)
            else:
                raise AssertionError("Authenticated path validation event missing")
            writer.write_eof()
            assert await asyncio.wait_for(reader.read(), 5) == b""
            reader2, writer2 = await client.create_stream()
            writer2.write(b"new-stream")
            writer2.write_eof()
            assert await asyncio.wait_for(reader2.read(), 5) == b"new-stream"
            assert validated.read_text().splitlines() == previous + [f"{old} {new}"]
        print("QUIC_PEER_IP_MIGRATION=ok" if migrate_ip else "QUIC_NAT_REBINDING_ACTIVE_STREAM=ok")
    finally:
        frontend.close()
        first.close()
        second.close()


asyncio.run(asyncio.wait_for(run(sys.argv[1], sys.argv[2], "--ip" in sys.argv[3:]), 25))
