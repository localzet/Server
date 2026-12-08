"""Проверка PHP transport contracts через независимый QUIC-клиент."""
import asyncio
import ssl
import sys
from pathlib import Path

from aioquic.asyncio import QuicConnectionProtocol, connect
from aioquic.quic.events import DatagramFrameReceived
from aioquic.quic.configuration import QuicConfiguration
from aioquic.quic.logger import QuicLogger


class DatagramClient(QuicConnectionProtocol):
    def __init__(self, *args, **kwargs):
        super().__init__(*args, **kwargs)
        self.datagrams = asyncio.Queue()

    def quic_event_received(self, event):
        if isinstance(event, DatagramFrameReceived):
            self.datagrams.put_nowait(event.data)
        else:
            super().quic_event_received(event)


async def run(address, trace):
    host, port = address.rsplit(":", 1)
    qlog = QuicLogger()
    config = QuicConfiguration(
        is_client=True, alpn_protocols=["localzet-php-test/1"], verify_mode=ssl.CERT_NONE, quic_logger=qlog,
        max_datagram_frame_size=1200,
    )

    def stream_frames(stream_id, event_name):
        return [
            frame
            for trace in qlog.to_dict()["traces"]
            for event in trace["events"]
            if event["name"] == event_name
            for frame in event["data"].get("frames", [])
            if frame.get("frame_type") == "stream" and frame.get("stream_id") == stream_id
        ]
    async with connect(host, int(port), configuration=config, create_protocol=DatagramClient) as client:
        async def echo_datagram():
            for payload in (b"\x00php", b"", bytes(range(250)) * 4):
                client._quic.send_datagram_frame(payload)
                client.transmit()
                assert await asyncio.wait_for(client.datagrams.get(), 5) == payload
            ack_trace = Path(trace + ".datagram-ack")
            for _ in range(250):
                if ack_trace.exists() and set(ack_trace.read_text().splitlines()) >= {"1", "2", "3"}:
                    break
                await asyncio.sleep(0.02)
            else:
                raise AssertionError("PHP DATAGRAM ACK feedback missing")
            print("PHP_QUIC_DATAGRAM=ok")
            print("PHP_QUIC_DATAGRAM_ACK=ok")

        async def echo(payload):
            reader, writer = await client.create_stream()
            writer.write(payload)
            writer.write_eof()
            stream_id = writer.get_extra_info("stream_id")
            if not payload:
                # aioquic 1.2.0 снимает pending_eof в get_frame() до
                # резервирования места для заголовка в packet builder.
                # Не ставим FIN-only в конец уже заполненного пакета.
                client.transmit()
            answer = bytearray()
            while True:
                try:
                    chunk = await asyncio.wait_for(reader.read(8192), 5)
                except TimeoutError as exc:
                    sent_fin = any(f["fin"] for f in stream_frames(stream_id, "transport:packet_sent"))
                    received_fin = any(f["fin"] for f in stream_frames(stream_id, "transport:packet_received"))
                    raise AssertionError(
                        f"stream {stream_id}: received {len(answer)}/{len(payload)} bytes; "
                        f"client FIN sent={sent_fin}, server FIN received={received_fin}"
                    ) from exc
                if not chunk:
                    break
                answer.extend(chunk)
            assert answer == payload, (stream_id, len(answer), len(payload))
            return stream_id, len(payload)

        # Отправляем пустой поток первым, затем два больших на том же
        # соединении. Ни один результат не ожидается до запуска всех трёх.
        datagram_task = asyncio.create_task(echo_datagram())
        expected = dict(await asyncio.gather(echo(b""), echo(bytes(range(256)) * 512), echo(b"other-stream" * 2048)))
        await datagram_task
        empty_id = next(stream_id for stream_id, size in expected.items() if size == 0)
        assert any(f["fin"] and f["length"] == 0 for f in stream_frames(empty_id, "transport:packet_sent"))
        assert any(f["fin"] and f["length"] == 0 for f in stream_frames(empty_id, "transport:packet_received"))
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
