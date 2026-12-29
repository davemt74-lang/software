// node --test tests/ddd-studio-edits-v1.mjs
import {test} from 'node:test';
import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import {verifyStudio01} from '../modules/ddd-studio-reference-v1.js';
import {studioLayout} from '../modules/ddd-studio-package-v1.js';
import {poseLayout} from '../modules/ddd-studio-motion-v1.js';
import {
 applySteps,blank,inventorySteps,step,supportLock,ambiguous,valueOf,surfaceAction,start,zero
} from '../modules/ddd-studio-edits-v1.js';

const asset=await readFile(new URL('../assets/ddd-room-v1/studio.glb',import.meta.url));
const ref=await verifyStudio01(asset),r0=studioLayout(ref);
const room='studio-A';
const entry=id=>({id,parentId:r0.objects[id]?.parentId??null,label:'screen-1'});
const zone=(i,extra={})=>({
 id:'zone'+(i+1),space:'studio01-floor-um',label:'Area '+(i+1),
 x:-1600000+(i%4)*800000,z:-1600000+Math.floor(i/4)*800000,w:650000,d:650000,...extra
});
const zones=n=>Array.from({length:n},(_,i)=>zone(i));
const inventory=(objects,areas=[],key=room)=>({
 room:key,objectCount:objects.length,areaCount:areas.length,objects,areas
});
const move=()=>step('desk','pose',{x:200000,z:0,yaw:0},'suggestion');

test('accept 15 and 16 complete floor zones, reject 17, duplicate IDs and truncated counts atomically',()=>{
 const before=applySteps(r0,blank(),[step('monitorRight','note','Existing note')]);
 const copy=structuredClone(before);
 for(const n of [15,16]){
  const data=inventory([],zones(n));
  const changes=inventorySteps(data,r0,room);
  assert.equal(changes.length,n);
  const doc=applySteps(r0,before,changes);
  assert.deepEqual(Object.keys(doc.zones),data.areas.map(area=>area.id));
  for(const {id,space,...rest} of data.areas){
   assert.deepEqual(doc.zones[id],rest);
   assert.equal(ambiguous(doc.zones,id),false);
   assert.equal(doc.marks[id+'.zone'].source,'import');
  }
 }
 for(const input of [
  inventory([],zones(17)),
  inventory([],[zone(0),zone(0)]),
  {...inventory([],zones(16)),areaCount:17},
  {...inventory([],zones(16)),areaCount:15},
  {...inventory([],zones(15)),areaCount:'15'},
  inventory([],[zone(0,{id:'zone01'})]),
  inventory([],[zone(0,{id:'zone0'})]),
  inventory([],[zone(0,{id:'zone17'})]),
  inventory([],[])
 ])assert.throws(()=>applySteps(r0,before,inventorySteps(input,r0,room)),/full/);
 assert.deepEqual(before,copy);
});

test('all 21 sample identities survive. No silent truncation at 31, 32 or 33 objects',()=>{
 const known=Object.keys(r0.objects).map(entry);
 const steps=inventorySteps(inventory(known),r0,room);
 assert.equal(steps.length,21);
 assert.deepEqual(steps.map(s=>s.id),known.map(o=>o.id));
 // A wider ID table isolates the inventory count rule from the 21-object
 // Studio allowlist. These extra IDs cannot be applied to a Studio 01 room.
 const table=structuredClone(r0);
 const list=known.slice();
 for(let i=21;i<33;i++){
  const object=entry('new'+i);
  table.objects[object.id]=object;
  list.push(object);
 }
 for(const n of [31,32,33]){
  const data=inventory(list.slice(0,n));
  assert.throws(()=>inventorySteps(data,r0,room),/full/);
  if(n>32)assert.throws(()=>inventorySteps(data,table,room),/full/);
  else assert.deepEqual(inventorySteps(data,table,room).map(s=>s.id),data.objects.map(o=>o.id));
 }
 assert.throws(()=>inventorySteps(inventory([...known,known[0]]),r0,room),/full/);
 assert.throws(()=>inventorySteps({...inventory(known),objectCount:32},r0,room),/full/);
});

test('matching labels stay room-scoped and inert across reorder, cover and relabel',()=>{
 const left=entry('monitorLeft'),right=entry('monitorRight');
 const a=inventory([left,right]),b=inventory([right,left],[],'studio-B');
 const aDoc=applySteps(r0,blank(),inventorySteps(a,r0,room));
 const bDoc=applySteps(r0,blank(),inventorySteps(b,r0,b.room));
 assert.throws(()=>inventorySteps(a,r0,b.room));
 assert.throws(()=>inventorySteps(b,r0,room));
 const partial=inventory([{...right,label:'Seat',visible:false}]);
 const changed=applySteps(r0,aDoc,inventorySteps(partial,r0,room));
 assert.equal(valueOf(changed,right.id,'label'),'Seat');
 assert.equal(valueOf(changed,left.id,'label'),'screen-1');
 assert.equal(valueOf(aDoc,right.id,'label'),'screen-1');
 assert.equal(valueOf(bDoc,right.id,'label'),'screen-1');
 assert.deepEqual(poseLayout(r0,changed.poses),r0);
 for(const id of [left.id,right.id])assert.equal(r0.objects[id].parentId,'desk');
 for(const parentId of ['chair','monitorLeft','desk2',null]){
  assert.throws(()=>inventorySteps(inventory([{...left,parentId}]),r0,room));
 }
 for(const id of ['__proto__','constructor','toString','desk.unknown','monitorleft','monitorRight '])
  assert.throws(()=>inventorySteps(inventory([{...left,id}]),r0,room));
});

