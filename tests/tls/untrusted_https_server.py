#!/usr/bin/env python3
"""Accept HTTPS with a certificate that is not in the default trust store.

Records each completed HTTP request and each handshake that fails certificate
checks. Speaks only to the local client that connects. Does not open any
outbound connection.
"""
import os
import socket
import ssl
import sys
import time
from pathlib import Path

cert, key, capture_dir, ready_path, port = sys.argv[1:6]
port = int(port)
capture = Path(capture_dir)
capture.mkdir(parents=True, exist_ok=True)
os.chmod(capture, 0o777)
context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
context.load_cert_chain(cert, key)
bind = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
bind.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
bind.bind(("127.0.0.1", port))
bind.listen(50)
bind.settimeout(0.5)
ready = Path(ready_path)
ready.write_text("ready\n")
sequence = 0
while ready.exists():
    try:
        client, _addr = bind.accept()
    except socket.timeout:
        continue
    sequence += 1
    stamp = "%d-%d" % (time.time_ns(), sequence)
    try:
        tls = context.wrap_socket(client, server_side=True)
    except Exception as exc:
        (capture / (stamp + ".handshake")).write_text(str(exc))
        try:
            client.close()
        except Exception:
            pass
        continue
    tls.settimeout(2)
    data = b""
    try:
        while b"\r\n\r\n" not in data and len(data) < 200000:
            chunk = tls.recv(8192)
            if not chunk:
                break
            data += chunk
    except Exception:
        pass
    (capture / (stamp + ".http")).write_text(data.decode("latin1", errors="replace"))
    body = b"[]"
    resp = (
        b"HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: "
        + str(len(body)).encode("ascii")
        + b"\r\nConnection: close\r\n\r\n"
        + body
    )
    try:
        tls.sendall(resp)
    except Exception:
        pass
    try:
        tls.close()
    except Exception:
        pass
bind.close()
