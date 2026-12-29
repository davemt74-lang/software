// Isolated Studio 01 cutaway. Only use the pinned GLB after verifyStudio01.
// As in ddd-room-view, the three axes are metres, Y up, north at -Z.
// Cache static geometry separately so replay only skins and shades the actor.
const {abs,min,max,cos,sin,ceil,floor,round,PI}=Math;
const rad=PI/180;

function geometry(glb,layout,studioObjectId){
 // Typed GLB accessors require alignment even for a verified subarray.
 if(glb.byteOffset%4)glb=new Uint8Array(glb);
 const size=new DataView(glb.buffer,glb.byteOffset).getUint32(12,true);
 const model=JSON.parse(new TextDecoder().decode(glb.subarray(20,size+20)));
 function read(index){
  const a=model.accessors[index],view=model.bufferViews[a.bufferView];
  const Type=a.componentType===5126?Float32Array:Uint16Array;
  return new Type(glb.buffer,glb.byteOffset+size+28+(a.byteOffset||0)+(view.byteOffset||0),a.count*(a.type==='VEC3'?3:1));
 }
 const room=[];
 // Use opposite corners of each placed footprint as the contact shadow basis.
 const blocks=Object.values(layout.objects).filter(o=>o.block).map(({block})=>{
  const [[ax,az],,[bx,bz]]=block.cornersUm;
  return {x:(ax+bx)/2e6,z:(az+bz)/2e6,width:abs(ax-bx)*.8e-6,depth:abs(az-bz)*.8e-6};
 });
 for(const node of model.nodes){
  if(!node.extras)continue;
  const {side,kind}=node.extras;
  if(side&&side!=='W'&&side!=='N')continue;
  const {world}=layout.objects[studioObjectId(node.name)];
  const angle=world.yawDeg*rad,origin=world.xyzUm.map(x=>x/1e6);
  for(const p of model.meshes[node.mesh].primitives){
   const rgb=model.materials[p.material].pbrMetallicRoughness.baseColorFactor.slice(0,3).map(c=>255*c**(1/2.2));
   room.push({side,kind,angle,origin,rgb,edge:p.mode===1,
    vertices:read(p.attributes.POSITION),indices:read(p.indices)});
  }
 }
 const skin=model.meshes[0].primitives[0];
 return {room,blocks,avatar:{vertices:new Float32Array(read(skin.attributes.POSITION).length),indices:read(skin.indices)}};
}

// Fit all visible corners of the cutaway, including the foundation. Use
// orthographic projection for the floor plan so equal distances stay equal.
function camera(w,h,top,shadows){
 const yaw=top?0:.49,pitch=top?PI/2:.58;
 const a=cos(yaw),b=sin(yaw),c=cos(pitch),d=sin(pitch);
 let cx=0,cy=0,s=1;
 function project(x,y,z,out=[],k=0){
  const along=b*x+a*z,depth=d*y+c*along;
  const q=top?1:1/(1-depth/24);
  out[k]=cx+s*q*(a*x-b*z);
  out[k+1]=cy+s*q*(d*along-c*y);
  out[k+2]=depth*q;
  return out;
 }
 const u=[],v=[];
 for(const x of [-3.08,3.08])for(const z of [-2.33,2.33])for(const y of [-.2,2.87]){
  if(!top&&x>0&&z>0&&y>0)continue;
  const [i,j]=project(x,y,z);u.push(i);v.push(j);
 }
 s=.95*min(w/(max(...u)-min(...u)),h/(max(...v)-min(...v)));
 cx=(w-s*(max(...u)+min(...u)))/2;
 cy=(h-s*(max(...v)+min(...v)))/2;
 // Recover world X/Z from a pixel and its projected depth for lighting.
 function ground(i,j,depth){
  const q=top?1:1/(1+depth/24);
  const along=(d*(j-cy)/s+c*depth)*q,right=(i-cx)*q/s;
  const x=a*right+b*along,z=a*along-b*right;
  return shadows(x,z);
 }
 return {s,project,top,ground};
}

// Precompute floor and rug lighting on a 2 cm grid for both projections.
function lighting(blocks){
 const halfX=160,halfZ=120,stride=2*halfX+1,samples=50;
 const texture=new Float32Array(stride*(2*halfZ+1));
 for(let j=0;j<=halfZ*2;j++)for(let i=0;i<=halfX*2;i++){
  const x=(i-halfX)/samples,z=(j-halfZ)/samples;
  let light=1.15-.53*Math.exp(-min(3-abs(x),2.25-abs(z))*4);
  for(const block of blocks){
   const u=(x-block.x)/block.width;
   if(abs(u)>2)continue;
   const v=(z-block.z)/block.depth;
   if(abs(v)<2)light-=.77*Math.exp(-1.9*(u*u+v*v));
  }
  texture[j*stride+i]=max(.29,light);
 }
 return (x,z)=>texture[round(samples*z+halfZ)*stride+round(samples*x+halfX)];
}

