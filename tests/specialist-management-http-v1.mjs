import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { execFileSync, spawn } from 'node:child_process';
import fs from 'node:fs/promises';
import net from 'node:net';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const source=path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const root=await fs.mkdtemp(path.join(os.tmpdir(),'vp3-sm1-http-'));
const quote=value=>"'"+value.replaceAll('\\','\\\\').replaceAll("'","\\'")+"'";
await fs.mkdir(path.join(root,'api'));await fs.mkdir(path.join(root,'includes'));
await fs.mkdir(path.join(root,'admin'));
await fs.copyFile(path.join(source,'api/specialist-management-v1.php'),path.join(root,'api/specialist-management-v1.php'));
await fs.copyFile(path.join(source,'admin/specialists.php'),path.join(root,'admin/specialists.php'));
await fs.writeFile(path.join(root,'admin/_header.php'),'<!doctype html><html><body>');
await fs.writeFile(path.join(root,'admin/_footer.php'),'</body></html>');
await fs.writeFile(path.join(root,'includes/bootstrap.php'),`<?php require ${quote(path.join(source,'tests/fixtures/specialist-management-http-v1.php'))};
function require_login():void{if(!current_user()){http_response_code(401);exit('Sign in');}}
function require_permission(string $key):void{if(!has_permission($key,current_user())){http_response_code(403);exit('Denied');}}
function verify_csrf():bool{return ($_POST['csrf_token']??'')===csrf_token();}
function csrf_field():string{return '<input name="csrf_token" value="fixture-sm1-csrf">';}
function e(mixed $value):string{return htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8');}
function url(string $value):string{return $value;}
`);
await fs.writeFile(path.join(root,'includes/agent-specialist-management-http-v1.php'),`<?php require_once ${quote(path.join(source,'includes/agent-specialist-management-http-v1.php'))};`);
await fs.writeFile(path.join(root,'ready.txt'),'ready');
const probe=net.createServer();await new Promise(resolve=>probe.listen(0,'127.0.0.1',resolve));
const port=probe.address().port;await new Promise(resolve=>probe.close(resolve));
const php=process.env.PHP_BINARY||'php';
const fixtureEnv={...process.env,VP3_SM1_TEST_ROOT:root,VP3_SM1_TEST_DSN:`sqlite:${path.join(root,'fixture.sqlite')}`};
const fixtureSql=sql=>JSON.parse(execFileSync(php,['-r',
  '$pdo=new PDO(getenv("VP3_SM1_TEST_DSN"),null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);echo json_encode($pdo->query($argv[1])->fetchAll(PDO::FETCH_ASSOC),JSON_THROW_ON_ERROR);',sql],
  {env:fixtureEnv,encoding:'utf8'}));
