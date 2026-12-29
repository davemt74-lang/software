// node --test tests/ddd-studio-roomfile-v1.mjs
import {test} from 'node:test';
import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import {verifyStudio01} from '../modules/ddd-studio-reference-v1.js';
import {studioLayout} from '../modules/ddd-studio-package-v1.js';
import {poseLayout} from '../modules/ddd-studio-motion-v1.js';
import {exportStudioRoom,inspectStudioRoom,MAX_STUDIO_ROOM_BYTES} from '../modules/ddd-studio-roomfile-v1.js';

const base=await readFile(new URL('../assets/ddd-room-v1/studio.glb',import.meta.url));
const ref=await verifyStudio01(base);
const r0=studioLayout(ref),r1=studioLayout(ref,{shiftUm:200000});
const sample=Buffer.from(await exportStudioRoom(base,r1));

// Read the actual GLB chunks without using the Studio import path.
function split(file){
 const bytes=Buffer.from(file);
 assert.equal(bytes.toString('ascii',0,4),'glTF');
 assert.equal(bytes.readUInt32LE(4),2);
 assert.equal(bytes.readUInt32LE(8),bytes.length);
 assert.equal(bytes.readUInt32LE(16),0x4e4f534a);
 const end=20+bytes.readUInt32LE(12);
 assert.equal(bytes.readUInt32LE(end+4),0x004e4942);
 assert.equal(end+8+bytes.readUInt32LE(end),bytes.length);
 const model=JSON.parse(bytes.toString('utf8',20,end));
 assert.deepEqual(model.buffers,[{byteLength:bytes.length-end-8}]);
 return {model,bin:bytes.subarray(end+8)};
}
const original=split(base);

function alter(change){
 const {model,bin}=split(sample);
 const json=Buffer.from(change(model,bin)??JSON.stringify(model));
 const pad=Buffer.alloc((4-json.length%4)%4,32);
 const header=Buffer.from(sample.subarray(0,20)),chunk=Buffer.alloc(8);
 header.writeUInt32LE(28+json.length+pad.length+bin.length,8);
 header.writeUInt32LE(json.length+pad.length,12);
 chunk.writeUInt32LE(bin.length);
 chunk.writeUInt32LE(0x004e4942,4);
 return Buffer.concat([header,json,pad,chunk,bin]);
}

function data({model,bin},index){
 const a=model.accessors[index],v=model.bufferViews[a.bufferView];
 const width=({5121:1,5123:2,5125:4,5126:4})[a.componentType];
 const n=a.count*(a.type==='VEC3'?3:1);
 assert.equal(v.byteLength,n*width);
 assert.equal(v.byteOffset%4,0);
 assert.ok(v.byteOffset+v.byteLength<=bin.length);
 return Array.from({length:n},(_,i)=>a.componentType===5126?
  bin.readFloatLE(v.byteOffset+i*4):bin.readUIntLE(v.byteOffset+i*width,width));
}

test('room-only GLB projects the 21 approved objects with no unused actor or image data',async()=>{
 const marked=structuredClone(r1);
 marked.objects.monitorLeft.label='private-marker';
 marked.objects.monitorRight.note='private-marker';
 marked.camera={url:'private-marker'};
 marked.agent={approval:'private-marker'};
 const bytes=await exportStudioRoom(base,marked);
 assert.deepEqual(Buffer.from(bytes),sample);
 assert.ok(sample.length<MAX_STUDIO_ROOM_BYTES);
 const {model:m,bin}=split(bytes);
 assert.equal(original.model.nodes[53].skin,0);
 assert.equal(original.model.skins[0].joints.length,53);
 assert.equal(m.nodes.length,21);
 assert.equal(m.meshes.length,21);
 assert.equal(m.scenes.length,1);
 assert.equal(m.scenes[0].extras.role,'room');
 assert.deepEqual(new Set(m.nodes.map(n=>n.extras.id)),new Set(Object.keys(ref.objects)));
 assert.deepEqual(new Set(m.nodes.map(n=>n.extras.role)),new Set(['structure','furniture','attachment']));
 assert.doesNotMatch(JSON.stringify(m),/avatar|skins|joints|human|pose|photo|images|textures|animations|weights|private-marker/i);
 const all=m.nodes.flatMap(n=>m.meshes[n.mesh].primitives);
 assert.equal(all.length,122);
 assert.equal(new Set(all.map(p=>p.material)).size,m.materials.length);
 assert.equal(m.materials.length,33);
 assert.equal(new Set(all.flatMap(p=>[p.indices,p.attributes.POSITION])).size,m.accessors.length);
 assert.equal(m.accessors.length,m.bufferViews.length);
 let offset=0;
 for(const v of m.bufferViews){
  assert.equal(v.byteOffset,offset);
  offset+=v.byteLength;
  while(offset%4)assert.equal(bin[offset++],0);
 }
 assert.equal(offset,bin.length);
 assert.deepEqual((await inspectStudioRoom(await exportStudioRoom(base,r0),base)).poses,{});
});

