// Run with Node 22+. This regression uses the public sample and synthetic readings.
// It is deliberately separate from any blind reconstruction or physical-room trial.
import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import {verifyStudio01,createStudioDraft} from '../modules/ddd-studio-reference-v1.js';
import {replayStudio,approveStudio} from '../modules/ddd-studio-replay-v1.js';

const bytes=await readFile(new URL('../assets/ddd-room-v1/studio.glb',import.meta.url));
const sample=await verifyStudio01(bytes);
const baseline=structuredClone(sample);
const draft=createStudioDraft(sample);
draft.objects.monitorRight.note='Keep this note on the right display.';
const original=structuredClone(draft);

function frame(seq,dx=0,camera=0,hidden=''){
 const positions={};
 for(const id of ['desk','monitorLeft','monitorRight']){
  if(id===hidden)continue;
  const [x,y,z]=sample.objects[id].position;
  positions[id]=[x+dx+camera,y,z]
 }
 const landmarks={nw:[camera,0,0],ne:[camera,0,0],sw:[camera,0,0]};
 return {seq,timeMs:seq*100,landmarks,positions}
}
const pair=(...args)=>[frame(0,...args),frame(1,...args)];
const reject=(batch,expected='inconclusive')=>{
 const result=replayStudio(draft,batch);
 assert.equal(result.decision,expected);
 assert.equal(result.proposal,null);
 assert.throws(()=>approveStudio(draft,result));
 return result
};

assert.throws(()=>replayStudio(sample,pair(.20)));
const move=pair(.20);
const proposal=replayStudio(draft,move);
assert.deepEqual(move,pair(.20));
assert.equal(proposal.decision,'propose');
assert.deepEqual(proposal.proposal.delta,[.20,0,0]);
assert.deepEqual([proposal.firstMs,proposal.lastMs,proposal.frameCount],[0,100,2]);
assert.deepEqual(draft,original);
move[1].positions.desk[0]=5;
move[0].landmarks.nw[0]=6;
assert.throws(()=>{proposal.proposal.delta[0]=1});
assert.throws(()=>proposal.proposal.ids.push('chair'));
assert.throws(()=>proposal.visible.pop());
assert.throws(()=>approveStudio(draft,structuredClone(proposal)));
assert.throws(()=>approveStudio(structuredClone(draft),proposal));
const accepted=approveStudio(draft,proposal);
assert.throws(()=>approveStudio(draft,proposal));
assert.throws(()=>approveStudio(accepted,proposal));
assert.deepEqual(draft,original);
const shifted=['desk','monitorLeft','monitorRight','deskPlant','lamp','keyboard','drawers'];
assert.deepEqual([...proposal.proposal.ids].sort(),shifted.sort());
for(const [id,item] of Object.entries(draft.objects)){
 const expected=structuredClone(item);
 if(shifted.includes(id))expected.position[0]+=.20;
 if(id==='desk')expected.block[0]+=.20;
 assert.deepEqual(accepted.objects[id],expected,id)
}
assert.equal(replayStudio(accepted,pair(.20)).decision,'unchanged');
accepted.objects.chair.position[1]=10;
assert.deepEqual(draft,original);
console.log('PASS desk review, one explicit approval, six attachments, blocker, stationary objects and private copies');

for(const hidden of ['monitorLeft','monitorRight']){
 const result=reject(pair(0,0,hidden),'unresolved');
 assert.deepEqual(result.unresolved,[hidden]);
 assert.deepEqual(result.visible,[hidden==='monitorLeft'?'monitorRight':'monitorLeft']);
 assert.deepEqual(draft,original)
}
reject(pair(.2,0,'monitorRight'));
reject(pair(0,0,'desk'));
reject([frame(0,0,0,'monitorLeft'),frame(1,0,0,'monitorRight')]);
reject(pair(0,.20),'realign');
reject(pair(.20,.20),'realign');
reject(pair(),'unchanged');
const uncertain=[
 f=>{delete f.landmarks.sw},
 f=>{f.landmarks.sw=[.2,0,0]},
 f=>{f.landmarks.nw=[0,Infinity,0]},
 f=>{f.positions.monitorRight=f.positions.monitorLeft},
 f=>{f.positions={desk:f.positions.desk,screen:f.positions.monitorLeft}},
 f=>{f.positions.desk[1]=NaN},
 f=>{f.positions.desk=[,,]},
 f=>{f.positions.monitorLeft[0]+=.03},
 f=>{f.positions.desk[2]+=.2},
 f=>{for(const p of Object.values(f.positions))p[1]+=.2}
];
for(const alter of uncertain){
 const batch=pair(.2);
 batch.forEach(alter);
 reject(batch)
}
reject(pair(.01));
reject(pair(2));
reject([frame(0),frame(1,.2)]);
reject([frame(0,.2),frame(1),frame(2)]);
reject([frame(0,.2),frame(1,.21)]);
console.log('PASS camera shifts, ambiguous landmarks, partial or conflicting identities, uncertainty and hidden notes');

const series=Array.from({length:601},(_,i)=>frame(i,i>0?-.15:0));
const ordered=replayStudio(draft,series);
assert.equal(ordered.decision,'propose');
assert.deepEqual(ordered.proposal.delta,[-.15,0,0]);
assert.deepEqual([ordered.firstMs,ordered.lastMs,ordered.frameCount],[0,60000,601]);
assert.deepEqual(replayStudio(draft,[...series].reverse()),ordered);
const late=[...series.slice(1),series[0],structuredClone(series[50])];
assert.deepEqual(replayStudio(draft,late),ordered);
reject([frame(0,0,.2),...series.slice(1)],'realign');
reject([frame(0,.2),frame(0,.2)]);
reject([...series,frame(1,.2)]);
reject([frame(0),frame(2)]);
reject([frame(1),frame(2)]);
for(const timeMs of [0,501,-1,Infinity,null])reject([frame(0),{...frame(1),timeMs}]);
for(const seq of [0,-1,1.3,Infinity,null])reject([frame(0),{...frame(1),seq}]);
reject([]);
reject(null);
reject(Array(4097).fill(frame(0)));
console.log('PASS time zero, 601 frames, latched early shift, reverse order, late and duplicate input, gaps and bounds');

const stale=replayStudio(draft,pair(.2));
draft.objects.desk.position[0]+=.05;
assert.throws(()=>approveStudio(draft,stale));
draft.objects.desk.position[0]=original.objects.desk.position[0];
assert.throws(()=>approveStudio(draft,stale));
const next=createStudioDraft(sample);
const displaced=replayStudio(next,pair(.2));
assert.equal(replayStudio(next,pair(0,.2)).decision,'realign');
assert.throws(()=>approveStudio(next,displaced));
next.objects.monitorRight.parentId='chair';
assert.throws(()=>replayStudio(next,pair(.2)));
assert.deepEqual(sample,baseline);
assert.deepEqual(createStudioDraft(sample).objects,baseline.objects);
console.log('PASS stale edits, superseded approvals, invalid parents and untouched reference');
