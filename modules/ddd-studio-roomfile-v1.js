// A bounded Studio 01 room-only GLB. Never pass an imported file to a renderer.
// Rebuild the known geometry and return only candidate furniture transforms.
import {verifyStudio01} from './ddd-studio-reference-v1.js';

export const MAX_STUDIO_ROOM_BYTES=512*1024;
const JSON_LIMIT=96*1024, JSON_CHUNK=0x4e4f534a, BIN_CHUNK=0x004e4942;
const align=n=>(n+3)&~3;
const quarterTurns=[
 [0,0,0,1],[0,Math.SQRT1_2,0,Math.SQRT1_2],[0,1,0,0],[0,-Math.SQRT1_2,0,Math.SQRT1_2]
];
const same=(a,b)=>Array.isArray(a)&&a.length===b.length&&b.every((n,i)=>n===a[i]);
const um=values=>values.map(n=>Math.round(n*1e6));
const metres=values=>values.map(n=>n/1e6);

function check(ok){
 if(!ok)throw new Error('Use a complete Studio 01 room-only GLB with the original geometry.');
}

function copyBytes(input,max){
 check(input instanceof ArrayBuffer||ArrayBuffer.isView(input));
 check(input.byteLength>=28&&input.byteLength<=max);
 return new Uint8Array(ArrayBuffer.isView(input)
  ?new Uint8Array(input.buffer,input.byteOffset,input.byteLength)
  :new Uint8Array(input));
}

function unpack(bytes,canonical=false){
 const view=new DataView(bytes.buffer);
 const word=i=>view.getUint32(i,true);
 check(word(0)===0x46546c67&&word(4)===2&&word(8)===bytes.length&&word(16)===JSON_CHUNK);
 const length=word(12),offset=28+length;
 check(length>0&&length<=JSON_LIMIT&&length%4===0&&offset<bytes.length&&
  word(offset-4)===BIN_CHUNK&&word(offset-8)===bytes.length-offset&&bytes.length%4===0);
 let model;
 try{
  const text=new TextDecoder('utf-8',{fatal:true,ignoreBOM:true}).decode(bytes.subarray(20,20+length));
  model=JSON.parse(text);
  if(canonical){
   // Reject duplicate keys, hidden padding or noncanonical numeric encodings.
   const serialized=JSON.stringify(model);
   check(text.startsWith(serialized)&&/^ {0,3}$/.test(text.slice(serialized.length)));
  }
 }catch{check(false)}
 return {model,bin:bytes.subarray(offset)};
}

async function source(originalBytes){
 const bytes=copyBytes(originalBytes,1795420);
 const reference=await verifyStudio01(bytes);
 return {reference,...unpack(bytes)};
}

function pack({model,bin}){
 const json=new TextEncoder().encode(JSON.stringify(model)),size=align(json.length);
 const offset=28+size,total=offset+bin.length;
 check(total<=MAX_STUDIO_ROOM_BYTES&&size<=JSON_LIMIT);
 const bytes=new Uint8Array(total),view=new DataView(bytes.buffer);
 const put=(i,n)=>view.setUint32(i,n,true);
 put(0,0x46546c67);put(4,2);put(8,total);put(12,size);put(16,JSON_CHUNK);
 bytes.set(json,20);
 bytes.fill(32,20+json.length,20+size);
 put(offset-8,bin.length);put(offset-4,BIN_CHUNK);
 bytes.set(bin,offset);
 return bytes;
}

function pose(item,xyz,yaw){
 const [x,y,z]=um(item.position);
 check(Array.isArray(xyz)&&xyz.length===3&&xyz.every(Number.isSafeInteger)&&
  xyz[1]===y&&Math.abs(xyz[0])<=3000000&&Math.abs(xyz[2])<=2250000&&
  [0,90,180,270].includes(yaw));
 return {x:xyz[0]-x,z:xyz[2]-z,yaw};
}

