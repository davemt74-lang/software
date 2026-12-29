// node --test tests/ddd-studio-conflict-v1.mjs
import assert from 'node:assert/strict';
import {test} from 'node:test';
import {createHash} from 'node:crypto';
import {readFile} from 'node:fs/promises';
import {verifyStudio01} from '../modules/ddd-studio-reference-v1.js';
import {studioLayout} from '../modules/ddd-studio-package-v1.js';
import {reviewStudioConflict,resolveStudioConflict} from '../modules/ddd-studio-conflict-v1.js';

const base=await verifyStudio01(await readFile(new URL('../assets/ddd-room-v1/studio.glb',import.meta.url)));
const confirmed=studioLayout(base,{shiftUm:100000});
const keep={'desk.shiftUm':'keep-mine','desk.yawDeg':'keep-mine'};
const take={'desk.shiftUm':'accept-proposed','desk.yawDeg':'accept-proposed'};
const mixed={...keep,'desk.yawDeg':'accept-proposed'};

function fixture(){
 const scope={owner:'d',profile:'private',vault:'pc1',site:'home',room:'studio',
  device:'desktop',generation:4,permission:8};
 const head={revision:2,digest:'a'.repeat(64)},prior={revision:1,digest:'b'.repeat(64)};
 const state={scope,devices:['desktop','phone'],deleted:false,head,predecessors:[prior],
  layoutSha256:createHash('sha256').update(JSON.stringify(confirmed)).digest('hex')};
 const record=(source,parent,device,timeMs,layout)=>({
  source,scope:{...scope},parent:{...parent},layout,
  fields:{shiftUm:{device,timeMs,editor:'d'},yawDeg:{device,timeMs:timeMs+1,editor:'d'}}});
 const input={
  approved:record('approved',head,'desktop',12,structuredClone(confirmed)),
  mine:record('mine',prior,'phone',0,studioLayout(base,{shiftUm:200000})),
  scan:record('synthetic-scan',head,'desktop',9000000,studioLayout(base,{shiftUm:-10000,yawDeg:180}))
 };
 return {state,input,start:()=>reviewStudioConflict(base,()=>state,input)};
}

test('immutable comparison identifies each field, edit origin, timestamp and device without preferring the newest',async()=>{
 const f=fixture();
 const original=structuredClone(f.input);
 const review=await f.start();
 assert.deepEqual(f.input,original);
 assert.deepEqual(review.fields.map(field=>field.id),['desk.shiftUm','desk.yawDeg']);
 assert.deepEqual(review.parent,f.state.head);
 assert.deepEqual(review.origins,{mine:f.state.predecessors[0],scan:f.state.head});
 const [x,yaw]=review.fields;
 assert.equal(x.disputed,true);
 assert.equal(x.approved.value,100000);
 assert.deepEqual(x.mine,{source:'mine',value:200000,editor:'d',timeMs:0,device:'phone'});
 assert.deepEqual(yaw.scan,{source:'synthetic-scan',value:180,editor:'d',timeMs:9000001,device:'desktop'});
 assert.throws(()=>{review.origins.mine.revision=2});
 assert.throws(()=>{x.mine.value=0});
 assert.throws(()=>{review.fields.pop()});
 assert.equal(review.layout,undefined);
 f.input.mine.layout.edit.shiftUm=-100;
 f.input.mine.fields.shiftUm.device='desktop';
 const result=resolveStudioConflict(review,keep);
 assert.equal(result.state,'prepared');
 assert.deepEqual(result.layout,original.mine.layout);
 assert.deepEqual(result.parent,review.parent);
 assert.deepEqual(result.origins,review.origins);
 assert.equal(x.mine.device,'phone');
 assert.throws(()=>{result.layout.objects.monitorRight.parentId=null});
 assert.throws(()=>resolveStudioConflict(review,take));
});

test('mixed decisions recompute the offset parent, six children and blocker from the verified sample',async()=>{
 const review=await fixture().start();
 const partial=resolveStudioConflict(review,{...keep,'desk.yawDeg':'unresolved'});
 assert.deepEqual(partial,{state:'unresolved',unresolved:['desk.yawDeg']});
 const resolved=resolveStudioConflict(review,mixed);
 assert.deepEqual(resolved.layout,studioLayout(base,{shiftUm:200000,yawDeg:180}));
 assert.deepEqual(resolved.decisions,mixed);
 assert.deepEqual(Object.keys(resolved).sort(),['decisions','fields','layout','origins','parent','scope','state']);
 assert.deepEqual(resolved.fields,review.fields);
 assert.equal(resolved.scope.device,'desktop');
 assert.deepEqual(resolveStudioConflict(await fixture().start(),take).layout,
  studioLayout(base,{shiftUm:-10000,yawDeg:180}));
});

