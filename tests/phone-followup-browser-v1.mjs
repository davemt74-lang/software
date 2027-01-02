import {openPhoneApp} from './fixtures/phone-navigation-v1.mjs';
import assert from 'node:assert/strict';
import {execFileSync,spawn} from 'node:child_process';
import {randomUUID} from 'node:crypto';
import {mkdtempSync,rmSync} from 'node:fs';
import {createRequire} from 'node:module';
import {tmpdir} from 'node:os';
import path from 'node:path';
import {setTimeout as delay} from 'node:timers/promises';
import {fileURLToPath} from 'node:url';
import {localPort,preparePhoneSite} from './fixtures/phone-site-v1.mjs';

const {chromium,request}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const repo=fileURLToPath(new URL('..',import.meta.url)),temp=mkdtempSync(path.join(tmpdir(),'vp3-phone-followup-'));
const site=path.join(temp,'web'),sessions=path.join(temp,'sessions'),php=process.env.VP3_PHP_BINARY||'php';
const endpoint='/api/phone-location-v1.php',tracking='/api/phone-tracking-v1.php';
let browser,server,logs='';
try{
  const [owner]=preparePhoneSite(repo,site,sessions,php);
  const port=await localPort(),baseURL='http://127.0.0.1:'+port;
  server=spawn(php,['-d','session.save_path='+sessions,'-d','display_errors=0','-d','log_errors=1','-d','error_reporting=-1','-S','127.0.0.1:'+port,'-t',site],{stdio:['ignore','ignore','pipe']});
  server.stderr.on('data',b=>{logs+=b;});
  const ready=await request.newContext({baseURL});
  for(let i=0;i<60;i++){try{if((await ready.get('/health.txt')).ok())break;}catch{}await delay(100);}
  browser=await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
  const main=await browser.newContext({baseURL}),phone=await browser.newContext({baseURL,isMobile:true,hasTouch:true,viewport:{width:390,height:740}});
  await main.addCookies([{name:'PHPSESSID',value:owner.session,url:baseURL}]);
  const mainHeaders={'X-VP3-Working-Attention':owner.binding};
  async function post(api,url,data,headers={}){const r=await api.post(url,{headers,data});const j=await r.json();return {status:r.status(),...j};}
  async function mainAction(action,data={}){return post(main.request,tracking,{action,csrf_token:owner.csrf,...data},mainHeaders);}
  function ok(r){assert.equal(r.ok,true,JSON.stringify(r));return r;}
  const invite=ok(await mainAction('invite',{request_id:randomUUID()}));
  const claim=ok(await post(phone.request,endpoint,{action:'claim',invite:new URL(invite.phone_url,baseURL).hash.slice(8),name:'Dave'},{'X-VP3-Phone':'1'}));
  let d=claim.device;d=ok(await mainAction('approve',{device_id:d.id,generation:d.generation,allow_location:false,request_id:randomUUID()})).device;
  const sql=(work,...args)=>execFileSync(php,['-r',`
    define('STONEFELLOW_ROOT',$argv[1]);
    require $argv[2].'/tests/phone-push-delivery-fixture-v1.php';
    $GLOBALS['ppd_db']=$pdo=ppd_connect('sqlite:'.dirname($argv[1]).'/data.sqlite');
    $id=$argv[3];$now=time();
    ${work}`,site,repo,d.id,...args],{encoding:'utf8'}).trim();
  sql(`
    $key=random_bytes(32);file_put_contents(STONEFELLOW_ROOT.'/private/ai-key.php','<?php return '.var_export(base64_encode($key),true).';');
    vp3_phone_push_configure_v1($pdo,['role'=>'admin'],true,$now,$key);
    vp3_phone_push_delivery_configure_v1($pdo,['role'=>'admin'],['enabled'=>true,'subject'=>'mailto:fixture@example.com','revision'=>1],$now,$key);
    vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_notification_preferences_v1 SET approval_ref=NULL WHERE device_id=?',[$id]);
    ppd_subscribe($pdo,['device'=>['id'=>$id]],$now,$key);
    vp3_phone_push_delivery_heartbeat_v1($pdo,$now,['runtime'=>PHP_VERSION,'transport_ready'=>true,'code'=>'ready']);
  `);
  const ownerPage=await main.newPage(),holder=await phone.newPage(),errors=[];
  for(const p of [ownerPage,holder]){
    p.setDefaultTimeout(14000);p.on('pageerror',e=>errors.push(e.message));
  }
  const context={conversation_id:8,agent_context:{user_agent_id:0}};
  const chat=async data=>ok(await post(main.request,'/api/chat.php',{...context,...data,csrf_token:owner.csrf},mainHeaders));
  const profile=randomUUID().replaceAll('-',''),exchange=randomUUID().replaceAll('-','');
  sql("vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_communication_profiles_v1(owner_user_id,device_id,profile_id,revision,owner_requests,holder_requests,updated_epoch) VALUES(1,?,?,1,1,1,?)',[$id,$argv[4],$now]);",profile);
  const create=ref=>mainAction('information_create',{device_id:d.id,generation:d.generation,profile_id:profile,
    profile_revision:1,exchange_id:ref,kind:'photo_request',message:'Photo of the garden',request_id:randomUUID()});
  const dispatch=()=>JSON.parse(sql("$sender=static function($s,$v,$p){echo $p;return ppd_accepted();};vp3_phone_push_delivery_run_v1($pdo,1,'vp3_phone_push_source_current_v1',$sender,$now,null,static fn()=>$now);"));
  const inspect=()=>JSON.parse(sql('echo json_encode($pdo->query("SELECT state,client_observed_epoch,opened_epoch FROM vp3_phone_push_outbox_v1 ORDER BY created_epoch LIMIT 1")->fetch());'));
  const waitFor=async predicate=>{for(let i=0;i<80;i++){if(await predicate())return;await delay(150);}throw Error('Timed out waiting for '+predicate);};
  const ask=message=>chat({action:'send',message,input_mode:'text',idempotency_key:randomUUID()});
  const getTurn=turn=>ownerPage.locator('#chatThread [data-chat-message-id="'+turn.assistant_message_id+'"]');
  const enter=()=>ownerPage.goto('/chat.php?agent=system&conversation_id=8');
  await holder.addInitScript(()=>{
    window.captures=0;
    if(navigator.mediaDevices)navigator.mediaDevices.getUserMedia=async()=>{window.captures++;throw Error('unexpected capture');};
  });
  // Simulate the OS push and display surface. Chromium provides WebCrypto,
  // IndexedDB and the real service worker that handles recovery on the next visit.
  const os=await phone.newPage();await os.goto('/health.txt');
  const source=await (await phone.request.get('/phone-service-worker-v1.js')).text();
  await phone.setOffline(true);
  ok(await create(exchange));
  const payload=dispatch();
  const result=await os.evaluate(async({source,payload})=>{
    const scope=location.origin+'/phone-location.php',visible=[];
    async function push(){
      const listeners={};
      const worker={indexedDB,crypto,location:new URL('/phone-service-worker-v1.js',location.origin),
        registration:{scope,showNotification:async(title,options)=>visible.push(options.tag)},
        addEventListener:(name,fn)=>listeners[name]=fn};
      new Function('self',source)(worker);
      let work;
      listeners.push({data:{text:()=>JSON.stringify({...payload,display:{title:'Agent',body:'Please share a garden photo.'}})},waitUntil:p=>work=p});
      await work;
    }
    await push();await push();
    const rows=await new Promise((resolve,reject)=>{
      const db=indexedDB.open('vp3-phone-receipts-v1:/phone-location.php',1);
      db.onsuccess=()=>{
        const q=db.result.transaction('pending').objectStore('pending').getAll();
        q.onsuccess=()=>{db.result.close();resolve(q.result);};q.onerror=reject;
      };db.onerror=reject;
    });
    return {visible,rows};
  },{source,payload});
  assert.deepEqual(result.visible,['vp3-phone-'+payload.event_ref]);
  assert.equal(result.rows.length,1);
  assert.deepEqual(Object.keys(result.rows[0]).sort(),['event_ref','kind','observed_epoch','preview_result','receipt_proof']);
  assert.ok(!JSON.stringify(result.rows).includes(payload.receipt_token));
  assert.equal(Number(inspect().client_observed_epoch),0);
  await os.close();await phone.setOffline(false);
  const turn=await ask('Did Dave get my photo request?');
  assert.match(turn.answer,/Display is unconfirmed/);
  await holder.goto('/phone-location.php');
  await holder.locator('#phone-label').filter({hasText:'Dave'}).waitFor({state:'attached'});
  await waitFor(()=>Number(inspect().client_observed_epoch)>0);
  assert.equal(Number(inspect().opened_epoch),0);
  const recovery=holder.locator('#phone-catchup');
  await recovery.getByText('1 open request',{exact:true}).waitFor();
  await recovery.getByText('Check Inbox approval',{exact:true}).waitFor();
  await holder.locator('#phone-tab-connection').click();
  assert.equal(await recovery.isVisible(),false,'catch-up keeps the connection overview in place');
  assert.ok(await holder.locator('#phone-label').evaluate(el=>el.getBoundingClientRect().top<innerHeight*.35));
  await openPhoneApp(holder,'chat');
  assert.equal(await recovery.isVisible(),false,'Chat keeps the conversation clear');
  await holder.getByRole('button',{name:'VP3 Home'}).click();
  await recovery.getByText('1 open request',{exact:true}).waitFor();
  await openPhoneApp(holder,'agent');
  await phone.setOffline(true);await holder.waitForFunction(()=>!navigator.onLine);
  sql("require_once $argv[2].'/includes/paired-phone-agent-v1.php';"+
    "vp3_phone_sql_v1($pdo,'INSERT OR IGNORE INTO vp3_paired_phone_threads_v1(device_id,owner_user_id,agent_id,conversation_id) VALUES(?,1,0,8)',[$id]);"+
    "$u=vp3_paired_phone_marker_v1($pdo,1,8,'user');$r=vp3_paired_phone_marker_v1($pdo,1,8,'assistant');"+
    "vp3_phone_sql_v1($pdo,'INSERT INTO vp3_paired_phone_turns_v1(device_id,request_id,owner_user_id,agent_id,conversation_id,user_message_id,assistant_message_id,message,reply,state,attempted_at,announced_prompt,announced_reply) VALUES(?,?,1,0,8,?,?,?,?,?,?,1,1)',[$id,$argv[4],$u,$r,'When?','Private missed reply','replied',$now]);",randomUUID());
  await phone.setOffline(false);
  await recovery.getByText('1 new reply',{exact:true}).waitFor();
  assert.doesNotMatch(await recovery.innerText(),/Private missed reply/);
  assert.ok(await holder.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth+1));
  await recovery.getByText('1 open request',{exact:true}).waitFor();
  assert.equal(await holder.evaluate(()=>window.captures),0);
  await recovery.getByText('1 new reply',{exact:true}).click();
  await holder.locator('#phone-chat-turns').getByText('Private missed reply').waitFor();
  await openPhoneApp(holder,'agent');
  await phone.setOffline(true);await holder.waitForFunction(()=>!navigator.onLine);
  await phone.setOffline(false);
  await recovery.getByText('1 open request',{exact:true}).waitFor();
  assert.equal(await recovery.getByText('1 new reply',{exact:true}).count(),0);
  await holder.goto('/phone-location.php?push_event='+payload.event_ref);
  const card=holder.locator('[data-exchange-id="'+exchange+'"]');
  await card.getByText('Accept request',{exact:true}).click();
  await waitFor(()=>Number(inspect().opened_epoch)>0);
  await card.getByLabel('Choose attachment').setInputFiles({name:'garden.png',mimeType:'image/png',
    buffer:Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jN5sAAAAASUVORK5CYII=','base64')});
  await card.getByRole('checkbox').check();
  await card.getByText('Share selected file',{exact:true}).click();
  await card.getByText('Download file',{exact:true}).waitFor();
  assert.equal(await holder.evaluate(()=>window.captures),0);
  assert.equal(sql('echo $pdo->query("SELECT COUNT(*) FROM vp3_phone_push_outbox_v1")->fetchColumn();'),'1');
  assert.equal(sql('echo $pdo->query("SELECT version FROM vp3_phone_information_v1")->fetchColumn();'),'3');
  const next=randomUUID().replaceAll('-','');
  ok(await create(next));dispatch();
  const pending=await ask('Check request #'+next.slice(0,8));
  assert.deepEqual(pending.actions.map(a=>a.label),['View request','Send reminder','Cancel request']);
  sql("$pdo->exec(file_get_contents($argv[2].'/tests/fixtures/phone-camera-chat-shell.sql'));");
  await enter();
  await getTurn(turn).getByText(/Photo submitted/).first().waitFor();
  const inline=getTurn(pending);
  ownerPage.once('dialog',dialog=>dialog.accept());
  await inline.getByRole('link',{name:'Send reminder',exact:true}).click();
  await inline.locator('.phone-check-result').filter({hasText:'Reminder requested'}).waitFor();
  await ownerPage.reload();
  assert.equal(await inline.getByRole('link',{name:'Send reminder',exact:true}).count(),0);
  ownerPage.once('dialog',dialog=>dialog.accept());
  await inline.getByRole('link',{name:'Cancel request',exact:true}).click();
  await inline.locator('.phone-check-result').filter({hasText:'Canceled'}).waitFor();
  await ownerPage.setViewportSize({width:390,height:844});
  await getTurn(turn).getByRole('link',{name:'View request',exact:true}).click();
  const timeline=ownerPage.locator('[data-exchange-id="'+exchange+'"] .phone-request-progress');
  await timeline.waitFor();
  assert.deepEqual((await timeline.locator('li').allTextContents()).map(s=>s.split(' · ')[0]).sort(),
    ['Accepted','Alert opened','Completed','Displayed','Responded','Sent']);
  assert.ok(await ownerPage.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth+1));
  assert.deepEqual(errors,[]);
  console.log('PASS offline receipt, restart, reconnect, request tap, explicit photo, timeline, verified Chat actions');
} catch(error){
  console.error(logs.split('\n').filter(s=>/Fatal error|Uncaught|Warning/.test(s)).slice(-5));throw error;
} finally{
  await browser?.close();server?.kill();rmSync(temp,{recursive:true,force:true});
}
