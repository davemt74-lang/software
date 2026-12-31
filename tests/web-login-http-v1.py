"""Real PDO/MySQL, PHP session files, restored browsers and intentional logout.
Requires an isolated VP3_TEST_MYSQL_DSN with CREATE DATABASE privileges.
No configured VP3 deployment is loaded or modified.
"""
import os, time, secrets, socket, json, subprocess, tempfile, shutil
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
from http.client import HTTPConnection
from http.cookies import SimpleCookie
from urllib.parse import urlencode

ROOT = Path(__file__).resolve().parents[1]
PHP = os.environ.get('VP3_PHP_BINARY','php')
assert os.environ['VP3_TEST_MYSQL_DSN'].startswith('mysql:')
DB = 'test_vp3_browser_' + secrets.token_hex(8)
ENV = dict(os.environ, VP3_TEST_DB_NAME=DB, VP3_TEST_ROOT=str(ROOT))
CONNECT = """
$pdo = new PDO(getenv('VP3_TEST_MYSQL_DSN'),getenv('VP3_TEST_MYSQL_USER') ?: 'root',getenv('VP3_TEST_MYSQL_PASS') ?: '');
$name = getenv('VP3_TEST_DB_NAME');
"""
def sql(code):
    return subprocess.check_output([PHP,'-r',CONNECT+code],env=ENV,cwd=ROOT,text=True).strip()

BOOT = """<?php
session_start();
$config=['db'=>['dsn'=>getenv('VP3_TEST_MYSQL_DSN').';dbname='.getenv('VP3_TEST_DB_NAME'),
'user'=>getenv('VP3_TEST_MYSQL_USER')?:'root','pass'=>getenv('VP3_TEST_MYSQL_PASS')?:''],
'site'=>['base_url'=>'https://vp3.example.test']];
if(is_file(__DIR__.'/../offline')) $config['db']['dsn']='';
require_once getenv('VP3_TEST_ROOT').'/includes/functions.php';
require_once getenv('VP3_TEST_ROOT').'/includes/permissions.php';
require_once getenv('VP3_TEST_ROOT').'/includes/db.php';
require_once getenv('VP3_TEST_ROOT').'/includes/request-performance.php';
require_once getenv('VP3_TEST_ROOT').'/includes/auth.php';
vp3_web_boot_v1();
"""
PAGE = """<?php
require __DIR__.'/includes/bootstrap.php';
if (isset($_POST['new'])) {
    if (!login_attempt('user@example.invalid','Local-test-Only!' )) exit('test login failed');
}
if (isset($_POST['reset'])) {
    password_reset_ensure_schema();
    $token = bin2hex(random_bytes(32));
    db()->prepare('INSERT INTO password_reset_tokens (user_id,token_hash,expires_at) VALUES (1,?,DATE_ADD(NOW(),INTERVAL 1 HOUR))')
       ->execute([hash('sha256',$token)]);
    if (!password_reset_complete($token,'Local-test-Only!')) exit('fixture reset failed');
}
if (isset($_POST['change'])) {
    if(!auth_change_password(db(),1,'Local-test-Only!','Changed-password!')) exit('test password change failed');
}
$user=current_user();
echo json_encode(['id'=>$user['id']??0,'csrf'=>csrf_token()]);
"""
COOKIE='__Host-vp3-browser-v1'
PENDING='__Host-vp3-signout-v1'
checks=0
def check(ok,label):
    global checks
    if not ok: raise AssertionError(label)
    checks+=1

