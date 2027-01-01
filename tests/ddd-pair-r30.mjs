// Exercise the same rig and camera lease as the live DDD panel. The browser
// test replaces only the detector's output. No device, account or CDN needed.
import assert from 'node:assert/strict';
import fs from 'node:fs';
import {actor,assignHands} from '../modules/ddd-pair-r30.js';
import {humanRig} from '../modules/ddd-rig-v1.js';
import '../vp3-scene30.js';

const raw=Uint8Array.from(fs.readFileSync('assets/ddd-human-v1.glb')).buffer;
const rig=humanRig(raw),rest=rig.points(rig.rest);
function person(x,raised){
 const world=Array.from({length:33},()=>({x:0,y:0,z:0,visibility:0}));
 for(const [i,j] of [[11,5],[13,6],[15,7],[23,9],[25,10],[27,11],[29,11],[31,12]]){
  for(const side of [0,1]){
   const [x,y,z]=rest[j+side*8];
   world[i+side]={x,y:rest[4][1]-y,z:-z,visibility:1};
  }
 }
 if(raised){world[13].y=world[11].y-.18;world[15].y=world[11].y-.3}
 return {world,landmarks:world.map(q=>({...q,x:x+q.x*.255,y:.51+q.y*.35}))};
}
const left=person(.27,true),right=person(.73,false);
const pose=(...people)=>({landmarks:people.map(p=>p.landmarks),worldLandmarks:people.map(p=>p.world)});
const track=VP3Scene30.tracker();
const {out}=track.update(pose(right,left),1,4/3);
assert.ok(track.update(pose(left,right),2,4/3).blocked,'real frame gaps must still pause both tracks');
const a=actor(rig,.89),b=actor(humanRig(raw),1.12);
const result=a.solve(out[0],null,[1,1]),snapshot=result.pose.slice(),other=b.solve(out[1],null,[2,2]);
assert.equal(result.scale,.89);assert.equal(other.scale,1.12);
assert.ok(rig.points(result.pose)[7][1]>rig.points(other.pose)[7][1]);
assert.deepEqual(result.pose,snapshot);
assert.equal(a.solve({...out[0],t:1.1},null,null).root,null);
assert.equal(b.solve(null),null);
assert.deepEqual(b.solve({...out[1],t:1.1},null,[3,2]).root,[3,2]);
const ankle=rig.joints.indexOf('Foot.L'),forearm=rig.joints.indexOf('Forearm.L');
const hidden=structuredClone(out[0]);
hidden.landmarks[27].visibility=.1;
hidden.landmarks[15].visibility=.1;
const fading=a.solve({...hidden,t:1.18},null,[1,1]);
assert(fading.visibility31[ankle]>0&&fading.visibility31[ankle]<1);
assert(fading.visibility31[forearm]>0&&fading.visibility31[forearm]<1);
const expired=a.solve({...hidden,t:1.29},null,[1,1]);
assert.equal(expired.visibility31[ankle],0);
assert.equal(expired.visibility31[forearm],0);
assert.equal(expired.visibility31[rig.joints.indexOf('Foot.R')],1);
assert.equal(other.visibility31[ankle],1);
const visible=a.solve({...out[0],t:1.34},null,[1,1]);
assert.equal(visible.visibility31[ankle],1);
a.reset();
assert.equal(a.solve({...hidden,t:1.42},null,[1,1]).visibility31[ankle],0);
assert.deepEqual(result.pose,snapshot,'expiry must not mutate a saved observation');
console.log('PASS joint fading and expiry for one participant without cross-person history');
const hand=p=>Array.from({length:21},()=>({...p}));
const sample=(...wrists)=>({landmarks:wrists.map(hand),worldLandmarks:wrists.map(hand)});
const wrists=out.flatMap(p=>[p.landmarks[15],p.landmarks[16]]);
assert.deepEqual(assignHands(out,sample(...wrists.slice().reverse()),4/3).map(h=>h.landmarks.length),[2,2]);
assert.deepEqual(assignHands(out,sample(wrists[0],wrists[0]),4/3).map(h=>h.landmarks.length),[0,0]);
const close=structuredClone(out);close[1].landmarks[16]=wrists[0];
assert.deepEqual(assignHands(close,sample(wrists[0]),4/3).map(h=>h.landmarks.length),[0,0]);
console.log('PASS independent DDD pose, root, scale, reset, four hands and ambiguous wrists');

