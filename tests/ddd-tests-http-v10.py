#!/usr/bin/env python3
"""Native DDD endpoint with real PHP sessions, bootstrap, auth and read-only SQLite."""
from http.client import HTTPConnection
from pathlib import Path
from tempfile import TemporaryDirectory
from urllib.parse import urlencode
import json
import os
import shutil
import socket
import sqlite3
import subprocess
import time

SOURCE = Path(__file__).resolve().parents[1]
ENDPOINT = '/api/ddd-tests-v10.php'
PHP = os.environ.get('VP3_PHP_BINARY', 'php')

# The test owner is created in a separate process. No functions defined by
# autonomous-owner-v7.php are present when the endpoint handles a request.
SEED = """
require 'tests/fixtures/autonomous-owner-v7.php';
if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)!=='sqlite')exit(64);
$pdo->exec('VACUUM INTO '.$pdo->quote($argv[1]));
"""
CONFIG = """<?php
$config=['db'=>['dsn'=>'sqlite:'.__DIR__.'/native.sqlite','user'=>'','pass'=>''],
    'site'=>['name'=>'DDD fixture','base_path'=>'','email'=>'local@example.invalid','send_contact_email'=>false]];
require_once __DIR__.'/includes/db.php';
$pdo=db();
foreach(['NOW','UTC_TIMESTAMP'] as $clock)$pdo->sqliteCreateFunction($clock,static fn()=>gmdate('Y-m-d H:i:s'));
$pdo->sqliteCreateFunction('DATABASE',static fn()=>'main');
$pdo->sqliteCreateFunction('IF',static fn($a,$b,$c)=>$a?$b:$c);
$pdo->exec("ATTACH ':memory:' AS information_schema;
    CREATE TABLE information_schema.statistics AS
    SELECT 'main' table_schema,tbl_name table_name,name index_name FROM main.sqlite_master WHERE type='index';
    PRAGMA query_only=ON");
// Count successful prepared SELECTs. No query text or values leave the test.
class Vp3DddHttpCountV11 extends PDOStatement {
    public static int $reads=0;
    protected function __construct(){}
    public function execute(?array $params=null):bool{
        $ok=parent::execute($params);
        if($ok && preg_match('/^\\s*SELECT\\b/i',$this->queryString)) ++self::$reads;
        return $ok;
    }
}
$pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS,[Vp3DddHttpCountV11::class,[]]);
return $config;
"""
SESSION = """
define('VP3_SPECIALIST_USAGE_READ_ONLY',true);
require 'includes/bootstrap.php';
require_once 'includes/agent-catch-up-v1.php';
$_SESSION=['user_id'=>1,'auth_password_fingerprint'=>auth_password_fingerprint(1,'fixture-password')];
echo json_encode([session_name().'='.session_id(),csrf_token(),vp3_catch_up_page_binding_v1(['id'=>1])]);
"""
ROUTER = """<?php
if(parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH)==='/api/cognitive-presentation-v510.php'){
    register_shutdown_function(static function(){
        if(session_status()===PHP_SESSION_ACTIVE && http_response_code()===200) error_log('Session lock retained');
        file_put_contents(__DIR__.'/reads',Vp3DddHttpCountV11::$reads);
    });
    require __DIR__.'/api/cognitive-presentation-v510.php';
    exit;
}
if(parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH)!=='/api/ddd-tests-v10.php'){http_response_code(404);exit;}
register_shutdown_function(static function(){
    if(!defined('VP3_SPECIALIST_USAGE_READ_ONLY')||!VP3_SPECIALIST_USAGE_READ_ONLY)error_log('Unexpected maintenance');
    if(http_response_code()===200&&session_status()===PHP_SESSION_ACTIVE)error_log('Session lock retained');
});
require __DIR__.'/api/ddd-tests-v10.php';
"""


def check(condition, label):
    if not condition:
        raise RuntimeError(label)


