import assert from 'node:assert/strict';
import {spawn} from 'node:child_process';
import {once} from 'node:events';
import {copyFileSync, mkdirSync, mkdtempSync, rmSync, writeFileSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {setTimeout as wait} from 'node:timers/promises';
import {localPort} from './fixtures/phone-site-v1.mjs';

// Exercise the actual controllers, usage controls and DDD headers with a
// disposable SQLite fixture. Identity and downstream services are test doubles.
const root = mkdtempSync(join(tmpdir(), 'vp3-limits-'));
const routes = ['browser-share-media-v2040','browser-source-feed-v2050','browser-trust-v2080',
                'live-rooms-v2070','search-v2090','research-projects-v2060'];
const port = await localPort();
const origin = 'http://127.0.0.1:' + port;
const copy = path => copyFileSync(new URL('../' + path, import.meta.url), join(root, path));
let server;
try {
  mkdirSync(join(root,'api'));
  mkdirSync(join(root,'includes'));
  for (const route of routes) copy('api/' + route + '.php');
  for (const service of [...routes, 'extension-device-auth-v2001','search-discovery-v2090']) {
    writeFileSync(join(root,'includes',service+'.php'), '<?php');
  }
  copy('includes/annotated-limits-v1.php');
  copy('includes/annotated-schema-v1.php');
  copy('includes/cloud-process-debug-v1.php');
  writeFileSync(join(root,'includes/bootstrap.php'), `<?php
require_once __DIR__.'/cloud-process-debug-v1.php';
require_once __DIR__.'/annotated-limits-v1.php';
Vp3CloudProcessV1::begin();
const VP3_BROWSER_SOURCE_FEED_V2050='source', VP3_BROWSER_TRUST_V2080='trust',
      VP3_LIVE_ROOMS_V2070='live', VP3_SEARCH_DISCOVERY_V2090='search', VP3_RESEARCH_PROJECTS_V2060='research';
function db(){
    $pdo = new PDO('sqlite:'.__DIR__.'/limits.sqlite');
    $pdo->exec('CREATE TABLE IF NOT EXISTS users(id INTEGER PRIMARY KEY); INSERT OR IGNORE INTO users VALUES (8)');
    vp3_annotated_limits_install_v1($pdo);
    foreach (['annotation_publish','annotation_comment','source_follow','media_upload','source_observe',
        'live_create','live_read','live_send','claim_create','report_create','search_read','search_write','research_write'] as $scope) {
        [$limit,$window]=vp3_annotated_limit_policy_v1($scope);
        $count=$scope==='research_write' ? $limit-1 : $limit;
        $pdo->prepare("INSERT INTO annotated_limits_v1 VALUES('u:8',?,8,?,?)
            ON CONFLICT(subject_key,rate_scope) DO UPDATE SET window_start=excluded.window_start")
            ->execute([$scope,intdiv(time(),$window)*$window,$count]);
    }
    return $pdo;
}
function vp3_extension_apply_cors_v2001(){}
function current_user(){return ['id'=>8];}
function csrf_token(){return 'fixture';}
function vp3_browser_share_media_require_ready_v2040($pdo){return $pdo;}
function vp3_browser_source_feed_require_ready_v2050($pdo){return $pdo;}
function vp3_browser_trust_require_ready_v2080($pdo){return $pdo;}
function vp3_live_room_require_ready_v2070($pdo){return $pdo;}
function vp3_search_require_ready_v2090($pdo){return $pdo;}
function vp3_research_require_ready_v2060($pdo){return $pdo;}
function vp3_extension_session_authenticate_v2001($pdo){return ['user_id'=>8];}
function vp3_extension_session_has_capability_v2000($session,$cap){return true;}
function vp3_extension_session_has_capability_v2001($session,$cap){return $_SERVER['HTTP_AUTHORIZATION']!=='Bearer denied';}
function vp3_browser_source_toggle_share_state_v2050(...$args){return ['saved'=>true];}
function vp3_live_room_leave_v2070(...$args){return [];}
function vp3_live_room_cloak_v2070(...$args){return [];}
function vp3_live_room_end_v2070(...$args){return [];}
`);
  server = spawn(process.env.VP3_PHP_BINARY || 'php',['-S','127.0.0.1:'+port,'-t',root], {
    env:{...process.env, VP3_PROCESS_DEBUG:'on'}, stdio:'ignore',
  });
  await once(server, 'spawn');
  for (let n = 0; n < 60; n++) {
    try { await fetch(origin); break; } catch { await wait(25); }
  }
  const [media,source,trust,live,search,research] = routes;
  const ids = new Set();
  async function request(route, action, status, {get=false, auth='', csrf='fixture'}={}) {
    const headers = {'Content-Type':'application/json','X-Request-ID':'untrusted-request-id'};
    if (auth) Object.assign(headers, {Authorization:'Bearer '+auth, 'X-VP3-Contract-Version':'1'});
    const result = await fetch(origin+'/api/'+route+'.php'+(get?'?action='+action:''), {
      method:get?'GET':'POST', headers, body:get?undefined:JSON.stringify({action,csrf_token:csrf}),
      signal:AbortSignal.timeout(5000)
    });
    const data = await result.json();
    assert.equal(result.status,status,route+' '+action);
    if (status !== 429) return assert.equal(result.headers.get('retry-after'),null);
    assert.equal(data.error.code,'rate_limited');
    const retry = Number(result.headers.get('retry-after'));
    assert.ok(retry > 0 && retry <= 3600);
    assert.match(result.headers.get('access-control-expose-headers'),/Retry-After/);
    assert.match(data.request_id,/^[0-9a-f]{16}$/);
    assert.equal(data.request_id,result.headers.get('x-vp3-request-id'));
    assert.equal(data.request_id,result.headers.get('x-vp3-process'));
    assert.ok(!ids.has(data.request_id));
    ids.add(data.request_id);
  }
  // Web and extension calls use the same final research slot across routes.
  await request(source,'research',200);
  await request(research,'create_project',429,{auth:'allowed'});
  await request(research,'create_project',403,{auth:'denied'});
  await request(research,'create_project',419,{csrf:'invalid'});
  await request(media,'upload',429,{auth:'allowed'});
  for (const action of ['publish','comment','share_team','follow_source']) await request(source,action,429);
  for (const action of ['observe_source','claim_create','report_create']) await request(trust,action,429);
  for (const action of ['create','send','heartbeat','join']) await request(live,action,429);
  for (const action of ['list','source_rooms','room','poll']) await request(live,action,429,{get:true});
  for (const action of ['leave','cloak','end']) await request(live,action,200);
  await request(search,'save_search',429);
  await request(search,'search',429,{get:true});
  console.log('Annotated HTTP limits passed across six API controllers');
} finally {
  if (server?.pid && server.exitCode === null) {
    server.kill();
    await once(server, 'exit');
  }
  rmSync(root, {recursive:true,force:true});
}
