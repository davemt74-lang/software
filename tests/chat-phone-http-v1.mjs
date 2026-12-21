// Call the unmodified controllers through the full production bootstrap. Domain
// tests preload Chat helpers and cannot catch a missing endpoint dependency.
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import path from 'node:path';
import os from 'node:os';
import net from 'node:net';
import {randomBytes} from 'node:crypto';
import {fileURLToPath} from 'node:url';
import {execFileSync,spawn} from 'node:child_process';

assert.ok(process.env.VP3_TEST_MYSQL_DSN,'Use an isolated MySQL fixture server.');
const source=path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const root=await fs.mkdtemp(path.join(os.tmpdir(),'vp3-chat-phone-http-'));
const php=process.env.PHP_BINARY||process.env.VP3_PHP_BINARY||'php';
const database='vp3_chat_phone_'+randomBytes(6).toString('hex');
const env={...process.env,VP3_CHAT_PHONE_HTTP_ROOT:root,VP3_CHAT_PHONE_HTTP_DATABASE:database};
const setup=`<?php
$root=getenv('VP3_CHAT_PHONE_HTTP_ROOT');$database=getenv('VP3_CHAT_PHONE_HTTP_DATABASE');
ini_set('display_errors','stderr');
if(PHP_SAPI!=='cli'||!preg_match('/\\Avp3_chat_phone_[a-f0-9]{12}\\z/D',$database))throw new RuntimeException('Use an isolated fixture.');
$dsn=preg_replace('/;?dbname=[^;]*/i','',getenv('VP3_TEST_MYSQL_DSN'));
$user=getenv('VP3_TEST_MYSQL_USER');$pass=getenv('VP3_TEST_MYSQL_PASS');
$pdo=new PDO($dsn,$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
if(($argv[1]??'')==='cleanup'){$pdo->exec('DROP DATABASE IF EXISTS '.$database);exit;}
if(in_array($argv[1]??'',['break-phone-read','restore-phone-read'],true)){
    $pdo->exec('USE '.$database);
    $pdo->exec($argv[1]==='break-phone-read'
        ?'ALTER TABLE phone_cloud_numbers_v100 CHANGE phone_e164 hidden_phone_e164 VARCHAR(20) NOT NULL'
        :'ALTER TABLE phone_cloud_numbers_v100 CHANGE hidden_phone_e164 phone_e164 VARCHAR(20) NOT NULL');exit;
}
if(($argv[1]??'')==='history-pages'){
    $pdo->exec('USE '.$database);
    require_once $root.'/includes/agent-chat-read-v1.php';vp3_chat_read_ensure_schema_v1($pdo);
    $q=$pdo->prepare('INSERT INTO chat_messages(conversation_id,role,message,context_json,created_at) VALUES(1,?,?,?,?)');
    for($i=0;$i<326;$i++)$q->execute(['assistant','History page '.$i,'{}',$i%2?'2020-01-01 00:00:00':'2099-01-01 00:00:00']);
    echo (int)$pdo->query('SELECT COUNT(*) FROM chat_messages WHERE conversation_id=1')->fetchColumn();exit;
}
if(in_array($argv[1]??'',['member-page-on','member-page-off','member-page-presence'],true)){
    define('VP3_SPECIALIST_USAGE_READ_ONLY',true);require $root.'/includes/bootstrap.php';$pdo=db();
    require_once $root.'/includes/agent-page-engagement-v1.php';
    if($argv[1]==='member-page-presence'){
        $q=$pdo->query('SELECT surface,context_key,details_json FROM agent_activity_state WHERE user_id=1');echo json_encode($q->fetch(PDO::FETCH_ASSOC));exit;
    }
    agent_job_engine_ensure_schema_v1900($pdo);
    vp3_agent_memory_scope_ensure_schema_v410($pdo);
    $owner=$pdo->query('SELECT * FROM users WHERE id=1')->fetch(PDO::FETCH_ASSOC);
    $agent=vp3_agent_chat_resolve_agent_v380($pdo,$owner,7);$principal=vp3_agent_chat_principal_v380($owner,$agent);
    $result=vp3_initiative_chat_v1($pdo,$owner,$principal,['conversation_id'=>2],$argv[1]==='member-page-on'?'on':'off',null);
    echo json_encode($result);exit;
}
if(($argv[1]??'')==='upgrade-contacts'){
    define('VP3_SPECIALIST_USAGE_READ_ONLY',true);require $root.'/includes/bootstrap.php';
    campaigns_rewards_core_crm_ensure_v100(db());vp3_profile_visitor_replies_crm_install_v1(db());vp3_phone_caller_contacts_ensure_schema_v1(db());
    db()->exec("INSERT INTO crm_contacts(public_id,owner_user_id,name,email,email_normalized,phone,status) VALUES('11111111-1111-4111-8111-111111111111',1,'Known caller','',NULL,'+16025550999','active'),('22222222-2222-4222-8222-222222222222',2,'Foreign contact','',NULL,'+16025550777','active')");exit;
}
if(($argv[1]??'')==='test-mode-fixture'){
    define('VP3_SPECIALIST_USAGE_READ_ONLY',true);require $root.'/includes/bootstrap.php';
    require_once $root.'/includes/phone-test-mode-native-v1.php';
    subscription_grant_entitlement_v340(1,'phone.voice',1);
    $_SESSION=['user_id'=>1,'auth_password_fingerprint'=>hash('sha256','1:fixture-hash')];
    $owner=db()->query('SELECT * FROM users WHERE id=1')->fetch(PDO::FETCH_ASSOC);$owner['id']=1;
    VP3OperatorOwnerPhoneV1::saveNumber(db(),$owner,['phone_e164'=>'+16025550999','expected_revision'=>'0'],time());exit;
}
if(in_array($argv[1]??'',['test-mode-drop','test-mode-upgrade'],true)){
    define('VP3_SPECIALIST_USAGE_READ_ONLY',true);require $root.'/includes/bootstrap.php';require_once $root.'/includes/phone-test-mode-v1.php';
    if($argv[1]==='test-mode-drop')db()->exec('DROP TABLE vp3_phone_test_tabs_v1');else vp3_phone_test_install_v1(db());exit;
}
if(($argv[1]??'')==='companion-fixture'){
    define('VP3_SPECIALIST_USAGE_READ_ONLY',true);require $root.'/includes/bootstrap.php';$pdo=db();
    $device=$pdo->query("SELECT id FROM vp3_phone_devices_v1 WHERE owner_user_id=1 AND device_status='approved' LIMIT 1")->fetchColumn();
    $contact=(int)$pdo->query("SELECT id FROM crm_contacts WHERE owner_user_id=1 AND name='Known caller'")->fetchColumn();
    if(!$device||!$contact)throw new RuntimeException('The existing owner pairing and contact are required.');
    $profile=str_repeat('b',32);$call=str_repeat('c',32);$exchange=str_repeat('e',32);$now=time();
    $pdo->prepare('DELETE FROM vp3_phone_communication_profiles_v1 WHERE owner_user_id=1 AND device_id=?')->execute([$device]);
    $pdo->prepare('INSERT INTO vp3_phone_communication_profiles_v1(owner_user_id,device_id,profile_id,revision,owner_requests,holder_requests,updated_epoch) VALUES(1,?,?,1,1,1,?)')->execute([$device,$profile,$now]);
    $pdo->prepare('UPDATE crm_contacts SET connected_phone_id=? WHERE id=? AND owner_user_id=1')->execute([$device,$contact]);
    $pdo->prepare("INSERT INTO phone_browser_calls_v1(public_id,owner_user_id,agent_id,phone_number_id,phone_e164,peer_e164,direction,conversation_id,chat_agent_id,state,created_epoch,updated_epoch) VALUES(?,1,7,1,'+16025550101','+16025550999','inbound',2,7,'completed',?,?)")->execute([$call,$now,$now]);
    $pdo->prepare("INSERT INTO vp3_phone_information_v1(owner_user_id,device_id,profile_id,exchange_id,profile_revision,version,kind,state,message,response,created_epoch,updated_epoch,expires_epoch) VALUES(1,?,?,?,1,1,'update','pending','Fixture companion item','',?,?,?)")->execute([$device,$profile,$exchange,$now,$now,$now+3600]);
    $pdo->prepare('INSERT INTO phone_call_shares_v1(owner_user_id,call_id,contact_id,device_id,exchange_id) VALUES(1,?,?,?,?)')->execute([$call,$contact,$device,$exchange]);
    // Reproduce the existing unqualified utf8mb4 table default against the
    // pairing/information installer's explicit utf8mb4_unicode_ci tables.
    $pdo->exec('ALTER TABLE phone_call_shares_v1 CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci');exit;
}
if(in_array($argv[1]??'',['companion-mode','companion-collations','companion-crm-collation'],true)){
    $pdo->exec('USE '.$database);
    if($argv[1]==='companion-collations'){
        echo json_encode($pdo->query("SELECT TABLE_NAME,COLUMN_NAME,COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('phone_call_shares_v1','vp3_phone_information_v1','crm_contacts') AND COLUMN_NAME IN ('connected_phone_id','device_id','exchange_id') ORDER BY TABLE_NAME,COLUMN_NAME")->fetchAll(PDO::FETCH_ASSOC));exit;
    }
    if($argv[1]==='companion-crm-collation'){
        $pdo->exec('ALTER TABLE crm_contacts MODIFY connected_phone_id CHAR(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NULL');exit;
    }
    $mode=$argv[2]??'ready';
    if(!in_array($mode,['ready','withdrawn','expired','stale','share_device_case','share_exchange_case','info_profile_case','contact_device_case'],true))throw new RuntimeException('Unknown fixture mode.');
    $device=$pdo->query("SELECT id FROM vp3_phone_devices_v1 WHERE owner_user_id=1 AND device_status='approved' LIMIT 1")->fetchColumn();
    $pdo->exec('UPDATE vp3_phone_communication_profiles_v1 SET owner_requests=1,holder_requests=1,revision=1 WHERE owner_user_id=1');
    $pdo->prepare('UPDATE crm_contacts SET connected_phone_id=? WHERE owner_user_id=1')->execute([$device]);
    $pdo->prepare('UPDATE phone_call_shares_v1 SET device_id=?,exchange_id=? WHERE owner_user_id=1')->execute([$device,str_repeat('e',32)]);
    $pdo->prepare('UPDATE vp3_phone_information_v1 SET profile_id=?,profile_revision=1,expires_epoch=? WHERE owner_user_id=1')->execute([str_repeat('b',32),time()+3600]);
    if($mode==='withdrawn')$pdo->exec('UPDATE vp3_phone_communication_profiles_v1 SET holder_requests=0 WHERE owner_user_id=1');
    if($mode==='expired')$pdo->exec('UPDATE vp3_phone_information_v1 SET expires_epoch=1 WHERE owner_user_id=1');
    if($mode==='stale')$pdo->exec('UPDATE vp3_phone_information_v1 SET profile_revision=2 WHERE owner_user_id=1');
    if($mode==='share_device_case')$pdo->exec('UPDATE phone_call_shares_v1 SET device_id=UPPER(device_id) WHERE owner_user_id=1');
    if($mode==='share_exchange_case')$pdo->exec('UPDATE phone_call_shares_v1 SET exchange_id=UPPER(exchange_id) WHERE owner_user_id=1');
    if($mode==='info_profile_case')$pdo->exec('UPDATE vp3_phone_information_v1 SET profile_id=UPPER(profile_id) WHERE owner_user_id=1');
    if($mode==='contact_device_case')$pdo->exec('UPDATE crm_contacts SET connected_phone_id=UPPER(connected_phone_id) WHERE owner_user_id=1');
    exit;
}
if(in_array($argv[1]??'',['lock-launch','lock-history','lock-phone','lock-owner','phone-waiting','history-waiting','launch-state','queries'],true)){
    $pdo->exec('USE '.$database);
    if($argv[1]==='queries'){echo json_encode($pdo->query("SELECT STATE,INFO FROM information_schema.PROCESSLIST WHERE DB='".$database."'")->fetchAll(PDO::FETCH_ASSOC));exit;}
    if($argv[1]==='history-waiting'){
        echo (int)$pdo->query("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE (INFO LIKE 'SELECT id,role,message,context_json,created_at FROM chat_messages%' OR INFO LIKE 'SELECT COALESCE(MAX(id),0) FROM chat_messages%') AND STATE LIKE '%lock%'")->fetchColumn();exit;
    }
    if($argv[1]==='phone-waiting'){
        echo (int)$pdo->query("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE INFO LIKE 'SELECT %phone_browser_calls_v1%' AND STATE LIKE '%lock%'")->fetchColumn();exit;
    }
    if($argv[1]==='launch-state'){
        echo json_encode($pdo->query('SELECT last_stage,last_notice_key,next_check_at FROM agent_product_launches_v1 ORDER BY product_id')->fetchAll(PDO::FETCH_ASSOC));exit;
    }
    if($argv[1]==='lock-launch'){$pdo->beginTransaction();$pdo->query('SELECT product_id FROM agent_product_launches_v1 WHERE product_id=1 FOR UPDATE');}
    elseif($argv[1]==='lock-owner'){$pdo->beginTransaction();$pdo->query('SELECT id FROM users WHERE id=1 FOR UPDATE');}
    else $pdo->exec($argv[1]==='lock-phone'?'LOCK TABLES phone_browser_calls_v1 WRITE':'LOCK TABLES chat_messages WRITE');
    echo "locked\\n";fflush(STDOUT);fgets(STDIN);
    if($pdo->inTransaction())$pdo->rollBack();else $pdo->exec('UNLOCK TABLES');exit;
}
$pdo->exec('CREATE DATABASE '.$database.' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');$pdo->exec('USE '.$database);
$pdo->exec(file_get_contents($root.'/schema.sql'));
$pdo->exec("INSERT INTO users(id,email,password_hash,display_name,role) VALUES(1,'owner@example.test','fixture-hash','Owner','admin'),(2,'other@example.test','fixture-hash','Other owner','admin')");
$config=['db'=>['dsn'=>$dsn.';dbname='.$database,'user'=>$user,'pass'=>$pass], 'site'=>['name'=>'Fixture','base_path'=>'','email'=>'fixture@example.test']];
file_put_contents($root.'/config.php','<?php return '.var_export($config,true).';');
define('VP3_SPECIALIST_USAGE_READ_ONLY',true);
require $root.'/includes/bootstrap.php';
ensure_access_schema();user_agent_system_ensure_schema_v236(db());
// Match the additive Artist Workspace column used by the canonical Chat creator.
if(!column_exists('chat_conversations','artist_workspace_id'))db()->exec('ALTER TABLE chat_conversations ADD COLUMN artist_workspace_id BIGINT UNSIGNED NULL');
require_once $root.'/includes/agent-phone-shell-v1.php';
require_once $root.'/includes/agent-chat-runtime-v2160.php';
require_once $root.'/includes/phone-tracking-chat-v1.php';
vp3_phone_schema_v1(db());vp3_phone_chat_schema_v1(db());
require_once $root.'/includes/initiative-product-launch-v1.php';
agent_commerce_ensure_schema_v800(db());initiative_product_launch_schema_v1(db());
db()->exec("INSERT INTO user_agents(id,owner_user_id,agent_key,display_name) VALUES(7,1,'studio','Studio'),(8,2,'other','Other')");
db()->exec("INSERT INTO chat_conversations(id,user_id,user_agent_id,title) VALUES(1,1,NULL,'Saved Chat'),(2,1,7,'Studio Chat'),(3,2,8,'Other private Chat')");
db()->exec("INSERT INTO chat_messages(conversation_id,user_id,role,message) VALUES(1,1,'assistant','Saved system conversation'),(2,1,'assistant','Saved named conversation'),(3,2,'assistant','Other private words')");
vp3_phone_ensure_schema_v100(db());vp3_phone_sms_ensure_schema_v110(db());vp3_phone_voice_ensure_schema_v130(db());
vp3_phone_workspace_ensure_schema_v1(db());vp3_phone_voicemail_install_v1(db());vp3_phone_recording_ensure_schema_v1(db());
vp3_operator_auto_call_ensure_schema_v1(db());vp3_operator_live_ensure_schema_v1(db());
VP3OperatorOwnerPhoneV1::install(db());vp3_profile_browser_phone_install_v1(db());
crm_v180_ensure_schema();
artist_listening_v172_ensure_schema();
subscription_ensure_schema(db());subscription_grant_entitlement_v340(1,'phone.numbers',1);
db()->exec("INSERT INTO phone_cloud_numbers_v100(id,provider_sid,phone_e164,owner_user_id,agent_id,voice_enabled) VALUES(1,'PNaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa','+16025550101',1,7,1)");
db()->exec("INSERT INTO phone_voice_calls_v130(id,provider,provider_call_sid,owner_user_id,phone_number_id,agent_id,caller_e164,called_e164,state) VALUES(1,'twilio','CAaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',1,1,7,'+16025550999','+16025550101','completed')");
db()->exec("INSERT INTO phone_voice_recordings_v130(call_id,owner_user_id,provider,provider_recording_sid,recording_status,duration_seconds) VALUES(1,1,'twilio','REaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa','completed',12)");
// Exercise the installed Phone read with saved history before starting HTTP.
vp3_phone_workspace_state_v1(db(),['id'=>1],['agent_id'=>0,'conversation_id'=>1]);
db()->exec("INSERT INTO agent_commerce_products_v800(id,owner_user_id,product_key,title) VALUES(1,1,'waiting-product','Waiting product')");
db()->exec("INSERT INTO agent_product_launches_v1(product_id,owner_user_id,agent_id,conversation_id,next_check_at) VALUES(1,1,0,1,'2000-01-01 00:00:00')");
$_SESSION=['user_id'=>1,'auth_password_fingerprint'=>auth_password_fingerprint(1,'fixture-hash'),'csrf_token'=>str_repeat('a',64)];reset_current_user_cache();
$owner=current_user();$_SERVER['HTTP_X_VP3_WORKING_ATTENTION']=vp3_catch_up_page_binding_v1($owner);
$invite=vp3_phone_owner_v1(db(),1,'invite',['request_id'=>bin2hex(random_bytes(16))]);
$phone=vp3_phone_device_v1(db(),'','claim',['name'=>'Field phone','invite'=>$invite['invite'],'claim_key'=>bin2hex(random_bytes(32))]);
vp3_phone_chat_map_command_v1(db(),$owner,'approve',['device_id'=>$phone['device']['id'],'generation'=>$phone['device']['generation'],'request_id'=>bin2hex(random_bytes(16)), 'chat_origin'=>['agent_id'=>7,'conversation_id'=>2]]);
vp3_paired_phone_chat_v1(db(),$phone['token'],'chat_send',['device_id'=>$phone['device']['id'],'request_id'=>'a91619e0-e124-47a3-9669-431186a94953','message'=>'Private phone words']);
$first=['cookie'=>'PHPSESSID='.session_id(),'csrf'=>csrf_token(),'binding'=>vp3_catch_up_page_binding_v1($owner)];session_write_close();
session_id('phone-http-other-'.bin2hex(random_bytes(8)));session_start();
$_SESSION=['user_id'=>2,'auth_password_fingerprint'=>auth_password_fingerprint(2,'fixture-hash'),'csrf_token'=>str_repeat('b',64)];reset_current_user_cache();
$other=['cookie'=>'PHPSESSID='.session_id(),'csrf'=>csrf_token(),'binding'=>vp3_catch_up_page_binding_v1(current_user())];session_write_close();
echo json_encode(['owner'=>$first,'other'=>$other]);
`;
let server,blocker,logs='',checks=0;
const run=(...actions)=>execFileSync(php,['-d','display_errors=0','-d','error_reporting=22527','-d','session.save_path='+root+'/sessions',root+'/setup.php',...actions],{env,encoding:'utf8',maxBuffer:200000});
async function hold(action){
 blocker=spawn(php,[root+'/setup.php',action],{env,stdio:['pipe','pipe','pipe']});
 await new Promise((resolve,reject)=>{
  let output='';const timer=setTimeout(()=>reject(new Error('Database lock was not acquired')),5000);
  blocker.stdout.on('data',value=>{output+=value;if(output.includes('locked')){clearTimeout(timer);resolve();}});
  blocker.once('exit',code=>{clearTimeout(timer);if(!output.includes('locked'))reject(new Error('Lock helper exited: '+code));});
  blocker.stderr.on('data',value=>logs+=value);
 });
}
async function release(){
 if(!blocker)return;const child=blocker;blocker=null;
 if(child.exitCode===null){child.stdin.end('release\n');await new Promise(resolve=>child.once('exit',resolve));}
}
try{
 await fs.cp(path.join(source,'includes'),path.join(root,'includes'),{recursive:true});
 await fs.copyFile(path.join(source,'schema.sql'),path.join(root,'schema.sql'));
 await fs.mkdir(path.join(root,'api'));await fs.mkdir(path.join(root,'sessions'));
 for(const name of ['chat.php','chat-v236.php','agent-phone-shell-v1.php','phone-workspace-v1.php','agent-page-engagement-v1.php','phone-test-mode-v1.php','phone-test-mode-callback-v1.php'])await fs.copyFile(path.join(source,'api',name),path.join(root,'api',name));
 await fs.writeFile(path.join(root,'api','session-probe.php'),`<?php
 require dirname(__DIR__).'/includes/bootstrap.php';header('Content-Type: application/json');header('Cache-Control: no-store');
 $user=current_user();$input=json_decode(file_get_contents('php://input'),true);
 $ok=$user&&(int)$user['id']===1&&has_permission('chat.access',$user)
     &&hash_equals(csrf_token(),(string)($input['csrf_token']??''))
     &&hash_equals(vp3_catch_up_page_binding_v1($user),(string)($_SERVER['HTTP_X_VP3_WORKING_ATTENTION']??''));
 if(!$ok)http_response_code(403);echo json_encode(['ok'=>(bool)$ok]);`);
 await fs.writeFile(path.join(root,'setup.php'),setup);await fs.writeFile(path.join(root,'ready.txt'),'ready');
 const sessions=JSON.parse(run('setup'));
 const probe=net.createServer();await new Promise(r=>probe.listen(0,'127.0.0.1',r));const port=probe.address().port;await new Promise(r=>probe.close(r));
 server=spawn(php,['-d','display_errors=0','-d','session.save_path='+root+'/sessions','-S','127.0.0.1:'+port,'-t',root],{env:{...env,PHP_CLI_SERVER_WORKERS:'3'},detached:true,stdio:['ignore','ignore','pipe']});server.stderr.on('data',d=>logs+=d);
 const base='http://127.0.0.1:'+port;
 let ready=false;for(let n=0;n<80;n++){try{if((await fetch(base+'/ready.txt')).ok){ready=true;break;}}catch{}await new Promise(r=>setTimeout(r,50));}assert.ok(ready,logs);
 const call=async(api,body,{identity='owner',binding=sessions[identity].binding,status=200,csrf=sessions[identity].csrf,signal}={})=>{
   const session=sessions[identity];
   const response=await fetch(base+'/api/'+api,{method:'POST',signal,headers:{'Content-Type':'application/json',Cookie:session.cookie,'X-VP3-Working-Attention':binding},body:JSON.stringify({...body,csrf_token:csrf})});
   const text=await response.text();assert.equal(response.status,status,text+'\n'+logs.slice(-1500));
   assert.match(response.headers.get('cache-control'),/no-store/);
   assert.doesNotMatch(text,/SQLSTATE|Fatal error|fixture-hash|Call to undefined/);
   const data=JSON.parse(text);assert.equal(data.ok,status===200);checks++;return data;
 };
 const dueLaunch=run('launch-state');
 const testModeState=async({identity='owner',binding=sessions[identity].binding,status=200}={})=>{
   const response=await fetch(base+'/api/phone-test-mode-v1.php?action=state&agent_id=7',{headers:{Cookie:sessions[identity].cookie,'X-VP3-Working-Attention':binding}});
   const text=await response.text();assert.equal(response.status,status,text+'\n'+logs.slice(-1200));assert.doesNotMatch(text,/SQLSTATE|Fatal error|fixture-hash|Call to undefined/);checks++;return JSON.parse(text);
 };
 run('test-mode-fixture');
 const preflight=(await testModeState()).state;assert.equal(preflight.mode,'TEST MODE');assert.equal(preflight.phone_e164,'+16025550999');assert.equal(preflight.numbers.length,1);assert.equal(preflight.run,null);assert.match(preflight.worker_command,/phone-test-mode-worker.php.*--loop/);
 await testModeState({binding:sessions.other.binding,status:403});await testModeState({identity:'other',status:403});
 const tab={action:'tab',tab_id:'f'.repeat(32),sequence:1,closed:false,agent_id:7};
 await call('phone-test-mode-v1.php',tab);await call('phone-test-mode-v1.php',{...tab,sequence:2},{csrf:'expired',status:419});
 await call('phone-test-mode-v1.php',{...tab,sequence:2,closed:'false'},{status:422});
 const arm={action:'arm',mode:'TEST MODE',confirmed:true,request_id:'e'.repeat(32),agent_id:7,number_id:1,phone_revision:preflight.phone_revision,device_id:'',request:false,image:false};
 await call('phone-test-mode-v1.php',{...arm,confirmed:false},{status:422});
 const armed=await call('phone-test-mode-v1.php',arm);assert.equal(armed.state.run.state,'waiting_tabs');assert.equal(armed.state.run.tabs.open_tabs,1);
 assert.equal((await call('phone-test-mode-v1.php',arm)).state.run.test_id,arm.request_id,'native HTTP arm retry is idempotent');
 await call('phone-test-mode-v1.php',{...arm,destination:'+16025550000'},{status:422});
 await call('phone-test-mode-v1.php',{action:'cancel',test_id:arm.request_id,agent_id:7});assert.equal((await testModeState()).state.run.state,'cancelled');
 run('test-mode-drop');await testModeState({status:503});await testModeState({status:503});run('test-mode-upgrade');await testModeState();
 const badCarrier=await fetch(base+'/api/phone-test-mode-callback-v1.php?test='+arm.request_id+'&event=answer',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:'CallSid=CA'+'a'.repeat(32)});assert.notEqual(badCarrier.status,200);checks++;
 console.log('ok - production TEST MODE preflight, current session, saved admin number, exact arm retry, tab types, cancel, explicit upgrade and rejected carrier callback');
 const pageState=async(agent=7,identity='owner',binding=sessions[identity].binding,status=200)=>{
   const response=await fetch(base+'/api/agent-page-engagement-v1.php?agent_id='+agent,{headers:{Cookie:sessions[identity].cookie,'X-VP3-Working-Attention':binding}});
   const text=await response.text();assert.equal(response.status,status,text+'\n'+logs.slice(-1500));checks++;return JSON.parse(text);
 };
 assert.equal((await pageState()).state.enabled,false,'member pages do not opt an Agent into Initiative');
 const enabled=run('member-page-on');const member=(await pageState()).state;assert.equal(member.conversation_id,2,enabled);assert.equal(member.enabled,true);
 const pulse={action:'pulse',agent_id:7,conversation_id:2,policy_revision:member.policy_revision,after_id:member.latest_id,
   visible:true,focused:true,page_busy:false,activity_tab:'d'.repeat(32),activity_observed_at:Date.now(),activity_sequence:1};
 await call('agent-page-engagement-v1.php',pulse);
 const observation=JSON.parse(run('member-page-presence'));assert.equal(observation.surface,'agent_page');
 const observed=JSON.parse(observation.details_json);assert.equal(observed.member_page.agent_id,7);assert.equal(observed.chat_focused,undefined);
 await call('agent-page-engagement-v1.php',{...pulse,conversation_id:3},{status:409});
 await call('agent-page-engagement-v1.php',{...pulse,policy_revision:'f'.repeat(32)},{status:409});
 await call('agent-page-engagement-v1.php',{...pulse,page_busy:'false'},{status:422});
 await call('agent-page-engagement-v1.php',pulse,{csrf:'expired',status:419});
 await call('agent-page-engagement-v1.php',pulse,{binding:sessions.other.binding,status:403});
 await pageState(7,'other',sessions.other.binding,403);
 await call('agent-page-engagement-v1.php',{...pulse,activity_sequence:2,activity_observed_at:Date.now(),visible:false,focused:false});
 assert.equal(JSON.parse(JSON.parse(run('member-page-presence')).details_json).focused,false);
 run('member-page-off');await call('agent-page-engagement-v1.php',pulse,{status:409});
 console.log('ok - authenticated member-page destination, heartbeat, focus release, Agent/owner/session/CSRF/revision and typed-observation fences');
 const readPhone=async({identity='owner',binding=sessions[identity].binding,agent=0,conversation=1,status=200,failure}={})=>{
   const response=await fetch(base+'/api/phone-workspace-v1.php?action=state&agent_id='+agent+'&conversation_id='+conversation,{signal:AbortSignal.timeout(3000),headers:{Cookie:sessions[identity].cookie,'X-VP3-Working-Attention':binding}});
   const text=await response.text();assert.equal(response.status,status,text+'\n'+logs.slice(-1500));
   const data=JSON.parse(text);assert.equal(data.ok,status===200);
   if(failure){
    assert.equal(data.error,'phone_unavailable');assert.equal(data.diagnostic?.component,'connections');assert.equal(data.diagnostic?.failure,failure);
    assert.equal(response.headers.get('x-vp3-phone-component'),'connections');assert.equal(response.headers.get('x-vp3-phone-failure'),failure);
    assert.equal(data.diagnostic.source,'phone-workspace-v1.php');assert.ok(data.diagnostic.line>0);
    assert.equal(response.headers.get('x-vp3-phone-source'),data.diagnostic.source);assert.equal(Number(response.headers.get('x-vp3-phone-line')),data.diagnostic.line);
    assert.doesNotMatch(text,/SQLSTATE|hidden_phone|SELECT |\/tmp\/|fixture-hash/);
   }else if(status!==200)assert.equal(response.headers.get('x-vp3-phone-failure'),null,'Authorization errors expose no storage metadata');
   checks++;return data.state;
 };
 const phoneState=await readPhone();assert.equal(phoneState.numbers.length,1);assert.equal(phoneState.calls.length,1);assert.equal(phoneState.voicemails.length,1);
 assert.deepEqual(phoneState.contacts_readiness,{ready:false});assert.deepEqual(phoneState.contacts,[], 'Legacy unscoped CRM contacts must stay hidden without disabling saved calls and voicemail');
 const namedPhone=await readPhone({agent:7,conversation:2});assert.equal(namedPhone.numbers.length,1);assert.equal(namedPhone.calls.length,1);assert.equal(namedPhone.voicemails.length,1);
 run('break-phone-read');
 try{await readPhone({status:503,failure:'missing_column'});}finally{run('restore-phone-read');}
 assert.deepEqual(await readPhone(),phoneState,'Storage diagnostics neither migrate data nor prevent recovery');
 await hold('lock-launch');
 assert.deepEqual(await readPhone(),phoneState,'Saved Phone tabs must not wait for unrelated due work');
 for(const api of ['chat.php','chat-v236.php']){
   const history=await call(api,{action:'load',conversation_id:1},{signal:AbortSignal.timeout(2500)});assert.equal(history.messages[0].message,'Saved system conversation');
   await call(api,{action:'list'},{signal:AbortSignal.timeout(2500)});
   await call(api,{action:'messages_after',conversation_id:1,after_id:0},{signal:AbortSignal.timeout(2500)});
 }
 await release();
 assert.equal(run('launch-state'),dueLaunch,'Reading history must not wait for or mutate due launch work');
 const claim={action:'operator_signal_claim',agent_id:7,conversation_id:2};
 await hold('lock-owner');
 try{
   const noWork=await call('phone-workspace-v1.php',claim,{signal:AbortSignal.timeout(3000)});
   assert.equal(noWork.signal,null);
   await call('session-probe.php',{action:'probe'},{signal:AbortSignal.timeout(1500)});
 }finally{await release();}
 await call('phone-workspace-v1.php',claim,{status:403,csrf:'wrong'});
 await call('phone-workspace-v1.php',claim,{status:403,binding:sessions.other.binding});
 console.log('ok - empty Operator claim completes under owner lock with CSRF and page binding enforced');
 console.log('ok - both history controllers return while unrelated product work is locked');
 for(const api of ['chat.php','chat-v236.php'])for(const payload of [
   {action:'load',conversation_id:1},{action:'history_findings',conversation_id:1,message_ids:[1]}]){
  await hold('lock-history');
  const pending=call(api,payload,{signal:AbortSignal.timeout(10000)});
  pending.catch(()=>{});
  // Observe the actual SELECT waiting in the server, rather than assuming that
  // a sleep means the request reached its history query.
  let waiting=false;for(let n=0;n<50;n++){await new Promise(r=>setTimeout(r,20));if(run('history-waiting')==='1'){waiting=true;break;}}
  assert.ok(waiting,'The actual history SELECT must reach its held table: '+run('queries'));
  await call('session-probe.php',{action:'probe'},{signal:AbortSignal.timeout(2500)}).catch(error=>{console.error(run('queries'));throw error;});
  await release();await pending;
 }
 console.log('ok - a blocked history SELECT leaves other authenticated same-session requests responsive');
 await hold('lock-phone');
 const waitingPhone=readPhone();waitingPhone.catch(()=>{});
 let phoneWaiting=false;for(let n=0;n<50;n++){await new Promise(r=>setTimeout(r,20));if(Number(run('phone-waiting'))>0){phoneWaiting=true;break;}}
 assert.ok(phoneWaiting,'The Phone read must reach its held table: '+run('queries'));
 await call('session-probe.php',{action:'probe'},{signal:AbortSignal.timeout(1500)});
 await release();await waitingPhone;
 await readPhone({binding:sessions.other.binding,status:403});
 await readPhone({identity:'other',status:403});
 await readPhone({conversation:2,status:403});
 run('upgrade-contacts');
 const upgradedPhone=await readPhone({agent:7,conversation:2});
 assert.deepEqual(upgradedPhone.contacts_readiness,{ready:true});assert.equal(upgradedPhone.contacts.length,1);assert.equal(upgradedPhone.contacts[0].name,'Known caller');
 assert.equal(upgradedPhone.voicemails.length,1);assert.equal(upgradedPhone.calls.length,1);assert.doesNotMatch(JSON.stringify(upgradedPhone),/Foreign contact/);
 run('companion-fixture');
 const mixedCollations=run('companion-collations');
 assert.ok(JSON.parse(mixedCollations).some(c=>c.TABLE_NAME==='phone_call_shares_v1'&&c.COLLATION_NAME==='utf8mb4_general_ci'));
 assert.ok(JSON.parse(mixedCollations).some(c=>c.TABLE_NAME==='vp3_phone_information_v1'&&c.COLLATION_NAME==='utf8mb4_unicode_ci'));
 const companion=await readPhone({agent:7,conversation:2});
 assert.equal(companion.numbers.length,1);assert.equal(companion.contacts.length,1);assert.equal(companion.calls.length,2);assert.equal(companion.voicemails.length,1);
 assert.deepEqual(companion.companion_cards['c'.repeat(32)]?.items,[{message:'Fixture companion item',state:'pending'}],
   'The real Phone state must load the exact authorized companion item across mixed collations');
 assert.equal(run('companion-collations'),mixedCollations,'State reads do not convert existing tables');
 run('companion-crm-collation');
 assert.deepEqual((await readPhone({agent:7,conversation:2})).companion_cards,companion.companion_cards,
   'A legacy CRM/device collation difference also keeps the exact companion card');
 for(const mode of ['withdrawn','expired','stale','share_device_case','share_exchange_case','info_profile_case','contact_device_case']){
   run('companion-mode',mode);
   const fenced=await readPhone({agent:7,conversation:2});
   assert.equal(fenced.numbers.length,1);assert.equal(fenced.calls.length,2);assert.equal(fenced.voicemails.length,1);
   assert.doesNotMatch(JSON.stringify(fenced.companion_cards),/Fixture companion item/,'Current authority and exact tokens fence '+mode);
 }
 run('companion-mode','ready');
 assert.deepEqual((await readPhone({agent:7,conversation:2})).companion_cards,companion.companion_cards);
 assert.deepEqual((await readPhone()).companion_cards,[],'The owner\'s other Chat cannot project the original call exchange');
 await readPhone({identity:'other',agent:7,conversation:2,status:403});
 console.log('ok - mixed Phone/CRM collations load every saved tab and preserve exact exchange, scope, expiry and consent checks');
 console.log('ok - saved Phone tabs preserve live authorization and leave same-session Chat/Gmail responsive');
 const phone=await call('agent-phone-shell-v1.php',{action:'activity'});
 assert.equal(phone.updates.length,1);assert.equal(phone.updates[0].agent_id,7);assert.equal(phone.updates[0].conversation_id,2);
 assert.equal(phone.updates[0].message,'Private phone words','approved owner alert includes exact native message');
 assert.equal(phone.updates[0].sender_name,'Field phone');assert.equal(phone.updates[0].speech,'Message from Field phone: Private phone words');
 assert.equal(phone.updates[0].reply.type,'phone_owner_reply');assert.equal(phone.updates[0].reply.message_id,phone.updates[0].message_id);
 assert.deepEqual(await call('agent-phone-shell-v1.php',{action:'activity'}),phone,'Polling replays one durable receipt without duplicates');
 const named=await call('chat-v236.php?agent=7',{action:'load',conversation_id:2});assert.equal(named.messages[0].message,'Saved named conversation');assert.ok(named.messages.some(m=>m.message==='Private phone words'),'The actual history endpoint hydrates the original private phone Chat');
 await hold('lock-history');
 const activityRead=call('chat-v236.php?agent=7',{action:'activity',conversation_id:2},{signal:AbortSignal.timeout(10000)});
 activityRead.catch(()=>{});
 let activityWaiting=false;
 for(let n=0;n<70;n++){
   await new Promise(r=>setTimeout(r,20));
   if(run('history-waiting')==='1'){activityWaiting=true;break;}
 }
 assert.ok(activityWaiting,'Activity must be waiting on Chat storage: '+run('queries'));
 await call('session-probe.php',{action:'probe'},{signal:AbortSignal.timeout(2500)});
 await release();
 const activity=await activityRead;assert.equal(activity.conversation_id,2);
 console.log('ok - an activity check blocked on Chat storage releases the browser session');
 await call('agent-phone-shell-v1.php',{action:'activity'},{binding:sessions.other.binding,status:403});
 await call('agent-phone-shell-v1.php',{action:'activity'},{csrf:'expired',status:419});
 const other=await call('agent-phone-shell-v1.php',{action:'activity'},{identity:'other'});assert.deepEqual(other.updates,[]);
 await call('chat-v236.php?agent=7',{action:'load',conversation_id:2},{identity:'other',status:404});
 for(const api of ['chat.php','chat-v236.php']){
  await call(api,{action:'load',conversation_id:1},{binding:sessions.other.binding,status:403});
  await call(api,{action:'load',conversation_id:1},{csrf:'expired',status:419});
  await call(api,{action:'load',conversation_id:1},{identity:'other',status:404});
 }
 const expectedHistory=Number(run('history-pages'));
 for(const endpoint of ['chat.php','chat-v236.php']){
  const landing=await call(endpoint,{action:'load',conversation_id:1});
  assert.ok(landing.history_page.oldest_unread_message_id>0);assert.equal(Number(landing.messages[0].id),landing.history_page.oldest_unread_message_id);
  assert.equal(landing.history_page.has_newer,true);
  let newer=landing.history_page.after_message_id,forwardIds=landing.messages.map(row=>Number(row.id));
  while(newer){
   const page=await call(endpoint,{action:'load',conversation_id:1,after_message_id:newer,through_message_id:landing.history_page.latest_message_id});
   const ids=page.messages.map(row=>Number(row.id));assert.ok(ids.every(id=>id>newer));forwardIds.push(...ids);
   newer=page.history_page.has_newer?page.history_page.after_message_id:0;
  }
  assert.equal(new Set(forwardIds).size,forwardIds.length);assert.ok(forwardIds.length>=326);
  let before=Number.MAX_SAFE_INTEGER,all=[];
  do{
   const response=await call(endpoint,{action:'load',conversation_id:1,...(before?{before_message_id:before}:{})});
   assert.equal(response.history_page.limit,15);assert.ok(response.messages.length<=15);
   const ids=response.messages.map(m=>Number(m.id));assert.deepEqual(ids,[...ids].sort((a,b)=>a-b));
   if(before)assert.ok(ids.every(id=>id<before));
   all.push(...ids);before=response.history_page.has_more?response.history_page.before_message_id:0;
  }while(before);
  assert.equal(all.length,expectedHistory);assert.equal(new Set(all).size,all.length);
  const pinned=await call(endpoint,{action:'load',conversation_id:1,source_message_id:1});
  assert.ok(pinned.messages.some(row=>Number(row.id)===1),'An exact old source remains reachable outside the first page');
  assert.ok(pinned.history_page.before_message_id>1,'A pinned source cannot skip intervening history pages');
  await call(endpoint,{action:'load',conversation_id:1,before_message_id:all[0]},{identity:'other',status:404});
 }
 console.log('ok - both authorized history controllers page all saved rows without gaps, body sorting or lost source links');
 assert.doesNotMatch(logs,/Fatal error|SQLSTATE|Call to undefined function|phone_shell_unavailable/);
 console.log('CHAT_PHONE_HTTP=PASS ('+checks+' actual authenticated requests; native MySQL, production bootstrap, private history and durable phone receipts)');
}catch(error){
 console.error(logs.slice(-5000));throw error;
}finally{
 await release();
 if(server&&server.exitCode===null){process.kill(-server.pid,'SIGTERM');await new Promise(r=>server.once('exit',r));}
 try{run('cleanup');}finally{await fs.rm(root,{recursive:true,force:true});}
}
