import {openPhoneApp} from './fixtures/phone-navigation-v1.mjs';
import assert from 'node:assert/strict';
import {execFileSync,spawn} from 'node:child_process';
import {randomUUID} from 'node:crypto';
import {mkdtempSync,rmSync,symlinkSync} from 'node:fs';
import {createRequire} from 'node:module';
import {tmpdir} from 'node:os';
import path from 'node:path';
import {setTimeout as delay} from 'node:timers/promises';
import {fileURLToPath} from 'node:url';
import {localPort,preparePhoneSite} from './fixtures/phone-site-v1.mjs';

const {chromium,webkit,request}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const repo=fileURLToPath(new URL('..',import.meta.url)),temp=mkdtempSync(path.join(tmpdir(),'vp3-phone-paired-'));
const site=path.join(temp,'web'),sessions=path.join(temp,'sessions'),php=process.env.VP3_PHP_BINARY||'php';
const endpoint='/api/phone-location-v1.php',tracking='/api/phone-tracking-v1.php';
let browser,server,logs='';
try{
  const [owner]=preparePhoneSite(repo,site,sessions,php);
  JSON.parse(execFileSync(php,['-d','session.save_path='+sessions,path.join(repo,'tests/fixtures/phone-agent-paired-http-v1.php'),site,'with-draft'],{encoding:'utf8'}));
  const port=await localPort(),baseURL='http://127.0.0.1:'+port;
  server=spawn(php,['-d','session.save_path='+sessions,'-d','display_errors=0','-d','log_errors=1','-d','error_reporting=-1','-S','127.0.0.1:'+port,'-t',site],{stdio:['ignore','ignore','pipe']});
  server.stderr.on('data',b=>{logs+=b;});
  const ready=await request.newContext({baseURL});
  for(let i=0;i<60;i++){try{if((await ready.get('/health.txt')).ok())break;}catch{}await delay(100);}
  browser=process.env.VP3_REPLY_WEBKIT?await webkit.launch():await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
  const main=await browser.newContext({baseURL}),phone=await browser.newContext({baseURL,isMobile:true,hasTouch:true,viewport:{width:390,height:740}});
  await main.addCookies([{name:'PHPSESSID',value:owner.session,url:baseURL}]);
  const mainHeaders={'X-VP3-Working-Attention':owner.binding};
  async function post(api,url,data,headers={}){const r=await api.post(url,{headers,data});const j=await r.json();return {status:r.status(),...j};}
  async function mainAction(action,data={}){return post(main.request,tracking,{action,csrf_token:owner.csrf,...data},mainHeaders);}
  function ok(r){assert.equal(r.ok,true,JSON.stringify(r));return r;}
  const invite=ok(await mainAction('invite',{request_id:randomUUID()}));
  const claim=ok(await post(phone.request,endpoint,{action:'claim',invite:new URL(invite.phone_url,baseURL).hash.slice(8),name:'No-login iPhone'},{'X-VP3-Phone':'1'}));
  let d=claim.device;d=ok(await mainAction('approve',{device_id:d.id,generation:d.generation,allow_location:false,request_id:randomUUID()})).device;
  const install=()=>execFileSync(php,['-d','session.save_path='+sessions,'-r',`
    require $argv[1].'/includes/bootstrap.php';
    require_once $argv[1].'/includes/phone-tracking-chat-v1.php';
    vp3_phone_schema_v1(db());vp3_phone_chat_schema_v1(db());vp3_main_feed_install_v1(db());
  `,site]);
  install();
  symlinkSync(path.join(repo,'vendor'),path.join(site,'vendor'),'dir');
  execFileSync(php,['-d','display_errors=stderr','-r',`
    require $argv[1].'/includes/bootstrap.php';
    require_once $argv[1].'/includes/phone-push-cron-v1.php';
    if(vp3_participant_scope_v1()!==null)throw new RuntimeException('Unexpected participant scope.');
    try{
      vp3_phone_push_recover_v1(db(),['id'=>1]);
      throw new RuntimeException('An ordinary account cannot start the worker.');
    }catch(RuntimeException $e){if($e->getCode()!==403)throw $e;}
    ai_master_key(true);
    $admin=['role'=>'admin'];
    vp3_phone_push_configure_v1(db(),$admin,true,time());
    vp3_phone_push_delivery_configure_v1(db(),$admin,['enabled'=>true,'subject'=>'mailto:worker@example.test','revision'=>1],time());
  `,site]);
  const push=(api=main.request,extra={})=>post(api,'/api/main-feed-push-v1.php',
    {action:'status',owner:1,csrf:owner.csrf,...extra},{'X-VP3-Main':'1'});
  assert.equal((await push(phone.request)).status,403);
  assert.equal((await push(main.request,{csrf:'invalid'})).status,419);
  assert.equal(ok(await push()).state,'worker_unavailable');
  const tick=()=>execFileSync(php,[path.join(site,'phone-push-worker-v1.php'),'--recover'],{encoding:'utf8',timeout:20000}).trim();
  const wake=()=>execFileSync(php,[path.join(site,'phone-push-worker-v1.php'),'--events'],{encoding:'utf8',timeout:20000}).trim();
  assert.equal(wake(),'idle','empty event wakes exit without a cron check-in');
  assert.equal(ok(await push()).state,'worker_unavailable','event wakes cannot impersonate a recurring worker');
  assert.equal(tick(),'checked');
  const after=ok(await push());
  assert.equal(after.state,'ready');assert.ok(after.worker_at>0);
  assert.equal(tick(),'covered','a second invocation skips the fresh worker');
  execFileSync(php,['-r',`
    require $argv[1].'/includes/bootstrap.php';
    $code=db()->query("SELECT worker_code FROM vp3_phone_push_delivery_config_v1 WHERE id=1")->fetchColumn();
    if($code!=='temporary_run')throw new RuntimeException('A one-off recovery cannot certify a schedule.');
  `,site]);
  ok(await mainAction('agent_access',{device_id:d.id,generation:d.generation,expected_revision:0,enabled:true,
    confirmed:true,agent_id:0,notifications_enabled:true,request_id:randomUUID()}));
  const holder=data=>post(phone.request,endpoint,{device_id:d.id,...data},{'X-VP3-Phone':'1'});
  const first=randomUUID();
  ok(await holder({action:'chat_send',request_id:first,message:'Previous phone message'}));
  const sql=statement=>execFileSync(php,['-r',`require $argv[1].'/includes/bootstrap.php';db()->exec($argv[2]);`,site,statement]);
  sql('UPDATE vp3_phone_agent_enrollments_v1 SET conversation_id=0 WHERE owner_user_id=1');
  install(); // Reapply the additive upgrade without replacing the pairing.
  const page=await phone.newPage(),errors=[];page.setDefaultTimeout(12000);page.on('pageerror',e=>errors.push(e.message));
  const writes=[];
  page.on('request',r=>{
    if(r.method()==='POST'&&new URL(r.url()).pathname===endpoint&&r.postDataJSON().action==='chat_send')writes.push(r.postDataJSON().request_id);
  });
  await page.goto('/phone-location.php');
  const history=page.locator('#phone-chat-turns');
  await openPhoneApp(page,'chat');
  await history.getByText('Previous phone message',{exact:true}).waitFor();
  await page.locator('#phone-chat-input').fill('New message to Main Feed');
  await page.locator('#phone-chat-send').click();
  const sent=await page.waitForFunction(()=>document.querySelectorAll('#phone-chat-turns .phone-turn').length===2&&
    !document.querySelector('#phone-chat-turns .phone-chat-retry')&&
    document.querySelectorAll('#phone-chat-turns .phone-turn')[1]?.textContent.includes('Waiting for the owner'));
  await sent.dispose();assert.equal(writes.length,1);
  const feed=ok(await holder({action:'chat_status'}));
  assert.equal(feed.turns.length,2);assert.equal(feed.turns[1].request_id,writes[0]);
  await openPhoneApp(page,'agent');
  await page.locator('.phone-agent-item').first().waitFor();
  const status=()=>post(phone.request,endpoint+'?workspace=1',{action:'status',device_id:d.id},{'X-VP3-Phone':'1'});
  const repaired=ok(await status());
  assert.equal(repaired.state,'ready');
  assert.equal(repaired.conversation_id,8);
  assert.equal(repaired.revision,2,'opening Inbox repairs the stale route exactly once');
  assert.equal(await page.locator('.phone-agent-approval').isVisible(),false);
  const inbox=page.locator('.phone-inbox-replies');
  assert.equal(await inbox.isVisible(),false,'outgoing requests do not become incoming messages');
  ok(await post(main.request,'/api/phone-chat-reply-v1.php',{action:'reply',agent_id:0,conversation_id:8,device_id:d.id,
    request_id:writes[0],message:'Incoming answer for this phone'},{...mainHeaders,'X-CSRF-Token':owner.csrf}));
  await page.evaluate(()=>window.dispatchEvent(new Event('pageshow')));
  await inbox.getByText('Incoming answer for this phone').click();
  await history.getByText('Incoming answer for this phone').waitFor();
  await history.getByText('Previous phone message').waitFor();
  assert.equal(writes.length,1,'refresh and tap cannot duplicate the outgoing message');
  const bad=await post(phone.request,endpoint,{action:'chat_status',device_id:d.id},{'X-VP3-Phone':'1','Origin':'null'});
  assert.equal(bad.status,403,'invalid origins stay blocked');
  assert.deepEqual(errors,[]);
  await ready.dispose();
  console.log('PASS same pairing across upgrade, history, one Chat send, Inbox refresh, exact reply and origin guards');
}catch(error){console.error(logs.split('\n').filter(line=>/Fatal|Warning|\[4\d\d\]|\[5\d\d\]/.test(line)).slice(-8));throw error;}
finally{await browser?.close();server?.kill('SIGTERM');rmSync(temp,{recursive:true,force:true});}
