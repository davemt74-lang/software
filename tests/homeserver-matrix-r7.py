"""Cross two reviewed revisions each of Cloud, HomeServer and phone on disposable data.

Usage: python -B tests/homeserver-matrix-r7.py ../otro --engine mariadb
Supply a disposable loopback MariaDB/MySQL via VP3_CONNECTION_MYSQL_{DSN,USER,PASSWORD}.
Requires both local Git snapshots, the HomeServer Python environment, PHP and Node.
No live deployment, customer pairing, physical certification or real model is involved.
Revisions 0 and 1 are previous and candidate respectively. Success means the controlled
probes ran and met the supported combinations. Also require the older pair to reject
both outstanding and newly submitted exact requests with the queue guard installed.
"""
import argparse
from contextlib import contextmanager, ExitStack
import hashlib
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import json
import os
from pathlib import Path
import re
import runpy
import secrets
import subprocess
import sys
import tempfile
import threading
import time

HERE = Path(__file__).resolve()
QUALIFICATION = runpy.run_path(str(HERE.parents[1]/"tools/homeserver-qualification-r7.py"))
DEFAULT, PICK = "stock:a", "second:b"


class Model(BaseHTTPRequestHandler):
    """Synthetic local Ollama responses with a distinct configured and requested model."""
    def log_message(self, *args):
        pass

    def respond(self, body):
        data = json.dumps(body).encode()
        self.send_response(200)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(data)))
        self.end_headers()
        self.wfile.write(data)

    def do_GET(self):
        if self.path not in ("/api/tags", "/api/ps"):
            return self.send_error(404)
        self.respond(dict(models=[dict(name=name, model=name, size=999, digest=digit*64)
                                  for name, digit in ((DEFAULT, "a"), (PICK, "b"))]))

    def do_POST(self):
        body = json.loads(self.rfile.read(int(self.headers["Content-Length"])))
        if self.path == "/api/show":
            return self.respond(dict(details=dict(format="gguf"), model_info={"general.architecture": "fixture"},
                                     capabilities=["completion"]))
        if self.path != "/api/chat":
            return self.send_error(404)
        self.server.used.append(body["model"])
        self.respond(dict(model=body["model"], done=True, prompt_eval_count=7, eval_count=3,
                          message=dict(role="assistant", content="synthetic-private-result")))


def native():
    """Run each source revision in a separate interpreter against the same test profile."""
    workspace = Path.cwd().parent
    if not workspace.name.startswith("r7-combination-") or Path.cwd().name not in ("w0", "w1"):
        raise RuntimeError("Disposable checkout required")
    sys.path.insert(0, str(Path.cwd()))
    profile = workspace / "home"
    profile.mkdir(exist_ok=True)
    os.environ.update(HOME=str(profile), USERPROFILE=str(profile), LOCALAPPDATA=str(profile),
                      NO_PROXY="*", no_proxy="*", HOMESERVER_DATA_DIR=str(profile/"data"))
    import uvicorn
    from app.database import initialize_database, db
    from app.services import pairing, https_bridge_session as sessions, remote_bridge as bridge, providers
    from app.bridge import app
    assert bridge.settings.data_dir.resolve() == profile / "data"
    conn = json.loads(input())
    initialize_database()
    if "app" not in conn:
        request = pairing.create_pairing_request("vp3", "R7 disposable", ["memory.read", "agent.chat"])
        pairing.approve_pairing_request(request["request_id"])
        conn.update(app=request["claim_token"], device=bridge.load_or_create_remote_identity()["device_id"])
        sessions.save_https_session("https://127.0.0.1:8999/relay", conn["session"])
        with db() as c:
            c.execute("INSERT INTO agent_memory(memory_key,content,importance) VALUES ('r7','confirmed',1)")
    identity = pairing.authenticate(conn["app"])
    assert identity and bridge.load_or_create_remote_identity()["device_id"] == conn["device"]
    assert sessions.https_session_matches(conn["session"])

    # Disable service startup jobs. Real local routes listen only on an ephemeral loopback port.
    model = ThreadingHTTPServer(("127.0.0.1", 0), Model)
    model.used = []
    threading.Thread(target=model.serve_forever, daemon=True).start()
    providers.save_ollama(f"http://127.0.0.1:{model.server_port}", DEFAULT, True)
    config = uvicorn.Config(app, host="127.0.0.1", port=0, lifespan="off", log_level="error", access_log=False)
    server = uvicorn.Server(config)
    thread = threading.Thread(target=server.run, daemon=True)
    thread.start()
    for _ in range(250):
        if server.started:
            break
        time.sleep(.02)
    assert server.started
    object.__setattr__(bridge.settings, "port", server.servers[0].sockets[0].getsockname()[1])
    object.__setattr__(bridge.settings, "host", "127.0.0.1")
    worker = bridge.RemoteBridgeWorker()

    class Pipe:
        """Use the real poll and receipt serialization, replacing only the remote socket."""
        def post(self, endpoint, headers, **kwargs):
            import httpx
            emit(dict(poll=kwargs["json"]))
            return httpx.Response(200, json=json.loads(input()))

    emit(conn)
    try:
        for line in sys.stdin:
            cmd = json.loads(line)
            if "choices" in cmd:
                from app.services.adaptive_model_inventory_v1 import collect_inventory
                emit(collect_inventory())
            elif "execute" in cmd:
                r = cmd["execute"]
                assert r["bearer_token"] == conn["app"]
                assert r["operation"] in ("memory.read", "agent.chat", "agent.infer.local")
                try:
                    reply = bridge.dispatch_remote_request(r["operation"], r["payload"], r["bearer_token"])
                except bridge.RemoteBridgeError as exc:
                    # The real HTTPS worker translates a dispatch refusal into a 400 receipt.
                    reply = dict(status=400, ok=False, payload={"detail":str(exc)})
                status=cmd.get("expect",200)
                assert reply["ok"]==(status==200) and reply["status"]==status, (r["operation"], reply["status"])
                emit(dict(request_id=r["request_id"], **reply))
            else:
                caps = {"features":["agent.chat","agent.delegation.v1"],"inference":{"available":True}} if cmd["inventory"] else {}
                pending = cmd["pending"]
                worker._receive_https_exchange(Pipe(), "fixture", {}, conn["session"], caps, pending)
                assert not pending and sessions.https_session_matches(conn["session"])
                assert pairing.authenticate(conn["app"]) == identity
                emit(dict(requests=worker._https_pending_exchange["requests"], used=model.used))
    finally:
        server.should_exit = True
        thread.join(4)
        model.shutdown()
        model.server_close()


