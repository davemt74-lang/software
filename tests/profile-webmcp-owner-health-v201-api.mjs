import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import net from 'node:net';
import {spawn,spawnSync} from 'node:child_process';
import {setTimeout as delay} from 'node:timers/promises';
import {fileURLToPath} from 'node:url';

// Real HTTP endpoint, private service, public dispatcher and SQL. Authentication
// and unrelated business-readiness providers are explicit isolated fixtures.
const repo=path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const root=fs.mkdtempSync(path.join(os.tmpdir(),'vp3-owner-health-'));
const php=process.env.VP3_PHP_BINARY||process.env.PHP_BINARY||'php';
let server,logs='';let checks=0;
function run(code,args=[]){
  const r=spawnSync(php,['-r',code,...args],{encoding:'utf8',env:{...process.env,HEALTH_FIXTURE_ROOT:root}});
  assert.equal(r.status,0,r.stderr||r.stdout);return r.stdout;
}
const mutate=sql=>run('require getenv("HEALTH_FIXTURE_ROOT")."/includes/bootstrap.php";db()->exec($argv[1]);',[sql]);
const dump=()=>run('require getenv("HEALTH_FIXTURE_ROOT")."/includes/bootstrap.php";foreach(["users","user_profiles","vp3_radar_properties","vp3_radar_events"] as $t)echo json_encode(db()->query("SELECT * FROM ".$t." ORDER BY 1")->fetchAll());');
try{
  for(const dir of ['api','includes','tests/fixtures'])fs.mkdirSync(path.join(root,dir),{recursive:true});
  for(const file of ['api/profile-webmcp-health-v201.php','includes/profile-webmcp-owner-health-v201.php','includes/profile-webmcp-health-v201.php','includes/profile-webmcp-analytics-v130.php','includes/profile-webmcp-tool-router-v191.php','includes/profile-webmcp-confirmation-v192.php','includes/agent-observation-authority-v1.php','tests/fixtures/profile-webmcp-owner-health-v201.php'])fs.copyFileSync(path.join(repo,file),path.join(root,file));
  for(const name of ['profile-webmcp-v100','profile-webmcp-actions-v150','profile-webmcp-external-v120','profile-webmcp-continuity-v194','profile-webmcp-continuity-v195'])fs.writeFileSync(path.join(root,'includes',name+'.php'),'<?php // Explicit business module fixture.\n');
  fs.writeFileSync(path.join(root,'includes/bootstrap.php'),`<?php
define('OWNER_HEALTH_REAL_ROUTER',true);
require dirname(__DIR__).'/tests/fixtures/profile-webmcp-owner-health-v201.php';
set_error_handler(static function($level,$message,$file,$line){throw new ErrorException($message,0,$level,$file,$line);});
class HttpHealthStatement extends PDOStatement{
  public function fetchAll(int $mode=PDO::FETCH_DEFAULT,mixed ...$args):array{
    if(str_contains($this->queryString,'FROM vp3_radar_events'))$GLOBALS['history_reads']++;
    return parent::fetchAll($mode,...$args);
  }
}
$GLOBALS['history_reads']=0;
$GLOBALS['health_pdo']=new PDO('sqlite:'.dirname(__DIR__).'/fixture.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_STATEMENT_CLASS=>[HttpHealthStatement::class]]);
`);
  fs.writeFileSync(path.join(root,'public.php'),`<?php
require __DIR__.'/includes/bootstrap.php';
require __DIR__.'/includes/profile-webmcp-owner-health-v201.php';
require __DIR__.'/includes/profile-webmcp-tool-router-v191.php';
define('VP3_PROFILE_WEBMCP_MANIFEST_V100','vp3.profile.webmcp.v1');
function vp3_profile_webmcp_release_descriptor_v196():array{return ['fixture'=>true];}
function vp3_profile_webmcp_compatibility_public_v203(array $tools):array{return [];}
$surface=($_GET['surface']??'')==='external_site'?'external_site':'native_profile';
$pdo=db();$profile=profile_for_user($pdo,1,false);
$manifest=['capabilities'=>['profile'=>true],'allowed_tools'=>['vp3.profile.capabilities.get'],'resolver'=>['version'=>'fixture']];
vp3_profile_webmcp_dispatch_v191($pdo,$profile,current_user(),$manifest,$surface,'vp3.profile.capabilities.get',[],[],null,microtime(true),static function($ok,$payload,$status){
  http_response_code($status);header('Content-Type: application/json');echo json_encode(['ok'=>$ok,'payload'=>$payload,'fixture_history_reads'=>$GLOBALS['history_reads']]);exit;
},['property'=>['id'=>12,'is_active'=>1]]);
`);
  run('require getenv("HEALTH_FIXTURE_ROOT")."/includes/bootstrap.php";owner_health_fixture_schema_v201(db());owner_health_fixture_event_v201(db(),1);owner_health_fixture_event_v201(db(),2,1,12,"external_site",["client_registered_tool_count"=>1,"client_expected_tool_count"=>1,"server_expected_tool_count"=>1]);owner_health_fixture_event_v201(db(),3,2,21,"native_profile",["result_code"=>"OTHER_OWNER_PRIVATE"]);');
  const listener=net.createServer();await new Promise(resolve=>listener.listen(0,'127.0.0.1',resolve));const port=listener.address().port;await new Promise(resolve=>listener.close(resolve));
  const origin=`http://127.0.0.1:${port}`;
  server=spawn(php,['-S',`127.0.0.1:${port}`,'-t',root],{env:process.env,stdio:['ignore','pipe','pipe']});
  server.stdout.on('data',b=>logs+=b);server.stderr.on('data',b=>logs+=b);
  let ready=false;for(let n=0;n<100;n++){try{await fetch(origin+'/public.php');ready=true;break;}catch{await delay(50);}}
  assert.ok(ready,logs);
  async function request(query='',viewer=1,status=200,options={}){
    const response=await fetch(origin+'/api/profile-webmcp-health-v201.php'+query,{...options,headers:{'X-Fixture-Viewer':String(viewer),...options.headers}});
    const body=await response.text();assert.equal(response.status,status,body+'\n'+logs);
    assert.match(response.headers.get('cache-control'),/private, no-store/);assert.equal(response.headers.get('pragma'),'no-cache');assert.equal(response.headers.get('x-content-type-options'),'nosniff');
    assert.doesNotMatch(body,/SECRET|confirmation_token|payer_email|public_key|details_json/);
    if(viewer!==2)assert.doesNotMatch(body,/OTHER_OWNER_PRIVATE/);checks++;
    return JSON.parse(body);
  }
  const before=dump();
  const own=await request();assert.equal(own.health.property.id,11);assert.equal(own.health.status,'healthy');assert.equal(own.health.private,true);
  const external=await request('?property_id=12');assert.equal(external.health.surface,'external_site');assert.equal(external.health.registration.registered_tool_count,1);
  const other=await request('',2);assert.equal(other.health.property.id,21);assert.equal(other.health.recent.sample_size,1);
  await request('',0,401);await request('',3,403);await request('?property_id=21',1,404);await request('?property_id=12',2,404);
  await request('',1,403,{headers:{'X-Fixture-Participant':'1'}});
  await request('',1,405,{method:'POST'});
  for(const query of ['?owner_id=2','?property_id=-1','?property_id=01','?property_id=1e2','?property_id[]=11','?property_id=999999999999999999999'])await request(query,1,400);
  for(const surface of ['native_profile','external_site'])for(const viewer of [0,1,2]){
    const response=await fetch(origin+'/public.php?surface='+surface,{headers:{'X-Fixture-Viewer':String(viewer)}});assert.equal(response.status,200,logs);
    const body=await response.json();assert.equal(body.fixture_history_reads,0);assert.deepEqual(Object.keys(body.payload.health),['contract','version','status','healthy','surface','contains_sensitive_payload']);checks++;
  }
  assert.equal(dump(),before,'all read-only HTTP paths preserve canonical records');
  for(const column of ['is_active','account_allowed','profile_allowed']){
    mutate(`UPDATE users SET ${column}=0 WHERE id=1`);await request('',1,403);mutate(`UPDATE users SET ${column}=1 WHERE id=1`);
  }
  mutate('UPDATE vp3_radar_properties SET is_active=0 WHERE id=12');assert.equal((await request('?property_id=12')).health.status,'degraded');
  mutate('UPDATE vp3_radar_properties SET is_active=1 WHERE id=12');
  mutate("UPDATE vp3_radar_events SET occurred_at='2020-01-01 00:00:00' WHERE property_id=11");assert.equal((await request()).health.registration.state,'stale');
  mutate('DELETE FROM vp3_radar_events WHERE property_id=11');assert.equal((await request()).health.status,'unknown');
  assert.doesNotMatch(logs,/PHP (?:Warning|Fatal|Parse|Notice)/);
  console.log(`PROFILE_WEBMCP_OWNER_HEALTH_V201_HTTP=PASS (${checks} requests)`);
}finally{
  if(server){server.kill();await new Promise(resolve=>server.once('exit',resolve));}
  fs.rmSync(root,{recursive:true,force:true});
}
