import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
import {readFile} from 'node:fs/promises';
import {createHash} from 'node:crypto';
import {humanRig} from '../modules/ddd-rig-v1.js';
import {openXR,faceControls,retarget,bodyNames,rigVersion,convertExpression,refitHead,motionCopy} from '../modules/ddd-gnm-r7.js';
import {amplitude,checkIns,faceInputSize} from '../modules/ddd-face-r7.js';
assert.deepEqual(faceInputSize(400,500),[400,500]);
assert.deepEqual(faceInputSize(3840,2160),[640,360]);
assert.deepEqual(faceInputSize(2160,3840),[360,640]);
assert.deepEqual(faceInputSize(960,1280),[480,640]);
for(const pair of [[0,0],[92,130],[8000,300],[NaN,480],[640,Infinity]])
 assert.equal(faceInputSize(...pair),null);
const read=file=>readFile(new URL('../'+file,import.meta.url));
const sha=data=>createHash('sha256').update(data).digest('hex');
const rig=humanRig(Uint8Array.from(await read('assets/ddd-human-v1.glb')).buffer);
assert.equal(rig.joints.length,53);
const bind=Object.fromEntries(bodyNames.map(n=>[n,[0,0,0,1]]));
const body={variant:'body',controls:bodyNames.slice().reverse(),bind};
assert.equal(new Set(bodyNames).size,64);
assert.ok(retarget(rig,rig.rest,body).rotations.flat().every(v=>v===0));
const pose=rig.rest.slice();pose.set([.5,0,0,Math.sqrt(.75)],rig.joints.indexOf('Forearm.L')*7+3);
bind.left_elbow=[0,0,Math.SQRT1_2,Math.SQRT1_2];
const converted=retarget(rig,pose,body);
assert.ok(Math.abs(converted.rotations[body.controls.indexOf('left_elbow')][1]+Math.PI/3)<1e-5);
assert.ok(converted.rotations[body.controls.indexOf('right_elbow')].every(v=>v===0));
assert.throws(()=>retarget(rig,pose,{...body,jaw:1}));
assert.throws(()=>retarget(rig,pose,{...body,controls:body.controls.slice(1)}));
assert.throws(()=>retarget(rig,pose,{...body,bind:{}}));
assert.equal(retarget(rig,pose,{variant:'head',controls:['neck','head','left_eye','right_eye']}).rotations.length,4);
assert.equal(convertExpression(Array(68).fill(0),null),null);
assert.equal(refitHead(Array(253).fill(0),null),null);
assert.throws(()=>refitHead(Array(253).fill(0),{rig:rigVersion,verified:true,refitBody:a=>a}));
assert.equal(openXR.length,68);
const keys=[{pose,ms:100,smooth:true},{pose:rig.rest,ms:10000,smooth:false}];
const before=JSON.stringify(keys),copy=motionCopy(rig,keys);
assert.equal(copy.frames[0].rotations.length,64);assert.equal(copy.axes,'world-aligned');
assert.deepEqual(copy.frames.map(k=>k.ms),[100,10000]);assert.equal(before,JSON.stringify(keys));
assert.equal(motionCopy(rig,Array(120).fill(keys[0])).frames.length,120);
assert.throws(()=>motionCopy(rig,Array(121).fill(keys[0])));
assert.throws(()=>motionCopy(rig,[{...keys[0],ms:99}]));
assert.throws(()=>motionCopy(rig,[{...keys[0],ms:10001}]));
const scores=['_neutral','browInnerUp','cheekPuff','jawForward','jawLeft','jawRight','jawOpen','mouthClose','mouthLeft','mouthRight',
 'mouthFunnel','mouthPucker','mouthRollLower','mouthRollUpper','mouthShrugLower','mouthShrugUpper',
 ...['Left','Right'].flatMap(side=>'browDown browOuterUp cheekSquint eyeBlink eyeLookIn eyeLookOut eyeLookUp eyeLookDown eyeSquint eyeWide mouthDimple mouthFrown mouthLowerDown mouthPress mouthSmile mouthStretch mouthUpperUp noseSneer'.split(' ').map(k=>k+side))];