def emit(value, out=None):
    print(json.dumps(value), file=out or sys.stdout, flush=True)


def git(repo, *args):
    return subprocess.check_output(["git","-C",str(repo),*args]).decode().strip()


def stage(repo, target, sha, *paths):
    assert re.fullmatch("[a-f0-9]{40}",sha)
    target.mkdir()
    # Pinned local trees only. Stage the selected paths, never the owner's data.
    with subprocess.Popen(["git","-C",str(repo),"archive",sha,"--",*paths],stdout=subprocess.PIPE) as archive:
        subprocess.run(["tar","-xf","-","-C",str(target)],stdin=archive.stdout,check=True)
        assert archive.wait()==0


def local_env():
    keys={"PATH","PYTHONPATH","PYSTRAY_BACKEND","LANG","LC_ALL","LD_LIBRARY_PATH",
          "TMPDIR","PHPRC","PHP_INI_SCAN_DIR","SYSTEMROOT","WINDIR"}
    return {k:v for k,v in os.environ.items() if k in keys}


@contextmanager
def service(cmd, root):
    env = local_env()
    if cmd[0] == "php":
        for key in ("VP3_CONNECTION_MYSQL_DSN", "VP3_CONNECTION_MYSQL_USER", "VP3_CONNECTION_MYSQL_PASSWORD"):
            if key in os.environ:
                env[key]=os.environ[key]
    with subprocess.Popen(cmd,cwd=root,env=env,stdin=subprocess.PIPE,stdout=subprocess.PIPE,text=True) as proc:
        try:
            yield proc
        finally:
            proc.stdin.close()
            try:
                code=proc.wait(timeout=12)
            except subprocess.TimeoutExpired:
                proc.kill()
                raise
            if code:
                raise RuntimeError(f"Fixture {root.name} stopped with {code}")


def ask(proc, **data):
    emit(data,proc.stdin)
    answer=proc.stdout.readline()
    if not answer:
        raise RuntimeError("Fixture exited before returning a result")
    return json.loads(answer)


