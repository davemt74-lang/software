import {readyHumanFixture} from './helpers/human-ready-fixture-v1.mjs';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import http from 'node:http';
import path from 'node:path';
import { chromium } from 'playwright';
const samples=new Map(),requests=[];let loseSave=true;
const allowed=new Set(['agent-eyes-core.js','agent-orb-adapter.js','agent-eyes.js','agent-live-context-v1.js','agent-motion-v1.js','agent-orb.css','agent-motion-v1.css',
 'modules/agent-motion-v1.js','modules/pinch/v1.7.0/gesture-engine.js','modules/pinch/v1.7.0/hand-actions.js','modules/pinch/v1.7.0/hand-poses.js','modules/pinch/v1.7.0/hand-swipes.js']);
const server=http.createServer((req,res)=>{
 const fixtureUrl=new URL(req.url,'http://fixture'),name=fixtureUrl.pathname.slice(1),owner=fixtureUrl.searchParams.get('owner')==='2'?2:1;
 if(allowed.has(name)){res.setHeader('Content-Type',name.endsWith('.css')?'text/css':'text/javascript');res.end(fs.readFileSync(name));return;}
 if(['eyes','participants','motion'].includes(name)){
  let raw='';req.on('data',data=>raw+=data);req.on('end',()=>{
   res.setHeader('Content-Type','application/json');const body=raw?JSON.parse(raw):{};if(name!=='motion'){res.end(JSON.stringify({ok:true,profiles:[]}));return;}
   requests.push(body);const scope=`${body.agent_id}:`;
   if(body.action==='save'){
    const id=scope+body.sample.sample_id;const duplicate=samples.has(id);samples.set(id,body.sample);
    if(loseSave){loseSave=false;res.statusCode=503;res.end(JSON.stringify({ok:false,error:'The response was interrupted.'}));return;}
    res.end(JSON.stringify({ok:true,saved:true,sample_id:body.sample.sample_id,duplicate}));return;
   }
   if(body.action==='list'){res.end(JSON.stringify({ok:true,samples:[...samples].filter(([id])=>id.startsWith(scope)).map(([,s])=>({sample_id:s.sample_id,label:s.label,created_at:1}))}));return;}
   if(body.action==='get'){res.end(JSON.stringify({ok:true,sample:samples.get(scope+body.sample_id)}));return;}
   if(body.action==='delete'){samples.delete(scope+body.sample_id);res.end(JSON.stringify({ok:true,deleted:true}));return;}
  });return;
 }
 res.setHeader('Content-Type','text/html');res.end(`<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/agent-orb.css"><link rel="stylesheet" href="/agent-motion-v1.css"><form id="chatForm"><textarea id="chatInput"></textarea></form><script>
 window.STONEFELLOW_NOTIFICATION_CENTER={};window.StonefellowPremiumVoiceV122={};window.focused=true;Object.defineProperty(document,'hasFocus',{value:()=>focused});window.cid=42;window.handRatio=.8;window.handCenter={x:.5,y:.4};window.calls=[];window.acquisitions=0;
 window.STONEFELLOW_CHAT={userId:${owner},agentId:7,csrf:'fixture',workingAttentionBinding:'motion-fixture'};
 window.STONEFELLOW_CHAT_CONTINUITY_V87={isReady:()=>true,isRestoring:()=>false,conversationId:()=>cid,agentId:()=>7};window.STONEFELLOW_CHAT_CONTINUITY=window.STONEFELLOW_CHAT_CONTINUITY_V87;
 window.VP3_ORB_CONFIG={ownerKey:'${owner}',agentId:7,participantsEndpoint:'/participants',eyesEndpoint:'/eyes',motionTrainingEndpoint:'/motion',csrf:'fixture',workingAttentionBinding:'motion-fixture'};
 Object.defineProperty(navigator,'mediaDevices',{value:{getUserMedia:async options=>{acquisitions++;window.lastOptions=options;const c=document.createElement('canvas');c.width=640;c.height=480;c.getContext('2d').fillRect(0,0,640,480);const timer=setInterval(()=>{if(!c.width)return clearInterval(timer);c.getContext('2d').fillRect(0,0,640,480);},30);window.camera=c.captureStream(30);return camera;}}});
 </script><script src="/agent-eyes-core.js"></script><script src="/agent-orb-adapter.js"></script><script src="/agent-live-context-v1.js"></script><script src="/agent-eyes.js"></script><script src="/agent-motion-v1.js"></script><script>VP3LiveContext.bindActivity('aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa');</script>`);
});
await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));
const browser=await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
const mock=`export class Human{
 async load(options){if(options?.hand?.enabled&&window.failHandLoad)throw Error('Fixture model unavailable');}
 async detect(video,options){calls.push(options);window.activeDetections=(window.activeDetections||0)+1;window.maxConcurrent=Math.max(window.maxConcurrent||0,activeDetections);
 try{if(options.hand?.enabled){if(window.handDelayMs)await new Promise(r=>setTimeout(r,handDelayMs));if(window.delayHands)await new Promise(r=>window.releaseHand=r);const c=window.handCenter,x=(1-c.x)*640,y=c.y*480;const p=Array.from({length:21},(_,i)=>[x+(i%4-2)*8,y+(Math.floor(i/4)-2)*8,0]);p[0]=[x,y+65,0];p[9]=[x,y+5,0];p[5]=[x-30,y+5,0];p[17]=[x+30,y+5,0];p[4]=[x-window.handRatio*30,y,0];p[8]=[x+window.handRatio*30,y,0];return {hand:window.noHand?[]:[{score:.99,keypoints:p}]};}return {face:[{box:[100,100,100,100]}],object:[]};}
 finally{window.activeDetections--;}}
}`;
let checks=0;const pass=name=>{checks++;console.log('PASS '+name);};
try{
 const page=await browser.newPage({viewport:{width:1200,height:1000}}),errors=[];page.on('pageerror',e=>errors.push(e.message));
 await page.route('https://cdn.jsdelivr.net/**',route=>route.fulfill({contentType:'text/javascript',body:readyHumanFixture(mock)}));
 const origin=`http://127.0.0.1:${server.address().port}`;
 const open=async(owner=1)=>{await page.goto(origin+'/?owner='+owner);await page.waitForFunction(()=>window.VP3AgentMotion&&window.VP3AgentEyes);await page.evaluate(()=>VP3AgentEyes.toggle());await page.getByRole('tab',{name:'Pinch navigation'}).click();await page.locator('[data-motion-mappings] summary').click();await page.waitForFunction(()=>document.querySelectorAll('[data-gesture-trigger]').length===6);};
 const ready=async()=>{await page.evaluate(()=>VP3AgentEyes.start());await page.locator('[data-motion-enabled]').check();await page.waitForFunction(()=>VP3AgentMotion.diagnostics().metrics?.inferred>=5);};
 const mode=async value=>{await page.locator('[data-gesture-mode]').selectOption(value);await page.waitForFunction(v=>VP3AgentMotion.diagnostics().gesture_actions.mode===v,value);};
 // Frame counts alone do not prove a debounced pose: runner delays can reset
 // ownership, and three 30 fps observations can span less than its 80 ms debounce.
 // Wait for the real recognizer's rendered pose before advancing the fake hand.
 const fresh=async()=>{const n=await page.evaluate(()=>{handCenter={x:.15,y:.2};handRatio=.8;return VP3AgentMotion.diagnostics().metrics.inferred;});await page.waitForFunction(n=>VP3AgentMotion.diagnostics().metrics.inferred>=n+5&&document.querySelector('[data-motion-status]').textContent.endsWith(' open.'),n);};
 // Use the actual debounced pointer after an accepted inference. Holding three
 // more 70 ms frames can exceed the unchanged 400 ms tap limit on CI.
 const pose=async ratio=>{const before=await page.evaluate(ratio=>{handRatio=ratio;return {inferred:VP3AgentMotion.diagnostics().metrics.inferred,pinched:ratio<.28};},ratio);await page.waitForFunction(before=>VP3AgentMotion.diagnostics().metrics.inferred>before.inferred&&document.querySelector('.vp3-motion-pointer')?.dataset.pinched===String(before.pinched),before);};
 const double=async()=>{await fresh();await pose(.05);await pose(.8);await pose(.05);await pose(.8);};
 await open();assert.equal(await page.evaluate(()=>acquisitions),0);assert.equal(await page.locator('[data-gesture-mode]').inputValue(),'off');assert.equal(await page.locator('[data-gesture-trigger=doublepinch]').inputValue(),'focus_chat');
 await page.locator('[data-gesture-mode]').selectOption('active');await page.waitForFunction(()=>document.querySelector('[data-gesture-mode]').value==='off');assert.equal(await page.evaluate(()=>acquisitions),0);
 pass('opening preferences or selecting activation cannot start a camera');
 await ready();await page.locator('#chatInput').fill('Keep this draft');await mode('preview');await page.locator('[data-gesture-mode]').focus();await double();
 await page.waitForFunction(()=>VP3AgentMotion.diagnostics().gesture_actions.last?.gesture==='doublepinch');
 assert.equal(await page.evaluate(()=>VP3AgentMotion.diagnostics().gesture_actions.last.result),'preview');assert.equal(await page.locator('#chatInput').inputValue(),'Keep this draft');
 assert.equal(await page.evaluate(()=>document.activeElement===document.getElementById('chatInput')),false);
 pass('real double pinch previews the mapping and preserves the Chat draft');
 await mode('active');await page.evaluate(()=>handDelayMs=70);await double();await page.waitForFunction(()=>document.activeElement===document.getElementById('chatInput'));await page.evaluate(()=>handDelayMs=0);
 assert.equal(await page.locator('#chatInput').inputValue(),'Keep this draft');assert.equal(await page.evaluate(()=>acquisitions),1);assert.equal(requests.filter(r=>r.action==='save').length,0);
 pass('active camera recognition focuses the existing Chat without sending or saving');
 await page.evaluate(()=>{window.agentStops=0;VP3_ORB_ADAPTER.stop=()=>agentStops++;});
 await page.locator('[data-gesture-trigger=hold]').selectOption('open_examples');await fresh();
 await page.evaluate(async()=>{handRatio=.05;await new Promise(r=>setTimeout(r,3350));handRatio=.8;});
 await page.waitForFunction(()=>document.querySelector('[data-motion-training]').open);
 assert.equal(await page.evaluate(()=>VP3AgentMotion.diagnostics().gesture_actions.last.action),'open_examples');
 pass('a real three-second hold opens the chosen local control');
 // Public coarse observations remain context only, even with active mappings.
 await page.evaluate(()=>{window.dispatchEvent(new CustomEvent('vp3:motion-gesture',{detail:{type:'hold',kind:'hold',source:'camera',action:'stop_agent'}}));});
 assert.equal(await page.evaluate(()=>agentStops),0);pass('public motion events cannot dispatch mapped actions');
 await page.locator('[data-gesture-trigger=doublepinch]').selectOption('stop_agent');
 await page.locator('[data-motion-label]').fill('Training');await page.locator('[data-motion-consent]').check();await page.locator('[data-motion-record]').click();
 await double();assert.equal(await page.evaluate(()=>agentStops),0);assert.equal(await page.evaluate(()=>VP3AgentMotion.diagnostics().state),'recording');
 await page.locator('[data-motion-discard]').click();pass('global actions remain blocked during personal recording');
 await mode('active');await double();await page.waitForFunction(()=>agentStops===1);assert.equal(await page.evaluate(()=>acquisitions),1);
 pass('the configured Stop Agent control runs once on the existing camera');
 // Target capture owns the entire double pinch; no extra global stop occurs.
 await page.locator('[data-gesture-control=open_examples]').scrollIntoViewIfNeeded();const box=await page.locator('[data-gesture-control=open_examples]').boundingBox();
 await page.evaluate(({x,y})=>{handCenter={x:x/innerWidth,y:y/innerHeight};handRatio=.8;},{x:box.x+box.width/2,y:box.y+box.height/2});await page.waitForTimeout(1200);
 await pose(.05);await pose(.8);await pose(.05);await pose(.8);
 assert.equal(await page.evaluate(()=>agentStops),1);assert.equal(await page.evaluate(()=>VP3AgentMotion.diagnostics().gesture_actions.last.action),'open_examples');
 pass('point-and-select never also invokes an empty-space global mapping');
 await page.evaluate(()=>{focused=false;window.dispatchEvent(new Event('blur'));});
 assert.equal(await page.evaluate(()=>VP3AgentMotion.diagnostics().gesture_actions.mode),'off');assert.equal(await page.locator('[data-motion-enabled]').isChecked(),false);
 await page.evaluate(()=>focused=true);await page.locator('[data-motion-enabled]').check();await page.waitForFunction(()=>VP3AgentMotion.diagnostics().metrics?.inferred>2);
 assert.equal(await page.locator('[data-gesture-mode]').inputValue(),'off');pass('focus loss revokes activation and enabling Pinch does not rearm it');
 await mode('active');await fresh();await page.evaluate(()=>{delayHands=true;});await page.waitForFunction(()=>typeof releaseHand==='function');
 await page.evaluate(()=>{cid=43;window.dispatchEvent(new Event('stonefellow:chat-context-changing'));delayHands=false;releaseHand();});await page.waitForTimeout(250);
 assert.equal(await page.evaluate(()=>agentStops),1);assert.equal(await page.evaluate(()=>camera.getTracks().every(t=>t.readyState==='ended')),true);assert.equal(await page.evaluate(()=>VP3AgentMotion.diagnostics().gesture_actions.last),null);
 pass('Chat navigation clears old receipts and fences a late inference');
 await open();assert.equal(await page.locator('[data-gesture-trigger=doublepinch]').inputValue(),'stop_agent');assert.equal(await page.locator('[data-gesture-mode]').inputValue(),'off');assert.equal(await page.evaluate(()=>acquisitions),0);
 await open(2);assert.equal(await page.locator('[data-gesture-trigger=doublepinch]').inputValue(),'focus_chat');
 await page.evaluate(()=>localStorage.setItem('vp3-gesture-actions-v1:2:7','{broken'));await open(2);assert.equal(await page.locator('[data-gesture-trigger=doublepinch]').inputValue(),'focus_chat');
 await page.evaluate(()=>localStorage.setItem('vp3-gesture-actions-v1:2:7',JSON.stringify({doublepinch:'send_chat',hold:'constructor',unknown:'stop_camera'})));await open(2);assert.equal(await page.locator('[data-gesture-trigger=doublepinch]').inputValue(),'focus_chat');
 pass('saved mappings are owner/Agent scoped, validated and restored with activation off');
 await page.evaluate(()=>{Storage.prototype.setItem=()=>{throw Error('Storage blocked');};});await page.locator('[data-gesture-trigger=hold]').selectOption('pause_pinch');assert.match(await page.locator('[data-gesture-status]').innerText(),/browser storage is unavailable/);
 await page.locator('[data-gesture-reset]').click();assert.equal(await page.locator('[data-gesture-trigger=hold]').inputValue(),'stop_agent');
 pass('blocked browser storage retains usable local preferences and Reset');
 const bare=async()=>{await page.goto(origin);await page.waitForFunction(()=>window.VP3AgentMotion&&window.VP3AgentEyes);await page.evaluate(()=>VP3AgentEyes.toggle());await page.getByRole('tab',{name:'Pinch navigation'}).click();await page.locator('[data-motion-mappings] summary').click();};
 const reopen=async()=>{await page.locator('[data-motion-mappings] summary').click();await page.locator('[data-motion-mappings] summary').click();await page.waitForFunction(()=>document.querySelectorAll('[data-gesture-trigger]').length===6);};
 for(const asset of ['modules/agent-motion-v1.js','modules/pinch/v1.7.0/hand-poses.js']){
  const pattern='**/'+asset+'*';let blocked=true;
  await page.route(pattern,route=>{if(blocked){blocked=false;return route.abort('failed');}return route.continue();});
  await bare();await page.waitForFunction(()=>document.querySelector('[data-gesture-status]').textContent.includes('could not load'));
  await reopen();assert.equal(await page.evaluate(()=>acquisitions),0);assert.equal(await page.locator('[data-gesture-mode]').inputValue(),'off');await page.unroute(pattern);
 }
 pass('blocked root and dependency ESM downloads recover by reopening, without refresh or sensors');
 let releaseModule,holding=true;const pattern='**/modules/agent-motion-v1.js*';
 await page.route(pattern,async route=>{if(holding)await new Promise(r=>releaseModule=r);return route.continue();});
 await page.goto(origin);await page.waitForFunction(()=>window.VP3AgentMotion);await page.clock.install();await page.evaluate(()=>VP3AgentEyes.toggle());await page.getByRole('tab',{name:'Pinch navigation'}).click();await page.locator('[data-motion-mappings] summary').click();
 while(!releaseModule)await new Promise(r=>setTimeout(r,10));await page.clock.runFor(15010);
 await page.waitForFunction(()=>document.querySelector('[data-gesture-status]').textContent.includes('could not load'));
 holding=false;releaseModule();await page.clock.resume();await reopen();await page.unroute(pattern);
 assert.equal(await page.evaluate(()=>acquisitions),0);pass('a timed-out optional runtime ignores late completion and supports a fresh manual retry');
 for(const [name,width,height] of [['desktop',1366,900],['mobile',360,800],['narrow',320,700]]){
  await page.setViewportSize({width,height});await page.locator('[data-gesture-mode]').scrollIntoViewIfNeeded();const layout=await page.locator('.vp3-eyes-panel').evaluate(e=>({scroll:e.scrollWidth,client:e.clientWidth}));assert.ok(layout.scroll<=layout.client+1);
  fs.mkdirSync('/tmp/vp3-motion-qa',{recursive:true});await page.screenshot({path:`/tmp/vp3-motion-qa/gesture-actions-${name}.png`});
 }
 assert.deepEqual(errors,[]);pass('desktop, 360px and 320px mapping controls fit and report no page errors');
 console.log(`AGENT_GESTURE_ACTIONS_BROWSER_V1=PASS (${checks} cases)`);
}finally{await browser.close();await new Promise(resolve=>server.close(resolve));}
