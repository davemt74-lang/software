import assert from 'node:assert/strict';
import {spawn} from 'node:child_process';
import {copyFileSync,mkdirSync,mkdtempSync,rmSync,writeFileSync} from 'node:fs';
import {createServer} from 'node:net';
import {tmpdir} from 'node:os';
import {join} from 'node:path';

// The exact production HTTP entry point; native service behavior has separate MySQL tests.
const root=mkdtempSync(join(tmpdir(),'vp3-chat-sources-http-'));let server,logs='',checks=0;
try{
  mkdirSync(join(root,'api'));mkdirSync(join(root,'includes'));
  copyFileSync(new URL('../api/chat-sources-v1.php',import.meta.url),join(root,'api/chat-sources-v1.php'));
  writeFileSync(join(root,'includes/bootstrap.php'),`<?php
header('X-Fixture-Read-Only: '.(defined('VP3_SPECIALIST_USAGE_READ_ONLY')&&VP3_SPECIALIST_USAGE_READ_ONLY?'1':'0'));
session_start();
$_SESSION=['user_id'=>(int)($_SERVER['HTTP_X_OWNER']??1),'auth_password_fingerprint'=>hash('sha256',($_SERVER['HTTP_X_OWNER']??1).':fixture-password'),'csrf_token'=>'source-csrf'];
function current_user():?array{return isset($_SERVER['HTTP_X_ANONYMOUS'])?null:['id'=>(int)($_SERVER['HTTP_X_OWNER']??1)];}
function has_permission($permission,$user):bool{return !isset($_SERVER['HTTP_X_DENY']);}
function csrf_token():string{return 'source-csrf';}
function db():PDO{static $pdo;if(!$pdo){$pdo=new PDO('sqlite::memory:');$pdo->exec("CREATE TABLE users(id INTEGER PRIMARY KEY,password_hash TEXT,is_active INTEGER);INSERT INTO users VALUES(1,'fixture-password',1),(2,'fixture-password',1)");}return $pdo;}
`);
  writeFileSync(join(root,'includes/agent-chat-runtime-v2160.php'),'<?php');
  copyFileSync(new URL('../includes/agent-email-preferences-http-v1.php',import.meta.url),join(root,'includes/agent-email-preferences-http-v1.php'));
  writeFileSync(join(root,'includes/agent-brain-soul-v1.php'),'<?php');
  writeFileSync(join(root,'includes/agent-connection-email-chat-v1.php'),`<?php
function agent_connection_email_chat_authority_v1(PDO $pdo,array $user,array $principal,int $chat):array{
 if(isset($_SERVER['HTTP_X_REVOKED']))throw new DomainException('Private access changed.',403);return $user;
}
`);
  writeFileSync(join(root,'includes/chat-sources-chat-v1.php'),`<?php
const VP3_CHAT_SOURCES_MAX_V1=10;const VP3_CHAT_SOURCES_BODY_V1=24000;const VP3_CHAT_SOURCES_TEXT_V1=60000;
class AgentConnectionExceptionV1 extends RuntimeException{}class AgentConnectionGmailExceptionV1 extends RuntimeException{}
function vp3_chat_sources_scope_v1($pdo,$user,$agent,$chat):array{
 if($user['id']!==1||$agent!==7||$chat!==11||isset($_SERVER['HTTP_X_PARTICIPANT'])||isset($_SERVER['HTTP_X_PHONE']))throw new DomainException('Private Chat required.',403);
 return ['user'=>$user,'agent_id'=>$agent,'conversation_id'=>$chat,'principal'=>['agent_id'=>$agent]];
}
function vp3_chat_sources_emails_v1($pdo,$scope,$query,$cursor):array{
 if(isset($_SERVER['HTTP_X_END_SESSION'])){session_start();$_SESSION['user_id']=2;session_write_close();}
 if(isset($_SERVER['HTTP_X_CHANGE_PASSWORD']))$pdo->exec("UPDATE users SET password_hash='new-password' WHERE id=1");
 header('X-Fixture-Action: emails');return ['items'=>[['key'=>'email:exact','ref'=>'opaque-selection','title'=>$query]],'next_cursor'=>'opaque-page','coverage'=>'ready'];}
function vp3_chat_sources_captures_v1($pdo,$scope,$query,$range,$cursor):array{
 if(!in_array($range,['chat','agent'],true))throw new DomainException('Invalid scope',422);
 header('X-Fixture-Action: capture');return ['items'=>[],'next_cursor'=>null,'scope'=>$range,'coverage'=>'ready'];}
function vp3_chat_sources_thread_v1($pdo,$scope,$ref):array{header('X-Fixture-Action: thread');return ['items'=>[],'count'=>12,'total_count'=>12,'truncated'=>true];}
function vp3_chat_sources_preview_v1($pdo,$scope,$ref,$reviews):array{header('X-Fixture-Action: preview');return ['key'=>'email:exact','text'=>'Exact selected body','coverage'=>'readable'];}
function vp3_chat_sources_public_source_v1($source,$scope):array{return $source;}
function vp3_chat_sources_review_v1($pdo,$scope,$selections):array{
 if(!$selections)throw new DomainException('Select at least one source',422);
 header('X-Fixture-Action: review');return ['id'=>str_repeat('a',32),'revision'=>str_repeat('b',64),'owner_user_id'=>1,'agent_id'=>7,'conversation_id'=>11,'count'=>count($selections),'sources'=>[]];}
function vp3_chat_sources_get_v1($pdo,$scope,$id):array{header('X-Fixture-Action: get');return ['id'=>$id,'available'=>true,'owner_user_id'=>1,'agent_id'=>7,'conversation_id'=>11,'count'=>1,'sources'=>[]];}
`);
  const port=await new Promise(resolve=>{const socket=createServer().listen(0,'127.0.0.1',()=>{const p=socket.address().port;socket.close(()=>resolve(p));});});
  server=spawn('php',['-S',`127.0.0.1:${port}`,'-t',root],{stdio:['ignore','pipe','pipe']});server.stdout.on('data',v=>logs+=v);server.stderr.on('data',v=>logs+=v);
  const url=`http://127.0.0.1:${port}/api/chat-sources-v1.php`;
  for(let i=0;i<100;i++){try{await fetch(url);break;}catch{await new Promise(r=>setTimeout(r,40));}}
  const base={owner_key:'1',agent_id:7,conversation_id:11,csrf_token:'source-csrf'};
  async function post(body,headers={}){const r=await fetch(url,{method:'POST',headers:{'Content-Type':'application/json',...headers},body:typeof body==='string'?body:JSON.stringify(body)});return {r,data:await r.json()};}
  async function expect(body,headers,status,label){const {r,data}=await post(body,headers);assert.equal(r.status,status,label);assert.equal(data.ok,false,label);checks++;}
  for(const [action,extra] of [['list',{kind:'emails',query:'vendor quotes'}],['list',{kind:'capture',query:'pricing',scope:'agent'}],['preview',{ref:'opaque'}],['thread',{ref:'opaque'}],['review',{selections:[{ref:'opaque'}]}],['get',{group_id:'a'.repeat(32)}]]){
    const request={...base,action,...extra};const {r,data}=await post(request);assert.equal(r.status,200);assert.equal(data.ok,true);
    assert.equal(data.owner_key,'1');assert.equal(data.agent_id,7);assert.equal(data.conversation_id,11);
    assert.equal(r.headers.get('cache-control'),'private, no-store');assert.equal(r.headers.get('x-fixture-read-only'),'1');assert.equal(data.limits.max_sources,10);checks++;
    await expect(request,{'X-Anonymous':'1'},401,action+' requires signed-in owner');
    await expect({...request,owner_key:'2'},{},409,action+' rejects changed browser owner');
    await expect({...request,csrf_token:'wrong'},{},419,action+' requires CSRF');
    await expect({...request,agent_id:8},{},403,action+' cannot cross Agent');
    await expect({...request,conversation_id:12},{},403,action+' cannot cross Chat');
    await expect(request,{'X-Participant':'1'},403,action+' denies participant surface');
    await expect(request,{'X-Phone':'1'},403,action+' denies paired phone');
    await expect(request,{'X-Revoked':'1'},403,action+' rechecks live authority');
    await expect({...request,content:'forged source body'},{},422,action+' cannot inject source content');
  }
  await expect({...base,action:'send_email'},{},422,'the source picker cannot send mail');
  await expect({...base,action:'list',kind:'emails'},{'X-End-Session':'1'},401,'real session identity is rechecked after browsing');
  await expect({...base,action:'list',kind:'emails'},{'X-Change-Password':'1'},401,'real password fingerprint is rechecked after browsing');
  await expect({...base,action:'list',kind:'emails',query:[]},{},422,'search must be text');
  await expect({...base,action:'list',kind:'emails',cursor:[]},{},422,'cursor must be text');
  await expect({...base,action:'list',kind:'capture',scope:'all_users'},{},422,'scope cannot broaden to other owners');
  await expect({...base,action:'preview',ref:[]},{},422,'preview requires a source token');
  await expect({...base,action:'review',selections:'forged'},{},422,'review requires selection list');
  await expect({...base,action:'get',group_id:[]},{},422,'restore requires group identity');
  await expect([] ,{},422,'JSON list is rejected');await expect('null',{},422,'null JSON is rejected');
  await expect('{',{},422,'malformed JSON is rejected');await expect('x'.repeat(150001),{},413,'request body is bounded');
  const get=await fetch(url);assert.equal(get.status,405);checks++;
  console.log(`CHAT_SOURCES_API=PASS (${checks} assertions)`);
}catch(error){console.error(logs);throw error;}finally{if(server){server.kill('SIGTERM');await new Promise(resolve=>server.once('exit',resolve));}rmSync(root,{recursive:true,force:true});}
