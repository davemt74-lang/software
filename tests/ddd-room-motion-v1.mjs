// Run with Node 22+. All landmarks and detector events here are synthetic.
import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import {humanRig} from '../modules/ddd-rig-v1.js';
import {footPosition,floorFollower,roomTracking} from '../modules/ddd-room-motion-v1.js';

const bytes=await readFile(new URL('../assets/ddd-human-v1.glb',import.meta.url));
const raw=bytes.buffer.slice(bytes.byteOffset,bytes.byteOffset+bytes.length);
const rig=humanRig(raw);
const doc=JSON.parse(bytes.toString('utf8',20,20+bytes.readUInt32LE(12)));
const source=doc.accessors[doc.meshes[0].primitives[0].attributes.POSITION];
const out=new Float32Array(source.count*3);
function floor(pose){
 const before=pose.slice();
 const grounded=rig.groundMesh(pose,out,-source.min[1]);
 assert.deepEqual(pose,before);
 assert(grounded!==pose&&grounded.every(Number.isFinite));
 let bottom=Infinity;
 for(let i=1;i<out.length;i+=3)bottom=Math.min(bottom,out[i]);
 assert(Math.abs(bottom-source.min[1])<1e-5);
 return grounded;
}
floor(rig.rest);
assert.equal(rig.rest.length,53*7);
const neutral=out.slice();
let poses=0;
for(const name of Object.keys(rig.clips))for(const phase of [0,.12,.24,.39,.63,.85,.95]){
 const adjusted=floor(rig.sample(name,phase));
 const a=out.slice();
 const again=floor(adjusted);
 assert(Math.abs(adjusted[8]-again[8])<1e-5);
 assert(out.every((v,i)=>Math.abs(v-a[i])<.00002));
 poses++;
}
assert.ok(poses>=21&&out.some((v,i)=>Math.abs(v-neutral[i])>.04));
floor(rig.rest);
assert.deepEqual(out,neutral);
assert.deepEqual(new Uint8Array(raw),new Uint8Array(bytes));
assert.equal(rig.groundMesh([NaN],out,0),null);
assert.equal(rig.groundMesh(rig.rest,new Float32Array(10),0),null);
const bad=rig.rest.slice();bad[3]=NaN;
assert.equal(rig.groundMesh(bad,out,0),null);
console.log('PASS original 53-joint mesh, '+poses+' animated poses, ground contact, repeatable export and immutable inputs');

const camera={height:1.2,span:[1.25,1],up:[0,1,0],right:[1,0,0],back:[0,0,1]};
const close=(a,b,tol=.00001)=>assert.ok(Math.hypot(a[0]-b[0],a[1]-b[1])<=tol,JSON.stringify({a,b,tol}));
const frame=(u=.5,v=.9)=>({soles:[[u-.02,v-.01],[u+.02,v]],aspect:1.25,pose:rig.rest});
close(footPosition(frame(),camera),[0,-3]);
close(footPosition(frame(.7),camera),[.75,-3]);
close(footPosition(frame(.5,.8),camera),[0,-4]);
for(const f of [undefined,frame(.5,.48),frame(.5,.51),frame(NaN),frame(1),frame(.5,1.01),
 {soles:[null,[.3,.9]]},{...frame(),upper:true}])assert.equal(footPosition(f,camera),null);