def exercise(directory):
    env = {k:v for k,v in os.environ.items() if not k.startswith(('VP3_TEST_MYSQL_', 'VP3_IMAGE_TEST_'))}
    env['TMPDIR'] = str(directory)
    php = [PHP, '-d', 'session.save_path='+str(directory), '-d', 'display_errors=stderr']
    shutil.copytree(SOURCE/'includes', directory/'includes')
    (directory/'api').mkdir()
    shutil.copyfile(SOURCE/ENDPOINT[1:], directory/ENDPOINT[1:])
    shutil.copyfile(SOURCE/'api/cognitive-presentation-v510.php',directory/'api/cognitive-presentation-v510.php')
    (directory/'config.php').write_text(CONFIG)
    (directory/'router.php').write_text(ROUTER)
    database = directory/'native.sqlite'
    subprocess.run([*php, '-r', SEED, str(database)], cwd=SOURCE, env=env, check=True)
    db = sqlite3.connect(database)
    db.executescript("""
        ALTER TABLE users ADD COLUMN password_hash TEXT DEFAULT 'fixture-password';
        ALTER TABLE chat_conversations ADD COLUMN is_shared INTEGER DEFAULT 0;
        CREATE TABLE permissions(permission_key TEXT);
        CREATE TABLE role_permissions(role TEXT,permission_key TEXT);
        INSERT INTO role_permissions VALUES('fan','account.access'),('artist','chat.access');
    """)
    for key in ['ai_token_credits','ai_usage_ledger','ai_token_reservations','subscription_audit_log']:
        db.execute('CREATE TABLE IF NOT EXISTS '+key+'(id INTEGER PRIMARY KEY)')
    for key in ['slug','description','ai_tokens_monthly','trial_tokens','trial_days','is_trial','is_public']:
        db.execute('ALTER TABLE subscription_packages ADD COLUMN '+key+' TEXT')
    db.commit()
    cookie, csrf, binding = json.loads(subprocess.check_output([*php,'-r',SESSION], cwd=directory, env=env))
    with socket.socket() as reserved:
        reserved.bind(('127.0.0.1',0))
        port = reserved.getsockname()[1]
    log = directory/'http.log'
    history = directory/'private/runtime-v125/ddd-tests-v10/owner-1.json'
    count = 0

    def call(expected=200, method='POST', query='', session=cookie, page=binding, **extra):
        nonlocal count
        values = dict(owner='1', agent='17', chat='170', csrf_token=csrf, action='status')
        values.update(extra)
        params = {k:v for k,v in values.items() if v is not None}
        headers = {'Cookie':session, 'X-VP3-Working-Attention':page,
                   'Content-Type':'application/x-www-form-urlencoded;charset=UTF-8'}
        connection = HTTPConnection('127.0.0.1',port,timeout=30)
        try:
            connection.request(method,ENDPOINT+query,urlencode(params),headers)
            response = connection.getresponse()
            data = response.read()
            label = f"request {count+1} {values['action']}, expected {expected}, received {response.status}"
            check(response.status==expected, label)
            check('application/json' in response.getheader('Content-Type','') and
                  'no-store' in response.getheader('Cache-Control','') and
                  response.getheader('X-Content-Type-Options')=='nosniff', 'Missing response protections')
            if expected==405:
                check(response.getheader('Allow')=='POST', 'Wrong allowed method')
            check(all(word.encode() not in data for word in [binding, csrf, 'fixture-password',
                'Existing private task', 'Only Agent A task', '"revision"', '"access"', '"settings"']), 'Private source leaked')
            body = json.loads(data)
            if expected!=200:
                check(body=={'ok':False}, 'Failure disclosed details')
            else:
                check(body['ok'] and [body['owner'],body['agent'],body['chat']]==
                      [int(values[k]) for k in ('owner','agent','chat')], 'Response changed owner or linked Chat')
            count += 1
            return body.get('data')
        finally:
            connection.close()

    def dashboard(parts, page=binding):
        counts=directory/'reads'
        counts.unlink(missing_ok=True)
        connection=HTTPConnection('127.0.0.1',port,timeout=30)
        try:
            url='/api/cognitive-presentation-v510.php?action=initiative_diagnostics&agent_id=17&conversation_id=170&parts='+parts
            connection.request('GET',url,headers={'Cookie':cookie, 'X-VP3-Working-Attention':page})
            response=connection.getresponse()
            data=json.loads(response.read())
            if page!=binding:
                check(response.status==403 and 'diagnostics' not in data,'Earlier dashboard crossed a page binding')
                return
            check(response.status==200 and 'no-store' in response.getheader('Cache-Control',''),'Unprotected DDD snapshot')
            for _ in range(100):
                if counts.exists() and counts.stat().st_size:
                    break
                time.sleep(.005)
            return data['diagnostics'],int(counts.read_text())
        finally:
            connection.close()

    with log.open('wb') as stream:
        server = subprocess.Popen([*php,'-S',f'127.0.0.1:{port}','router.php'],env=env,cwd=directory,
                                  stdout=stream,stderr=stream)
        try:
            for _ in range(100):
                try:
                    with socket.create_connection(('127.0.0.1',port),timeout=.25):
                        break
                except OSError:
                    time.sleep(.025)
            full,full_cost=dashboard('all')
            core,core_cost=dashboard('overview')
            extra,extra_cost=dashboard('extras')
            check(0<core_cost<full_cost<380 and 0<extra_cost<150,'Unexpected dashboard query budget')
            check(len(full['report_scope'])==24 and core['report_scope']==full['report_scope'] and
                  full['initiative']['policy_revision']==core['initiative']['policy_revision']==extra['revision'],
                  'Unstable account or revision')
            check(len(core['engagement']['role_reviews']['roles'])==28 and core['remaining']=='extras' and
                  all(k in full and k in extra and k not in core for k in ['gmail','marketing','learning']),
                  'Lost roles or loaded optional sections during automatic refresh')
            dashboard('all','changed')
            print(f'DDD_REFRESH_V11=PASS all={full_cost} overview={core_cost} extras={extra_cost} prepared reads')
            call(405,method='GET')
            for values in [dict(session=''),dict(page=''),dict(page='wrong'),dict(owner='2'),
                           dict(agent='18'),dict(chat='171'),dict(agent='19',chat='190')]:
                call(403,**values)
            call(419,csrf_token=None)
            call(419,csrf_token='wrong')
            for values in [dict(query='?unexpected=x'),dict(extra='field'),dict(agent='+17'),dict(agent=None),
                           dict(chat=' 170'),dict(action='write'),dict(action='start',mode='closed',minutes='31'),
                           dict(action='start',mode='invalid',minutes='30'),dict(action='cancel'),dict(id='a'*24)]:
                call(422,**values)
            for role in ['fan','artist']:
                db.execute('UPDATE users SET role=? WHERE id=1',(role,))
                db.commit()
                call(403)
            db.executescript("INSERT INTO role_permissions VALUES('fan','chat.access'); UPDATE users SET role='fan' WHERE id=1;")
            check(call()['active'] is None, 'An owner with account and Chat grants cannot open the controller')
            default = dict(agent='0', chat='142')
            call(403,agent='0',chat='170')
            call(403,agent='17',chat='142')
            call(409,action='cancel',id='a'*24)
            check(call(**default)['active'] is None and not history.exists(), 'Default Agent status created history')
            system=call(action='start',mode='closed',minutes='35',**default)['active']
            check(system['outcome']=='armed', 'System Agent did not arm')
            call(409,action='cancel',id=system['id'])
            check(call(action='cancel',id=system['id'],**default)['active'] is None, 'System Agent cancel failed')
            db.executescript("UPDATE users SET role='admin' WHERE id=1;UPDATE chat_conversations SET is_shared=1 WHERE id=170;")
            call(403)
            db.executescript("UPDATE chat_conversations SET is_shared=0 WHERE id=170;")
            check(call()['active'] is None and not call()['runs'], 'An unrelated Agent inherited history')
            start = dict(action='start',mode='open',minutes='30')
            current=call(**start)['active']
            check(current['outcome']=='running' and current['minutes']==30 and history.exists(), 'Could not arm open test')
            call(409,**start)
            call(409,action='cancel',id='f'*24)
            call(409,agent='18',chat='180')
            # Exercise an actual sample rather than waiting out a test window.
            time.sleep(max(0,current['start']+1-time.time()))
            now=call()['active']
            check(now['id']==current['id'] and len(now['metrics']['roles'])==29 and
                  now['metrics']['partial'] and not now['worker_observed'], 'Missing scoped 29-role sample')
            check(call(action='cancel',id=current['id'])['last_issue']=='cancelled', 'Cancellation lost')
            call(409,action='cancel',id=current['id'])
            closed=call(action='start',mode='closed',minutes='45')['active']
            check(closed['outcome']=='armed' and closed['end']-closed['start']==2700, 'Closed window is wrong')
            check(call(action='cancel',id=closed['id'])['active'] is None, 'Closed window cannot be cancelled')
            db.executescript("UPDATE user_agents SET is_active=0 WHERE id=17;")
            call(403)
            db.executescript("UPDATE user_agents SET is_active=1 WHERE id=17; UPDATE users SET password_hash='changed' WHERE id=1;")
            call(403)
        finally:
            server.terminate()
            server.wait(timeout=10)
            db.close()
    diagnostics=log.read_text()
    check(not any(word in diagnostics for word in
         ['Fatal error','Warning:','Uncaught','Unexpected maintenance','Session lock retained']), 'Server warning')
    print(f'DDD_HTTP_V10=PASS ({count} native requests, 29 roles, read-only SQLite)')


if __name__=='__main__':
    with TemporaryDirectory(prefix='vp3-ddd-http-') as private:
        exercise(Path(private))
