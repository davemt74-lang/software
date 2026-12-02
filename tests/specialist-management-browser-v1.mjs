import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import {createRequire} from 'node:module';

const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE || 'playwright');
const browser=await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH || undefined});
const origin='https://vp3-sm1.test';
const screenshots=process.env.VP3_SM1_SCREENSHOT_DIR || '/tmp/vp3-sm1-browser';
fs.mkdirSync(screenshots,{recursive:true});
const source=file=>fs.readFileSync(new URL('../'+file,import.meta.url),'utf8');
const scripts=['chat-settings-v237.js','chat-specialist-management-v1.js','chat-specialist-rail-v1.js','chat-mobile-specialists-v1.js'];
const styles=['chat-settings-v237.css','chat-specialist-management-v1.css','chat-specialist-rail-v1.css'];
const errors=[],posts=[],rosterReads=[];
let heldRosterRead=null;
function holdRosterRead(){
  const hold={record:null};
  hold.entered=new Promise(resolve=>{hold.enter=resolve;});
  hold.released=new Promise(resolve=>{hold.release=resolve;});
  hold.finished=new Promise(resolve=>{hold.finish=resolve;});
  return hold;
}
async function bounded(promise,label){
  let timeout;
  try{return await Promise.race([promise,new Promise((_,reject)=>{timeout=setTimeout(()=>reject(new Error('Specialist browser timed out: '+label)),7000);})]);}
  finally{clearTimeout(timeout);}
}
const unavailableMessage='Specialist settings are unavailable. Ask an administrator to check Database Upgrade and stored settings.';
let revision=1,failNext=false,soulConflict=false,ownerMismatch=false;
let state={contract:'vp3.specialist-management.v1',ready:true,version:1,revision:'r1',origin:'configured',
  package:{name:'Five specialist package'},slots:{limit:5,used:1,remaining:4,legacy:false},specialists:[
    ...[['tasks','Tasks & Lists'],['planning','Planning & Scheduling'],['research','Research'],['brainstorm','Brainstorm'],['curiosity','Curiosity']].map(([id,label])=>({id,label,kind:'basic',display_name:'',enabled:true,available:true,active:true,rail_visible:true,activity_mode:'on_request',reason:null,soul_role:id,uses_slot:false})),
    {id:'profile',label:'Profile',kind:'basic',display_name:'',enabled:false,available:true,active:false,rail_visible:false,activity_mode:'on_request',reason:'user_disabled',soul_role:'profile',uses_slot:false},
    {id:'gmail',label:'Gmail',kind:'extra',display_name:'',enabled:true,available:true,active:true,rail_visible:true,activity_mode:'proactive',reason:null,soul_role:'email',uses_slot:true},
    {id:'annotation',label:'Annotation',kind:'extra',display_name:'',enabled:false,available:true,active:false,rail_visible:false,activity_mode:'on_request',reason:'user_disabled',soul_role:'annotation',uses_slot:true},
    {id:'coding',label:'Coding',kind:'extra',display_name:'',enabled:false,available:true,active:false,rail_visible:false,activity_mode:'on_request',reason:'user_disabled',soul_role:'coding',uses_slot:true},
    {id:'image-generator',label:'Agent Images',kind:'extra',display_name:'',enabled:false,available:false,active:false,rail_visible:false,activity_mode:'on_request',reason:'package_required',soul_role:'image-generator',uses_slot:true}
  ]};