const allowed=(x,z)=>Math.abs(x)<=1.25&&z>=-4.2&&z<-.8?[x,z]:null;
const f=floorFollower({camera,allowed});
let base=[-.65,-3.5],now=0;
function step(input=frame(),ms=95){
 const result=f.step(input,base,now+=ms);base=result.pos;
 return result.state
}
assert.equal(step({upper:true}),'upper');
assert.equal(step(),'aligning');assert.equal(step(),'aligning');
assert.equal(step(),'live');close(base,[0,-3]);
for(let i=0;i<15;i++)step(frame(.502-i%2*.004));
close(base,[0,-3]);
const oneFoot={soles:[null,[.45,.9]]};
assert.equal(step(oneFoot),'feet');close(base,[0,-3]);
for(let i=0;i<10;i++)step(frame(.72),235);
close(base,[.825,-3],.04);
for(let i=0;i<10;i++)step(frame(.72,.95));
assert(base[1]>-2.72);
const held=base;
for(let i=0;i<8;i++)assert.equal(step(oneFoot),'feet');
for(let i=0;i<6;i++)step(frame(.3,.91));
close(base,held);
f.reset();for(let i=0;i<6;i++)step(frame(.5,.8));
close(base,held);
for(let i=0;i<10;i++)step(frame(.96,.8));
assert(allowed(...base));assert.equal(step(frame(.96,.8)),'edge');
const near=base;assert.equal(step(frame(.1),2500),'aligning');close(base,near);
assert.equal(step({...frame(),aspect:.75}),'orientation');close(base,near);
const sparse=floorFollower({camera,allowed,project:false});
let slow=[0,-3];
for(let i=1;i<=7;i++){
 const r=sparse.step(frame(i<=3?.5:.65),slow,i*960);
 if(i>=3)assert.equal(r.state,'live');
 assert(Math.abs(r.pos[0]-slow[0])<.24);
 slow=r.pos
}
close(slow,[.5625,-3],.04);
const gap=floorFollower({camera,allowed:(x,z)=>x>.055&&x<.17?null:[x,z]});
for(let t=100;t<=300;t+=100)gap.step(frame(),[0,-3],t);
const jumped=gap.step(frame(.8),[0,-3],480);
assert.equal(jumped.state,'edge');close(jumped.pos,[0,-3]);
const rel=floorFollower({camera:null,allowed,project:false});
let pos=[.4,-2.7];
for(let t=1;t<=7;t++)pos=rel.step(frame(.2,.94),pos,100*t).pos;
close(pos,[.4,-2.7]);
for(let t=8;t<=18;t++)pos=rel.step(frame(.3,.84),pos,100*t).pos;
close(pos,[.4+3.4*.125,-3.16],.04);
console.log('PASS camera projection, manual and relative placement, slow feeds, jitter, missing feet, recenter, floor edge and gap');

const life=new AbortController(),pending=new Map();
let count=0,listener,running,applied=0,cleared=0,message='',shared=false;
globalThis.requestAnimationFrame=fn=>{pending.set(++count,fn);return count};
globalThis.cancelAnimationFrame=id=>pending.delete(id);
function draw(){for(const [id,fn] of pending){pending.delete(id);fn(now+=80)}}
const control=roomTracking({motion:{connect(s,signal){listener=s;running=signal;return false}},
 signal:life.signal,camera,allowed,initial:()=>true,getPos:()=>[0,-3],
 apply(p){assert(p);applied++;return true},clear(){cleared++},
 info(on,text,reused){message=text;shared=reused}});
assert(!control.active());control.start();assert(control.active()&&shared);
listener.frame(frame());listener.frame(frame());draw();assert.equal(applied,1);
listener.frame(frame());listener.status({enabled:true,reason:'multiple'});draw();
assert.equal(applied,1);assert.match(message,/one person/);assert.equal(cleared,1);
listener.frame({...frame(),upper:true});draw();assert.match(message,/Upper body/);
control.recenter();assert.match(message,/Stand still/);
listener.frame(frame());draw();
await new Promise(res=>setTimeout(res,900));
assert.equal(cleared,2);assert.match(message,/Waiting/);
const old=listener;
control.stop();assert(!control.active()&&running.aborted);
control.start();old.frame(frame());draw();assert.equal(applied,3);
listener.frame(frame());life.abort();draw();
assert.equal(applied,3);assert(running.aborted&&!control.active());
control.start();assert(!control.active());
console.log('PASS shared tracker, newest frame, ambiguity, partial body, expiry, session isolation, stop and close');