export async function pairBrowser(page,base){
 const pair=page.locator('dialog[aria-label^="Two people"]'),button=page.locator('[data-pair]');
 const get=s=>pair.locator(s);
 const requests=[];
 const route=async req=>{
  const file=new URL(req.request().url()).pathname.slice(1);
  requests.push(file);
  if(file==='assets/mediapipe/vision_bundle.mjs')return req.fulfill({contentType:'text/javascript',body:`
   export const FilesetResolver={forVisionTasks:async()=>({})};
   export const PoseLandmarker={createFromOptions:async(_,opts)=>{
    window.pairConfig=opts;
    return {detectForVideo(){window.reads++;window.poseTime+=90;return window.fixture},close(){window.closedTasks++}}
   }};`});
  if(file==='assets/mediapipe/pose_landmarker_lite.task')return req.fulfill({contentType:'application/octet-stream',body:'fixture'});
  return req.fulfill({path:file,contentType:file.endsWith('.css')?'text/css':file.endsWith('.glb')?'model/gltf-binary':'text/javascript'});
 };
 const paths=['modules/ddd-*','assets/ddd-human-v1.glb','assets/mediapipe/*','vp3-scene30.js*'];
 for(const path of paths)await page.route(base+'/'+path,route);
 const size=page.viewportSize();
 await page.setViewportSize({width:820,height:650});
 page.setDefaultTimeout(12000);
 try{
  await page.evaluate(async input=>{
   window.fixture=input;window.reads=0;window.closedTasks=0;
   // A deterministic 90 ms capture clock keeps shader startup and CI load
   // separate from the intentional frame-gap rejection tested above.
   window.poseTime=performance.now();performance.now=()=>window.poseTime;
   const root=document.createElement('div'),panel=document.createElement('dialog');
   root.innerHTML='<div class="ddd-stage"><div class="ddd-body" style="width:240px;height:250px"></div></div>';
   document.body.prepend(root,panel);
   window.scope=new AbortController();
   const {mountWire}=await import('/modules/ddd-wire-v1.js');
   window.studio=await mountWire({root,panel,asset:name=>new URL('/'+name,location.href).href,
    options:{live:()=>true,agentId:7,conversationId:42},signal:scope.signal,requestDraw(){}});
   const canvas=streams[0].getVideoTracks()[0].canvas,ctx=canvas.getContext('2d');
   window.paintPattern=(offset=0)=>{
    ctx.fillStyle='#202733';ctx.fillRect(0,0,640,480);ctx.fillStyle='#dedede';
    for(let i=-20;i<660;i+=18)ctx.fillRect(i+offset,0,7,480);
   };
   paintPattern();window.updates=setInterval(()=>{ctx.fillStyle=performance.now()%120<60?'white':'black';ctx.fillRect(0,0,2,2)},60);
  },pose(left,right));
  await button.waitFor({state:'visible'});
  await button.evaluate(b=>b.click());
  assert.equal(await pair.count(),0,'synthetic click cannot take camera');
  await button.click();
  await get('[data-approve]').waitFor({state:'visible'});
  assert.equal(requests.includes('assets/mediapipe/vision_bundle.mjs'),false);
  const before=await page.evaluate(()=>detects);
  assert.deepEqual(await page.evaluate(async()=>[VP3AgentEyes.motionSource(),await VP3AgentEyes.detectMotionFrame(),await VP3AgentEyes.detectBodyFrame('unknown',scope.signal,()=>true),reads]),[null,null,null,0]);
  const consent=async()=>{
   await get('#a').check();assert.ok(await get('[data-approve]').isDisabled());
   await get('#b').check();assert.ok(await get('[data-approve]').isEnabled());
  };
  await consent();await get('#ha').fill('151');await get('#hb').fill('188');
  await get('[data-approve]').click();
  await get('#stage canvas:visible').nth(2).waitFor();
  assert.deepEqual(await page.evaluate(()=>[pairConfig.numPoses,pairConfig.outputSegmentationMasks,acquisitions]),[3,false,1]);
  await page.evaluate(v=>{window.fixture=v},pose(right,left));
  await page.waitForFunction(()=>window.reads>3||window.closedTasks>0);
  assert.equal(await get('#stage canvas:visible').count(),3);
  await page.evaluate(v=>{window.fixture=v},pose(left,left));
  await get('#setup').waitFor({state:'visible'});
  assert.match(await get('#status').innerText(),/overlap|uncertain/i);
  assert.deepEqual(await page.evaluate(()=>[detects,closedTasks]),[before,1]);
  assert.equal(await get('#ha').inputValue(),'');
  await page.evaluate(v=>{window.fixture=v},pose());
  await consent();await get('#measure').check();await get('[data-approve]').click();
  await get('#marks').waitFor({state:'visible'});
  const bounds=await get('#marks').boundingBox();
  for(const [x,y] of [[.05,.49],[.95,.49],[.95,.97],[.05,.97],[.5,.73]])
   await page.mouse.click(bounds.x+x*bounds.width,bounds.y+y*bounds.height);
  await get('#width').fill('3');await get('#depth').fill('2');
  await get('#clear').check();
  await page.evaluate(v=>{window.fixture=v},pose(right,left));
  await get('#accept').click();
  await get('#rotate').waitFor({state:'visible'});
  assert.match(await get('#status').innerText(),/Shared floor · 3 × 2 m/);
  assert.equal(await get('#marks').evaluate(s=>s.width),0);
  assert.match(await get('#detail').innerText(),/One camera · 2\/2 visible.*Heights are display only.*No hand distance/);
  const positions=await get('#legend').textContent();
  await get('#rotate').click();
  await page.waitForTimeout(200);
  assert.equal(await get('#legend').textContent(),positions);
  await page.evaluate(()=>paintPattern(8));
  await get('#setup').waitFor({state:'visible'});
  assert.match(await get('#status').innerText(),/Camera position/);
  await consent();await get('#measure').uncheck();
  await page.evaluate(v=>{window.fixture=v},pose(left,left,right));
  await get('[data-approve]').click();
  await get('#setup').waitFor({state:'visible'});
  assert.match(await get('#status').innerText(),/Extra person/);
  await page.evaluate(()=>{window.STONEFELLOW_CHAT.userId=5});
  await pair.waitFor({state:'detached'});
  assert.deepEqual(await page.evaluate(()=>[acquisitions,VP3AgentEyes.isActive(),streams[0].getVideoTracks()[0].readyState]),[1,false,'ended']);
  assert.equal(await page.evaluate(()=>detects),before,'no recognition while pair session active');
 }catch(error){
  console.log(await page.evaluate(()=>[window.reads,window.closedTasks,VP3AgentEyes.isActive(),[...document.querySelectorAll('dialog>div')].map(d=>d.shadowRoot?.querySelector('#status')?.textContent),document.querySelector('.ddd-motion small')?.textContent]));
  throw error;
 }finally{
  await page.setViewportSize(size);
  page.setDefaultTimeout(30000);
  for(const path of paths)await page.unroute(base+'/'+path,route);
 }
}
