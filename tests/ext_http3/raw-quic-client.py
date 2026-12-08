"""Независимый клиент aioquic, без HTTP/3."""
import asyncio
import base64
import hashlib
import json
import os
import ssl
import sys
from pathlib import Path

from aioquic.asyncio import QuicConnectionProtocol, connect
from aioquic.quic.configuration import QuicConfiguration
from aioquic.quic.events import DatagramFrameReceived, StreamDataReceived, StreamReset, StopSendingReceived


class ServerStreamClient(QuicConnectionProtocol):
    def __init__(self, *args, **kwargs):
        super().__init__(*args, **kwargs)
        self.server_streams = {}
        self.server_finished = set()
        self.datagrams = []

    def quic_event_received(self, event):
        if isinstance(event, DatagramFrameReceived):
            self.datagrams.append(event.data)
            return
        if isinstance(event, StreamDataReceived) and event.stream_id & 1:
            stream_id = event.stream_id
            self.server_streams[stream_id] = self.server_streams.get(stream_id, b"") + event.data
            if event.end_stream:
                self.server_finished.add(stream_id)
                if stream_id & 3 == 1:
                    self._quic.send_stream_data(stream_id, b"client-bidi-reply", end_stream=True)
                    self.transmit()
            return
        super().quic_event_received(event)


async def run(address, trace):
    host, port = address.rsplit(":", 1)
    config = QuicConfiguration(
        is_client=True,
        alpn_protocols=["localzet-raw-test/1"],
        verify_mode=ssl.CERT_NONE,  # Только временный сертификат тестового стенда.
        max_datagram_frame_size=1200,
    )
    async with connect(host, int(port), configuration=config, create_protocol=ServerStreamClient) as client:
        async def echo(payload):
            reader, writer = await client.create_stream()
            writer.write(payload)
            writer.write_eof()
            answer = await asyncio.wait_for(reader.read(), 10)
            assert answer == payload, (len(answer), len(payload))

        # Проверяем границы сообщений, в том числе пустой payload.
        for payload in (b"\x00datagram", b"", bytes(range(250)) * 4):
            client._quic.send_datagram_frame(payload)
            client.transmit()
            for _ in range(100):
                await asyncio.sleep(0.02)
                if client.datagrams:
                    assert client.datagrams.pop(0) == payload
                    break
            else:
                raise AssertionError("DATAGRAM echo missing")
        print("NATIVE_RAW_QUIC_SERVER_DATAGRAM=ok")
        await echo(b"")
        await echo(bytes(range(256)) * 1024)
        await asyncio.gather(*(echo(bytes([i]) * (8192 + i)) for i in range(8)))
        _, uni_writer = await client.create_stream(is_unidirectional=True)
        uni_payload = b"unidirectional\x00test"
        uni_writer.write(uni_payload)
        uni_writer.write_eof()
        for _ in range(100):
            await asyncio.sleep(0.02)
            events = [json.loads(line) for line in Path(trace).read_text().splitlines()]
            if any(not e["bidirectional"] and e["sha256"] == hashlib.sha256(uni_payload).hexdigest() for e in events):
                break
        else:
            raise AssertionError("unidirectional stream missing")
        assert len([e for e in events if e["bidirectional"]]) == 10, events
        assert len({e["id"] for e in events}) == 11, events
        await echo(b"open-server-streams")
        for _ in range(150):
            await asyncio.sleep(0.02)
            events = [json.loads(line) for line in Path(trace).read_text().splitlines()]
            reply = any(
                e["id"] & 3 == 1 and e["sha256"] == hashlib.sha256(b"client-bidi-reply").hexdigest()
                for e in events
            )
            if len(client.server_finished) == 2 and reply:
                break
        else:
            raise AssertionError("server initiated streams did not finish")
        assert client.server_streams == {1: b"server-bidi\x00", 3: b"server-uni\x00"}, client.server_streams
    # Локальный endpoint поддерживает DATAGRAM, но второй peer не рекламирует
    # max_datagram_frame_size. Надёжный поток остаётся доступен.
    config.max_datagram_frame_size = None
    async with connect(host, int(port), configuration=config) as client:
        reader, writer = await client.create_stream()
        writer.write(b"datagram-no-peer")
        writer.write_eof()
        assert await asyncio.wait_for(reader.read(), 5) == b"datagram-no-peer"
    print("NATIVE_RAW_QUIC_DATAGRAM_PEER_NEGOTIATION=ok")
    print("NATIVE_RAW_QUIC_BUFFERED_STREAMS=ok")
    print("NATIVE_RAW_QUIC_SERVER_INITIATED_STREAMS=ok")


class CancellationClient(QuicConnectionProtocol):
    def __init__(self, *args, **kwargs):
        super().__init__(*args, **kwargs)
        self.resets = {}
        self.stops = {}

    def quic_event_received(self, event):
        if isinstance(event, StreamReset):
            self.resets[event.stream_id] = event.error_code
            return
        if isinstance(event, StopSendingReceived):
            self.stops[event.stream_id] = event.error_code
            return
        super().quic_event_received(event)


