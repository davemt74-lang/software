// Studio 01 floor geometry. Only the immutable R0 from the verified loader is
// an input to poseLayout. Moves never compose an edit with transformed vertices.
// All lengths are integer µm. Only intermediate collision probes use floats.
const groups=['desk','chair','sofa','coffeeTable','floorPlant','bookcase'];
const supports=['drawers','keyboard','monitorLeft','monitorRight','lamp','deskPlant'];
const origin={x:0,z:0,yaw:0},start=[520000,1390000,7];
const body=[[0,0,245000],[355000,-9000,150000],[-355000,-9000,150000],[0,122000,154000]];
const rad=Math.PI/180;
function requireMotion(ok,message='Invalid Studio 01 placement.'){
 if(!ok)throw new Error(message);
}
function ownKeys(value){
 requireMotion(value&&Object.getPrototypeOf(value)===Object.prototype);
 const keys=Reflect.ownKeys(value);
 for(const key of keys){
  const descriptor=Object.getOwnPropertyDescriptor(value,key);
  requireMotion(typeof key==='string'&&descriptor.enumerable&&Object.hasOwn(descriptor,'value'));
 }
 return keys;
}
function normalize(poses){
 const out={};
 for(const key of ownKeys(poses)){
  requireMotion(groups.includes(key),'Move a floor object or its support.');
  const pose=poses[key];
  requireMotion(ownKeys(pose).sort().join(',')==='x,yaw,z');
  const {x,z,yaw}=pose;
  requireMotion([x,z].every(v=>Number.isSafeInteger(v)&&Math.abs(v)<=6000000)
   &&[0,90,180,270].includes(yaw));
  if(x||z||yaw)out[key]={x,yaw,z};
 }
 return out;
}
function ordered(value){
 if(Array.isArray(value))return value.map(ordered);
 if(!value||typeof value!=='object')return value;
 return Object.fromEntries(Object.keys(value).sort().map(k=>[k,ordered(value[k])]));
}
function rotate(x,z,yaw){
 // Keep all persisted coordinates exact, including turns around off-center pivots.
 if(yaw%90===0)return [[x,z],[z,-x],[-x,-z],[-z,x]][((yaw/90)%4+4)%4];
 const c=Math.cos(yaw*rad),s=Math.sin(yaw*rad);
 return [x*c+z*s,z*c-x*s];
}
function at(item,pose,[x,z]){
 const [a,,b]=item.world.xyzUm;
 const [dx,dz]=rotate(x-a,z-b,pose.yaw);
 return [a+pose.x+dx,b+pose.z+dz];
}
export function poseLayout(r0,poses){
 const map=normalize(poses),out=ordered(r0);
 requireMotion(out.schema==='vp3.studio01.layout.v1'&&out.edit.shiftUm===0&&out.edit.yawDeg===0
  &&Object.keys(out.objects).length===21&&[...groups,...supports].every(id=>Object.hasOwn(out.objects,id)));
 const desk=map.desk??origin;
 out.edit=Object.keys(map).every(id=>id==='desk')&&desk.z===0&&Math.abs(desk.x)<=250000&&desk.yaw%180===0
  ?{shiftUm:desk.x,yawDeg:desk.yaw}:{poses:ordered(map)};
 for(const [id,item] of Object.entries(out.objects)){
  const child=supports.includes(id),parent=child?'desk':id;
  requireMotion(item.id===id&&item.parentId===(child?'desk':null)&&groups.includes(id)===Boolean(item.block)
   &&item.world.yawDeg===0,'Invalid object or support.');
  const pose=map[parent];
  if(!pose)continue;
  const [x,y,z]=item.world.xyzUm;
  const [u,v]=at(r0.objects[parent],pose,[x,z]);
  item.world={xyzUm:[u,y,v],yawDeg:pose.yaw};
  item.evidence.world=child?'derived':'edit';
  if(!child){
   item.local={xyzUm:[u,y,v],yawDeg:pose.yaw};
   item.evidence.local='edit';
   item.block.cornersUm=item.block.cornersUm.map(point=>at(r0.objects[id],pose,point));
   item.evidence.block='derived';
  }
 }
 return out;
}

