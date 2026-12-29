import test from 'node:test';
import assert from 'node:assert/strict';
import {calibrateFloor} from '../modules/ddd-studio-floor-v1.js';

// Independent forward camera at (0.25, 2, 5) in a Y-up room. Its pitch,
// principal point, distortion and uneven crop make axis mistakes visible.
function fixture(rotation=0,mirrored=false){
 const crop=[35,38,885,650];
 function pixel([X,Z]){
  const depth=.8*(5-Z)+.6*2;
  const x=(X-.25)/depth,y=(.8*2-.6*(5-Z))/depth;
  const r=x*x+y*y,s=1-.08*r+.025*r*r+.001*r**3;
  let [left,top,w,h]=crop;
  let u=511*(x*s+.002*x*y-.002*(r+2*x*x))+475-left;
  let v=486*(y*s+.001*(r+2*y*y)-.004*x*y)+397-top;
  for(let turn=0;turn<rotation;turn+=90)[u,v,w,h]=[h-1-v,u,h,w];
  return [mirrored?w-1-u:u,v];
 }
 const targets=(coords,offset)=>coords.map((xz,i)=>({id:i+offset,xz,pixel:pixel(xz)}));
 const spec={version:1,flat:true,width:960,height:720,crop,rotation,mirrored,
  K:[[511,0,475],[0,486,397],[0,0,1]],distortion:[-.08,.025,.001,-.002,.001],
  corners:targets([[-2.43,1.9],[2.62,1.9],[2.62,-1.74],[-2.43,-1.74]],0),
  checks:targets([[-2,1],[.2,1.5],[2.2,1],[1.6,-1.5],[-1.6,-1.2],[.41,-.22]],4)};
 return {pixel,spec};
}
const close=(got,want)=>assert.ok(Math.hypot(got[0]-want[0],got[1]-want[1])<1e-9,
 `Expected ${want}, got ${got}`);
function reject(change){
 const {spec,pixel}=fixture();
 change(spec,pixel);
 assert.throws(()=>calibrateFloor(spec),Error,String(change));
}

