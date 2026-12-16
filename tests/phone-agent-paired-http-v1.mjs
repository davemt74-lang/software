import assert from 'node:assert/strict';
import {execFileSync,spawn} from 'node:child_process';
import {randomUUID} from 'node:crypto';
import {mkdtempSync,rmSync,readFileSync,mkdirSync} from 'node:fs';
import {createRequire} from 'node:module';
import {tmpdir} from 'node:os';
import path from 'node:path';
import {setTimeout as delay} from 'node:timers/promises';
import {fileURLToPath} from 'node:url';
import {localPort,preparePhoneSite} from './fixtures/phone-site-v1.mjs';

const {chromium,request}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const repo=fileURLToPath(new URL('..',import.meta.url)),temp=mkdtempSync(path.join(tmpdir(),'vp3-phone-paired-'));
const site=path.join(temp,'web'),sessions=path.join(temp,'sessions'),php=process.env.VP3_PHP_BINARY||'php';
const endpoint='/api/phone-location-v1.php',tracking='/api/phone-tracking-v1.php';
let browser,server,logs='';
try{
  const [owner,other]=preparePhoneSite(repo,site,sessions,php);
  const canvas=JSON.parse(execFileSync(php,['-d','session.save_path='+sessions,path.join(repo,'tests/fixtures/phone-agent-paired-http-v1.php'),site,'with-draft'],{encoding:'utf8'}));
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
  async function pairedAction(data){return post(phone.request,endpoint+'?workspace=1',data,{'X-VP3-Phone':'1'});}
  function ok(r){assert.equal(r.ok,true,JSON.stringify(r));return r;}
  const invite=ok(await mainAction('invite',{request_id:randomUUID()}));
  const claim=ok(await post(phone.request,endpoint,{action:'claim',invite:new URL(invite.phone_url,baseURL).hash.slice(8),name:'No-login iPhone'},{'X-VP3-Phone':'1'}));
  let d=claim.device;d=ok(await mainAction('approve',{device_id:d.id,generation:d.generation,allow_location:false,request_id:randomUUID()})).device;
  const page=await phone.newPage(),errors=[];page.setDefaultTimeout(12000);page.on('pageerror',e=>errors.push(e.message));
  // An automatic status check can replace the approval control with the actual
  // Inbox before the owner finishes sending a Canvas. Still require the exact item below.
  async function refreshApprovalIfNeeded(){
    const check=page.locator('.phone-agent-approval').getByRole('button',{name:'Check for approval'});
    if(await check.isVisible()){
      try{await check.click({timeout:3000});}
      catch(error){if(await page.locator('.phone-agent-approval').isVisible())throw error;}
    }
  }
  await page.goto('/phone-location.php');await page.locator('#phone-tab-agent').click();
  const gate=page.locator('.phone-agent-approval');
  await gate.getByText(/No login is needed/).waitFor();
  // Hold a resume check in flight. The holder must see progress immediately,
  // before the next pairing heartbeat renders either approval button.
  await page.evaluate(()=>{
    const send=window.fetch.bind(window);
    window.fetch=(url,options)=>new Promise(resolve=>{(window.heldReads??=[]).push(()=>resolve(send(url,options)));});
    window.finishChecks=()=>{window.fetch=send;for(const start of window.heldReads)start();};
    window.dispatchEvent(new Event('pageshow'));
  });
  assert.equal(await gate.getByRole('button').isDisabled(),true);
  assert.equal(await gate.getByRole('button').textContent(),'Checking…');
  await page.evaluate(()=>window.finishChecks());
  await gate.getByRole('button',{name:'Check for approval'}).click();
  await page.locator('.phone-agent-approval').getByText(/Still waiting for approval/).waitFor();
  assert.ok((await gate.innerText()).includes(d.id.slice(0,8)));
  const agentSettings=page.locator('#phone-agent-enrollment');
  assert.match(await agentSettings.textContent(),/Still waiting for approval/);
  await page.locator('#phone-tab-connection').click();
  await agentSettings.getByRole('button',{name:'Check for approval'}).click();
  await agentSettings.getByText(/Still waiting for approval/).waitFor();
  await page.locator('#phone-tab-agent').click();
  assert.equal((await pairedAction({action:'status',device_id:d.id})).state,'approval_required');
  assert.equal((await pairedAction({action:'enroll',device_id:d.id,confirmed:true,expected_revision:0,csrf_token:owner.csrf})).status,401);
  const browsed={...canvas,conversation_id:9}; // Open an existing Canvas while a different owned Chat is selected.
  const targets=ok(await post(main.request,'/api/coding-canvas-v1.php',{action:'phone_targets',csrf_token:owner.csrf,agent_id:0,...browsed}));
  assert.deepEqual(targets.phones.map(p=>p.id),[d.id]);assert.equal(targets.phones[0].agent_access.enabled,false);
  const fromNewChat=ok(await post(main.request,'/api/coding-canvas-v1.php',{action:'phone_targets',csrf_token:owner.csrf,agent_id:0,...canvas,conversation_id:0}));
  assert.deepEqual(fromNewChat.phones.map(p=>p.id),[d.id],'a saved Canvas also lists phones when opened from a new unsaved Chat');
  const foreignChat=await post(main.request,'/api/coding-canvas-v1.php',{action:'phone_targets',csrf_token:owner.csrf,agent_id:0,...canvas,conversation_id:10});
  assert.equal(foreignChat.status,403,'a foreign browsing conversation never becomes authority over another owner');
  const staleVersion=await post(main.request,'/api/coding-canvas-v1.php',{action:'phone_targets',csrf_token:owner.csrf,agent_id:0,...browsed,revision:3});
  assert.equal(staleVersion.status,409);assert.match(staleVersion.error,/Reopen the Canvas/);
  const editor=await main.newPage();editor.setDefaultTimeout(12000);editor.setDefaultNavigationTimeout(30000);
  await editor.goto('/chat.php?agent=system&conversation_id=9&canvas_id='+canvas.canvas_id+'&canvas_revision=1',{waitUntil:'domcontentloaded'});
  try{await editor.locator('#chatCodingCanvasV1 .vp3-coding-canvas-edit-app').click();}catch(error){console.error('EDITOR',JSON.stringify(await editor.evaluate(()=>({url:location.href,title:document.title,text:document.body.innerText.slice(0,1800),cfg:typeof VP3_CODING_CANVAS_V1,chat:typeof STONEFELLOW_CHAT,thread:!!document.getElementById('chatThread')}))));throw error;}
  await editor.locator('#chatCodingCanvasV1').getByRole('button',{name:'Send Canvas to Connected Phone',exact:true}).click();
  const sendDialog=editor.getByRole('dialog',{name:'Send Canvas to Connected Phone',exact:true});
  const phoneSelect=sendDialog.getByRole('combobox',{name:'Connected phone',exact:true});
  await phoneSelect.locator('option').filter({hasText:'No-login iPhone'}).waitFor({state:'attached'});
  assert.equal(await phoneSelect.inputValue(),d.id,'the real editor lists this connected phone from a different Chat');
  assert.equal(await sendDialog.getByRole('button',{name:'Send Canvas',exact:true}).isEnabled(),false);
  assert.equal(targets.delivery_revision,2,'the open working version and deliverable draft are identified separately');
  const reopen=editor.waitForResponse(r=>new URL(r.url()).pathname==='/api/coding-canvas-v1.php'&&r.request().postDataJSON()?.action==='open'&&r.request().postDataJSON()?.revision===2);
  await sendDialog.getByRole('button',{name:'Review version 2'}).click();
  await reopen;
  await sendDialog.waitFor({state:'hidden'});
  const sendButton=editor.locator('#chatCodingCanvasV1').getByRole('button',{name:'Send Canvas to Connected Phone',exact:true});
  await sendButton.click();
  await sendDialog.getByText(/Saved Canvas version 2 ·/).waitFor();
  assert.equal(await phoneSelect.inputValue(),d.id);
  if(process.env.VP3_PHONE_AGENT_SCREENSHOT_DIR){
    mkdirSync(process.env.VP3_PHONE_AGENT_SCREENSHOT_DIR,{recursive:true});
    await editor.screenshot({path:path.join(process.env.VP3_PHONE_AGENT_SCREENSHOT_DIR,'canvas-phone-dropdown-fixed.png')});
  }

  await sendDialog.getByRole('checkbox').check();
  const sentResponse=editor.waitForResponse(r=>new URL(r.url()).pathname==='/api/coding-canvas-v1.php'&&r.request().postDataJSON()?.action==='phone_send');
  await sendDialog.getByRole('button',{name:'Send Canvas',exact:true}).click();
  const response=await sentResponse;const sent=ok({status:response.status(),...await response.json()});
  await sendDialog.waitFor({state:'hidden'});

  await refreshApprovalIfNeeded();
  await page.getByRole('button',{name:'Add to Home',exact:true}).click();
  const card=page.locator('[data-item="'+sent.phone_delivery.item_ref+'"]');await card.getByText('Phone checklist',{exact:true}).waitFor();
  const s=ok(await pairedAction({action:'status',device_id:d.id}));assert.equal(s.authorization_mode,'paired_device');
  const detail=ok(await pairedAction({action:'detail',device_id:d.id,item_ref:sent.phone_delivery.item_ref,
    csrf_token:s.csrf_token,enrollment_revision:s.enrollment_revision,scope_revision:s.scope_revision}));
  assert.equal(detail.item.conversation_id,canvas.conversation_id,'delivery keeps the Canvas original conversation rather than relabeling it as the browsing Chat');
  await card.getByRole('button',{name:'Open canvas'}).click();
  const native=page.frameLocator('.phone-agent-native-frame');await native.getByRole('heading',{name:'Phone checklist'}).waitFor();
  await native.frameLocator('iframe').getByText('Reviewed second version arrived.',{exact:true}).waitFor();
  // The phone cookie is accepted only at the paired endpoint, never as a main-app login.
  const direct=await post(phone.request,'/api/coding-canvas-v1.php',{action:'open',csrf_token:s.csrf_token,agent_id:0,...canvas});assert.equal(direct.status,401);
  const phoneCookies=await phone.cookies();
  const anonymousId=phoneCookies.find(c=>c.name==='PHPSESSID')?.value;assert.ok(anonymousId);assert.notEqual(anonymousId,owner.session);
  const sessionText=readFileSync(path.join(sessions,'sess_'+anonymousId),'utf8');assert.doesNotMatch(sessionText,/(?:^|;)user_id\||auth_password_fingerprint\|/);
  assert.deepEqual(errors,[]);
  ok(await mainAction('agent_access',{device_id:d.id,generation:d.generation,expected_revision:s.revision,enabled:false}));
  const stale=await pairedAction({action:'feed',device_id:d.id,csrf_token:s.csrf_token,enrollment_revision:s.enrollment_revision,scope_revision:s.scope_revision});assert.ok([401,403,409].includes(stale.status));
  await page.evaluate(()=>window.dispatchEvent(new Event('pageshow')));await page.locator('.phone-agent-approval').waitFor();
  assert.equal(await page.locator('.phone-agent-native-frame').count(),0);assert.equal(await page.locator('#phone-tab-agent').isVisible(),true);
  assert.equal((await pairedAction({action:'status',device_id:d.id})).state,'approval_required');
  assert.equal(await page.getByRole('link',{name:'Sign in to your account'}).count(),0);
  const mainPage=await main.newPage();mainPage.setDefaultTimeout(12000);mainPage.setDefaultNavigationTimeout(30000);
  await mainPage.goto('/phone-tracking.php',{waitUntil:'domcontentloaded'});
  await mainPage.locator('#phone-selector').click();
  await mainPage.locator('[data-device-id="'+d.id+'"] .phone-device').click();
  await mainPage.locator('#phone-section-access').click();
  await mainPage.getByText('(#'+d.id.slice(0,8)+') · Not approved').waitFor();
  const access=mainPage.getByLabel('Allow Inbox access on this phone without signing in',{exact:true});
  assert.equal(await access.isChecked(),false);
  await access.check();
  const grantSaved=mainPage.waitForResponse(r=>new URL(r.url()).pathname===tracking&&r.request().method()==='POST'&&r.request().postDataJSON()?.action==='agent_access');
  await mainPage.getByRole('button',{name:'Save Inbox access',exact:true}).click();
  ok(await (await grantSaved).json());
  await mainPage.getByText('(#'+d.id.slice(0,8)+') · Approved').waitFor();
  await refreshApprovalIfNeeded();
  // New grant IDs invalidate earlier app installations. Require both parties to approve again.
  assert.equal(await page.locator('.phone-agent-item').count(),0);
  mainPage.on('dialog',dialog=>dialog.accept());
  await mainPage.locator('#phone-section-apps').click();
  await mainPage.getByRole('button',{name:'Send Canvas app',exact:true}).click();
  await mainPage.getByRole('button',{name:'Send for approval',exact:true}).click();
  await mainPage.getByText('Sent for approval.',{exact:true}).waitFor();
  await page.locator('#phone-tab-home').click();
  await page.locator('#phone-tab-agent').click();
  await page.getByRole('button',{name:'Add to Home',exact:true}).click();
  await page.locator('.phone-agent-item').first().waitFor();
  assert.equal((await pairedAction({action:'status',device_id:d.id})).authorization_mode,'paired_device');
  if(process.env.VP3_PHONE_AGENT_SCREENSHOT_DIR){
    mkdirSync(process.env.VP3_PHONE_AGENT_SCREENSHOT_DIR,{recursive:true});
    await page.screenshot({path:path.join(process.env.VP3_PHONE_AGENT_SCREENSHOT_DIR,'paired-agent-phone.png')});
    await mainPage.screenshot({path:path.join(process.env.VP3_PHONE_AGENT_SCREENSHOT_DIR,'paired-agent-main-permissions.png')});
  }
  // An interrupted view must renew the session, not enroll the phone or
  // silently acknowledge any items. Exercise the actual paired endpoints.
  await page.close();
  const check=await phone.newPage();check.setDefaultTimeout(15000);
  check.on('pageerror',e=>errors.push(e.message));
  await check.addInitScript(endpoint=>{
    const state=window.phoneChecks={media:0,expired:false,renewals:0,visits:0,probes:0,chats:0,gateway:false,writes:[]};
    if(navigator.mediaDevices)navigator.mediaDevices.getUserMedia=()=>{state.media++;return Promise.reject(new Error('Unexpected permission request'));};
    const send=window.fetch.bind(window);
    window.fetch=async(target,options)=>{
      const url=new URL(target,location.href);
      if(options?.method!=='POST'||url.pathname!==endpoint)return send(target,options);
      const {action,visit,canvas_badge}=JSON.parse(options.body);
      const interrupted=status=>new Response('{"ok":false}',{status,headers:{'Content-Type':'application/json'}});
      if(url.searchParams.has('workspace')){
        if(action==='status'&&state.expired)state.renewals++;
        if(action==='feed'&&visit){
          state.visits++;
          if(!state.expired){state.expired=true;return interrupted(419);}
          if(state.visits===2)return interrupted(503);
        }
        if(action==='feed'&&!canvas_badge&&visit===false)state.probes++;
      }else if(action==='status'&&state.gateway){
        state.gateway=false;return new Response('Temporary server error',{status:403,headers:{'Content-Type':'text/html'}});
      }else if(action==='chat_status'&&++state.chats===1)return interrupted(503);
      if(['enroll','acknowledge','read','chat_send','camera_prepare','camera_start','information_reply','start','push_test'].includes(action))state.writes.push(action);
      return send(target,options);
    };
  },endpoint);
  const record=()=>check.evaluate(()=>window.phoneChecks);
  await check.goto('/phone-location.php');
  await check.locator('#phone-tab-agent').click();
  await check.locator('.phone-agent-item').first().waitFor();
  const {expired,renewals,visits}=await record();
  assert.ok(expired&&renewals>0&&visits>=3,'Recovered the session and retried the interrupted feed');
  const row=name=>check.locator('#phone-health [data-feature="'+name+'"] .phone-health-state');
  const expectState=(name,value)=>row(name).filter({hasText:value}).waitFor({state:'attached'});
  await check.locator('#phone-tab-chat').click();
  await expectState('chat',/Loaded|Empty/);
  assert.ok((await record()).chats>=2,'Recovered an interrupted Chat read');
  await check.locator('[aria-label="User menu"]').click();
  await check.locator('[data-phone-open="health"]').click();
  await check.locator('#phone-health-note').filter({hasText:'Check complete'}).waitFor();
  assert.deepEqual(await check.locator('#phone-health-rows li').evaluateAll(rows=>rows.map(row=>row.dataset.feature)),
    ['pairing','chat','inbox','requests','camera','notifications']);
  await expectState('pairing','Connected');await expectState('inbox',/Loaded|Partial/);
  assert.ok((await record()).probes>0);
  assert.ok(await check.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth+1));
  if(process.env.VP3_PHONE_AGENT_SCREENSHOT_DIR)await check.locator('#phone-health').screenshot({path:path.join(process.env.VP3_PHONE_AGENT_SCREENSHOT_DIR,'health.png')});
  await check.evaluate(()=>{window.phoneChecks.gateway=true;});await check.locator('#phone-health-check').click();
  await expectState('pairing','Reconnecting');
  await expectState('pairing','Connected');
  await phone.setOffline(true);await expectState('pairing','Offline');
  await phone.setOffline(false);await expectState('pairing','Connected');
  assert.equal((await record()).media,0);
  assert.deepEqual((await record()).writes,[]);assert.deepEqual(errors,[]);
  await check.close();
  await ready.dispose();
  assert.doesNotMatch(logs,/PHP (?:Fatal error|Warning|Parse error)/);
  console.log('Phone paired HTTP: cross-chat/new-chat phone discovery and delivery, preserved Canvas origin, stale/foreign context denial, native viewer without login and revocation passed.');
}catch(e){console.error(logs.slice(-5500));throw e;}finally{await browser?.close();server?.kill('SIGTERM');rmSync(temp,{recursive:true,force:true});}
