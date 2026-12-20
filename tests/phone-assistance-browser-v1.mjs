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
const repo=fileURLToPath(new URL('..',import.meta.url)),temp=mkdtempSync(path.join(tmpdir(),'vp3-phone-assist-'));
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
    ppd_subscribe($pdo,['device'=>['id'=>$id]],$now,$key);
    vp3_phone_push_delivery_heartbeat_v1($pdo,$now-720,['runtime'=>PHP_VERSION,'transport_ready'=>true,'code'=>'ready']);
  `);
  const ownerPage=await main.newPage(),holder=await phone.newPage(),errors=[];
  for(const p of [ownerPage,holder]){
    p.setDefaultTimeout(14000);p.on('pageerror',e=>errors.push(e.message));
  }
  const context={conversation_id:8,agent_context:{user_agent_id:0}};
  const chat=async data=>ok(await post(main.request,'/api/chat.php',{...context,...data,csrf_token:owner.csrf},mainHeaders));
  const activity=()=>chat({action:'activity',phone_updates:true});
  const notices=(await activity()).phone_updates;
  assert.deepEqual(notices,[],'heartbeat gaps stay in diagnostics');
  assert.deepEqual((await activity()).phone_updates,[]);
  const message="Why am I not getting notifications on Dave's phone?";
  const turn=await chat({action:'send',message,input_mode:'text',idempotency_key:randomUUID()});
  assert.match(turn.answer,/Dave.+12 minutes ago/);
  assert.deepEqual(turn.actions.map(a=>a.label),['Check worker','Send test notification','Incident history','Open settings']);
  sql("$pdo->exec(file_get_contents($argv[2].'/tests/fixtures/phone-camera-chat-shell.sql'));");
  const enter=()=>ownerPage.goto('/chat.php?agent=system&conversation_id=8');
  await enter();
  const reply=ownerPage.locator('#chatThread [data-chat-message-id="'+turn.assistant_message_id+'"]');
  const link=name=>reply.getByRole('link',{name,exact:true});
  const result=reply.locator('.phone-check-result');
  const wait=text=>result.filter({hasText:text}).waitFor();
  const count=()=>Number(sql('echo $pdo->query("SELECT COUNT(*) FROM vp3_phone_push_outbox_v1 WHERE source_type=\'test\'")->fetchColumn();'));
  await link('Incident history').click();
  await wait(/missed its check-in/);
  await link('Send test notification').click();await wait('Test paused');
  assert.equal(count(),0,'no tests sent during worker outage');
  sql("vp3_phone_push_delivery_heartbeat_v1($pdo,$now,['runtime'=>PHP_VERSION,'transport_ready'=>true,'code'=>'ready']);");
  await holder.addInitScript(()=>{
    window.captures=0;
    if(navigator.mediaDevices)navigator.mediaDevices.getUserMedia=async()=>{window.captures++;throw Error('capture unexpected');};
  });
  await holder.goto('/phone-location.php');
  await holder.locator('#phone-label').filter({hasText:'Dave'}).waitFor({state:'attached'});
  await link('Check worker').click();
  await wait('Waiting for a fresh check');
  const challenge=()=>sql('echo $pdo->query("SELECT challenge FROM vp3_phone_assistance_v1")->fetchColumn();');
  const original=challenge();
  await ownerPage.reload();
  await wait('Phone responded at');
  assert.ok(original&&challenge()===original,'reload resumes the original phone challenge');
  await wait('Worker checked in');
  assert.equal(await holder.evaluate(()=>window.captures),0);
  assert.equal(count(),0);
  assert.ok(await holder.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth+1));
  await link('Incident history').click();await wait('Recovery verified');
  let lost=true;
  await ownerPage.route('**/api/phone-tracking-v1.php',async route=>{
    const req=route.request();
    if(lost&&req.method()==='POST'&&req.postDataJSON().action==='push_test_owner'){
      lost=false;await route.fetch();await route.abort();return;
    }
    return route.continue();
  });
  await link('Send test notification').click();await wait('Test unconfirmed');
  assert.equal(count(),1);
  await ownerPage.reload();await wait('Test queued');
  assert.equal(count(),1,'retries reuse the committed test');
  sql('vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_push_outbox_v1 SET state=\'accepted\',provider_accepted_epoch=? WHERE source_type=\'test\'",[$now]);');
  await wait('Push service accepted this test');
  await ownerPage.reload();await wait('Push service accepted this test');
  assert.equal(count(),1,'repeated reloads only read the existing event');
  assert.doesNotMatch(await result.innerText(),/Verified/);
  sql('vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_push_outbox_v1 SET client_observed_epoch=? WHERE source_type=\'test\'",[$now]);');
  await wait('The browser accepted this test. Display on the phone is unconfirmed.');
  assert.doesNotMatch(await result.innerText(),/Verified|reported this test displayed/);
  await wait('Tap this test on the phone to verify opening.');
  sql('vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_push_outbox_v1 SET opened_epoch=? WHERE source_type=\'test\'",[$now]);');
  await wait('Test opened in VP3 Phone.');
  assert.equal(count(),1);
  await ownerPage.setViewportSize({width:390,height:844});
  await link('Open settings').click();
  await ownerPage.waitForURL('**/phone-tracking.php?device_id='+d.id+'#phone-push-owner');
  const panel=ownerPage.locator('#phone-push-owner');
  await panel.getByText('Connection incident history',{exact:true}).click();
  await panel.getByText(/Recovery verified/).first().waitFor();
  assert.ok(await ownerPage.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth+1));
  assert.deepEqual(errors,[]);
  console.log('PASS Private Chat and paired mobile browser, exact worker and test recovery, one send, history and settings');
} catch(error){
  console.error(logs.split('\n').filter(s=>/Fatal error|Uncaught|Warning/.test(s)).slice(-5));throw error;
} finally{
  await browser?.close();server?.kill();rmSync(temp,{recursive:true,force:true});
}