test('import projects labels and floor zones only, stripping skill targets, approvals and actions',()=>{
 const rights={
  approved:true,device:'private-marker',source:'owner',role:'agent',skill:'private-marker',
  reference:'private-marker',note:'private-marker',action:'open',lock:true,authority:'owner',
  pose:{x:50000,z:0,yaw:180},carried:true,permissions:['private-marker']
 };
 const input={...inventory([{...entry('monitorLeft'),...rights}],[zone(0,rights)]),...rights};
 const before=blank(),inputCopy=structuredClone(input);
 const changes=inventorySteps(input,r0,room);
 assert.deepEqual(input,inputCopy);
 assert.deepEqual(before,blank());
 assert.equal(changes.length,2);
 const {space,id,...area}=zone(0);
 assert.deepEqual(changes.map(({at,...s})=>s),[
  {id:'monitorLeft',field:'label',value:'screen-1',source:'import'},
  {id,field:'zone',value:area,source:'import'}
 ]);
 const doc=applySteps(r0,before,changes);
 assert.doesNotMatch(JSON.stringify(doc),/private-marker|approved|skill|permission|carried|action/);
 assert.equal(valueOf(doc,'monitorLeft','support'),false);
 assert.equal(valueOf(doc,'monitorLeft','lock'),false);
 assert.deepEqual(doc.poses,{});
 assert.deepEqual(doc.notes,{});
});

test('camera coordinates cannot establish floor zones, overlapping floor zones remain ambiguous',()=>{
 const apply=areas=>applySteps(r0,blank(),inventorySteps(inventory([entry('desk')],areas),r0,room));
 for(const patch of [
  {space:'pixels'},{space:'normalized'},{space:'camera-rect'},{space:undefined},
  {x:0.1},{z:Infinity},{w:'650000'},{w:0},{d:-1},{d:NaN},{w:5880001},{d:4380001},
  {x:2615001},{z:-1865001},{label:'  '},{label:'bad\narea'}
 ])assert.throws(()=>apply([zone(0),zone(1,patch)]));
 const at=x=>[zone(0,{x:0}),zone(1,{x})];
 const edges=apply(at(650000));
 assert.equal(ambiguous(edges.zones,'zone1'),false);
 const overlap=apply(at(649999));
 assert.ok(ambiguous(overlap.zones,'zone1')&&ambiguous(overlap.zones,'zone2'));
 assert.deepEqual(poseLayout(r0,overlap.poses),r0);
 const revised=applySteps(r0,overlap,[step('zone1','zone',null)]);
 assert.equal(valueOf(revised,'zone1','zone'),null);
 assert.equal(ambiguous(revised.zones,'zone2'),false);
 assert.equal(ambiguous(overlap.zones,'zone2'),true);
});

test('each decision keeps its own authority and source. A locked child stops the entire desk group',()=>{
 const id='monitorRight';
 const steps=[
  step(id,'label','Review display'),step(id,'note','Keep on the right'),step(id,'support',true),
  step(id,'lock',true)
 ];
 steps.forEach((change,i)=>change.at=i);
 const locked=applySteps(r0,blank(),steps,start,'pc');
 assert.equal(supportLock(locked,r0,'desk'),id);
 assert.equal(supportLock(locked,r0,'chair'),undefined);
 assert.equal(locked.marks[id+'.label'].at,0);
 for(const source of ['owner','import','suggestion','revert'])
  assert.throws(()=>applySteps(r0,locked,[{...move(),source}]),/Unlock/);
 assert.equal(locked.marks['desk.pose'],undefined);
 const approved=applySteps(r0,locked,[step(id,'lock',false),move()],start,'tablet');
 for(const field of ['label','support','note'])
  assert.deepEqual(approved.marks[id+'.'+field],locked.marks[id+'.'+field]);
 assert.equal(valueOf(approved,id,'note'),'Keep on the right');
 assert.equal(valueOf(approved,id,'support'),true);
 assert.equal(approved.marks['desk.pose'].authority,'owner');
 assert.equal(approved.marks['desk.pose'].source,'suggestion');
 assert.equal(approved.marks['desk.pose'].device,'tablet');
 for(const item of Object.values(r0.objects).filter(o=>o.parentId==='desk')){
  const mark=approved.marks[item.id+'.pose'];
  assert.equal(mark.authority,'derived');
  assert.equal(mark.source,'support');
  assert.equal(mark.uncertainty,'digital-only');
  assert.equal(mark.at,approved.marks['desk.pose'].at);
 }
 assert.equal(approved.marks['chair.pose'],undefined);
 assert.deepEqual(poseLayout(r0,approved.poses),studioLayout(ref,{shiftUm:200000}));
 const undone=applySteps(r0,approved,[step('desk','pose',zero(),'revert')]);
 assert.deepEqual(undone.poses,{});
 assert.deepEqual(undone.notes,locked.notes);
 assert.equal(undone.marks['desk.pose'].source,'revert');
 assert.equal(valueOf(locked,id,'lock'),true);
});