function transform({vertices,angle,origin},camera,out=new Float32Array(vertices.length)){
 const a=cos(angle),b=sin(angle),[x,y,z]=origin;
 for(let i=0;i<vertices.length;i+=3){
  const u=vertices[i],v=vertices[i+2];
  camera.project(x+a*u+b*v,y+vertices[i+1],z+a*v-b*u,out,i);
 }
 return out;
}

// Depth-test the GLB's own wire primitives against filled triangles. Keep
// depth in projected space for perspective-correct interpolation.
function raster(context,w,h,scale){
 const frame=context.createImageData(w,h),pixels=new Uint32Array(frame.data.buffer);
 const depth=new Float32Array(w*h);
 function color([r,g,b],light){
  return 0xff000000|(min(255,round(light*b))<<16)|(min(255,round(light*g))<<8)|min(255,round(light*r));
 }
 function faces(p,indices,rgb,ground,cull=false){
  for(let i=0;i<indices.length;i+=3){
   const a=indices[i]*3,b=indices[i+1]*3,c=indices[i+2]*3;
   const x=p[a],y=p[a+1],z=p[a+2];
   const u=p[b]-x,v=p[b+1]-y,t=p[b+2]-z;
   const m=p[c]-x,n=p[c+1]-y,r=p[c+2]-z;
   const det=u*n-v*m;
   if(abs(det)<1e-5||(cull&&det>0))continue;
   const left=max(0,ceil(x+min(0,u,m))),right=min(w-1,floor(x+max(0,u,m)));
   const top=max(0,ceil(y+min(0,v,n))),bottom=min(h-1,floor(y+max(0,v,n)));
   if(left>right||top>bottom)continue;
   const dx=scale*(v*r-t*n)/det,dy=scale*(t*m-u*r)/det;
   const light=(.57-.38*dx-.67*dy)/Math.sqrt(1+dx*dx+dy*dy);
   const gain=.82+.58*max(0,light),fill=color(rgb,gain);
   for(let j=top;j<=bottom;j++)for(let k=left;k<=right;k++){
    const f=((k-x)*n-(j-y)*m)/det,g=((j-y)*u-(k-x)*v)/det;
    if(f<-.0001||g<-.0001||f+g>1.0001)continue;
    const d=z+f*t+g*r,q=j*w+k;
    if(d>=depth[q]){
     depth[q]=d;
     pixels[q]=ground?color(rgb,gain*ground(k,j,d)):fill;
    }
   }
  }
 }
 function wires(p,indices,rgb,skin=false){
  const fill=color(rgb,skin?1:1.22),bias=1.6/scale;
  function edge(a,b){
   const x=p[a],y=p[a+1],z=p[a+2],dx=p[b]-x,dy=p[b+1]-y,dz=p[b+2]-z;
   const steps=ceil(max(abs(dx),abs(dy)));
   if(steps<1||steps>w+h)return;
   for(let i=0;i<=steps;i++){
    const f=i/steps,u=round(x+dx*f),v=round(y+dy*f),k=v*w+u;
    if(u>=0&&u<w&&v>=0&&v<h&&z+dz*f+bias>=depth[k])pixels[k]=fill;
   }
  }
  // The shipped skin packs two non-diagonal edges per six-index quad.
  for(let k=0;k<indices.length;k+=skin?6:2){
   edge(indices[k]*3,indices[k+1]*3);
   if(skin)edge(indices[k]*3,indices[k+5]*3);
  }
 }
 function reset(){pixels.fill(0);depth.fill(-Infinity)}
 reset();
 return {faces,wires,reset,flush(){context.putImageData(frame,0,0)}};
}

function layer(w,h){
 const canvas=document.createElement('canvas');
 canvas.width=w;canvas.height=h;
 return canvas.getContext('2d');
}

function backdrop(w,h,cam,room,guides){
 const out=layer(w,h),scene=layer(w,h),mesh=raster(scene,w,h,cam.s);
 const light=out.createRadialGradient(w*.45,h*.42,0,w*.45,h*.42,w*.63);
 light.addColorStop(0,'#183750');light.addColorStop(1,'#0b1724');
 out.fillStyle=light;out.fillRect(0,0,w,h);
 const parts=room.filter(part=>!(cam.top&&part.side));
 for(const part of parts)if(!part.edge){
  const surface=part.kind==='floor'||part.kind==='rug';
  mesh.faces(transform(part,cam),part.indices,part.rgb,surface?cam.ground:null,surface);
 }
 for(const part of parts)if(part.edge&&(guides||part.kind!=='floor')){
  mesh.wires(transform(part,cam),part.indices,part.rgb);
 }
 mesh.flush();
 out.shadowBlur=h*.045;out.shadowOffsetY=h*.02;out.shadowColor='#020813cc';
 out.drawImage(scene.canvas,0,0);
 return out.canvas;
}

