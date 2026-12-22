// VP3 DDD • One still, one visible surface. Camera points use +d forward.
// The exported room is right-handed, Y up, in estimated metres.
const {abs,min,max,hypot,round,floor}=Math;
function unit(p){return p.map(v=>v/(hypot(...p)||1))}
function cross([a,b,c],[x,y,z]){return [b*z-c*y,c*x-a*z,a*y-b*x]}
function dot(a,b){return a[0]*b[0]+a[1]*b[1]+a[2]*b[2]}
function sub(a,b){return a.map((v,i)=>v-b[i])}
function plane(points,nx,ny){
 const pool=[];
 for(let j=0;j<ny;j+=2)for(let i=0;i<nx;i+=2){
  if(j<ny*.5)continue;
  const v=points[j*nx+i];if(v)pool.push(v)
 }
 if(pool.length<35)return null;
 let seed=431,win=0,best=null;
 const pick=()=>pool[floor(((seed=Math.imul(seed,1664525)+1013904223>>>0)/4294967296)*pool.length)];
 // RANSAC rejects narrow bands, steep surfaces and planes with significant geometry below.
 for(let i=0;i<560;i++){
  let a=pick(),b=pick(),c=pick(),n=cross(sub(b,a),sub(c,a));
  if(hypot(...n)<.054)continue;
  n=unit(n);if(n[1]<0)n=n.map(v=>-v);
  if(n[1]<.72||abs(n[0])>.35)continue;
  let h=-dot(n,a);if(h<.58||h>2.65)continue;
  let hit=0,below=0,lo=Infinity,hi=-Infinity,left=Infinity,right=-Infinity;
  for(let p of pool){
   let e=dot(p,n)+h;
   if(e<-.16){below++;continue}
   if(abs(e)>.065+min(.064,.009*p[2]))continue;
   hit++;lo=min(lo,p[2]);hi=max(hi,p[2]);left=min(left,p[0]);right=max(right,p[0])
  }
  if(hit<.07*pool.length||below>pool.length*.10||hi-lo<.52||right-left<.73)continue;
  const score=(hit-2.4*below)*(1-.55*abs(n[0])-.12*abs(n[2]));
  if(score>win){best={h,n};win=score}
 }
 return best
}
// Retain only long, thinned contours for the wire layer. Discard luminance and pixels.
// Pixel coordinates are reprojected into the actual estimated surface in the next step.
export function strokes(rgba,w,h){
 const gray=new Float32Array(w*h),blur=new Float32Array(w*h),mag=new Float32Array(w*h);
 const ax=new Float32Array(w*h),ay=new Float32Array(w*h);
 for(let k=0;k<w*h;k++)gray[k]=.213*rgba[4*k]+.715*rgba[4*k+1]+.072*rgba[4*k+2];
 for(let j=1;j<h-1;j++)for(let i=1;i<w-1;i++){
  let k=j*w+i;blur[k]=(gray[k]*4+(gray[k-1]+gray[k+1]+gray[k-w]+gray[k+w])*2+gray[k-w-1]+gray[k+w+1]+gray[k+w-1]+gray[k-w+1])/16
 }
 for(let j=2;j<h-2;j++)for(let i=2;i<w-2;i++){
  const k=j*w+i;
  const dx=(blur[k+1]-blur[k-1])*.5+(blur[k-w+1]+blur[k+w+1]-blur[k-w-1]-blur[k+w-1])*.25;
  const dy=(blur[k+w]-blur[k-w])*.5+(blur[k+w-1]+blur[k+w+1]-blur[k-w-1]-blur[k-w+1])*.25;
  const v=hypot(dx,dy);mag[k]=v;if(v>.01){ax[k]=dx/v;ay[k]=dy/v}
 }
 const all=new Map(),out=[];
 for(let j=3;j<h-3;j++)for(let i=3;i<w-3;i++){
  const k=j*w+i,m=mag[k];if(m<17)continue;
  const d=round(ax[k])+round(ay[k])*w,ma=mag[k-d],mb=mag[k+d];
  if(m<ma||m<=mb)continue;
  let sub=.5*(ma-mb)/(ma+mb-2*m||1);
  all.set(k,[(i+ax[k]*sub)/(w-1),(j+ay[k]*sub)/(h-1)])
 }
 const used=new Set();
 function walk(start,dir){
  let p=start,path=[];
  for(let n=0;n<800;n++){
   let target=null,score=.21;
   for(let dy=-1;dy<=1;dy++)for(let dx=-1;dx<=1;dx++){
    let v=p+dy*w+dx;if(!all.has(v)||used.has(v))continue;
    let sim=abs(ax[p]*ax[v]+ay[p]*ay[v]),heading=(-ay[start]*dx+ax[start]*dy)*dir;
    if(p===start&&heading<.01)continue;
    const q=sim-.6*abs(ax[p]*dx+ay[p]*dy)/hypot(dx,dy);
    if(q>score){target=v;score=q}
   }
   if(!target)break;
   p=target;used.add(p);path.push(p)
  }
  return path
 }
 for(let k of all.keys()){
  if(used.has(k)||mag[k]<29)continue;used.add(k);
  const row=[...walk(k,-1).reverse(),k,...walk(k,1)];
  if(row.length<7)continue;
  const line=[];
  for(let t=0;t<row.length;t+=2)line.push(all.get(row[t]));
  out.push(line)
 }
 return out
}