test('every triangle and line preserves its material, positions and valid 8, 16 or 32 bit indices',async()=>{
 for(const [indexBits,widths] of [['compact',[5121,5123]],[16,[5123]],[32,[5125]]]){
  const room=await exportStudioRoom(base,r1,{indexBits});
  const scene=split(room),m=scene.model;
  const types=new Set();
  for(const node of m.nodes){
   const id=node.extras.id;
   const source=original.model.nodes[ref.objects[id].nodeIndex];
   const sourceMesh=original.model.meshes[source.mesh];
   assert.equal(m.meshes[node.mesh].primitives.length,sourceMesh.primitives.length);
   for(const [j,p] of m.meshes[node.mesh].primitives.entries()){
    const prior=sourceMesh.primitives[j];
    assert.equal(p.mode,prior.mode);
    assert.deepEqual(m.materials[p.material],original.model.materials[prior.material]);
    assert.deepEqual(data(scene,p.attributes.POSITION),data(original,prior.attributes.POSITION));
    types.add(m.accessors[p.indices].componentType);
    const indices=data(scene,p.indices);
    assert.deepEqual(indices,data(original,prior.indices));
    assert.ok(indices.every(i=>i<m.accessors[p.attributes.POSITION].count));
   }
  }
  assert.deepEqual([...types].sort(),widths);
  assert.deepEqual(await inspectStudioRoom(room,base),{poses:{desk:{x:200000,z:0,yaw:0}}});
 }
});

test('local transforms compose exactly once around the offset parent at each quarter-turn',async()=>{
 for(const yaw of [0,90,180,270]){
  const poses={desk:{x:200000,z:700000,yaw},chair:{x:118000,z:220000,yaw:90}};
  // Transform-only fixtures. The editor separately checks reachability.
  const layout=poseLayout(r0,poses);
  const bytes=await exportStudioRoom(base,layout);
  const {model:m}=split(bytes);
  const seen=new Set();
  function walk(index,[x,y,z],angle,parentId){
   const node=m.nodes[index],id=node.extras.id,o=layout.objects[id];
   assert.equal(node.extras.parentId,parentId);
   assert.equal(o.parentId,parentId);
   assert.ok(!seen.has(id));
   seen.add(id);
   const [u,v,w]=node.translation;
   const expected=[x+Math.cos(angle)*u+Math.sin(angle)*w,y+v,z-Math.sin(angle)*u+Math.cos(angle)*w];
   const next=angle+2*Math.atan2(node.rotation[1],node.rotation[3]);
   assert.deepEqual(expected.map(a=>Math.round(a*1e6)),o.world.xyzUm);
   assert.ok(Math.abs(Math.sin((next-o.world.yawDeg*Math.PI/180)/2))<1e-10);
   for(const child of node.children??[])walk(child,expected,next,id);
  }
  for(const root of m.scenes[0].nodes)walk(root,[0,0,0],0,null);
  assert.equal(seen.size,21);
  assert.deepEqual(await inspectStudioRoom(bytes,base),{poses});
 }
});

test('scene roots, node addresses and support order can change without swapping monitors',async()=>{
 const reordered=alter(m=>{
  const flip=indices=>indices.map(i=>m.nodes.length-1-i).reverse();
  m.nodes.reverse();
  m.scenes[0].nodes=flip(m.scenes[0].nodes);
  for(const n of m.nodes)if(n.children)n.children=flip(n.children);
 });
 const {poses}=await inspectStudioRoom(reordered,base);
 const restored=poseLayout(r0,poses);
 assert.deepEqual(restored,r1);
 assert.equal(restored.objects.monitorLeft.world.xyzUm[0],137000);
 assert.equal(restored.objects.monitorRight.world.xyzUm[0],822000);
});