async def run_streaming(address, trace):
    host, port = address.rsplit(":", 1)
    config = QuicConfiguration(
        is_client=True,
        alpn_protocols=["localzet-raw-test/1"],
        verify_mode=ssl.CERT_NONE,
    )
    async with connect(host, int(port), configuration=config, create_protocol=CancellationClient) as client:
        reader, writer = await client.create_stream()
        payload = bytes(range(256)) * 512
        writer.write(payload[:16384])
        if os.getenv("LOCALZET_QUIC_MANUAL_CREDIT"):
            for _ in range(250):
                await asyncio.sleep(0.02)
                events = [json.loads(line) for line in Path(trace).read_text().splitlines()]
                if sum(e["length"] for e in events) == 4096:
                    break
            else:
                raise AssertionError("manual credit did not stop at initial window")
            await asyncio.sleep(0.25)
            events = [json.loads(line) for line in Path(trace).read_text().splitlines()]
            assert sum(e["length"] for e in events) == 4096, "pollEvents returned credit before consumeStream"
            Path(trace + ".release").touch()
        # Не отправляем FIN до подтверждения доставки нескольких окон.
        for _ in range(250):
            await asyncio.sleep(0.02)
            events = [json.loads(line) for line in Path(trace).read_text().splitlines()]
            if sum(e["length"] for e in events) == 16384:
                break
        else:
            raise AssertionError("stream did not deliver data before FIN")
        assert not any(e["fin"] for e in events)
        writer.write(payload[16384:])
        writer.write_eof()
        assert await asyncio.wait_for(reader.read(), 10) == b"received"
        events = [json.loads(line) for line in Path(trace).read_text().splitlines()]
        offset = 0
        chunks = []
        for event in events:
            assert event["offset"] == offset
            chunk = base64.b64decode(event["data"], validate=True)
            assert len(chunk) == event["length"]
            offset += len(chunk)
            chunks.append(chunk)
        assert b"".join(chunks) == payload
        assert sum(e["fin"] for e in events) == 1 and events[-1]["fin"]
        reader, writer = await client.create_stream()
        writer.write(b"download")
        writer.write_eof()
        assert await asyncio.wait_for(reader.read(), 15) == payload

        reader, writer = await client.create_stream()
        writer.write(b"late-fin")
        writer.write_eof()
        assert await asyncio.wait_for(reader.read(), 5) == b"delayed-fin"
        print("NATIVE_RAW_QUIC_FIN_AFTER_ACK=ok")

        # Проверяем пустой FIN отдельно от теста буферизованных потоков.
        reader, writer = await client.create_stream()
        writer.write_eof()
        assert await asyncio.wait_for(reader.read(), 5) == b""
        print("NATIVE_RAW_QUIC_EMPTY_STREAMING_FIN=ok")

        # RESET_STREAM сервера; код ошибки относится только к этому потоку.
        _, writer = await client.create_stream()
        reset_id = writer.get_extra_info("stream_id")
        writer.write(b"reset-write")
        writer.write_eof()
        for _ in range(250):
            await asyncio.sleep(0.02)
            if client.resets.get(reset_id) == 42:
                break
        else:
            raise AssertionError("server RESET_STREAM not received")

        # STOP_SENDING сервера не закрывает направление ответа.
        reader, writer = await client.create_stream()
        stop_id = writer.get_extra_info("stream_id")
        writer.write(b"stop-read")
        assert await asyncio.wait_for(reader.read(), 5) == b"read-stopped"
        for _ in range(250):
            await asyncio.sleep(0.02)
            if client.stops.get(stop_id) == 77:
                break
        else:
            raise AssertionError("server STOP_SENDING not received")

        # Peer сбрасывает входящее направление после первых байтов.
        reader, writer = await client.create_stream()
        peer_id = writer.get_extra_info("stream_id")
        writer.write(b"before-reset")
        for _ in range(250):
            await asyncio.sleep(0.02)
            events = [json.loads(line) for line in Path(trace).read_text().splitlines()]
            if any(e["id"] == peer_id for e in events):
                break
        else:
            raise AssertionError("peer stream was not received before reset")
        client._quic.reset_stream(peer_id, 55)
        client.transmit()
        assert await asyncio.wait_for(reader.read(), 5) == b"reset-observed"

        # Соединение и остальные потоки продолжают работать.
        reader, writer = await client.create_stream()
        writer.write(b"still-alive")
        writer.write_eof()
        assert await asyncio.wait_for(reader.read(), 5) == b"received"
    print("NATIVE_RAW_QUIC_STREAM_CANCELLATION=ok")
    print("NATIVE_RAW_QUIC_INCREMENTAL_RECEIVE=ok bytes=131072 window=4096")
    print("NATIVE_RAW_QUIC_INCREMENTAL_WRITE=ok bytes=131072 buffer=4096")
    if os.getenv("LOCALZET_QUIC_MANUAL_CREDIT"):
        print("NATIVE_RAW_QUIC_EXPLICIT_RECEIVE_CREDIT=ok window=4096")


scenario = run_streaming if os.getenv("LOCALZET_QUIC_STREAMING") else run
asyncio.run(asyncio.wait_for(scenario(sys.argv[1], sys.argv[2]), 30))