const cross=([x,z],[a,b],[c,d])=>(a-x)*(d-z)-(b-z)*(c-x);
function hull(points){
 const sorted=[...points].sort((a,b)=>a[0]-b[0]||a[1]-b[1]);
 function chain(list){
  const stack=[];
  for(const p of list){
   while(stack.length>1&&cross(stack.at(-2),stack.at(-1),p)<=0)stack.pop();
   stack.push(p);
  }
  stack.pop();
  return stack;
 }
 return [...chain(sorted),...chain(sorted.reverse())];
}
const bounds=poly=>{
 const xs=poly.map(p=>p[0]),zs=poly.map(p=>p[1]);
 return [Math.min(...xs),Math.min(...zs),Math.max(...xs),Math.max(...zs)];
};
const pointGap=([x,z],[l,t,r,b])=>Math.hypot(Math.max(l-x,x-r,0),Math.max(t-z,z-b,0));
function edgeGap([x,z],[a,b],[c,d]){
 const u=c-a,v=d-b;
 const f=Math.max(0,Math.min(1,((x-a)*u+(z-b)*v)/(u*u+v*v||1)));
 return Math.hypot(x-a-u*f,z-b-v*f);
}
// Every stationary shape is an axis-aligned rectangle, segment or point.
// A separating axis proves disjointness. Euclidean corner-to-edge distance
// then accounts for round arm/foot caps and the rounded ends of the aisle.
function separated(poly,box,gap){
 const [l,t,r,b]=box,corners=[[l,t],[r,t],[r,b],[l,b]];
 const [x,z,X,Z]=bounds(poly);
 if(x>r+gap||X<l-gap||z>b+gap||Z<t-gap)return true;
 if(poly.some(p=>pointGap(p,box)<=gap))return false;
 let apart=false;
 for(let i=0;i<poly.length;i++){
  const a=poly[i],end=poly[(i+1)%poly.length];
  if(corners.every(p=>cross(a,end,p)<0))apart=true;
  if(corners.some(p=>edgeGap(p,a,end)<=gap))return false;
 }
 return apart||x>r||X<l||z>b||Z<t;
}

function actorData(actor){
 requireMotion(Array.isArray(actor)&&(actor.length===2||actor.length===3));
 const [x,z,yaw=7]=actor;
 requireMotion([x,z].every(v=>Number.isSafeInteger(v)&&Math.abs(v)<=6000000)
  &&Number.isFinite(yaw)&&Math.abs(yaw)<=360);
 return [x,z,yaw];
}
const discs=([x,z,yaw])=>body.map(([u,v,r])=>{
 const [a,b]=rotate(u,v,yaw);
 return [x+a,z+b,r];
});
function arc(from,to){
 let delta=to-from;
 while(delta>180)delta-=360;
 while(delta< -180)delta+=360;
 return delta;
}
// The chord between any two positions differs from the true rotated path
// by at most R * theta² / 8 (linear interpolation error bound). A clear
// inflated chord proves the whole interval safe. Subdivide only ambiguous
// intervals. At one µm of uncertainty reject rather than skip a thin contact.
function certify(pointAt,delta,radius,clear,message){
 const visit=(a,b,step)=>{
  const error=radius*(step*rad)**2/8;
  if(clear(a,b,error))return;
  requireMotion(error>1,message);
  const mid=pointAt((a.time+b.time)/2);
  requireMotion(clear(mid,mid,0),message);
  visit(a,mid,step/2);
  visit(mid,b,step/2);
 };
 visit(pointAt(0),pointAt(1),delta);
 return true;
}
function inside(layout,[l,t,r,b],pad=0,west=0){
 const [x,z]=layout.placementUm.map(n=>n/2);
 return l-pad>=-x-west&&r+pad<=x&&t-pad>=-z&&b+pad<=z;
}
function segmentClear(a,b,box,radius){
 const [l,t,r,d]=box;
 const [x,z,X,Z]=bounds([a,b]);
 if(x>r+radius||X<l-radius||z>d+radius||Z<t-radius)return true;
 if(x===X||z===Z)return Math.hypot(Math.max(l-X,x-r,0),Math.max(t-Z,z-d,0))>radius;
 // Slab clipping catches a crossing even if both endpoints are far away.
 const u=[(l-a[0])/(b[0]-a[0]),(r-a[0])/(b[0]-a[0])];
 const v=[(t-a[1])/(b[1]-a[1]),(d-a[1])/(b[1]-a[1])];
 return Math.max(0,Math.min(...u),Math.min(...v))>Math.min(1,Math.max(...u),Math.max(...v))
  &&pointGap(a,box)>radius&&pointGap(b,box)>radius
  &&[[l,t],[r,t],[r,d],[l,d]].every(p=>edgeGap(p,a,b)>radius);
}
const boxesOf=layout=>groups.map(id=>bounds(layout.objects[id].block.cornersUm));
function clearWalk(layout,boxes,a,b,error){
 return a.discs.every(([x,z,r],i)=>{
  const p=[x,z],q=b.discs[i].slice(0,2);
  return inside(layout,bounds([p,q]),r+error)&&boxes.every(box=>segmentClear(p,q,box,r+error));
 });
}
export function checkWalk(layout,from,to){
 const [x,z,yaw]=actorData(from),[u,v,target]=actorData(to);
 const delta=arc(yaw,target),boxes=boxesOf(layout);
 return certify(time=>({time,discs:discs([x+(u-x)*time,z+(v-z)*time,yaw+delta*time])}),
  delta,356000,(a,b,error)=>clearWalk(layout,boxes,a,b,error),'The full step or turn must clear furniture and walls.');
}

