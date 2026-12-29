import {test} from 'node:test';
import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import {prepareStudio01,studioLayout} from '../modules/ddd-studio-package-v1.js';
import {verifyStudio01} from '../modules/ddd-studio-reference-v1.js';
import {checkMove,checkPlacement,checkWalk,poseLayout} from '../modules/ddd-studio-motion-v1.js';

const bytes=await readFile(new URL('../assets/ddd-room-v1/studio.glb',import.meta.url));
const {r0,r1}=await prepareStudio01(bytes),reference=await verifyStudio01(bytes);
const pose=(x=0,z=0,yaw=0)=>({x,z,yaw});
const shifted={desk:pose(200000)},chair={chair:pose(2100000)};
const clear={...chair,desk:pose(0,900000)},turned={...chair,desk:pose(0,900000,90)};

test('the reviewed desk journal reproduces R1 exactly, clears the vacated strip and leaves R0 immutable',()=>{
 const saved=JSON.stringify(r0);
 assert.equal(checkMove(r0,{},shifted),true);
 const moved=poseLayout(r0,shifted);
 assert.equal(JSON.stringify(moved),JSON.stringify(r1));
 assert.equal(JSON.stringify(poseLayout(r0,{chair:pose()})),saved);
 assert.deepEqual(moved.objects.chair,r0.objects.chair);
 assert.deepEqual(['monitorLeft','monitorRight'].map(k=>moved.objects[k].world.xyzUm[0]),[137000,822000]);
 const probe=(layout,x)=>layout.objects.desk.block.cornersUm.some(([a])=>a<=x);
 assert.ok(probe(r0,-600000)&&!probe(moved,-600000));
 assert.equal(checkMove(r0,shifted,{}),true);
 assert.equal(JSON.stringify(r0),saved);
});

test('a placed desk rotates around its own offset pivot with all six attachments and recomputed corners',()=>{
 for(const [a,b] of [[{},chair],[chair,clear],[clear,turned],[turned,clear],[clear,chair],[chair,{}]]){
  assert.equal(checkMove(r0,a,b),true);
 }
 const state=poseLayout(r0,turned);
 const children=Object.values(state.objects).filter(o=>o.parentId==='desk');
 assert.equal(children.length,6);
 for(const child of children){
  const [x,y,z]=r0.objects[child.id].local.xyzUm;
  assert.deepEqual(child.local,r0.objects[child.id].local);
  assert.deepEqual(child.world,{xyzUm:[323000+z,385750+y,-870000-x],yawDeg:90});
  assert.equal(child.evidence.world,'derived');
 }
 assert.deepEqual(state.objects.desk.block.cornersUm,
  [[-79000,165000],[-79000,-1905000],[725000,-1905000],[725000,165000]]);
 assert.deepEqual(state.objects.chair.world.xyzUm,[2273760,552434,-901026]);
 const unordered=structuredClone(r0);
 unordered.objects=Object.fromEntries(Object.entries(unordered.objects).reverse());
 assert.equal(JSON.stringify(poseLayout(unordered,turned)),JSON.stringify(state));
});

test('a valid endpoint cannot authorize a wall-crossing turn or a jump through a blocker',()=>{
 const half={desk:pose(0,0,180)};
 assert.equal(JSON.stringify(poseLayout(r0,half)),JSON.stringify(studioLayout(reference,{yawDeg:180})));
 for(const target of [half,{chair:pose(0,0,90)},{floorPlant:pose(5000000)},{chair:pose(0,240000,180)}]){
  assert.equal(checkPlacement(poseLayout(r0,target)),true);
  assert.throws(()=>checkMove(r0,{},target),/movement path/);
 }
 // Translation and turn together fail above. Moving first gives the corner clearance to turn.
 const staged={chair:pose(0,240000)};
 assert.ok(checkMove(r0,{},staged));
 assert.ok(checkMove(r0,staged,{chair:pose(0,240000,180)}));
 const rotated=poseLayout(r0,{chair:pose(0,240000,180)});
 assert.deepEqual(rotated.objects.chair.block.cornersUm[0],[527520,-259052]);
});

test('avatar steps and turns cover hands and feet, capped entrance and hidden furniture',()=>{
 const original=structuredClone(r0);
 original.objects.coffeeTable.hidden=true;
 for(const [a,b] of [[[-1090000,-700000,0],[-1090000,1500000,0]],[[0,1850000,0],[0,1850000,180]]]){
  assert.equal(checkWalk(original,a,a),true);
  assert.equal(checkWalk(original,b,b),true);
  assert.throws(()=>checkWalk(original,a,b));
 }
 assert.throws(()=>checkWalk(r0,[2200000,-400000,0],[2200000,-2500000,0]));
 // A hand grazes the south wall near 91.45°. Endpoints and halfway are
 // legal. A 100 µm shift away from that wall clears the full arc.
 for(const yaw of [90,135,180]){
  const a=[0,1684950,yaw];
  assert.equal(checkWalk(r0,a,a),true);
 }
 assert.throws(()=>checkWalk(r0,[0,1684950,90],[0,1684950,180]));
 assert.ok(checkWalk(r0,[0,1684850,90],[0,1684850,180]));
 assert.ok(checkWalk(r1,[520000,1390000],[1800000,200000]));
 assert.ok(checkWalk(r1,[520000,1390000,355],[520000,1390000,5]));
 assert.throws(()=>checkWalk(r1,[0,NaN],[0,0]));
});

test('never obstruct the aisle or enclose an otherwise fitting actor',()=>{
 const actor=[2100000,-1700000,7];
 assert.equal(checkPlacement(r0,actor),true);
 assert.equal(checkWalk(poseLayout(r0,chair),actor,actor),true);
 assert.throws(()=>checkMove(r0,{},chair,actor),/clear path/);
 assert.throws(()=>checkMove(r0,{},{chair:pose(2000000,500000)}));
 assert.throws(()=>checkMove(r0,{},{sofa:pose(-1)}));
 assert.throws(()=>checkMove(r0,{},{...chair,...shifted}));
});

test('actors, nested supports, cycles, mutation and malformed poses cannot enter the transform map',()=>{
 const duplicate=structuredClone(r0);
 duplicate.objects.monitorLeft.parentId=['desk','chair'];
 assert.throws(()=>poseLayout(duplicate,{}));
 duplicate.objects.desk.parentId='desk';
 assert.throws(()=>poseLayout(duplicate,{}));
 for(const target of [{actor:pose()},{desk:pose(0,0,45)},{desk:pose(false)},{chair:pose(0.001)},
  {chair:pose(0,0,NaN)},{monitorLeft:pose(100)},{desk:{...pose(),extra:1}},{desk:{get x(){return 3},z:0,yaw:0}}]){
  assert.throws(()=>poseLayout(r0,target));
 }
 assert.throws(()=>poseLayout(r1,shifted));
});