def exercise(host, cloud, root, cloud_id, windows_id, phone_id):
    def poll(inventory, pending=None):
        body=ask(host,inventory=inventory,pending=pending or [])["poll"]
        assert bool(body.get("executor_r7"))==bool(windows_id)
        reply=ask(cloud,command="poll",body=body)
        return ask(host,**reply)

    start=poll(False)
    assert not start["requests"]
    bare=ask(cloud,command="status",inventory=False)
    assert bare["state"]=="Connected"
    calls=start["used"]
    ids=[]
    for kind in ("memory","default","selected"):
        exact=kind=="selected"
        inventory=exact
        op="memory.read" if kind=="memory" else "agent.chat"
        payload={} if kind=="memory" else dict(message="Test owner",external_conversation_id="vp3:11",
                delegation={"name":"Test"},cloud_allowed=False)
        if exact:
            choices=ask(cloud,command="choices",inventory=ask(host,choices=True))["offered"]
            assert (PICK in choices)==bool(windows_id), choices
            if not windows_id and not cloud_id:
                selection="not_offered"
                assert poll(True)=={"requests":[],"used":calls}
                ask(cloud,command="status",inventory=True)
                continue
            payload["chat_model_v1"]=PICK
        request_id=ask(cloud,command="queue",operation=op,payload=payload)["id"]
        batch=poll(inventory)
        status=ask(cloud,command="status",inventory=inventory)
        assert status["state"]=="Connected"
        # R7 Cloud deliberately refuses exact requests on a legacy receiver with no execution attestation.
        if exact and cloud_id and not windows_id:
            assert not batch["requests"] and batch["used"]==calls
            assert ask(cloud,command="result",id=request_id,exact=True)["status"]=="expired"
            selection="held_without_rerouting"
            continue
        (request,)=batch["requests"]
        assert request["operation"]==op and request["request_id"]==request_id
        receipt=ask(host,execute=request)
        if op=="agent.chat":
            calls=calls+[PICK if exact else DEFAULT]
            ids.append(request_id)
        for _ in range(2):
            after=poll(inventory,[receipt])
            assert not after["requests"] and after["used"]==calls, (kind,len(after["used"]))
        assert ask(cloud,command="result",id=request_id,exact=exact)["status"]=="completed"
        if exact:
            selection="verified_receipt" if cloud_id else "legacy_model_observed"
    report=ask_phone(root,cloud_id,phone_id,ids,bare["caption"])
    return dict(cloud=cloud_id,windows_source=windows_id,phone=phone_id,receipt_replays=len(ids)+1,
                home_record="preserved",ddd="connected_with_and_without_inventory",default_model=DEFAULT,
                selected_model=selection,provider_calls=len(ids),phone_checks=report)


def ask_phone(root, c, p, ids, caption):
    reply=subprocess.run(["node",str(HERE.with_suffix(".mjs")),str(root/f"c{c}"),str(root/f"p{p}")],
                         text=True,input=json.dumps(dict(ids=ids,caption=caption,cloud=c,phone=p)),env=local_env(),
                         stdout=subprocess.PIPE,check=True,timeout=15)
    return json.loads(reply.stdout)


def reserve_exact(cloud):
    payload=dict(message="Synthetic stale selection",external_conversation_id="vp3:11",
                 delegation={"name":"Test"},cloud_allowed=False,chat_model_v1=PICK)
    inference=dict(messages=[dict(role="user",content="Reserved")],execution_r7=dict(provider="ollama",model=PICK))
    return [ask(cloud,command="queue",operation=op,payload=body,transient=transient)["id"]
            for op,body,transient in [("agent.chat",payload,False),("agent.infer.local",inference,True)]]


