"""Actual Python -> verified HTTPS -> PHP -> SQLite interoperability acceptance.

The relay can discard an already committed response. Tests exercise durable
server idempotency rather than mocking the client or service implementation.
"""
import http.client
import http.server
import importlib.util
import json
import os
from pathlib import Path
import socket
import ssl
import subprocess
import tempfile
import threading
import time
import unittest

ROOT = Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location("kit_client", ROOT / "tools/connected-devices/client_v1.py")
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)
DeviceClient, DeviceError = module.DeviceClient, module.DeviceError
CONTRACT = json.loads((ROOT / "contracts/connected-devices/v1.json").read_text())


def free_port():
    with socket.socket() as probe:
        probe.bind(("127.0.0.1", 0))
        return probe.getsockname()[1]


class TLSRelay(http.server.BaseHTTPRequestHandler):
    fault = None
    discarded = 0
    changed = []

    def log_message(self, *_):
        pass  # Authorization, pairing verifiers and response bodies never log.

    def do_POST(self):
        raw = self.rfile.read(int(self.headers["Content-Length"]))
        request = json.loads(raw)
        action = request["action"]
        fault = type(self).fault
        headers = {key: self.headers[key] for key in
                   ("Content-Type", "Authorization", "X-VP3-Device-Session") if key in self.headers}
        upstream = http.client.HTTPConnection("127.0.0.1", self.server.php_port, timeout=10)
        try:
            upstream.request("POST", self.path, raw, headers)
            response = upstream.getresponse()
            status, body = response.status, response.read()
        finally:
            upstream.close()
        if fault and fault[0] == action:
            type(self).fault = None
            if fault[1] == "discard":
                type(self).discarded += 1
                self.close_connection = True
                return
            if fault[1] == "redirect":
                status, body = 302, b""
            elif fault[1] == "duplicate":
                body = b'{"ok":true,"ok":false}'
            elif fault[1] == "oversize":
                body = b" " * 16385
        self.send_response(status)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        if status == 302:
            self.send_header("Location", "https://must-not-follow.invalid/credentials")
        self.end_headers()
        self.wfile.write(body)