def main(folder):
    root=Path(folder)
    (root/'includes').mkdir()
    (root/'includes/bootstrap.php').write_text(BOOT)
    (root/'return.php').write_text(PAGE)
    shutil.copy(ROOT/'logout.php', root/'logout.php')
    (root/'api').mkdir()
    shutil.copy(ROOT/'api/browser-return-v1.php', root/'api/browser-return-v1.php')
    shutil.copy(ROOT/'browser-return-v1.js', root/'browser-return-v1.js')
    (root/'browser.php').write_text("""<?php
    require __DIR__.'/includes/bootstrap.php';
    $config['site']['web_usage_enabled']=false;
    if (isset($_POST['member'])) login_attempt('user@example.invalid','Local-test-Only!');
    header('Cache-Control: no-store');
    if (!current_user()) {
        echo '<form method="post"><button name="member" value="1">Enter fixture</button></form>';
        exit;
    }
    if (isset($_POST['member'])) { header('Location: /browser.php', true,303);exit; }
    echo '<main><h1>Private page</h1>';
    require getenv('VP3_TEST_ROOT').'/includes/browser-usage-assets-v1.php';
    echo vp3_web_logout_form_v1('Log Out').'</main>';""")
    servers=[]
    ports=[]
    def call(jar,path='/return.php',form=None,status=200,worker=0,api=False):
        con=HTTPConnection('127.0.0.1',ports[worker],timeout=8)
        headers={'Accept':'application/json' if api else 'text/html',
                 'Cookie':'; '.join(k+'='+v for k,v in jar.items()),
                 'Content-Type':'application/x-www-form-urlencoded',
                 'User-Agent':'Mozilla/5.0 (Windows NT 10.0) Chrome/130.0'}
        con.request('GET' if form is None else 'POST',path,None if form is None else urlencode(form),headers)
        resp=con.getresponse()
        body=resp.read().decode()
        check(resp.status==status, f'{path} returned {resp.status}, expected {status}')
        for name,v in resp.getheaders():
            if name.lower()!='set-cookie': continue
            c=SimpleCookie(v)
            for k,m in c.items():
                if k==COOKIE and m.value:
                    check(m['secure'] and m['httponly'] and m['samesite']=='Lax' and m['path']=='/' and not m['domain'], 'secure cookie attributes')
                if m['max-age']=='0': jar.pop(k,None)
                else: jar[k]=m.value
        con.close()
        check('password_revision' not in body and 'credential_hash' not in body,'private columns hidden')
        return json.loads(body) if status==200 and path=='/return.php' else body
    def rows(expression='COUNT(*)',cond='1=1'):
        return sql(f'$pdo->exec("USE $name");echo $pdo->query("SELECT {expression} FROM vp3_web_logins_v1 WHERE {cond}")->fetchColumn();')
    try:
        with (root/'server.log').open('wb') as log:
            for i in range(2):
                with socket.socket() as s:
                    s.bind(('127.0.0.1',0)); port=s.getsockname()[1]
                ports.append(port)
                servers.append(subprocess.Popen([PHP,'-d','session.save_path='+folder,'-S','127.0.0.1:'+str(port)],cwd=root,env=ENV,stdout=log,stderr=log))
                for _ in range(80):
                    try:
                        with socket.create_connection(('127.0.0.1',port),.2): break
                    except OSError: time.sleep(.05)
            if os.getenv('VP3_LOGIN_CHROMIUM'):
                from playwright.sync_api import sync_playwright
                with sync_playwright() as pw:
                    tls=subprocess.Popen(['node',str(ROOT/'tests/fixtures/browser-tls-v30.mjs'),str(ports[0])],
                                         stdout=subprocess.PIPE,text=True)
                    servers.append(tls)
                    origin=tls.stdout.readline().strip()
                    check(origin.startswith('https://127.0.0.1:'),'local HTTPS browser fixture')
                    path=origin+'/browser.php'
                    def launch():
                        return pw.chromium.launch_persistent_context(str(root/'profile'),
                           executable_path=os.environ['VP3_LOGIN_CHROMIUM'],ignore_https_errors=True,args=['--no-sandbox'])
                    browser=launch()
                    page=browser.new_page()
                    page.goto(path)
                    page.get_by_text('Enter fixture').click()
                    page.wait_for_selector('h1',timeout=4000)
                    check(any(c['name']==COOKIE and c['httpOnly'] and c['secure'] for c in browser.cookies()),'Chromium stored host-only browser authorization')
                    browser.close()
                    browser=launch()
                    page=browser.new_page()
                    page.goto(path)
                    page.wait_for_selector('h1',timeout=4000)
                    check(rows()=='1','one login across physical browser exit')
                    browser.clear_cookies(name='PHPSESSID')
                    with page.expect_navigation(timeout=5000):
                        page.evaluate("window.dispatchEvent(new Event('vp3:browser-check'))")
                    page.wait_for_selector('h1',timeout=4000)
                    check(rows()=='1','foreground reconnect after PHP cleanup')
                    page.get_by_text('Log Out').click()
                    page.wait_for_url('**/index.php',timeout=5000)
                    check(not any(c['name']==COOKIE for c in browser.cookies()),'logout cleared persistent credentials')
                    browser.close()
                    browser=launch()
                    page=browser.new_page()
                    page.goto(path)
                    page.wait_for_selector('button[name=member]',timeout=5000)
                    check(rows('COUNT(*)','revoked_at IS NULL')=='0','browser restart after intentional logout')
                    browser.close()
                sql('$pdo->exec("USE $name");$pdo->exec("DELETE FROM vp3_web_logins_v1");')
            hold = subprocess.Popen([PHP,'-r',CONNECT+'''
                $pdo->exec("USE $name");$pdo->beginTransaction();
                $pdo->query("SELECT id FROM users WHERE id=1 FOR UPDATE")->fetchColumn();
                echo "ready\n";fgets(STDIN);$pdo->rollBack();'''],env=ENV,stdin=subprocess.PIPE,stdout=subprocess.PIPE,text=True)
            try:
                check(hold.stdout.readline().strip()=='ready','owner lock fixture ready')
                stalled={}
                start=time.monotonic()
                check(call(stalled,form={'new':1})['id']==1 and time.monotonic()-start<5,'sign-in stays available during owner lock')
                check(COOKIE not in stalled,'defer authorization insert on lock')
            finally:
                hold.communicate('release',timeout=4)
            check(call(stalled)['id']==1 and COOKIE in stalled,'deferred enrollment on next authenticated visit')
            call(stalled,'/logout.php',{'csrf_token':call(stalled)['csrf']},302)
            sql('$pdo->exec("USE $name");$pdo->exec("DELETE FROM vp3_web_logins_v1");')
            # Discard the entire renewal response. A second tab can resume
            # even after sleep, and a late response must carry the SAME key.
            sleeping={}
            call(sleeping,form={'new':1})
            sleeping.pop('PHPSESSID')
            delayed=dict(sleeping)
            check(call(delayed)['id']==1 and delayed[COOKIE]!=sleeping[COOKIE],'pending renewal staged')
            check(rows('MAX(previous_until)-UNIX_TIMESTAMP()').isdigit()
                and int(rows('MAX(previous_until)-UNIX_TIMESTAMP()'))>45,'pending renewal survives initial overlap')
            if os.getenv('VP3_LOGIN_REAL_INTERRUPTION'):
                time.sleep(46)
            else:
                sql('$pdo->exec("USE $name");$pdo->exec("UPDATE vp3_web_logins_v1 SET last_seen_at=UNIX_TIMESTAMP()-46");')
            parallel=dict(sleeping)
            with ThreadPoolExecutor(2) as pool:
                returned=list(pool.map(lambda p:call(p[1],worker=p[0]),enumerate([sleeping,parallel])))
            check(all(r['id']==1 for r in returned),'two interrupted tabs recover')
            check(sum(j[COOKIE]==delayed[COOKIE] for j in [sleeping,parallel])==1,'one identical replacement cookie')
            if parallel[COOKIE]==delayed[COOKIE]: sleeping,parallel=parallel,sleeping
            check(call(sleeping)['id']==1 and 0<int(rows('MAX(previous_until)-UNIX_TIMESTAMP()'))<=45,
                  'delivery acknowledged on next document')
            check(rows()=='1','renewal uses a single profile')
            check(call(sleeping,form={'new':1})['id']==1 and rows('COUNT(*)','revoked_at IS NULL')=='1',
                  'fresh password entry replaces only the presented profile')
            check(call(delayed)['id']==0 and call(parallel)['id']==0,'old tabs do not regain replaced access')
            sleeping.pop('PHPSESSID')
            delayed=dict(sleeping)
            check(call(delayed)['id']==1 and call(sleeping)['id']==1,'both pre-ack tabs recognized')
            call(sleeping,'/logout.php',{'csrf_token':call(sleeping)['csrf']},302)
            check(call(delayed)['id']==0 and call({COOKIE:delayed[COOKIE]})['id']==0,
                  'logout wins over a late pending response')
            reset={}
            call(reset,form={'new':1})
            delayed={COOKIE:reset[COOKIE]}
            check(call(delayed)['id']==1,'pending before password reset')
            call({},form={'reset':1})
            check(call(reset)['id']==0 and call(delayed)['id']==0 and call({COOKIE:delayed[COOKIE]})['id']==0,
                'password reset wins over late pending response')
            disabled={}
            call(disabled,form={'new':1})
            late={COOKIE:disabled[COOKIE]}
            check(call(late)['id']==1,'disabled fixture has a pending renewal')
            sql('$pdo->exec("USE $name");$pdo->exec("UPDATE users SET is_active=0 WHERE id=1");')
            check(call({COOKIE:late[COOKIE]})['id']==0 and call(disabled)['id']==0,'disable blocks both credentials')
            sql('$pdo->exec("USE $name");$pdo->exec("UPDATE users SET is_active=1 WHERE id=1");')
            check(call(late)['id']==0,'reactivation cannot resurrect a revoked session')
            sql('$pdo->exec("USE $name");$pdo->exec("DELETE FROM vp3_web_logins_v1");')
            a,b={},{}
            first=call(a,form={'new':1}); call(b,form={'new':1})
            check(first['id']==1 and COOKIE in a and a[COOKIE]!=b[COOKIE] and rows()=='2','distinct browsers')
            stamp=rows('MIN(signed_in_at)')
            old=dict(a)
            a.pop('PHPSESSID')
            check(call(a,api=True)['id']==0 and a[COOKIE]==old[COOKIE],'passive request cannot restore')
            a.pop('PHPSESSID',None)
            race=dict(a)
            with ThreadPoolExecutor(2) as pool:
                replies=list(pool.map(lambda p:call(p[1],worker=p[0]),enumerate([a,race])))
            check([r['id'] for r in replies]==[1,1] and all(r['csrf']!=first['csrf'] for r in replies),'parallel restores')
            check(sum(j[COOKIE]!=old[COOKIE] for j in [a,race])==1,'one rotation')
            if a[COOKIE]==old[COOKIE]: a,race=race,a
            check(rows()=='2' and rows('MIN(signed_in_at)')==stamp,'no inflated logins')
            check(rows('COUNT(restored_at)')=='1','restore recorded on existing row')
            sql('$pdo->exec("USE $name");$pdo->exec("UPDATE vp3_web_logins_v1 SET previous_until=1");')
            check(call({COOKIE:old[COOKIE]})['id']==0,'old validator rejected')
            check(call({COOKIE:a[COOKIE][:-1]+('0' if a[COOKIE][-1]!='0' else '1')})['id']==0,'incorrect validator rejected')
            check('Log out' in call(a,'/logout.php') and call(a)['id']==1,'GET cannot sign out')
            call(a,'/logout.php',{'csrf_token':'stale'},419)
            check(call(a)['id']==1,'unconfirmed logout rejected')
            (root/'offline').touch()
            kept=dict(a)
            call(a,status=503)
            call({COOKIE:a[COOKIE]},status=503)
            check(kept==a,'lookup outage kept credentials')
            (root/'offline').unlink()
            check(call(a)['id']==1,'normal return after failure')
            lost={COOKIE:a[COOKIE]}
            call(lost,'/logout.php',{'csrf_token':'expired'},303)
            check(rows('COUNT(*)','revoked_at IS NULL')=='2','no automatic logout from a stale form')
            previous=dict(a)
            call(a,'/logout.php',{'csrf_token':call(a)['csrf']},302)
            check(COOKIE not in a and call(a)['id']==0,'explicit local logout')
            check(call({COOKIE:previous[COOKIE]})['id']==0 and call(race)['id']==0 and call(old)['id']==0,'revoked across restored and prior tabs')
            check(call(b)['id']==1 and rows('COUNT(*)','revoked_at IS NULL')=='1','other browser unaffected')
            third={}
            call(third,form={'new':1})
            late={COOKIE:third[COOKIE]}
            check(call(late)['id']==1,'pending before password change')
            check(call(b,form={'change':1})['id']==1 and call(third)['id']==0,'password change keeps requester only')
            check(call({COOKIE:third[COOKIE]})['id']==0,'stale credentials rejected after password change')
            check(call(late)['id']==0 and call({COOKIE:late[COOKIE]})['id']==0,'password change wins over late renewal')
            token=b[COOKIE]
            csrf=call(b)['csrf']
            (root/'offline').touch()
            call(b,'/logout.php',{'csrf_token':csrf},503)
            check(PENDING in b and COOKIE not in b,'outage defers logout and blocks local restoration')
            check(b[PENDING]!=token,'pending sign-out cannot carry the login credential')
            b.pop('PHPSESSID',None)
            (root/'offline').unlink()
            check(call(b)['id']==0 and call({COOKIE:token})['id']==0 and PENDING not in b,'pending logout survives PHP cleanup')
            check(rows('COUNT(*)','revoked_at IS NULL')=='0','all intentional revocations durable')
            print('PASS browser sign-in and logout,',checks,'assertions')
    finally:
        for srv in servers:
            srv.terminate()
            srv.wait(timeout=4)

sql('$pdo->exec("CREATE DATABASE $name");')
try:
    sql("""$pdo->exec("USE $name");
    require 'includes/web-login-v1.php';
    $pdo->exec(explode(';',file_get_contents('schema.sql'),2)[0]);
    $pdo->prepare('INSERT INTO users (email,password_hash) VALUES (?,?)')->execute(['user@example.invalid',password_hash('Local-test-Only!',PASSWORD_DEFAULT)]);
    vp3_web_install_v1($pdo);
    vp3_web_install_v1($pdo);""")
    with tempfile.TemporaryDirectory() as folder: main(folder)
finally:
    sql('$pdo->exec("DROP DATABASE $name");')
