// Run with node --test tests/ddd-studio-package-v1.mjs in the Cloud checkout.
import assert from 'node:assert/strict';
import {createHash} from 'node:crypto';
import {readFile} from 'node:fs/promises';
import {test} from 'node:test';
import {verifyStudio01} from '../modules/ddd-studio-reference-v1.js';
import {prepareStudio01,studioLayout} from '../modules/ddd-studio-package-v1.js';

const raw=await readFile(new URL('../assets/ddd-room-v1/studio.glb',import.meta.url));
const sample=await verifyStudio01(raw);
const {r0,r1}=await prepareStudio01(raw);
const shiftUm=200000;
const rotated=studioLayout(sample,{shiftUm,yawDeg:180});
const digest=layout=>createHash('sha256').update(JSON.stringify(layout)).digest('hex');
const attachments=['deskPlant','drawers','keyboard','lamp','monitorLeft','monitorRight'];

test('approved replay, archived R0 and offset half turn match independent HomeServer digests',async()=>{
 assert.equal(digest(r0),'f9d61a157fb4ba00283ecafcf4ebe541d5f18ae77ab7a36c212568342a2abbb8');
 assert.equal(digest(r1),'bed7adbb21fe1e3f295e1ba88cf53d9cb6791e8f503179882c435d306571c1d2');
 assert.equal(digest(rotated),'b598bc1da76d540287c21af681335c831b7fdb392601bc687253caf7f73915b2');
 assert.deepEqual(await prepareStudio01(raw),{r0,r1});
 assert.deepEqual(studioLayout(sample),r0);
 assert.deepEqual(studioLayout(sample,{shiftUm}),r1);
 assert.equal(r0.baseSha256,sample.sha256);
 assert.equal(Object.keys(r1.objects).length,21);
 assert.equal(new Set(Object.values(r1.objects).map(o=>o.surfaceId)).size,21);
 assert.doesNotMatch(JSON.stringify(r1),/actor|avatar|pose|joints|nodeIndex|history|device|capture|https?:/);
 assert.equal(r1.source,'sample-draft');
 assert.equal(r1.objects.desk.evidence.world,'edit');
 assert.equal(r1.objects.monitorRight.evidence.world,'derived');
 assert.equal(r1.objects.monitorRight.evidence.local,'sample');
 assert.equal(r1.objects.chair.evidence.world,'sample');
});

test('local attachment records survive the move, half turn, undo, redo and a fresh reload',()=>{
 const children=Object.keys(r0.objects).filter(id=>r0.objects[id].parentId==='desk');
 assert.deepEqual(children,attachments);
 for(const id of Object.keys(r0.objects)){
  const obj=r0.objects[id];
  const next=r1.objects[id];
  if(id!=='desk'&&!children.includes(id)){
   assert.deepEqual(next,obj);
   assert.deepEqual(rotated.objects[id],obj);
   continue;
  }
  const [x,y,z]=obj.world.xyzUm;
  assert.deepEqual(next.world.xyzUm,[x+shiftUm,y,z]);
  if(id==='desk')continue;
  assert.deepEqual(next.local,obj.local);
  const turned=rotated.objects[id];
  assert.deepEqual(turned.local,obj.local);
  assert.deepEqual(turned.world,{xyzUm:[523000-(x-323000),y,-1770000-(z+1770000)],yawDeg:180});
 }
 for(const [state,left,right] of [[r0,-63000,622000],[r1,137000,822000],[rotated,909000,224000]]){
  assert.equal(state.objects.monitorLeft.world.xyzUm[0],left);
  assert.equal(state.objects.monitorRight.world.xyzUm[0],right);
  assert.equal(Math.abs(left-right),685000);
 }
 const undo=studioLayout(sample,{shiftUm}),redo=studioLayout(sample,{shiftUm,yawDeg:180});
 assert.deepEqual(undo,r1);
 assert.deepEqual(JSON.parse(JSON.stringify(redo)),rotated);
 redo.objects.monitorRight.local.xyzUm[0]=7;
 assert.deepEqual(studioLayout(sample,{shiftUm,yawDeg:180}),rotated);
 assert.deepEqual(studioLayout(sample),r0);
});

test('all four corners move together and the declared interior aisle remains unobstructed',()=>{
 const first=[[-712000,-2172000],[1358000,-2172000],[1358000,-1368000],[-712000,-1368000]];
 const moved=first.map(([x,z])=>[x+shiftUm,z]);
 assert.deepEqual(r0.objects.desk.block.cornersUm,first);
 assert.deepEqual(r1.objects.desk.block.cornersUm,moved);
 assert.deepEqual(rotated.objects.desk.block.cornersUm,[...moved.slice(2),...moved.slice(0,2)]);
 for(const dx of [-250000,0,200000,250000])for(const yawDeg of [0,180]){
  const state=studioLayout(sample,{shiftUm:dx,yawDeg});
  const blocks=Object.values(state.objects).filter(o=>o.block);
  assert.equal(blocks.length,6);
  const {pathUm,clearanceUm}=state.routes[0];
  for(let i=1;i<pathUm.length;i++){
   const a=pathUm[i-1],b=pathUm[i];
   assert.ok(a[0]===b[0]||a[1]===b[1]);
   for(const {block} of blocks){
    const gap=[0,1].map(k=>{
     const bounds=block.cornersUm.map(v=>v[k]);
     return Math.max(0,Math.min(...bounds)-Math.max(a[k],b[k]),Math.min(a[k],b[k])-Math.max(...bounds));
    });
    assert.ok(Math.hypot(...gap)>=clearanceUm);
   }
  }
 }
});

test('reject substituted bases, forged references and unsupported edit channels',async()=>{
 const corrupt=Buffer.from(raw);
 corrupt[corrupt.length-1]^=1;
 await assert.rejects(prepareStudio01(corrupt));
 assert.throws(()=>studioLayout(structuredClone(sample)));
 for(const bad of [{yawDeg:90},{yawDeg:'180'},{shiftUm:250001},{shiftUm:NaN},
                   {shiftUm:0.5},{shiftUm:true},{moveChair:true},null,[],0]){
  assert.throws(()=>studioLayout(sample,bad));
 }
});
