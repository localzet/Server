# Copyright © 2016-2026 Localzet Group. All rights reserved.
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Проверка настоящим gRPC Python клиентом, без собственного HTTP/2 транспорта."""
import sys
import grpc

port, certificate = sys.argv[1:]
with open(certificate, "rb") as f:
    credentials = grpc.ssl_channel_credentials(root_certificates=f.read())
with grpc.secure_channel(f"localhost:{port}", credentials) as channel:
    def call(method):
        return channel.unary_unary("/localzet.test.Echo/" + method,
                                   request_serializer=lambda x: x,
                                   response_deserializer=lambda x: x)
    # protobuf message { string value = 1; }; не зависит от генератора.
    payload = b"\x0a\x05hello"
    result, info = call("Unary").with_call(payload, timeout=5)
    assert result == payload and info.code() == grpc.StatusCode.OK
    assert call("Unary")(b"", timeout=5) == b""
    for method, data, status, detail in [
        ("Missing", b"", grpc.StatusCode.UNIMPLEMENTED, "Unknown method"),
        ("Denied", b"", grpc.StatusCode.PERMISSION_DENIED, "Access denied %"),
        ("Internal", b"", grpc.StatusCode.INTERNAL, "Internal server error"),
        ("Unary", b"x" * 1025, grpc.StatusCode.RESOURCE_EXHAUSTED, "Request message exceeds limit"),
    ]:
        try:
            call(method)(data, timeout=5)
            raise AssertionError("Expected RPC error")
        except grpc.RpcError as exc:
            assert exc.code() == status, (method, exc.code(), exc.details())
            assert exc.details() == detail, (method, exc.details())
    assert call("Unary")(payload, timeout=5) == payload
print("GRPC_PYTHON_UNARY_INTEROP=ok")
