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
if(PHP_SAPI!=='cli'||!preg_match('/\\Avp3_chat_phone_[a-f0-9]{12}\\z/D',$database))throw new RuntimeException('Use an isolated fixture.');
$dsn=preg_replace('/;?dbname=[^;]*/i','',getenv('VP3_TEST_MYSQL_DSN'));
$user=getenv('VP3_TEST_MYSQL_USER');$pass=getenv('VP3_TEST_MYSQL_PASS');
$pdo=new PDO($dsn,$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
if(($argv[1]??'')==='cleanup'){$pdo->exec('DROP DATABASE IF EXISTS '.$database);exit;}
$pdo->exec('CREATE DATABASE '.$database.' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');$pdo->exec('USE '.$database);
$pdo->exec(file_get_contents($root.'/schema.sql'));
$pdo->exec("INSERT INTO users(id,email,password_hash,display_name,role) VALUES(1,'owner@example.test','fixture-hash','Owner','admin'),(2,'other@example.test','fixture-hash','Other owner','admin')");
$config=['db'=>['dsn'=>$dsn.';dbname='.$database,'user'=>$user,'pass'=>$pass], 'site'=>['name'=>'Fixture','base_path'=>'','email'=>'fixture@example.test']];
file_put_contents($root.'/config.php','<?php return '.var_export($config,true).';');
define('VP3_SPECIALIST_USAGE_READ_ONLY',true);
require $root.'/includes/bootstrap.php';
ensure_access_schema();user_agent_system_ensure_schema_v236(db());
require_once $root.'/includes/agent-phone-shell-v1.php';
require_once $root.'/includes/agent-chat-runtime-v2160.php';
require_once $root.'/includes/phone-tracking-chat-v1.php';
vp3_phone_schema_v1(db());vp3_phone_chat_schema_v1(db());
db()->exec("INSERT INTO user_agents(id,owner_user_id,agent_key,display_name) VALUES(7,1,'studio','Studio'),(8,2,'other','Other')");
db()->exec("INSERT INTO chat_conversations(id,user_id,user_agent_id,title) VALUES(1,1,NULL,'Saved Chat'),(2,1,7,'Studio Chat'),(3,2,8,'Other private Chat')");
db()->exec("INSERT INTO chat_messages(conversation_id,user_id,role,message) VALUES(1,1,'assistant','Saved system conversation'),(2,1,'assistant','Saved named conversation'),(3,2,'assistant','Other private words')");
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
let server,logs='',checks=0;
const run=action=>execFileSync(php,['-d','display_errors=0','-d','error_reporting=22527','-d','session.save_path='+root+'/sessions',root+'/setup.php',action],{env,encoding:'utf8',maxBuffer:200000});
try{
 await fs.cp(path.join(source,'includes'),path.join(root,'includes'),{recursive:true});
 await fs.copyFile(path.join(source,'schema.sql'),path.join(root,'schema.sql'));
 await fs.mkdir(path.join(root,'api'));await fs.mkdir(path.join(root,'sessions'));
 for(const name of ['chat.php','chat-v236.php','agent-phone-shell-v1.php'])await fs.copyFile(path.join(source,'api',name),path.join(root,'api',name));
 await fs.writeFile(path.join(root,'setup.php'),setup);await fs.writeFile(path.join(root,'ready.txt'),'ready');
 const sessions=JSON.parse(run('setup'));
 const probe=net.createServer();await new Promise(r=>probe.listen(0,'127.0.0.1',r));const port=probe.address().port;await new Promise(r=>probe.close(r));
 server=spawn(php,['-d','display_errors=0','-d','session.save_path='+root+'/sessions','-S','127.0.0.1:'+port,'-t',root],{env,stdio:['ignore','ignore','pipe']});server.stderr.on('data',d=>logs+=d);
 const base='http://127.0.0.1:'+port;
 let ready=false;for(let n=0;n<80;n++){try{if((await fetch(base+'/ready.txt')).ok){ready=true;break;}}catch{}await new Promise(r=>setTimeout(r,50));}assert.ok(ready,logs);
 const call=async(api,body,{identity='owner',binding=sessions[identity].binding,status=200,csrf=sessions[identity].csrf}={})=>{
   const session=sessions[identity];
   const response=await fetch(base+'/api/'+api,{method:'POST',headers:{'Content-Type':'application/json',Cookie:session.cookie,'X-VP3-Working-Attention':binding},body:JSON.stringify({...body,csrf_token:csrf})});
   const text=await response.text();assert.equal(response.status,status,text+'\n'+logs.slice(-1500));
   assert.match(response.headers.get('cache-control'),/no-store/);
   assert.doesNotMatch(text,/SQLSTATE|Fatal error|fixture-hash|Call to undefined/);
   const data=JSON.parse(text);assert.equal(data.ok,status===200);checks++;return data;
 };
 for(const api of ['chat.php','chat-v236.php']){
   const history=await call(api,{action:'load',conversation_id:1});assert.equal(history.messages[0].message,'Saved system conversation');
 }
 const phone=await call('agent-phone-shell-v1.php',{action:'activity'});
 assert.equal(phone.updates.length,1);assert.equal(phone.updates[0].agent_id,7);assert.equal(phone.updates[0].conversation_id,2);
 assert.doesNotMatch(JSON.stringify(phone),/Private phone words/,'Global alerts remain content-free');
 assert.deepEqual(await call('agent-phone-shell-v1.php',{action:'activity'}),phone,'Polling replays one durable receipt without duplicates');
 const named=await call('chat-v236.php?agent=7',{action:'load',conversation_id:2});assert.equal(named.messages[0].message,'Saved named conversation');assert.ok(named.messages.some(m=>m.message==='Private phone words'),'The actual history endpoint hydrates the original private phone Chat');
 const activity=await call('chat-v236.php?agent=7',{action:'activity',conversation_id:2});assert.equal(activity.conversation_id,2);
 await call('agent-phone-shell-v1.php',{action:'activity'},{binding:sessions.other.binding,status:403});
 await call('agent-phone-shell-v1.php',{action:'activity'},{csrf:'expired',status:419});
 const other=await call('agent-phone-shell-v1.php',{action:'activity'},{identity:'other'});assert.deepEqual(other.updates,[]);
 await call('chat-v236.php?agent=7',{action:'load',conversation_id:2},{identity:'other',status:404});
 assert.doesNotMatch(logs,/Fatal error|SQLSTATE|Call to undefined function|phone_shell_unavailable/);
 console.log('CHAT_PHONE_HTTP=PASS ('+checks+' actual authenticated requests; native MySQL, production bootstrap, private history and durable phone receipts)');
}finally{
 if(server&&server.exitCode===null){server.kill();await new Promise(r=>server.once('exit',r));}
 try{run('cleanup');}finally{await fs.rm(root,{recursive:true,force:true});}
}