test('roles, parents and field limits are enforced atomically, even in a mixed batch',()=>{
 const seed=applySteps(r0,blank(),[step('chair','label','Seat')]);
 const copy=structuredClone(seed);
 for(const bad of [
  step('chair','support',true),step('desk','support',true),step('chair','role','desk'),
  step('monitorLeft','support','desk'),step('monitorRight','pose',zero()),step('floor','pose',zero()),
  step('desk','lock','yes'),step('desk','pose',{x:0,z:0,yaw:45}),step('desk','label','a'.repeat(49)),
  step('desk','note','a'.repeat(1001)),step('desk','label','x\u202ey'),step('desk','note','x\u0000y'),
  step('desk','label','ignored','tracking'),step('desk','grant',true),
  {...move(),at:-1},{...move(),at:NaN},{...move(),at:2**53}
 ]){
  assert.throws(()=>applySteps(r0,seed,[move(),bad]));
  assert.deepEqual(seed,copy);
 }
 const repeated=Array.from({length:64},()=>step('desk','label','🎉'.repeat(48)));
 assert.equal(valueOf(applySteps(r0,seed,repeated),'desk','label'),'🎉'.repeat(48));
 assert.throws(()=>applySteps(r0,seed,[...repeated,move()]));
});

test('approved steps do not retain caller-owned pose or zone values',()=>{
 const changes=[move(),...inventorySteps(inventory([],zones(1)),r0,room)];
 const approved=applySteps(r0,blank(),changes);
 const taken=structuredClone(approved);
 changes[0].value.x=9000000;
 changes[1].value.w=0;
 changes[1].value.label='Different';
 assert.deepEqual(approved,taken);
});

function controller(t){
 const ticket=Object.freeze({}),cancel=new AbortController();
 const target=[room,'head-A','monitorRight'];
 const state={current:true,allowed:true,reads:0,checked:0,opened:0,removals:0,cancels:0};
 const host={
  reference(...args){assert.deepEqual(args,target);state.reads++;return ticket},
  valid(token,...args){
   assert.equal(token,ticket);assert.deepEqual(args,target);state.checked++;return state.allowed;
  },
  open(token,...args){
   assert.equal(token,ticket);assert.deepEqual(args,target);state.opened++;return true;
  },
  cancel(token){assert.equal(token,ticket);state.cancels++}
 };
 t.after(()=>cancel.abort());
 const bind=()=>surfaceAction(host,...target,()=>state.current,cancel.signal,()=>state.removals++);
 return {ticket,host,state,cancel,bind};
}

test('a deliberate Canvas action rechecks the exact record, room, revision and object on every click',t=>{
 const {bind,state,cancel}=controller(t);
 const action=bind();
 assert.equal(state.opened,0);
 assert.equal(state.reads,1);
 const initialChecks=state.checked;
 assert.equal(action.open(),true);
 assert.equal(state.opened,1);
 assert.ok(state.checked>initialChecks);
 state.allowed=false;
 assert.ok(!action.open());
 state.allowed=true;
 assert.ok(!action.open());
 cancel.abort();action.stop();
 assert.equal(state.opened,1);
 assert.equal(state.cancels,1);
 assert.equal(state.removals,1);
});

test('lost access removes a visible Canvas reference without any action or silent reactivation',async t=>{
 const {bind,state}=controller(t);
 const action=bind();
 state.current=false;
 await new Promise(done=>setTimeout(done,300));
 assert.equal(state.removals,1);
 assert.equal(state.cancels,1);
 state.current=true;
 assert.ok(!action.open());
 assert.equal(state.opened,0);
});

test('an inactive editor never requests a record, and host exceptions close the action',t=>{
 for(const inactive of ['aborted','changed']){
  const {cancel,bind,state}=controller(t);
  if(inactive==='aborted')cancel.abort();
  else state.current=false;
  assert.equal(bind(),null);
  assert.equal(state.reads,0);
 }
 for(const fn of ['valid','open','cancel']){
  const {host,bind,state}=controller(t);
  const action=bind();
  host[fn]=()=>{throw Error('private-marker')};
  if(fn==='cancel')state.allowed=false;
  assert.ok(!action.open());
  assert.equal(state.removals,1);
  assert.equal(state.opened,0);
  action.stop();
  assert.equal(state.removals,1);
 }
});