export function surface(depth,w,h,aspect=w/h,contours=[]){
 if(!Number.isFinite(aspect)||aspect<.12||aspect>8||w*h!==depth.length)throw Error('No usable frame. Retake the snapshot.');
 const nx=round(150*min(1,aspect))+1,ny=round(150*min(1,1/aspect))+1;
 const fx=.5/Math.tan(32*Math.PI/180),a=min(1,aspect)/fx,b=min(1,1/aspect)/fx;
 let points=[],depths=[];
 for(let j=0;j<ny;j++)for(let i=0;i<nx;i++){
  const u=i/(nx-1),v=j/(ny-1),x=round(u*(w-3))+1,y=round(v*(h-3))+1;
  let samples=[];
  for(let s=-1;s<=1;s++)for(let r=-1;r<=1;r++)samples.push(depth[(y+s)*w+x+r]);
  const d=samples.sort((x,y)=>x-y)[4];
  if(!(d>.10&&d<19.9)){points.push(null);continue}
  depths.push(d);points.push([(u-.5)*a*d,(.5-v)*b*d,d])
 }
 if(depths.length<.18*nx*ny)throw Error('Depth is unclear. Try better light and more of the room.');
 depths.sort((x,y)=>x-y);
 // Smooth small depth fluctuations without averaging furniture across the background.
 for(let sweep=0;sweep<2;sweep++){
  points=points.map((p,i)=>{
   if(!p)return null;
   const x=i%nx,y=floor(i/nx),k=.034*p[2]+.009;
   let total=0,sum=0;
   for(let r=max(y-2,0);r<=min(ny-1,y+2);r++)for(let u=max(x-2,0);u<=min(nx-1,x+2);u++){
    const q=points[r*nx+u];if(!q)continue;
    const v=1/(1+.24*((u-x)**2+(r-y)**2)+((q[2]-p[2])/k)**4);
    sum+=q[2]*v;total+=v
   }
   const scale=sum/(total*p[2]);return p.map(d=>d*scale)
  })
 }
 const cutoff=depths[floor(depths.length*.982)]*1.08;
 points=points.map(p=>p&&p[2]<=cutoff?p:null);
 const fit=plane(points,nx,ny),up=fit?.n||[0,1,0],rt=unit([up[1],-up[0],0]),forward=cross(rt,up);
 const height=fit?.h??0;
 const P=points.map(p=>p?[dot(p,rt),dot(p,up)+height,-dot(p,forward)]:null);
 const floorHit=P.map(p=>!!fit&&!!p&&abs(p[1])<.085+min(.048,.008*abs(p[2])));
 // Split at depth discontinuities. Skip triangles rather than stretching through gaps.
 const batches=[{name:'Floor estimate',kind:'floor',faces:[],lines:[]},{name:'Visible room and objects',kind:'object',faces:[],lines:[]}];
 const used=new Set(),validFloor=new Set();
 function edge(i,j){let u=points[i],v=points[j];if(!u||!v)return false;
  return abs(u[2]-v[2])<.065+.089*min(u[2],v[2])}
 function tri(i,j,k,a,b,c,r,s){
  if(!edge(i,j)||!edge(j,k)||!edge(k,i))return;
  const ground=floorHit[i]&&floorHit[j]&&floorHit[k],batch=batches[ground?0:1];
  batch.faces.push(i,j,k);used.add(i);used.add(j);used.add(k);
  if(ground){validFloor.add(i);validFloor.add(j);validFloor.add(k)}
  // Draw every other contour. Keep original tessellation for the surface.
  if(r%4===0)batch.lines.push(a,b);
  if(s%4===0)batch.lines.push(b,c)
 }
 for(let j=0;j<ny-1;j++)for(let i=0;i<nx-1;i++){
  const f=j*nx+i,g=f+nx;tri(f,g,g+1,f,g,g+1,i,j+1);tri(f,g+1,f+1,f,f+1,g+1,j,i+1)
 }
 if(used.size<.14*nx*ny)throw Error('Too little connected geometry. Face the room and try again.');
 const lo=[Infinity,Infinity,Infinity],hi=lo.map(x=>-x);
 for(let i of used){
  const p=P[i];if(validFloor.has(i))p[1]=0;
  for(let k=0;k<3;k++){lo[k]=min(lo[k],p[k]);hi[k]=max(hi[k],p[k])}
 }
 // Keep object boundaries in the wire layer even where the coarse grid skips them.
 for(const b of batches){
  const open=new Set(),stride=nx*ny;
  for(let k=0;k<b.faces.length;k+=3){
   for(let j=0;j<3;j++){
    let x=b.faces[k+j],y=b.faces[k+(j+1)%3],key=min(x,y)*stride+max(x,y);
    if(open.has(key))open.delete(key);else open.add(key)
   }
  }
  b.outline=[];
  for(let key of open)b.outline.push(floor(key/stride),key%stride);
 }
 const paths=[],occupied=new Set(),support=new Set(),step=.09,key=(x,z)=>x*10000+z;
 for(let i of used){
  const [x,y,z]=P[i],k=key(round(x/step),round(z/step));
  if(validFloor.has(i))support.add(k);
  else if(y>.13&&y<1.86)occupied.add(k)
 }
 let top=-Infinity,spot=null;
 for(let i of validFloor){
  const [x,,z]=P[i],ix=round(x/step),iz=round(z/step);
  let hits=0,blocked=false;
  for(let dx=-6;dx<=6&&!blocked;dx++)for(let dz=-6;dz<=6;dz++){
   const dist=dx*dx+dz*dz,k=key(ix+dx,iz+dz);
   if(dist<=36&&occupied.has(k)){blocked=true;break}
   if(dist<=15&&support.has(k))hits++
  }
  if(blocked||hits<8)continue;
  let u=(i%nx)/(nx-1),v=floor(i/nx)/(ny-1);
  if(u<.055||u>.945||v>.985)continue;
  const score=min(hits,29)/35-abs(u-.5)-abs(v-.826)*1.3;
  if(score>top){top=score;spot=[x,z,0]}
  paths.push([x,z])
 }
 const detail=[];
 for(const path of contours){
  let prev=null;
  for(const [u,v] of path){
   const x=u*(nx-1),y=v*(ny-1),i=floor(x),j=floor(y),a=x-i,b=y-j;
   if(i>=nx-1||j>=ny-1){prev=null;continue}
   const q=i+j*nx,ix=a<=b?[q,q+nx,q+nx+1]:[q,q+nx+1,q+1];
   if(ix.some(i=>!used.has(i))||!edge(ix[0],ix[1])||!edge(ix[1],ix[2])||!edge(ix[2],ix[0])){prev=null;continue}
   const k=a<=b?[1-b,b-a,a]:[1-a,b,a-b];
   const pos=[0,1,2].map(t=>(P[ix[0]][t]*k[0]+P[ix[1]][t]*k[1]+P[ix[2]][t]*k[2])*.9975+(t===1?.0025*height:0));
   if(prev&&hypot(...sub(pos,prev))<.29)detail.push(...prev,...pos);
   prev=pos
  }
 }
 const coords=new Float32Array(P.length*3);
 for(let i of used)coords.set(P[i],3*i);
 const extra={capture:true,bounds:[lo,hi],pose:spot||[0,0,0],placed:!!spot,
  camera:{right:[rt[0],up[0],-forward[0]],up:[rt[1],up[1],-forward[1]],back:[-rt[2],-up[2],forward[2]],height,span:[a,b]},
  approximate:true,longAxisFov:64,estimatedHeight:fit?.h??null,meshPoints:used.size};
 return {coords,detail,batches:batches.filter(b=>b.faces.length),paths,extra}
}
export function captureModel(bytes,surface){
 const data=bytes instanceof Uint8Array?bytes:new Uint8Array(bytes);
 const len=new DataView(data.buffer,data.byteOffset).getUint32(12,true);
 const doc=JSON.parse(new TextDecoder().decode(data.subarray(20,20+len)));
 const {coords,batches,extra}=surface;
 if(doc.skins?.[0]?.joints.length!==53||doc.nodes[53]?.mesh!==0)throw Error('This version needs the DDD avatar.');
 // Preserve the original skin, inverse binds and wire map. No animation clips in a snapshot.
 delete doc.animations;
 const last=max(doc.images[0].bufferView,...doc.accessors.slice(0,7).map(a=>a.bufferView));
 doc.bufferViews.length=last+1;doc.accessors.length=7;
 let size=max(...doc.bufferViews.map(b=>(b.byteOffset||0)+b.byteLength));size=(size+3)&~3;
 const pieces=[data.subarray(len+28,len+28+size)];
 function add(a,attr=false){
  let bv=doc.bufferViews.push({byteOffset:size,byteLength:a.byteLength,buffer:0,target:attr?34962:34963})-1;
  let pad=(-a.byteLength)&3;size+=a.byteLength+pad;pieces.push(a,new Uint8Array(pad));
  const spec={bufferView:bv,count:attr?a.length/3:a.length,componentType:attr?5126:5123,type:attr?'VEC3':'SCALAR'};
  if(attr){
   spec.min=[Infinity,Infinity,Infinity];spec.max=spec.min.map(x=>-x);
   a.forEach((v,i)=>{const k=i%3;spec.min[k]=min(v,spec.min[k]);spec.max[k]=max(v,spec.max[k])})
  }
  return doc.accessors.push(spec)-1
 }
 const [x,z]=extra.pose;doc.nodes[0].translation=[x,-doc.accessors[1].min[1],z];
 doc.materials[0].emissiveFactor=[.08,1,.68];doc.extensionsUsed=['KHR_materials_unlit'];
 doc.scenes=[{name:'Agent Eyes • Estimated visible surfaces',nodes:extra.placed?[0,53]:[],extras:extra}];doc.scene=0;
 if(!extra.placed){
  // Some importers load unreferenced skeletons. Keep no avatar data in a surface-only GLB.
  doc.nodes=[];doc.meshes=[];doc.accessors=[];doc.bufferViews=[];doc.materials=[];
  for(const k of ['skins','images','textures','samplers'])delete doc[k];
  size=0;pieces.length=0
 }
 for(const b of batches){
  const primitives=[],verts=[],remap=new Map();
  for(let i of b.faces)if(!remap.has(i)){remap.set(i,verts.length/3);verts.push(...coords.subarray(3*i,3*i+3))}
  const pos=add(new Float32Array(verts),true);
  for(let pass of [0,1,2]){
   const mode=pass?1:4;
   const idx=[b.faces,b.lines,b.outline][pass];if(!idx.length)continue;
   const floor=b.kind==='floor',color=pass===2?[.55,.84,.96]:mode===4?(floor?[.007,.023,.047]:[.009,.027,.06]):floor?[.075,.204,.27]:[.105,.26,.42];
   const material=doc.materials.push({name:b.name+(mode===1?' edges':''),doubleSided:true,pbrMetallicRoughness:{baseColorFactor:[...color,1],metallicFactor:0,roughnessFactor:.85},extensions:{KHR_materials_unlit:{}}})-1;
   primitives.push({attributes:{POSITION:pos},mode,material,indices:add(Uint16Array.from(idx,x=>remap.get(x)))})
  }
  const mesh=doc.meshes.push({name:b.name,primitives})-1;
  doc.scenes[0].nodes.push(doc.nodes.push({mesh,name:b.name,extras:{kind:b.kind}})-1)
 }
 if(surface.detail?.length){
  const material=doc.materials.push({name:'Contour lines',doubleSided:true,pbrMetallicRoughness:{baseColorFactor:[.34,.69,.89,1],metallicFactor:0,roughnessFactor:.95},extensions:{KHR_materials_unlit:{}}})-1;
  const primitives=[];
  for(let j=0;j<surface.detail.length;j+=60000*3){
   const verts=new Float32Array(surface.detail.slice(j,j+60000*3));
   const pos=add(verts,true);
   primitives.push({attributes:{POSITION:pos},mode:1,material,indices:add(Uint16Array.from({length:verts.length/3},(_,i)=>i))})
  }
  const name='Visible contours',mesh=doc.meshes.push({name,primitives})-1;
  doc.scenes[0].nodes.push(doc.nodes.push({mesh,name,extras:{kind:'object'}})-1)
 }
 doc.buffers=[{byteLength:size}];doc.asset.generator='VP3 DDD · Agent Eyes room mesh';
 const j=new TextEncoder().encode(JSON.stringify(doc)),pad=new Uint8Array((-j.length)&3).fill(32),jsonLen=j.length+pad.length;
 return new Blob([new Uint32Array([0x46546c67,2,28+jsonLen+size,jsonLen,0x4e4f534a]),j,pad,new Uint32Array([size,0x004e4942]),...pieces],{type:'model/gltf-binary'})
}
