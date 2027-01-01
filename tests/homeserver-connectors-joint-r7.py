"""Exercise native R7 reverse requests against Cloud's PHP handlers on loopback.

Run python3 -B tests/homeserver-connectors-joint-r7.py ../otro with httpx, PHP
CLI (pdo_mysql and mbstring), and the disposable VP3_CONNECTION_MYSQL_* service.
The database user must be able to create/drop a temporary database and triggers.
"""

import contextlib
import datetime
import http.client
import http.server
import json
import os
from pathlib import Path
import secrets
import shutil
import socket
import sqlite3
import subprocess
import sys
import tempfile
import threading
import time

HERE = Path(__file__).resolve()
ROOT = HERE.parents[1]
PHP = [os.environ.get("VP3_PHP_BINARY", "php"), "-d", "display_errors=stderr", "-d", "sendmail_path=/bin/false"]
LOOPBACK = "127.0.0.1"
SCHEDULE = "/api/homeserver-scheduling-v620.php"
COMMERCE = "/api/homeserver-commerce-agent-v1000.php"
CREATE = "booking.create"
FULFILL = "vp3.commerce.fulfillment.update"


def fixture(command):
    return subprocess.check_output([*PHP, HERE.with_suffix(".php"), command], timeout=60)


def native_clients(source, data):
    sys.dont_write_bytecode = True
    sys.path.insert(0, str(source))
    os.environ.update(HOME=str(data), LOCALAPPDATA=str(data), USERPROFILE=str(data),
                      HOMESERVER_DATA_DIR=str(data), NO_PROXY=LOOPBACK, no_proxy=LOOPBACK)
    from app.config import settings
    from app.services import vp3_scheduling_connector as scheduling, vp3_commerce_agent_connector as commerce

    for module in (scheduling, commerce):
        assert Path(module.__file__).resolve().is_relative_to(source)
    assert settings.data_dir == data and settings.db_path.parent == data
    data.mkdir()
    binding = secrets.token_hex(32)
    permissions = ("tools.execute", "scheduling.read", "scheduling.write",
                   "commerce.read", "commerce.order", "commerce.fulfill")
    with contextlib.closing(sqlite3.connect(settings.db_path)) as db:
        db.execute("CREATE TABLE paired_apps(id INTEGER, app_key TEXT, token_hash TEXT, status TEXT)")
        db.execute("INSERT INTO paired_apps VALUES(1,'vp3',?,'active')", (binding,))
        db.execute("CREATE TABLE app_permissions(paired_app_id INTEGER, permission TEXT, allowed INTEGER)")
        db.executemany("INSERT INTO app_permissions VALUES(1,?,1)", [(p,) for p in permissions])
        db.commit()
    return scheduling, commerce, binding


def post(port, path, body, authorization):
    assert path in (SCHEDULE, COMMERCE)
    with contextlib.closing(http.client.HTTPConnection(LOOPBACK, port, timeout=15)) as upstream:
        upstream.request("POST", path, body, {"Content-Type": "application/json", "Authorization": authorization})
        response = upstream.getresponse()
        return response.status, response.read()


class DropOnce(http.server.BaseHTTPRequestHandler):
    """Drop the socket only after the real PHP handler returned its complete reply."""

    def do_POST(self):
        body = self.rfile.read(int(self.headers["Content-Length"]))
        operation = json.loads(body)["operation"]
        status, reply = post(self.server.upstream, self.path, body, self.headers["Authorization"])
        self.server.requests.append((operation, status))
        if operation == self.server.drop:
            self.server.drop = None
            self.close_connection = True
            return
        self.send_response(status)
        self.send_header("Content-Type", "application/json")
        self.end_headers()
        self.wfile.write(reply)

    def log_message(self, *args):
        pass


@contextlib.contextmanager
def handlers(site):
    # Copy only the API entry points. Keep their original includes and replace
    # the application bootstrap so no deployment configuration can be loaded.
    (site / "api").mkdir(parents=True)
    (site / "includes").mkdir()
    (site / "includes/bootstrap.php").symlink_to(HERE.with_suffix(".php"))
    for endpoint in (SCHEDULE, COMMERCE):
        name = Path(endpoint).name
        shutil.copyfile(ROOT / "api" / name, site / "api" / name)
        include = name.replace("scheduling-", "scheduling-connector-")
        (site / "includes" / include).symlink_to(ROOT / "includes" / include)

    with socket.socket() as reservation:
        reservation.bind((LOOPBACK, 0))
        port = reservation.getsockname()[1]
    with subprocess.Popen([*PHP, "-S", f"{LOOPBACK}:{port}", "-t", site],
                          stderr=subprocess.DEVNULL) as process:
        try:
            for _ in range(100):
                if process.poll() is not None:
                    raise RuntimeError("PHP server failed to start")
                try:
                    with socket.create_connection((LOOPBACK, port), timeout=0.1):
                        break
                except OSError:
                    time.sleep(0.05)
            else:
                raise TimeoutError("PHP server did not become ready")
            with http.server.HTTPServer((LOOPBACK, 0), DropOnce) as proxy:
                proxy.upstream = port
                proxy.requests = []
                proxy.drop = None
                worker = threading.Thread(target=proxy.serve_forever, daemon=True)
                worker.start()
                try:
                    yield proxy
                finally:
                    proxy.shutdown()
                    worker.join()
        finally:
            process.terminate()


@contextlib.contextmanager
def refused(error, status=409, contains=""):
    try:
        yield
    except error as exc:
        assert exc.status_code == status and contains in str(exc), (exc.status_code, str(exc))
    else:
        raise AssertionError(f"Expected {error.__name__} ({status})")


