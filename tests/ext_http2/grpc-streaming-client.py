# Copyright © 2016-2026 Localzet Group. All rights reserved.
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Independent gRPC peer for client, server, and bidirectional streaming."""
import sys
import time
import grpc

port, certificate = sys.argv[1:]
with open(certificate, "rb") as cert:
    credentials = grpc.ssl_channel_credentials(root_certificates=cert.read())
with grpc.secure_channel(f"localhost:{port}", credentials) as channel:
    unary = channel.unary_unary("/localzet.test.Echo/Unary", request_serializer=lambda x: x,
                                response_deserializer=lambda x: x)
    assert unary(b"from-unary", timeout=5) == b"from-unary"
    print("GRPC_STREAMING_UNARY=ok", flush=True)

    client_stream = channel.stream_unary("/localzet.test.Echo/Collect", request_serializer=lambda x: x,
                                         response_deserializer=lambda x: x)
    assert client_stream(iter([b"one", b"two", b"three"]), timeout=5) == b"one,two,three"
    print("GRPC_CLIENT_STREAMING=ok", flush=True)

    server_stream = channel.unary_stream("/localzet.test.Echo/Expand", request_serializer=lambda x: x,
                                         response_deserializer=lambda x: x)
    assert list(server_stream(b"part", timeout=5)) == [b"part-1", b"part-2"]
    print("GRPC_SERVER_STREAMING=ok", flush=True)
    delayed = channel.unary_stream("/localzet.test.Echo/Delayed", request_serializer=lambda x: x,
                                   response_deserializer=lambda x: x)
    try:
        list(delayed(b"late", timeout=0.03))
        raise AssertionError("Expected deadline expiration")
    except grpc.RpcError as exc:
        assert exc.code() == grpc.StatusCode.DEADLINE_EXCEEDED, (exc.code(), exc.details())
    print("GRPC_DEADLINE=ok", flush=True)

    bidi = channel.stream_stream("/localzet.test.Echo/Chat", request_serializer=lambda x: x,
                                 response_deserializer=lambda x: x)
    assert list(bidi(iter([b"alpha", b"beta"]), timeout=5)) == [b"alpha", b"beta"]
    print("GRPC_BIDI_STREAMING=ok", flush=True)

    def slow_messages():
        yield b"cancel-me"
        time.sleep(2)
        yield b"must-not-arrive"

    cancelled = bidi(slow_messages(), timeout=5)
    assert next(cancelled) == b"cancel-me"
    cancelled.cancel()
    print("GRPC_CLIENT_CANCEL_SENT=ok", flush=True)
    try:
        assert unary(b"still-usable", timeout=5) == b"still-usable"
    except grpc.RpcError as exc:
        print("GRPC_FOLLOWUP_FAILURE", exc.code(), exc.details(), flush=True)
        raise
    print("GRPC_CANCELLATION=ok", flush=True)

print("GRPC_PYTHON_STREAMING_INTEROP=ok")
