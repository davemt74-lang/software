import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import net from 'node:net';
import {spawn} from 'node:child_process';

// Both shopping journeys need the actual phone entry point and its shared scripts.
export function copyCompanionApp(tmp) {
  const assets = new Set(['phone-location.php','phone-app.webmanifest','phone-offline-shopping.html','page-navigation-v1.js']);
  for (const file of fs.readdirSync('.')) {
    if (/^(phone-|voice-lease-|task-controls-voice-|agent-email-call-settings-).*\.(js|css)$/.test(file)) assets.add(file);
  }
  for (const file of assets) fs.copyFileSync(file,path.join(tmp,file));
}

export async function taskControlsServer({phone=false,followthrough=false}={}) {
  if(followthrough)phone=true;
  const tmp=fs.mkdtempSync(path.join(os.tmpdir(),'vp3-task-controls-'));
  fs.mkdirSync(path.join(tmp,'includes'));fs.mkdirSync(path.join(tmp,'api'));
  if(phone)fs.cpSync('includes',path.join(tmp,'includes'),{recursive:true});
  const dependencies=['shopping-trip-recap-v1.php','task-shopping-training-v1.php','task-list-replacements-v1.php','task-list-followthrough-v4.php','task-routines-v3.php','task-list-phone-shares-v3.php','phone-transactions-v1.php','task-daily-controls-v2.php','task-reminder-followthrough-v2.php','agent-task-controls-v1.php','agent-task-controls-state-v1.php','agent-task-lists-v1.php','agent-tool-receipts-v1.php','agent-tool-json-v1.php','agent-conversation-intent-v1.php','agent-reminders-v1.php','calendar-reminder-dates-v1.php','agent-memory-scope-v410.php','agent-brain-v122.php','agent-memory-lifecycle-v123.php','agent-task-lifecycle-v123.php','agent-chat-boundary-v380.php','main-feed-v1.php','schema-metadata.php'];
  for(const file of dependencies)fs.copyFileSync('includes/'+file,path.join(tmp,'includes',file));
  for(const file of ['knowledge-retrieval-v162.php','participant-updates-v1.php'])fs.writeFileSync(path.join(tmp,'includes',file),'<?php');
  fs.copyFileSync('api/agent-task-controls-v1.php',path.join(tmp,'api/agent-task-controls-v1.php'));
  if(phone)fs.copyFileSync('api/phone-location-v1.php',path.join(tmp,'api/phone-location-v1.php'));
  let bootstrap=fs.readFileSync('tests/agent-task-controls-v1.php','utf8').split("$u=['id'=>1")[0];
  bootstrap=bootstrap.replaceAll("dirname(__DIR__).'/includes/","__DIR__.'/" );
  bootstrap=bootstrap.replace("new ListTestPDO('sqlite::memory:')","new ListTestPDO('sqlite:'.__DIR__.'/../state.sqlite')");
  bootstrap=bootstrap.replace("$pdo->exec(\"CREATE TABLE users", "if(!table_exists('users'))$pdo->exec(\"CREATE TABLE users");
  bootstrap=bootstrap.replace("$pdo->exec(\"CREATE TABLE notifications", "if(!table_exists('notifications'))$pdo->exec(\"CREATE TABLE notifications");
  bootstrap=bootstrap.replace("return !isset($GLOBALS['denied'][$p]);","return !isset($_SERVER['HTTP_X_FIXTURE_DENIED'])&&!isset($GLOBALS['denied'][$p]);");
  bootstrap+=`
function current_user(){return isset($_SERVER['HTTP_X_FIXTURE_ANONYMOUS'])?null:['id'=>(int)($_SERVER['HTTP_X_FIXTURE_USER']??1),'is_active'=>1];}
function csrf_token(){return 'fixture';}
function e($value){return htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8');}
function user_agent_get_v236($pdo,$uid,$aid){return (($uid===1&&in_array($aid,[7,8],true))||($uid===2&&$aid===9))?['id'=>$aid,'owner_user_id'=>$uid,'is_active'=>1]:null;}
function user_agent_principal_v236($u,$a){return $a?['kind'=>'user_agent','owner_user_id'=>(int)$u['id'],'agent_id'=>(int)$a['id']]:['kind'=>'system','agent_id'=>0];}
function vp3_participant_scope_v1(){return isset($_SERVER['HTTP_X_FIXTURE_PARTICIPANT'])?['participant_id'=>1]:null;}
`;
  if(phone){
    fs.copyFileSync('tests/fixtures/task-routines-state-v3.php',path.join(tmp,'includes/task-routines-fixture-v3.php'));
    bootstrap+="require_once __DIR__.'/phone-tracking-v1.php';require_once __DIR__.'/task-routines-fixture-v3.php';taskRoutinesFixtureV3($pdo);";
  }
  if(followthrough)bootstrap+="vp3_task_ft_schema_v4($pdo);";
  fs.writeFileSync(path.join(tmp,'includes/bootstrap.php'),bootstrap);
  const server=net.createServer();await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));const port=server.address().port;await new Promise(resolve=>server.close(resolve));
  const child=spawn(process.env.VP3_PHP_BINARY||'php',['-S',`127.0.0.1:${port}`,'-t',tmp],{stdio:['ignore','ignore','pipe']});let logs='';child.stderr.on('data',chunk=>logs+=chunk);
  const base=`http://127.0.0.1:${port}`;
  for(let i=0;i<80;i++){try{await fetch(base);break;}catch{await new Promise(resolve=>setTimeout(resolve,50));}}
  return {tmp,base,async stop(){const exited=child.exitCode!==null?Promise.resolve():new Promise(resolve=>child.once('exit',resolve));child.kill();await exited;fs.rmSync(tmp,{recursive:true,force:true});if(logs.includes('Fatal error'))throw Error(logs);}};
}
