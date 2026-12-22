// Run from a checkout of VP3 Cloud with Node 22 or newer.
import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import {surface,captureModel,strokes} from '../modules/ddd-room-mesh-v1.js';
const raw=await readFile(new URL('../assets/ddd-human-v1.glb',import.meta.url));
const inspect=async map=>{
 const a=Buffer.from(await captureModel(raw,map).arrayBuffer());
 assert.equal(a.toString('ascii',0,4),'glTF');
 assert.equal(a.length,a.readUInt32LE(8));
 const jsonLen=a.readUInt32LE(12),data=JSON.parse(a.toString('utf8',20,20+jsonLen)),start=28+jsonLen;
 assert.equal(data.buffers[0].byteLength,a.length-start);
 assert(!data.animations);
 for(const view of data.bufferViews)assert(view.byteOffset+view.byteLength<=a.length-start);
 for(const mesh of data.meshes)for(const prim of mesh.primitives){
  const pos=data.accessors[prim.attributes.POSITION];
  const idx=data.accessors[prim.indices],off=start+data.bufferViews[idx.bufferView].byteOffset;
  assert.equal(idx.count%((prim.mode===1)?2:3),0);
  for(let i=0;i<idx.count;i++)assert(a.readUInt16LE(off+2*i)<pos.count)
 }
 return data
};
for(const [w,h] of [[224,168],[168,224],[224,126],[168,168]]){
 const d=new Float32Array(w*h),extent=Math.min(1,h/w)*2*Math.tan(32*Math.PI/180);
 for(let y=0;y<h;y++)for(let x=0;x<w;x++){
  const down=(y/h-.5)*extent;
  d[y*w+x]=Math.min(8.2,down>0?1.34/down:Infinity);
  if(x/w<.27&&x/w>.095&&y/h>.35&&y/h<.83)d[y*w+x]=3.1
 }
 const map=surface(d,w,h);
 assert.ok(map.extra.placed);assert.ok(Math.abs(map.extra.estimatedHeight-1.34)<.1);
 assert.ok(map.paths.length>10);assert.ok(map.batches.length===2);
 for(const x of map.coords)assert(Number.isFinite(x));
 const doc=await inspect(map);
 assert.equal(doc.skins[0].joints.length,53);
 assert.ok(Math.abs(doc.nodes[0].translation[1]+doc.accessors[1].min[1])<1e-6);
 assert.ok(!JSON.stringify(doc.scenes).includes('rgba'));
 for(const b of map.batches){
  for(let i=0;i<b.faces.length;i+=3){
   const points=b.faces.slice(i,i+3).map(j=>map.coords[3*j+2]);
   assert(Math.max(...points)-Math.min(...points)<1.25,'Depth edges stay open')
  }
 }
}
const closeup=surface(new Float32Array(224*168).fill(1.7),224,168);
assert.equal(closeup.extra.placed,false);
const small=await inspect(closeup);
assert(!small.skins&&!small.images);assert.ok(!small.nodes.some(n=>n.skin!==undefined));
assert.throws(()=>surface(new Float32Array(224*168).fill(NaN),224,168));
assert.throws(()=>surface(new Float32Array(18),224,168));
const rgba=new Uint8ClampedArray(80*80*4);
for(let i=0;i<80*80;i++)if(i%80>40)rgba.fill(235,i*4,i*4+3);
assert.ok(strokes(rgba,80,80).length>0);
console.log('PASS room mesh · four aspect ratios, floor, geometry, contours, no-floor, invalid depths, bounds, avatar, export');
