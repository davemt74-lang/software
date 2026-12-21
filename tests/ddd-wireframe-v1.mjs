import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import {humanRig, sequence} from '../modules/ddd-rig-v1.js';
import {unpack} from '../modules/ddd-editor-v1.js';

const buf=await readFile(new URL('../assets/ddd-human-v1.glb',import.meta.url));
const rig=humanRig(buf.buffer.slice(buf.byteOffset,buf.byteOffset+buf.length));
const distance=(x,y)=>Math.hypot(...x.map((v,i)=>v-y[i]));
const points=rig.points(rig.rest);
const checkBones=p=>{
  for(const [a,b] of [[5,6],[6,7],[9,10],[10,11],[13,14],[14,15],[17,18],[18,19]]){
    assert.ok(Math.abs(distance(p[a],p[b])-distance(points[a],points[b]))<.00001,'constant bone length');
  }
  assert.ok(p.flat().every(Number.isFinite));
};
for(let j=0;j<rig.handles.length;j++){
  const p=rig.points(rig.drag(rig.rest,j,[.041,.047,.032]));
  assert.ok(distance(p[j],points[j])>.0001,rig.handles[j][0]+' moved');
  checkBones(p);
}
for(const name of ['Idle','Walk','Run']){
  const f=i=>rig.points(rig.sample(name,i));
  assert.ok(distance(f(.1).flat(),f(.57).flat())>.001);
  for(let i=0;i<=20;i++)checkBones(f(i/20));
}
const keys=[rig.rest,rig.drag(rig.rest,7,[.16,.3,.08])].map(pose=>({pose,name:'Test',ms:700,smooth:true}));
assert.ok(distance(sequence(keys,0),sequence(keys,1))<.00001);
assert.ok(distance(sequence(keys,.5),keys[1].pose)<.00001);
const file=JSON.stringify({format:'vp3.poses.1',keys:keys.map(k=>({...k,pose:[...k.pose]}))});
assert.equal(unpack(file,rig.rest).length,2);
assert.throws(()=>unpack(file.replace('"ms":700','"ms":-2'),rig.rest));
assert.throws(()=>unpack('{"format":"vp3.poses.1","keys":[null]}',rig.rest));
const glb=await rig.exportAnimation(keys).arrayBuffer();
assert.equal(new DataView(glb).getUint32(8,true),glb.byteLength);
const doc=JSON.parse(new TextDecoder().decode(new Uint8Array(glb,20,new DataView(glb).getUint32(12,true))));
assert.deepEqual(doc.animations.map(a=>a.name).sort(),['Custom','Idle','Run','Walk']);

// A raised anatomical left arm must drive the model's left hand.
const w=Array.from({length:33},()=>({x:0,y:0,z:0,visibility:0}));
for(const [i,j] of [[11,5],[13,6],[15,7],[23,9],[25,10],[27,11]]){
  for(const side of [0,1]){
    const [x,y,z]=points[j+side*8];
    w[i+side]={x,y:points[4][1]-y,z:-z,visibility:1};
  }
}
w[13].y=w[11].y-.23;w[15].y=w[11].y-.45;
const view=w.map(q=>({...q,x:.5+q.x*.36,y:.5+q.y*.48}));
const result={landmarks:[view],worldLandmarks:[w]};
const match=rig.track(result,null,4/3),posed=rig.points(match.pose);
checkBones(posed);
assert.ok(posed[7][1]>posed[5][1]&&posed[15][1]<posed[13][1]);
assert.ok(rig.fit(match.pose,match.pairs).scale>0);
assert.equal(rig.track({...result,landmarks:[view,view]},null,1),null);
view[23].visibility=view[24].visibility=0;
assert.equal(rig.track(result,match.pose,1),null,'no head, no hips');
view[0]={x:.5,y:.08,visibility:.95};w[0]={x:0,y:-.75,z:-.09,visibility:.95};
const cropped=rig.track(result,match.pose,1);
assert.ok(cropped.upper&&cropped.pairs.length===6&&cropped.pose.every(Number.isFinite));
assert.ok(cropped.pairs.every(([k])=>!k.startsWith('Thigh')&&!k.startsWith('Shin')&&!k.startsWith('Foot')));
checkBones(rig.points(cropped.pose));
view[11].visibility=.2;
assert.equal(rig.track(result,match.pose,1),null);
console.log('DDD_WIREFRAME=PASS (21 handles, bone lengths, clips, keys, GLB, pose mapping, confidence)');