test('extra geometry, identity changes, external content, ignored authority and transform drift fail closed',async()=>{
 const node=(m,id)=>m.nodes.find(n=>n.extras.id===id);
 for(const change of [
  m=>{m.nodes.push(original.model.nodes[53])},
  m=>{m.nodes.pop()},
  m=>{m.animations=[]},
  m=>{m.skins=original.model.skins},
  m=>{m.images=[{uri:'https://invalid.example/photo.png'}]},
  m=>{m.buffers[0].uri='room.bin'},
  m=>{m.nodes[0].extras.role='avatar'},
  m=>{m.nodes[0].extras.approved=true},
  m=>{m.nodes[0].extras.skill='open'},
  m=>{node(m,'monitorLeft').extras.id='monitorRight'},
  m=>{node(m,'monitorLeft').extras.parentId='chair'},
  m=>{node(m,'monitorLeft').translation[0]+=.0011},
  m=>{node(m,'monitorRight').rotation[1]+=.001},
  m=>{node(m,'desk').children[0]=m.nodes.indexOf(node(m,'desk'))},
  m=>{node(m,'desk').children[0]=node(m,'desk').children[1]},
  m=>{node(m,'chair').children=[m.nodes.indexOf(node(m,'monitorLeft'))]},
  m=>{node(m,'desk').translation[0]=100},
  m=>{node(m,'desk').translation[1]+=.01},
  m=>{node(m,'desk').translation[2]+=.0000001},
  m=>{m.scenes[0].nodes[1]=m.scenes[0].nodes[0]},
  m=>{m.scenes[0].nodes[0]=-1},
  m=>{m.meshes[0].primitives[0].material++},
  m=>{m.materials[0].pbrMetallicRoughness.baseColorFactor[0]=0},
  m=>{m.accessors[1].componentType=5122},
  m=>{m.accessors[1].count=2**32},
  m=>{m.bufferViews[0].byteOffset=4},
  (m,bin)=>{bin[bin.length-1]^=1},
  (m,bin)=>{bin[0]^=1},
  m=>'{"scene":0,'+JSON.stringify(m).slice(1)
 ])await assert.rejects(inspectStudioRoom(alter(change),base),/room-only/,String(change));
});

test('reject wrong source, bad header, budgets and broken geometry on either side of the boundary',async()=>{
 for(const i of [0,4,8,12,16,20,20+sample.readUInt32LE(12),24+sample.readUInt32LE(12)]){
  const damaged=Buffer.from(sample);
  damaged[i]^=1;
  await assert.rejects(inspectStudioRoom(damaged,base));
 }
 for(const data of [base,null,sample.subarray(0,27),sample.subarray(0,-4),new Uint8Array(MAX_STUDIO_ROOM_BYTES+1)])
  await assert.rejects(inspectStudioRoom(data,base));
 const changed=Buffer.from(base);
 changed[changed.length-1]^=1;
 await assert.rejects(inspectStudioRoom(sample,changed));
 await assert.rejects(exportStudioRoom(changed,r0));
 await assert.rejects(exportStudioRoom(base,r0,{indexBits:64}));
 for(const alter of [
  layout=>{layout.objects.desk.id='desk2'},
  layout=>{layout.objects.chair.parentId='desk'},
  layout=>{layout.objects.monitorLeft.world.xyzUm[0]++},
  layout=>{layout.objects.monitorRight.local.xyzUm[2]++},
  layout=>{layout.objects.window.world.yawDeg=90},
  layout=>{delete layout.objects.bookcase}
 ]){
  const invalid=structuredClone(r1);
  alter(invalid);
  await assert.rejects(exportStudioRoom(base,invalid));
 }
 const file=Buffer.from(sample),originalBytes=Buffer.from(base),approved=structuredClone(r1);
 const exported=exportStudioRoom(originalBytes,approved);
 const pending=inspectStudioRoom(file,originalBytes);
 approved.objects.desk.world.xyzUm[0]=0;
 file.fill(0);originalBytes.fill(0);
 assert.deepEqual(Buffer.from(await exported),sample);
 assert.deepEqual(await pending,{poses:{desk:{x:200000,z:0,yaw:0}}});
});
