import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import {createRequire} from 'node:module';
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const controller=await fs.readFile(new URL('../modules/ddd-body-v1.js',import.meta.url));
const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH,args:['--no-sandbox','--enable-unsafe-swiftshader']});
const vendor=process.env.VP3_PINCH_TEST_VENDOR;
const cases=['primary','missing','broken','cancel','other','slow'];
if(vendor)cases.push('real');
try{
 for(const mode of cases){
  const page=await browser.newPage();
  const origin=mode==='other'?'https://separate.test':'https://vp3.me';
  const requests=[];
  await page.route('**/*',async route=>{
   const url=new URL(route.request().url()),path=url.pathname;
   requests.push(url.href);
   if(url.origin!==origin)return route.abort();
   if(path==='/')return route.fulfill({contentType:'text/html',body:'<!doctype html><body></body>'});
   if(path==='/modules/ddd-body-v1.js')return route.fulfill({contentType:'text/javascript',body:controller});
   const pinch=path.startsWith('/pinch/vendor/');
   if(mode==='primary'&&route.request().method()==='HEAD'){
    const mime=path.endsWith('.task')?'application/octet-stream':path.endsWith('.wasm')?'application/wasm':'text/javascript';
    return route.fulfill({status:200,headers:{'content-length':'123',...(!pinch||!path.endsWith('.task')?{'content-type':mime}:{})}});
   }
   if(pinch&&mode==='real'&&/^\/pinch\/vendor\/(vision_bundle.mjs|wasm\/vision_wasm_(nosimd_)?internal\.(js|wasm)|pose_landmarker_lite.task)$/.test(path)){
    return route.fulfill({path:vendor+'/'+path.slice('/pinch/vendor/'.length),contentType:path.endsWith('.wasm')?'application/wasm':path.endsWith('js')?'text/javascript':'application/octet-stream'});
   }
   if(pinch&&mode==='slow'&&!url.search)return;
   if(mode==='real'||(pinch&&mode==='missing'&&!url.search)||!path.endsWith('/vision_bundle.mjs'))return route.fulfill({status:404,body:''});
   const module=`
    export const FilesetResolver={forVisionTasks:async path=>path};
    export const PoseLandmarker={createFromOptions:async (dir,options)=>{
     if(${pinch&&mode==='broken'})throw Error('unavailable');
     if(${pinch&&mode==='cancel'})await new Promise(resolve=>window.releasePose=resolve);
     window.loaded={dir,model:options.baseOptions.modelAssetPath};
     return {detectForVideo(){return {landmarks:[]}},close(){window.closedCount++}};
    }};`;
   return route.fulfill({contentType:'text/javascript',body:module});
  });
  await page.goto(origin);
  await page.evaluate(async()=>{
   const {bodyController}=await import('/modules/ddd-body-v1.js');
   const signal=new AbortController().signal;
   const context={owner_user_id:5,agent_id:6,conversation_id:7};
   const video=document.createElement('canvas');
   Object.assign(video,{width:320,height:240,videoWidth:320,videoHeight:240,readyState:4,currentTime:1});
   video.getContext('2d').fillRect(0,0,320,240);
   window.framesSeen=window.closedCount=window.starts=0;
   window.capture=null;
   const eyes={start:()=>window.starts++,motionSource:()=>window.capture,detectBodyFrame:(id,s,fn)=>fn(video)};
   window.bodyTest=bodyController({eyes:()=>eyes,allowed:()=>true,owner:5,agent:6,conversation:7,
    local:location.origin+'/assets/mediapipe',signal,rig:{track(){window.framesSeen++;return null}},onPose(){},onChange(){}});
   await bodyTest.toggle();
   if(bodyTest.status().poseStage!=='camera')throw Error('unbound camera accepted');
   window.capture={capture_id:1,context:{...context,conversation_id:2}};
   await bodyTest.toggle();
   if(bodyTest.status().poseStage!=='camera'||window.starts)throw Error('camera boundary');
   window.capture={capture_id:1,context};
  });
  assert.equal(requests.length,2);
  if(mode==='primary'){
   const checked=await page.evaluate(async()=>{await bodyTest.verify();return {...bodyTest.status(),starts:window.starts}});
   assert.equal(checked.starts,0);
   assert.equal(checked.health,'6/6 file headers OK');
   assert.equal(checked.pinchHealth,'5/6 file headers OK');
   assert.match(checked.pinchIssues[0],/model present, content type missing/);
   const checks=requests.splice(2);
   assert.equal(checks.length,12);assert.equal(checks.filter(r=>r.includes('/pinch/vendor/')).length,6);
  }
  if(mode==='cancel'){
   await page.evaluate(()=>{void bodyTest.toggle()});
   await page.waitForFunction(()=>window.releasePose);
   await page.evaluate(()=>{bodyTest.off();releasePose()});
   await page.waitForFunction(()=>window.closedCount===1);
   assert.equal(await page.evaluate(()=>window.framesSeen),0);
  }else{
   const state=await page.evaluate(async()=>{await bodyTest.toggle();return bodyTest.status()});
   const primary=mode==='primary'||mode==='real';
   assert.equal(state.poseSource,primary?'pinch':'local',JSON.stringify({state,requests}));
   assert.equal(state.poseStage,'ready');
   assert.equal(state.poseFailure,['missing','slow'].includes(mode)?'pinch runtime':mode==='broken'?'pinch model':'');
   await page.waitForFunction(()=>window.framesSeen>0);
   if(mode==='real')assert.ok(requests.some(s=>s.endsWith('.wasm'))&&requests.some(s=>s.endsWith('pose_landmarker_lite.task')));
   else {
    const base=origin+(primary?'/pinch/vendor':'/assets/mediapipe');
    assert.deepEqual(await page.evaluate(()=>window.loaded),{dir:base+'/wasm',model:base+'/pose_landmarker_lite.task'});
   }
   if(primary)assert.ok(!requests.some(s=>s.includes('/assets/mediapipe/')));
   if(mode==='other')assert.ok(!requests.some(s=>s.includes('/pinch/')));
   assert.ok(requests.every(s=>s.startsWith(origin+'/')));
   await page.evaluate(()=>bodyTest.off());
   if(['missing','slow'].includes(mode)){
    const retry=await page.evaluate(async()=>{await bodyTest.toggle();return bodyTest.status()});
    assert.equal(retry.poseSource,'pinch','retry rechecks the primary even after a cached import failure');
    assert.equal(retry.poseStage,'ready');
    await page.evaluate(()=>bodyTest.off());
   }
  }
  await page.close();
  console.log('PASS DDD MediaPipe',mode);
 }
}finally{await browser.close()}
