"""Exercise the real status controller, account gates and PHP session on disposable SQLite."""
from http.client import HTTPConnection
from pathlib import Path
from tempfile import TemporaryDirectory
from urllib.parse import urlencode
import json
import os
import runpy
import shutil
import socket
import sqlite3
import subprocess
import time

# Share the existing isolated account seed and read-only PDO fixture.
fixture = runpy.run_path(str(Path(__file__).with_name('ddd-tests-http-v10.py')))
source = fixture['SOURCE']
api = 'api/homeserver-health-r7.php'
ddd_api = 'api/ddd-connections-v1.php'


def check(root):
    php = [fixture['PHP'], '-d', 'session.save_path='+str(root), '-d', 'display_errors=stderr']
    env = {k:v for k,v in os.environ.items() if not k.startswith(('VP3_TEST_MYSQL_', 'VP3_IMAGE_TEST_'))}
    env['TMPDIR'] = str(root)
    shutil.copytree(source/'includes', root/'includes')
    (root/'api').mkdir()
    shutil.copyfile(source/api, root/api)
    shutil.copyfile(source/ddd_api, root/ddd_api)
    (root/'config.php').write_text(fixture['CONFIG'])
    path = root/'native.sqlite'
    subprocess.run([*php,'-r',fixture['SEED'],str(path)],cwd=source,env=env,check=True)
    with sqlite3.connect(path) as db:
        db.executescript("""
            ALTER TABLE users ADD COLUMN password_hash TEXT DEFAULT 'fixture-password';
            CREATE TABLE permissions(permission_key TEXT);
            CREATE TABLE role_permissions(role TEXT, permission_key TEXT);
            INSERT INTO role_permissions VALUES('fan','account.access'),('artist','chat.access');
            CREATE TABLE homeserver_connections(user_id INT,device_id TEXT,homeserver_token_enc TEXT,
                relay_token_enc TEXT,status TEXT,installed_version TEXT,last_seen_at TEXT);
            CREATE TABLE homeserver_https_sessions(user_id INT,device_id TEXT,status TEXT,last_seen_at TEXT,
                installed_version TEXT,capabilities_json TEXT);
            INSERT INTO homeserver_connections VALUES(1,'PRIVATE_DEVICE','PRIVATE_TOKEN',NULL,'paired','2.4',datetime('now'));
            INSERT INTO homeserver_https_sessions VALUES(1,'PRIVATE_DEVICE','active',datetime('now'),'2.4','{}');
        """)
    cookie, csrf, _ = json.loads(subprocess.check_output([*php,'-r',fixture['SESSION']],cwd=root,env=env))
    initial = path.read_bytes()
    with socket.socket() as sock:
        sock.bind(('127.0.0.1',0))
        port = sock.getsockname()[1]
    with (root/'http.log').open('wb') as log:
        server = subprocess.Popen([*php,'-S',f'127.0.0.1:{port}'], cwd=root,env=env,stderr=log,stdout=log)
        try:
            for _ in range(100):
                try:
                    with socket.create_connection(('127.0.0.1',port),timeout=.5):
                        break
                except OSError:
                    time.sleep(.03)
            for session, owner, method, args, expected in [
                ('','1','GET','',403), (cookie,'2','GET','',403),
                (cookie,'1','POST','',405), (cookie,'1','GET','?refresh=1',422),
                (cookie,'1','GET','',200), (cookie,'1','GET','',200),
            ]:
                conn=HTTPConnection('127.0.0.1',port,timeout=10)
                try:
                    conn.request(method,'/'+api+args,headers={'Cookie':session,'X-VP3-Health-Owner':owner})
                    response=conn.getresponse()
                    raw=response.read()
                    assert response.status==expected, (response.status,expected)
                    assert response.getheader('Cache-Control')=='private, no-store'
                    assert b'PRIVATE_' not in raw
                    data=json.loads(raw)
                    if expected==200:
                        assert data['owner']==1 and data['ok'] and data['status']['connected']
                        health=data['status']
                    else:
                        assert data=={'ok':False}
                finally:
                    conn.close()
            for owner, token, expected in [('2',csrf,403),('1','bad',419),('1',csrf,200)]:
                conn=HTTPConnection('127.0.0.1',port,timeout=10)
                try:
                    body=urlencode({'action':'status','owner':owner,'csrf_token':token})
                    conn.request('POST','/'+ddd_api,body=body,
                                 headers={'Cookie':cookie,'Content-Type':'application/x-www-form-urlencoded'})
                    response=conn.getresponse()
                    raw=response.read()
                    assert response.status==expected, (response.status,expected)
                    assert response.getheader('Cache-Control')=='private, no-store'
                    assert b'PRIVATE_' not in raw and csrf.encode() not in raw
                    data=json.loads(raw)
                    if expected==200:
                        assert data['owner']==1 and data['ok']
                        home=data['home']
                        assert home['saved']==health['paired'] and home['connected']==health['connected']
                        assert home['installed']==health['installed_version'] and home['seen']==health['last_seen_at']
                        for key in ['diagnostics','reconciliation','readiness']:
                            assert home[key]==health[key]
                    else:
                        assert data=={'ok':False}
                finally:
                    conn.close()
        finally:
            server.terminate()
            server.wait(timeout=10)
    assert path.read_bytes()==initial
    assert not any(s in (root/'http.log').read_text() for s in ['Fatal error','Uncaught','Warning:'])
    print('PASS read-only health and DDD parity, owner mismatch, anonymous, CSRF, method and parameter checks')


if __name__=='__main__':
    with TemporaryDirectory(prefix='vp3-hs-health-') as tmp:
        check(Path(tmp))
