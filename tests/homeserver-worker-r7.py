"""Disposable MySQL, loopback TLS and native saved-session interoperability. No Chat or live models."""
import contextlib
import json
import os
from pathlib import Path
import secrets
import ssl
import subprocess
import sys
import threading
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

HERE=Path(__file__).resolve().parent
if not __debug__:
    raise RuntimeError("Worker verification needs Python assertions enabled.")
HOME=Path(sys.argv[1] if len(sys.argv)>1 else os.environ["VP3_INTEROP_HOMESERVER"]).resolve(strict=True)
sys.path.insert(0,str(HOME/"tests"))
from local_executor_r7 import Local,home,PICK,DEFAULT
from app.services import pairing,remote_bridge as bridge,capability_registry,https_bridge_session

if not os.environ.get("VP3_CONNECTION_MYSQL_DSN","").startswith("mysql:"):
    raise RuntimeError("A disposable MySQL connection is required.")

class Endpoint(BaseHTTPRequestHandler):
    def log_message(self,*args):
        pass

    def do_GET(self):
        if self.path=="/api/v1/capabilities":
            self.send_json({})
        elif self.path=="/api/v1/capability-registry":
            identity=pairing.authenticate(self.headers["Authorization"].removeprefix("Bearer "))
            self.send_json(capability_registry.build_registry(identity))
        else:
            self.send_error(404)

    def do_POST(self):
        assert self.path=="/relay" and self.headers["X-HomeServer-Device"]==device
        message=json.loads(self.rfile.read(int(self.headers["content-length"])))
        poll.stdin.write(json.dumps(dict(session=self.headers["X-VP3-HomeServer-Session"],body=message))+"\n")
        poll.stdin.flush()
        answer=json.loads(poll.stdout.readline())
        for item in answer["requests"]:
            seen.append(item["operation"])
        self.send_json(answer)

    def send_json(self,data):
        body=json.dumps(data).encode()
        self.send_response(200)
        self.send_header("Content-Length",str(len(body)))
        self.send_header("Content-Type","application/json")
        self.end_headers()
        self.wfile.write(body)

def php(mode):
    return ["php",str(HERE/"homeserver-worker-r7.php"),"--fixture",mode]

def run(mode,timeout=20):
    subprocess.run(php(mode),input=encoded,text=True,check=True,timeout=timeout)


def native():
    try:
        bridge.RemoteBridgeWorker()._run_https({})
    except Exception as exc:
        fail.append(type(exc).__name__)


if __name__=="__main__":
    os.environ.update(NO_PROXY="*",no_proxy="*")
    seen=[]
    fail=[]
    Local.setUpClass()
    Local().setUp()
    Local.server.running=[PICK,DEFAULT]
    directory=Path(home.name)
    token=secrets.token_urlsafe(40)
    device=bridge.load_or_create_remote_identity()["device_id"]
    encoded=json.dumps(dict(database="hs_worker_"+secrets.token_hex(6),session=token,app=Local.token,device=device))+"\n"
    cert,key=directory/"server.crt",directory/"server.key"
    subprocess.run(["openssl","req","-x509","-newkey","rsa:2048","-nodes","-keyout",key,
                    "-out",cert,"-subj","/CN=localhost","-addext","subjectAltName=IP:127.0.0.1","-days","1"],
                    check=True,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
    os.environ["SSL_CERT_FILE"]=str(cert)
    try:
        run("setup")
        with contextlib.ExitStack() as stack:
            poll=stack.enter_context(subprocess.Popen(php("poll"),stdin=subprocess.PIPE,stdout=subprocess.PIPE,text=True))
            stack.callback(poll.stdin.close)
            poll.stdin.write(encoded)
            poll.stdin.flush()
            api=stack.enter_context(ThreadingHTTPServer(("127.0.0.1",0),Endpoint))
            local=stack.enter_context(ThreadingHTTPServer(("127.0.0.1",0),Endpoint))
            ctx=ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
            ctx.load_cert_chain(cert,key)
            api.socket=ctx.wrap_socket(api.socket,server_side=True)
            object.__setattr__(bridge.settings,"port",local.server_port)
            for endpoint in [local,api]:
                threading.Thread(target=endpoint.serve_forever,daemon=True).start()
                stack.callback(endpoint.shutdown)
            https_bridge_session.save_https_session(f"https://127.0.0.1:{api.server_port}/relay",token)
            # The ancillary inventory publisher is deliberately outside this isolated fixture.
            bridge.RemoteBridgeWorker._schedule_feature_sync=lambda *args:None
            thread=threading.Thread(target=native,daemon=True)
            thread.start()
            try:
                run("run",timeout=120)
            finally:
                bridge._RELOAD_EVENT.set()
                thread.join(timeout=5)
                print("HTTPS operations",seen,"transport errors",fail)
            assert seen.count("worker.submit")==7 and seen.count("worker.status")>=7
            assert Local.server.used==[PICK]*5+[DEFAULT]
            assert not fail and https_bridge_session.https_session_matches(token)
    finally:
        Local.tearDownClass()
        run("cleanup")
