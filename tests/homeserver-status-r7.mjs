import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import {createRequire} from 'node:module';
import vm from 'node:vm';
const read=path=>readFile(new URL('../'+path,import.meta.url),'utf8');
const source=await read('homeserver-status-r7.js');
const host={};
vm.runInNewContext(source,host);
const model=host.VP3HomeServerStatusR7, now=Date.parse('2026-12-28T13:00:00Z');
const fresh={paired:true,connected:true,last_seen_at:'2026-12-28 13:00:00',readiness:{ready:true},
  agent_brain_ready:true,diagnostics:{round_trip_verified:false,last_roundtrip_at:'2026-12-28 12:59:00'}};
assert.equal(model.read(fresh,now+19999).state,'Connected');
for(const offset of [-1,20000,90000])assert.equal(model.read(fresh,now+offset).state,'Uncertain');
assert.equal(model.read({...fresh,last_seen_at:null},now).state,'Uncertain');
assert.equal(model.read(fresh,now).verified,'Unverified');
assert.equal(model.read({...fresh,diagnostics:{round_trip_verified:true,last_roundtrip_at:'2026-12-29 13:00:00'}},now).verified,'Unverified');
assert.equal(model.read(fresh,now-1).contact,'Unverified');
assert.equal(model.read({...fresh,state:'revoked'},now).saved,false);
assert.equal(model.read(null,now,true).saved,null);
assert.equal(model.read({paired:false,readiness:{ready:false}},now).saved,null);
assert.equal(model.read({installed_version:'2.4',latest_release:{version:'2.5.0'},update_available:false},now).update,'Unverified');
assert.equal(model.read({...fresh,readiness:{ready:false}},now).capabilities,'Database blocked');
const partial=model.read({...fresh,readiness:{ready:false,features:{connection:true,https:true,private_inference:false,commerce:false}}},now);
assert.equal(partial.capabilities,'Agent Chat ready');
assert.equal(partial.blocker,'Database check failed for Private inference, Commerce connector');
assert.equal(model.read({...fresh,scheduling_connector:{blocker:'revocation_unconfirmed'}},now).blocker,'Connector revocation needs verification');
assert.equal(model.read({...fresh,reconciliation:{needs_reconciliation:true}},now).capabilities,'Sync pending');
console.log('PASS contact boundary, missing and future time, revocation, unknown status, sync and database blockers');

const origin='https://status-r7.test';
const sidebar=await read('includes/main-sidebar.php'), settings=await read('settings-homeserver.php');
assert.ok(sidebar.indexOf('homeserver-status-r7.js')<sidebar.indexOf('homeserver-vp3.js'));
const markup=html=>html.replace(/data-health-owner="[^"]*"/,'data-health-owner="7"').replace(/<\?=\s*e\(url\((['"])(.*?)\1\)\)\s*\?>/g,(_,q,url)=>url)
  .replace(/<\?= \$mainSidebarIsChat[^]*?\?>/g,'1').replace(/<\?[^]*?\?>/g,'')
  .replace(/<script[^]*?<\/script>/gi,'');
