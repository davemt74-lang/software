// Set VP3_MP_TEST_DIR to the local directory containing portrait.jpg.
// No image is downloaded or retained. Browser requests terminate at an
// in-memory allowlist. No web server, account or camera connection is made.
import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import {createHash} from 'node:crypto';
import {createRequire} from 'node:module';
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const root=new URL('../',import.meta.url);
assert.ok(process.env.VP3_MP_TEST_DIR,'Set VP3_MP_TEST_DIR to the local pose sample directory.');
const digest=bytes=>createHash('sha256').update(bytes).digest('hex');
const origin='https://studio.invalid';
const files=new Map();
const local=name=>readFile(new URL(name,root));
const prefix='assets/mediapipe/';
for(const line of (await local(prefix+'SHA256SUMS.txt')).toString().trim().split('\n')){
 const [expected,name]=line.split('  '),body=await local(prefix+name);
 assert.equal(digest(body),expected);
 files.set('/'+prefix+name,body);
}
assert.equal(files.size,6);
for(const name of ['modules/ddd-body-v1.js','modules/ddd-rig-v1.js','assets/ddd-human-v1.glb']){
 files.set('/'+name,await local(name));
}
const fixture=await readFile(process.env.VP3_MP_TEST_DIR+'/portrait.jpg');
assert.equal(digest(fixture),'a6f11efaa834706db23f275b6115058fa87fc7f14362681e6abe14e82749de3e');
files.set('/portrait.jpg',fixture);
files.set('/',Buffer.from('<!doctype html><html><body></body></html>'));
const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH,
 headless:true,args:['--enable-unsafe-swiftshader','--disable-background-networking','--host-resolver-rules=MAP * ~NOTFOUND']});