function marker(ctx,cam,ratio,{pos:[x,z],trail=[],yaw,blocked}){
 const tint=blocked?'#ffc580':'#65f5d2';
 ctx.save();
 ctx.lineCap='round';ctx.lineJoin='round';
 if(trail.length>1){
  ctx.beginPath();
  for(const [a,b] of trail){
   const [u,v]=cam.project(a,.021,b);
   ctx.lineTo(u,v);
  }
  ctx.lineWidth=5*ratio;ctx.strokeStyle='#072338';ctx.stroke();
  ctx.strokeStyle='#a1e7ff';ctx.lineWidth=2*ratio;
  ctx.setLineDash([5*ratio,5*ratio]);ctx.stroke();ctx.setLineDash([]);
  const [u,v]=cam.project(trail[0][0],.021,trail[0][1]);
  ctx.beginPath();ctx.arc(u,v,3.3*ratio,0,PI*2);ctx.fillStyle='#a1e7ff';ctx.fill();
 }
 function polar(r,angle){
  const a=angle*rad,[u,v]=cam.project(x+r*sin(a),.025,z+r*cos(a));
  ctx.lineTo(u,v);
 }
 ctx.beginPath();
 for(let i=0;i<=360;i+=5)polar(.415,i);
 ctx.shadowBlur=10*ratio;ctx.shadowColor=tint+'ab';
 ctx.fillStyle=tint+'28';ctx.fill();ctx.strokeStyle=tint;ctx.lineWidth=1.5*ratio;ctx.stroke();
 ctx.beginPath();
 polar(.46,yaw-12);polar(.61,yaw);polar(.46,yaw+12);
 ctx.fillStyle=tint;ctx.fill();
 ctx.restore();
}

export function makeStage(canvas,{glb,rig,layout,studioObjectId}){
 const {room,blocks,avatar}=geometry(glb,layout,studioObjectId);
 const shadows=lighting(blocks);
 const ctx=canvas.getContext('2d',{alpha:false}),points=new Float32Array(avatar.vertices.length);
 let background,cam,actor,mesh,key,closed=false;
 function draw(state){
  if(closed||!canvas.clientWidth||!canvas.clientHeight)return;
  const {pos,yaw,walking,phase=0,mode,showFloor=true,pose}=state;
  const cw=canvas.clientWidth,ch=canvas.clientHeight;
  const ratio=min(2.5,max(2,window.devicePixelRatio),Math.sqrt(2800000/(cw*ch)));
  const w=round(cw*ratio),h=round(ch*ratio);
  const frameKey=[w,h,mode,showFloor].join('/');
  if(key!==frameKey){
   canvas.width=w;canvas.height=h;
   cam=camera(w,h,mode==='top',shadows);
   background=backdrop(w,h,cam,room,showFloor);
   // A separate transparent layer keeps the single tracked actor readable
   // even from angles where a cabinet would obscure the legs.
   const size=ceil(3.9*cam.s);
   actor=layer(size,size);mesh=raster(actor,size,size,cam.s);key=frameKey;
  }
  ctx.drawImage(background,0,0);
  marker(ctx,cam,ratio,state);
  const current=pose??rig.sample(walking?'Walk':'Idle',phase);
  if(!rig.groundMesh(current,avatar.vertices,0))return;
  avatar.origin=[pos[0],0,pos[1]];avatar.angle=yaw*rad;
  transform(avatar,cam,points);
  const [u,v]=cam.project(pos[0],.85,pos[1]);
  const x=round(u-actor.canvas.width/2),y=round(v-actor.canvas.height/2);
  for(let i=0;i<points.length;i+=3){points[i]-=x;points[i+1]-=y}
  mesh.reset();
  mesh.faces(points,avatar.indices,[6,104,92],null,true);
  mesh.wires(points,avatar.indices,[140,255,220],true);
  mesh.flush();
  ctx.save();
  ctx.shadowBlur=ratio*7;ctx.shadowColor='#42ffd955';
  ctx.drawImage(actor.canvas,x,y);
  ctx.restore();
 }
 function destroy(){
  closed=true;
  background=actor=mesh=cam=null;
  ctx.clearRect(0,0,canvas.width,canvas.height);
 }
 return {draw,destroy};
}