const head=sidebar.slice(sidebar.indexOf('<button class="vp3-homeserver-status"'),sidebar.indexOf('<button class="chat-icon-button mobile-only" id="closeChatSidebar"'));
const modal=sidebar.slice(sidebar.indexOf('<div class="vp3-homeserver-modal"'),sidebar.indexOf('<script src="<?= e(url(\'/homeserver-status-r7'));
const pageHTML='<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><body>'+markup(head+modal+settings.slice(settings.indexOf('<section class="hs-settings"'),settings.indexOf('</main>')))+
  '<section id="panel"><header class="initiative-debug-header"><h2>DDD</h2><div class="initiative-debug-actions">'+
  ['refresh','copy','download','close'].map(key=>'<button data-initiative-debug-'+key+'>'+key+'</button>').join('')+
  '</div></header><div class="initiative-debug-content"></div></section></body>';
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const browser=await chromium.launch({headless:true,executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
try{
  const page=await browser.newPage(),errors=[],operations=[];
  page.on('pageerror',e=>errors.push(String(e)));
  page.setDefaultTimeout(7000);
  let mode='stale',progress=41;
  const requests=[];
  const assets=['chat-ddd-live-v1.js','chat-ddd-icons-v1.js','chat-ddd-live-v1.css'];
  await page.route('**/*',async route=>{
    const req=route.request(),url=new URL(req.url()),name=url.pathname.slice(1);
    if(url.origin!==origin)return route.abort();
    if(!name)return route.fulfill({contentType:'text/html',body:pageHTML});
    if(assets.includes(name))return route.fulfill({contentType:name.endsWith('.css')?'text/css':'text/javascript',body:await read(name)});
    if(!name.startsWith('api/'))return route.abort();
    const action=new URLSearchParams(req.postData()).get('action')||'read';
    operations.push([name,action]);
    requests.push({name,method:req.method(),owner:req.headers()['x-vp3-health-owner'],query:url.search});
    if(mode==='denied')return route.fulfill({status:503,json:{ok:false,error:'Status unavailable'}});
    if(mode==='expired')return route.fulfill({status:403,json:{ok:false}});
    const stamp=ms=>new Date(Date.now()-ms).toISOString();
    const seen=stamp(mode==='stale'?50000:mode==='expire'?19000:500);
    const shared={connected:true,gnm:'3.0.0 / v4.0 · Expressions installing '+progress+'%',readiness:{ready:mode!=='schema'},
      diagnostics:{round_trip_verified:true,last_roundtrip_at:"2026-01-14T02:03:04Z"}};
    if(name==='api/ddd-connections-v1.php'){
      return route.fulfill({json:{ok:true,owner:mode==='other'?8:7,hardware:{state:'Unavailable'},checked:stamp(0),
        home:{...shared,settings:'/settings-homeserver.php',state:'Connected',saved:true,brain:true,installed:'2.4.0',seen,update:'Update available',
              protection:{state:'Protected',title:'HIDDEN-R7-MARKER',zero_loss_certified:true}}}});
    }
    return route.fulfill({json:{ok:true,round_trip:action==='test_connection'?{verified:mode!=='unconfirmed',latency_ms:38}:undefined,owner:mode==='other'?8:7,checked:stamp(mode==='old-read'?50000:0),status:{...shared,
      protection:{state:'Protected',private:'HIDDEN-R7-MARKER',zero_loss_certified:true},connection_state:'connected',transport:'vp3_https',
      paired:true,installed_version:'2.4.0',latest_release:{version:'2.5.0'},update_available:true,agent_brain_ready:true,
      last_seen_at:seen,capabilities:['agent.chat']}}});
  });
  await page.goto(origin);
  await page.addStyleTag({content:await read('homeserver-vp3.css')});
  await page.evaluate(()=>{
    window.STONEFELLOW_CHAT={userId:7};
    window.STONEFELLOW_CHAT_CONTINUITY_V87={isReady:()=>window.chatReady,isInitialRestorePending:()=>!window.chatReady};
    const send=window.fetch;
    window.contactPriorities=[];
    window.fetch=(url,opts)=>{
      if(/homeserver-(?:health-r7|status)\.php/.test(url)){
        window.contactPriorities.push(opts.priority);
        if(opts.priority!=='high'&&window.deferContact){
          return Promise.reject(Object.assign(new DOMException('Deferred','AbortError'),{[window.deferContact]:true}));
        }
      }
      return send(url,opts);
    };
  });
  for(const file of ['homeserver-status-r7.js','homeserver-vp3.js','homeserver-settings-v1210.js','homeserver-model-inventory-v1.js']){
    await page.addScriptTag({content:await read(file)});
  }
  await page.evaluate(async()=>{
    const ddd=await import('/chat-ddd-live-v1.js');
    window.canvas=ddd.mount(document.querySelector('#panel'),{
      live:()=>true,specialists:[['research','Research']],csrf:'test',conversationId:2,agentId:3,connections:{owner:7,url:'/api/ddd-connections-v1.php'}
    });
  });
  await page.waitForFunction(()=>document.getElementById('hsAvailability').textContent==='Uncertain');
  assert.deepEqual(operations,[['api/homeserver-connection-v1200.php','read']]);
  await page.evaluate(()=>{window.chatReady=true;window.dispatchEvent(new Event('vp3:chat-context-ready'));});
  async function check(state,detail){
    await page.waitForFunction(([state,detail])=>{
      const text=id=>document.getElementById(id).textContent;
      return text('hsSaved')==='Saved'&&text('vp3HomeServerSaved')==='Saved'&&
        text('hsAvailability')===state&&text('vp3HomeServerAvailability')===state&&
        text('hsReadiness')===detail&&text('vp3HomeServerReadiness')===detail&&
        text('hsVersion')===text('vp3HomeServerInstalled')&&text('hsUpdate')===text('vp3HomeServerUpdate')&&
        text('hsRoundTripStatus')===text('vp3HomeServerVerified')&&text('hsRoundTripStatus')!=='Unverified'&&
        canvas.connectionReport().includes('HomeServer · '+state+' · Saved')&&canvas.connectionReport().includes(detail);
    },[state,detail]);
    assert.ok(await page.locator('#vp3HomeServerConnectPanel').isHidden());
    assert.ok(await page.locator('#hsTokenPanel').isHidden());
    if(state==='Uncertain')assert.match(await page.locator('[data-inventory-status]').textContent(),/Waiting for recent/);
  }
  async function refresh(next){
    mode=next;
    await page.evaluate(()=>{
      document.dispatchEvent(new Event('visibilitychange'));
      document.querySelector('[data-initiative-debug-refresh]').click();
    });
  }
  await check('Uncertain','Unverified');
  await refresh('live');
  await check('Connected','Agent Chat ready');
  // Complete a sidebar-only refresh after DDD. That handoff stops the
  // DDD expiry timer and used to discard its saved identity on the next 503.
  await page.evaluate(()=>{
    window.sidebarRefreshed=false;
    document.getElementById('vp3HomeServerStatus').addEventListener('vp3:home-contact-r7',()=>{
      window.sidebarRefreshed=true;
    },{once:true});
    document.dispatchEvent(new Event('visibilitychange'));
  });
  await page.waitForFunction(()=>window.sidebarRefreshed);
  for(let outage=0;outage<2;outage++){
    const unavailable=page.waitForResponse(r=>r.url().endsWith('/api/ddd-connections-v1.php')&&r.status()===503);
    await refresh('denied');
    await (await unavailable).finished();
    await page.waitForFunction(()=>canvas.connectionReport().includes('Status check failed'));
    await check('Uncertain','Unverified');
  }
  for(const invalid of ['other','expired']){
    await refresh(invalid);
    await page.waitForFunction(()=>document.getElementById('hsSaved').textContent==='Unknown'&&
      document.getElementById('vp3HomeServerSaved').textContent==='Unknown'&&
      canvas.connectionReport().includes('HomeServer · Unavailable · Unknown'));
    assert.doesNotMatch(await page.evaluate(()=>canvas.connectionReport()),/2\.4\.0|Saved/);
    await refresh('live');
    await check('Connected','Agent Chat ready');
  }
  await refresh('schema');
  await check('Connected','Database blocked');
  await refresh('expire');
  await check('Connected','Agent Chat ready');
  await check('Uncertain','Unverified');
  await refresh('live');
  await check('Connected','Agent Chat ready');
  assert.ok(operations.every(([,action])=>['read','status'].includes(action)));
  assert.equal(requests.filter(req=>req.name==='api/homeserver-connection-v1200.php').length,1,
    'contact refreshes must not repeat the full Settings request');
  await page.locator('#hsTestConnection').click();
  await page.waitForFunction(()=>document.getElementById('hsAlert').textContent.includes('Cloud → HomeServer → Cloud verified'));
  assert.deepEqual(operations.filter(([,action])=>!['read','status'].includes(action)),[['api/homeserver-connection-v1200.php','test_connection']]);
  mode='unconfirmed';
  await page.locator('#hsTestConnection').click();
  await page.waitForFunction(()=>document.getElementById('hsAlert').textContent.includes('did not confirm'));
  assert.equal(await page.locator('#hsAlert').getAttribute('class'),'hs-alert warning');
  mode='live';
  const locked=await page.locator('#hsProtectionR7').innerText();
  assert.match(locked,/Unknown/);assert.match(locked,/Local owner only/);
  await page.evaluate(()=>canvas.update({signals:new Map([['research',{state:'idle',label:'Idle',intensity:0}]]),summary:[],clock:{now:Date.now()}}));
  await page.locator('[data-do="home"]').first().click({force:true});
  await page.locator('.ddd-connection-body').getByText('Data Protection & Recovery').waitFor();
  const details=await page.locator('.ddd-connection-body').innerText();
  assert.match(details,/GNM packages/);
  assert.match(details,/Expressions installing 41%/);
  assert.match(details,/Connected phone diagnostics/);
  assert.match(details,/Camera delivery/);
  assert.match(details,/Microphone delivery/);
  for (const panel of ['.ddd-connection-body','.vp3-health-r7']) {
    const launch=page.locator(panel+' a[href$="/phone-check-r7.html"]');
    assert.equal(await launch.getAttribute('href'),'http://127.0.0.1:4377/assets/phone-check-r7.html');
    assert.equal(await launch.getAttribute('rel'),'noopener noreferrer');
  }
  // While this dialog is open DDD should consume the sidebar freshness
  // signal rather than start another poll or replace the focused link.
  const reads=requests.filter(r=>r.name==='api/ddd-connections-v1.php').length;
  const guide=page.locator('.ddd-connection-body a[href$="/phone-check-r7.html"]');
  await guide.focus();
  progress=62;
  for(const [key,expected] of [['stale','Uncertain'],['live','Connected']]){
    mode=key;
    await page.evaluate(()=>document.dispatchEvent(new Event('visibilitychange')));
    await page.locator('[data-home-contact]').getByText(expected,{exact:true}).waitFor();
    const contact=await page.locator('[data-home-contact]').innerText();
    assert.doesNotMatch(contact,/Expressions installing 41%/);
    if(key==='stale')assert.doesNotMatch(contact,/installing/);
    else assert.match(contact,/Expressions installing 62%/);
    assert.ok(await guide.evaluate(link=>link===document.activeElement));
  }
  assert.equal(requests.filter(r=>r.name==='api/ddd-connections-v1.php').length,reads);
  assert.ok(!requests.some(req=>req.name.includes('phone-test')||req.name.includes('phone-location')));
  assert.match(details,/Protection status/);assert.match(details,/Unknown/);
  assert.doesNotMatch(details,/HIDDEN-R7-MARKER|Protected/);
  assert.doesNotMatch(await page.evaluate(()=>canvas.connectionReport()),/HIDDEN-R7-MARKER|GNM packages|Expressions installing/);
  await page.locator('.ddd-connection-body').evaluate(body=>new Promise(resolve=>{
    const dialog=body.closest('dialog');
    dialog.addEventListener('close',()=>resolve(),{once:true});
    dialog.close();
  }));
  await page.locator('[data-do="hardware"]').first().click({force:true});
  await page.locator('.ddd-connection-body').getByText(/Connection records are unavailable/).waitFor();
  assert.doesNotMatch(await page.locator('.ddd-connection-body').innerText(), /Data Protection & Recovery|Connected phone diagnostics/);
  assert.equal(await page.locator('.ddd-connection-body a[href$="/phone-check-r7.html"]').count(),0);
  await page.evaluate(()=>canvas.destroy());
  for(const flag of ['vp3QueueDeferred','vp3PassiveDeferred']){
    await page.evaluate(flag=>{
      window.deferContact=flag;
      document.dispatchEvent(new Event('visibilitychange'));
    },flag);
    assert.equal(await page.evaluate(()=>window.contactPriorities.at(-1)),'low');
    assert.equal(await page.locator('#vp3HomeServerAvailability').textContent(),'Connected');
  }
  await page.locator('#vp3HomeServerStatus').click();
  const panel=page.locator('#vp3HomeServerModal');
  const contact=panel.locator('#vp3HealthRefresh');
  await panel.getByText('Recent HomeServer contact. This check covers the connection only.').waitFor();
  assert.equal(await page.evaluate(()=>window.contactPriorities.at(-1)),'high');
  assert.match(await panel.locator('#vp3HealthResponse').innerText(),/^\d+ ms$/);
  assert.match(await panel.innerText(),/Local owner only/);
  assert.match(await panel.innerText(),/Setup & Diagnostics → System Health/);
  assert.doesNotMatch(await panel.innerText(),/HIDDEN-R7-MARKER|Protected/);
  assert.equal(await panel.locator('[data-home-detail]:visible').count(),0);
  for(const width of [320,390,1024]){
    await page.setViewportSize({width,height:700});
    assert.equal(await panel.locator('.vp3-homeserver-dialog').evaluate(d=>d.scrollWidth<=d.clientWidth),true);
  }
  for(const key of ['other','old-read','live']){
    mode=key;
    await contact.click();
    await page.waitForFunction(()=>!document.querySelector('#vp3HealthRefresh').disabled);
    assert.equal(await panel.locator('#vp3HomeServerAvailability').innerText(),key==='live'?'Connected':'Unavailable');
  }
  const passive=requests.filter(r=>['api/homeserver-health-r7.php','api/homeserver-status.php'].includes(r.name));
  assert.ok(passive.length>=6);
  assert.ok(passive.every(r=>r.name==='api/homeserver-health-r7.php'&&r.method==='GET'&&r.query===''&&r.owner==='7'));
  await panel.locator('#vp3HomeServerRefresh').click();
  await panel.locator('#vp3HomeServerPolicy').waitFor();
  assert.equal(await page.evaluate(()=>window.contactPriorities.at(-1)),'high');
  assert.equal(requests.filter(r=>r.name==='api/homeserver-status.php'&&r.query==='?refresh=1&policy=1').length,1);
  await page.evaluate(()=>window.dispatchEvent(new Event('pagehide')));
  assert.equal(await panel.locator('#vp3HealthChecked').innerText(),'Unknown');
  assert.equal(await panel.locator('[data-home-detail]:visible').count(),0);
  console.log('PASS contact-only reads, explicit policy details, expired and wrong owner rejection, private fields, lifecycle and layouts');
  assert.deepEqual(errors,[]);
  console.log('PASS real Settings, Chat and DDD views, late Chat, stale status, wake, owner isolation, database fault, expiry and explicit test evidence');
}finally{await browser.close();}
