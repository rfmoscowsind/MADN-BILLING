import asyncio
import base64
import hmac
import json
import os
import re
import ssl
import sys
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from urllib.parse import urlsplit

PROFILE_DIR = Path(os.environ["OLT_PROFILE_DIR"])
sys.path.insert(0, str(PROFILE_DIR))
from monitor import R, Reader, utc

USER = os.environ["OLT_FACADE_USER"]
PASSWORD = os.environ["OLT_FACADE_PASSWORD"]
ALLOWED_CLIENT = os.environ["OLT_FACADE_ALLOWED_CLIENT"]
EXPECTED = "Basic " + base64.b64encode(f"{USER}:{PASSWORD}".encode()).decode()

async def snapshot(key):
    reader = Reader(key)
    hsgq = key == "h"
    root = R[key]
    table = root + ("2.1." if hsgq else "4.1.")
    state_root = table + ("5" if hsgq else "8")
    serial_root = table + ("15" if hsgq else "5")
    try:
        identity = await reader.identity()
        states_raw = await reader.col(state_root, 96)
        serials_raw = await reader.col(serial_root, 96)
        states = {oid[len(state_root) + 1:]: int(value) for oid, value in states_raw.items()}
        serials = {oid[len(serial_root) + 1:]: value.prettyPrint().strip().upper()
                   for oid, value in serials_raw.items()}
        if (not states or states.keys() != serials.keys() or set(states.values()) - {0, 1}
                or (hsgq and any(not 16777472 <= int(index) < 16777600 for index in states))
                or (not hsgq and any(not re.fullmatch(r"1\.[0-9]+", index) for index in states))):
            raise ValueError("unverified table")
        rows, seen = [], set()
        for index, online in states.items():
            serial = serials[index]
            if not re.fullmatch(r"[A-Z0-9]{4}[0-9A-F]{8}", serial):
                if online or serial != "":
                    raise ValueError("invalid serial")
                serial = None
            if serial is not None:
                if serial in seen:
                    raise ValueError("duplicate serial")
                seen.add(serial)
            rows.append({"serial": serial, "online": bool(online)})
        if any(row["online"] and row["serial"] is None for row in rows):
            raise ValueError("online serial missing")
        online = sum(states.values())
        device = {"id": "hsgq" if hsgq else "global", "model": identity["model"],
                  "uptime_ticks": identity["uptime_ticks"], "observed_at": utc(),
                  "total": len(states), "online": online, "offline": len(states) - online,
                  "distinct_serials": len(seen), "capacity": None}
        return {"device": device, "ons": rows}
    finally:
        reader.engine.close_dispatcher()

class Handler(BaseHTTPRequestHandler):
    def do_GET(self):
        if self.client_address[0] != ALLOWED_CLIENT:
            self.send_error(403)
            return
        if not hmac.compare_digest(self.headers.get("Authorization", ""), EXPECTED):
            self.send_response(401)
            self.send_header("WWW-Authenticate", 'Basic realm="OLT read-only"')
            self.end_headers()
            return
        path = urlsplit(self.path)
        if path.query or path.fragment:
            self.send_error(400)
            return
        try:
            if path.path == "/olts":
                async def both():
                    return await asyncio.gather(snapshot("h"), snapshot("g"))
                data = [result["device"] for result in asyncio.run(both())]
            elif path.path in ("/olts/hsgq/ons", "/olts/global/ons"):
                data = asyncio.run(snapshot("h" if path.path.startswith("/olts/hsgq/") else "g"))
            else:
                self.send_error(404)
                return
            body = json.dumps({"data": data}, separators=(",", ":")).encode()
            self.send_response(200)
            self.send_header("Content-Type", "application/json")
            self.send_header("Cache-Control", "no-store")
            self.send_header("Content-Length", str(len(body)))
            self.end_headers()
            self.wfile.write(body)
        except Exception:
            self.send_error(502)

    def do_POST(self):
        self.send_error(405)

    do_PUT = do_POST
    do_PATCH = do_POST
    do_DELETE = do_POST

    def log_message(self, *_args):
        pass

server = ThreadingHTTPServer((os.environ["OLT_FACADE_BIND"], int(os.environ.get("OLT_FACADE_PORT", "8443"))), Handler)
context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
context.load_cert_chain(os.environ["OLT_FACADE_CERT"], os.environ["OLT_FACADE_KEY"])
server.socket = context.wrap_socket(server.socket, server_side=True)
server.serve_forever()