const result={faceLandmarks:[Array(478)],faceBlendshapes:[{categories:scores.map(categoryName=>({categoryName,score:['jawOpen','mouthSmileLeft','eyeLookInLeft'].includes(categoryName)?.7:0}))}]};
const xr=faceControls(result,{jawOpen:.4});
assert.ok(Math.abs(xr.jaw_drop-.5)<1e-6);
assert.equal(xr.lip_corner_puller_l,.7);assert.equal(xr.lip_corner_puller_r,0);
assert.ok(openXR.filter(k=>k.startsWith('eyes_look')).every(k=>xr[k]===0));
assert.throws(()=>faceControls({...result,faceLandmarks:[Array(729)]}));
assert.throws(()=>faceControls({...result,faceLandmarks:[Array(478),Array(478)]}));
console.log('PASS stock skeleton, asymmetric arm and face, 64 named Body controls, separate Head axes, neutral gaze and blocked invalid conversions');

let t=0,shown=false,offers=0;
const cues=checkIns({offer:b=>{shown=b;if(b)offers++},now:()=>t});
function samples(level,n,extra={}){
 for(let i=0;i<n;i++){
  t+=75;cues.observe({...xr,jaw_drop:0,inner_brow_raiser_l:level,inner_brow_raiser_r:level,outer_brow_raiser_l:level,outer_brow_raiser_r:level,...extra},t);
 }
}
samples(0,7);cues.present(1);samples(.6,7);assert(!shown);
cues.allow(true);samples(0,7);cues.present(2);samples(.6,2);assert(!shown);samples(.6,5);assert(shown);
cues.present(2);samples(.6,4);assert.equal(offers,1);
t+=5000;cues.expire();assert(!shown);
for(const stop of ['silence','overlap','speaking','subject','off','closed']){
 t+=22000;cues.allow(true);samples(0,7);cues.present(10+t);
 if(stop==='silence')samples(0,8);
 if(stop==='overlap')cues.busy();
 if(stop==='speaking')samples(0,1,{jaw_drop:.8});
 if(stop==='closed')samples(0,1,{eyes_closed_l:1});
 if(stop==='subject')cues.reset();
 if(stop==='off')cues.allow(false);
 if(stop!=='silence')samples(.6,8);
 assert(!shown,stop);
}
t+=21000;cues.allow(true);cues.present(t+100,true);samples(0,10);samples(.65,8);
assert(shown);cues.clear();assert(!shown);
const pcm=new Float32Array(16000);pcm.fill(.3,8000,10000);
assert.equal(amplitude(pcm,16000,.1),0);assert.equal(amplitude(pcm,16000,.55),1);assert.equal(amplitude(pcm,16000,1),0);
console.log('PASS playhead envelope, short change, overlap, blink, speech, one local offer, deadline, subject loss and permission withdrawal');

