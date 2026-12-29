// Studio 01, Phase 2. Prepared data only. The private writer owns identity,
// parent revision, authorization, storage, deletion and operation receipts.
import {verifyStudio01, createStudioDraft} from './ddd-studio-reference-v1.js';
import {replayStudio, approveStudio} from './ddd-studio-replay-v1.js';

const um=metres=>Math.round(metres*1e6);
const xyz=point=>point.map(um);
const pose=(xyzUm,yawDeg=0)=>({xyzUm,yawDeg});

// Keep plain JSON.stringify(layout) byte-identical to the HomeServer's
// sorted-key wire encoding. All keys here are ASCII and numbers integral.
function ordered(value){
 if(Array.isArray(value))return value.map(ordered);
 if(!value||typeof value!=='object')return value;
 return Object.fromEntries(Object.keys(value).sort().map(k=>[k,ordered(value[k])]));
}

// Integer micrometres preserve all six decimal places of the shipped asset.
// A half turn fits the same footprint. Other rotations need the Phase 3 editor.
// Rebuild from S for every revision, including undo, rather than accumulating
// deltas or rotating an already transformed child.
export function studioLayout(reference,edit={}){
 if(!edit||typeof edit!=='object'||Object.getPrototypeOf(edit)!==Object.prototype||
    Object.keys(edit).some(k=>k!=='shiftUm'&&k!=='yawDeg')){
  throw new TypeError('Invalid Studio 01 desk edit.');
 }
 const {shiftUm=0,yawDeg=0}=edit;
 if(!Number.isSafeInteger(shiftUm)||Math.abs(shiftUm)>250000||![0,180].includes(yawDeg)){
  throw new RangeError('Unsupported Studio 01 desk edit.');
 }
 const base=createStudioDraft(reference).objects; // requires loader provenance
 const pivot=xyz(base.desk.position);
 const [cx,cy,cz]=pivot;
 const sign=yawDeg===180?-1:1;
 const group=([x,y,z])=>[cx+shiftUm+sign*x,cy+y,cz+sign*z];
 const edited=shiftUm!==0||yawDeg!==0;
 const objects={};
 for(const id of Object.keys(base).sort()){
  const item=base[id],child=item.parentId==='desk',inGroup=id==='desk'||child;
  const position=xyz(item.position);
  const offset=position.map((n,i)=>n-pivot[i]);
  const world=inGroup?pose(group(offset),yawDeg):pose(position);
  const local=child?pose(offset):pose([...world.xyzUm],world.yawDeg);
  let block=null;
  if(item.block){
   const [x,z,w,d]=xyz(item.block);
   const cornersUm=[[-1,-1],[1,-1],[1,1],[-1,1]].map(([u,v])=>{
    const px=x+u*w/2,pz=z+v*d/2;
    if(id!=='desk')return [px,pz];
    const [tx,,tz]=group([px-cx,0,pz-cz]);
    return [tx,tz];
   });
   block={cornersUm};
  }
  // Identity, appearance and physical placement are distinct. An edited
  // transform never changes the sample's identifiers or material bindings.
  objects[id]={
   id,kind:item.kind,parentId:item.parentId,surfaceId:'studio01/'+id,
   sizeUm:xyz(item.size),local,world,block,
   evidence:{geometry:'sample',parentId:child?'fixture':'sample',
    local:id==='desk'&&edited?'edit':'sample',
    world:inGroup&&edited?(child?'derived':'edit'):'sample',
    block:block?(id==='desk'&&edited?'derived':'sample'):null}
  };
 }
 return ordered({
  schema:'vp3.studio01.layout.v1',baseSha256:reference.sha256,source:'sample-draft',
  frame:{...reference.frame,units:'um'},designUm:xyz(reference.design),
  floorMeshUm:xyz(reference.floorMesh),placementUm:xyz(reference.placement),
  edit:{shiftUm,yawDeg},
  evidence:{
   sample:{source:'pinned-glb',authority:'reference',uncertainty:'digital-only'},
   fixture:{source:'studio01-supports',authority:'reference',uncertainty:'digital-only'},
   edit:{source:'prepared-edit',authority:'draft',uncertainty:'digital-only'},
   derived:{source:'parent-transform',authority:'computed',uncertainty:'digital-only'}
  },
  objects,
  // Interior route only. No crossing through the entrance or World link.
  routes:[{id:'frontAisle',surfaceId:'studio01/floor',clearanceUm:520000,
    pathUm:[[0,1350000],[1800000,1350000],[1800000,200000]]}]
 });
}

// A deterministic input for storage qualification. Exercise the actual approved
// replay, then verify the package agrees with every position and obstacle.
// Calling this helper provides no authorization to persist anything.
export async function prepareStudio01(baseBytes){
 const reference=await verifyStudio01(baseBytes);
 const draft=createStudioDraft(reference);
 const frames=[0,1].map(seq=>{
  const positions={};
  for(const id of ['desk','monitorLeft','monitorRight']){
   const [x,y,z]=draft.objects[id].position;
   positions[id]=[x+.2,y,z];
  }
  return {seq,timeMs:100*seq,landmarks:{nw:[0,0,0],ne:[0,0,0],sw:[0,0,0]},positions};
 });
 const confirmed=approveStudio(draft,replayStudio(draft,frames));
 const r0=studioLayout(reference),r1=studioLayout(reference,{shiftUm:200000});
 for(const [id,item] of Object.entries(confirmed.objects)){
  const {world,block}=r1.objects[id];
  const [x,z,w,d]=item.block?xyz(item.block):[];
  if(xyz(item.position).some((n,i)=>n!==world.xyzUm[i])||
      (item.block&&(block.cornersUm[0][0]!==x-w/2||block.cornersUm[0][1]!==z-d/2))){
   throw new Error('Studio 01 replay and package disagree.');
  }
 }
 return {r0,r1};
}
