// Only synthetic media and disposable test authorities. Block every nonfixture request.
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {createRequire} from 'node:module';
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const read=file=>readFileSync(new URL('../'+file,import.meta.url),'utf8');
const site='https://capture.test';
const pageBody=`<!DOCTYPE html><meta name="viewport" content="width=device-width,initial-scale=1">
<link rel="stylesheet" href="/agent-orb.css"><link rel="stylesheet" href="/chat-ddd-live-v1.css"><form id="chatForm"><textarea id="chatInput"></textarea></form>
<div class="ddd" style="container-type:inline-size"><section class="ddd-stage" style="position:relative;height:350px">
<div class="ddd-body"></div></section></div><button id="talk">Dictate</button>
<div id="phone-apps" hidden><button id="phone-app-meal"></button><div id="phone-app-meal-status"></div></div>${read('includes/phone-camera-app-view.php')}`;
const scripts=['agent-eyes-core.js','agent-orb-adapter.js','agent-live-context-v1.js','agent-eyes.js','phone-meal-v1.js','phone-camera-holder-v1.js','phone-video-scene-capture-v1.js','chat-media-v86.js'];
const browser=await chromium.launch({headless:true,executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
try{
 const page=await browser.newPage({viewport:{width:390,height:844}});
 page.setDefaultTimeout(5000);
 const unexpected=[],logs=[],errors=[];
 page.on('console',m=>logs.push(m.text()));
 page.on('pageerror',e=>errors.push(e.message));
 await page.route('**/*',route=>{
  const req=route.request(),url=new URL(req.url()),file=url.pathname.slice(1);
  if(url.origin===site&&['GET','HEAD'].includes(req.method())){
   if(!file)return route.fulfill({body:pageBody,contentType:'text/html'});
   if(file==='assets/ddd-human-v1.glb')return route.fulfill({body:readFileSync(new URL('../'+file,import.meta.url)),contentType:'model/gltf-binary'});
   if(['agent-orb.css','chat-ddd-live-v1.css','modules/ddd-editor-v1.css'].includes(file))return route.fulfill({body:read(file),contentType:'text/css'});
   if([...scripts,'modules/ddd-editor-v1.js','modules/ddd-rig-v1.js','modules/ddd-wire-v1.js','modules/ddd-body-v1.js','private-speech-r7.js'].includes(file))
    return route.fulfill({body:read(file),contentType:'text/javascript'});
   if(file==='media')return route.fulfill({json:{ok:true,assets:[]}});
   if(['eyes','participants'].includes(file))return route.fulfill({json:{ok:true,profiles:[]}});
   if(file==='assets/mediapipe/vision_bundle.mjs')return route.fulfill({contentType:'text/javascript',body:`
    export const FilesetResolver={forVisionTasks:()=>({})};
    export const PoseLandmarker={createFromOptions:()=>({
     detectForVideo:()=>{window.framesSeen++;return {landmarks:[]}},
     close:()=>window.trackerClosed++
    })};`});
   if(file.startsWith('assets/mediapipe/'))return route.fulfill({body:'pose',contentType:'application/octet-stream'});
  }
  unexpected.push([req.method(),req.url(),req.postData()]);return route.abort();
 });
 await page.goto(site);
 await page.evaluate(()=>{
  window.STONEFELLOW_NOTIFICATION_CENTER={};window.StonefellowPremiumVoiceV122={};
  window.STONEFELLOW_CHAT={userId:1,agentId:7,profileId:'one',mediaEndpoint:'/media'};
  window.cid=42;
  window.STONEFELLOW_CHAT_CONTINUITY_V87={isReady:()=>true,isRestoring:()=>false,conversationId:()=>cid,agentId:()=>7};
  window.VP3_ORB_CONFIG={ownerKey:'1',agentId:7,participantsEndpoint:'/participants',eyesEndpoint:'/eyes',csrf:'test'};
  window.streams=[];window.calls=[];window.mics=[];window.events=[];window.framesSeen=0;window.trackerClosed=0;
  const emit=EventTarget.prototype.dispatchEvent;
  EventTarget.prototype.dispatchEvent=function(e){if(e.detail)events.push(JSON.stringify(e.detail));return emit.call(this,e)};
  window.fakeVideo=()=>{
   const c=document.createElement('canvas');c.width=640;c.height=480;
   c.getContext('2d').fillRect(0,0,640,480);
   return c.captureStream(24);
  };
  const devices=new EventTarget();
  devices.enumerateDevices=async()=>[{deviceId:'camera-a',kind:'videoinput'}];
  devices.getUserMedia=async options=>{
   calls.push(options);
   if(window.delay||(window.delayStudio&&options.video?.deviceId))await new Promise(resolve=>window.resolveMedia=resolve);
   if(options.audio){
    const track=Object.assign(new EventTarget(),{
     kind:'audio',enabled:true,muted:false,readyState:'live',stop(){this.readyState='ended'},
     getSettings:()=>({deviceId:window.wrongMic||options.audio.deviceId.exact})
    });
    mics.push(track);return {getTracks:()=>[track],getAudioTracks:()=>[track]};
   }
   const stream=fakeVideo();streams.push(stream);
   if(options.video?.deviceId)stream.getVideoTracks()[0].getSettings=()=>({deviceId:options.video.deviceId.exact});
   if(window.display)stream.getVideoTracks()[0].getSettings=()=>({displaySurface:'monitor'});
   return stream;
  };
  Object.defineProperty(navigator,'mediaDevices',{value:devices});
 });
 for(const script of scripts)await page.addScriptTag({url:site+'/'+script});
 await page.waitForFunction(()=>window.VP3AgentEyes);
 await page.evaluate(()=>VP3AgentEyes.open('participants'));
 const selfie='[data-eyes-selfie]',mirror='dialog.vp3-local-mirror';
 const start=async()=>{await page.click(selfie);await page.waitForSelector(mirror+' [data-switch]:enabled')};
 const stopped=()=>page.evaluate(()=>streams.every(s=>s.getTracks().every(t=>t.readyState==='ended')));
 // Local tracks block a new acquisition. Screen and receiver exemptions use actual stream identity.
 assert.deepEqual(await page.evaluate(async()=>{
  const v=document.createElement('video'),adapter=VP3_ORB_ADAPTER;
  document.body.append(v);v.srcObject=fakeVideo();
  const checks=[await adapter.cameraAllowed()];
  adapter.registerDisplayStream(v.srcObject);checks.push(await adapter.cameraAllowed());
  v.srcObject.getTracks()[0].stop();v.srcObject=fakeVideo();checks.push(await adapter.cameraAllowed());
  adapter.registerRemoteViewer(v.srcObject);checks.push(await adapter.cameraAllowed());
  v.srcObject.getTracks()[0].stop();
  v.srcObject.addTrack(fakeVideo().getVideoTracks()[0]);checks.push(await adapter.cameraAllowed());
  v.srcObject.getTracks().forEach(t=>t.stop());v.remove();return checks;
 }),[false,true,false,true,false]);
 await page.evaluate(()=>document.querySelector('[data-eyes-selfie]').click());
 assert.equal(await page.evaluate(()=>calls.length),0);
 await start();
 assert.deepEqual(await page.evaluate(async()=>[VP3AgentEyes.isActive(),VP3AgentEyes.motionSource(),
   VP3AgentEyes.poseSource(),await VP3AgentEyes.detectMotionFrame(),calls[0].audio,document.querySelector('dialog[open]').scrollWidth<=innerWidth]),
   [false,null,null,null,false,true]);
 await page.click(mirror+' [data-switch]');
 await page.waitForSelector(mirror+' [data-switch]:enabled');
 assert.deepEqual(await page.evaluate(()=>[streams[0].active,streams[1].active,calls[1].video.facingMode.ideal]),[false,true,'environment']);
 await page.click(mirror+' [data-stop]');assert.ok(await stopped());
 await page.evaluate(()=>window.delay=true);
 await page.click(selfie);await page.waitForFunction(()=>window.resolveMedia);
 await page.click(mirror+' [data-stop]');await page.evaluate(()=>{window.delay=false;resolveMedia()});
 await page.waitForFunction(()=>streams.length===3);assert.ok(await stopped());
 await page.evaluate(()=>window.display=true);await page.click(selfie);
 await page.waitForFunction(()=>streams.length===4);assert.ok(await stopped());
 await page.evaluate(()=>window.display=false);await start();
 await page.evaluate(()=>STONEFELLOW_CHAT.profileId='two');await page.waitForFunction(()=>!document.querySelector('.vp3-local-mirror'));
 assert.ok(await stopped());assert.deepEqual(unexpected,[]);
 assert.equal(await page.evaluate(()=>events.some(e=>e.includes('visit_id')||e.includes('capture_id'))),false);
 console.log('PASS Mirror-only, display and remote source checks, lens switch, late grants, account change and no recognition, visit or scene request');

 await page.evaluate(async()=>{
  VP3AgentEyes.toggle();window.controller=new AbortController();
  const {mountWire}=await import('/modules/ddd-wire-v1.js');
  const root=document.querySelector('.ddd');
  await mountWire({root,panel:root,asset:path=>location.origin+'/'+path,
    options:{agentId:7,conversationId:42,live:()=>true},signal:controller.signal,requestDraw:()=>{}});
 });
 await page.setViewportSize({width:320,height:568});
 assert.ok(await page.locator('.ddd-camera-controls button:visible').evaluateAll(buttons=>buttons.length===3
   && buttons.every(b=>b.offsetTop===buttons[0].offsetTop&&b.scrollWidth<=b.clientWidth+1&&b.scrollHeight<=b.clientHeight+1)));
 await page.click('[data-selfie]');await page.waitForSelector(mirror+' [data-pose]:enabled');
 assert.equal(await page.evaluate(()=>framesSeen),0);
 await page.click(mirror+' [data-pose]');await page.waitForFunction(()=>framesSeen>0);
 assert.deepEqual(await page.evaluate(()=>[streams.length,VP3AgentEyes.motionSource(),VP3AgentEyes.poseSource(),VP3AgentEyes.isActive()]),[6,null,null,false]);
 await page.click('[data-pipe]');
 assert.ok(await page.evaluate(()=>trackerClosed===1&&streams.at(-1).active));
 const frames=await page.evaluate(()=>framesSeen);
 await page.click('[data-pipe]');await page.waitForFunction(count=>framesSeen>count,frames);
 await page.evaluate(()=>window.dispatchEvent(new Event('vp3:camera-stop-all')));
 assert.ok(await stopped());assert.equal(await page.evaluate(()=>trackerClosed),2);
 await page.click('[data-editor]');
 await page.waitForSelector('#selfie:visible');
 assert.ok(await page.locator('.bar.low button:visible').evaluateAll(buttons=>buttons.length===3
   && buttons.every(b=>b.scrollWidth<=b.clientWidth+1&&b.scrollHeight<=b.clientHeight+1)));
 await page.click('#selfie');await page.waitForSelector(mirror+' [data-pose]:enabled');
 await page.click(mirror+' [data-stop]');
 assert.ok(await stopped());
 await page.evaluate(()=>controller.abort());
 await page.setViewportSize({width:390,height:844});
 console.log('PASS Explicit pose reuses the single mirror lens, denies hand and recognition access, and releases MediaPipe on global Stop');

 await page.evaluate(()=>{
  window.RTCPeerConnection=undefined;window.inScope=true;window.actions=[];
  const device={id:'camera-a',generation:1,expires_at:Math.floor(Date.now()/1000)+300};
  window.mealChecks=[];
  const meals=VP3PhoneMealV1(async (action,data)=>{
    mealChecks.push([action,Object.keys(data),data.device_id]);
    return {eligible:action==='meal_status'};
  },()=>inScope?device:null);
  window.holder=VP3PhoneCameraHolder(async action=>{actions.push(action);return {}},()=>inScope,null,meals);
  holder.bind('camera-a','Owner');holder.open();
 });
 await page.click('#phone-camera-local');await page.waitForSelector('#phone-camera-preview[data-preview-only=true]');
 assert.equal(await page.evaluate(()=>{
  const scenes=VP3PhoneSceneCapture(async action=>{actions.push(action);return {accepted:true}});
  scenes.bind({id:'camera-a',generation:1});scenes.sync('unexpected-session',streams.at(-1));
  return document.querySelector('#phone-camera-preview').dataset.sceneSource;
 }),undefined);
 assert.deepEqual(await page.evaluate(()=>[holder.health(),document.querySelector('#phone-camera-start').disabled]),['preview',true]);
 // PR #1364 and the R7 preview share one holder. The menu may request
 // eligibility only. Closing it must leave the current lens untouched.
 await page.click('#phone-camera-apps-toggle');
 assert.equal(await page.locator('#phone-camera-meal').isVisible(),true);
 await page.keyboard.press('Escape');
 await page.waitForSelector('#phone-camera-apps',{state:'hidden'});
 assert.deepEqual(await page.evaluate(()=>[holder.health(),streams.at(-1).active]),['preview',true]);
 assert.ok(await page.evaluate(()=>mealChecks.length>0&&mealChecks.every(([action,fields,id])=>
   action==='meal_status'&&fields.join(',')==='device_id'&&id==='camera-a')));
 console.log('PASS Upload Meal and local preview coexist without issuing a handoff, sending a frame or stopping the lens');
 await page.click('#phone-camera-lens');await page.waitForSelector('#phone-camera-preview[data-front-mirror=true]');
 assert.deepEqual(await page.evaluate(()=>[streams.at(-2).active,streams.at(-1).active]),[false,true]);
 await page.click('#phone-camera-stop');assert.ok(await stopped());
 await page.click('#phone-camera-local');await page.evaluate(()=>window.dispatchEvent(new Event('vp3:camera-stop-all')));
 assert.ok(await stopped());await page.click('#phone-camera-local');await page.evaluate(()=>window.inScope=false);
 await page.waitForFunction(()=>!streams.at(-1).active);
 assert.equal(await page.evaluate(()=>actions.some(a=>!['camera_status','camera_poll'].includes(a))||calls.some(c=>c.audio)),false);
 await page.evaluate(()=>holder.close());
 console.log('PASS Phone mirror uses no WebRTC, mic, share or recording, and stops on lens change, Stop or loss of scope');

 await page.evaluate(()=>{window.delayStudio=true;window.resolveMedia=null;void StonefellowMediaStudio.open()});
 await page.waitForFunction(()=>window.resolveMedia);
 await page.evaluate(()=>{window.dispatchEvent(new Event('vp3:camera-stop-all'));window.delayStudio=false;resolveMedia()});
 assert.ok(await stopped());
 await page.evaluate(()=>StonefellowMediaStudio.open());
 assert.equal(await page.evaluate(()=>streams.at(-1).active),true);
 await page.evaluate(()=>window.dispatchEvent(new Event('vp3:camera-stop-all')));
 assert.ok(await stopped());
 console.log('PASS Global Stop releases Chat recording cameras and fences late permission without retry');

 await page.evaluate(async()=>{
  const {createPrivateSpeech}=await import('/private-speech-r7.js');
  const grant=window.grant={owner:'a',profile:'b',person:'c',device:'pc',record:'r',purpose:'private-chat',
    session:'s',revision:1,expires:Date.now()+60000,microphone:'usb',recognizer:'asr',voice:'tts'};
  window.revocation=new AbortController();window.heard=[];window.spoken=[];window.denied='';
  window.localVoice={trusted:true,signal:revocation.signal,recognizer:'asr',voice:'tts',
   recognize:async stream=>{heard.push(stream.getTracks()[0].getSettings().deviceId);return 'PRIVATE_DICTATION'},
   speak:async(text,signal)=>{spoken.push(text);if(window.holdOutput)await new Promise(resolve=>signal.addEventListener('abort',resolve))}};
  window.speech=createPrivateSpeech({local:localVoice,policy:(b,action)=>b.revision===1&&action!==denied});
  window.locked=createPrivateSpeech();
  document.querySelector('#talk').onclick=e=>{window.result=speech.dictate(e)};
 });
 const talk=async()=>{await page.click('#talk');return page.evaluate(()=>result)};
 assert.deepEqual(await page.evaluate(async()=>[locked.configure(grant),await locked.speak('PRIVATE_REPLY'),
  speech.configure({...grant,microphone:'default'}),speech.configure({...grant,revision:2})]),[false,false,false,false]);
 for(const denied of ['microphone','recognize','speak','client']){
  assert.equal(await page.evaluate(action=>{window.denied=action;return speech.configure(grant)},denied),false);
  assert.equal(await talk(),null);
 }
 assert.equal(await page.evaluate(()=>mics.length),0);
 await page.evaluate(()=>{window.denied='';speech.configure(grant)});
 assert.equal(await talk(),'PRIVATE_DICTATION');
 await page.evaluate(()=>speech.configure({...grant,microphone:'builtin'}));
 assert.equal(await talk(),'PRIVATE_DICTATION');
 await page.evaluate(()=>{window.wrongMic='usb'});
 assert.equal(await talk(),null);
 assert.deepEqual(await page.evaluate(()=>heard),['usb','builtin']);
 await page.evaluate(()=>{window.wrongMic='';window.delay=true;window.resolveMedia=null;speech.configure(grant)});
 await page.click('#talk');await page.waitForFunction(()=>window.resolveMedia);
 await page.evaluate(()=>{navigator.mediaDevices.dispatchEvent(new Event('devicechange'));window.delay=false;resolveMedia()});
 assert.equal(await page.evaluate(()=>result),null);assert.equal(await talk(),null);
 assert.ok(await page.evaluate(()=>mics.length===4&&mics.every(t=>t.readyState==='ended')));
 assert.equal(await page.evaluate(async()=>{
  speech.configure(grant);
  localVoice.speak=()=>{spoken.push('wrong provider')};
  return speech.speak('PRIVATE_REPLY');
 }),false);
 await page.evaluate(()=>{localVoice.speak=async(text,signal)=>{
   spoken.push(text);await new Promise(resolve=>signal.addEventListener('abort',resolve))};
  window.holdOutput=true;speech.configure({...grant,microphone:null,recognizer:null});
   window.reply=speech.speak('PRIVATE_REPLY');revocation.abort()});
 assert.equal(await page.evaluate(()=>reply),false);
 assert.equal(await page.evaluate(()=>speech.speak('PRIVATE_REPLY')),false);
 assert.equal(await page.evaluate(()=>spoken.length),1);
 assert.deepEqual(unexpected,[]);assert.deepEqual(errors,[]);
 const browserData=await page.evaluate(()=>[events,localStorage,sessionStorage,document.body.textContent]);
 assert.doesNotMatch(JSON.stringify([browserData,logs]),/PRIVATE_DICTATION|PRIVATE_REPLY/);
 console.log('PASS Local speech only, separate grants, selected mic, device switch and provider loss, no restart or event, log, network or storage leak');
}finally{await browser.close()}