def effects(expected):
    actual = json.loads(fixture("effects"))
    assert actual == {"bookings": expected, "fulfillments": expected}, actual


def exercise(proxy, config, scheduling, commerce, binding):
    base = f"http://{LOOPBACK}:{proxy.server_port}"
    for client, kind, path in ((scheduling, "scheduling", SCHEDULE), (commerce, "commerce", COMMERCE)):
        result = client.configure(base + path, pairing_token_hash=binding, **config[kind])
        assert result["configured"] and result["pairing_bound"]
        assert result["capabilities"] == sorted(config[kind]["capabilities"])
    day = datetime.datetime.now(datetime.timezone.utc).date() + datetime.timedelta(days=2)
    booking = {"event_type_id": 1, "guest_name": "Test", "guest_email": "test@example.invalid",
               "start_at_utc": f"{day} 10:00:00"}
    order = {"order_id": "1", "status": "fulfilled", "idempotency_key": "order-1"}
    for key in (1, [], None):
        invalid = (
            (SCHEDULE, "scheduling", {"operation": CREATE, "arguments": booking, "idempotency_key": key}),
            (COMMERCE, "commerce", {"operation": FULFILL, "arguments": dict(order, idempotency_key=key)}),
        )
        for path, kind, payload in invalid:
            status, _ = post(proxy.upstream, path, json.dumps(payload), "Bearer " + config[kind]["token"])
            assert status == 422, (kind, status)
    effects([])
    print("PASS both HTTP handlers refuse non-string idempotency keys before a write")

    proxy.drop = CREATE
    recovered = scheduling.request(CREATE, booking, idempotency_key="booking-1")
    assert proxy.requests == [(CREATE, 200), ("receipt.lookup", 200)], proxy.requests
    assert recovered["booking"]["booking_id"] == 1
    assert scheduling.request(CREATE, booking, idempotency_key="booking-1") == recovered
    with refused(scheduling.VP3SchedulingConnectorError, contains="different scheduling request"):
        scheduling.request(CREATE, dict(booking, guest_name="Changed"), idempotency_key="booking-1")
    print("PASS scheduling dropped reply, automatic lookup and explicit replay")

    # Commerce v1 has no receipt.lookup. No automatic retry may occur. Only
    # deliberate resubmission of the identical approved request can replay it.
    proxy.requests.clear()
    proxy.drop = FULFILL
    with refused(commerce.VP3CommerceAgentConnectorError, 503, "unreachable"):
        commerce.request(FULFILL, order)
    assert proxy.requests == [(FULFILL, 200)], proxy.requests
    effects([1])
    reviewed = commerce.request("vp3.commerce.order.get", {"order_id": "1"})
    assert reviewed["order"]["order_status"] == "fulfilled"
    replay = commerce.request(FULFILL, order)
    assert replay["order"]["order_id"] == "1" and replay["order"]["order_status"] == "fulfilled"
    assert replay["order"]["items"][0]["fulfillment_status"] == "fulfilled"
    with refused(commerce.VP3CommerceAgentConnectorError, contains="different commerce request"):
        commerce.request(FULFILL, dict(order, status="processing"))
    for state in ("fulfilled", "processing"):
        with refused(commerce.VP3CommerceAgentConnectorError, contains="later fulfillment stage"):
            commerce.request(FULFILL, dict(order, status=state, idempotency_key=f"new-{state}"))
    effects([1])
    print("PASS commerce dropped reply, order review, explicit replay and fresh-key duplicate rejection")

    second = dict(booking, start_at_utc=f"{day} 13:00:00")
    another = dict(order, order_id="2", idempotency_key="order-2")
    fixture("interrupt")
    proxy.requests.clear()
    proxy.drop = CREATE
    with refused(scheduling.VP3SchedulingConnectorError, contains="result unknown"):
        scheduling.request(CREATE, second, idempotency_key="booking-2")
    assert proxy.requests == [(CREATE, 503), ("receipt.lookup", 200)], proxy.requests
    proxy.requests.clear()
    proxy.drop = FULFILL
    with refused(commerce.VP3CommerceAgentConnectorError, 503, "unreachable"):
        commerce.request(FULFILL, another)
    assert proxy.requests == [(FULFILL, 409)], proxy.requests
    effects([1, 2])
    fixture("restore")
    with refused(scheduling.VP3SchedulingConnectorError, contains="Check the original scheduling"):
        scheduling.request(CREATE, second, idempotency_key="booking-2")
    with refused(commerce.VP3CommerceAgentConnectorError, contains="Check the original commerce"):
        commerce.request(FULFILL, another)
    effects([1, 2])
    print("PASS interrupted receipts stay uncertain, one committed effect per booking and fulfillment")


def main():
    if len(sys.argv) != 2 or not __debug__:
        raise SystemExit("Run python3 -B tests/homeserver-connectors-joint-r7.py /path/to/HomeServer without -O")
    source = Path(sys.argv[1]).resolve(strict=True)
    os.environ["VP3_JOINT_SCHEMA"] = "hs_joint_test_" + secrets.token_hex(8)
    with tempfile.TemporaryDirectory() as directory:
        home = Path(directory)
        clients = native_clients(source, home / "native")
        fixture("create")
        try:
            config = json.loads(fixture("seed"))
            with handlers(home / "site") as proxy:
                exercise(proxy, config, *clients)
        finally:
            fixture("drop")


if __name__ == "__main__":
    main()