for(const rotation of [0,90,180,270])for(const mirrored of [false,true]){
 test(`cropped asymmetric camera, rotation ${rotation}, mirrored ${mirrored}`,()=>{
  const {spec,pixel}=fixture(rotation,mirrored);
  const fit=calibrateFloor(spec);
  assert.ok(fit.maxErrorM<1e-9);
  for(const {pixel:p,xz} of spec.corners)close(fit.project(p),xz);
  for(const xz of [[0,0],[-2.23,-1.58],[2.14,1.73],[.107,-.93]])close(fit.project(pixel(xz)),xz);
  assert.equal(fit.recheck(spec.corners.toReversed()),true);
  for(const xz of [[2.62001,0],[-2.43001,0],[0,1.90001],[0,-1.74001]])
   assert.throws(()=>fit.project(pixel(xz)),/Outside/);
 });
}
test('the transform maps normalized undistorted rays to X/Z, including the near-left offset',()=>{
 const {spec}=fixture();
 const fit=calibrateFloor(spec);
 const [x,z,w]=fit.transform.map(([a,b,c])=>a*(-.25/5.2)+b*(-1.4/5.2)+c);
 close([x/w,z/w],[0,0]);
 assert.ok(Object.isFrozen(fit)&&Object.isFrozen(fit.transform)&&fit.transform.every(Object.isFrozen));
 const {pixel,xz}=structuredClone(spec.checks[1]),observed=structuredClone(spec.corners);
 spec.corners[1].pixel.fill(0);
 spec.corners[0].xz.fill(0);
 spec.distortion.fill(0);
 spec.K[0].fill(0);
 spec.crop.fill(0);
 close(fit.project(pixel),xz);
 assert.equal(fit.recheck(observed),true);
});
test('only the four corners set the fit, and the worst withheld error controls acceptance',()=>{
 const {spec}=fixture(),original=calibrateFloor(spec);
 spec.checks[5].xz[0]+=.15;
 const limit=calibrateFloor(spec);
 assert.deepEqual(limit.transform,original.transform);
 assert.ok(Math.abs(limit.maxErrorM-.15)<1e-10);
 spec.checks[5].xz[0]+=.00001;
 assert.throws(()=>calibrateFloor(spec),/15 cm/);
});
test('invalid sensor, calibration and lens parameters fail closed',()=>{
 for(const change of [
  s=>s.version=2,s=>s.flat=false,s=>s.mirrored=0,s=>s.mirrored=true,s=>s.rotation=45,
  s=>s.crop[0]=-1,s=>s.crop[3]=720,s=>s.width=300,s=>s.height=Infinity,
  s=>s.K[0][0]=0,s=>s.K[1][2]=720,s=>s.K[0][1]=1,s=>s.K[2][2]=2,
  s=>s.distortion=[0],s=>s.distortion[0]=NaN,s=>s.distortion[0]=-10,
  s=>delete s.K[1][1],s=>delete s.checks[1]
 ])reject(change);
});
test('no implicit partial, placeholder, mirrored, folded or degenerate quadrilaterals',()=>{
 for(const count of [0,1,2,3])reject(s=>s.corners.length=count);
 for(const change of [
  s=>s.corners[1].placeholder=true,s=>s.corners.reverse(),
  s=>s.corners.forEach(c=>c.xz[0]*=-1),s=>s.corners.forEach(c=>c.xz[1]*=-1),
  s=>s.corners.forEach(c=>c.pixel[1]=160),s=>s.corners.forEach(c=>c.xz[1]=0),
  s=>s.corners[2].xz=[-2,1.5],s=>s.corners[0].xz[0]=-2.941,s=>s.corners[2].xz[1]=-2.191,
  (s,pixel)=>s.corners.forEach((m,i)=>{m.xz=[[0,1],[1,1],[1,0],[0,0]][i];m.pixel=pixel(m.xz)})
 ])reject(change);
});
test('withheld checks must be independent, visible and cover a two-dimensional region',()=>{
 for(const change of [
  s=>s.checks.pop(),s=>s.checks[0].id='1',s=>s.checks[0].id=' ',
  s=>s.checks[0].pixel=s.checks[1].pixel,s=>s.checks[0].xz=s.corners[0].xz,
  s=>s.checks[1].clipped=true,s=>s.checks[1].visible=false,
  (s,pixel)=>s.checks[0].pixel=pixel([-2.44,1]),
  (s,pixel)=>s.checks.forEach((m,i)=>{m.xz=[i*.6-1.5,i*.5-1];m.pixel=pixel(m.xz)}),
  (s,pixel)=>s.checks.forEach((m,i)=>{m.xz=[i*.1,i%2*.1];m.pixel=pixel(m.xz)})
 ])reject(change);
});
test('projection refuses clipped, invalid, normalized and outside coordinates without clamping',()=>{
 const {spec}=fixture();
 const fit=calibrateFloor(spec);
 for(const p of [null,[],[0,0],[0,302],[12,649],[884,141],[0.25,0.3],[NaN,1],[1,'2'],[100,200,3]])
  assert.throws(()=>fit.project(p),Error);
});
test('each recheck requires four current landmarks and respects both pixel and metric drift',()=>{
 const {spec}=fixture();
 const fit=calibrateFloor(spec);
 const observed=spec.corners.map(({id,pixel})=>({id,pixel:[...pixel]}));
 observed[0].pixel[0]+=.5;
 assert.equal(fit.recheck(observed),true);
 for(const change of [
  o=>o.pop(),o=>o.push(o[1]),o=>o[1].id=2,o=>o[1].id='stale',o=>o[0].pixel[0]=0,
  o=>o[0].hidden=true,o=>o[0].clipped=true,o=>o[0].occluded=true,o=>o[0].inferred=true,
  o=>o[0].confidence=.4,o=>o[0].visible=false,o=>o[1].xz=[2.61,1.9],
  o=>o[1].pixel[0]-=3.1, // near edge, under 5 cm
  o=>o[2].pixel[1]+=2.5 // far edge, over 5 cm
 ]){
  const changed=structuredClone(observed);
  change(changed);
  assert.throws(()=>fit.recheck(changed),Error,String(change));
 }
 assert.equal(fit.recheck(observed),true);
});
