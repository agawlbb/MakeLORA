"""Real AMP service, Unix wakes, child authentication and WebSocket clients.

Uses a private synthetic SQLite database; no provider or production access.
"""
import base64
import hashlib
import http.server
import json
import os
from pathlib import Path
import socket
import sqlite3
import ssl
import struct
import subprocess
import tempfile
import threading
import queue
import time
import unittest

ROOT = Path(__file__).resolve().parents[1]
TOKEN = "b" * 64
DEVICE = "d" * 32


class EventTests(unittest.TestCase):
    def setUp(self):
        if not (ROOT / "vendor/amphp/websocket-server").exists():
            self.skipTest("Install server Composer dependencies to exercise the AMP service")
        self.temp = tempfile.TemporaryDirectory(prefix="makelora-events-")
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        self.private = self.root / "private"
        self.private.mkdir(mode=0o700)
        self.db = sqlite3.connect(self.root / "fixture.sqlite")
        self.addCleanup(self.db.close)
        self.db.executescript("""
            CREATE TABLE makelora_devices (id TEXT, token_hash TEXT, status TEXT, expires_at TEXT);
            CREATE TABLE makelora_generations (id TEXT, provider_id TEXT, status TEXT, retry_enabled INT,
                next_retry_at TEXT, next_check_at TEXT, recovery_count INT, manual_check_at TEXT);
            CREATE TABLE makelora_generation_recipes (generation_id TEXT, input_key TEXT, created_at TEXT);
            CREATE TABLE makelora_outputs (generation_id TEXT, deleted_at TEXT);
        """)
        self.db.execute("INSERT INTO makelora_devices VALUES (?,?,?,?)", (DEVICE, hashlib.sha256(TOKEN.encode()).hexdigest(), "active", "2099-01-01"))
        self.db.commit()
        with socket.socket() as probe:
            probe.bind(("127.0.0.1", 0))
            self.port = probe.getsockname()[1]
        self.config = self.root / "settings.php"
        self.config.write_text("<?php return " + self.php_array({
            "environment": "prototype", "open_management": True,
            "private_session_directory": str(self.private),
            "dsn": "sqlite:" + str(self.root / "fixture.sqlite"), "user": "", "password": "",
            "event_listen": f"127.0.0.1:{self.port}",
        }) + ";")
        self.env = dict(os.environ, MAKELORA_CONFIG=str(self.config))
        self.process = None
        self.clients = []
        self.addCleanup(self.stop)
        self.start()

    @staticmethod
    def php_array(values):
        return "json_decode(" + "'" + json.dumps(values).replace("'", "\\'") + "',true)"

    def start(self):
        self.process = subprocess.Popen(["php", str(ROOT / "bin/events.php")], env=self.env, stdout=subprocess.DEVNULL, stderr=subprocess.PIPE)
        for _ in range(150):
            if self.process.poll() is not None:
                self.fail(self.process.stderr.read().decode())
            try:
                with socket.create_connection(("127.0.0.1", self.port), timeout=.05):
                    return
            except OSError:
                time.sleep(.02)
        self.fail("Event service did not start")

    def stop(self):
        for client in self.clients:
            client.close()
        self.clients = []
        if self.process is not None:
            self.process.terminate()
            try:
                self.process.wait(timeout=8)
            except subprocess.TimeoutExpired:
                self.process.kill()
                self.process.wait(timeout=3)
            self.process.stderr.close()
            self.process = None

    def connect(self, token=TOKEN, origin=None):
        client = socket.create_connection(("127.0.0.1", self.port), timeout=3)
        self.clients.append(client)
        key = base64.b64encode(os.urandom(16)).decode()
        headers = ["GET /MakeLORA/events HTTP/1.1", f"Host: 127.0.0.1:{self.port}",
                   "Upgrade: websocket", "Connection: Upgrade", "Sec-WebSocket-Version: 13",
                   "Sec-WebSocket-Key: " + key]
        if token is not None:
            headers.append("Authorization: Bearer " + token)
        if origin:
            headers.append("Origin: " + origin)
        client.sendall(("\r\n".join(headers) + "\r\n\r\n").encode())
        response = b""
        while not response.endswith(b"\r\n\r\n"):
            response += client.recv(1)
        status = int(response.split(b" ")[1])
        if status == 101:
            accept = base64.b64encode(hashlib.sha1((key + "258EAFA5-E914-47DA-95CA-C5AB0DC85B11").encode()).digest())
            self.assertIn(accept.lower(), response.lower())
        return client, status

    @staticmethod
    def read_exact(client, size):
        data = b""
        while len(data) < size:
            part = client.recv(size - len(data))
            if not part:
                raise EOFError("WebSocket closed")
            data += part
        return data

    def frame(self, client):
        opcode, size = self.read_exact(client, 2)
        size &= 127
        if size == 126:
            size = struct.unpack("!H", self.read_exact(client, 2))[0]
        elif size == 127:
            size = struct.unpack("!Q", self.read_exact(client, 8))[0]
        self.assertLess(size, 4097)
        return opcode & 15, self.read_exact(client, size)

    def event(self, client):
        opcode, body = self.frame(client)
        self.assertEqual(opcode, 1)
        return json.loads(body)

    def notify(self, topic):
        # Exercise the actual durable publication and local IPC implementation.
        script = 'require $argv[1]; $config=require $argv[2]; notifyChange($argv[3]);'
        subprocess.run(["php", "-r", script, str(ROOT / "src/events.php"), str(self.config), topic], check=True, env=self.env)

    def test_authentication_and_origin(self):
        for token, origin in [(None, None), ("bad", None), ("a" * 64, None), (TOKEN, "https://other.example")]:
            _, status = self.connect(token, origin)
            self.assertIn(status, (401, 403))

    def test_outbox_acknowledgement_preserves_newer_publication(self):
        self.stop()
        script = '''require $argv[1]; $config=require $argv[2];
            notifyChange('gallery'); $first=pendingChanges();
            notifyChange('gallery'); acknowledgeChanges($first);
            if (array_keys(pendingChanges())!==['gallery']) exit(1);
            acknowledgeChanges(pendingChanges());
            file_put_contents(eventDirectory().'/datasets.pending',str_repeat('a',32));
            if (array_keys(pendingChanges())!==['datasets']) exit(2);
            acknowledgeChanges(pendingChanges());
            if (pendingChanges()!==[]) exit(3);'''
        subprocess.run(["php", "-r", script, str(ROOT / "src/events.php"), str(self.config)], check=True)

    def test_authentication_outage_is_retryable_instead_of_revoking_access(self):
        self.db.execute("DROP TABLE makelora_devices")
        self.db.commit()
        _, status = self.connect()
        self.assertEqual(status, 503)

    def test_initial_snapshot_idle_and_shared_notifications(self):
        first, status = self.connect()
        self.assertEqual(status, 101)
        self.assertEqual(self.event(first), {"type": "resync"})
        second, _ = self.connect()
        self.assertEqual(self.event(second), {"type": "resync"})
        first.settimeout(.15)
        with self.assertRaises(TimeoutError):
            first.recv(1)
        first.settimeout(3)
        self.notify("gallery")
        for client in [first, second]:
            event = self.event(client)
            self.assertEqual(event["type"], "changed")
            self.assertEqual(event["topics"], ["gallery"])
        # The short-lived operation processes disappear after reconciliation.
        children = Path(f"/proc/{self.process.pid}/task/{self.process.pid}/children")
        for _ in range(100):
            if not children.read_text().strip():
                break
            time.sleep(.02)
        self.assertEqual(children.read_text().strip(), "")

    def test_revocation_closes_existing_connection(self):
        client, _ = self.connect()
        self.event(client)
        self.db.execute("UPDATE makelora_devices SET status='revoked'")
        self.db.commit()
        self.notify("access")
        opcode, body = self.frame(client)
        self.assertEqual(opcode, 8)
        self.assertEqual(struct.unpack("!H", body[:2])[0], 1008)

    def test_restart_consumes_durable_marker_and_resynchronizes(self):
        self.stop()
        self.notify("datasets")
        marker = self.private / "events/datasets"
        self.assertTrue(marker.exists())
        self.start()
        client, status = self.connect()
        self.assertEqual(status, 101)
        self.assertEqual(self.event(client), {"type": "resync"})
        for _ in range(100):
            if not marker.exists():
                break
            time.sleep(.02)
        self.assertFalse(marker.exists())

    def test_filebeans_open_connection_drives_export_completion(self):
        self.stop()
        cert, key = self.root / "cert.pem", self.root / "key.pem"
        subprocess.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-keyout", str(key), "-out", str(cert), "-days", "1", "-subj", "/CN=localhost", "-addext", "subjectAltName=DNS:localhost"], check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        ini = self.root / "ini"
        ini.mkdir()
        (ini / "test.ini").write_text("curl.cainfo=" + str(cert) + "\nopenssl.cafile=" + str(cert))
        self.env["PHP_INI_SCAN_DIR"] = ":" + str(ini)
        changes = queue.Queue()
        connected = threading.Event()
        finished = threading.Event()
        state = {"status": "processing", "reads": 0, "connections": 0}

        class FileBeans(http.server.BaseHTTPRequestHandler):
            protocol_version = "HTTP/1.1"

            def log_message(self, *_):
                pass

            def do_GET(self):
                if self.headers.get("Authorization") != "Bearer synthetic-filebeans-token":
                    self.send_error(401)
                    return
                if self.path == "/v1/datasets/events":
                    accept = base64.b64encode(hashlib.sha1((self.headers["Sec-WebSocket-Key"] + "258EAFA5-E914-47DA-95CA-C5AB0DC85B11").encode()).digest()).decode()
                    self.send_response(101)
                    self.send_header("Upgrade", "websocket")
                    self.send_header("Connection", "Upgrade")
                    self.send_header("Sec-WebSocket-Accept", accept)
                    self.end_headers()
                    state["connections"] += 1
                    connected.set()
                    while not finished.is_set():
                        payload = b'{"type":"datasets_changed"}'
                        self.wfile.write(bytes([0x81, len(payload)]) + payload)
                        self.wfile.flush()
                        try:
                            changes.get(timeout=4)
                        except queue.Empty:
                            break
                    self.close_connection = True
                elif self.path == "/v1/datasets/jobs/export-fixture":
                    state["reads"] += 1
                    body = json.dumps({"state": state["status"], "result": {"source": "fixture", "path": "/rendered"}}).encode()
                    self.send_response(200)
                    self.send_header("Content-Type", "application/json")
                    self.send_header("Content-Length", str(len(body)))
                    self.end_headers()
                    self.wfile.write(body)
                else:
                    self.send_error(404)

        upstream = http.server.ThreadingHTTPServer(("127.0.0.1", 0), FileBeans)
        context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        context.load_cert_chain(cert, key)
        upstream.socket = context.wrap_socket(upstream.socket, server_side=True)
        threading.Thread(target=upstream.serve_forever, daemon=True).start()
        self.addCleanup(upstream.server_close)
        self.addCleanup(upstream.shutdown)
        self.addCleanup(lambda: (finished.set(), changes.put(None)))
        (self.private / "filebeans.json").write_text(json.dumps({"url": f"https://localhost:{upstream.server_port}", "token": "synthetic-filebeans-token", "sources": ["fixture"]}))
        project = self.private / "datasets" / ("a" * 32)
        project.mkdir(parents=True)
        manifest = project / "project.json"
        manifest.write_text(json.dumps({"id": "a" * 32, "revision": 1, "exportRevision": 1,
                                        "exportJob": "export-fixture", "exportStatus": "queued"}))
        self.start()
        self.assertTrue(connected.wait(timeout=3), "Server must connect without an app client")
        client, status = self.connect()
        self.assertEqual(status, 101)
        self.event(client)
        for _ in range(150):
            if json.loads(manifest.read_text())["exportStatus"] == "processing":
                break
            time.sleep(.02)
        self.assertEqual(json.loads(manifest.read_text())["exportStatus"], "processing")
        state["status"] = "ready"
        changes.put(None)
        for _ in range(150):
            if json.loads(manifest.read_text())["exportStatus"] == "ready":
                break
            time.sleep(.02)
        saved = json.loads(manifest.read_text())
        self.assertEqual(saved["exportStatus"], "ready")
        self.assertEqual(saved["exportResult"], {"source": "fixture", "path": "/rendered"})
        self.assertEqual(state["connections"], 1)
        for _ in range(4):
            event = self.event(client)
            if "datasets" in event.get("topics", []):
                break
        else:
            self.fail("App did not receive dataset invalidation")
        reads = state["reads"]
        changes.put(None)  # completed jobs are no longer fetched
        time.sleep(.15)
        self.assertEqual(state["reads"], reads)
