# Copyright © 2016-2026 Localzet Group. All rights reserved.
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Independent aioquic HTTP/3 peer for request/response streaming regressions."""
import asyncio
import ssl
import sys

from aioquic.asyncio.client import connect
from aioquic.asyncio.protocol import QuicConnectionProtocol
from aioquic.h3.connection import H3_ALPN, H3Connection
from aioquic.quic.configuration import QuicConfiguration
from aioquic.quic.events import ConnectionTerminated, ProtocolNegotiated, StreamDataReceived, StreamReset, StopSendingReceived


class Client(QuicConnectionProtocol):
    def __init__(self, *args, **kwargs):
        super().__init__(*args, **kwargs)
        self.http = None
        self.responses = {}
        self.headers = {}
        self.body = {}
        self.goaways = []
        self.resets = set()
        self.terminated = None
        self.stop_sending = []
        self.control_buffer = bytearray()
        self.control_stream_type_seen = False

    def quic_event_received(self, event):
        if isinstance(event, ConnectionTerminated):
            self.terminated = event
        if isinstance(event, ProtocolNegotiated) and event.alpn_protocol == "h3":
            self.http = H3Connection(self._quic)
        if isinstance(event, StopSendingReceived):
            self.stop_sending.append((event.stream_id, event.error_code))
        if isinstance(event, StreamReset):
            self.resets.add(event.stream_id)
        if isinstance(event, StreamDataReceived) and event.stream_id == 3:
            self._read_server_control(event.data)
        if self.http is None:
            return
        for item in self.http.handle_event(event):
            kind = type(item).__name__
            if kind == "GoawayReceived":
                self.goaways.append(getattr(item, "stream_id", getattr(item, "id", None)))
                continue
            stream_id = getattr(item, "stream_id", None)
            if stream_id is None:
                continue
            if kind == "HeadersReceived":
                self.headers.setdefault(stream_id, []).append(item.headers)
            elif kind == "DataReceived":
                self.body.setdefault(stream_id, bytearray()).extend(item.data)
            if getattr(item, "stream_ended", False):
                future = self.responses.get(stream_id)
                if future is not None and not future.done():
                    future.set_result((self.headers.get(stream_id, []), bytes(self.body.get(stream_id, b""))))
        self.transmit()

    @staticmethod
    def _varint(data, offset):
        if offset >= len(data):
            return None
        size = 1 << (data[offset] >> 6)
        if len(data) - offset < size:
            return None
        value = data[offset] & 0x3f
        for byte in data[offset + 1:offset + size]:
            value = (value << 8) | byte
        return value, size

    def _read_server_control(self, data):
        self.control_buffer.extend(data)
        offset = 0
        if not self.control_stream_type_seen:
            stream_type = self._varint(self.control_buffer, offset)
            if stream_type is None:
                return
            if stream_type[0] != 0:
                raise AssertionError(f"server stream 3 has unexpected unidirectional type {stream_type[0]}")
            offset += stream_type[1]
            self.control_stream_type_seen = True
        while offset < len(self.control_buffer):
            frame_type = self._varint(self.control_buffer, offset)
            if frame_type is None:
                break
            length = self._varint(self.control_buffer, offset + frame_type[1])
            if length is None:
                break
            payload_start = offset + frame_type[1] + length[1]
            payload_end = payload_start + length[0]
            if payload_end > len(self.control_buffer):
                break
            if frame_type[0] == 7:
                boundary = self._varint(self.control_buffer, payload_start)
                if boundary is None or boundary[1] != length[0]:
                    raise AssertionError("malformed GOAWAY frame")
                self.goaways.append(boundary[0])
            offset = payload_end
        if offset:
            del self.control_buffer[:offset]

    def request(self, path, end_stream=True):
        stream_id = self._quic.get_next_available_stream_id()
        self.responses[stream_id] = asyncio.get_running_loop().create_future()
        method = b"HEAD" if path == "/forbidden-head" else b"POST"
        self.http.send_headers(stream_id, [
            (b":method", method),
            (b":scheme", b"https"),
            (b":authority", b"localhost"),
            (b":path", path.encode()),
        ], end_stream=end_stream)
        self.transmit()
        return stream_id


def client_configuration():
    config = QuicConfiguration(is_client=True, alpn_protocols=H3_ALPN)
    config.verify_mode = ssl.CERT_NONE
    return config


def read_markers(path):
    try:
        with open(path, "rb") as marker_file:
            return marker_file.read()
    except FileNotFoundError:
        return b""


async def run(host, port, marker):
    payload = (b"upload-data-0123456789" * 30_000)[:700_000]
    expected = __import__("hashlib").sha256(payload).hexdigest().encode()

    async with connect(host, port, configuration=client_configuration(), create_protocol=Client) as client:
        await client.wait_connected()
        stream = client.request("/body-limit", end_stream=False)
        for _ in range(250):
            if b"body-limit-started\n" in read_markers(marker):
                break
            await asyncio.sleep(0.02)
        assert b"body-limit-started\n" in read_markers(marker), "server did not dispatch the body-limit request"
        first = b"a" * (768 * 1024)
        overflow = b"b" * (512 * 1024)
        client.http.send_data(stream, first, end_stream=False)
        client.transmit()
        for _ in range(250):
            if b"body-limit-reading\n" in read_markers(marker):
                break
            await asyncio.sleep(0.02)
        assert b"body-limit-reading\n" in read_markers(marker), "application did not consume the request before it exceeded the body limit"

        client.http.send_data(stream, overflow, end_stream=True)
        client.transmit()
        for _ in range(250):
            if stream in client.resets or client.terminated is not None:
                break
            await asyncio.sleep(0.02)
        assert stream in client.resets or client.terminated is not None, "HTTP/3 accepted a request larger than max_body_bytes while the application was reading it"
        for _ in range(100):
            if b"body-limit:cancelled:" in read_markers(marker):
                break
            await asyncio.sleep(0.02)
        markers = read_markers(marker).splitlines()
        consumed = next((int(line.rsplit(b":", 1)[1]) for line in markers
                         if line.startswith(b"body-limit:cancelled:")), None)
        assert consumed is not None and 0 < consumed <= 1024 * 1024, f"unexpected consumed body size at rejection: {consumed}"
        assert not client.responses[stream].done(), "oversized request unexpectedly received a successful response"
        print("HTTP3_STREAMING_REQUEST_BODY_LIMIT=ok")

    async with connect(host, port, configuration=client_configuration(), create_protocol=Client) as client:
        await client.wait_connected()
        forbidden = [client.request(path) for path in (
            "/forbidden-head", "/forbidden-204", "/forbidden-205", "/forbidden-304"
        )]
        for stream, path, status in zip(forbidden, (
            "/forbidden-head", "/forbidden-204", "/forbidden-205", "/forbidden-304"
        ), (200, 204, 205, 304)):
            headers, body = await asyncio.wait_for(client.responses[stream], 5)
            assert (b":status", str(status).encode()) in headers[0], f"wrong status for {path}"
            assert body == b"", f"bodyless response emitted DATA for {path}"
        for path in ("/forbidden-head", "/forbidden-204", "/forbidden-205", "/forbidden-304"):
            assert f"body-guard:{path}".encode() in open(marker, "rb").read(), f"body guard not enforced for {path}"
        print("HTTP3_BODYLESS_STREAM_GUARDS=ok")

    async with connect(host, port, configuration=client_configuration(), create_protocol=Client) as client:
        await client.wait_connected()
        stream = client.request("/upload", end_stream=False)
        early_stream = client.request("/early", end_stream=False)
        for start in range(0, len(payload), 16_384):
            client.http.send_data(stream, payload[start:start + 16_384], end_stream=False)
            client.transmit()
            await asyncio.sleep(0)
        client.http.send_headers(stream, [(b"x-upload-end", b"done")], end_stream=True)
        client.transmit()
        early_headers, early_body = await asyncio.wait_for(client.responses[early_stream], 5)
        assert early_body == b"early", "early response body mismatch"
        for _ in range(250):
            if (early_stream, 0) in client.stop_sending:
                break
            await asyncio.sleep(0.02)
        assert (early_stream, 0x100) in client.stop_sending, f"early response STOP_SENDING must use H3_NO_ERROR: {client.stop_sending}"
        print("HTTP3_EARLY_RESPONSE_STOP_SENDING=ok")
        headers, body = await asyncio.wait_for(client.responses[stream], 20)
        assert len(body) == 196_613 and body == b"r" * 196_613, "streamed response body mismatch"
        assert (b"x-stream-end", b"done") in headers[-1], "response trailers missing"
        assert (b"x-upload-sha256", expected) in headers[0], "request body hash mismatch"
        assert any(line.startswith(f"upload:{len(payload)}:".encode()) and line.endswith(b":trailers-ok")
                   for line in open(marker, "rb").read().splitlines()), "request trailers were not delivered"
        assert (b":status", b"200") in early_headers[0]
        print("HTTP3_MULTIPLEXED_STREAM_ISOLATION=ok")
        print("HTTP3_REQUEST_RESPONSE_STREAMING=ok")

    async with connect(host, port, configuration=client_configuration(), create_protocol=Client) as client:
        await client.wait_connected()
        stream = client.request("/reset", end_stream=False)
        for _ in range(100):
            if b"reset-requested\n" in open(marker, "rb").read():
                break
            await asyncio.sleep(0.02)
        assert b"reset-requested\n" in open(marker, "rb").read(), "reset request headers were not dispatched"
        client.http.send_data(stream, b"unread-body", end_stream=False)
        client.transmit()
        await asyncio.sleep(0.1)
        client._quic.reset_stream(stream, 0x10C)
        client.transmit()
        for _ in range(250):
            if b"reset\n" in open(marker, "rb").read():
                break
            await asyncio.sleep(0.02)
        assert b"reset\n" in open(marker, "rb").read(), "peer reset did not cancel request reader"
        print("HTTP3_REQUEST_RESET_CLEANUP=ok")

    async with connect(host, port, configuration=client_configuration(), create_protocol=Client) as client:
        await client.wait_connected()
        stream = client.request("/drain", end_stream=True)
        for _ in range(200):
            if b"drain\n" in open(marker, "rb").read():
                break
            await asyncio.sleep(0.01)
        assert b"drain\n" in open(marker, "rb").read(), "drain request was not accepted"
        open(marker + ".drain-ready", "w").write("ready\n")
        headers, body = await asyncio.wait_for(client.responses[stream], 10)
        assert body == b"drained", "accepted request did not survive two-stage drain"
        assert len(client.goaways) >= 2, f"expected two GOAWAY frames, observed {client.goaways}"
        assert client.goaways[0] == (1 << 62) - 4, f"unexpected shutdown notice {client.goaways}"
        assert client.goaways[-1] <= client.goaways[0], f"GOAWAY boundary increased: {client.goaways}"
        rejected = client.request("/after-drain", end_stream=True)
        for _ in range(100):
            if rejected in client.resets:
                break
            await asyncio.sleep(0.02)
        assert rejected in client.resets, "stream at final GOAWAY boundary was not reset"
        print("HTTP3_SERVER_TWO_STAGE_GOAWAY=ok")


asyncio.run(run(sys.argv[1], int(sys.argv[2]), sys.argv[3]))
