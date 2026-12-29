// Called by HomeServer scripts/studio06_trial.py after two protected restarts.
// No motion truth or expected positions are read by this process.
import {readFileSync} from 'node:fs';
import assert from 'node:assert/strict';
import {humanRig} from '../modules/ddd-rig-v1.js';
import {verifyStudio01} from '../modules/ddd-studio-reference-v1.js';
import {studioLayout} from '../modules/ddd-studio-package-v1.js';
import {poseLayout} from '../modules/ddd-studio-motion-v1.js';
import {createTracker} from '../modules/ddd-studio-tracking-v1.js';
import {trialFrame,trialGrant,measure} from '../modules/ddd-studio-motion-input-v1.js';
import {calibrateFloor} from '../modules/ddd-studio-floor-v1.js';

const data=JSON.parse(readFileSync(0,'utf8')),asset=path=>readFileSync(new URL('../assets/'+path,import.meta.url));
const rig=humanRig(new Uint8Array(asset('ddd-human-v1.glb')).buffer),layout=data.layout;
const r0=studioLayout(await verifyStudio01(asset('ddd-room-v1/studio.glb')));
assert.deepEqual(layout,poseLayout(r0,layout.edit.poses));
const report={assertions:[],routes:{}};
const {assertions}=report;
for(const id of ['floor','mirror']){
 const floor=calibrateFloor(data[id]);
 report[id]=data[id].checks.map(({pixel,xz})=>{
  const [x,z]=floor.project(pixel);
  return Math.hypot(x-xz[0],z-xz[1]);
 });
}
function open(scenario='open',current,room=layout){
 const grant=trialGrant(data,scenario);
 const api=createTracker({layout:room,rig,grant,current:current??(()=>grant)});
 const frame=i=>trialFrame(data,rig,grant,scenario,i);
 const calibration=time=>measure(data,grant,time);
 function align(at=0){
  assert.equal(api.begin(at).state,'Checking the floor');
  assert.equal(api.finish(calibration(at+1),at+2).state,'Floor verified');
 }
 return {api,grant,frame,align,calibration};
}
for(const scenario of data.cases){
 const {api,align,frame}=open(scenario);
 align();
 const records=[];
 for(let i=0;i<data.routes.open.length;i++){
  const input=frame(i),{capturedMs}=input,displayedMs=capturedMs+35;
  const s=api.frame(input,displayedMs);
  if(!s.frozen){
   assert.equal(s.state,'Registered');
   assert.ok(s.pose?.length>=53*7);
  }else assert.equal(s.area,null);
  records.push({capturedMs,displayedMs,actual:s.pos,frozen:s.frozen});
 }
 report.routes[scenario]=records;
 api.close();
}
for(const [i,left] of report.routes.open.entries()){
 const right=report.routes.mirror[i];
 assert.equal(left.frozen,right.frozen);
 assert.ok(Math.hypot(...left.actual.map((v,j)=>v-right.actual[j]))<.000025);
}
assertions.push('Equivalent mirrored and normal root paths');
for(const key of ['owner','profile','site','device','room','actor','revision','camera','lens',
                   'zoom','geometry','session','lease','purpose','exclusive','approved','previousReleased']){
 let live;
 const h=open('open',()=>live);
 live=h.grant;h.align();
 const prior=h.api.frame(h.frame(0),135);
 assert.equal(prior.state,'Registered');
 live={...live,[key]:null};
 assert.equal(h.api.tick(136).pos,null);
 live=h.grant;
 assert.equal(h.api.frame(h.frame(1),185).state,'Session ended');
 assertions.push('Lost '+key+' closes active session');
}
{
 let reads=0;
 const h=open('open',()=>++reads>5?null:h.grant);
 h.align();assert.equal(h.api.frame(h.frame(0),135).pos,null);
 assert.equal(h.api.tick(136).pose,null);
 assertions.push('Revocation before delivery');
}
for(const [label,change] of Object.entries({
 'occluded':f=>f.contacts[0].occluded=true,'inferred':f=>f.contacts[0].inferred=true,
 'clipped':f=>f.contacts[1].clipped=true,'hidden':f=>f.result.landmarks[0][29].hidden=true,
 'missing world heel':f=>f.result.worldLandmarks[0][30]=null,
 'duplicate toe':f=>f.result.landmarks[0][32]=f.result.landmarks[0][31],
 'replayed pose':f=>f.result=trialFrame(data,rig,f.grant,'open',0).result,
 'accelerated':f=>{
  f.capturedMs=f.marksMs=f.result.capturedMs=101;
  for(const c of f.contacts)c.capturedMs=101;
 },
 'body box':f=>f.contacts[0].source='box','legacy soles':f=>{delete f.contacts;f.soles=[[.5,.5],[.6,.5]]},
 'timestamp mismatch':f=>f.contacts[1].capturedMs--,'frame mismatch':f=>f.contacts[0].frameId--,
 'unseen heel':f=>f.result.landmarks[0][29].presence=0,'clipped toe':f=>f.result.landmarks[0][32].x=1,
 'weak foot':f=>f.contacts[1].confidence=.3,'seated':f=>f.stance='seated','jump':f=>f.stance='jumping',
 'stairs':f=>f.surface='stairs','slope':f=>f.surface='slope','off plane':f=>f.contacts[1].onPlane=false,
 'both feet raised':f=>f.contacts.forEach(x=>x.support=false),
 'identical feet':f=>{for(const n of [29,31])f.result.landmarks[0][n+1]=f.result.landmarks[0][n]},
 'unpaired leg':f=>f.contacts[1].side=0,
 'repeated source':f=>f.frameId--,'dropped frame':f=>f.frameId++,
 'wrong actor':f=>f.actor='visitor','wrong room':f=>f.grant={...f.grant,room:'other'},
 'stale landmark':f=>f.marksMs--,'missing landmark':f=>f.marks.pop(),'drift warning':f=>f.shift=true,
 'future frame':f=>f.capturedMs+=50,'reordered frame':f=>f.capturedMs-=52,
 'invalid pixel':f=>f.result.landmarks[0][29].y=NaN,
 'outside coverage':f=>f.result.landmarks[0][31].x=.001,
 'unconfirmed liveness':f=>delete f.live,'clock absent':f=>delete f.capturedMs
})){
 const h=open();h.align();
 const before=h.api.frame(h.frame(0),135),next=h.frame(1);
 change(next);
 const after=h.api.frame(next,185);
 assert.equal(after.frozen,true,label);
 assert.deepEqual(after.pos,before.pos,label);
 assert.equal(after.area,null);
 assertions.push(label);
}
{
 const h=open();h.align();
 const before=h.api.frame(h.frame(0),135);
 const upper=h.frame(1);
 for(let n=23;n<33;n++)upper.result.landmarks[0][n].visibility=0;
 const state=h.api.frame(upper,185);
 assert.equal(state.state,'Contact uncertain');
 assert.deepEqual(state.pos,before.pos);assert.ok(state.pose?.length>=371);
 assert.equal(h.api.frame(h.frame(2),235).state,'Registered');
 assertions.push('Upper body remains available through lost foot contact');
}
{
 const h=open();h.align();
 const s=h.api.frame(h.frame(0),135);
 assert.equal(h.api.tick(300).state,'Registered');
 assert.equal(h.api.tick(301).state,'Realign camera');
 assert.equal(h.api.recenter(302).aligned,false);
 assert.equal(h.api.frame(h.frame(5),385).aligned,false);
 h.api.begin(390);
 assert.equal(h.api.finish(h.calibration(10),391).aligned,false);
 h.align(400);
 const fresh=trialFrame(data,rig,h.grant,'stationary',7);
 assert.equal(h.api.frame(fresh,485).state,'Registered');
 assert.deepEqual(s.pos,h.api.tick(486).pos);
 assert.equal(h.api.tick(485).state,'Session ended');
 assertions.push('Timeout, recenter, stale alignment, recovery and clock rollback');
}
{
 const h=open();h.align();
 assert.equal(h.api.frame(h.frame(0),135).state,'Registered');
 const f=h.frame(1);
 f.capturedMs=f.marksMs=f.result.capturedMs=300;
 for(const c of f.contacts)c.capturedMs=300;
 assert.equal(h.api.frame(f,425).state,'Realign camera');
 assertions.push('Delivery gap checked even when the timer was suspended');
}
{
 const h=open();
 assert.deepEqual(h.api.manual([520000,-100000,0],0).pos,[.52,-.1]);h.align();
 const f=h.frame(0);f.yaw=0;
 // OpenCV projection of the left sole intersecting the saved chair.
 const uv=[[.55936653,.44966563],[.56392851,.48951052],[.55970846,.45519729],[.56432112,.49534587]];
 uv.forEach(([x,y],k)=>Object.assign(f.result.landmarks[0][29+k],{x,y}));
 const held=h.api.frame(f,135);
 assert.match(held.reason,/foot crosses/);
 assert.deepEqual(held.pos,[.52,-.1]);
 assertions.push('Individual foot crossing the chair before midpoint collision');
}
{
 const h=open();h.align();
 assert.equal(h.api.frame(h.frame(0),226).state,'Realign camera');
 assert.equal(h.api.tick(60000).state,'Session ended');
 assertions.push('126 ms late and lease expiry');
}
for(const mutate of [f=>f.corners.pop(),f=>f.checks.splice(5),f=>f.crop[2]--,f=>f.mirrored=true]){
 const h=open();h.align();
 h.api.begin(30);
 const choice=h.calibration(40);mutate(choice.floor);
 assert.equal(h.api.finish(choice,45).aligned,false);
 assert.equal(h.api.frame(h.frame(0),135).aligned,false);
}
assertions.push('Atomic alignment replacement');
{
 const h=open();h.align();
 let last;
 for(let i=0;i<=301;i++){
  const f=trialFrame(data,rig,h.grant,'stationary',i);
  if(i===301)f.overlap=true;
  last=h.api.frame(f,f.capturedMs+35);
  assert.equal(last.area,i>=36&&i<=300?'Front aisle':null);
  assert.equal(last.dwell,i===300);
 }
 assert.equal(last.state,'Realign camera');
 assertions.push('1.8 s confirmation, 15 s dwell and immediate overlap reset');
}
{
 const h=open();
 assert.equal(h.api.tick(0).state,'Relative only');
 assert.deepEqual(h.api.manual([520000,1880000,0],1).pos,[.52,1.88]);
 const blocked=h.api.manual([520000,1880000,180],2);
 assert.equal(blocked.yaw,0);
 assert.match(blocked.reason,/blocked/);
 assert.deepEqual(h.api.recenter(3).pos,[.52,1.39]);
 assert.throws(()=>open('open',null,{...layout,routes:[]}));
 assert.throws(()=>open('open',null,{...layout,placementUm:layout.floorMeshUm}));
 assertions.push('Wall turn swept, manual control and missing route');
}
process.stdout.write(JSON.stringify(report));
