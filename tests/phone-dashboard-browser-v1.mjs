import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
import {spawn,execFileSync} from 'node:child_process';
import {mkdtempSync,mkdirSync,rmSync} from 'node:fs';
import {tmpdir} from 'node:os';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {randomUUID} from 'node:crypto';
import {localPort,preparePhoneSite} from './fixtures/phone-site-v1.mjs';

const {chromium,webkit}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const php=process.env.VP3_PHP_BINARY||process.env.PHP_BINARY||'php',repo=fileURLToPath(new URL('..',import.meta.url));
const temp=mkdtempSync(path.join(tmpdir(),'vp3-dashboard-')),site=path.join(temp,'web'),sessions=path.join(temp,'sessions');
let server,browser;const errors=[];
try{
  const [owner]=preparePhoneSite(repo,site,sessions,php),port=await localPort(),baseURL='http://127.0.0.1:'+port;
  const env={...process.env,VP3_PHONE_ROUTE_OSRM_URL:'',VP3_PHONE_DRIVE_OVERPASS_URL:''};
  server=spawn(php,['-d','session.save_path='+sessions,'-d','display_errors=0','-S','127.0.0.1:'+port,'-t',site],{stdio:['ignore','ignore','pipe'],env});
  server.stderr.on('data',data=>{if(/Fatal error|Uncaught|Parse error/.test(String(data)))errors.push(String(data));});
  for(let i=0;i<50;i++){try{if((await fetch(baseURL+'/health.txt')).ok)break;}catch{}await new Promise(r=>setTimeout(r,100));}
  browser=process.env.VP3_PHONE_WEBKIT?await webkit.launch():await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
  const desktop=await browser.newContext({baseURL,viewport:{width:1280,height:900}});
  const handset=await browser.newContext({baseURL,viewport:{width:390,height:844},isMobile:true,hasTouch:true});
  const second=await browser.newContext({baseURL});
  await desktop.addCookies([{name:'PHPSESSID',value:owner.session,url:baseURL}]);
  async function ownerAPI(action,values={}){
    const headers={'X-VP3-Working-Attention':owner.binding};
    const response=action==='state'?await desktop.request.get('/api/phone-tracking-v1.php',{headers}):await desktop.request.post('/api/phone-tracking-v1.php',{headers,data:{action,csrf_token:owner.csrf,request_id:randomUUID(),...values}});
    const data=await response.json();assert.equal(data.ok,true,JSON.stringify(data));return data;
  }
  async function phoneAPI(context,action,values={}){const response=await context.request.post('/api/phone-location-v1.php',{headers:{'X-VP3-Phone':'1'},data:{action,...values}});const data=await response.json();assert.equal(data.ok,true,JSON.stringify(data));return data;}
  async function pair(context,name){const invite=await ownerAPI('invite');const {device}=await phoneAPI(context,'claim',{invite:invite.invite,name});const approved=await ownerAPI('approve',{device_id:device.id,generation:device.generation,role:'guest',allow_location:true});byId[device.id]=approved.device;return device.id;}
  const byId={},page=await desktop.newPage(),one=await handset.newPage(),two=await second.newPage();
  const screen=process.env.VP3_PHONE_SCREENSHOTS;
  if(screen)mkdirSync(screen,{recursive:true});
  const snapshot=async(p,n)=>{if(screen)await p.screenshot({path:path.join(screen,n+'.png')});};
  for(const p of [page,one,two]){p.on('pageerror',e=>errors.push(e.message));p.setDefaultTimeout(12000);}
  page.on('dialog',dialog=>dialog.accept());
  const tab=k=>page.locator('#phone-section-'+k),selector=page.locator('#phone-selector');
  await page.goto('/phone-tracking.php');
  await page.getByText(/No phones connected/).waitFor();
  const a=await pair(handset,'First phone'),b=await pair(second,'Second phone');
  const dashboard=async()=>{
    const res=await desktop.request.get('/api/phone-tracking-v1.php?action=dashboard',{headers:{'X-VP3-Working-Attention':owner.binding}});
    const data=await res.json();assert.ok(data.ok,JSON.stringify(data));return data;
  };
  assert.deepEqual(Object.keys((await dashboard()).phones).sort(),[a,b].sort());
  await page.reload();await selector.waitFor();
  const choose=async id=>{await selector.click();await page.locator('[data-focus="'+id+'"]').click();};
  await choose(a);await page.locator('#phone-view-overview').getByText('Connection',{exact:true}).waitFor();
  await page.locator('#phone-view-overview').scrollIntoViewIfNeeded();await snapshot(page,'overview');
  const keys=['overview','location','trips','calls','transcripts','notifications','apps','usage','access','activity'];
  assert.equal(await page.locator('.pd-tabs [role=tab]').count(),10);
  for(const [width,height] of [[1280,880],[768,1024],[390,844],[844,390],[320,640]]){
    await page.setViewportSize({width,height});await page.emulateMedia({reducedMotion:'reduce'});
    for(const k of keys){
      await tab(k).click();const panel=page.locator('#phone-view-'+k);
      assert.equal(await panel.isVisible(),true,k);
      assert.equal(await page.locator('.pd-view:visible').count(),1);
      assert.equal(await tab(k).getAttribute('aria-selected'),'true');
      assert.equal(await panel.getAttribute('aria-labelledby'),'phone-section-'+k);
      const layout=await page.evaluate(()=>{
        const main=document.querySelector('.phone-tracking-main'),head=document.querySelector('.pd-head'),map=document.querySelector('#phone-map'),tabs=document.querySelector('.pd-tabs');
        return {overflow:main.scrollWidth-main.clientWidth,sticky:getComputedStyle(head).position,hero:!!(map.compareDocumentPosition(head)&Node.DOCUMENT_POSITION_FOLLOWING),
          row:new Set([...tabs.children].map(el=>el.offsetTop)).size,buttons:[...document.querySelectorAll('.pd-view:not([hidden]) button')].filter(b=>b.offsetWidth&&!b.textContent.trim()&&!b.getAttribute('aria-label')&&!b.getAttribute('aria-labelledby')&&!b.title).map(b=>b.outerHTML.slice(0,180))};
      });
      if(layout.overflow>2)await snapshot(page,'overflow-'+k+width);
      assert.ok(layout.overflow<=2,k+' '+width+' '+JSON.stringify(layout));assert.equal(layout.sticky,'sticky');assert.ok(layout.hero);assert.equal(layout.row,1);assert.deepEqual(layout.buttons,[],k);
      if(width===390)await snapshot(page,k+'-mobile');
    }
    const clearance=await page.evaluate(()=>{
      const main=document.querySelector('.phone-tracking-main').getBoundingClientRect();
      const chat=document.querySelector('.vp3-orb-bar').getBoundingClientRect();
      const launch=document.querySelector('.vp3-orb-ball').getBoundingClientRect();
      return chat.top>=main.bottom&&launch.top>=main.bottom&&chat.right<=launch.left&&launch.right<=innerWidth;
    });
    assert.ok(clearance,'composer and Agent button clear the form at '+width);
    console.log('PASS All ten owner tabs, keyboard labels, single row, hero and width '+width);
  }
  await tab('activity').press('ArrowRight');assert.equal(await tab('overview').getAttribute('aria-selected'),'true');
  await tab('overview').press('End');await page.getByRole('button',{name:'Shared photos',exact:true}).click();
  await page.getByText(/No photos submitted/).waitFor();
  await tab('usage').click();await page.getByLabel('Daily tokens',{exact:true}).fill('3200');
  await page.getByLabel('Monthly tokens',{exact:true}).fill('60000');await page.getByLabel('Per job',{exact:true}).fill('1500');
  await page.getByLabel('AI policy',{exact:true}).selectOption('capped');
  await page.getByRole('button',{name:'Review limits'}).click();
  await page.locator('.pd-message').filter({hasText:'Saved.'}).waitFor();
  assert.equal((await dashboard()).phones[a].policy.daily,3200);
  await choose(b);assert.equal(await page.getByLabel('Daily tokens',{exact:true}).inputValue(),'');
  await page.reload();await page.locator('#phone-detail[data-device-id="'+b+'"]').waitFor();
  await tab('usage').waitFor();assert.equal(await tab('usage').getAttribute('aria-selected'),'true');
  await selector.click();await page.getByLabel('Filter phones').fill('first');assert.equal(await page.locator('.phone-device:visible').count(),1);
  assert.equal(await page.locator('#phone-detail').isVisible(),false);
  await page.locator('[data-focus="'+a+'"]').click();await tab('overview').click();
  await page.getByRole('tab',{name:'History',exact:true}).click();await page.locator('#phone-panel-history').waitFor();
  await page.getByRole('tab',{name:'Saved places',exact:true}).click();await page.locator('#phone-panel-places').waitFor();
  await page.getByRole('tab',{name:'Connected phones',exact:true}).click();
  await page.goto('/phone-tracking.php?layout=classic');await page.locator('#phone-devices button').first().waitFor();
  assert.equal(await selector.count(),0);await page.getByText('Use dashboard').click();await selector.waitFor();
  console.log('PASS All phones, filtering, approval isolation, budgets, restore, history, places, shared photos and Classic view');
  const sent=[];
  one.on('request',req=>{if(req.method()==='POST')sent.push(req.postData()||'');});
  await one.goto('/phone-location.php');await two.goto('/phone-location.php');
  for(const p of [one,two])await p.locator('#phone-home').waitFor();
  const open=async()=>{await one.locator('[data-app=settings]').first().click();await one.getByRole('button',{name:'Choose or edit wallpaper'}).click();};
  await open();
  const pixels=await one.evaluate(()=>{const cv=document.createElement('canvas');cv.width=300;cv.height=400;const ctx=cv.getContext('2d');ctx.fillStyle='#956ecd';ctx.fillRect(0,0,300,400);ctx.fillStyle='orange';ctx.fillRect(20,80,240,300);return cv.toDataURL();});
  await one.locator('[data-wallpaper-source=files]').setInputFiles({name:'no-upload-private-test.png',mimeType:'image/png',buffer:Buffer.from(pixels.split(',')[1],'base64')});
  await one.locator('.phone-photo-stage').waitFor();
  for(const label of ['Crop / zoom','Horizontal','Vertical','Brightness','Dimming','Blur','Contrast'])await one.getByLabel(label,{exact:true}).press('ArrowRight');
  await one.getByRole('button',{name:'Use wallpaper'}).click();await one.locator('#phone-home.custom-photo').waitFor();
  await one.waitForFunction(()=>document.querySelector('.phone-local-wall').width>200);
  await snapshot(one,'wallpaper');await one.reload();await one.locator('#phone-home.custom-photo').waitFor();
  assert.equal(await two.locator('#phone-home.custom-photo').count(),0);
  assert.equal(sent.some(x=>/no-upload-private-test|data:image|file_base64|image_generate|wallpaper/.test(x)),false);
  const live=await dashboard();assert.equal(live.phones[a].storage,null);assert.equal(live.phones[a].battery,null);
  assert.equal(live.phones[a].balance.used,0);assert.equal(live.phones[b].balance.used,0);
  await open();await one.getByRole('button',{name:'Remove photo'}).click();await one.locator('#phone-home:not(.custom-photo)').waitFor();
  assert.deepEqual(errors,[]);
  console.log('PASS Wallpaper, crop and effects, independent pairing storage, reload, reset, no uploads or AI');

  // Interrupt the real dashboard transport and recheck the server state after each failure.
  const delay=ms=>new Promise(resolve=>setTimeout(resolve,ms)), get=async id=>(await dashboard()).phones[id];
  const execute=async(action,values={})=>{
    const response=await desktop.request.post('/api/phone-tracking-v1.php',{headers:{'X-VP3-Working-Attention':owner.binding},data:{action,csrf_token:owner.csrf,request_id:randomUUID(),...values}});
    return [response.status(),await response.json()];
  }
  const dev=async(context,device_id,values={})=>{
    const response=await context.request.post('/api/phone-location-v1.php',{headers:{'X-VP3-Phone':'1'},data:{action:'dashboard_home',device_id,...values}});
    return [response.status(),await response.json()];
  };
  const body=async(id,values)=>({device_id:id,generation:byId[id].generation,revision:(await get(id)).revision,confirmed:true,assigned:false,...values});
  const go=async(id,section)=>{
    await page.goto('/phone-tracking.php?device_id='+id+'&section='+section);
    await page.locator('#phone-detail[data-device-id="'+id+'"]').waitFor();
    await page.locator('#phone-section-'+section+'[aria-selected=true]').waitFor();
  };
  await page.setViewportSize({width:390,height:844});
  await page.emulateMedia({reducedMotion:'reduce'});
  await go(a,'usage');await page.getByLabel('Daily tokens',{exact:true}).fill('4217');
  await page.getByLabel('Daily tokens',{exact:true}).focus();
  await phoneAPI(handset,'dashboard_home',{device_id:a,operation:'report',storage:11353,battery:71});
  const first=await get(a);assert.equal(first.storage,11353);assert.equal(first.battery,71);
  assert.equal((await get(b)).battery,null);assert.equal((await get(b)).storage,null);
  assert.ok((await dev(second,a))[0]>=400);assert.equal((await dev(handset,a,{operation:'report',filename:'private.jpg',storage:2345}))[0],422);
  await phoneAPI(handset,'dashboard_home',{device_id:a,operation:'report',storage:null,battery:null});
  assert.equal((await get(a)).storage,null);assert.equal((await get(a)).battery,null);
  console.log('PASS device scope, only summary values accepted, opt-in status and withdrawal');
  await page.waitForResponse(r=>new URL(r.url()).searchParams.get('action')==='dashboard',{timeout:26000});await delay(240);
  assert.equal(await page.getByLabel('Daily tokens',{exact:true}).inputValue(),'4217');
  assert.equal(await page.getByLabel('Daily tokens',{exact:true}).evaluate(n=>n===document.activeElement),true);
  console.log('PASS draft and keyboard focus survive live updates');
  await tab('access').click();await tab('usage').click();assert.equal(await page.getByLabel('Daily tokens',{exact:true}).inputValue(),'4217');
  await choose(b);assert.equal(await page.getByLabel('Daily tokens',{exact:true}).inputValue(),'');
  await page.setViewportSize({width:1280,height:900});
  await page.evaluate(()=>document.documentElement.style.zoom=2);
  for(const [i,key] of keys.entries()){
    await tab(key).click();
    const r=await tab(key).evaluate(n=>[n.matches(':focus'),n.getAttribute('aria-selected'),document.getElementById(n.getAttribute('aria-controls'))?.hidden,
      document.documentElement.scrollWidth<=innerWidth+2,getComputedStyle(n.closest('.pd-head')).position]);
    assert.deepEqual(r,[true,'true',false,true,'sticky'],key+' '+JSON.stringify(r));
    await tab(key).press('ArrowRight');
    assert.equal(await tab(keys[(i+1)%keys.length]).evaluate(n=>n.matches(':focus')),true);
  }
  console.log('PASS 200% zoom, keyboard navigation, focus and sticky row on every panel');
  let held,release;const arrived=new Promise(resolve=>held=resolve),ready=new Promise(resolve=>release=resolve);
  const hold=async route=>{const res=await route.fetch();held();await ready;await route.fulfill({response:res});};
  await page.route(/phone-tracking-v1\.php\?action=dashboard\b/,hold,{times:1});
  await go(a,'usage');await arrived;await choose(b);release();await page.getByLabel('Daily tokens',{exact:true}).waitFor();
  assert.ok((await selector.innerText()).includes('Second phone'));
  assert.equal(await page.getByLabel('Daily tokens',{exact:true}).inputValue(),'');
  console.log('PASS switched phone during delayed refresh, no stale data');
  let missing=true;
  await page.route(/phone-tracking-v1\.php\?action=dashboard\b/,async route=>{if(missing)await route.abort();else await route.continue();});
  await go(b,'access');await page.locator('.pd-message button').waitFor();missing=false;
  await page.locator('.pd-message button').click();
  await page.getByLabel('Management role').waitFor();
  console.log('PASS dashboard load interrupted, retry returned to Access');
  let receipts=0;
  await page.route('**/api/phone-tracking-v1.php*',async route=>{
    const req=route.request();if(req.method()!=='POST'||req.postDataJSON().action!=='dashboard_access')return route.fallback();
    receipts++;await route.fetch();await route.abort();
  });
  await page.getByLabel('Management role').selectOption('employee');
  await page.getByRole('button',{name:'Review access',exact:true}).evaluate(n=>{n.click();n.click();});
  await page.getByText(/Receipt unavailable/).first().waitFor();
  assert.equal(receipts,1);assert.equal((await get(b)).policy.role,'employee');assert.equal((await get(b)).events.filter(e=>e.event_kind==='access').length,1);
  await go(b,'activity');await page.getByText(/access · employee/i).waitFor();
  console.log('PASS double click with lost response produces one dated owner event and recovery via Activity');
  let guestExpires;
  for(const role of ['owner','family','employee','custom','guest']){
    // Allow the negative checks, replay and readback to run before expiry
    // even when the local PHP server is serializing dashboard requests.
    if(role==='guest')guestExpires=Math.floor(Date.now()/1000)+18;
    const args=await body(a,{role,request_id:randomUUID(),expires:role==='guest'?guestExpires:null});
    assert.equal((await execute('dashboard_access',{...args,confirmed:false}))[0],422);
    if(role==='guest')assert.equal((await execute('dashboard_access',{...args,expires:null}))[0],422);
    const resp=await execute('dashboard_access',args);assert.equal(resp[0],200,JSON.stringify(resp));
    assert.equal((await execute('dashboard_access',args))[0],409);
    const c=await get(a);assert.equal(c.policy.role,role);assert.equal(c.policy.assigned,['family','guest','employee'].includes(role));
    assert.equal(c.events.filter(e=>e.event_kind==='access'&&e.target===role).length,1);
    if(c.policy.assigned)assert.equal(c.policy.mode,'off');
  }
  console.log('PASS all five roles, confirmation, revision conflicts, time-bound guest and one receipt per operation');
  const before=await get(b);await page.goto('/phone-tracking.php?layout=classic');await page.locator('#phone-devices button').first().waitFor();
  const after=await get(b);assert.deepEqual(before,after);
  await delay(Math.max(0,guestExpires*1000+900-Date.now()));assert.equal((await get(a)),undefined);assert.ok((await dev(handset,a))[0]>=400);assert.equal((await dev(second,b))[0],200);
  await page.goto('/phone-tracking.php?device_id='+a+'&section=access');
  await page.locator('[data-focus="'+b+'"]').waitFor();
  assert.equal(await page.locator('#phone-detail').isVisible(),false);
  await page.locator('[data-focus="'+b+'"]').click();
  await page.locator('#phone-detail[data-device-id="'+b+'"]').waitFor();
  assert.equal(await page.locator('[data-focus="'+a+'"]').count(),0);assert.ok((await selector.innerText()).includes('Second phone'));
  console.log('PASS Classic preserves settings, expiry closes holder access, stale deep link cannot restore that phone');
  // Original Main Feed and named Inbox can have the same display name.
  execFileSync(php,['-r',`
    require $argv[1].'/includes/phone-agent-workspace-schema-v1.php';
    require $argv[1].'/includes/main-feed-v1.php';
    $db=new PDO('sqlite:'.dirname($argv[1]).'/data.sqlite');
    vp3_phone_agent_workspace_install_v1($db);
    vp3_main_feed_install_v1($db);
    $db->exec("CREATE TABLE user_agents(id INTEGER PRIMARY KEY,owner_user_id INTEGER,display_name TEXT,
       is_active INTEGER,is_default INTEGER,agent_role TEXT);
       INSERT INTO user_agents VALUES (7,1,'Longfellow',1,1,'personal');
       INSERT INTO chat_conversations(id,user_id,user_agent_id,title) VALUES(98,1,7,'Personal Chat');
       INSERT INTO agent_main_feeds_v1 VALUES(1,8)");
  `,site]);
  const phone=async()=> (await ownerAPI('state')).devices.find(d=>d.id===b);
  const d=await phone();
  await ownerAPI('agent_access',{device_id:b,generation:d.generation,expected_revision:d.agent_access.revision,
    confirmed:true,enabled:true,agent_id:7,notifications_enabled:true});
  await page.goto('/phone-tracking.php?section=access');
  const choice=page.getByRole('combobox',{name:'Agent for this phone'});
  await choice.waitFor();
  assert.equal(await choice.inputValue(),'7');
  await page.getByRole('button',{name:'Use Main Feed',exact:true}).click();
  assert.equal(await choice.inputValue(),'0');
  assert.equal(await choice.locator('option:checked').textContent(),'Main Feed · Longfellow · Original Chat');
  assert.equal((await phone()).agent_access.agent_id,7,'Reviewing the change must not write a grant');
  const saved=page.waitForResponse(r=>r.url().endsWith('/api/phone-tracking-v1.php')&&r.request().method()==='POST'
    &&r.request().postDataJSON().action==='agent_access');
  await page.getByRole('button',{name:'Save Inbox access',exact:true}).click();
  assert.equal((await saved).status(),200);
  const access=(await phone()).agent_access;
  assert.equal(access.agent_id,0);assert.equal(access.enabled,true);assert.equal(access.notifications_enabled,true);
  console.log('PASS Original Inbox selected by the owner and persisted only on Save, with the existing phone still paired');
  assert.deepEqual(errors,[]);
}finally{
  await browser?.close();server?.kill();rmSync(temp,{recursive:true,force:true});
}
