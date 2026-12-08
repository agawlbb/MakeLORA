"""Real PHP request streams and local wakes against disposable SQLite state."""
import base64
import hashlib
import http.client
import http.server
import json
import os
from pathlib import Path
import queue
import select
import signal
import socket
import sqlite3
import ssl
import subprocess
import tempfile
import threading
import time
import unittest
import urllib.parse

ROOT = Path(__file__).resolve().parents[1]
JOB = "a" * 64

class WatchTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory(prefix="ml-watch-")
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        self.private = self.root / "private"
        self.private.mkdir(mode=0o700)
        self.db = sqlite3.connect(self.root / "db.sqlite")
        self.addCleanup(self.db.close)
        self.db.executescript("""
            CREATE TABLE makelora_devices(id TEXT,token_hash TEXT,status TEXT,expires_at TEXT);
            CREATE TABLE makelora_generations(id TEXT,provider_id TEXT,status TEXT,logs TEXT,created_at TEXT,
                dismissed_at TEXT,retry_enabled INT,retry_payload_key TEXT,retry_cancelled_at TEXT,next_retry_at TEXT,retry_until TEXT);
        """)
        for i in range(6):
            token = str(i) * 64
            self.db.execute("INSERT INTO makelora_devices VALUES(?,?,?,?)", (str(i), hashlib.sha256(token.encode()).hexdigest(), "active", "2099-01-01"))
        self.db.execute("INSERT INTO makelora_generations VALUES(?,?,?,?,datetime('now'),NULL,0,NULL,NULL,NULL,NULL)", (JOB, "provider", "processing", "Rendering"))
        self.db.commit()
        self.config = self.root / "settings.php"
        config = {"environment": "prototype", "open_management": True,
                  "private_session_directory": str(self.private), "dsn": "sqlite:" + str(self.root / "db.sqlite"), "user": "", "password": ""}
        self.config.write_text("<?php return json_decode('" + json.dumps(config) + "',true);")
        self.env = dict(os.environ, MAKELORA_CONFIG=str(self.config), PHP_CLI_SERVER_WORKERS="6")
        self.php = None
        self.connections = []
        self.addCleanup(self.stop)

    def start(self):
        with socket.socket() as s:
            s.bind(("127.0.0.1", 0)); self.port = s.getsockname()[1]
        self.php = subprocess.Popen(["php", "-d", "output_buffering=1048576", "-S", f"127.0.0.1:{self.port}", "-t", str(ROOT / "public")], env=self.env,
                                    stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, start_new_session=True)
        for _ in range(100):
            try:
                with socket.create_connection(("127.0.0.1", self.port), timeout=.1): return
            except OSError: time.sleep(.02)
        self.fail("PHP did not start")

    def stop(self):
        for c in self.connections: c.close()
        if self.php is not None:
            os.killpg(self.php.pid, signal.SIGTERM)
            self.php.wait(timeout=5)

    def connect(self, token="0", action="generation_watch", **params):
        if action == "generation_watch": params.setdefault("ids", JOB)
        c = http.client.HTTPConnection("127.0.0.1", self.port, timeout=4)
        self.connections.append(c)
        c.request("GET", "/api.php?" + urllib.parse.urlencode(dict(action=action, **params)), headers={"Authorization": "Bearer " + token * 64})
        return c, c.getresponse()

    def event(self, response):
        while True:
            line = response.readline()
            if not line: self.fail("Stream ended before its event")
            if line.startswith(b"data: "): return json.loads(line[6:])

    def wake(self, topic="gallery"):
        source = "$config=require $argv[1];require $argv[2];notifyChange($argv[3]);"
        subprocess.run(["php", "-r", source, str(self.config), str(ROOT / "src/events.php"), topic], env=self.env, check=True)

    def test_callback_signal_updates_then_releases_request_without_outbox(self):
        self.start()
        c, response = self.connect()
        self.assertEqual(response.status, 200)
        self.assertTrue(self.event(response)["pending"])
        self.db.execute("UPDATE makelora_generations SET status='succeeded'"); self.db.commit()
        self.wake()
        self.assertFalse(self.event(response)["pending"])
        self.assertEqual(response.read(), b"\n")
        self.assertFalse(list(self.private.glob("live-*.sock")))
        self.assertFalse((self.private / "events").exists())
        self.assertFalse((self.private / "work/requested").exists())

    def test_client_cancellation_releases_waiting_php_request(self):
        self.start()
        connection, response = self.connect()
        self.assertTrue(self.event(response)["pending"])
        response.close(); connection.close()
        deadline = time.monotonic() + 32
        while list(self.private.glob("live-*.sock")) and time.monotonic() < deadline:
            time.sleep(.05)
        self.assertFalse(list(self.private.glob("live-*.sock")), "Disconnect must release its worker and socket")
        self.assertFalse((self.private / "work/requested").exists())

    def test_history_cannot_keep_a_request_open(self):
        self.db.execute("UPDATE makelora_generations SET provider_id=NULL,status='starting',dismissed_at=datetime('now'),created_at='2026-01-01'"); self.db.commit()
        self.start()
        _, response = self.connect()
        self.assertFalse(self.event(response)["pending"])
        self.assertEqual(response.read(), b"\n")
        self.assertFalse(list(self.private.glob("live-*.sock")))

    def test_revocation_ends_existing_stream(self):
        self.start()
        _, response = self.connect()
        self.event(response)
        self.db.execute("UPDATE makelora_devices SET status='revoked' WHERE id='0'"); self.db.commit()
        self.wake("access")
        self.assertEqual(self.event(response)["type"], "denied")
        response.read()
        self.assertFalse(list(self.private.glob("live-*.sock")))

    def test_worker_capacity_and_device_duplicate_are_bounded(self):
        self.start()
        responses = []
        for i in range(4):
            _, response = self.connect(str(i))
            self.assertEqual(response.status, 200); self.event(response); responses.append(response)
        _, duplicate = self.connect("0")
        self.assertEqual(duplicate.status, 429); duplicate.read()
        _, full = self.connect("4")
        self.assertEqual(full.status, 503); full.read()
        self.assertEqual(len(list(self.private.glob("live-*.sock"))), 4)
        self.db.execute("UPDATE makelora_generations SET status='failed'"); self.db.commit(); self.wake()
        for response in responses:
            self.assertFalse(self.event(response)["pending"]); response.read()

    def test_unauthorized_and_invalid_requests_never_allocate_streams(self):
        self.start()
        _, response = self.connect("f")
        self.assertEqual(response.status, 401); response.read()
        _, response = self.connect(ids="not-a-generation")
        self.assertEqual(response.status, 400); response.read()
        self.assertFalse(list(self.private.glob("live-*.sock")))

    def test_filebeans_connection_exists_only_during_pending_export_request(self):
        cert, key = self.root / "cert.pem", self.root / "key.pem"
        subprocess.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-keyout", str(key), "-out", str(cert), "-days", "1", "-subj", "/CN=localhost", "-addext", "subjectAltName=DNS:localhost"], check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        ini = self.root / "ini"; ini.mkdir()
        (ini / "test.ini").write_text("curl.cainfo=" + str(cert) + "\nopenssl.cafile=" + str(cert))
        self.env["PHP_INI_SCAN_DIR"] = ":" + str(ini)
        changes = queue.Queue(); finished = threading.Event(); connected = threading.Event(); disconnected = threading.Event()
        state = {"status": "processing", "reads": 0, "connections": 0}
        class FileBeans(http.server.BaseHTTPRequestHandler):
            protocol_version = "HTTP/1.1"
            def log_message(self, *_): pass
            def do_GET(self):
                if self.headers.get("Authorization") != "Bearer synthetic-filebeans-token": self.send_error(401); return
                if self.path == "/v1/datasets/events":
                    accept = base64.b64encode(hashlib.sha1((self.headers["Sec-WebSocket-Key"] + "258EAFA5-E914-47DA-95CA-C5AB0DC85B11").encode()).digest()).decode()
                    self.send_response(101); self.send_header("Upgrade", "websocket"); self.send_header("Connection", "Upgrade"); self.send_header("Sec-WebSocket-Accept", accept); self.end_headers()
                    state["connections"] += 1; connected.set()
                    payload = b'{"type":"datasets_changed"}'
                    self.wfile.write(bytes([0x81, len(payload)]) + payload); self.wfile.flush()
                    while not finished.is_set():
                        if select.select([self.connection], [], [], .03)[0]:
                            self.rfile.read(1); disconnected.set(); break
                        try: changes.get_nowait()
                        except queue.Empty: continue
                        self.wfile.write(bytes([0x81, len(payload)]) + payload); self.wfile.flush()
                    self.close_connection = True
                elif self.path == "/v1/datasets/jobs/export-fixture":
                    state["reads"] += 1
                    body = json.dumps({"state": state["status"], "result": {"source": "fixture", "path": "/rendered"}}).encode()
                    self.send_response(200); self.send_header("Content-Type", "application/json"); self.send_header("Content-Length", str(len(body))); self.end_headers(); self.wfile.write(body)
                else: self.send_error(404)
        upstream = http.server.ThreadingHTTPServer(("127.0.0.1", 0), FileBeans)
        context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER); context.load_cert_chain(cert, key)
        upstream.socket = context.wrap_socket(upstream.socket, server_side=True)
        threading.Thread(target=upstream.serve_forever, daemon=True).start()
        self.addCleanup(upstream.server_close); self.addCleanup(upstream.shutdown)
        self.addCleanup(lambda: (finished.set(), changes.put(None)))
        (self.private / "filebeans.json").write_text(json.dumps({"url": f"https://localhost:{upstream.server_port}", "token": "synthetic-filebeans-token", "sources": ["fixture"]}))
        project = self.private / "datasets" / ("a" * 32); project.mkdir(parents=True)
        manifest = project / "project.json"
        manifest.write_text(json.dumps({"id": "a" * 32, "revision": 1, "exportRevision": 1, "exportJob": "export-fixture", "exportStatus": "queued"}))
        self.start()
        self.assertEqual(state["connections"], 0)
        _, response = self.connect(action="dataset_watch", id="a" * 32)
        self.assertTrue(self.event(response)["pending"])
        self.assertTrue(connected.wait(3))
        self.assertTrue(self.event(response)["pending"])  # initial FileBeans snapshot
        time.sleep(.1)
        reads = state["reads"]; time.sleep(.2)
        self.assertEqual(state["reads"], reads, "No periodic FileBeans status query")
        state["status"] = "ready"; changes.put(None)
        self.assertFalse(self.event(response)["pending"]); response.read()
        self.assertEqual(json.loads(manifest.read_text())["exportStatus"], "ready")
        self.assertFalse(list(self.private.glob("live-*.sock")))
        self.assertEqual(state["connections"], 1)
        self.assertEqual(state["reads"], reads + 1)
        changes.put(None)
        self.assertTrue(disconnected.wait(3))

if __name__ == "__main__": unittest.main()
