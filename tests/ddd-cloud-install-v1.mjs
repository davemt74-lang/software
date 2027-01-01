import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import {createHash} from 'node:crypto';
import {chromium} from 'playwright';
const root=new URL('../',import.meta.url);
const read=name=>readFile(new URL(name,root));
const path='assets/mediapipe/';
const sums=(await read(path+'SHA256SUMS.txt')).toString().trim().split('\n');
assert.equal(sums.length,6);
const files=new Map();
for(const line of sums){
 const [digest,name]=line.split('  '),bytes=await read(path+name);
 assert.equal(createHash('sha256').update(bytes).digest('hex'),digest);
 files.set('/'+path+name,bytes);
}
assert.equal(files.size,6);
files.set('/'+path+'hand_landmarker.task',await read(path+'hand_landmarker.task'));
const rules=(await read(path+'.htaccess')).toString();
for(const rule of ['text/javascript .mjs .js','application/wasm .wasm','application/octet-stream .task'])assert.ok(rules.includes('AddType '+rule));
const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH,args:['--enable-unsafe-swiftshader']});
try{
 const page=await browser.newPage(),origin='https://cloud.test';
 let broken=true,external=0,heads=0;
 const fixture=process.env.VP3_POSE_FIXTURE;
 await page.route('**/*',async route=>{
  const req=route.request(),url=new URL(req.url()),p=url.pathname;
  if(url.origin!==origin){external++;return route.abort()}
  if(p==='/')return route.fulfill({contentType:'text/html',body:'<!doctype html><body></body>'});
  if(p==='/pose.jpg'&&fixture)return route.fulfill({path:fixture,contentType:'image/jpeg'});
  if(p==='/assets/ddd-human-v1.glb'||['/modules/ddd-body-v1.js','/modules/ddd-rig-v1.js','/modules/ddd-hands-r7.js'].includes(p))
   return route.fulfill({body:await read(p.slice(1)),contentType:p.endsWith('js')?'text/javascript':'model/gltf-binary'});
  if(!files.has(p))return route.abort();
  const head=req.method()==='HEAD';
  if(head)heads++;
  if(broken&&p.endsWith('.task'))return route.fulfill({status:404,body:''});
  const mime=broken&&p.endsWith('mjs')?'text/html':p.endsWith('.wasm')?'application/wasm':p.endsWith('task')?'application/octet-stream':'text/javascript; charset=utf-8';
  const bytes=files.get(p);
  return route.fulfill({contentType:mime,headers:{'content-length':String(bytes.length)},body:head?'':bytes});
 });
 await page.goto(origin);
 const bad=await page.evaluate(async()=>{
  const {bodyController}=await import('/modules/ddd-body-v1.js');
  const {humanRig}=await import('/modules/ddd-rig-v1.js');
  const rig=humanRig(await (await fetch('/assets/ddd-human-v1.glb')).arrayBuffer());
  const canvas=document.createElement('canvas');
  let active=false;
  window.starts=0;window.showMask=true;
  const eyes={start(){starts++;throw new DOMException('test','NotAllowedError')},stop(){},
   motionSource:()=>active?{capture_id:1,context:{owner_user_id:1,agent_id:2,conversation_id:3}}:null,
   detectBodyFrame:(id,s,fn)=>{canvas.currentTime+=.1;return fn(canvas)}};
  window.run=async photo=>{
   active=true;
   if(photo==='empty'){
    canvas.width=640;canvas.height=360;
    canvas.getContext('2d').fillRect(0,0,640,360);
   }else if(photo){
    const img=new Image();img.src='/pose.jpg';await img.decode();
    if(photo==='upper'){
     canvas.width=640;canvas.height=348;
     canvas.getContext('2d').drawImage(img,330,230,330,180,0,0,640,348);
    }else{canvas.width=img.width;canvas.height=img.height;canvas.getContext('2d').drawImage(img,0,0);}
   }
   Object.assign(canvas,{videoWidth:canvas.width,videoHeight:canvas.height,readyState:4,currentTime:1});
   await ctrl.toggle();
   return ctrl.status();
  };
  window.ctrl=bodyController({eyes:()=>eyes,owner:1,agent:2,conversation:3,allowed:()=>true,rig,
   maskVisible:()=>window.showMask,signal:new AbortController().signal,local:location.origin+'/assets/mediapipe',onChange(){},
   onPose(data,mask){
    if(!data)return;
    const fit=rig.fit(data.pose,data.pairs);
    window.outcome={anchors:data.pairs.length,scale:fit?.scale,maskWidth:mask?.width,finite:data.pose.every(Number.isFinite)};
    return data.pose;
   }});
  await ctrl.verify();
  return [ctrl.status(),starts];
 });
 assert.equal(heads,6);assert.equal(bad[1],0);assert.equal(bad[0].issues.length,2);
 assert.match(bad[0].issues.join(' '),/text\/html.*404/);
 broken=false;
 const fixed=await page.evaluate(async()=>{await ctrl.toggleCamera();await ctrl.verify();return ctrl.status()});
 assert.match(fixed.message,/denied/);assert.equal(fixed.health,'6/6 file headers OK');
 const status=await page.evaluate(photo=>run(photo),!!fixture);
 assert.equal(status.poseSource,'local');assert.equal(status.enabled,true,status.message);
 if(fixture){
  await page.waitForFunction(()=>window.outcome);
  const result=await page.evaluate(()=>outcome);
  assert.ok(result.anchors>=8&&result.scale>0&&result.maskWidth>0&&result.finite);
  console.log('Real frame',result);
  await page.waitForFunction(()=>ctrl.metrics().mapped>=3);
  const liveStats=await page.evaluate(()=>ctrl.metrics());
  assert.ok(liveStats.peak>=8&&liveStats.computeMs>0&&liveStats.queueMs>=0);
  if(Math.max(liveStats.width,liveStats.height)>960)assert.ok(liveStats.scaled>0);
  await page.evaluate(()=>{window.showMask=false;window.outcome=null});
  await page.waitForFunction(()=>window.outcome?.anchors>=8);
  assert.equal(await page.evaluate(()=>outcome.maskWidth),undefined,'no mask readback when hidden');
  await page.evaluate(()=>window.showMask=true);
  await page.evaluate(async()=>{ctrl.off();window.outcome=null;await run('upper')});
  await page.waitForFunction(()=>ctrl.metrics().upper>0,null,{timeout:6000});
  const crop=await page.evaluate(()=>({outcome,metrics:ctrl.metrics()}));
  assert.ok(crop.outcome.anchors>=2&&crop.outcome.anchors<=6&&crop.outcome.finite);
  console.log('Real cropped webcam frame',crop.outcome);
 }
 await page.evaluate(async()=>{ctrl.off();window.outcome=null;await run('empty')});
 await page.waitForFunction(()=>ctrl.metrics().empty>=9,null,{timeout:8000});
 const empty=await page.evaluate(()=>ctrl.metrics());
 assert.equal(empty.peak,0);assert.ok(empty.computeMs>0);assert.equal(empty.mapped,0);assert.equal(empty.recovery,true);assert.equal(empty.light,'dark');
 assert.equal(external,0);
 assert.equal(await page.evaluate(()=>{window.dispatchEvent(new Event('blur'));return ctrl.status().enabled}),false);
 console.log('PASS six assets, header faults, repair, permission denial, local inference, blur');
 const pair=await page.evaluate(async()=>{
  const {openPairPose}=await import('/modules/ddd-body-v1.js');
  const {openHands}=await import('/modules/ddd-hands-r7.js');
  const source=document.createElement('canvas'),scope=new AbortController();
  source.width=640;source.height=360;source.getContext('2d').fillRect(0,0,640,360);
  const pose=await openPairPose(scope.signal),hands=await openHands(scope.signal,true);
  try{
   const result=pose.detectForVideo(source,10),fingers=hands.detectForVideo(source,10);
   return [result.landmarks.length,result.segmentationMasks?.length||0,fingers.landmarks.length];
  }finally{pose.close();hands.close();scope.abort()}
 });
 assert.deepEqual(pair,[0,0,0]);assert.equal(external,0);
 console.log('PASS bundled three-candidate and four-hand tasks on the same local frame with no remote fallback');
}finally{await browser.close()}

