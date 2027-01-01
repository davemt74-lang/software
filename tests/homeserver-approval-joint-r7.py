"""Run python -B tests/homeserver-approval-joint-r7.py ../native with disposable VP3_CONNECTION_MYSQL_*."""

from contextlib import nullcontext
import json
import os
from pathlib import Path
import secrets
import subprocess
import sys
import tempfile
from unittest.mock import patch

from fastapi import FastAPI
from fastapi.testclient import TestClient


class Cloud:
    """Pass the native poll and result envelopes straight to the PHP relay."""

    def __init__(self, process):
        self.process = process

    def send(self, body):
        self.process.stdin.write(json.dumps(body) + "\n")
        self.process.stdin.flush()

    def receive(self):
        return json.loads(self.process.stdout.readline())

    def post(self, url, *, headers, json):
        assert json["approval_deadline_r7"] is True
        self.send(json)
        reply = self.receive()

        class Response:
            status_code = 200

            def json(self):
                return reply

        return Response()


def exercise(source, home):
    sys.dont_write_bytecode = True
    sys.path.insert(0, str(source))
    os.environ.update(HOME=str(home), USERPROFILE=str(home), LOCALAPPDATA=str(home), HOMESERVER_DATA_DIR=str(home))
    from app.approvals_api import router
    from app.config import settings
    from app.database import initialize_database
    from app.services import approvals, pairing, remote_bridge as bridge
    from app.services.https_bridge_session import save_https_session

    assert Path(bridge.__file__).resolve().is_relative_to(source)
    assert settings.data_dir == home and settings.db_path.parent == home
    initialize_database()
    # Only a synthetic app in the temporary SQLite store can review these requests.
    app = FastAPI()
    app.include_router(router)
    pair = pairing.create_pairing_request("vp3", "VP3", ["approvals.review", "memory.write", "tools.execute"])
    pairing.approve_pairing_request(pair["request_id"])
    token = pair["claim_token"]
    operations = {}
    for i, op in enumerate(("action.approve", "action.deny", "action.approve")):
        request = approvals.create_memory_write_request("app:vp3", {
            "memory_key": f"fixture-{i}", "content": f"synthetic record {i}", "importance": 0.5,
        })
        operations[request["result"]["request_id"]] = op
    session = secrets.token_hex(32)
    endpoint = "https://fixture.invalid/api/homeserver-https-poll-v1300.php"
    save_https_session(endpoint, session)
    worker = bridge.RemoteBridgeWorker()
    command = [os.environ.get("VP3_PHP_BINARY", "php"), "-d", "display_errors=stderr", Path(__file__).with_suffix(".php")]
    with TestClient(app) as local, subprocess.Popen(command, stdin=subprocess.PIPE, stdout=subprocess.PIPE, text=True) as php:
        cloud = Cloud(php)
        cloud.send({"session": session, "token": token, "operations": operations})
        worker._receive_https_exchange(cloud, endpoint, {}, session, {}, [])
        messages = worker._https_pending_exchange["requests"]
        assert len(messages) == 3
        results = []
        for i, message in enumerate(messages):
            assert message["request_id"][14] == "8" and type(message["expires_at"]) is int
            assert message["bearer_token"] == token
            assert message["payload"] == {"request_id": list(operations)[i]}
            assert operations[message["payload"]["request_id"]] == message["operation"]
            if i == 2:
                # The worker may have held a valid batch across a local storage retry.
                with patch.object(bridge.time, "time", return_value=message["expires_at"]):
                    try:
                        bridge._require_fresh_decision(message)
                    except bridge.RemoteBridgeError:
                        continue
                    raise AssertionError("Native worker accepted an expired approval")
            bridge._require_fresh_decision(message)
            # Only replace the HTTP transport. Use the real dispatcher and API router.
            with patch.object(bridge.httpx, "Client", lambda **kw: nullcontext(local)):
                result = bridge.dispatch_remote_request(message["operation"], message["payload"], token)
            assert result["ok"]
            results.append({"request_id": message["request_id"], **result})
        worker._receive_https_exchange(cloud, endpoint, {}, session, {}, results)
        assert not results and not worker._https_pending_exchange["requests"]
        assert cloud.receive() == ["executed", "denied", "unknown"]
        assert php.wait(timeout=10) == 0
    assert [approvals.get_request_for_source(key, "app:vp3")["status"] for key in operations] == ["executed", "denied", "pending"]
    print("PASS Cloud and native R7 approve, deny and hold an expired decision without redispatch")


if __name__ == "__main__":
    if len(sys.argv) != 2 or not __debug__:
        raise SystemExit(__doc__)
    with tempfile.TemporaryDirectory() as directory, patch("socket.socket.connect", side_effect=AssertionError("Unexpected socket")):
        exercise(Path(sys.argv[1]).resolve(strict=True), Path(directory).resolve())