// Prove an exit to the protected aisle at the actor's current heading.
// Search only when a direct line fails. Each grid edge is swept, so coarse
// spacing may conservatively refuse a tight detour but cannot tunnel a wall.
function canExit(layout,actor){
 const [x,z,yaw]=actor,boxes=boxesOf(layout),goal={discs:discs([520000,1350000,yaw])};
 const seen=new Set(),queue=[[x,z]];
 for(let i=0;i<queue.length;i++){
  const [u,v]=queue[i],a={discs:discs([u,v,yaw])};
  if(clearWalk(layout,boxes,a,goal,0))return true;
  for(const [m,n] of [[u+150000,v],[u-150000,v],[u,v+150000],[u,v-150000]]){
   const k=m+','+n;
   if(!seen.has(k)&&clearWalk(layout,boxes,a,{discs:discs([m,n,yaw])},0)){
    seen.add(k);queue.push([m,n]);
   }
  }
 }
 return false;
}

function clearance(layout,id,actor){
 const fixed=groups.filter(k=>k!==id).map(k=>[bounds(layout.objects[k].block.cornersUm),0]);
 for(const {pathUm,clearanceUm} of layout.routes){
  for(let i=1;i<pathUm.length;i++)fixed.push([bounds([pathUm[i-1],pathUm[i]]),clearanceUm]);
 }
 for(const [x,z,r] of discs(actor))fixed.push([[x,z,x,z],r]);
 // The pin includes a sofa footprint already 15 mm past the west placement
 // line. Only that blocker may keep this margin, never a wider one.
 return (poly,pad)=>inside(layout,bounds(poly),pad,id==='sofa'?15000:0)
  &&fixed.every(([box,r])=>separated(poly,box,r+pad));
}
export function checkPlacement(layout,actor=start){
 const user=actorData(actor);
 for(const id of groups){
  requireMotion(clearance(layout,id,user)(layout.objects[id].block.cornersUm,0),
   'Keep all objects clear of the walls, other furniture, avatar and aisle.');
 }
 requireMotion(canExit(layout,user),'The avatar needs a clear path to the aisle.');
 return true;
}
export function checkMove(r0,fromPoses,toPoses,actor=start){
 const before=normalize(fromPoses),after=normalize(toPoses);
 const from=poseLayout(r0,before),to=poseLayout(r0,after),user=actorData(actor);
 checkPlacement(from,user);checkPlacement(to,user);
 const keys=groups.filter(id=>JSON.stringify(before[id])!==JSON.stringify(after[id]));
 requireMotion(keys.length<=1,'Move one support group at a time.');
 if(!keys.length)return true;
 const id=keys[0],item=r0.objects[id],corners=item.block.cornersUm;
 const [cx,,cz]=item.world.xyzUm;
 const radius=Math.max(...corners.map(([x,z])=>Math.hypot(x-cx,z-cz)));
 const a=before[id]??origin,b=after[id]??origin,delta=arc(a.yaw,b.yaw);
 const clear=clearance(from,id,user);
 return certify(time=>{
  const pose={x:a.x+(b.x-a.x)*time,z:a.z+(b.z-a.z)*time,yaw:a.yaw+delta*time};
  return {time,points:corners.map(p=>at(item,pose,p))};
 },delta,radius,(p,q,pad)=>clear(hull([...p.points,...q.points]),pad),
 'The movement path crosses furniture, the avatar, a wall or the aisle.');
}
