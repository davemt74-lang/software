// Studio 01 v1. Pixel centers in the displayed crop, metres on a flat DDD
// X/Z floor. A caller supplies an entire fresh measurement set at once.
// This module never opens a camera or stores a calibration across sessions.
export function calibrateFloor(spec){
 const requireFloor=(ok,why='Invalid floor calibration.')=>{if(!ok)throw Error(why)};
 const finite=Number.isFinite, integer=Number.isSafeInteger, abs=Math.abs;
 const tuple=(v,n)=>Array.isArray(v)&&v.length===n&&Array.from(v).every(finite);
 const point=p=>tuple(p,2);
 const distance=([x,y],[u,v])=>Math.hypot(x-u,y-v);
 const cross=([x,y],[u,v],[s,t])=>(u-x)*(t-y)-(v-y)*(s-x);
 const span=values=>Math.max(...values)-Math.min(...values);
 const areaScale=pts=>span(pts.map(p=>p[0]))*span(pts.map(p=>p[1]));
 const mean=(pts,i)=>pts.reduce((s,p)=>s+p[i],0)/pts.length;

 requireFloor(spec?.version===1&&spec.flat===true);
 const {width,height,K,distortion,mirrored,rotation,crop,corners,checks}=spec;
 requireFloor([width,height].every(n=>integer(n)&&n>=64&&n<=16384)&&
  typeof mirrored==='boolean'&&[0,90,180,270].includes(rotation)&&tuple(crop,4)&&crop.every(integer));
 const [left,top,w,h]=crop;
 requireFloor(left>=0&&top>=0&&w>=64&&h>=64&&left+w<=width&&top+h<=height);
 const [cols,rows]=rotation%180===0?[w,h]:[h,w];
 requireFloor(Array.isArray(K)&&K.length===3&&Array.from(K).every(r=>tuple(r,3))&&
  K[0][1]===0&&K[1][0]===0&&K[2][0]===0&&K[2][1]===0&&K[2][2]===1&&tuple(distortion,5));
 const [[fx,,cx],[,fy,cy]]=K;
 const [k1,k2,p1,p2,k3]=distortion;
 requireFloor(fx>0&&fy>0&&cx>0&&cx<width-1&&cy>0&&cy<height-1);

 // Brown-Conrady inverse. Guard against non-convergence and ambiguous
 // solutions. Lower-bound both radial Jacobian eigenvalues on subintervals
 // of the ray disk, allowing for the tangential perturbation as well.
 function stable(radius2){
  const lower=(k,a,b)=>k*(k<0?b:a);
  for(let i=0;i<16;i++){
   const a=radius2*i/16,b=radius2*(i+1)/16;
   const r1=lower(k1,a,b),r2=lower(k2,a*a,b*b),r3=lower(k3,a**3,b**3);
   const min=Math.min(1+r1+r2+r3,1+3*r1+5*r2+7*r3);
   requireFloor(min>0.05+6*Math.hypot(p1,p2)*Math.sqrt(b),'Ambiguous lens correction.');
  }
 }
 function ray(pixel){
  requireFloor(point(pixel));
  let [u,v]=pixel;
  requireFloor(u>0&&u<cols-1&&v>0&&v<rows-1,'Clipped floor observation.');
  if(mirrored)u=cols-1-u;
  if(rotation===90)[u,v]=[v,h-1-u];
  if(rotation===180)[u,v]=[w-1-u,h-1-v];
  if(rotation===270)[u,v]=[w-1-v,u];
  const X=(u+left-cx)/fx,Y=(v+top-cy)/fy;
  let x=X,y=Y;
  for(let i=0;i<20;i++){
   const t=x*x+y*y;
   requireFloor(t<25);
   const s=1+t*(k1+t*(k2+t*k3)),d=2*(k1+t*(2*k2+3*k3*t));
   const ex=x*s+2*p1*x*y+p2*(t+2*x*x)-X,ey=y*s+p1*(t+2*y*y)+2*p2*x*y-Y;
   if(Math.hypot(ex,ey)<1e-13){stable(t);return [x,y]}
   const a=s+x*x*d+2*p1*y+6*p2*x,b=x*y*d+2*p1*x+2*p2*y,c=s+y*y*d+6*p1*y+2*p2*x;
   const det=a*c-b*b;
   requireFloor(a>0&&det>1e-8);
   x-=(c*ex-b*ey)/det;
   y-=(a*ey-b*ex)/det;
  }
  throw Error('Lens correction did not converge.');
 }

 // Reject a partial replacement, even if earlier corners might be reusable.
 requireFloor(Array.isArray(corners)&&corners.length===4&&
  Array.isArray(checks)&&checks.length>=6&&checks.length<=128,'Measure four corners and six independent checks.');
 function marker(m){
  requireFloor(m&&((typeof m.id==='string'&&m.id.trim().length>0&&m.id.length<=96)||
   (integer(m.id)&&m.id>=0))&&point(m.pixel)&&
   (!('visible' in m)||m.visible===true)&&(!('confidence' in m)||(finite(m.confidence)&&m.confidence>=.8&&m.confidence<=1))&&
   ['clipped','hidden','inferred','occluded','placeholder'].every(key=>!(key in m)||m[key]===false),
   'Landmark unavailable.');
  return {id:String(m.id),pixel:[...m.pixel],uv:ray(m.pixel)};
 }
 const points=[];
 for(const m of [...corners,...checks]){
  const data=marker(m);
  requireFloor(point(m.xz)&&abs(m.xz[0])<=2.94&&abs(m.xz[1])<=2.19,'Reference outside Studio 01.');
  data.xz=[...m.xz];
  requireFloor(points.every(other=>other.id!==data.id&&distance(other.xz,data.xz)>=.05&&
   distance(other.pixel,data.pixel)>=1),'Repeated floor observation.');
  points.push(data);
 }
 const fit=points.slice(0,4),held=points.slice(4);
 const world=fit.map(p=>p.xz),rays=fit.map(p=>p.uv);
 // Clockwise near-left, near-right, far-right, far-left. Check all four
 // triples in both spaces before constructing the projective map.
 function spread(p){
  const [a,b,c,d]=p,area=areaScale(p);
  requireFloor(a[0]<b[0]&&d[0]<c[0]&&a[1]>d[1]&&b[1]>c[1]&&area>0&&
   p.every((v,i)=>cross(v,p[(i+1)%4],p[(i+2)%4])<-.04*area),
   'Check corner order, handedness and spread.');
 }
 spread(world);
 spread(rays);
 requireFloor(areaScale(world)>=.25&&areaScale(fit.map(p=>p.pixel))>=.01*cols*rows&&
  !world.every(p=>p.every(v=>v===0||v===1)),'Use measured corners across the floor.');
 const ref=held.map(p=>p.xz);
 requireFloor(areaScale(ref)>=.12*areaScale(world)&&ref.some(a=>ref.some(b=>ref.some(c=>
  abs(cross(a,b,c))>=.05*areaScale(world)))),'Spread the withheld points across the floor.');

 // Fit only corners in local (right, depth) metres. Centering the camera
 // rays makes the fixed homogeneous scale safe even with an offset crop.
 const [ox,oz]=world[0],mx=mean(rays,0),my=mean(rays,1),rows8=[];
 for(const {uv:[u,v],xz:[X,Z]} of fit){
  const x=u-mx,y=v-my,r=X-ox,d=oz-Z;
  rows8.push([x,y,1,0,0,0,-x*r,-y*r,r],[0,0,0,x,y,1,-x*d,-y*d,d]);
 }
 for(let i=0;i<8;i++){
  let pivot=i;
  for(let j=i+1;j<8;j++)if(abs(rows8[j][i])>abs(rows8[pivot][i]))pivot=j;
  [rows8[i],rows8[pivot]]=[rows8[pivot],rows8[i]];
  const s=rows8[i][i];
  requireFloor(abs(s)>1e-10,'Degenerate corner alignment.');
  for(let k=i;k<=8;k++)rows8[i][k]/=s;
  for(let j=0;j<8;j++)if(j!==i){
   const m=rows8[j][i];
   for(let k=i;k<=8;k++)rows8[j][k]-=m*rows8[i][k];
  }
 }
 // Convert the local axes exactly once. The frozen 3x3 transform maps
 // undistorted (x, y, 1) to homogeneous DDD (X, Z, W), with +Y up.
 const [a,b,c,d,e,f,g,h8]=rows8.map(r=>r[8]);
 const row=(u,v,k)=>Object.freeze([u,v,k-u*mx-v*my]);
 const transform=Object.freeze([row(a+ox*g,b+ox*h8,c+ox),row(oz*g-d,oz*h8-e,oz-f),row(g,h8,1)]);
 function mapped([x,y]){
  const [u,v,w]=transform.map(([l,m,n])=>x*l+y*m+n);
  requireFloor(w>.01&&finite(u/w)&&finite(v/w),'Floor projection is unstable.');
  return [u/w,v/w];
 }
 function inside(p){
  requireFloor(world.every((v,i)=>cross(v,world[(i+1)%4],p)<=1e-10),'Outside verified floor.');
  return p;
 }
 for(const p of fit)requireFloor(distance(mapped(p.uv),p.xz)<1e-7);
 const maxErrorM=Math.max(...held.map(p=>distance(inside(mapped(p.uv)),inside(p.xz))));
 requireFloor(maxErrorM<=.15+1e-12,'Floor check exceeds 15 cm.');
 function project(pixel){return inside(mapped(ray(pixel)))}
 function recheck(observed){
  requireFloor(Array.isArray(observed)&&observed.length===4,'Recheck all four landmarks.');
  const remaining=new Map(fit.map(p=>[p.id,p]));
  for(const item of observed){
   const m=marker(item),original=remaining.get(m.id);
   requireFloor(original&&(!('xz' in item)||(point(item.xz)&&distance(original.xz,item.xz)===0))&&
    distance(original.pixel,m.pixel)<=3&&distance(original.xz,mapped(m.uv))<=.05,
    'Camera moved or landmarks changed.');
   remaining.delete(m.id);
  }
  return true;
 }
 return Object.freeze({project,recheck,maxErrorM,transform});
}