test('each changed field needs an explicit decision, including one-sided and identical changes',async()=>{
 const f=fixture();
 f.input.mine.layout=structuredClone(confirmed);
 let review=await f.start();
 assert.throws(()=>resolveStudioConflict(review,{}));
 assert.deepEqual(resolveStudioConflict(review,keep),{state:'unchanged'});
 f.input.mine.layout=structuredClone(f.input.scan.layout);
 review=await f.start();
 assert.ok(review.fields.every(field=>!field.disputed));
 assert.throws(()=>resolveStudioConflict(review,{'desk.shiftUm':'keep-mine'}));
 assert.equal(resolveStudioConflict(review,take).state,'prepared');
 f.input.mine.layout=structuredClone(confirmed);
 f.input.scan.layout=structuredClone(confirmed);
 review=await f.start();
 assert.deepEqual(review.fields,[]);
 assert.deepEqual(resolveStudioConflict(review,{}),{state:'unchanged'});
});

test('scope changes invalidate even previously displayed choices and delayed reviews',async()=>{
 for(const patch of [
  s=>s.deleted=true,s=>s.scope.owner='other',s=>s.scope.profile='other',s=>s.scope.room='other',
  s=>s.scope.site='other',s=>s.scope.vault='other',s=>s.scope.generation++,s=>s.scope.permission++,
  s=>s.scope.device='phone',s=>s.head.revision++,s=>s.head.digest='c'.repeat(64),
  s=>s.predecessors=[],s=>s.devices=['desktop']
 ]){
  const f=fixture(),review=await f.start();
  patch(f.state);
  assert.throws(()=>resolveStudioConflict(review,mixed));
  Object.assign(f.state,fixture().state);
  assert.throws(()=>resolveStudioConflict(review,mixed),'old review cannot revive');
  const g=fixture(),delayed=g.start();
  patch(g.state);
  await assert.rejects(delayed);
 }
});

test('refuse unknown or deleted parents, changed references and substituted or malformed fields',async()=>{
 for(const tamper of [
  f=>f.state.deleted=true,f=>f.state.head.revision=0,f=>f.state.predecessors=[],
  f=>f.state.predecessors.push({...f.state.predecessors[0],digest:'e'.repeat(64)}),
  f=>f.input.mine.parent.digest='0'.repeat(64),f=>f.input.approved.parent=f.input.mine.parent,
  f=>f.input.approved.layout=studioLayout(base),f=>f.input.scan.layout.baseSha256='a'.repeat(64),
  f=>f.input.mine.source='approved',f=>f.input.mine.scope.room='twin',
  f=>f.input.scan.fields.shiftUm.device='stranger',f=>f.input.mine.fields.yawDeg.editor='guest',
  f=>f.input.scan.fields.yawDeg.timeMs=-1,f=>f.input.mine.layout.objects.monitorLeft.id='monitorRight',
  f=>f.input.mine.layout.objects.monitorLeft.parentId='chair',
  f=>f.input.scan.layout.objects.desk.block.cornersUm[0][1]++,
  f=>delete f.input.mine.layout.objects.monitorRight,
  f=>f.input.scan.layout.objects.desk.owner=true,f=>f.input.approved.scope.rights=['admin'],
  f=>f.input.mine.grant='write',f=>f.input.mine.layout.edit.share=true,
  f=>Object.setPrototypeOf(f.input.scan,{rights:['read']}),
  f=>Object.defineProperty(f.input.mine.layout.objects,'grant',{value:'owner'}),
  f=>Object.defineProperty(f.input.mine.fields.shiftUm,'device',{get:()=> 'phone'})
 ]){
  const f=fixture();
  tamper(f);
  await assert.rejects(f.start());
 }
 const f=fixture();
 await assert.rejects(reviewStudioConflict(structuredClone(base),()=>f.state,f.input));
 await assert.rejects(reviewStudioConflict(base,()=>null,f.input));
});

test('a decision cannot supply data, forge a review or attach permissions',async()=>{
 const review=await fixture().start();
 assert.throws(()=>resolveStudioConflict(structuredClone(review),keep));
 for(const choices of [{...keep,'desk.shiftUm':120000},{...take,'desk.yawDeg':'automatic'},
   {...take,scope:'other'},{...take,'chair.shiftUm':'keep-mine'},Object.create(keep)]){
  assert.throws(()=>resolveStudioConflict(review,choices));
 }
 assert.equal(resolveStudioConflict(review,keep).state,'prepared');
});