class ConnectedDeviceAcceptance(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.tmp = tempfile.TemporaryDirectory(prefix="vp3-device-tls-")
        base = Path(cls.tmp.name)
        cls.cert, cls.key = base / "cert.pem", base / "key.pem"
        subprocess.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes",
                        "-keyout", str(cls.key), "-out", str(cls.cert), "-days", "1",
                        "-subj", "/CN=localhost", "-addext", "subjectAltName=IP:127.0.0.1,DNS:localhost"],
                       check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        cls.php_port = free_port()
        cls.php_log = open(base / "php.log", "wb")
        cls.php = subprocess.Popen([os.environ.get("PHP_BINARY", "php"), "-S",
            "127.0.0.1:" + str(cls.php_port), "-t", str(ROOT),
            str(ROOT / "tests/fixtures/hardware-device-router-v1.php")],
            env={**os.environ, "VP3_HARDWARE_STORE_TEST_DB": str(base / "storage.sqlite"),
                 "STRIPE_SECRET_KEY": "", "VP3_HARDWARE_STRIPE_WEBHOOK_SECRET": ""},
            stdout=cls.php_log, stderr=cls.php_log)
        for _ in range(200):
            try:
                connection = http.client.HTTPConnection("127.0.0.1", cls.php_port, timeout=1)
                connection.request("GET", "/fixture/hardware-owned?hardware_owned=1&owner=2")
                response = connection.getresponse()
                response.read()
                if response.status == 200:
                    break
            except OSError:
                time.sleep(.03)
            finally:
                connection.close()
        else:
            cls.php.terminate()
            raise RuntimeError("Isolated PHP device fixture failed to start")
        cls.relay = http.server.ThreadingHTTPServer(("127.0.0.1", 0), TLSRelay)
        cls.relay.php_port = cls.php_port
        context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        context.load_cert_chain(cls.cert, cls.key)
        cls.relay.socket = context.wrap_socket(cls.relay.socket, server_side=True)
        cls.thread = threading.Thread(target=cls.relay.serve_forever, daemon=True)
        cls.thread.start()
        cls.endpoint = "https://127.0.0.1:" + str(cls.relay.server_port) + "/api/device-link-v1.php"

    @classmethod
    def tearDownClass(cls):
        cls.relay.shutdown()
        cls.relay.server_close()
        cls.thread.join(timeout=5)
        cls.php.terminate()
        cls.php.wait(timeout=10)
        cls.php_log.close()
        cls.tmp.cleanup()

    def owner(self, action, **data):
        connection = http.client.HTTPConnection("127.0.0.1", self.php_port, timeout=10)
        try:
            connection.request("POST", "/api/hardware-owned-devices-v1.php", json.dumps({
                "owner_id": 2, "csrf_token": "fixture-store-token-2", "action": action, **data}), {
                "Cookie": "hardware_store_owner=2", "Content-Type": "application/json",
                "X-VP3-Working-Attention": "fixture-store-binding-2"})
            response = connection.getresponse()
            result = json.loads(response.read())
            self.assertEqual(response.status, 200, result.get("code"))
            return result
        finally:
            connection.close()

    def paired(self, profile="audio-starter-v1", *, exchange_fault=False):
        client = DeviceClient(self.endpoint, ca_file=str(self.cert))
        self.addCleanup(self.safe_close, client)
        pair = client.start_pairing(profile)
        review = self.owner("pair_review", code=pair["code"])["pairing"]
        self.owner("pair_approve", code=pair["code"], pairing_id=review["id"],
                   profile=profile, kind="simulated", name="Python simulation", unit_id=None)
        if exchange_fault:
            TLSRelay.fault = ("pair_exchange", "discard")
        client.exchange()
        client.open()
        return client

    @staticmethod
    def safe_close(client):
        try:
            client.close()
        except DeviceError:
            pass

    def assert_code(self, code, work):
        with self.assertRaises(DeviceError) as error:
            work()
        self.assertEqual(error.exception.code, code)

    def test_https_validation_and_untrusted_certificate(self):
        for endpoint in [self.endpoint.replace("https:", "http:"), self.endpoint + "?token=private",
                         self.endpoint.replace("127.0.0.1:", "owner:secret@127.0.0.1:")]:
            self.assert_code("HTTPS_ENDPOINT_REQUIRED", lambda: DeviceClient(endpoint))
        client = DeviceClient(self.endpoint)
        self.assert_code("TLS_VERIFICATION_FAILED", lambda: client.start_pairing("audio-starter-v1"))

    def test_product_serial_only_on_manufactured_profile(self):
        client = DeviceClient(self.endpoint, ca_file=str(self.cert))
        self.assert_code("INVALID_MESSAGE", lambda: client.start_pairing("manufactured-v5"))
        self.assert_code("INVALID_MESSAGE", lambda: client.start_pairing("audio-starter-v1", serial="MAT-1"))
        pair = client.start_pairing("manufactured-v5", serial="MAT-1", kind="physical")
        review = self.owner("pair_review", code=pair["code"])["pairing"]
        self.assertEqual(review["profile"], "manufactured-v5")
        self.assertEqual(review["kind"], "physical")
        self.assertNotIn("serial", review)

    def test_two_profiles_real_report_ack_rotation_and_revocation(self):
        a = self.paired(exchange_fault=True)
        b = self.paired("screen-camera-starter-v1")
        a.report_simulated("audio-starter-v1", CONTRACT)
        b.report_simulated("screen-camera-starter-v1", CONTRACT)
        rows = {row["id"]: row for row in self.owner("list")["devices"]}
        self.assertNotEqual(a._grant["installation_id"], b._grant["installation_id"])
        self.assertEqual(len(rows[b._grant["device_id"]]["components"]), 7)
        self.assertFalse(rows[a._grant["device_id"]]["physical_verified"])
        self.owner("test", id=a._grant["device_id"], request_id=module._id(), agent_id=0, conversation_id=42)
        TLSRelay.fault = ("event", "discard")
        self.assertEqual(a.tick("audio-starter-v1", CONTRACT), 1)
        self.assertEqual(a.tick("audio-starter-v1", CONTRACT), 0)
        row = next(r for r in self.owner("list")["devices"] if r["id"] == a._grant["device_id"])
        self.assertEqual(row["connection_test"]["state"], "acknowledged")
        self.assertIsNotNone(row["connection_test"]["message_id"])
        old_bearer = a._grant["credential"]
        TLSRelay.fault = ("rotate", "discard")
        a.rotate()
        self.assertNotEqual(old_bearer, a._grant["credential"])
        self.assertEqual(a._grant["credential_generation"], 2)
        row = next(r for r in self.owner("list")["devices"] if r["id"] == a._grant["device_id"])
        self.owner("revoke", id=row["id"], expected_revision=row["revision"])
        self.assert_code("AUTHENTICATION_REQUIRED", lambda: a.tick("audio-starter-v1", CONTRACT))
        b.report_simulated("screen-camera-starter-v1", CONTRACT)
        self.assertEqual(b.tick("screen-camera-starter-v1", CONTRACT), 0)
        self.assertGreaterEqual(TLSRelay.discarded, 3)

    def test_redirect_duplicate_and_oversized_response_fail_closed(self):
        client = self.paired()
        for fault, code in [("redirect", "REDIRECT_REJECTED"),
                            ("duplicate", "INVALID_RESPONSE"), ("oversize", "INVALID_RESPONSE")]:
            TLSRelay.fault = ("policy", fault)
            self.assert_code(code, client.open)

    def test_uncertain_open_preserves_sequence_and_exact_event_retry(self):
        client = self.paired()
        TLSRelay.fault = ("open", "discard")
        client.open()
        TLSRelay.fault = ("event", "discard")
        receipt = client.report_simulated("audio-starter-v1", CONTRACT, speaker_error=True)
        self.assertEqual(receipt["sequence"], 1)
        self.assertEqual(client.event("device.heartbeat", {})["sequence"], 2)
        row = next(r for r in self.owner("list")["devices"] if r["id"] == client._grant["device_id"])
        speaker = next(c for c in row["components"] if c["id"] == "speaker")
        self.assertEqual(speaker["state"], "error")
        client.close()
        row = next(r for r in self.owner("list")["devices"] if r["id"] == row["id"])
        self.assertEqual(row["state"], "offline")

    def physical_client(self, profile="audio-starter-v1"):
        connection = http.client.HTTPConnection("127.0.0.1", self.php_port, timeout=10)
        try:
            connection.request("POST", "/api/hardware-owned-v1.php", json.dumps({"owner_id": 2,
                "csrf_token": "fixture-store-token-2", "action": "list"}), {
                "Cookie": "hardware_store_owner=2", "Content-Type": "application/json",
                "X-VP3-Working-Attention": "fixture-store-binding-2"})
            response = connection.getresponse()
            self.assertEqual(response.status, 200)
            response.read()
        finally:
            connection.close()
        units = self.owner("list")["units"]
        used = {row["owned_unit_id"] for row in self.owner("list")["devices"] if row["kind"] == "physical" and row["state"] != "revoked"}
        unit = next(row for row in units if row["profile"] == profile and row["id"] not in used)
        client = DeviceClient(self.endpoint, ca_file=str(self.cert))
        self.addCleanup(self.safe_close, client)
        pair = client.start_pairing(unit["profile"], kind="physical")
        review = self.owner("pair_review", code=pair["code"])["pairing"]
        self.owner("pair_approve", code=pair["code"], pairing_id=review["id"],
                   profile=unit["profile"], kind="physical", name="USB driver test", unit_id=unit["id"])
        client.exchange()
        client.open()
        return client

    def test_usb_report_policy_and_gateway_ack_never_invent_simulated_readings(self):
        client = self.physical_client()
        client.require_reporting()
        self.assert_code("INVALID_MESSAGE", lambda: client.report_simulated("audio-starter-v1", CONTRACT))
        report = {"firmware_version": "0.1.0", "sdk_version": "vp3-homeserver-usb-diagnostics-1",
                  "source": "usb_driver", "board_link": "connected",
                  "components": {"controller": {"state": "ready"}, "microphone": {"state": "unknown"},
                                 "speaker": {"state": "error", "error_code": "driver_unavailable"}, "power": {"state": "unknown"}}}
        TLSRelay.fault = ("event", "discard")
        client.event("device.state.report", report)
        row = next(r for r in self.owner("list")["devices"] if r["id"] == client._grant["device_id"])
        self.assertEqual(row["report_source"], "usb_driver")
        self.assertEqual(row["board_link"], "connected")
        self.assertFalse(row["physical_verified"])
        self.owner("test", id=row["id"], request_id=module._id(), agent_id=0, conversation_id=42)
        self.assertEqual(client.poll_acknowledgements(), 1)
        current = next(r for r in self.owner("list")["devices"] if r["id"] == row["id"])
        self.assertEqual(current["components"], row["components"])
        self.assertEqual(current["connection_test"]["state"], "acknowledged")
        previous = client._session.copy()
        client.open()
        current_session = client._session
        client._session = previous
        self.assert_code("SESSION_EXPIRED", client.require_reporting)
        client._session = current_session
        policy = current["permissions"]
        policy["device.state.report"] = False
        self.owner("permissions", id=row["id"], expected_revision=current["revision"], permissions=policy)
        self.assert_code("POLICY_CHANGED", client.require_reporting)
        self.owner("revoke", id=row["id"], expected_revision=current["revision"] + 1)

    def test_reporting_stays_independent_of_announcement_permissions(self):
        client = self.paired()
        row = next(r for r in self.owner("list")["devices"] if r["id"] == client._grant["device_id"])
        policy = row["permissions"]
        policy["announcement.receive"] = False
        policy["announcement.acknowledge"] = False
        self.owner("permissions", id=row["id"], expected_revision=row["revision"], permissions=policy)
        client.open()
        client.require_reporting()
        client.report_simulated("audio-starter-v1", CONTRACT)
        self.assertEqual(client.poll_acknowledgements(), 0)
        self.owner("revoke", id=row["id"], expected_revision=row["revision"] + 1)


if __name__ == "__main__":
    unittest.main(verbosity=2)
