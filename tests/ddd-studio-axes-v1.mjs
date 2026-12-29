import test from 'node:test';
import assert from 'node:assert/strict';
import {usdToDdd} from '../modules/ddd-studio-axes-v1.js';

function reviewed(){
 return {version:1,reviewed:true,units:'m',axes:'USD-Z-up',position:[1,-2,3.5],
  rotation:[[0,-1,0],[1,0,0],[0,0,1]],bounds:[[-1,-2,-3],[4,5,6]]};
}
test('positive USD Z yaw becomes positive DDD Y yaw with matching local bounds',()=>{
 const source=reviewed(),result=usdToDdd(source);
 assert.deepEqual(result,{version:1,reviewed:true,units:'m',axes:'DDD-Y-up',converted:true,
  position:[1,3.5,2],rotation:[[0,0,1],[0,1,0],[-1,0,0]],bounds:[[-1,-3,-5],[4,6,2]]});
 assert.deepEqual(source,reviewed());
 for(const part of [result,result.position,result.rotation,...result.rotation,result.bounds,...result.bounds])
  assert.ok(Object.isFrozen(part));
 assert.throws(()=>usdToDdd(result));
 assert.throws(()=>usdToDdd({...result,axes:'USD-Z-up'}));
 const {converted,...alreadyInDdd}=result;
 assert.throws(()=>usdToDdd(alreadyInDdd));
});
test('all eight asymmetric local corners land at the converted world positions under compound rotation',()=>{
 const source=reviewed();
 source.rotation=[[.36,-.8,.48],[.48,.6,.64],[-.8,0,.6]];
 const target=usdToDdd(source);
 const world=(box,q)=>box.rotation.map((row,i)=>row.reduce((n,k,j)=>n+k*q[j],box.position[i]));
 for(const i of [0,1])for(const j of [0,1])for(const k of [0,1]){
  const [x,y,z]=world(source,[source.bounds[i][0],source.bounds[j][1],source.bounds[k][2]]);
  const [a,b,c]=world(target,[target.bounds[i][0],target.bounds[k][1],target.bounds[1-j][2]]);
  assert.ok(Math.hypot(a-x,b-z,c+y)<1e-12);
 }
});
test('unreviewed, ambiguous, non-metric, reflected, scaled and malformed transforms fail closed',()=>{
 for(const change of [
  b=>b.version=2,b=>b.reviewed=false,b=>b.reviewed='true',b=>b.units='cm',b=>b.axes='Y-up',
  b=>b.vertices=[],b=>b.position.push(1),b=>b.position[2]=Infinity,b=>delete b.bounds[1][1],
  b=>b.bounds.reverse(),b=>b.bounds[1][1]=-2,b=>b.rotation[1][0]=-1,
  b=>b.rotation[0][1]=-2,b=>b.rotation[2][1]=.1,b=>b.rotation[2][1]=NaN,
  b=>b.rotation.pop(),b=>Object.defineProperty(b,'reviewed',{get(){throw new Error('getter')}})
 ]){
  const box=reviewed();
  change(box);
  assert.throws(()=>usdToDdd(box),e=>e instanceof TypeError||e instanceof RangeError,String(change));
 }
});