const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined,args:['--no-sandbox']});
try{
 const base='https://motion.test/',staged=process.env.VP3_MP_TEST_DIR;
 const page=await browser.newPage({viewport:{width:390,height:844}});
 const bad=[],errors=[];
 let useReal=false;
 page.on('pageerror',e=>errors.push(String(e)));
 await page.route('**/*',async r=>{
  const url=new URL(r.request().url()),path=url.pathname.slice(1);
  const send=(data,type)=>r.fulfill({body:data,contentType:type});
  if(url.href===base)return send('<body><canvas id="sample"></canvas><main id="chatThread"></main></body>','text/html');
  if(url.origin+'/'!==base||r.request().method()!=='GET'){bad.push(path);return r.abort()}
  if(path==='assets/mediapipe/face_landmarker.task')return send(useReal?await read(path):'bad model','application/octet-stream');
  if(useReal&&path==='assets/mediapipe/hand_landmarker.task')return send(await read(path),'application/octet-stream');
  if(useReal&&path==='right_hands.jpg')return send(await readFile(staged+'/right_hands.jpg'),'image/jpeg');
  if(useReal&&path==='portrait.jpg')return send(await readFile(staged+'/portrait.jpg'),'image/jpeg');
  if(path.startsWith('assets/mediapipe/')||path.startsWith('modules/'))return send(await read(path),path.endsWith('.wasm')?'application/wasm':'text/javascript');
  bad.push(path);return r.abort();
 });
 await page.goto(base);
 await page.evaluate(async()=>{
  window.m=await import('/modules/ddd-face-r7.js');
  window.life=new AbortController();
 });
 assert.equal(await page.evaluate(()=>m.faceTasks(life.signal).then(()=>false,()=>true)),true);
 console.log('PASS missing or corrupt private pack denied before computing anything');
 if(staged){
  useReal=true;
  assert.equal(sha(await readFile(staged+'/portrait.jpg')),'a6f11efaa834706db23f275b6115058fa87fc7f14362681e6abe14e82749de3e');
  assert.equal(sha(await readFile(staged+'/right_hands.jpg')),'4b5134daa4cb60465535239535f9f74c2842aba3aa5fd30bf04ef5678f93d87f');
  const report=await page.evaluate(async()=>{
   const tasks=await m.faceTasks(life.signal),c=sample.getContext('2d');
   const im=new Image();im.src='/portrait.jpg';await im.decode();
   sample.width=400;sample.height=500;
   c.drawImage(im,0,0,400,500);
   const a=tasks.read(sample,100),b=tasks.read(sample,150);
   sample.width=800;c.drawImage(im,0,0,400,500);c.drawImage(im,400,0,400,500);
   const both=tasks.read(sample,260);
   c.clearRect(0,0,800,500);const blank=tasks.read(sample,350);tasks.close();
   return [!!a,Object.keys(b?.scores||{}).length,!both,!blank];
  });
  assert.deepEqual(report,[true,68,true,true]);
  console.log('PASS real same-origin Tasks Vision 0.10.14 FaceLandmarker and independent FaceDetector, one face, two people and empty input');
  const handCases=await page.evaluate(async()=>{
   const {openHands}=await import('/modules/ddd-hands-r7.js');
   const task=await openHands(life.signal),c=sample.getContext('2d');
   const im=new Image();im.src='/right_hands.jpg';await im.decode();
   sample.width=im.width;sample.height=im.height;
   c.drawImage(im,0,0);
   const hands=task.detectForVideo(sample,100);
   c.fillStyle='#111';c.fillRect(0,0,sample.width,sample.height);
   const missing=task.detectForVideo(sample,170);
   task.close();
   return {points:hands.landmarks,world:hands.worldLandmarks,empty:missing.landmarks.length};
  });
  assert.equal(handCases.empty,0);assert.equal(handCases.points.length,2);
  assert.ok(handCases.points.every(row=>row.length===21));
  const poseBody=Array(33);
  for(const i of [0,1])poseBody[15+i]={...handCases.points[i][0],visibility:1};
  const withFingers=rig.fingers(rig.rest,poseBody,{landmarks:handCases.points,worldLandmarks:handCases.world},720/382);
  assert.ok(withFingers.every(Number.isFinite));
  assert.notDeepEqual(withFingers.slice(23*7),rig.rest.slice(23*7));
  assert.deepEqual(rig.fingers(withFingers,poseBody,null,720/382),rig.rest);
  console.log('PASS real same-origin hand model, two 21-point detections, finger pose mapping and reset');
  // Run the real camera UI against a mock camera and a public model test
  // image. This fixture never uses a person from a user's saved camera data.
  await page.route(base+'**',async r=>{
   const file=new URL(r.request().url()).pathname.slice(1);
   if(r.request().method()!=='GET')return r.fallback();
   if(['agent-orb.css','agent-eyes-core.js','agent-orb-adapter.js','agent-eyes.js'].includes(file))
    return r.fulfill({body:await read(file),contentType:file.endsWith('.css')?'text/css':'text/javascript'});
   if(file==='participants')return r.fulfill({json:{ok:true,profiles:[]}});
   return r.fallback();
  });
  await page.evaluate(async()=>{
   window.STONEFELLOW_NOTIFICATION_CENTER={};window.StonefellowPremiumVoiceV122={};
   window.STONEFELLOW_CHAT={userId:1,agentId:7,profileId:'one'};
   window.STONEFELLOW_CHAT_CONTINUITY_V87={isReady:()=>true,isRestoring:()=>false,conversationId:()=>42,agentId:()=>7};
   window.VP3_ORB_CONFIG={ownerKey:'1',agentId:7,participantsEndpoint:'/participants',eyesEndpoint:'/eyes',csrf:'test'};
   const im=new Image();im.src='/portrait.jpg';await im.decode();
   const cam=window.fixtureCamera=document.createElement('canvas');cam.width=400;cam.height=500;
   const paint=cam.getContext('2d');window.blank=false;
   setInterval(()=>{paint.fillStyle='#111';paint.fillRect(0,0,cam.width,cam.height);if(!window.blank)paint.drawImage(im,0,0,cam.width,cam.height)},85);
   const devices=new EventTarget();window.calls=[];
   devices.getUserMedia=async opts=>{calls.push(opts);return window.mockStream=cam.captureStream(12)};
   devices.enumerateDevices=async()=>[];
   Object.defineProperty(navigator,'mediaDevices',{value:devices});
   const form=document.createElement('form');form.id='chatForm';form.innerHTML='<textarea id="chatInput"></textarea>';
   document.body.prepend(form);
  });
  await page.addStyleTag({url:base+'agent-orb.css'});
  for(const file of ['agent-eyes-core.js','agent-orb-adapter.js','agent-eyes.js'])await page.addScriptTag({url:base+file});
  await page.evaluate(()=>VP3AgentEyes.open('participants'));
  page.setDefaultTimeout(9500);
  // Losing focus during the model fetch must not depend on the fetch resolving.
  await page.evaluate(()=>{
   const request=window.fetch;
   window.fetch=(url,opts)=>{
    if(!String(url).includes('face_landmarker.task'))return request(url,opts);
    window.fetch=request;
    return new Promise((_,reject)=>{
     window.fetchStarted=true;
     opts.signal.addEventListener('abort',()=>{window.fetchAborted=true;reject(opts.signal.reason)},{once:true});
    });
   };
  });
  await page.click('[data-eyes-selfie]');
  await page.click('dialog [data-face]:enabled');
  await page.waitForFunction(()=>window.fetchStarted);
  await page.evaluate(()=>dispatchEvent(new Event('blur')));
  await page.waitForFunction(()=>window.fetchAborted&&!mockStream.active&&!document.querySelector('.vp3-local-mirror'));
  await page.evaluate(()=>{calls.length=0});
  console.log('PASS focus loss aborts a pending model request and releases the camera');
  // A bad download must release the actual permission lease, even before binding.
  useReal=false;
  await page.click('[data-eyes-selfie]');
  await page.click('dialog [data-face]:enabled');
  await page.waitForFunction(()=>!mockStream.active&&!document.querySelector('.vp3-local-mirror'));
  assert.deepEqual(await page.evaluate(()=>[calls.length,calls[0].audio,VP3AgentEyes.isLocalPreview()]),[1,false,false]);
  useReal=true;
  await page.evaluate(()=>{
   calls.length=0;
   window.buffers=new Set();window.openFrames=0;window.maxFrames=0;window.closedFrames=0;
   const Frame=window.VideoFrame;
   window.VideoFrame=class extends Frame{
    constructor(source){super(source);maxFrames=Math.max(maxFrames,++openFrames)}
    async copyTo(data,options){
     buffers.add(data);
     return super.copyTo(data,options);
    }
    close(){closedFrames++;openFrames--;super.close()}
   };
  });
  await page.click('[data-eyes-selfie]');
  await page.click('dialog [data-face]:enabled');
  await page.click('dialog [data-calibrate]:enabled');
  assert.deepEqual(await page.evaluate(()=>[calls.length,calls[0].audio,document.querySelector('.vp3-avatar-pair input').checked,VP3AgentEyes.isActive()]),[1,false,false,false]);
  await page.check('.vp3-avatar-pair input');
  await page.evaluate(()=>window.blank=true);
  await page.waitForFunction(()=>!document.querySelector('.vp3-avatar-pair input').checked);
  await page.evaluate(()=>dispatchEvent(new Event('blur')));
  await page.waitForFunction(()=>!mockStream.active&&!document.querySelector('.vp3-avatar-pair'));
  assert.deepEqual(await page.evaluate(()=>[openFrames,maxFrames,closedFrames>=3]),[0,1,true]);
  assert.deepEqual(await page.evaluate(()=>[buffers.size,[...buffers].every(data=>data.every(value=>value===0))]),[1,true]);
  console.log('PASS one reused face pixel buffer erased after capture');
  // Use real bitmaps. Emulate an implementation that ignores resize options.
  await page.evaluate(()=>{
   window.blank=false;
   fixtureCamera.width=800;fixtureCamera.height=1000;
   const create=window.originalBitmap=window.createImageBitmap.bind(window);
   window.badFrames=[];
   window.createImageBitmap=async(src,options)=>{
    if(!(src instanceof HTMLVideoElement))return create(src,options);
    const bitmap=await create(src);
    badFrames.push(bitmap);
    return bitmap;
   };
   VP3AgentEyes.open('participants');
  });
  await page.click('[data-eyes-selfie]');
  await page.click('dialog [data-face]:enabled');
  await page.waitForFunction(()=>!mockStream.active&&!document.querySelector('.vp3-local-mirror'));
  assert.deepEqual(await page.evaluate(()=>badFrames.map(f=>f.width)),[0,0,0]);
  await page.evaluate(()=>{window.createImageBitmap=originalBitmap});
  console.log('PASS unsupported resize stops the lens and closes all three oversized bitmaps');
  // A resized frame arriving after Stop is closed without scheduling another frame.
  await page.evaluate(()=>{
   window.blank=false;window.VideoFrame=undefined;
   const create=window.createImageBitmap.bind(window);
   window.lateClosed=0;window.requests=0;
   window.createImageBitmap=(src,options)=>{
    if(!(src instanceof HTMLVideoElement))return create(src,options);
    requests++;
    return new Promise(resolve=>{window.deliverLate=()=>resolve({close(){lateClosed++}})});
   };
   VP3AgentEyes.open('participants');
  });
  await page.click('[data-eyes-selfie]');
  await page.click('dialog [data-face]:enabled');
  await page.waitForFunction(()=>!!window.deliverLate);
  await page.click('dialog [data-stop]');
  await page.evaluate(()=>deliverLate());
  await page.waitForFunction(()=>lateClosed===1&&!mockStream.active);
  assert.deepEqual(await page.evaluate(()=>[requests,VP3AgentEyes.isLocalPreview()]),[1,false]);
  console.log('PASS model failure, single owned frame, Stop during capture and disposal of a late bitmap');
  console.log('PASS Agent Eyes camera with real landmarking, opt-in, subject loss, release and no microphone capture');
 }
 assert.deepEqual(errors,[]);assert.deepEqual(bad,[]);
}finally{await browser.close()}
