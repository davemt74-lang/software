"""Local harness. Requires old and new HomeServer checkouts, PHP and a disposable MariaDB/MySQL fixture."""
from contextlib import contextmanager
import json
import os
from pathlib import Path
import socket
import subprocess
import sys
import tempfile
import time

import httpx

HERE = Path(__file__).resolve().parent


def seed():
    from app.database import initialize_database, db
    from app.services import pairing
    initialize_database()
    request = pairing.create_pairing_request("vp3", "Disposable R7", ["memory.read"])
    pairing.approve_pairing_request(request["request_id"])
    assert pairing.authenticate(request["claim_token"])
    with db() as connection:
        connection.execute("INSERT INTO agent_memory(memory_key,content,importance) VALUES ('r7','confirmed',1)")
    print(request["claim_token"])


def stage():
    from app.database import db
    from app.services import backups
    backup = backups.create_backup("r7-integration")
    with db() as connection:
        connection.execute("UPDATE agent_memory SET content='after' WHERE memory_key='r7'")
    with Path(backup["path"]).open("rb") as stream:
        assert backups.stage_restore(stream,backup["name"])["status"] == "pending_restart"


@contextmanager
def launch(root, env):
    from app.security import OWNER_CONTROL_TOKEN
    expected = subprocess.check_output([sys.executable, "-B", "-c",
        "from app.services.runtime_build import runtime_build_id; print(runtime_build_id())"],
        cwd=root, env=env, text=True).strip()
    with socket.socket() as sock:
        if sock.connect_ex(("127.0.0.1",4377)) == 0:
            raise RuntimeError("Fixture port occupied")
    cmd = [sys.executable, "-B", str(root / "desktop" / "launcher.py"), "--headless"]
    with subprocess.Popen(cmd,cwd=root,env=env,stdout=subprocess.DEVNULL) as server, \
            httpx.Client(base_url="http://127.0.0.1:4377",trust_env=False,timeout=10) as client:
        try:
            for _ in range(200):
                assert server.poll() is None
                try:
                    health = client.get("/api/v1/health").raise_for_status().json()
                    assert health["build_id"] == expected and health["ok"] and not health.get("recovery")
                    break
                except httpx.TransportError:
                    time.sleep(.2)
            else:
                raise TimeoutError("HomeServer fixture")
            client.post("/__owner/session",headers={"X-HomeServer-Owner":OWNER_CONTROL_TOKEN}).raise_for_status()
            yield client
            client.post("/api/v1/control/system/shutdown").raise_for_status()
            assert server.wait(timeout=30) == 0
        finally:
            if server.poll() is None:
                server.terminate()


def exercise(home, old, new):
    os.environ.update(HOME=str(home),USERPROFILE=str(home),LOCALAPPDATA=str(home),
                      HOMESERVER_DATA_DIR=str(home / "data"),NO_PROXY="127.0.0.1,localhost")
    sys.path.insert(0, str(new))
    def environment(root):
        return dict(os.environ,PYTHONPATH=str(root),PYSTRAY_BACKEND="dummy")
    secret = subprocess.check_output([sys.executable, "-B", __file__, "seed"],
                                     cwd=old,env=environment(old),text=True).strip()
    from app.services.remote_bridge import dispatch_remote_request
    from app.config import settings

    # Use a separate inherited socket for fixture authority. Credentials are
    # never included in a URL, command, test report or process environment.
    parent, child = socket.socketpair()
    parent.settimeout(90)
    with parent, child, subprocess.Popen(["php",str(HERE/"homeserver-readiness-r7.php"),
            "--fixture-fd",str(child.fileno())],pass_fds=(child.fileno(),)) as cloud:
        child.close()
        try:
            with parent.makefile("rb") as reader:
                parent.sendall(secret.encode()+b"\n")
                decision = None
                for index, root in enumerate((old,new,new)):
                    if index == 1:
                        subprocess.run([sys.executable,"-B",__file__,"stage"],cwd=new,
                                       env=environment(new),check=True,timeout=60)
                    with launch(root,environment(root)) as client:
                        if index:
                            result = client.get("/api/v1/control/backups").raise_for_status().json()["last_restore"]
                            assert result["status"] == "applied" and result["operation_id"]
                            decision = decision or result["operation_id"]
                            assert result["operation_id"] == decision
                        request = json.loads(reader.readline())
                        assert request["operation"] == "memory.read" and request["bearer_token"] == secret
                        response = dispatch_remote_request(request["operation"],request["payload"],request["bearer_token"])
                        assert response["status"] == 200 and response["ok"]
                        assert [r["content"] for r in response["payload"]["items"] if r["memory_key"]=="r7"] == ["confirmed"]
                        parent.sendall(json.dumps(response).encode()+b"\n")
                    assert settings.owner_secret_path.is_file()
            assert cloud.wait(timeout=40) == 0
        finally:
            if cloud.poll() is None:
                cloud.terminate()
    print("PASS baseline, restored candidate and restart read the same confirmed record with one saved identity")


if __name__ == "__main__":
    if (sys.argv[1:] and os.environ.get("VP3_R7_FIXTURE") == "1"
            and Path(os.environ["HOMESERVER_DATA_DIR"]).parent.name.startswith("hs-r7-integration-")):
        {"stage":stage,"seed":seed}[sys.argv[1]]()
    else:
        with tempfile.TemporaryDirectory(prefix="hs-r7-integration-") as tmp:
            os.environ["VP3_R7_FIXTURE"]="1"
            exercise(Path(tmp).resolve(),Path(os.environ["VP3_R7_BASE_HOMESERVER"]).resolve(strict=True),
                     Path(os.environ["VP3_INTEROP_HOMESERVER"]).resolve(strict=True))