def reject_on_legacy(host, legacy, expected):
    def poll(receipts):
        body=ask(host,inventory=True,pending=receipts)["poll"]
        assert not body.get("executor_r7")
        return ask(host,**ask(legacy,command="poll",body=body))

    batch=poll([])
    assert [r["request_id"] for r in batch["requests"]]==expected
    receipts=[]
    for job,status in zip(batch["requests"],(422,400)*(len(expected)//2),strict=True):
        assert set(job["payload"])=={"_exact_model_r7"}
        inner=job["payload"]["_exact_model_r7"]
        assert (inner["chat_model_v1"] if status==422 else inner["execution_r7"]["model"])==PICK
        assert "_inventory_proof" not in inner
        receipts.append(ask(host,execute=job,expect=status))
    for _ in range(2):
        assert poll(receipts)==dict(requests=[],used=batch["used"]), "legacy provider ran or request was retried"
    for r in receipts:
        assert ask(legacy,command="refusal",id=r["request_id"],status=r["status"],
                   transient=r["status"]==400)=={"refused":True}
    return dict(chat=422,inference=400,provider_calls=0,replayed=len(receipts))


def main():
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument("homeserver",type=Path)
    parser.add_argument("--engine",choices=("mysql","mariadb"),required=True)
    args=parser.parse_args()
    cloud=HERE.parents[1]
    win=args.homeserver.resolve(strict=True)
    if not re.fullmatch(r"mysql:host=127\.0\.0\.1;port=[0-9]{1,5};(?:dbname=\w+;)?charset=utf8mb4(?:;dbname=\w+)?",os.environ.get("VP3_CONNECTION_MYSQL_DSN","")):
        parser.error("Disposable local MySQL required")
    if not __debug__ or sys.flags.optimize:
        parser.error("Checks require Python assertions")
    cs=[QUALIFICATION["PREVIOUS"][0],git(cloud,"rev-parse","HEAD")]
    ws=[QUALIFICATION["PREVIOUS"][1],git(win,"rev-parse","HEAD")]
    assert ws[1]==QUALIFICATION["NATIVE_R7"] and git(win,"rev-parse","HEAD^1")==ws[0]
    assert cs[0]!=cs[1]
    with tempfile.TemporaryDirectory(prefix="r7-combination-") as tmp, ExitStack() as cleanup:
        root=Path(tmp)
        phone_hashes=[]
        for i in range(2):
            stage(cloud,root/f"c{i}",cs[i],"includes","api/phone-location-v1.php",*(["chat-home-r7.js"] if i else []))
            stage(cloud,root/f"p{i}",cs[i],"phone-*.js","phone-*.css","phone-*.html","phone-app.webmanifest")
            phone_hashes.append(hashlib.sha256(git(cloud,"ls-tree","-r",cs[i],"--",
                *sorted(x.name for x in (root/f"p{i}").iterdir())).encode()).hexdigest())
            stage(win,root/f"w{i}",ws[i],"app","contracts","database","ui","telephony","connectors","sdk","scripts")
        assert phone_hashes[0]!=phone_hashes[1], "the phone bundle did not change"
        conn=dict(database="hs6_"+secrets.token_hex(12),session=secrets.token_urlsafe(48))
        servers=[]
        outcomes=[]
        # Change only one component per row, then restore the starting combination.
        for w, tries in [(0,("00","01")),(1,("01","00","10","11")),(0,("11","10","00"))]:
            with service([sys.executable,"-B",str(HERE),"--native"],root/f"w{w}") as host:
                next_conn=ask(host,**conn)
                if not servers:
                    conn=next_conn
                    for c in range(2):
                        proc=cleanup.enter_context(service(["php",str(HERE.with_suffix(".php"))],root/f"c{c}"))
                        identity=ask(proc,init=not c,engine=args.engine,**conn)
                        assert identity["engine"]==args.engine
                        if c:
                            assert identity==database
                        else:
                            database=identity
                        servers.append(proc)
                assert conn==next_conn
                if len(outcomes)==6:
                    # Both writers queued Chat and inference before the downgrade.
                    pending=reject_on_legacy(host,servers[0],outstanding+unwrapped)
                for pair in tries:
                    c,p=map(int,pair)
                    row=exercise(host,servers[c],root,c,w,p)
                    print("PASS",c,w,p,row["selected_model"],file=sys.stderr,flush=True)
                    outcomes.append(row)
                if len(outcomes)==6:
                    for issuer,receiver in ((0,1),(1,0)):
                        proof=ask(servers[issuer],command="proof")["proof"]
                        assert ask(servers[receiver],command="cross_proof",proof=proof)=={"rejected":True}
                    # Test normal traffic without the optional downgrade trigger. Preserve
                    # both writers' outstanding requests when the binaries are rolled back.
                    outstanding=reserve_exact(servers[1])
                    unwrapped=reserve_exact(servers[0])
                    assert ask(servers[1],command="guard")=={"wrapped":2}
                if len(outcomes)==9:
                    # The previous Cloud still has a model proof issued while the new native
                    # host was active. Check that old pair separately, after the eight fresh reads.
                    stale=reject_on_legacy(host,servers[0],reserve_exact(servers[0]))
        assert len({(r["cloud"],r["windows_source"],r["phone"]) for r in outcomes})==8
        assert outcomes[0]==outcomes[-1]
        print("PASS outstanding and resubmitted exact requests refused after both reversions",file=sys.stderr)
        emit(dict(database=database,revisions=dict(cloud=cs,windows_source=ws,phone_assets=phone_hashes),
                  scope="source-only loopback, PHP relay over pipes, synthetic model, simulated phone worker",
                  rows=outcomes[:-1],rollback=outcomes[-1],retained_selection_on_dual_rollback="refused",
                  rollback_guard=dict(installed=True,backfilled=2,cross_version_proofs_refused=2,pending=pending,resubmitted=stale),
                  physical=False,release_authorized=False))


if __name__=="__main__":
    if sys.argv[1:]==["--native"]:
        native()
    else:
        main()
