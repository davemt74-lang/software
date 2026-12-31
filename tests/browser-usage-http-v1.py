"""Synthetic owner, isolated PHP, HTTP authorization, and optional Chromium UI checks."""
from pathlib import Path
from http.client import HTTPConnection
from tempfile import TemporaryDirectory
from urllib.parse import urlencode
import json, os, re, runpy, shutil, socket, sqlite3, subprocess, time

SOURCE = Path(__file__).resolve().parents[1]
FIXTURE = runpy.run_path(str(SOURCE/'tests'/'ddd-tests-http-v10.py'))
ENDPOINT = '/api/browser-usage-v1.php'
LOGIN = 'a'*32
SESSION = """
define('VP3_SPECIALIST_USAGE_READ_ONLY',true);
require 'includes/bootstrap.php';
require_once 'includes/browser-usage-v1.php';
$revision=auth_password_fingerprint(1,'fixture-password');
$_SESSION=['user_id'=>1,'auth_password_fingerprint'=>$revision,'vp3_web_login'=>str_repeat('a',32)];
$csrf=csrf_token();
echo json_encode([session_name(),session_id(),$csrf,vp3_usage_binding_v1(),$revision]);
"""

def run(root):
    env = {k:v for k,v in os.environ.items() if not k.startswith(('VP3_TEST_MYSQL_', 'VP3_IMAGE_TEST_'))}
    env['TMPDIR'] = str(root)
    php = [FIXTURE['PHP'], '-d','session.save_path='+str(root),'-d','display_errors=stderr']
    shutil.copytree(SOURCE/'includes',root/'includes')
    (root/'api').mkdir()
    for path in [ENDPOINT[1:],'browser-usage-v1.js','browser-usage-v1.css','browser-return-v1.js','api/browser-return-v1.php','account.css','chat.css']:
        shutil.copyfile(SOURCE/path,root/path)
    (root/'config.php').write_text(FIXTURE['CONFIG'].replace('PRAGMA query_only=ON','PRAGMA foreign_keys=ON'))
    database = root/'native.sqlite'
    subprocess.run([*php,'-r',FIXTURE['SEED'],str(database)], cwd=SOURCE,env=env,check=True)
    db = sqlite3.connect(database)
    db.executescript("""
        ALTER TABLE users ADD COLUMN password_hash TEXT DEFAULT 'fixture-password';
        CREATE TABLE permissions(permission_key TEXT);
        CREATE TABLE role_permissions(role TEXT,permission_key TEXT);
        INSERT INTO role_permissions VALUES('fan','account.access'),('artist','account.access');
    """)
    for table in ['web-logins-v1','usage-intervals-v1']:
        sql = (SOURCE/'sql'/(table+'.sql')).read_text()
        db.executescript(re.sub(r'\) ENGINE=.*?;',');', re.sub(r'^\s*KEY [^\n]+$','',sql,flags=re.M)))
    db.commit()
    name,sid,csrf,binding,rev = json.loads(subprocess.check_output([*php,'-r',SESSION],cwd=root,env=env))
    now = int(time.time())
    for id_ in [LOGIN,'b'*32]:
        db.execute("""INSERT INTO vp3_web_logins_v1
            (id,user_id,device,browser,platform,credential_hash,password_revision,signed_in_at,last_seen_at,expires_at)
            VALUES (?,1,'Computer','Chrome','Windows',?,?,?,?,?)""",(id_,'c'*64,rev,now-400,now-400,now+86400))
    db.commit()
    html = (SOURCE/'account.php').read_text().split('<section class="account-panel" id="devices-usage"',1)[1].split('</section>',1)[0]
    (root/'panel.php').write_text("""<?php session_start(); $config=['site'=>[]];require 'includes/functions.php'; ?>
<!doctype html><html><head><meta name="viewport" content="width=device-width, initial-scale=1">
<link href="chat.css" rel="stylesheet"><link href="account.css" rel="stylesheet"><link href="browser-usage-v1.css" rel="stylesheet">
</head><body><?php require_once 'includes/browser-usage-assets-v1.php'; ?><section class="account-panel" id="devices-usage" """+html+'</section></body></html>')
    with socket.socket() as reserved:
        reserved.bind(('127.0.0.1',0))
        port = reserved.getsockname()[1]
    def call(code,method='GET',scope=binding,**extra):
        params = dict(csrf_token=csrf,tab='d'*24,seq=1,seconds=25,active=1,gap=0,at=now)
        params.update(extra)
        con = HTTPConnection('127.0.0.1',port,timeout=10)
        try:
            con.request(method,ENDPOINT,urlencode(params) if method=='POST' else None,
                        {'Cookie':name+'='+sid,'X-VP3-Usage':scope,'Content-Type':'application/x-www-form-urlencoded'})
            response = con.getresponse()
            data = response.read()
            assert response.status==code,(method,code,response.status)
            assert 'no-store' in response.getheader('Cache-Control','')
            if code in (200,204): assert response.getheader('X-Content-Type-Options')=='nosniff'
            assert not any(x.encode() in data for x in [LOGIN,binding,csrf,sid,rev,'c'*64])
            return json.loads(data) if data else {}
        finally:
            con.close()
    log = root/'http.log'
    with log.open('wb') as stream:
        server = subprocess.Popen([*php,'-S',f'127.0.0.1:{port}'],env=env,cwd=root,stdout=stream,stderr=stream)
        try:
            for i in range(100):
                try:
                    with socket.create_connection(('127.0.0.1',port), timeout=.25): break
                except OSError:
                    time.sleep(.03)
            call(403,scope='other')
            call(403,'POST',csrf_token='other')
            call(422,'POST',seconds=1000)
            assert call(200)['authorized']==2
            call(204,'POST')
            call(409,'POST')
            snapshot=call(200)
            assert snapshot['active']==1 and snapshot['usage']['today']<=25
            if os.getenv('VP3_USAGE_CHROMIUM'):
                from playwright.sync_api import sync_playwright
                with sync_playwright() as pw:
                    browser=pw.chromium.launch(executable_path=os.environ['VP3_USAGE_CHROMIUM'],args=['--no-sandbox'])
                    base=f'http://127.0.0.1:{port}'
                    context=browser.new_context()
                    context.add_cookies([{'url':base,'name':name,'value':sid}])
                    page=context.new_page()
                    errors=[]
                    page.on('pageerror',lambda exc: errors.append(str(exc)))
                    for width in [1280,390,320]:
                        page.set_viewport_size({'width':width,'height':980})
                        page.goto(base+'/panel.php')
                        page.wait_for_selector('.usage-device',timeout=5000)
                        assert page.locator('.usage-device').count()==2
                        assert page.locator('.usage-current').count()==1
                        assert page.evaluate('document.documentElement.scrollWidth<=innerWidth')
                    assert db.execute('SELECT COUNT(*) FROM vp3_usage_intervals_v1').fetchone()[0]==1
                    page.locator('[data-usage-refresh]').click()
                    page.wait_for_timeout(1250)
                    page.goto('about:blank')
                    for i in range(100):
                        if db.execute('SELECT COUNT(*) FROM vp3_usage_intervals_v1').fetchone()[0]>1: break
                        time.sleep(.03)
                    assert db.execute('SELECT COUNT(*) FROM vp3_usage_intervals_v1 WHERE is_active=0').fetchone()[0]==1
                    assert not errors,errors
                    browser.close()
                    print('Chromium desktop and mobile, passive load and departure passed')
            db.execute('UPDATE vp3_web_logins_v1 SET revoked_at=? WHERE id=?',(now,LOGIN))
            db.commit()
            call(403)
            call(403,'POST',seq=2)
        finally:
            server.terminate()
            server.wait(timeout=10)
            db.close()
            for line in log.read_text().splitlines():
                if 'Fatal error' in line or 'Warning:' in line: raise RuntimeError(line)
    print('Browser usage native HTTP and session checks passed')

if __name__=='__main__':
    with TemporaryDirectory(prefix='vp3-usage-http-') as directory:
        run(Path(directory))
