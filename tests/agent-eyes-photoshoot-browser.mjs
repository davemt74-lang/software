import assert from 'node:assert/strict';
import fs from 'node:fs';
import http from 'node:http';
import {createRequire} from 'node:module';
import {readyHumanFixture} from './helpers/human-ready-fixture-v1.mjs';
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const scripts=['agent-eyes-core.js','agent-orb.js','agent-eyes-photoshoot.js','agent-eyes.js'];
const assets=[...scripts,'agent-orb.css','agent-eyes-photoshoot.css'];
const calls=[];
const devices=new Map();let looks=[];
let postedId=100;
let planned='invitation',answer='reply',analyzed=false;
const server=http.createServer(async(req,res)=>{
  const path=req.url.slice(1);
  if(path==='shoot'){
    let input='';for await(const chunk of req)input+=chunk;
    const b=JSON.parse(input);calls.push(b);
    assert.equal(b.owner_user_id,1);assert.equal(b.agent_id,2);assert.equal(b.conversation_id,3);
    let settings=devices.get(b.device)||{mode:'off',minutes:60,revision:0,preference:'',subject:''};
    let out={};
    switch(b.action){
      case 'state':out={...settings,looks};break;
      case 'remember_account':looks=[{subject:b.subject,revision:'b'.repeat(32),saved:true,name:'David'}];out={looks};break;
      case 'forget_account':looks=[];out={looks};break;
      case 'settings':settings={...settings,...b,revision:settings.revision+1};devices.set(b.device,settings);out=settings;break;
      case 'plan':analyzed=false;out={action:planned,message:'Would you like a photo?'};break;
      case 'manual':case 'approve':out={action:'ready'};break;
      case 'feedback':out={vote:b.vote,preference:b.note||''};break;
      case 'analyze':analyzed=true;if(b.guided){out={action:b.guided==='finish'?'reply':'guide',next:'finish',best_shot:1,message:'Shot 1 has even light.'};break;}out={action:answer,message:'The lighting is even.'};break;
      case 'publish':out={action:analyzed?'posted':'offered',message_id:++postedId};break;
    }
    res.setHeader('Content-Type','application/json');res.end(JSON.stringify({...out,ok:true}));return;
  }
  if(assets.includes(path)){res.setHeader('Content-Type',path.endsWith('.css')?'text/css':'text/javascript');res.end(fs.readFileSync(path));return;}
  if(path){res.writeHead(404);res.end();return;}
  res.setHeader('Content-Type','text/html;charset=utf-8');
  res.end(`<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/agent-orb.css"><link rel="stylesheet" href="/agent-eyes-photoshoot.css">
  <main id="chatThread"></main><form id="chatForm"><input id="chatInput"></form><script>
  window.seen=[];addEventListener('vp3:participant-presence',e=>{window.seen=e.detail.rows||[];});window.acquired=0;window.synced=[];window.voices=[];window.faceCount=1;
  window.STONEFELLOW_CHAT={userId:1,agentId:2};window.VP3_ORB_CONFIG={ownerKey:'1',csrf:'test',chatUrl:'/chat.php'};
  window.STONEFELLOW_CHAT_CONTINUITY=window.STONEFELLOW_CHAT_CONTINUITY_V87={isReady:()=>true,isRestoring:()=>false,agentId:()=>2,conversationId:()=>3,syncConversation:async id=>synced.push(id)};
  window.VP3_ORB_ADAPTER={ownerKey:'1',chatUrl:'/chat.php',state:()=>({state:'idle'}),isMainChat:()=>true,busy:()=>false,
    liveSensoryContext:()=>({owner_user_id:1,agent_id:2,conversation_id:3}),cameraAllowed:async()=>true,
    recordEyes:async()=>({}),loadEyesProfiles:async()=>[{id:'7',name:'David',consentRevision:'a'.repeat(32),recognitionEnabled:true,embeddings:Array.from({length:3},()=>Array.from({length:32},(_,i)=>i===0?1:0))}],loadVoiceProfiles:async()=>[]};
  window.VP3VoiceGuard={clear(){},inviteIntroduction(){},wasVoiceTurn:()=>true,hasRecognizedTurn:()=>false};
  addEventListener('vp3:chat-route',e=>voices.push(e.detail.state));
  const cam=document.createElement('canvas');cam.width=640;cam.height=480;
  Object.defineProperty(navigator,'mediaDevices',{value:{getUserMedia:async()=>{acquired++;const s=cam.captureStream(25);
    const draw=setInterval(()=>{if(!s.active)return clearInterval(draw);const ctx=cam.getContext('2d');ctx.fillStyle=window.frameColor||'black';ctx.fillRect(0,0,640,480);},40);return s;}}});
  </script>`+scripts.map(s=>'<script data-camera-api="/shoot" src="/'+s+'"></script>').join(''));
});
await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));
const browser=await chromium.launch({headless:true,...(process.env.VP3_CHROMIUM?{executablePath:process.env.VP3_CHROMIUM}:{}),args:['--no-sandbox']});
try{
  const page=await browser.newPage({viewport:{width:390,height:844}});
  const errors=[];page.on('pageerror',e=>errors.push(e.message));
  page.setDefaultTimeout(18000);
  const models=r=>r.fulfill({contentType:'text/javascript',body:readyHumanFixture('export class Human {async load(){} async detect(){return {face:Array.from({length:window.faceCount},(_,i)=>({box:[90+i*190,80,130,140],embedding:Array.from({length:32},(_,n)=>n===0?1:0)})),object:[]};}}')});
  await page.route('https://cdn.jsdelivr.net/**',models);
  await page.goto('http://127.0.0.1:'+server.address().port);
  await page.waitForFunction(()=>window.VP3EyesShoot);
  const form=async text=>page.evaluate(t=>{chatInput.value=t;return chatForm.dispatchEvent(new Event('submit',{bubbles:true,cancelable:true}));},text);
  const drawer=page.locator('.vp3-photo-drawer'),icon=page.locator('.vp3-photo-icon');
  assert.equal(await form('Start a photoshoot'),false);await drawer.waitFor();
  await page.waitForFunction(()=>window.VP3AgentEyes?.diagnostics?.().startup?.state==='ready'||document.querySelector('[data-eyes-status]')?.textContent.includes('Camera active'));
  await page.waitForFunction(()=>seen.some(p=>String(p.participant_id)==='7'));
  assert.equal(await page.evaluate(()=>acquired),1);
  assert.equal(await page.evaluate(()=>document.querySelector('.vp3-photo-drawer video').srcObject===document.querySelector('.vp3-eyes-panel video').srcObject),true);
  assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),true);
  await drawer.locator('[data-shutter]').click();await icon.waitFor();
  // Hit-test the painted shutter badge through the drawer without changing its layout or stacking order.
  assert(await icon.evaluate(badge=>{
    const before=badge.style.pointerEvents;badge.style.pointerEvents='auto';
    const box=badge.getBoundingClientRect(), front=document.elementFromPoint(box.x+box.width/2,box.y+box.height/2);
    badge.style.pointerEvents=before;return front===badge||badge.contains(front);
  }));
  await drawer.locator('[data-cancel]').click();
  await icon.waitFor({state:'detached'});assert(!calls.some(b=>b.action==='analyze'));
  assert.equal(await form('How do I look today?'),false);await page.waitForFunction(()=>synced.length===1);
  assert(calls.find(b=>b.action==='analyze').image.startsWith('data:image/jpeg;base64,'));
  assert.equal(calls.find(b=>b.action==='analyze').question,'How do I look today?');
  assert.deepEqual(await page.evaluate(()=>voices.slice(-2)),['started','handled']);
  await drawer.locator('[data-remember]').click();
  await drawer.locator('[data-shutter]').click();await page.waitForFunction(()=>synced.length===2);
  assert(calls.filter(b=>b.action==='analyze').at(-1).reference.startsWith('data:image/jpeg;base64,'));
  await drawer.locator('[data-forget]').click();
  await drawer.locator('summary').click();await drawer.locator('[data-mode]').selectOption('ask');
  await drawer.locator('[data-save]').click();await drawer.getByText(/Preferences saved/).waitFor();
  await drawer.locator('[data-close]').click();const prior=calls.filter(b=>b.action==='analyze').length;
  await drawer.getByRole('button',{name:'Allow this photo'}).waitFor();
  assert.equal(calls.filter(b=>b.action==='analyze').length,prior);
  assert.equal(await form('Yes please'),false);await page.waitForFunction(()=>synced.length===4);
  await page.setViewportSize({width:1280,height:800});
  await drawer.locator('[data-mode]').selectOption('occasional');await drawer.locator('[data-save]').click();
  await drawer.getByText(/Preferences saved/).waitFor();planned='ready';answer='quiet';
  const messages=calls.filter(b=>b.action==='publish').length;
  await drawer.locator('[data-close]').click();await icon.waitFor();
  await drawer.getByText('Photo checked. The agent chose to stay quiet.').waitFor();
  assert.equal(calls.filter(b=>b.action==='publish').length,messages);
  assert.equal(await page.evaluate(()=>acquired),1);
  const count=calls.filter(b=>b.action==='analyze').length;
  await drawer.locator('[data-shutter]').click();await icon.waitFor();await page.evaluate(()=>window.faceCount=2);
  await icon.waitFor({state:'detached'});assert.equal(calls.filter(b=>b.action==='analyze').length,count);
  await drawer.locator('[data-stop]').click();await drawer.waitFor({state:'hidden'});
  await page.waitForFunction(()=>!window.VP3AgentEyes.isActive());
  await page.evaluate(()=>window.faceCount=1);
  await form('Start a photoshoot');await page.waitForFunction(()=>document.querySelector('[data-eyes-status]')?.textContent.includes('Camera active'));
  await page.waitForFunction(()=>seen.some(p=>String(p.participant_id)==='7'));await drawer.locator('[data-shutter]').click();await drawer.locator('[data-keep]').waitFor();
  await drawer.getByText('Photo checked. The agent chose to stay quiet.').waitFor();
  await drawer.locator('[data-keep]').click();await drawer.getByText(/will be used for comparisons/).waitFor();
  await drawer.locator('[data-account-save]').click();await drawer.getByText(/Look saved to your account/).waitFor();
  const second=await browser.newContext(),other=await second.newPage();
  await other.route('https://cdn.jsdelivr.net/**',models);await other.goto('http://127.0.0.1:'+server.address().port);await other.waitForFunction(()=>window.VP3EyesShoot);
  await other.evaluate(()=>window.VP3EyesShoot.command('Start a photoshoot')());
  assert.equal(await other.locator('[data-mode]').inputValue(),'off');
  assert.equal(await other.locator('[data-forget]').isVisible(),false);
  await other.getByRole('button',{name:'Forget account look for David'}).click();await other.getByText(/Account look forgotten/).waitFor();
  assert.equal(looks.length,0);await second.close();await page.bringToFront();
  await page.reload();await page.waitForFunction(()=>window.VP3EyesShoot);
  await form('Start a photoshoot');await drawer.locator('[data-forget]').waitFor();
  await page.waitForFunction(()=>document.querySelector('[data-eyes-status]')?.textContent.includes('Camera active'));
  await page.waitForFunction(()=>seen.some(p=>String(p.participant_id)==='7'));await drawer.locator('[data-shutter]').click();
  await drawer.getByText('Photo checked. The agent chose to stay quiet.').waitFor();
  const remembered=calls.filter(b=>b.action==='analyze').at(-1);
  assert.equal(remembered.baseline_subject,'profile:7:'+ 'a'.repeat(32));assert(remembered.reference.startsWith('data:image/jpeg;base64,'));
  await drawer.locator('[data-forget]').click();assert.equal(await page.evaluate(()=>localStorage.getItem('vp3:photoshoot:comparison:1:2:3')),null);
  const postedBefore=calls.filter(b=>b.action==='publish').length;
  assert.equal(await form('Start a guided photoshoot for comparing glasses'),false);
  await drawer.locator('[data-series]').waitFor();
  const take=async()=>{await drawer.locator('[data-shutter]').click();await icon.waitFor();await drawer.locator('[data-status]').getByText(/You can finish/).waitFor();};
  for(const color of ['teal','blue','green']){
    await page.evaluate(color=>window.frameColor=color,color);await take();
  }
  assert.equal(await drawer.locator('[data-strip] button').count(),3);
  assert(await drawer.locator('[data-shutter]').isHidden());
  const before=calls.filter(b=>b.guided==='coach').at(-1);
  assert.equal(before.shots.length,3);assert.equal(before.question,'comparing glasses');
  await drawer.locator('[data-strip] button').nth(1).click();
  await page.evaluate(()=>window.frameColor='red');
  await drawer.locator('[data-retake]').click();await icon.waitFor();await drawer.locator('[data-status]').getByText(/You can finish/).waitFor();
  assert.equal(await drawer.locator('[data-strip] button').count(),3);
  const after=calls.filter(b=>b.guided==='coach').at(-1).shots;
  assert.equal(after[0],before.shots[0]);assert.notEqual(after[1],before.shots[1]);assert.equal(after[2],before.shots[2]);
  assert.equal(await form('Compare my shots'),false);await page.waitForFunction(()=>!document.querySelector('[data-compare]').disabled);
  assert(calls.some(b=>b.guided==='compare'&&b.shots.length===3));
  assert.equal(calls.filter(b=>b.action==='publish').length,postedBefore);
  assert.equal(await form('Finish my shoot'),false);await drawer.locator('[data-feedback]').waitFor();
  await drawer.locator('[data-useful]').click();await drawer.getByText(/Feedback saved/).waitFor();
  assert.equal(await drawer.locator('[data-useful]').getAttribute('aria-pressed'),'true');
  await drawer.locator('[data-note]').fill('Focus on lighting');await drawer.locator('[data-learn]').click();
  await drawer.getByText(/Preference remembered/).waitFor();
  assert.equal(calls.filter(b=>b.action==='publish').length,postedBefore+1);
  assert.equal(calls.filter(b=>b.action==='feedback').at(-1).message_id,postedId);
  assert.equal(await drawer.locator('[data-strip] button[aria-pressed=true]').textContent(),'Shot 1');
  assert.equal(await form('How do I look today?'),false);await icon.waitFor();
  await drawer.getByText('Photo checked. The agent chose to stay quiet.').waitFor();
  assert.equal(calls.filter(b=>b.action==='analyze').at(-1).guided,undefined);
  planned='guided_invite';await drawer.locator('summary').click();await drawer.locator('[data-mode]').selectOption('ask');
  await drawer.locator('[data-save]').click();await drawer.getByText(/Preferences saved/).waitFor();
  const countBeforeOffer=calls.filter(b=>b.action==='analyze').length;
  await drawer.locator('[data-close]').click();await drawer.getByRole('button',{name:'Start guided shoot'}).waitFor();
  assert.equal(calls.filter(b=>b.action==='analyze').length,countBeforeOffer);
  assert.equal(await form('Yes please'),false);await icon.waitFor();await drawer.getByText(/You can finish/).waitFor();
  assert.equal(calls.filter(b=>b.guided==='coach').at(-1).shots.length,1);
  await drawer.locator('[data-stop]').click();await drawer.waitFor({state:'hidden'});
  await page.waitForFunction(()=>!window.VP3AgentEyes.isActive());assert.deepEqual(errors,[]);
  console.log('Passed real Agent Eyes + orb submit, manual/voice, preview reuse, cancellation, comparison, ask/allow, quiet and bystander tests on mobile and desktop.');
}finally{await browser.close();server.close();}