const server=spawn(php,['-S',`127.0.0.1:${port}`,'-t',root],{
  env:fixtureEnv,stdio:['ignore','ignore','pipe'],
});
let logs='';server.stderr.on('data',chunk=>{logs+=chunk;});
const base=`http://127.0.0.1:${port}/api/specialist-management-v1.php`;
const binding=user=>createHash('sha256').update(`vp3.specialist-management.v1\0${user}\0\0fixture-sm1-csrf`).digest('hex');
let checks=0;
async function call(input={},status=200,{method='GET',user=1,headers={},raw}={}) {
  const url=method==='GET'?base+'?'+new URLSearchParams(input):base;
  const response=await fetch(url,{method,headers:{'X-Fixture-User':String(user),'X-VP3-Owner-Binding':binding(user),'X-CSRF-Token':'fixture-sm1-csrf',...headers},
    ...(method==='POST'?{body:raw??JSON.stringify(input)}:{})});
  const text=await response.text();assert.equal(response.status,status,text+'\n'+logs.slice(-1500));
  assert.match(response.headers.get('cache-control'),/no-store/);
  assert.equal(response.headers.get('x-content-type-options'),'nosniff');
  const result=JSON.parse(text);assert.equal(result.ok,status===200);checks++;return result;
}
const post=(input,status=200,options={})=>call(input,status,{...options,method:'POST'});
const item=(state,id)=>state.specialists.find(row=>row.id===id);
try {
  let ready=false;for(let i=0;i<60;i++){try{if((await fetch(`http://127.0.0.1:${port}/ready.txt`)).ok){ready=true;break;}}catch{}await new Promise(r=>setTimeout(r,50));}
  assert.ok(ready,logs);
  let result=await call();let state=result.state;
  assert.equal(result.ownerBinding,binding(1));assert.equal(state.slots.limit,5);
  assert.deepEqual(state.specialists.filter(row=>row.active).map(row=>row.id),['tasks','planning','research','brainstorm','curiosity']);
  assert.equal(state.usage.allowance,1000);assert.equal(state.usage.used,250);assert.equal(state.usage.remaining,700);
  await assert.rejects(fs.stat(path.join(root,'private')),error=>error.code==='ENOENT');
  await call({},401,{headers:{'X-Fixture-Anonymous':'1'}});
  await call({},403,{user:4});await call({},403,{user:5});
  await call({},403,{headers:{'X-Fixture-Participant':'1'}});
  await call({},409,{headers:{'X-VP3-Owner-Binding':binding(2)}});
  await call({},405,{method:'DELETE'});
  await call({owner_user_id:'2'},422);
  const change={action:'update',specialist:'gmail',revision:state.revision,changes:{display_name:'June'}};
  await post(change,419,{headers:{'X-CSRF-Token':'wrong'}});
  await post({...change,user_id:2},422);
  await post({},422,{raw:'{'});await post({},422,{raw:'null'});await post({},422,{raw:'['});
  result=await post(change);state=result.state;
  assert.equal(item(state,'gmail').display_name,'June');assert.equal(item(state,'gmail').enabled,false);assert.equal(state.slots.used,0);
  await post(change,409);
  await post({...change,revision:state.revision,changes:{display_name:'x'.repeat(61)}},422);
  await post({...change,revision:state.revision,changes:{enabled:'false'}},422);
  result=await post({...change,revision:state.revision,changes:{enabled:true}});state=result.state;
  assert.equal(state.slots.used,1);assert.equal(item(state,'gmail').active,true);
  const beforeUsage=state.usage;
  let soul=await call({view:'soul',specialist:'email'});
  assert.equal(soul.soul.role,'email');assert.equal(soul.soul.version,0);
  const original=soul.soul.content;
  const savedText='Always identify the exact email and summarize the requested next step.';
  const save={action:'soul_save',specialist:'gmail',revision:soul.soul.revision,content:savedText};
  await post({...save,role:'main'},422);await post({...save,specialist:'../../other'},422);
  await post(save,409,{headers:{'X-VP3-Owner-Binding':binding(2)}});
  soul=await post(save);assert.equal(soul.soul.version,1);assert.equal(soul.soul.content,savedText+'\n');assert.deepEqual(soul.history,[1,0]);
  await post(save,409);
  const other=await call({view:'soul',specialist:'gmail'},200,{user:2});assert.equal(other.soul.content,original);assert.equal(other.soul.version,0);
  await post({...save,revision:soul.soul.revision},409,{user:2});
  const preview=await call({view:'soul',specialist:'gmail',version:'0'});assert.equal(preview.preview.content,original);assert.equal(preview.soul.version,1);
  await call({view:'soul',specialist:'gmail',version:'999'},422);
  await call({view:'soul',specialist:'gmail',version:'../0'},422);
  soul=await post({action:'soul_reset',specialist:'gmail',revision:soul.soul.revision});assert.equal(soul.soul.version,2);assert.equal(soul.soul.content,original);
  soul=await post({action:'soul_restore',specialist:'gmail',revision:soul.soul.revision,version:1});assert.equal(soul.soul.version,3);assert.equal(soul.soul.content,savedText+'\n');assert.deepEqual(soul.history,[3,2,1,0]);
  state=soul.state;result=await post({action:'update',specialist:'gmail',revision:state.revision,changes:{enabled:false}});
  soul=await call({view:'soul',specialist:'gmail'});assert.equal(soul.soul.version,3);assert.equal(item(result.state,'gmail').display_name,'June');
  assert.deepEqual(result.state.usage,beforeUsage);
  // Every catalog Soul resolves to a packaged template and remains owner scoped.
  for(const specialist of state.specialists){
    const value=await call({view:'soul',specialist:specialist.id});
    assert.equal(value.soul.role,specialist.soul_role);assert.ok(value.soul.content.length>60);
    const text=`Private ${specialist.id} preferences for this account only. Ask one useful question at a time.`;
    const updated=await post({action:'soul_save',specialist:specialist.id,revision:value.soul.revision,content:text});
    assert.equal(updated.soul.content,text+'\n');
    const foreign=await call({view:'soul',specialist:specialist.id},200,{user:2});
    assert.notEqual(foreign.soul.content,text+'\n');assert.equal(foreign.soul.version,0);
  }
  // The real administrator controller uses the same durable policy and CSRF.
  const adminUrl=`http://127.0.0.1:${port}/admin/specialists.php`;
  let response=await fetch(adminUrl,{headers:{'X-Fixture-User':'1'}});assert.equal(response.status,403);checks++;
  response=await fetch(adminUrl,{headers:{'X-Fixture-User':'3'}});
  let html=await response.text();assert.equal(response.status,200);assert.match(html,/Manage platform availability/);
  const adminRevision=html.match(/name="revision" value="([a-f0-9]{64})"/)[1];
  const adminForm={owner_user_id:'0',revision:adminRevision,specialist:'tasks',enabled:'0',csrf_token:'wrong'};
  response=await fetch(adminUrl,{method:'POST',headers:{'X-Fixture-User':'3'},body:new URLSearchParams(adminForm)});
  html=await response.text();assert.match(html,/Session expired/);assert.equal(item((await call()).state,'tasks').active,true);
  response=await fetch(adminUrl,{method:'POST',headers:{'X-Fixture-User':'3'},body:new URLSearchParams({...adminForm,csrf_token:'fixture-sm1-csrf'})});
  html=await response.text();assert.match(html,/Specialist availability saved/);
  assert.equal(item((await call()).state,'tasks').reason,'platform_disabled');
  response=await fetch(adminUrl,{method:'POST',headers:{'X-Fixture-User':'3'},body:new URLSearchParams({...adminForm,enabled:'1',csrf_token:'fixture-sm1-csrf'})});
  html=await response.text();assert.match(html,/changed/i);state=(await call()).state;assert.equal(item(state,'tasks').active,false);checks+=3;
  // Lost saved records must not become defaults or suggest that rerunning an
  // upgrade alone restores the account. Exercise the real error controller.
  const unavailableMessage='Specialist settings are unavailable. Ask an administrator to check Database Upgrade and stored settings.';
  const unavailable={ok:false,error:unavailableMessage,message:unavailableMessage};
  assert.equal(fixtureSql("SELECT setting_value FROM settings WHERE setting_key='vp3_specialist_saved_v1_owner:1'").length,1);
  fixtureSql('DELETE FROM agent_specialist_management_v1 WHERE owner_user_id=1');
  assert.deepEqual(await call({},503),unavailable);
  assert.deepEqual(await post({action:'update',specialist:'gmail',revision:state.revision,changes:{enabled:true}},503),unavailable);
  assert.equal(fixtureSql('SELECT owner_user_id FROM agent_specialist_management_v1 WHERE owner_user_id=1').length,0);
  assert.equal(fixtureSql("SELECT setting_value FROM settings WHERE setting_key='vp3_specialist_saved_v1_admin:global'").length,1);
  fixtureSql("DELETE FROM agent_specialist_management_admin_v1 WHERE scope_key='global'");
  for(const init of [{},{method:'POST',body:new URLSearchParams({...adminForm,csrf_token:'fixture-sm1-csrf'})}]){
    response=await fetch(adminUrl,{...init,headers:{'X-Fixture-User':'3'}});html=await response.text();
    assert.equal(response.status,200);
    assert.match(html,/Specialist settings are unavailable\. Check Database Upgrade and stored settings\./);
    assert.doesNotMatch(html,/Specialist availability saved|name="specialist"|SQLSTATE|preferences_json|rules_json/);
    checks++;
  }
  assert.equal(fixtureSql("SELECT scope_key FROM agent_specialist_management_admin_v1 WHERE scope_key='global'").length,0);
  fixtureSql("DELETE FROM agent_specialist_management_meta_v1 WHERE meta_key='rollout'");
  assert.deepEqual(await call({},503),unavailable);
  // Genuine first installation still returns the explicit system-update state.
  for(const table of ['agent_specialist_management_v1','agent_specialist_management_admin_v1','agent_specialist_management_meta_v1','agent_specialist_management_jobs_v1'])fixtureSql('DROP TABLE '+table);
  fixtureSql("DELETE FROM settings WHERE setting_key='vp3_specialist_management_installed_v1' OR setting_key LIKE 'vp3_specialist_saved_v1_%'");
  result=await call();assert.equal(result.state.ready,false);assert.equal(result.state.reason,'upgrade_required');
  console.log(`PASS specialist management HTTP: ${checks} real controller requests; private Soul, ownership, CSRF, revision, quota, activation and unavailable-storage recovery behavior`);
} finally {
  server.kill('SIGTERM');await new Promise(resolve=>server.once('exit',resolve));await fs.rm(root,{recursive:true,force:true});
}