try{
 const context=await browser.newContext({serviceWorkers:'block',permissions:[]});
 const blocked=[],errors=[];
 await context.route('**/*',async route=>{
  const request=route.request(),url=new URL(request.url()),p=url.pathname,body=files.get(p);
  if(!body||url.origin!==origin||!['GET','HEAD'].includes(request.method())){blocked.push(p);return route.abort()}
  const type=p==='/'?'text/html':p.endsWith('.jpg')?'image/jpeg':p.endsWith('.glb')?'model/gltf-binary':
   p.endsWith('.task')?'application/octet-stream':p.endsWith('.wasm')?'application/wasm':'text/javascript';
  return route.fulfill({body:request.method()==='HEAD'?'':body,contentType:type,headers:{'content-length':String(body.length)}});
 });
 const page=await context.newPage();
 page.on('pageerror',error=>errors.push(error.message));
 await page.goto(origin,{timeout:5000});
 // A fatal WASM error can leave the renderer event loop blocked. A Node
 // watchdog keeps a width regression from hanging the rest of the suite.
 let timer;
 const guard=new Promise((_,reject)=>{
  page.on('console',message=>{
   if(/Check failed|Aborted\(/.test(message.text()))reject(Error(message.text().slice(0,140)));
  });
  timer=setTimeout(()=>reject(Error('Browser pose deadline exceeded')),25000);
 });
 const inference=page.evaluate(async()=>{
  let cameraCalls=0;
  if(navigator.mediaDevices)navigator.mediaDevices.getUserMedia=()=>{cameraCalls++;throw Error('No camera')};
  const {bodyController}=await import('/modules/ddd-body-v1.js');
  const {humanRig}=await import('/modules/ddd-rig-v1.js');
  const rig=humanRig(await (await fetch('/assets/ddd-human-v1.glb')).arrayBuffer());
  const photo=new Image();
  photo.src='/portrait.jpg';
  await photo.decode();
  const canvas=document.createElement('canvas');
  const ctx=canvas.getContext('2d');
  const records=[],abort=new AbortController();
  // Each nonzero width remainder used to abort the WASM mask converter.
  // Include the original 820x1024 frame, whose resize used to yield 577.
  const widths=[577,578,579,579,579,579,820,820,820,820,820,820];
  let phase,sourceWidth,observed=0;
  const eyes={
   motionSource:()=>({capture_id:1,context:{owner_user_id:1,agent_id:2,conversation_id:3}}),
   detectBodyFrame(_id,_signal,fn){
    const i=records.length;
    if(i>=widths.length)return true;
    sourceWidth=widths[i];
    phase=i<3?'upper':i>=6&&i<9?'original':'blank';
    canvas.width=sourceWidth;
    canvas.height=i<6?560:photo.naturalHeight;
    if(phase==='blank')ctx.fillRect(0,0,canvas.width,canvas.height);
    else ctx.drawImage(photo,0,0,sourceWidth,Math.round(sourceWidth*photo.naturalHeight/photo.naturalWidth));
    // R7 can discard a slow first inference. Camera time must keep advancing
    // even when no pose was delivered. Retry that stimulus on a NEW frame.
    Object.assign(canvas,{videoWidth:canvas.width,videoHeight:canvas.height,currentTime:observed++*.12,readyState:4});
    const before=ctrl.metrics().stale??0;
    const ok=fn(canvas);
    if((ctrl.metrics().stale??0)>before){
     if(records[i]?.maskWidth||before>=6)throw Error('Late pose delivered or too many stale frames');
     records.length=i;
    }
    return ok;
   }
  };
  const ctrl=bodyController({
   eyes:()=>eyes,owner:1,agent:2,conversation:3,allowed:()=>true,signal:abort.signal,
   local:location.origin+'/assets/mediapipe',onChange(){},
   rig:{track(result,...args){
    const mapped=rig.track(result,...args);
    records.push({phase,sourceWidth,count:result.landmarks.length,image:result.landmarks[0]?.length??0,
     world:result.worldLandmarks[0]?.length??0,mapped:!!mapped});
    return mapped;
   }},
   onPose(data,mask){
    if(!data)return;
    const fit=rig.fit(data.pose,data.pairs);
    Object.assign(records.at(-1),{upper:data.upper,solesAbsent:!data.soles?.some(Boolean),
     anchors:data.pairs.length,positiveFit:fit?.scale>0,finite:data.pose.every(Number.isFinite),
     maskWidth:mask?.width,maskHeight:mask?.height});
    return data.pose;
   }
  });
  try{
   await ctrl.toggle(true);
   const stream=ctrl.status().poseSource;
   while(records.length<widths.length&&ctrl.tracking())
    await new Promise(resolve=>setTimeout(resolve,25));
   if(records.length!==widths.length)throw Error(JSON.stringify(ctrl.status()));
   const {frames,mapped,upper,empty,scaled,stale=0}=ctrl.metrics();
   window.dispatchEvent(new Event('blur'));
   return {records,stream,frames,mapped,upper,empty,scaled,stale,observed,cameraCalls,stopped:!ctrl.tracking()};
  }finally{abort.abort()}
 });
 const summary=await Promise.race([inference,guard]).finally(()=>clearTimeout(timer));
 assert.deepEqual(blocked,[]);
 assert.deepEqual(errors,[]);
 assert.equal(summary.cameraCalls,0);
 assert.equal(summary.stopped,true);
 assert.equal(summary.stream,'local');
 assert.equal(summary.frames,summary.observed);
 assert.equal(summary.frames-summary.stale,12);
 console.log('Discarded stale results:',summary.stale);
 assert.equal(summary.mapped,6);
 assert.equal(summary.empty,6);
 assert.ok(summary.scaled>=6);
 const upper=summary.records.filter(r=>r.phase==='upper');
 assert.deepEqual(upper.map(r=>r.sourceWidth),[577,578,579]);
 assert.ok(upper.every(r=>r.upper));
 for(const r of summary.records){
  if(r.phase==='blank'){
   assert.equal(r.count,0);
   assert.equal(r.mapped,false);
  }else{
   assert.equal(r.count,1);
   assert.equal(r.image,33);
   assert.equal(r.world,33);
   assert.ok(r.mapped&&r.finite&&r.anchors>=2&&r.positiveFit);
   assert.ok(r.maskWidth>0&&r.maskHeight>0);
   assert.ok(r.solesAbsent);
  }
 }
 console.log('PASS local MediaPipe → DDD, 3 upper crops, 3 original frames, 6 blanks, no foot contacts or camera calls');
}finally{await browser.close()}
