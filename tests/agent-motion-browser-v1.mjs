import {readyHumanFixture} from './helpers/human-ready-fixture-v1.mjs';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import http from 'node:http';
import path from 'node:path';
import { chromium } from 'playwright';
const samples=new Map(),requests=[];let loseSave=true,listDelayMs=0;
const allowed=new Set(['agent-eyes-core.js','agent-orb-adapter.js','agent-eyes.js','agent-live-context-v1.js','agent-motion-v1.js','agent-orb.css','agent-motion-v1.css',
 'modules/agent-motion-v1.js','modules/pinch/v1.7.0/gesture-engine.js','modules/pinch/v1.7.0/hand-actions.js','modules/pinch/v1.7.0/hand-poses.js','modules/pinch/v1.7.0/hand-swipes.js']);
const server=http.createServer((req,res)=>{
 const name=new URL(req.url,'http://fixture').pathname.slice(1);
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
   if(body.action==='list'){const payload=JSON.stringify({ok:true,samples:[...samples].filter(([id])=>id.startsWith(scope)).map(([,s])=>({sample_id:s.sample_id,label:s.label,created_at:1}))});if(listDelayMs)setTimeout(()=>res.end(payload),listDelayMs);else res.end(payload);return;}
   if(body.action==='get'){res.end(JSON.stringify({ok:true,sample:samples.get(scope+body.sample_id)}));return;}
   if(body.action==='delete'){samples.delete(scope+body.sample_id);res.end(JSON.stringify({ok:true,deleted:true}));return;}
  });return;
 }
 res.setHeader('Content-Type','text/html');res.end(`<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/agent-orb.css"><link rel="stylesheet" href="/agent-motion-v1.css"><form id="chatForm"><textarea id="chatInput"></textarea></form><script>
 window.STONEFELLOW_NOTIFICATION_CENTER={};window.StonefellowPremiumVoiceV122={};window.focused=true;Object.defineProperty(document,'hasFocus',{value:()=>focused});window.cid=42;window.handRatio=.8;window.handCenter={x:.5,y:.4};window.calls=[];window.acquisitions=0;
 window.STONEFELLOW_CHAT={userId:1,agentId:7,csrf:'fixture',workingAttentionBinding:'motion-fixture'};
 window.STONEFELLOW_CHAT_CONTINUITY_V87={isReady:()=>true,isRestoring:()=>false,conversationId:()=>cid,agentId:()=>7};window.STONEFELLOW_CHAT_CONTINUITY=window.STONEFELLOW_CHAT_CONTINUITY_V87;
 window.VP3_ORB_CONFIG={ownerKey:'1',agentId:7,participantsEndpoint:'/participants',eyesEndpoint:'/eyes',motionTrainingEndpoint:'/motion',csrf:'fixture',workingAttentionBinding:'motion-fixture'};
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
 const page=await browser.newPage({viewport:{width:1100,height:1100}}),errors=[];page.on('pageerror',e=>errors.push(e.message));
 await page.route('https://cdn.jsdelivr.net/**',route=>route.fulfill({contentType:'text/javascript',body:readyHumanFixture(mock)}));
 await page.goto(`http://127.0.0.1:${server.address().port}`);await page.waitForFunction(()=>window.VP3AgentEyes&&window.VP3AgentMotion);
 await page.evaluate(()=>VP3AgentEyes.toggle());await page.getByRole('tab',{name:'Pinch navigation'}).click();assert.equal(await page.evaluate(()=>acquisitions),0);assert.equal(await page.locator('[data-motion-enabled]').isChecked(),false);
 await page.locator('[data-motion-enabled]').click();await page.waitForFunction(()=>!document.querySelector('[data-motion-enabled]').checked);assert.equal(await page.evaluate(()=>acquisitions),0);
 pass('initial load and enabling without a camera never request a sensor');
 await page.evaluate(()=>VP3AgentEyes.start());await page.locator('[data-motion-enabled]').check();
 await page.waitForFunction(()=>calls.some(c=>c.hand?.enabled));assert.equal(await page.evaluate(()=>acquisitions),1);assert.equal(await page.evaluate(()=>lastOptions.audio),false);
 await page.waitForTimeout(1100);assert.ok(await page.evaluate(()=>calls.filter(c=>c.hand?.enabled).length>1));
 assert.ok(await page.evaluate(()=>calls.some(c=>c.face?.enabled===true&&c.hand?.enabled===false)));
 assert.equal(await page.evaluate(()=>maxConcurrent),1);
 pass('Pinch inference shares the existing video and serialized detector; face scans restore their own options');
 const shared=await page.evaluate(async()=>{
   const api=VP3AgentEyes,id=api.motionSource().capture_id,c=new AbortController();
   const same=await api.detectBodyFrame(id,c.signal,v=>v.srcObject===camera&&!window.activeDetections);
   const stale=await api.detectBodyFrame('old-session',c.signal,()=>false);
   c.abort();
   const cancelled=await api.detectBodyFrame(id,c.signal,()=>false);
   return {same,stale,cancelled,acquisitions};
 });
 assert.deepEqual(shared,{same:true,stale:null,cancelled:null,acquisitions:1});
 pass('DDD shares the authorized video and rejects stale or cancelled body work');
 await page.waitForFunction(()=>VP3AgentMotion.diagnostics().metrics?.inferred>=3);
 const runtime=await page.evaluate(()=>VP3AgentMotion.diagnostics());
 assert.equal(runtime.runtime_version,'pacing-metrics-v1');assert.equal(runtime.pinch_version,'1.7.0');
 assert.ok(runtime.target_fps>0&&runtime.target_fps<=30);assert.ok(runtime.metrics.effective_fps>0);
 assert.ok(runtime.metrics.inference_p95_ms>=0&&runtime.metrics.queue_p95_ms>=0);
 assert.doesNotMatch(JSON.stringify(runtime),/landmarks|keypoints|sample_id|owner_user_id/);
 pass('live runtime diagnostics report bounded numeric throughput and separate detector/queue timing');
 const frozen=await page.evaluate(async()=>{
   const video=document.querySelector('.vp3-eyes-camera video'),time=video.currentTime;
   Object.defineProperty(video,'currentTime',{configurable:true,get:()=>time});
   try{await new Promise(r=>setTimeout(r,80));const first=VP3AgentMotion.diagnostics().metrics;
     await new Promise(r=>setTimeout(r,120));const second=VP3AgentMotion.diagnostics().metrics;
     return {first,second,enabled:VP3AgentMotion.diagnostics().enabled};
   }finally{delete video.currentTime;}
 });
 assert.equal(frozen.first.inferred,frozen.second.inferred);assert.ok(frozen.second.repeated>frozen.first.repeated);assert.equal(frozen.enabled,true);
 pass('repeated decoded frames skip inference without pretending the hand disappeared');
 // Runner delays can extend the pause past the ownership reset threshold.
 // Establish fresh open-hand evidence before starting a new known pinch.
 const resumed=await page.evaluate(()=>{handRatio=.8;return VP3AgentMotion.diagnostics().metrics.inferred;});
 await page.waitForFunction(min=>VP3AgentMotion.diagnostics().metrics.inferred>=min,resumed+5);
 await page.evaluate(()=>handRatio=.05);await page.waitForFunction(()=>VP3LiveContext.snapshot()?.eyes?.motion?.kind==='hold');
 const observation=await page.evaluate(()=>VP3LiveContext.snapshot().eyes.motion);assert.deepEqual(Object.keys(observation).sort(),['kind','observed_at']);
 await page.evaluate(()=>handRatio=.8);await page.waitForTimeout(250);pass('real recognition supplies a bounded gesture to the canonical Chat context without hand frames or identity claims');
 await page.locator('[data-motion-training] summary').click();await page.locator('[data-motion-label]').fill('Pinch and release');await page.locator('[data-motion-consent]').check();
 // Real Pinch recognizers consume the fake detector output, rather than a
 // synthetic gesture event or a test-only button callback.
 await page.locator('[data-motion-record]').scrollIntoViewIfNeeded();const box=await page.locator('[data-motion-record]').boundingBox();
 await page.evaluate(({x,y})=>{handCenter={x:x/innerWidth,y:y/innerHeight};handRatio=.8;},{x:box.x+box.width/2,y:box.y+box.height/2});
 await page.waitForTimeout(350);await page.evaluate(()=>handRatio=.05);await page.waitForTimeout(350);await page.evaluate(()=>handRatio=.8);
 await page.waitForFunction(()=>VP3AgentMotion.diagnostics().state==='recording');
 pass('a camera-derived pinch/release activates the allowlisted Record button');
 await page.evaluate(()=>{handCenter={x:.5,y:.4};});await page.waitForTimeout(2500);await page.locator('[data-motion-stop]').click();
 assert.equal(await page.evaluate(()=>VP3AgentMotion.diagnostics().state),'review');assert.equal(requests.length,0);assert.equal(await page.locator('canvas[data-motion-preview]').isVisible(),true);
 assert.ok(await page.locator('canvas[data-motion-preview]').evaluate(c=>c.getContext('2d').getImageData(0,0,c.width,c.height).data.some(n=>n>0)));
 pass('capture produces a skeleton review without uploading camera frames or auto-saving');
 await page.locator('[data-motion-save]').click();await page.waitForFunction(()=>document.querySelector('[data-motion-review]').textContent.includes('remains available'));
 assert.equal(await page.evaluate(()=>VP3AgentMotion.diagnostics().state),'review');assert.equal(samples.size,1);
 await page.locator('[data-motion-save]').click();await page.waitForFunction(()=>document.querySelector('[data-motion-review]').textContent.includes('saved privately'));
 assert.equal(samples.size,1);assert.equal(requests.filter(r=>r.action==='save')[0].sample.sample_id,requests.filter(r=>r.action==='save')[1].sample.sample_id);
 const saved=requests.find(r=>r.action==='save');assert.equal(saved.conversation_id,42);assert.equal(saved.agent_id,7);assert.equal(saved.csrf_token,'fixture');assert.equal(saved.sample.topology,'hand21');assert.equal(saved.sample.frames[0].points.length,21);
 assert.deepEqual(Object.keys(saved.sample).sort(),['contract','sample_id','label','source','topology','coordinates','image_aspect','extractor','consent','frames'].sort());
 pass('an interrupted save keeps review data and retries one scoped sample id');
 // Prove list readiness with a response slower than the old 150 ms assumption.
 listDelayMs=250;await page.locator('[data-motion-refresh]').dblclick({delay:0});
 await page.getByRole('button',{name:'Review',exact:true}).waitFor({state:'visible'});
 assert.equal(await page.getByRole('button',{name:'Review',exact:true}).count(),1);
 listDelayMs=0;
 pass('rapid inbox refreshes render one current set of examples');
 await page.getByRole('button',{name:'Review',exact:true}).click();await page.waitForFunction(()=>VP3AgentMotion.diagnostics().state==='review');
 assert.equal(await page.locator('[data-motion-save]').isDisabled(),true);await page.locator('[data-motion-replay]').click();await page.waitForTimeout(200);
 await page.getByRole('button',{name:'Delete',exact:true}).click();await page.waitForFunction(()=>document.querySelector('[data-motion-inbox]').textContent.includes('No saved'));assert.equal(samples.size,0);
 pass('personal inbox can reload, replay and delete actual examples; loaded data requires renewed consent to save');
 await page.locator('[data-motion-consent]').check();await page.locator('[data-motion-record]').click();await page.waitForTimeout(400);
 await page.evaluate(()=>{focused=false;window.dispatchEvent(new Event('blur'));});
 assert.equal(await page.evaluate(()=>VP3AgentMotion.diagnostics().state),'idle');assert.equal(await page.locator('[data-motion-enabled]').isChecked(),false);assert.equal(await page.locator('[data-motion-save]').isDisabled(),true);
 assert.equal(await page.locator('[data-motion-consent]').isChecked(),false);
 pass('losing focus discards unfinished capture and releases gesture ownership');
 await page.evaluate(()=>{focused=true;});await page.locator('[data-motion-enabled]').check();await page.waitForTimeout(250);
 await page.locator('[data-motion-consent]').check();
 await page.locator('[data-motion-record]').click();await page.waitForTimeout(500);await page.evaluate(()=>{cid=43;window.dispatchEvent(new Event('stonefellow:chat-context-changing'));});
 assert.equal(await page.evaluate(()=>VP3AgentMotion.diagnostics().enabled),false);assert.equal(await page.evaluate(()=>VP3AgentEyes.isActive()),false);
 assert.equal(await page.evaluate(()=>camera.getTracks().every(t=>t.readyState==='ended')),true);
 pass('Chat navigation stops capture and the borrowed camera without replaying a sample into another conversation');
 await page.evaluate(()=>{cid=42;});await page.evaluate(()=>VP3AgentEyes.start());await page.locator('[data-motion-enabled]').check();await page.waitForTimeout(150);
 await page.evaluate(()=>{delayHands=true;});await page.waitForFunction(()=>typeof releaseHand==='function');
 await page.evaluate(()=>{VP3AgentEyes.stop();delayHands=false;releaseHand();});await page.waitForTimeout(250);
 assert.equal(await page.evaluate(()=>VP3AgentMotion.observation()),null);assert.equal(await page.locator('.vp3-motion-pointer').isHidden(),true);
 pass('late hand inference cannot revive a stopped camera, gesture or training capture');
 await page.evaluate(()=>VP3AgentEyes.start());await page.evaluate(()=>handDelayMs=650);await page.locator('[data-motion-enabled]').check();
 await page.waitForFunction(()=>VP3AgentMotion.diagnostics().pause_reason==='slow_inference');
 assert.equal(await page.evaluate(()=>VP3AgentMotion.diagnostics().metrics.stale),1);assert.equal(await page.evaluate(()=>VP3AgentEyes.isActive()),true);
 await page.evaluate(()=>handDelayMs=0);
 pass('slow inference is rejected with an explicit diagnostic while the shared camera remains available');
 await page.locator('[data-motion-enabled]').check();await page.waitForFunction(()=>VP3AgentMotion.diagnostics().metrics.inferred>0);
 await page.evaluate(()=>{const video=document.querySelector('.vp3-eyes-camera video'),time=video.currentTime;Object.defineProperty(video,'currentTime',{configurable:true,get:()=>time});});
 await page.waitForFunction(()=>VP3AgentMotion.diagnostics().pause_reason==='camera_stalled');
 assert.equal(await page.evaluate(()=>VP3AgentMotion.diagnostics().enabled),false);assert.equal(await page.evaluate(()=>VP3AgentMotion.observation()),null);
 await page.evaluate(()=>{delete document.querySelector('.vp3-eyes-camera video').currentTime;return VP3AgentEyes.stop();});
 pass('a stalled camera clears gesture ownership and reports missing fresh frames');
 await page.reload();await page.waitForFunction(()=>window.VP3AgentMotion);await page.evaluate(()=>{failHandLoad=true;return VP3AgentEyes.start();});
 await page.evaluate(()=>VP3AgentEyes.toggle());await page.getByRole('tab',{name:'Pinch navigation'}).click();await page.locator('[data-motion-enabled]').check();
 await page.waitForFunction(()=>VP3AgentMotion.diagnostics().pause_reason==='model_load_failed');
 assert.equal(await page.evaluate(()=>VP3AgentEyes.diagnostics().motion_model),'failed');assert.equal(await page.evaluate(()=>acquisitions),1);
 await page.evaluate(()=>failHandLoad=false);await page.locator('[data-motion-enabled]').check();
 await page.waitForFunction(()=>VP3AgentMotion.diagnostics().metrics.inferred>0);
 assert.equal(await page.evaluate(()=>VP3AgentEyes.diagnostics().motion_model),'ready');assert.equal(await page.evaluate(()=>acquisitions),1);
 await page.evaluate(()=>VP3AgentEyes.stop());
 pass('a failed hand-model load can be retried explicitly using the same camera');
 await page.setViewportSize({width:390,height:844});await page.evaluate(()=>VP3AgentEyes.toggle());
 if(await page.locator('.vp3-eyes-panel').isHidden())await page.evaluate(()=>VP3AgentEyes.toggle());
 await page.getByRole('tab',{name:'Pinch navigation'}).click();
 await page.locator('[data-motion-training]').evaluate(e=>e.open=true);await page.locator('[data-motion-label]').scrollIntoViewIfNeeded();
 const layout=await page.locator('.vp3-eyes-panel').evaluate(e=>({width:e.getBoundingClientRect().width,scroll:e.scrollWidth,client:e.clientWidth}));
 assert.ok(layout.width<=390);assert.ok(layout.scroll<=layout.client+1);
 fs.mkdirSync('/tmp/vp3-motion-qa',{recursive:true});await page.screenshot({path:'/tmp/vp3-motion-qa/mobile.png'});
 await page.setViewportSize({width:1100,height:1100});await page.screenshot({path:'/tmp/vp3-motion-qa/desktop.png'});
 assert.deepEqual(errors,[]);pass('desktop and phone layouts fit their panel without horizontal overflow or browser errors');
 console.log(`AGENT_MOTION_BROWSER_V1=PASS (${checks} cases)`);
}finally{await browser.close();await new Promise(resolve=>server.close(resolve));}