function placed(ref,item,poses){
 const origin=um(item.position);
 const parent=item.parentId&&ref.objects[item.parentId];
 const pivot=parent?um(parent.position):origin;
 const [x,y,z]=origin.map((n,i)=>n-pivot[i]);
 const {x:dx=0,z:dz=0,yaw=0}=poses[parent?.id??item.id]??{};
 const [u,v]=[[x,z],[z,-x],[-x,-z],[-z,x]][yaw/90];
 const world=[pivot[0]+dx+u,pivot[1]+y,pivot[2]+dz+v];
 return {local:parent?[x,y,z]:world,yaw:parent?0:yaw,world,worldYaw:yaw};
}

function readLayout(ref,layout){
 check(layout?.baseSha256===ref.sha256&&layout.schema==='vp3.studio01.layout.v1'&&
  layout.objects&&Object.keys(layout.objects).length===21);
 const poses={};
 for(const item of Object.values(ref.objects)){
  const o=layout.objects[item.id];
  check(o?.id===item.id&&o.parentId===item.parentId&&o.surfaceId==='studio01/'+item.id&&o.kind===item.kind);
  if(item.block)poses[item.id]=pose(item,o.world?.xyzUm,o.world?.yawDeg);
 }
 for(const item of Object.values(ref.objects)){
  const o=layout.objects[item.id],p=placed(ref,item,poses);
  check(same(o.world?.xyzUm,p.world)&&o.world.yawDeg===p.worldYaw&&
   same(o.local?.xyzUm,p.local)&&o.local.yawDeg===p.yaw);
 }
 return poses;
}

// Copy only accessors and materials reached by approved room primitives.
// No input from the editor supplies names, metadata, materials, or binary data.
function project({reference:ref,model:base,bin},poses,indexType){
 const nodes=[],meshes=[],materials=[],accessors=[],bufferViews=[],roots=[];
 const data=new Uint8Array(MAX_STUDIO_ROOM_BYTES),view=new DataView(data.buffer);
 const remap=new Map(),palette=new Map(),items=Object.values(ref.objects);
 let cursor=0;
 function attribute(index){
  if(remap.has(index))return remap.get(index);
  const a=base.accessors[index],v=base.bufferViews[a.bufferView];
  const start=cursor;
  let type=a.componentType;
  if(type===5126){
   data.set(bin.subarray(v.byteOffset,v.byteOffset+v.byteLength),cursor);
   cursor+=v.byteLength;
  }else{
   check(type===5123&&a.type==='SCALAR');
   const raw=new DataView(bin.buffer,bin.byteOffset+v.byteOffset,v.byteLength);
   const indices=Array.from({length:a.count},(_,i)=>raw.getUint16(2*i,true));
   type=indexType(accessors.length,indices);
   check([5121,5123,5125].includes(type));
   // glTF reserves the largest integer of each width as a restart sentinel.
   for(const n of indices){
    if(type===5121){check(n<255);view.setUint8(cursor++,n)}
    if(type===5123){view.setUint16(cursor,n,true);cursor+=2}
    if(type===5125){view.setUint32(cursor,n,true);cursor+=4}
   }
  }
  const id=accessors.length;
  remap.set(index,id);
  accessors.push({...a,componentType:type,bufferView:bufferViews.length});
  bufferViews.push({buffer:0,byteOffset:start,byteLength:cursor-start,target:v.target});
  cursor=align(cursor);
  return id;
 }
 function primitive(p){
  if(!palette.has(p.material)){
   palette.set(p.material,materials.length);
   materials.push(base.materials[p.material]);
  }
  return {attributes:{POSITION:attribute(p.attributes.POSITION)},indices:attribute(p.indices),
   mode:p.mode,material:palette.get(p.material)};
 }
 for(const [i,item] of items.entries()){
  const {id,name,kind,parentId}=item;
  const mesh=base.meshes[base.nodes[item.nodeIndex].mesh];
  const {local,yaw}=placed(ref,item,poses);
  const role=parentId?'attachment':item.block?'furniture':'structure';
  const node={name,mesh:i,translation:metres(local),rotation:quarterTurns[yaw/90],
   extras:{role,id,kind,parentId,surfaceId:'studio01/'+id}};
  const children=items.flatMap((o,j)=>o.parentId===id?[j]:[]);
  if(children.length)node.children=children;
  if(!parentId)roots.push(i);
  nodes.push(node);
  meshes.push({name,primitives:mesh.primitives.map(primitive)});
 }
 const model={asset:{version:'2.0',generator:'VP3 Studio 01 room v1'},scene:0,
  scenes:[{name:'Studio 01',nodes:roots,extras:{role:'room',schema:'vp3.studio01.geometry.v1',units:'m'}}],
  nodes,meshes,materials,extensionsUsed:['KHR_materials_unlit'],accessors,bufferViews,
  buffers:[{byteLength:cursor}]};
 return {model,bin:data.subarray(0,cursor)};
}