const soulHistory=new Map();
const soulFor=id=>{
  if(!soulHistory.has(id))soulHistory.set(id,[`Default private instructions for ${id}. Keep the owner's choices and approvals clear.`]);
  const versions=soulHistory.get(id),version=versions.length-1;
  return {role:id==='gmail'?'email':id,content:versions[version],version,revision:id+':s'+version};
};
const soulResponse=(id,extra={})=>({ok:true,specialist:id,soul:soulFor(id),history:soulHistory.get(id).map((_,i)=>i).reverse(),ownerBinding:'fixture-owner',...extra});
function bump(){state.revision='r'+(++revision);const used=state.specialists.filter(s=>s.kind==='extra'&&s.enabled).length;state.slots={...state.slots,used,remaining:5-used};}
const page=await browser.newPage({viewport:{width:1280,height:1000}});page.setDefaultTimeout(7000);
await page.addInitScript(()=>{
  window.fixtureGeneralSettingsApplied=0;
  window.addEventListener('stonefellow:chat-settings-updated',()=>{window.fixtureGeneralSettingsApplied++;});
});
await page.clock.install();
page.on('pageerror',error=>errors.push(error.message));
await page.route(origin+'/**',async route=>{
  const req=route.request(),url=new URL(req.url()),file=url.pathname.slice(1);
  if(scripts.includes(file))return route.fulfill({contentType:'text/javascript; charset=utf-8',body:source(file)});
  if(styles.includes(file))return route.fulfill({contentType:'text/css',body:source(file)});
  if(file==='settings')return route.fulfill({json:{ok:true,chat:{presence_mode:'online',social_chat_enabled:true,sound_enabled:true,agent_voice_enabled:false}}});
  if(file==='specialists'){
    assert.equal(req.headers()['x-vp3-owner-binding'],'fixture-owner');
    if(req.method()==='GET'){
      if(url.searchParams.get('view')==='soul'){
        const id=url.searchParams.get('specialist'),version=url.searchParams.get('version');
        soulFor(id);
        return route.fulfill({json:soulResponse(id,version!==null?{preview:{version:Number(version),content:soulHistory.get(id)[Number(version)]}}:{})});
      }
      const response={ok:true,state:structuredClone(state),ownerBinding:ownerMismatch?'different-owner':'fixture-owner'};
      const record={index:rosterReads.length,ownerBinding:response.ownerBinding,revision:response.state.revision,completed:false};
      let finishRecord;record.finished=new Promise(resolve=>{finishRecord=resolve;});
      rosterReads.push(record);
      const hold=heldRosterRead;
      if(hold){heldRosterRead=null;hold.record=record;hold.enter();await hold.released;}
      try{await route.fulfill({json:response});record.completed=true;}
      finally{finishRecord();hold?.finish();}
      return;
    }
    const data=req.postDataJSON();posts.push(data);
    assert.equal(data.ownerBinding,'fixture-owner');assert.equal(req.headers()['x-csrf-token'],'fixture-csrf');
    if(failNext){failNext=false;return route.fulfill({status:503,json:{ok:false,message:unavailableMessage}});}
    if(data.action==='update'){
      if(data.revision!==state.revision)return route.fulfill({status:409,json:{ok:false,message:'The settings changed. Review the current version.'}});
      const row=state.specialists.find(s=>s.id===data.specialist);
      Object.assign(row,data.changes);row.active=row.available&&row.enabled;row.rail_visible=row.active;
      row.reason=row.active?null:row.available?'user_disabled':'package_required';bump();
      return route.fulfill({json:{ok:true,state,ownerBinding:'fixture-owner'}});
    }
    const current=soulFor(data.specialist);
    if(soulConflict){soulConflict=false;soulHistory.get(data.specialist).push('Saved in another tab. Keep the content from that other edit visible for review.');}
    if(data.revision!==soulFor(data.specialist).revision)return route.fulfill({status:409,json:{ok:false,message:'This private Soul changed. Review the current version.'}});
    const versions=soulHistory.get(data.specialist);
    versions.push(data.action==='soul_save'?data.content:data.action==='soul_restore'?versions[data.version]:`Default private instructions for ${data.specialist}. Keep the owner's choices and approvals clear.`);
    return route.fulfill({json:soulResponse(data.specialist,{state})});
  }
  return route.fulfill({contentType:'text/html',body:`<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1">${styles.map(f=>`<link rel="stylesheet" href="/${f}">`).join('')}<style>body{margin:0;font:16px Arial;background:#f5f6f8}#sfOnlineRailV109{position:fixed;right:8px;top:20px;bottom:70px;width:44px}#chatSidebar{display:none}#chatInput{position:fixed;bottom:12px;left:12px;width:50%}#openChatSidebar{position:fixed;top:8px;left:8px}body.chat-nav-open #chatSidebar{display:block;position:fixed;left:0;top:45px;width:min(300px,100%);background:white;z-index:4000}#chatSettingsLauncher{z-index:5000}</style></head><body><aside id="sfOnlineRailV109" data-agent-chat-rail><div id="sfChatSettingsRailSlotV132"></div></aside><section id="chatThread" data-view="chat"></section><textarea id="chatInput" aria-label="Chat message"></textarea><button id="openChatSidebar">Menu</button><aside id="chatSidebar"><div class="vp3-chat-mobile-tabs"><button id="homeTab" data-chat-mobile-tab="home">Home</button><button id="specialistTab" data-chat-mobile-tab="specialists">Specialists</button></div><div id="chatMobileHomePanel"></div><section data-chat-mobile-specialists><p data-chat-specialist-mobile-empty>No active specialists</p><ul data-chat-specialist-mobile-list></ul></section><button id="closeChatSidebar">Close menu</button></aside><script>window.STONEFELLOW_CHAT_SETTINGS={endpoint:'/settings',csrf:'fixture-csrf'};window.STONEFELLOW_SPECIALIST_MANAGEMENT={endpoint:'/specialists',csrf:'fixture-csrf',ownerBinding:'fixture-owner'};window.views=0;document.getElementById('openChatSidebar').onclick=()=>document.body.classList.add('chat-nav-open');document.getElementById('closeChatSidebar').onclick=()=>document.body.classList.remove('chat-nav-open');</script>${scripts.map(f=>`<script src="/${f}"></script>`).join('')}</body></html>`});
});
let checks=0;const check=async(label,fn)=>{await fn();checks++;console.log('PASS '+label);};
try{
  await page.goto(origin);
  await page.waitForFunction(()=>window.VP3ChatSpecialists?.snapshot({includeResults:true}).length===6);
  await check('Only activated specialists appear before any work starts; idle stays visible',async()=>{
    assert.deepEqual(await page.evaluate(()=>VP3ChatSpecialists.snapshot({includeResults:true}).map(r=>r.key.split(':')[0]).sort()),['brainstorm','curiosity','gmail','planning','research','tasks']);
    assert.equal(await page.locator('[data-chat-specialist="coding:managed"]').count(),0);
    assert.equal(await page.locator('#chatSettingsButton').count(),1);
  });
  // Opening General starts a fresh read. Begin the navigation/draft assertion
  // only after that read has actually rendered, rather than racing its defaults.
  await page.waitForFunction(()=>window.fixtureGeneralSettingsApplied>=1);
  const beforeGeneralOpen=await page.evaluate(()=>window.fixtureGeneralSettingsApplied);
  await page.locator('#chatSettingsButton').click();
  await page.waitForFunction(before=>window.fixtureGeneralSettingsApplied>before,beforeGeneralOpen);
  await page.locator('[name="presence_mode"]').selectOption('offline');
  await page.getByRole('tab',{name:'Specialists',exact:true}).click();
  await check('General draft survives Specialists navigation, details and return',async()=>{
    await page.locator('[data-specialist-id="coding"] .sm1-row-open').click();
    await page.getByRole('tab',{name:'General',exact:true}).click();
    assert.equal(await page.locator('[name="presence_mode"]').inputValue(),'offline');
    await page.getByRole('tab',{name:'Specialists',exact:true}).click();
    await page.getByRole('button',{name:'All specialists',exact:false}).click();
  });
  await check('Annotation history opens separately and preserves settings and private Soul drafts',async()=>{
    await page.locator('[data-specialist-id="annotation"] .sm1-row-open').click();
    await page.locator('[data-sm1-name]').fill('Page Scout draft');await page.locator('[data-sm1-soul-text]').fill('Keep my unsaved Annotation preferences.');
    const link=page.getByRole('link',{name:'Open saved annotations in a new tab'});const u=new URL(await link.getAttribute('href'));assert.equal(u.searchParams.get('annotation_history'),'1');assert.equal(u.searchParams.has('specialist'),false);assert.equal(await link.getAttribute('target'),'_blank');
    assert.equal(await page.locator('[data-sm1-name]').inputValue(),'Page Scout draft');assert.equal(await page.locator('[data-sm1-soul-text]').inputValue(),'Keep my unsaved Annotation preferences.');
    await page.locator('[data-sm1-name]').fill('');await page.locator('[data-sm1-soul-text]').fill(soulFor('annotation').content);await page.getByRole('button',{name:'All specialists',exact:false}).click();
  });
  await check('Operational toggles preserve native actions and reject disabled aliases',async()=>{
    await page.evaluate(()=>VP3ChatSpecialists.update('email',{label:'Gmail',presence:true,state:'waiting_reply',status:'Awaiting your reply',onView:()=>{window.views++;return true;}}));
    assert.equal(await page.evaluate(()=>VP3ChatSpecialists.view('email')),true);
    await page.locator('[data-specialist-toggle="gmail"]').uncheck();
    await page.waitForFunction(()=>!VP3ChatSpecialists.snapshot({includeResults:true}).some(r=>r.key.startsWith('gmail')||r.key==='email'));
    await page.evaluate(()=>VP3ChatSpecialists.update('gmail-inbox-review',{label:'Old inbox job',state:'running',onView:()=>{window.views++;}}));
    assert.equal(await page.evaluate(()=>VP3ChatSpecialists.openActivity('gmail-inbox-review')),false);
    assert.equal(await page.evaluate(()=>VP3ChatSpecialists.view('email')),false);
    assert.equal(await page.evaluate(()=>window.views),1);
    await page.locator('[data-specialist-toggle="gmail"]').check();
    await page.waitForFunction(()=>VP3ChatSpecialists.snapshot({includeResults:true}).some(r=>r.key.startsWith('gmail')));
    assert.equal(await page.evaluate(()=>VP3ChatSpecialists.view('email')),true);
    assert.equal(await page.evaluate(()=>VP3ChatSpecialists.snapshot().some(r=>r.key==='gmail-inbox-review')),false);
  });
  await check('Locked catalog choices remain visible without enabling them',async()=>{
    assert.equal(await page.locator('[data-specialist-toggle="image-generator"]').isDisabled(),true);
    assert.match(await page.locator('[data-specialist-id="image-generator"]').innerText(),/Not included in your package/);
  });
  await check('Renaming and changing activity do not activate an off specialist',async()=>{
    await page.locator('[data-specialist-id="coding"] .sm1-row-open').click();
    await page.locator('[data-sm1-name]').fill('Builder');
    await page.locator('[name="activity_mode"]').selectOption('proactive');
    await page.locator('[data-sm1-save-preferences]').click();
    await page.getByText('Specialist settings saved.',{exact:true}).waitFor();
    assert.equal(state.specialists.find(r=>r.id==='coding').enabled,false);
    assert.equal(await page.evaluate(()=>VP3ChatSpecialists.snapshot({includeResults:true}).some(r=>r.key.startsWith('coding'))),false);
    assert.match(await page.locator('[data-sm1-type]').innerText(),/Coding/);
  });
  await check('Save failures preserve the typed name and retry saves the same intent',async()=>{
    await page.locator('[data-sm1-name]').fill('Patient Builder');failNext=true;
    await page.locator('[data-sm1-save-preferences]').click();
    await page.getByText(unavailableMessage,{exact:true}).waitFor();
    assert.equal(await page.locator('[data-sm1-name]').inputValue(),'Patient Builder');
    assert.equal(state.specialists.find(r=>r.id==='coding').display_name,'Builder');
    assert.equal(await page.getByText('Specialist settings saved.',{exact:true}).count(),0);
    await page.locator('[data-sm1-save-preferences]').click();await page.getByText('Specialist settings saved.',{exact:true}).waitFor();
    assert.equal(state.specialists.find(r=>r.id==='coding').display_name,'Patient Builder');
  });
  await check('Concurrent preference edits require review and retain the local draft',async()=>{
    await page.locator('[data-sm1-name]').fill('My draft name');state.specialists.find(r=>r.id==='coding').display_name='Other tab name';bump();
    await page.locator('[data-sm1-save-preferences]').click();await page.getByRole('button',{name:'Review current settings',exact:true}).waitFor();
    assert.equal(await page.locator('[data-sm1-name]').inputValue(),'My draft name');
    assert.equal(await page.locator('[data-sm1-save-preferences]').isDisabled(),true);
    await page.getByRole('button',{name:'Review current settings',exact:true}).click();
    await page.getByText(/Current saved name: Other tab name/).waitFor();
    assert.equal(await page.locator('[data-sm1-name]').inputValue(),'My draft name');
    await page.locator('[data-sm1-save-preferences]').click();await page.getByText('Specialist settings saved.',{exact:true}).waitFor();
  });
  await check('Private Soul edits preserve drafts on conflict and use canonical history',async()=>{
    const textarea=page.locator('[data-sm1-soul-text]');await textarea.waitFor();
    await textarea.fill('My private instructions stay local until I explicitly save this specialist Soul.');soulConflict=true;
    await page.locator('[data-sm1-save-soul]').click();await page.getByRole('button',{name:'Review current Soul',exact:true}).waitFor();
    assert.match(await textarea.inputValue(),/^My private instructions/);
    await page.getByRole('button',{name:'Review current Soul',exact:true}).click();
    await page.locator('[data-sm1-save-soul]:enabled').waitFor();
    assert.match(await textarea.inputValue(),/^My private instructions/);
    await page.locator('[data-sm1-save-soul]').click();await page.getByText('Private Soul saved.',{exact:true}).waitFor();
    assert.equal(state.specialists.find(r=>r.id==='coding').enabled,false);
    await page.locator('.sm1-history summary').click();
    await page.locator('[data-sm1-history]').selectOption('0');
    await page.getByRole('button',{name:'Preview selected version',exact:true}).click();
    await page.locator('.sm1-history-preview').waitFor();assert.match(await page.locator('.sm1-history-preview').innerText(),/^Default private instructions/);
    await page.locator('[data-sm1-restore-soul]').click();await page.waitForFunction(()=>document.querySelector('[data-sm1-soul-text]').value.startsWith('Default private instructions'));
    assert.equal(soulFor('coding').version,3);
    await page.locator('.sm1-history summary').click();
    await page.locator('[data-sm1-reset-soul]').click();await page.waitForFunction(()=>document.querySelector('.sm1-notice').textContent==='Private Soul saved.');
    assert.equal(soulFor('coding').version,4);
  });
  await page.getByRole('button',{name:'All specialists',exact:false}).click();
  await check('Desktop and phone layouts have no horizontal overflow or nested scroll panels',async()=>{
    for(const width of [1280,390,320]){
      await page.setViewportSize({width,height:900});
      const size=await page.locator('.chat-settings-dialog').evaluate(node=>({client:node.clientWidth,scroll:node.scrollWidth,right:node.getBoundingClientRect().right,viewport:innerWidth}));
      assert.ok(size.scroll<=size.client+1,JSON.stringify(size));assert.ok(size.right<=size.viewport+1,JSON.stringify(size));
      assert.equal(await page.locator('.sm1-panel').evaluate(node=>getComputedStyle(node).overflowY),'visible');
      await page.screenshot({path:path.join(screenshots,`specialists-${width}.png`),fullPage:true});
    }
    await page.locator('[data-specialist-id="coding"] .sm1-row-open').click();
    await page.locator('[data-sm1-soul-text]').waitFor();
    const fields=await page.locator('.sm1-detail').evaluate(node=>[...node.querySelectorAll('input,select,textarea,button')].filter(el=>el.getBoundingClientRect().width>0).every(el=>el.getBoundingClientRect().right<=innerWidth));
    assert.equal(fields,true);
    await page.screenshot({path:path.join(screenshots,'specialist-details-320.png'),fullPage:true});
  });
  await check('Mobile specialist list uses the same effective roster and names',async()=>{
    await page.locator('.chat-settings-close').click();
    await page.locator('#openChatSidebar').click();await page.locator('[data-chat-mobile-tab="specialists"]').click();
    assert.equal(await page.locator('[data-chat-mobile-specialist^="coding"]').count(),0);
    assert.equal(await page.locator('[data-chat-mobile-specialist^="image-generator"]').count(),0);
    assert.ok(await page.locator('[data-chat-mobile-specialist]').count()>=6);
  });
  await check('Administrator changes refresh the visible roster without a reload',async()=>{
    const gmail=state.specialists.find(row=>row.id==='gmail');
    Object.assign(gmail,{available:false,active:false,rail_visible:false,reason:'account_disabled'});bump();
    await page.clock.fastForward(31000);
    await page.waitForFunction(()=>!VP3ChatSpecialists.snapshot({includeResults:true}).some(row=>['gmail','email'].includes(row.key.split(':')[0])));
    assert.equal(await page.locator('[data-chat-mobile-specialist^="gmail"]').count(),0);
    Object.assign(gmail,{available:true,active:true,rail_visible:true,reason:null});bump();
    await page.clock.fastForward(31000);
    await page.waitForFunction(()=>VP3ChatSpecialists.snapshot({includeResults:true}).some(row=>row.key.startsWith('gmail')));
  });
  await check('Participant context hides private drafts and owner context restores them',async()=>{
    await page.locator('#closeChatSidebar').click();
    await page.evaluate(()=>VP3SpecialistManagement.open('coding'));
    await page.locator('[data-sm1-soul-text]').fill('A private owner draft must not appear in participant context.');
    await page.evaluate(()=>{
      window.privateParticipant={id:42};window.VP3ParticipantContinuity={selectedContext:()=>window.privateParticipant};
      window.dispatchEvent(new Event('vp3:participant-selection-changed'));
    });
    assert.equal(await page.locator('[data-sm1-soul-text]').count(),0);
    assert.equal(await page.evaluate(()=>VP3ChatSpecialists.snapshot({includeResults:true}).length),0);
    assert.match(await page.locator('.sm1-notice').innerText(),/your own Agent chat/);
    const hold=holdRosterRead();heldRosterRead=hold;
    let primaryError=null;
    try{
      await page.evaluate(()=>{
        window.ownerReturnApplied=null;
        window.addEventListener('vp3:specialist-management-updated',event=>{window.ownerReturnApplied={revision:event.detail.state.revision,ownerBinding:event.detail.ownerBinding};},{once:true});
        window.privateParticipant=null;window.dispatchEvent(new Event('vp3:participant-selection-changed'));
      });
      await bounded(hold.entered,'owner-return roster request');
      await page.locator('[data-sm1-soul-text]').waitFor();
      assert.equal(await page.locator('[data-sm1-soul-text]').inputValue(),'A private owner draft must not appear in participant context.');
      assert.equal(hold.record.completed,false);
      assert.equal(await page.locator('.sm1-notice').textContent(),'Loading specialists…');
      const readsWhileHeld=rosterReads.length;
      assert.equal(await page.evaluate(()=>VP3SpecialistManagement.refresh()),false);
      assert.equal(rosterReads.length,readsWhileHeld,'A loading refresh must not start a second roster request');
      assert.equal(await page.evaluate(()=>window.ownerReturnApplied),null);
      hold.release();
      await bounded(hold.finished,'owner-return response delivery');
      assert.equal(hold.record.completed,true);
      assert.equal(hold.record.ownerBinding,'fixture-owner');
      await page.waitForFunction(expected=>window.ownerReturnApplied?.revision===expected.revision
        &&window.ownerReturnApplied?.ownerBinding===expected.ownerBinding
        &&document.querySelector('.sm1-notice')?.textContent===''
        &&VP3SpecialistManagement.snapshot()?.state.revision===expected.revision,
      {revision:hold.record.revision,ownerBinding:hold.record.ownerBinding});
    }catch(error){primaryError=error;throw error;}
    finally{
      if(heldRosterRead===hold)heldRosterRead=null;
      hold.release();
      if(hold.record)try{await bounded(hold.finished,'held roster cleanup');}
      catch(error){if(!primaryError)throw error;console.error('Held roster cleanup also failed:',error);}
    }
  });
  await check('A mismatched account response revokes the local roster instead of applying it',async()=>{
    ownerMismatch=true;const beforeMismatch=rosterReads.length;
    assert.equal(await page.evaluate(()=>VP3SpecialistManagement.refresh()),false);
    assert.equal(rosterReads.length,beforeMismatch+1,'The deliberate mismatch check must send one roster request');
    await bounded(rosterReads.at(-1).finished,'mismatched-account response delivery');
    assert.equal(rosterReads.at(-1).ownerBinding,'different-owner');
    assert.equal(rosterReads.at(-1).completed,true);
    assert.equal(await page.evaluate(()=>VP3ChatSpecialists.snapshot({includeResults:true}).length),0);
    assert.match(await page.locator('.sm1-notice').textContent(),/account changed/);
  });
  await check('Unupgraded state explains the block without exposing active rail entries',async()=>{
    ownerMismatch=false;state.ready=false;
    await page.reload();await page.evaluate(()=>VP3ChatSettings.open('specialists'));
    await page.getByText(/management needs a system update/).waitFor();
    assert.equal(await page.evaluate(()=>VP3ChatSpecialists.snapshot({includeResults:true}).length),0);
    assert.equal(await page.locator('[data-specialist-toggle="tasks"]').isDisabled(),true);
  });
  assert.deepEqual(errors,[]);
  console.log(`SPECIALIST_MANAGEMENT_BROWSER_V1=PASS (${checks} checks)`);
}finally{await browser.close();}
