import assert from 'node:assert/strict';
import {execFileSync, spawn} from 'node:child_process';
import {once} from 'node:events';
import {copyFileSync, mkdirSync, mkdtempSync, rmSync, writeFileSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {setTimeout as wait} from 'node:timers/promises';
import {localPort} from './fixtures/phone-site-v1.mjs';

// Real endpoint, PHP sessions, CSRF, permissions, device and legacy session
// authentication, onboarding evidence, usage controls and DDD trace headers.
// Only the bootstrap, participant context and database contents are fixtures.
const php = process.env.VP3_PHP_BINARY || 'php';
const root = mkdtempSync(join(tmpdir(), 'vp3-onboarding-'));
const port = await localPort();
const origin = 'http://127.0.0.1:' + port;
const endpoint = 'api/annotated-onboarding-v1.php';
const copy = path => copyFileSync(new URL('../' + path, import.meta.url), join(root,path));
const run = source => execFileSync(php,['-d','session.save_path='+root,'-r',
  "require 'includes/bootstrap.php'; " + source],{cwd:root, encoding:'utf8'});
let server;
try {
  mkdirSync(join(root,'includes'));
  mkdirSync(join(root,'api'));
  copy(endpoint);
  for (const name of ['functions','music-catalog','permissions','schema-metadata','web-login-v1','auth',
    'extension-device-auth-v2000','extension-device-auth-v2001','extension-device-token-v2100',
    'annotated-onboarding-v1','annotated-limits-v1','annotated-schema-v1','cloud-process-debug-v1']) {
    copy('includes/' + name + '.php');
  }
  writeFileSync(join(root,'includes/bootstrap.php'), `<?php
require_once __DIR__.'/cloud-process-debug-v1.php';
require_once __DIR__.'/functions.php';
require_once __DIR__.'/permissions.php';
require_once __DIR__.'/auth.php';
require_once __DIR__.'/annotated-onboarding-v1.php';
require_once __DIR__.'/annotated-limits-v1.php';
Vp3CloudProcessV1::begin();
if (PHP_SAPI !== 'cli') session_start();
if (!empty($_SESSION['participant'])) $GLOBALS['VP3_PARTICIPANT_RESOURCE_SCOPE_V1'] = ['scoped'=>true];
function vp3_participant_scope_v1() { return !empty($_SESSION['delegated']) ? ['scoped'=>true] : null; }
class FixtureDatabase extends PDO {
    public function prepare(string $sql, array $options=[]): PDOStatement|false {
        // Translate one MySQL timestamp expression used by device telemetry.
        return parent::prepare(str_replace('DATE_SUB(NOW(),INTERVAL 5 MINUTE)',"datetime('now','-5 minutes')",$sql),$options);
    }
}
function db() {
    static $pdo;
    if (!$pdo) {
        $pdo = new FixtureDatabase('sqlite:'.__DIR__.'/fixture.sqlite',null,null,[PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        $pdo->sqliteCreateFunction('NOW',static fn()=>gmdate('Y-m-d H:i:s'));
        $pdo->exec('PRAGMA foreign_keys=ON');
    }
    return $pdo;
}
`);
  run(`
    $db=db();
    $db->exec("CREATE TABLE users(id INTEGER PRIMARY KEY,display_name TEXT,email TEXT,password_hash TEXT,role TEXT,is_active INTEGER,created_at TEXT);
      INSERT INTO users VALUES(1,'Private owner','owner@example.test','first','fan',1,'2020-01-01 00:00:00'),
        (2,'Second','second@example.test','second','fan',1,'2021-01-01 00:00:00'),
        (3,'Restricted','limited@example.test','third','artist',1,'2021-01-01 00:00:00');
      CREATE TABLE permissions(permission_key TEXT);
      CREATE TABLE role_permissions(role TEXT,permission_key TEXT);
      INSERT INTO role_permissions VALUES('fan','account.access'),('fan','chat.access'),('artist','chat.access');
      CREATE TABLE browser_shares_v2010(sender_user_id INTEGER,created_at TEXT,deleted_at TEXT);
      INSERT INTO browser_shares_v2010 VALUES(1,'2025-01-01 00:00:00',NULL);
      CREATE TABLE browser_page_captures_v1(owner_user_id INTEGER,created_epoch INTEGER,state TEXT);
      CREATE TABLE agent_gmail_captures_v1(owner_user_id INTEGER,created_epoch INTEGER,state TEXT);
      CREATE TABLE extension_connection_requests_v2000(id INTEGER);
      CREATE TABLE extension_device_codes_v2100(id INTEGER);
      CREATE TABLE extension_devices_v2000(id INTEGER PRIMARY KEY,public_id TEXT,user_id INTEGER,credential_hash TEXT,
        capabilities_json TEXT,device_status TEXT,revoked_at TEXT,approved_at TEXT,extension_version TEXT,last_used_at TEXT,updated_at TEXT);
      CREATE TABLE extension_sessions_v2000(id INTEGER PRIMARY KEY,public_id TEXT,device_id INTEGER,token_hash TEXT,
        capabilities_json TEXT,expires_at TEXT,revoked_at TEXT,last_used_at TEXT)");
    vp3_annotated_onboarding_install_v1($db);
    vp3_annotated_limits_install_v1($db);
    $device=$db->prepare("INSERT INTO extension_devices_v2000 VALUES(?,?,?,?,?,'active',?,'2025-01-01 00:00:00','1.0.0',NULL,NULL)");
    foreach (['a'=>1,'b'=>1,'c'=>3,'d'=>1] as $key=>$user) {
        $device->execute([ord($key),$key,$user,hash('sha256',str_repeat($key,64)),
            json_encode($key==='b' ? [] : ['team.chat.read']),$key==='d'?'2025-06-01':null]);
    }
    $db->prepare("INSERT INTO extension_sessions_v2000 VALUES(1,'old',97,?,?,'2099-01-01',NULL,NULL)")
       ->execute([hash('sha256',str_repeat('e',64)),json_encode(['team.chat.read'])]);
    foreach (['owner'=>1,'second'=>2,'limited'=>3,'participant'=>1,'delegated'=>1] as $name=>$user) {
        session_id('test-'.$name);
        session_start();
        $_SESSION=['user_id'=>$user,'auth_password_fingerprint'=>auth_password_fingerprint($user,[1=>'first',2=>'second',3=>'third'][$user]),
                   'csrf_token'=>'valid-'.$name,$name=>true];
        session_write_close();
    }
  `);
  server = spawn(php,['-d','session.save_path='+root,'-S','127.0.0.1:'+port,'-t',root],
    {env:{...process.env,VP3_PROCESS_DEBUG:'on'}, stdio:'ignore'});
  await once(server,'spawn');
  for (let n=0; n<60; n++) {
    try { await fetch(origin); break; } catch { await wait(25); }
  }
  const ids = new Set();
  async function request(status, {method='POST', web, token, version=token?'1':'',
    csrf=web?'valid-'+web:'', action='review', extra={}}={}) {
    const headers = {'X-Request-ID':'client-supplied'};
    if (web) headers.Cookie = 'PHPSESSID=test-' + web;
    if (token) headers.Authorization = 'Bearer ' + token.repeat(64);
    if (version) headers['X-VP3-Contract-Version'] = version;
    const body = new URLSearchParams({action,...extra});
    if (csrf) body.set('csrf_token',csrf);
    const response = await fetch(origin+'/'+endpoint, {method,headers,body:method==='POST'?body:undefined,
      signal:AbortSignal.timeout(5000)});
    const raw = await response.text();
    assert.equal(response.status,status,method+' '+action+' '+raw.slice(0,200));
    const trace = response.headers.get('x-vp3-request-id');
    assert.match(trace,/^[a-f0-9]{16}$/);
    assert.equal(trace,response.headers.get('x-vp3-process'));
    assert.ok(!ids.has(trace));
    ids.add(trace);
    assert.match(response.headers.get('cache-control'),/no-store/);
    if (method==='OPTIONS') return assert.equal(raw,'');
    const data = JSON.parse(raw);
    assert.equal(data.request_id,trace);
    assert.doesNotMatch(raw,/private owner|@example|credential_hash|token_hash|valid-owner/i);
    assert.equal(data.ok,status===200);
    if (status!==200) assert.ok(!('state' in data));
    if (status===429) assert.ok(Number(response.headers.get('retry-after'))>0);
    return data.state;
  }
  await request(204,{method:'OPTIONS'});
  await request(405,{method:'GET'});
  await request(401);
  await request(419,{web:'owner',csrf:''});
  await request(419,{web:'owner',csrf:'valid-second'});
  await request(419,{web:'owner',csrf:'',extra:{'csrf_token[]':'valid-owner'}});
  await request(422,{web:'owner',action:'self-certify'});
  await request(403,{web:'limited'});
  await request(403,{web:'participant'});
  await request(403,{web:'delegated',token:'a'});
  await request(422,{web:'owner',token:'a',version:''});
  await request(422,{token:'a',version:'2'});
  await request(401,{web:'owner',version:'1'});
  await request(401,{web:'owner',token:'f'}); // invalid token cannot use the web cookie
  await request(401,{token:'d'}); // revoked
  await request(401,{token:'e'}); // old short-lived session
  await request(403,{token:'b'}); // absent chat capability
  await request(403,{web:'owner',token:'c'}); // device account lacks account.access
  await request(403,{token:'a',action:'dismiss'});
  assert.equal(run("echo db()->query('SELECT COUNT(*) FROM annotated_onboarding_v1')->fetchColumn();"),'0');
  assert.equal(run("echo db()->query('SELECT COUNT(*) FROM annotated_limits_v1')->fetchColumn();"),'0');
  const other = await request(200,{web:'second',extra:{user_id:1}});
  assert.equal(other.completion_percent,75);
  assert.equal(other.milestones.first_annotation_created.complete,false);
  const paired = await request(200,{token:'a',web:'second',csrf:''});
  assert.equal(paired.completion_percent,100);
  assert.equal(Object.keys(paired.milestones).length,11);
  assert.equal(paired.milestones.extension_offer_dismissed.complete,false);
  const dismissed = await request(200,{web:'owner',action:'dismiss'});
  assert.equal(dismissed.milestones.extension_offer_dismissed.complete,true);
  assert.deepEqual(await request(200,{token:'a'}),dismissed);
  assert.deepEqual(await request(200,{web:'second'}),other);
  run("db()->exec('UPDATE annotated_limits_v1 SET hit_count=120,window_start='.(time()+60).' WHERE user_id=1');");
  await request(429,{web:'owner'});
  await request(429,{token:'a'});
  run("db()->exec('DROP TABLE annotated_onboarding_v1');");
  await request(503,{web:'second'});
  console.log('Annotated onboarding HTTP authorization and account isolation passed for '+ids.size+' requests');
} finally {
  if (server?.pid && server.exitCode===null) {
    server.kill();
    await once(server,'exit');
  }
  rmSync(root,{recursive:true,force:true});
}