// Keep these checks in Cloud's existing DDD installation job. Check the model
// as delivered, including order, independently of the per-file manifest.
const room='assets/ddd-room-v1/';
const roomSums=(await read(room+'SHA256SUMS.txt')).toString().trim().split('\n');
const digest=createHash('sha256');
const components=new Map();
for(const line of roomSums){
 const [expected,name]=line.split('  '),bytes=await read(room+name);
 assert.equal(createHash('sha256').update(bytes).digest('hex'),expected,name);
 components.set(name,bytes);
}
for(let index=0;index<7;index++)digest.update(components.get('metric-'+index+'.bin'));
const expected='8f2f0517c453c2f92020ba69bd954557d58e318a2aec9bb76dd8bbfd507b386e';
assert.equal(digest.digest('hex'),expected);
const worker=(await read(room+'depth-worker.js')).toString();
assert.ok(worker.includes(expected)&&!worker.includes('metric.onnx'));
assert.equal(components.get('studio.glb').toString('ascii',0,4),'glTF');
assert.ok(WebAssembly.validate(components.get('ort-wasm-simd-threaded.wasm')));
const roomRules=(await read(room+'.htaccess')).toString();
for(const rule of ['text/javascript .mjs .js','application/wasm .wasm','application/octet-stream .bin'])assert.ok(roomRules.includes('AddType '+rule));
console.log('PASS indoor model, runtime, sample scene and room MIME types');
await import('./ddd-room-mesh-v1.mjs');
await import('./ddd-room-motion-v1.mjs');