export async function exportStudioRoom(originalBytes,layout,{indexBits=16}={}){
 check([16,32,'compact'].includes(indexBits));
 // A later edit while the original digest is pending belongs to the next export.
 const approved=structuredClone(layout);
 const base=await source(originalBytes);
 return pack(project(base,readLayout(base.reference,approved),(_,indices)=>
  indexBits===32?5125:indexBits==='compact'&&indices.every(i=>i<255)?5121:5123));
}

// Validate logical IDs before accepting any index. Normalize only graph order.
// Everything else, including material and accessor bindings, must match exactly.
function readNodes(model,ref){
 const nodes=model?.nodes,scene=model?.scenes?.[0],items=Object.values(ref.objects);
 check(Array.isArray(nodes)&&nodes.length===items.length&&scene&&Array.isArray(model.accessors));
 const expected=new Map(items.map((item,i)=>[item.id,i]));
 const order=nodes.map(n=>expected.get(n?.extras?.id));
 check(!order.includes(undefined)&&new Set(order).size===items.length);
 function links(ids){
  check(Array.isArray(ids)&&ids.length<=items.length);
  return ids.map(i=>{
   check(Number.isInteger(i)&&i>=0&&i<items.length);
   return order[i];
  }).sort((a,b)=>a-b);
 }
 scene.nodes=links(scene.nodes);
 const poses={};
 model.nodes=[];
 for(const [i,n] of nodes.entries()){
  const item=items[order[i]];
  if(Object.hasOwn(n,'children'))n.children=links(n.children);
  model.nodes[order[i]]=n;
  if(!item.block)continue;
  check(Array.isArray(n.translation)&&n.translation.length===3&&n.translation.every(Number.isFinite));
  const yaw=90*quarterTurns.findIndex(q=>same(n.rotation,q));
  const p=pose(item,um(n.translation),yaw);
  if(p.x||p.z||p.yaw)poses[item.id]=p;
 }
 return poses;
}

function match(candidate,expected){
 if(!expected||typeof expected!=='object')return check(candidate===expected);
 check(candidate&&typeof candidate==='object'&&Array.isArray(candidate)===Array.isArray(expected));
 const keys=Object.keys(expected);
 check(Object.keys(candidate).length===keys.length);
 for(const key of keys){
  check(Object.hasOwn(candidate,key));
  match(candidate[key],expected[key]);
 }
}

export async function inspectStudioRoom(roomBytes,originalBytes){
 const bytes=copyBytes(roomBytes,MAX_STUDIO_ROOM_BYTES);
 const base=await source(originalBytes);
 const {model,bin}=unpack(bytes,true);
 const poses=readNodes(model,base.reference);
 const rebuilt=project(base,poses,i=>model.accessors[i]?.componentType);
 match(model,rebuilt.model);
 check(bin.length===rebuilt.bin.length&&bin.every((value,i)=>value===rebuilt.bin[i]));
 // The owner must still approve and sweep the path in the destination room.
 return {poses};
}
