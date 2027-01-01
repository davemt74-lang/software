import assert from 'node:assert/strict';
import fs from 'node:fs';
import http from 'node:http';
import { chromium } from 'playwright';

const runtime='https://cdn.jsdelivr.net/npm/@vladmandic/human@3.3.6/dist/human.esm.js';
const models='https://cdn.jsdelivr.net/npm/@vladmandic/human@3.3.6/models/';
const files=new Set(['agent-eyes.js','agent-eyes-core.js','agent-orb-adapter.js','agent-live-context-v1.js','agent-orb.css','agent-motion-v1.js','agent-motion-v1.css',
 'modules/agent-motion-v1.js','modules/pinch/v1.7.0/gesture-engine.js','modules/pinch/v1.7.0/hand-actions.js','modules/pinch/v1.7.0/hand-poses.js','modules/pinch/v1.7.0/hand-swipes.js']);
const server=http.createServer((req,res)=>{
 const url=new URL(req.url,'http://fixture'),name=url.pathname.slice(1);
 if(files.has(name)){res.setHeader('Content-Type',name.endsWith('.css')?'text/css':'text/javascript');return res.end(fs.readFileSync(name));}
 if(name==='eyes'||name==='participants'){res.setHeader('Content-Type','application/json');return res.end('{"ok":true,"profiles":[]}');}
 res.setHeader('Content-Type','text/html');res.end(`<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/agent-orb.css"><link rel="stylesheet" href="/agent-motion-v1.css"><form id="chatForm"><textarea id="chatInput"></textarea></form><script>
 window.fault=${JSON.stringify(url.searchParams.get('fault')||'')};window.focused=true;Object.defineProperty(document,'hasFocus',{value:()=>focused});window.cid=42;window.agent=7;
 window.loads=[];window.configs=[];window.activeLoads=0;window.maxActiveLoads=0;window.modelFetchAborts=0;window.inits=0;window.resets=0;window.detects=0;window.acquisitions=0;window.streams=[];window.presence=[];
 const nativeFetch=window.fetch;window.fetch=function(input,init){if(String(input).startsWith('${models}'))init?.signal?.addEventListener('abort',()=>modelFetchAborts++,{once:true});return nativeFetch.call(this,input,init);};
 window.STONEFELLOW_NOTIFICATION_CENTER={};window.StonefellowPremiumVoiceV122={};
 window.STONEFELLOW_CHAT={userId:1,agentId:7,csrf:'fixture',workingAttentionBinding:'fixture'};
 window.restoring=false;window.STONEFELLOW_CHAT_CONTINUITY_V87={isReady:()=>!restoring,isRestoring:()=>restoring,isInitialRestorePending:()=>restoring,conversationId:()=>cid,agentId:()=>agent};window.STONEFELLOW_CHAT_CONTINUITY=STONEFELLOW_CHAT_CONTINUITY_V87;
 window.VP3_ORB_CONFIG={ownerKey:'1',agentId:7,participantsEndpoint:'/participants',eyesEndpoint:'/eyes',motionTrainingEndpoint:'/motion',csrf:'fixture',workingAttentionBinding:'fixture'};
 window.addEventListener('vp3:participant-presence',e=>presence.push(e.detail));
 const nativePlay=HTMLMediaElement.prototype.play;HTMLMediaElement.prototype.play=function(){if(fault==='play_delay')return new Promise(r=>window.releasePlay=()=>nativePlay.call(this).then(r));return nativePlay.call(this);};
 Object.defineProperty(navigator,'mediaDevices',{value:{getUserMedia:async()=>{
  acquisitions++;if(fault==='permission_denied')throw new DOMException('PRIVATE_PERMISSION_CANARY','NotAllowedError');
  if(fault==='permission_delay')await new Promise(r=>window.releaseCamera=r);
  const c=document.createElement('canvas');c.width=640;c.height=480;c.getContext('2d').fillRect(0,0,640,480);
  const s=c.captureStream(30);streams.push(s);return s;
 }}});
 </script><script src="/agent-eyes-core.js"></script><script src="/agent-orb-adapter.js"></script><script src="/agent-live-context-v1.js"></script><script src="/agent-eyes.js"></script><script src="/agent-motion-v1.js"></script>`);
});
const mock=`export class Human{
 constructor(config){configs.push(config);this.version=fault==='wrong_version'?'9.9.9':'3.3.6';this.config=config;this.ready={};this.graphs={};this.tf={getBackend:()=>window.fault==='wrong_backend'?'cpu':'webgl'};
 this.models={models:this.graphs,stats:()=>({modelStats:Object.keys(this.graphs).map(name=>({name:name==='handskeleton'?'handlandmark-lite':name,loaded:this.ready[name]===true}))}),loaded:()=>Object.keys(this.graphs)};if(fault==='missing_stats')delete this.models.stats;}
 async init(){inits++;if(fault==='backend_fail')throw Error('PRIVATE_BACKEND_CANARY');}
 reset(){resets++;this.ready={};this.graphs={};this.models.models=this.graphs;}
 async load(options){const hand=options?.hand?.enabled===true;loads.push(hand?'hands':'participants');activeLoads++;maxActiveLoads=Math.max(maxActiveLoads,activeLoads);try{
  if(!hand&&fault==='face_throw')throw Error('PRIVATE_MODEL_CANARY');
  if(!hand&&fault==='face_delay')await new Promise(r=>window.releaseFace=r);
  const names=hand?['handtrack','handskeleton']:['blazeface','facemesh','faceres'];
  for(const name of names){const asset=name==='handskeleton'?'handlandmark-lite':name;
   const response=await fetch('${models}'+asset+(fault==='binary_models'?'.bin':'.json'));
   this.graphs[name]={dispose(){}};this.ready[name]=response.ok&&!(fault==='face_silent'&&name==='facemesh')&&!(fault==='hand_silent'&&hand);
  }
 }finally{activeLoads--;}}
 async detect(){detects++;if(fault==='inference_delay')await new Promise(resolve=>{if(detects===1)window.releaseFirstInference=resolve;else window.releaseNextInference=resolve;});if(fault==='inference_throw')throw Error('PRIVATE_INFERENCE_CANARY');if(fault==='inference_fail')return {face:[],error:'PRIVATE_INFERENCE_CANARY'};return {face:[],hand:[],object:[]};}
}`;
await new Promise(r=>server.listen(0,'127.0.0.1',r));
const browser=await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
let checks=0;const pass=name=>{checks++;console.log('PASS '+name);};
const base='http://127.0.0.1:'+server.address().port;
try{
 const page=await browser.newPage(),errors=[];page.on('pageerror',e=>errors.push(e.message));let blockRuntime=false,blockModel=false,holdModel=false,releaseModel,networkAsset='';
 await page.route('https://cdn.jsdelivr.net/**',async route=>{
  const url=route.request().url();
  if(url.includes('/dist/human.esm.js'))return blockRuntime?route.abort('failed'):route.fulfill({contentType:'text/javascript',body:mock});
  if(url.startsWith(models)){
   if(networkAsset&&url.endsWith('/'+networkAsset))return route.abort('failed');
   if(holdModel&&url.endsWith('/facemesh.json'))await new Promise(resolve=>releaseModel=resolve);
   return route.fulfill({status:blockModel&&url.endsWith('/facemesh.json')?404:200,contentType:'application/json',body:'{}'}).catch(()=>{});
  }
  return route.abort('failed');
 });
 const fresh=async fault=>{await page.goto(base+'/?fault='+encodeURIComponent(fault));await page.waitForFunction(()=>window.VP3AgentEyes&&window.VP3AgentMotion);await page.evaluate(()=>VP3AgentEyes.toggle());};
 const start=()=>page.evaluate(()=>VP3AgentEyes.start());
 const off=()=>page.evaluate(()=>!VP3AgentEyes.isActive());

 await fresh('');await page.evaluate(()=>VP3AgentEyes.start('ddd'));
 const ddd=await page.evaluate(()=>VP3AgentEyes.diagnostics().startup);
 assert.equal(ddd.origin,'ddd');assert.equal(ddd.recovery_result,'not_attempted');
 for(const key of ['runtime','backend','participant_models','camera','video','inference'])
  assert.ok(Number.isInteger(ddd.timings[key])&&ddd.timings[key]>=0,'startup timing for '+key);
 assert.equal(await page.evaluate(()=>acquisitions),1);
 pass('DDD launch records bounded stage timings and starts a single camera without a false retry');
 const {pairBrowser}=await import('./ddd-pair-r30.mjs');
 await pairBrowser(page,base);
 pass('DDD pair owns one camera, blocks solo and Pinch, requires two confirmations, discards snapshots and stops on account change');
 await fresh('face_throw');await start();assert.equal(await page.evaluate(()=>acquisitions),0);
 await page.evaluate(()=>fault='');await start();
 assert.equal(await page.evaluate(()=>loads.filter(x=>x==='participants').length),2,'Retry must explicitly reload participants after the first load failed');
 assert.equal(await off(),false);assert.equal(await page.evaluate(()=>acquisitions),1);pass('a rejected first model load retries successfully before acquiring one camera');
 assert.equal(await page.evaluate(()=>VP3AgentEyes.diagnostics().startup.recovery_result),'recovered');
 assert.equal(await page.evaluate(()=>VP3AgentEyes.diagnostics().startup.last_failure.stage),'participant_models');

 await fresh('face_throw');await start();await start();
 assert.equal(await page.evaluate(()=>VP3AgentEyes.diagnostics().startup.recovery_result),'failed');
 await page.evaluate(()=>{fault='face_delay';void VP3AgentEyes.start();});await page.waitForFunction(()=>typeof releaseFace==='function');
 assert.equal(await page.evaluate(()=>VP3AgentEyes.diagnostics().startup.recovery_result),'retrying');
 const meter=()=>page.locator('[data-eyes-progress]').evaluate(el=>[el.hidden,el.value,el.max]);
 assert.deepEqual(await meter(),[false,3,7]);
 await page.evaluate(()=>VP3AgentEyes.stop());
 assert.equal((await meter())[0],true);
 assert.equal(await page.evaluate(()=>VP3AgentEyes.diagnostics().startup.recovery_result),'cancelled');
 await page.evaluate(()=>{fault='';releaseFace();});await page.waitForTimeout(100);assert.equal(await page.evaluate(()=>acquisitions),0);
 await start();assert.equal(await page.evaluate(()=>VP3AgentEyes.diagnostics().startup.recovery_result),'recovered');
 pass('recovery diagnostics retain failure and distinguish retrying, failed, stopped and recovered results');

 await fresh('face_silent');await start();
 assert.equal(await page.evaluate(()=>acquisitions),0,'Resolved model loads with failed graph stats cannot open a camera');
 assert.equal(await page.evaluate(()=>VP3AgentEyes.diagnostics().startup.failure.asset),'facemesh.json');
 await page.evaluate(()=>fault='');await start();assert.equal(await off(),false);pass('silent provider model failures are detected and repaired by explicit Retry');
 assert.match(await page.locator('[data-eyes-startup-status]').innerText(),/ready/);
 assert.deepEqual(await meter(),[false,7,7]);
 assert.ok(await page.evaluate(()=>Number.isSafeInteger(VP3AgentEyes.diagnostics().startup.elapsed_ms)));

 await fresh('missing_stats');await start();assert.equal(await page.evaluate(()=>acquisitions),0);
 await page.evaluate(()=>fault='');await start();assert.equal(await off(),false);pass('missing provider readiness metadata cannot bypass model validation');

 await fresh('');await start();await page.evaluate(()=>VP3AgentEyes.stop());await start();
 assert.deepEqual(await page.evaluate(()=>loads),['participants']);assert.equal(await page.evaluate(()=>acquisitions),2);
 assert.equal(await page.evaluate(()=>streams.filter(s=>s.active).length),1);pass('a warm explicit restart reuses verified models and replaces its stopped camera stream');

 blockRuntime=true;await fresh('');await start();assert.equal(await page.evaluate(()=>acquisitions),0);
 assert.equal(await page.evaluate(()=>VP3AgentEyes.diagnostics().startup.failure.code),'runtime_unavailable');
 blockRuntime=false;await start();assert.equal(await off(),false);pass('a blocked runtime import recovers on Retry without page reload');

 blockModel=true;await fresh('');await start();assert.equal(await page.evaluate(()=>acquisitions),0);
 assert.equal(await page.evaluate(()=>VP3AgentEyes.diagnostics().startup.failure.asset),'facemesh.json');
 blockModel=false;await start();assert.equal(await off(),false);
 const recovered=await page.evaluate(()=>VP3AgentEyes.diagnostics().startup);
 assert.equal(recovered.last_failure.asset,'facemesh.json');assert.equal(recovered.last_failure.status,404);assert.equal(recovered.recovery_result,'recovered');
 pass('an HTTP model failure retains its safe asset/status and reports successful recovery');

 for(const asset of ['facemesh.json','facemesh.bin']){
  networkAsset=asset;await fresh(asset.endsWith('.bin')?'binary_models':'');await start();
  assert.equal(await page.evaluate(()=>acquisitions),0);assert.equal(await page.evaluate(()=>VP3AgentEyes.diagnostics().startup.failure.asset),asset);
  networkAsset='';await page.evaluate(()=>fault='');await start();assert.equal(await off(),false);
  assert.equal(await page.evaluate(()=>VP3AgentEyes.diagnostics().startup.last_failure.asset),asset);
 }pass('blocked graph and binary downloads preserve the actual failed asset through recovery');

 for(const fault of ['backend_fail','wrong_backend']){
  await fresh(fault);await start();assert.equal(await page.evaluate(()=>acquisitions),0);
  assert.equal(await page.evaluate(()=>VP3AgentEyes.diagnostics().startup.failure.stage),'backend');
  await page.evaluate(()=>fault='');await start();assert.equal(await off(),false);
 }pass('backend initialization failures and an unexpected backend are fenced before camera access');

 await fresh('wrong_version');await start();assert.equal(await page.evaluate(()=>acquisitions),0);
 assert.equal(await page.evaluate(()=>VP3AgentEyes.diagnostics().startup.failure.code),'runtime_version_mismatch');
 await page.evaluate(()=>fault='');await start();assert.equal(await off(),false);pass('an unexpected runtime version cannot acquire a camera and explicit Retry restores the pinned release');

 await fresh('face_delay');await page.evaluate(()=>void VP3AgentEyes.start());await page.waitForFunction(()=>typeof releaseFace==='function');
 assert.match(await page.locator('[data-eyes-startup-status]').innerText(),/Loading participant recognition models/);
 await page.evaluate(()=>VP3AgentEyes.stop());await page.evaluate(()=>{fault='';releaseFace();});await page.waitForTimeout(100);
 assert.equal(await page.evaluate(()=>acquisitions),0);assert.equal(await off(),true);await start();assert.equal(await off(),false);
 pass('Stop fences late model completion and a subsequent explicit Start succeeds');

 await fresh('face_delay');await page.evaluate(()=>void VP3AgentEyes.start());await page.waitForFunction(()=>typeof releaseFace==='function');
 await page.evaluate(()=>{cid=43;window.dispatchEvent(new Event('stonefellow:chat-context-changing'));fault='';releaseFace();});await page.waitForTimeout(100);
 assert.equal(await page.evaluate(()=>acquisitions),0);assert.equal(await off(),true);pass('Chat navigation fences a pending model load');

 await fresh('face_delay');await page.evaluate(()=>void VP3AgentEyes.start());await page.waitForFunction(()=>typeof releaseFace==='function');
 await page.evaluate(()=>{cid=43;fault='';releaseFace();});await page.waitForTimeout(100);
 assert.equal(await page.evaluate(()=>acquisitions),0);assert.equal(await off(),true);pass('a changed saved Chat is checked again even without a navigation event');

 await fresh('inference_delay');await page.evaluate(()=>{restoring=true;void VP3AgentEyes.start();});await page.waitForFunction(()=>typeof releaseFirstInference==='function');
 await page.evaluate(()=>{restoring=false;releaseFirstInference();});await page.waitForTimeout(100);
 assert.equal(await page.evaluate(()=>presence.some(row=>row.active)),false,'A frame inferred during initial restore cannot become evidence in the restored Chat');
 await page.waitForFunction(()=>typeof releaseNextInference==='function');
 await page.evaluate(()=>{fault='';releaseNextInference();});await page.waitForFunction(()=>presence.some(row=>row.active));
 assert.ok(await page.evaluate(()=>detects)>=2);pass('a saved Chat restored during first inference receives only a new detection after binding');

 await fresh('permission_denied');await start();assert.equal(await off(),true);
 assert.equal(await page.evaluate(()=>VP3AgentEyes.diagnostics().startup.failure.code),'camera_denied');
 await page.evaluate(()=>fault='');await start();assert.equal(await off(),false);pass('permission denial has a bounded public reason and an explicit retry');

 await fresh('permission_delay');await page.evaluate(()=>void VP3AgentEyes.start());await page.waitForFunction(()=>typeof releaseCamera==='function');
 assert.deepEqual(await meter(),[false,4,7]);
 await page.evaluate(()=>VP3AgentEyes.stop());await page.evaluate(()=>{fault='';releaseCamera();});await page.waitForTimeout(100);
 assert.equal(await page.evaluate(()=>streams.every(s=>s.getTracks().every(t=>t.readyState==='ended'))),true);assert.equal(await off(),true);
 await start();assert.equal(await page.evaluate(()=>streams.filter(s=>s.active).length),1);pass('late camera grants are released and retry leaves only one active stream');

 await fresh('inference_delay');await page.clock.install();
 await page.evaluate(()=>void VP3AgentEyes.start());await page.waitForFunction(()=>typeof releaseFirstInference==='function');
 await page.clock.runFor(15500);
 assert.equal(await page.evaluate(()=>VP3AgentEyes.diagnostics().startup.stage),'inference');
 assert.deepEqual(await meter(),[false,6,7]);
 await page.clock.runFor(19600);
 await page.waitForFunction(()=>VP3AgentEyes.diagnostics().startup.failure?.code==='stage_timeout');
 assert.equal(await off(),true);
 await page.evaluate(()=>fault='');await start();
 assert.equal(await page.evaluate(()=>VP3AgentEyes.diagnostics().startup.recovery_result),'recovered');
 assert.equal(await page.evaluate(()=>streams.filter(s=>s.active).length),1);
 await page.evaluate(()=>releaseFirstInference());await page.clock.runFor(5);
 assert.equal(await page.evaluate(()=>VP3AgentEyes.diagnostics().startup.state),'ready');
 assert.equal(await page.evaluate(()=>streams.filter(s=>s.active).length),1);
 await page.clock.resume();
 pass('a stuck first camera check cannot block a new engine or publish a late frame');
 await fresh('face_delay');await page.evaluate(()=>void VP3AgentEyes.start());await page.waitForFunction(()=>typeof releaseFace==='function');
 await page.clock.runFor(30010);await page.waitForFunction(()=>!document.querySelector('[data-eyes-start]').disabled);
 assert.equal(await page.evaluate(()=>VP3AgentEyes.diagnostics().startup.failure.code),'stage_timeout');assert.equal(await page.evaluate(()=>acquisitions),0);
 await page.evaluate(()=>void VP3AgentEyes.start());await page.waitForTimeout(30);
 assert.equal(await page.evaluate(()=>loads.length),1,'Retry waits for the actual outstanding operation');
 assert.equal(await page.evaluate(()=>acquisitions),0);
 await page.evaluate(()=>{fault='';releaseFace();});await page.clock.resume();await page.waitForFunction(()=>VP3AgentEyes.diagnostics().startup.state==='ready');
 assert.equal(await page.evaluate(()=>maxActiveLoads),1);assert.equal(await page.evaluate(()=>configs.at(-1).cacheModels),false);
 assert.equal(await page.evaluate(()=>configs.at(-1).modelBasePath),models);
 pass('timeout unlocks manual retry, serializes outstanding work and repairs models with the pinned fresh-network configuration');

 holdModel=true;await fresh('');await page.evaluate(()=>void VP3AgentEyes.start());
 await page.waitForFunction(()=>loads.length===1);while(!releaseModel)await new Promise(resolve=>setTimeout(resolve,20));
 await page.clock.runFor(30010);await page.waitForFunction(()=>VP3AgentEyes.diagnostics().startup.failure?.code==='stage_timeout');
 assert.ok(await page.evaluate(()=>modelFetchAborts)>0,'Owned in-flight model fetch receives an abort signal');
 holdModel=false;releaseModel();releaseModel=null;await page.clock.resume();await start();assert.equal(await off(),false);
 assert.equal(await page.evaluate(()=>maxActiveLoads),1);pass('a timed-out owned model fetch aborts and recovers without overlapping loads');

 await fresh('permission_delay');await page.evaluate(()=>void VP3AgentEyes.start());await page.waitForFunction(()=>typeof releaseCamera==='function');
 await page.clock.runFor(30010);await page.waitForFunction(()=>VP3AgentEyes.diagnostics().startup.failure?.stage==='camera');
 await page.evaluate(()=>void VP3AgentEyes.start());await page.waitForTimeout(30);assert.equal(await page.evaluate(()=>acquisitions),1,'Retry cannot create another pending permission request');
 await page.evaluate(()=>{fault='';releaseCamera();});await page.clock.resume();await page.waitForFunction(()=>VP3AgentEyes.diagnostics().startup.state==='ready');
 assert.equal(await page.evaluate(()=>streams.filter(s=>s.active).length),1);assert.equal(await page.evaluate(()=>streams[0].active),false);
 pass('timed-out camera permission waits for the prior grant and releases it before retrying one stream');

 await fresh('play_delay');await page.evaluate(()=>void VP3AgentEyes.start());await page.waitForFunction(()=>typeof releasePlay==='function');
 await page.clock.runFor(10010);await page.waitForFunction(()=>VP3AgentEyes.diagnostics().startup.failure?.code==='stage_timeout');
 assert.equal(await page.evaluate(()=>streams.every(s=>!s.active)),true);assert.equal(await off(),true);
 await page.evaluate(()=>fault='');await page.clock.resume();await start();assert.equal(await off(),false);
 pass('a stalled camera preview times out, releases its stream and supports explicit Retry');

 await fresh('');await start();await page.getByRole('tab',{name:'Pinch navigation'}).click();await page.evaluate(()=>fault='hand_silent');await page.locator('[data-motion-enabled]').check();
 await page.waitForFunction(()=>!document.querySelector('[data-motion-enabled]').checked);
 assert.equal(await off(),false);assert.equal(await page.evaluate(()=>VP3AgentEyes.diagnostics().startup.failure.stage),'hand_models');
 await page.evaluate(()=>fault='');await page.locator('[data-motion-enabled]').check();await page.waitForFunction(()=>VP3AgentMotion.diagnostics().metrics?.inferred>0);
 assert.equal(await page.evaluate(()=>acquisitions),1);pass('a silent hand-model failure recovers on the existing shared camera');

 for(const fault of ['inference_fail','inference_throw']){
  await fresh(fault);await start();assert.equal(await off(),true);assert.equal(await page.evaluate(()=>VP3AgentEyes.diagnostics().startup.failure.stage),'inference');
  await page.evaluate(()=>window.fault='');await start();assert.equal(await off(),false);assert.equal(await page.evaluate(()=>configs.at(-1).cacheModels),false);
 }pass('provider error results and thrown inference failures both require fresh-model recovery');

 const diagnostic=JSON.stringify(await page.evaluate(()=>VP3AgentEyes.diagnostics().startup));assert.doesNotMatch(diagnostic,/PRIVATE_|https?:|\.keypoints|embedding/);
 assert.deepEqual(errors,[]);pass('startup diagnostics contain no raw provider errors, URLs or camera content');
 console.log('AGENT_EYES_STARTUP_BROWSER_V1=PASS ('+checks+' cases)');
}finally{await browser.close();await new Promise(r=>server.close(r));}
