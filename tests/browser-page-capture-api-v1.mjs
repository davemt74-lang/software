// Actual HTTP controller. Device authentication and native kernels are isolated here;
// browser-page-capture-v1.php separately exercises real SQL, effects and concurrency.
import assert from 'node:assert/strict';
import {spawn} from 'node:child_process';
import {copyFileSync,mkdirSync,mkdtempSync,rmSync,writeFileSync} from 'node:fs';
import {createServer} from 'node:net';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
const root=mkdtempSync(join(tmpdir(),'vp3-page-http-'));let server,logs='',checks=0;
try{
  mkdirSync(join(root,'api'));mkdirSync(join(root,'includes'));
  copyFileSync(new URL('../api/extension-page-capture-v1.php',import.meta.url),join(root,'api/extension-page-capture-v1.php'));
  writeFileSync(join(root,'includes/bootstrap.php'),`<?php
function db():PDO{static $p;if(!$p){$p=new PDO('sqlite::memory:');$p->exec("CREATE TABLE users(id INT,role TEXT,is_active INT);INSERT INTO users VALUES(1,'member',1),(2,'member',1)");}return $p;}
function user_account_types_for_user_id($id,$role):array{return [$role];}
function has_permission($name,$user):bool{return !isset($_SERVER['HTTP_X_FIXTURE_DENY_ROLE']);}
function personal_capability_has_v242($name,$user):bool{return !isset($_SERVER['HTTP_X_FIXTURE_DENY_ROLE'])&&!(isset($_SERVER['HTTP_X_FIXTURE_NO_KNOWLEDGE_ACCESS'])&&$name==='personal_knowledge.access');}
function personal_knowledge_folders($pdo,$user):array{return [['id'=>1,'folder_name'=>'Research']];}
function user_calendar_default_timezone_v1300($pdo,$user):string{return 'America/Phoenix';}
function table_exists($table):bool{return !isset($_SERVER['HTTP_X_FIXTURE_SCHEMA_MISSING']);}
`);
  writeFileSync(join(root,'includes/extension-device-auth-v2001.php'),`<?php
class VP3ExtensionSecurityExceptionV2001 extends RuntimeException{public int $httpStatus=403;public string $apiCode='capability_denied';}
function vp3_extension_apply_cors_v2001():void{header('Access-Control-Allow-Origin: chrome-extension://fixture');}
function vp3_extension_session_authenticate_v2001($pdo):?array{static $n=0;$n++;if(isset($_SERVER['HTTP_X_FIXTURE_ANONYMOUS'])||($n>1&&isset($_SERVER['HTTP_X_FIXTURE_REVOKED'])))return null;return ['user_id'=>(int)($_SERVER['HTTP_X_FIXTURE_OWNER']??1),'device_id'=>$n>1&&isset($_SERVER['HTTP_X_FIXTURE_DEVICE_CHANGE'])?'other':'device'];}
function vp3_extension_session_has_capability_v2001($session,$cap):bool{return !isset($_SERVER['HTTP_X_FIXTURE_DENY_CAP'])&&!($cap==='knowledge.write'&&isset($_SERVER['HTTP_X_FIXTURE_NO_KNOWLEDGE']));}
`);
  writeFileSync(join(root,'includes/agent-chat-runtime-v2160.php'),`<?php
function vp3_agent_chat_resolve_agent_v380($pdo,$user,$id):?array{if($user['id']!==1||!in_array($id,[0,7],true))throw new DomainException('Foreign Agent.',403);return $id?['id'=>$id]:null;}
function vp3_agent_chat_agent_id_v380($agent):int{return $agent['id']??0;}
`);
  writeFileSync(join(root,'includes/agent-specialist-management-v1.php'),`<?php
function vp3_specialist_management_access_v1($pdo,$user,$specialist,$background=false):array{return ['allowed'=>empty($_SERVER['HTTP_X_FIXTURE_SPECIALIST_DISABLED'])];}
`);
  writeFileSync(join(root,'includes/browser-page-capture-v1.php'),`<?php
const BROWSER_PAGE_CAPTURE_V1='vp3.browser-page-capture.v1';
function vp3_annotation_access_v1($pdo,$user,$background=false):array{return ['id'=>'annotation','display_name'=>'Page Scout','allowed'=>empty($_SERVER['HTTP_X_FIXTURE_SPECIALIST_DISABLED'])];}
function browser_page_scope_v1($pdo,$user,$session,$agent,$chat,$current):array{if(!$current()||!in_array($chat,[0,11,12],true))throw new DomainException('Private scope changed.',403);return [];}
function browser_page_row_v1($pdo,$user,$session,$agent,$id,$current):array{browser_page_scope_v1($pdo,$user,$session,$agent,11,$current);if(!preg_match('/^[a-f0-9]{32}$/D',$id))throw new DomainException('Invalid ID.',422);if($id===str_repeat('f',32))throw new DomainException('Unknown receipt.',404);return ['conversation_id'=>11];}
function browser_page_prepare_v1($pdo,$user,$session,$agent,$input,$current):array{browser_page_scope_v1($pdo,$user,$session,$agent,$input['conversation_id'],$current);header('X-Fixture-Operation: prepare');return ['id'=>str_repeat('a',32),'conversation_id'=>11,'state'=>'prepared'];}
function browser_page_status_v1($pdo,$user,$session,$agent,$id,$current):array{header('X-Fixture-Operation: status');return ['id'=>$id,'state'=>'ready'];}
function browser_page_analyze_v1($pdo,$user,$session,$agent,$id,$input,$current):array{if(!$current())throw new DomainException('Changed scope.',403);header('X-Fixture-Operation: analyze');return ['id'=>$id,'state'=>'ready'];}
function browser_page_save_v1($pdo,$user,$session,$agent,$id,$kind,$fields,$current):array{if(!$current())throw new DomainException('Changed scope.',403);header('X-Fixture-Operation: save');return ['kind'=>$kind,'id'=>100];}
`);
  writeFileSync(join(root,'includes/browser-page-auto-v1.php'),`<?php
require __DIR__.'/browser-page-capture-v1.php';
function browser_page_auto_list_v1($pdo,$user,$session):array{return ['ready'=>true,'grants'=>[]];}
function browser_page_auto_enable_v1($pdo,$user,$session,$agent,$chat,$input,$current):array{if(!$current())throw new DomainException('Changed.',403);header('X-Fixture-Operation: auto_enable');return ['id'=>str_repeat('b',32)];}
function browser_page_auto_pause_v1($pdo,$user,$session,$id):array{header('X-Fixture-Operation: auto_pause');return ['paused'=>true];}
function browser_page_auto_prepare_v1($pdo,$user,$session,$agent,$chat,$input,$current):array{if(!$current())throw new DomainException('Changed.',403);header('X-Fixture-Operation: auto_prepare');return ['id'=>str_repeat('a',32)];}
function browser_page_auto_cancel_v1($pdo,$user,$session,$agent,$id,$current):array{header('X-Fixture-Operation: auto_cancel');return ['cancelled'=>true];}
class BrowserPageAutomaticDispatchV1{static function resolve(...$args):self{return new self;}}
`);
  const port=await new Promise(resolve=>{const s=createServer().listen(0,'127.0.0.1',()=>{const p=s.address().port;s.close(()=>resolve(p));});});
  server=spawn(process.env.PHP_BINARY||'php',['-S',`127.0.0.1:${port}`,'-t',root],{stdio:['ignore','pipe','pipe']});server.stdout.on('data',d=>logs+=d);server.stderr.on('data',d=>logs+=d);
  const url=`http://127.0.0.1:${port}/api/extension-page-capture-v1.php`;
  for(let i=0;i<80;i++){try{await fetch(url);break;}catch{await new Promise(r=>setTimeout(r,25));}}
  const scope={agent_id:7,conversation_id:11},id='a'.repeat(32);
  async function request(body,headers={},method='POST'){const r=await fetch(url,{method,headers:{'Content-Type':'application/json','X-VP3-Contract-Version':'1',...headers},...(method==='POST'?{body:typeof body==='string'?body:JSON.stringify(body)}:{})});return {r,data:r.status===204?null:await r.json()};}
  async function expect(body,headers,status,label,method){const x=await request(body,headers,method);assert.equal(x.r.status,status,label);if(status>=400){assert.equal(x.data.ok,false);assert.equal(typeof x.data.error.message,'string');assert.equal(x.r.headers.get('x-fixture-operation'),null,'Rejected request cannot reach a kernel: '+label);}checks++;return x;}
  await expect(null,{},405,'GET rejected','GET');await expect(null,{},204,'Preflight does not require authentication','OPTIONS');
  const options={...scope,action:'options'};let x=await expect(options,{},200,'Connected options');assert.equal(x.data.knowledge,true);assert.deepEqual(x.data.specialists,{curiosity:true,research:true});assert.equal(x.r.headers.get('cache-control'),'no-store');
  x=await expect(options,{'X-Fixture-Specialist-Disabled':'1'},200,'Disabled specialists stay unavailable');assert.deepEqual(x.data.specialists,{curiosity:false,research:false});assert.equal(x.data.annotation_specialist.allowed,false);assert.equal(x.data.annotation_background.allowed,false);assert.equal(x.data.annotation,true,'Manual notes remain available independently of paid Annotation');
  x=await expect(options,{'X-Fixture-No-Knowledge-Access':'1'},200,'Knowledge access entitlement');assert.equal(x.data.knowledge,false);assert.deepEqual(x.data.folders,[]);
  x=await expect(options,{'X-Fixture-Schema-Missing':'1'},200,'Additive upgrade readiness');assert.equal(x.data.ready,false);
  await expect(options,{'X-VP3-Contract-Version':'2'},422,'Unknown contract');await expect(options,{'X-Fixture-Anonymous':'1'},401,'No connection');
  for(const header of ['X-Fixture-Deny-Role','X-Fixture-Deny-Cap','X-Fixture-Revoked','X-Fixture-Device-Change'])await expect(options,{[header]:'1'},403,header);
  for(const agent_id of ['7',-1,null,{},[]])await expect({...options,agent_id},{},422,'Typed exact Agent');
  for(const conversation_id of ['11',-1,null,{},[]])await expect({...options,conversation_id},{},422,'Typed exact Chat');
  await expect({...options,agent_id:8},{},403,'Foreign Agent');await expect(options,{'X-Fixture-Owner':'2'},403,'Foreign owner');await expect({...options,conversation_id:88},{},403,'Foreign Chat');
  for(const value of ['[]','"scalar"','null','{bad','x'.repeat(500001)])await expect(value,{},value.length>500000?413:422,'Bounded structured body');
  await expect({...options,action:'send_email'},{},422,'No arbitrary operation');await expect({...options,token:'private'},{},422,'No unsupported selector');
  const prepare={...scope,action:'prepare',request_id:id,source:{mode:'text',url:'https://example.test',title:'Camera',text:'Selected material'}};
  x=await expect(prepare,{},200,'Exact prepare kernel');assert.equal(x.r.headers.get('x-fixture-operation'),'prepare');
  const status={...scope,action:'status',id};x=await expect(status,{},200,'Status recovery is read-only');assert.equal(x.r.headers.get('x-fixture-operation'),'status');
  await expect({...status,conversation_id:0},{},422,'Saved record needs a Chat');await expect({...status,conversation_id:12},{},409,'Receipt Chat mismatch');await expect({...status,id:'f'.repeat(32)},{},404,'Unknown receipt');await expect({...status,id:[]},{},422,'Typed record ID');
  const analyze={...status,action:'analyze',confirmed:true,image:'',timezone:'America/Phoenix'};
  x=await expect(analyze,{},200,'Explicit selected-area analysis');assert.equal(x.r.headers.get('x-fixture-operation'),'analyze');
  const save={...status,action:'save',confirmed:true,kind:'calendar',fields:{title:'Reviewed title'}};
  x=await expect(save,{},200,'Reviewed native save');assert.equal(x.r.headers.get('x-fixture-operation'),'save');
  for(const body of [analyze,save])for(const confirmed of [false,1,'true',null])await expect({...body,confirmed},{},422,'Explicit confirmation');
  for(const body of [options,status,prepare,analyze,save])await expect({...body,target_url:'https://private.test/action?token=x'},{},422,'Strict operation keys');
  for(const fields of [null,[],1,'text'])await expect({...save,fields},{},422,'Native fields object');
  await expect({...save,kind:'knowledge'},{'X-Fixture-No-Knowledge':'1'},403,'Knowledge browser grant');await expect({...save,kind:'knowledge'},{'X-Fixture-No-Knowledge-Access':'1'},403,'Knowledge account access');
  const enabled={...scope,action:'auto_enable',site:'https://example.test',request_id:id,daily_limit:3,interval_seconds:120,confirmed:true};
  x=await expect(enabled,{},200,'Website permission requires a protected explicit enable');assert.equal(x.r.headers.get('x-fixture-operation'),'auto_enable');
  for(const confirmed of [false,1,'true',null])await expect({...enabled,confirmed},{},422,'Typed automatic consent');
  for(const action of ['auto_list','auto_pause'])await expect({...scope,action},{},200,'Native automatic '+action);
  await expect({...scope,action:'auto_prepare',grant_id:id,generation:id,request_id:id,source:prepare.source},{},200,'Approved automatic preparation');
  await expect({...scope,action:'auto_analyze',grant_id:id,generation:id,id,timezone:'UTC'},{},200,'Approved automatic analysis');
  await expect({...scope,action:'auto_cancel',id},{},200,'Never-dispatched automatic cancellation');
  await expect({...enabled,arbitrary_url:'https://private.test'},{},422,'Strict automatic permission keys');
  await expect(enabled,{'X-Fixture-Revoked':'1'},403,'Revoked automatic permission');
  console.log('BROWSER_PAGE_HTTP=PASS ('+checks+' cases)');
}catch(e){console.error(logs.slice(-2500));throw e;}
finally{if(server){server.kill();await new Promise(r=>server.once('exit',r));}rmSync(root,{recursive:true,force:true});}
