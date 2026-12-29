// Inspect pixels of the real Studio cutaway and skinned DDD avatar offline.
import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
import {readFile} from 'node:fs/promises';

const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const origin='https://stage.test',allowed=new Set(['assets/ddd-room-v1/studio.glb','assets/ddd-human-v1.glb',
 ...['rig','studio-stage','studio-motion','studio-reference','studio-replay','studio-package']
  .map(id=>'modules/ddd-'+id+'-v1.js')]);
const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH});
try{
 const page=await browser.newPage({viewport:{width:600,height:445}});
 const faults=[];
 page.on('pageerror',error=>faults.push(error.message));
 await page.route('**/*',async route=>{
  const url=new URL(route.request().url()),path=url.pathname.slice(1);
  if(url.origin!==origin||path&&!allowed.has(path)){
   faults.push('Unexpected request '+path);return route.abort();
  }
  if(!path)return route.fulfill({contentType:'text/html',body:
   '<!doctype html><style>*{margin:0}canvas{width:100vw;height:100vh}</style><canvas></canvas>'});
  return route.fulfill({body:await readFile(new URL('../'+path,import.meta.url)),
   contentType:path.endsWith('.js')?'text/javascript':'model/gltf-binary'});
 });
 await page.goto(origin);
 await page.evaluate(async()=>{
  const {makeStage}=await import('/modules/ddd-studio-stage-v1.js');
  const {humanRig}=await import('/modules/ddd-rig-v1.js');
  const {studioObjectId,verifyStudio01}=await import('/modules/ddd-studio-reference-v1.js');
  const {studioLayout}=await import('/modules/ddd-studio-package-v1.js');
  const {poseLayout}=await import('/modules/ddd-studio-motion-v1.js');
  const glb=new Uint8Array(await (await fetch('/assets/ddd-room-v1/studio.glb')).arrayBuffer());
  const rig=humanRig(await (await fetch('/assets/ddd-human-v1.glb')).arrayBuffer());
  const r0=studioLayout(await verifyStudio01(glb)),canvas=document.querySelector('canvas');
  let stage;
  window.stopStage=()=>stage?.destroy();
  window.mount=(poses={})=>{
   stopStage();
   stage=makeStage(canvas,{glb,rig,studioObjectId,layout:poseLayout(r0,poses)});
  };
  // Locate only the mint wires, excluding the direction ring and its bloom.
  window.paint=async({clip,...changes}={})=>{
   const state={pos:[.52,1.39],yaw:7,mode:'perspective',phase:.23,walking:false,...changes};
   if(clip)state.pose=rig.sample(clip,state.phase);
   stage.draw(state);
   const {width,height}=canvas,ctx=canvas.getContext('2d');
   const {data}=ctx.getImageData(0,0,width,height);
   let x=0,y=0,count=0;
   for(let i=0;i<data.length;i+=4)if(data[i]===140&&data[i+1]===255&&data[i+2]===220){
    count++;x+=(i/4)%width;y+=Math.floor(i/4/width);
   }
   const digest=Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256',data)));
   return {x:x/count,y:y/count,count,width,height,digest};
  };
  mount();
 });
 const draw=options=>page.evaluate(options=>paint(options),options);
 const start=await draw();
 assert.ok(start.count>500);
 const walk=await draw({walking:true});
 assert.notDeepEqual(start.digest,walk.digest);
 assert.deepEqual((await draw({clip:'Walk'})).digest,walk.digest,'provided rig pose overrides Idle');
 assert.deepEqual((await draw({walking:true,clip:'Idle'})).digest,start.digest,'provided rig pose overrides Walk');
 for(const change of [{yaw:117},{blocked:true},{walking:true,phase:.6},{showFloor:false},
  {trail:[[1.8,-1],[1.8,1.39],[.52,1.39]]}]){
  assert.notDeepEqual((await draw(change)).digest,start.digest,JSON.stringify(change));
 }
 const plan=pos=>draw({pos,mode:'top'});
 const a=await plan([.6,1.2]),b=await plan([1.6,1.2]),c=await plan([1.6,.2]);
 assert.notDeepEqual(a.digest,start.digest);
 assert.ok(b.x>a.x+100&&Math.abs(a.y-b.y)<3,'+X points right');
 assert.ok(c.y<b.y-100&&Math.abs(b.x-c.x)<3,'north points up');
 assert.ok(Math.abs((b.x-a.x)-(b.y-c.y))<3,'equal metres on both axes');
 await page.evaluate(()=>mount({desk:{x:200000,z:0,yaw:0}}));
 assert.notDeepEqual((await draw()).digest,start.digest,'apply desk edits');
 await page.evaluate(()=>mount());
 assert.deepEqual((await draw()).digest,start.digest,'restore sample without accumulating edits');
 await page.setViewportSize({width:338,height:283});
 const small=await draw();
 assert.ok(small.count>200&&small.width<start.width&&small.height<start.height);
 await page.evaluate(()=>{stopStage();stopStage()});
 assert.equal((await draw()).count,0,'late frames cannot repaint a closed view');
 assert.deepEqual(faults,[]);
 console.log('Studio 01 stage passed (pinned room, motion, poses, axes, overlays, resize, disposal).');
}finally{await browser.close()}
