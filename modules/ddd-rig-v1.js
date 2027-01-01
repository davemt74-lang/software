// The asset has one skin with translation-only bind transforms and uniformly
// sampled motion channels. These helpers are specific to that rig.
const add=(a,b)=>a.map((x,i)=>x+b[i]), sub=(a,b)=>a.map((x,i)=>x-b[i]);
const mul=(a,s)=>a.map(x=>x*s), len=a=>Math.hypot(...a);
const dot=(a,b)=>a.reduce((r,x,i)=>r+x*b[i],0);
const unit=a=>mul(a,1/(len(a)||1)), clip01=x=>Math.min(1,Math.max(0,x));
const cross=([x,y,z],[u,v,w])=>[y*w-z*v,z*u-x*w,x*v-y*u];
const conj=([x,y,z,w])=>[-x,-y,-z,w];
function product([x,y,z,w],[a,b,c,d]){
 return [w*a+d*x+y*c-z*b,w*b+d*y+z*a-x*c,w*c+d*z+x*b-y*a,w*d-x*a-y*b-z*c];
}
function rotate(q,v){return product(product(q,[...v,0]),conj(q)).slice(0,3)}
function align(a,b){
 a=unit(a);b=unit(b);
 if(dot(a,b)<-.99999)return [...unit(cross(a,Math.abs(a[1])<.91?[0,1,0]:[1,0,0])),0];
 return unit([...cross(a,b),1+dot(a,b)]);
}
function slerp(a,b,t) {
 let c=dot(a,b);
 if(c<0){b=mul(b,-1);c=-c}
 if(c>.999)return unit(add(mul(a,1-t),mul(b,t)));
 const theta=Math.acos(c);
 return unit(add(mul(a,Math.sin((1-t)*theta)),mul(b,Math.sin(t*theta))));
}
export function mixPose(from,to,t){
 const out=new Float32Array(from.length);
 for(let i=0;i<out.length;i+=7){
  for(let k=i;k<i+3;k++)out[k]=from[k]+t*(to[k]-from[k]);
  out.set(slerp(Array.from(from.slice(i+3,i+7)),Array.from(to.slice(i+3,i+7)),t),i+3);
 }
 return out;
}
export function sequence(keys,phase){
 const total=keys.reduce((r,k)=>r+k.ms,0);
 let at=phase*total;
 for(let i=0;i<keys.length;i++){
  const key=keys[i];
  if(at<=key.ms){
   const f=clip01(at/key.ms);
   return mixPose(key.pose,keys[(i+1)%keys.length].pose,key.smooth?f*f*(3-2*f):f);
  }
  at-=key.ms;
 }
 return keys[0].pose.slice();
}
export function humanRig(raw){
const jsonLength=new DataView(raw).getUint32(12,true), info=JSON.parse(new TextDecoder().decode(new Uint8Array(raw,20,jsonLength))), start=28+jsonLength;
function accessor(idx){
 const a=info.accessors[idx], b=info.bufferViews[a.bufferView], type=({5126:Float32Array,5123:Uint16Array,5121:Uint8Array})[a.componentType];
 return new type(raw,start+(b.byteOffset||0)+(a.byteOffset||0),a.count*({SCALAR:1,VEC2:2,VEC3:3,VEC4:4,MAT4:16})[a.type]);
}
const prim=info.meshes[0].primitives[0], idx=accessor(prim.indices),att=prim.attributes, positions=accessor(att.POSITION),normals=accessor(att.NORMAL),weights=accessor(att.WEIGHTS_0),bones=accessor(att.JOINTS_0),uv=accessor(att.TEXCOORD_0);
const bind=accessor(info.skins[0].inverseBindMatrices), count=info.skins[0].joints.length,parents=new Int16Array(count).fill(-1);
let loc=new Float32Array(count*7),world=new Float32Array(16*count),skin=new Float32Array(count*16);
info.nodes.slice(0,count).forEach((node,i)=>{loc.set(node.translation,i*7);loc[i*7+6]=1;(node.children||[]).forEach(k=>parents[k]=i)});
const rest=loc.slice(), clips={};
for (const a of info.animations){
 const times=accessor(a.samplers[0].input);
 clips[a.name]={duration:times[times.length-1],last:times.length-1,channels:a.channels.map(ch=>{
  const size=ch.target.path==='rotation'?4:3;
  return {data:accessor(a.samplers[ch.sampler].output),at:ch.target.node*7+(size===4?3:0),size};
 })};
}

function sample(clip,phase){
 if(clip==='Neutral')return rest.slice();
 const a=clips[clip],f=phase*a.last,f0=Math.min(a.last-1,Math.floor(f)),df=f-f0;
 loc.set(rest);
 for(const c of a.channels){
  const offset=f0*c.size;
  for(let n=0;n<c.size;n++)loc[c.at+n]=c.data[offset+n]*(1-df)+c.data[offset+c.size+n]*df;
  if(c.size===4)loc.set(unit(Array.from(loc.subarray(c.at,c.at+4))),c.at);
 }

 return loc.slice();
}
function solve(pose){
 loc.set(pose);
 for(let j=0;j<count;j++){
  const a=j*7,b=j*16,p=parents[j]*16;
  let x=loc[a+3],y=loc[a+4],z=loc[a+5],w=loc[a+6],k=2/(x*x+y*y+z*z+w*w);
  for(let r=0;r<3;r++){
   const m=p<0?+(r===0):world[p+r],n=p<0?+(r===1):world[p+4+r],o=p<0?+(r===2):world[p+8+r],i=b+r;
   skin[i]=world[i]=m+k*(-m*(y*y+z*z)+n*(x*y+w*z)+o*(x*z-w*y));
   skin[i+4]=world[i+4]=n+k*(m*(x*y-w*z)-n*(x*x+z*z)+o*(y*z+w*x));
   skin[i+8]=world[i+8]=o+k*(m*(x*z+w*y)+n*(y*z-w*x)-o*(x*x+y*y));
   world[i+12]=(p<0?0:world[p+r+12])+m*loc[a]+n*loc[a+1]+o*loc[a+2];
   skin[i+12]=world[i+12]+world[i]*bind[b+12]+world[i+4]*bind[b+13]+world[i+8]*bind[b+14];
  }
  skin[b+15]=1;
 }
}

const names=info.nodes.slice(0,count).map(n=>n.name);
const id=name=>names.indexOf(name);
const triple=(arr,i)=>Array.from(arr.slice(i,i+3));
const pos=name=>triple(world,id(name)*16+12);
const neutral=name=>triple(rest,7*id(name));
const offset=(name,p)=>add(pos(name),rotate(rotation(name),p));
function rotation(name){
 let q=[0,0,0,1];
 for(let i=id(name);i>0;i=parents[i])q=product(Array.from(loc.slice(7*i+3,7*i+7)),q);
 return q;
}
function setWorld(name,q){
 const i=id(name);
 loc.set(unit(product(conj(rotation(names[parents[i]])),q)),7*i+3);
}
function aim(name,vector,goal){
 if(!goal||len(goal)<.0001)return;
 const old=rotation(name);
 setWorld(name,product(align(rotate(old,vector),goal),old));
}
const handles=[
 ['Head','Head','tip',[0,.178,.024]],['Neck','Chest'],['Chest','Spine1'],
 ['Spine1','Spine'],['Hips','Hips','translate']
];
for(const s of ['.L','.R']){
 handles.push(['UpperArm'+s,'Clavicle'+s],['Forearm'+s,'UpperArm'+s],['Hand'+s,'Forearm'+s,'ik'],
 ['Middle2'+s,'Hand'+s,'tip',mul(neutral('Middle1'+s),1.38)],['Thigh'+s,'Hips'],
 ['Shin'+s,'Thigh'+s],['Foot'+s,'Shin'+s,'ik'],['Toe'+s,'Foot'+s]);
}
function points(pose){
 solve(pose);
 return handles.map(([name,p,k,tip])=>tip?offset(p,tip):pos(name));
}
// Analytic two-link IK with the previous bend direction as the pole.
function drag(pose,index,delta){
 const [name,bone,kind,tip]=handles[index];
 solve(pose);
 if(kind==='translate')loc.set(add(triple(pose,7),delta).map((x,i)=>Math.max(i===1?.25:-1,Math.min(i===1?1.65:1,x))),7);
 else if(kind==='ik'){
  const top=names[parents[id(bone)]],base=pos(top),mid=pos(bone),end=pos(name);
  const a=len(neutral(bone)),b=len(neutral(name)),d=sub(add(end,delta),base);
  const axis=len(d)>.0001?unit(d):unit(sub(end,base)),distance=Math.min(a+b-.00005,Math.max(Math.abs(a-b)+.012,len(d)));
  const lead=unit(sub(end,base)),hint=sub(mid,base);
  let pole=sub(hint,mul(lead,dot(hint,lead)));
  if(len(pole)<.002)pole=rotate(rotation('Hips'),[0,0,name.startsWith('Foot')?1:-1]);
  pole=unit(rotate(align(lead,axis),pole));
  const u=(distance*distance+a*a-b*b)/(2*distance);
  const v=add(mul(axis,u),mul(pole,Math.sqrt(Math.max(0,a*a-u*u))));
  aim(top,neutral(bone),v);
  aim(bone,neutral(name),sub(mul(axis,distance),v));
 }else{
  const cur=tip?offset(bone,tip):pos(name);
  aim(bone,tip||neutral(name),sub(add(cur,delta),pos(bone)));
 }
 return loc.slice();
}
function turn(pose,index,axis,angle){
 solve(pose);
 const bone=handles[index][1];
 setWorld(bone,product([...mul(axis,Math.sin(angle*.5)),Math.cos(angle*.5)],rotation(bone)));
 return loc.slice();
}
function track(result,previous,aspect){
 const frame=result.landmarks?.[0], xyz=result.worldLandmarks?.[0];
 if(result.landmarks?.length!==1||frame?.length!==33||xyz?.length!==33)return null;
 const valid=i=>[xyz[i]?.x,xyz[i]?.y,xyz[i]?.z,frame[i]?.x,frame[i]?.y].every(Number.isFinite)&&
   (frame[i].visibility??xyz[i].visibility??1)>.48&&(frame[i].presence??1)>.45;
 // A laptop camera often ends above the hips. Require strong, in-frame
 // shoulders and a head before mapping a partial pose. Do not infer legs.
 const inside=i=>valid(i)&&frame[i].x>=0&&frame[i].x<=1&&frame[i].y>=0&&frame[i].y<=1;
 if(![11,12].every(inside))return null;
 const upper=![23,24].every(inside);
 if(upper&&(!inside(0)||frame[0].y>=Math.max(frame[11].y,frame[12].y)||
   Math.hypot((frame[11].x-frame[12].x)*aspect,frame[11].y-frame[12].y)<.06))return null;
 const v=xyz.map(p=>p?[p.x,-p.y,-p.z]:[0,0,0]), mid=(i,j)=>mul(add(v[i],v[j]),.5);
 const chest=mid(11,12),hips=upper?null:mid(23,24),up=upper?[0,1,0]:unit(sub(chest,hips));
 if(len(sub(v[11],v[12]))<.08||(!upper&&(len(sub(chest,hips))<.12||len(sub(v[23],v[24]))<.045)))return null;
 function basis(x,y){
  const side=unit(x),fwd=unit(cross(side,y));
  if(len(fwd)<.5)return [0,0,0,1];
  const a=align([1,0,0],side);
  return product(align(rotate(a,[0,1,0]),unit(cross(fwd,side))),a);
 }
 const hipQ=upper?[0,0,0,1]:basis(sub(v[23],v[24]),add(up,[0,1.8,0])),chestQ=basis(sub(v[11],v[12]),up);
 loc.set(upper?rest:(previous||rest));
 // Reset hand landmarks on every body solve, including after opting out.
 loc.set(rest.subarray(23*7),23*7);
 setWorld('Hips',hipQ);
 setWorld('Spine',slerp(hipQ,chestQ,.65));
 setWorld('Spine1',slerp(hipQ,chestQ,.88));
 setWorld('Chest',chestQ);
 if([7,8,0].every(valid)){
  const side=sub(v[7],v[8]),look=sub(v[0],mid(7,8)),h=basis(side,cross(look,side));
  setWorld('Neck',slerp(chestQ,h,.5));setWorld('Head',h);
 }
 // MediaPipe left/right are anatomical. Convert the Y-down, Z-away axes
 // once and keep that mapping when the viewer orbits to the back.
 for(const [s,k] of [['.L',0],['.R',1]]){
  for(const [a,b,i,j] of [['UpperArm','Forearm',11,13],['Forearm','Hand',13,15],
   ['Hand','Middle1',15,19],['Thigh','Shin',23,25],['Shin','Foot',25,27],['Foot','Toe',29,31]]){
   if((!upper||i<23)&&inside(i+k)&&inside(j+k)){
    const dir=sub(v[j+k],v[i+k]);
    if(len(dir)<.015)continue;
    const base=a==='Thigh'||a==='Shin'||a==='Foot'?hipQ:chestQ;
    setWorld(a+s,product(align(rotate(base,neutral(b+s)),dir),base));
   }
  }
 }
 solve(loc);
 const visibleFeet=upper?[]:[27,28].filter(inside);
 if(visibleFeet.length){
  const y=.083+Math.max(...visibleFeet.map(i=>pos('Hips')[1]-pos(i===27?'Foot.L':'Foot.R')[1]));
  loc[8]=Math.min(1.15,Math.max(.32,y));
 }
 // A single camera supplies a *planar* segmentation. Fit that plane to
 // the projected skeleton by least squares, respecting the camera aspect.
 const pairs=[];
 for(const [k,s] of [[0,'.L'],[1,'.R']])for(const [b,j] of [['UpperArm',11],['Forearm',13],['Hand',15],['Thigh',23],['Shin',25],['Foot',27]]){
  if((!upper||j<23)&&inside(j+k))pairs.push([b+s,frame[j+k].x*aspect,-frame[j+k].y]);
 }
 // A visible ankle alone can be above the floor. Prefer the heel or tip on each side.
 const soles=upper?null:[0,1].map(k=>{
  if(!inside(27+k)||!inside(25+k))return null;
  const foot=[29+k,31+k].filter(inside);
  if(!foot.length)return null;
  return [frame[27+k].x,Math.max(...foot.map(i=>frame[i].y))];
 });
 return {pose:loc.slice(),pairs,upper,soles};
}
// The stock mesh has three movable links per finger. Assign sides by
// same-frame anatomical wrists, never CSS mirroring or array order.
function fingers(pose,body,hands,aspect){
 solve(pose);
 for(let i=23;i<53;i++)loc.set(rest.subarray(i*7,i*7+7),i*7);
 const points=hands?.landmarks;
 if(body?.length!==33||!points||points.length>2)return loc.slice();
 const used=new Set(),matches=[];
 for(const [i,row] of points.entries()){
  const w=hands.worldLandmarks?.[i];
  if(row?.length!==21||w?.length!==21||!w.every(p=>[p?.x,p?.y,p?.z].every(Number.isFinite)))continue;
  const costs=[15,16].map(j=>{
   const p=body[j];
   return (p?.visibility??0)>.6?Math.hypot((row[0].x-p.x)*aspect,row[0].y-p.y):Infinity;
  });
  if(!(Math.min(...costs)<.09&&Math.abs(costs[0]-costs[1])>.045))continue;
  const side=costs[0]<costs[1]?'.L':'.R';
  if(used.has(side))return loc.slice();
  used.add(side);matches.push([side,w.map(p=>[p.x,-p.y,-p.z])]);
 }
 for(const [side,w] of matches){
  for(const [i,name] of ['Thumb','Index','Middle','Ring','Little'].entries()){
   for(let n=1;n<=3;n++){
    const j=i*4+n;
    const dir=sub(w[j+1],w[j]);
    if(len(dir)<.004||len(dir)>.1)break;
    aim(name+n+side,neutral(name+Math.min(3,n+1)+side),dir);
   }
  }
 }
 return loc.slice();
}
function fit(pose,pairs){
 solve(pose);
 const q=pairs.map(([bone,x,y])=>[[x,y],pos(bone).slice(0,2)]);
 const mean=i=>mul(q.reduce((r,p)=>add(r,p[i]),[0,0]),1/q.length),u=mean(0),v=mean(1);
 let num=0,den=0;
 for(const [a,b] of q){const x=sub(a,u);num+=dot(x,sub(b,v));den+=dot(x,x)}
 if(den<.001||num<=0)return null;
 const scale=num/den;
 return {xy:sub(v,mul(u,scale)),scale};
}
function exportAnimation(keys){
 // Append the edited loop to a copy of the GLB, preserving its built-in clips.
 const doc=JSON.parse(JSON.stringify(info)),chunks=[new Uint8Array(raw,start)];
 let length=chunks[0].byteLength;
 function append(arr,type){
  const data=new Float32Array(arr),idx=doc.accessors.length;
  const bv=doc.bufferViews.push({buffer:0,byteOffset:length,byteLength:data.byteLength})-1;
  chunks.push(data);length+=data.byteLength;
  const acc={bufferView:bv,componentType:5126,type,count:type==='SCALAR'?arr.length:arr.length/(type==='VEC3'?3:4)};
  if(type==='SCALAR'){acc.min=[0];acc.max=[arr.at(-1)]}
  doc.accessors.push(acc);return idx;
 }
 const frames=[],times=[];
 let ms=0;
 keys.forEach((k,i)=>{
  const n=k.smooth?Math.max(4,Math.min(36,Math.ceil(k.ms/45))):1;
  for(let j=0;j<n;j++){
   const t=j/n;
   frames.push(mixPose(k.pose,keys[(i+1)%keys.length].pose,k.smooth?t*t*(3-2*t):t));
   times.push((ms+t*k.ms)/1000);
  }
  ms+=k.ms;
 });
 frames.push(keys[0].pose);times.push(ms/1000);
 const input=append(times,'SCALAR'),samplers=[],channels=[];
 function channel(node,path,values){
  const output=append(values,path==='translation'?'VEC3':'VEC4');
  channels.push({sampler:samplers.length,target:{node,path}});samplers.push({input,output,interpolation:'LINEAR'});
 }
 channel(1,'translation',frames.flatMap(p=>triple(p,7)));
 for(let j=1;j<count;j++){
  let last;const values=[];
  for(const p of frames){
   let q=Array.from(p.slice(7*j+3,7*j+7));
   if(last&&dot(last,q)<0)q=mul(q,-1);
   values.push(...q);last=q;
  }
  channel(j,'rotation',values);
 }
 doc.animations.unshift({name:'Custom',channels,samplers});doc.buffers[0].byteLength=length;
 const json=new TextEncoder().encode(JSON.stringify(doc)),pad=new Uint8Array((-json.length)&3).fill(32),n=json.length+pad.length;
 return new Blob([new Uint32Array([0x46546c67,2,28+n+length,n,0x4e4f534a]),json,pad,new Uint32Array([length,0x004e4942]),...chunks],{type:'model/gltf-binary'});
}

// Skin the original mannequin into the room's reusable position buffer.
// The lowest point defines the contact plane, including during a crouch.
// Never overwrite a bind vertex or a pose owned by the DDD editor.
function groundMesh(pose,out,baseY){
 if(!pose||pose.length!==rest.length||!pose.every(Number.isFinite)||out.length!==positions.length)return null;
 solve(pose);
 let low=Infinity;
 for(let i=0,j=0;i<positions.length;i+=3,j+=4){
  const x=positions[i],y=positions[i+1],z=positions[i+2];
  let X=0,Y=0,Z=0;
  for(let k=j;k<j+4;k++){
   const w=weights[k];if(w<.000001)continue;
   const b=16*bones[k];
   X+=w*(skin[b]*x+skin[b+4]*y+skin[b+8]*z+skin[b+12]);
   Y+=w*(skin[b+1]*x+skin[b+5]*y+skin[b+9]*z+skin[b+13]);
   Z+=w*(skin[b+2]*x+skin[b+6]*y+skin[b+10]*z+skin[b+14]);
  }
  out[i]=X;out[i+1]=Y;out[i+2]=Z;low=Math.min(low,Y);
 }
 const correction=-low-baseY;
 if(!Number.isFinite(correction))return null;
 for(let i=1;i<out.length;i+=3)out[i]+=correction;
 const adjusted=pose.slice();adjusted[8]+=correction;
 return adjusted;
}

function renderer(stage){
let xray=false,panX=0,panY=0;
// Confidence is transient renderer input. The editor, single-person camera
// and exported animation never inherit an older pair's visibility mask.
const solid=new Float32Array(count).fill(1);
let alpha=solid;
function shaders(gl){
 const program=gl.createProgram();
 for(const [type,src] of [[gl.VERTEX_SHADER,`#version 300 es
precision highp float;
layout(location=0) in vec3 pos;
layout(location=1) in vec3 normal;
layout(location=2) in vec2 uv;
layout(location=3) in vec4 weights;
layout(location=4) in vec4 bones;
uniform mat4 skin[${count}];
uniform float visibility[${count}];
out float confidence;
uniform vec4 cam;
uniform vec4 screen;
out vec2 coord;
out vec3 norm;
out float deep;
vec3 orbit(vec3 p){
 vec3 q=vec3(cam.x*p.x+cam.y*p.z,p.y,-cam.y*p.x+cam.x*p.z);
 return vec3(q.x,q.y*cam.z-q.z*cam.w,q.y*cam.w+q.z*cam.z);
}
void main(){
 mat4 T=weights.x*skin[int(bones.x)]+weights.y*skin[int(bones.y)]+weights.z*skin[int(bones.z)]+weights.w*skin[int(bones.w)];
 confidence=dot(weights,vec4(visibility[int(bones.x)],visibility[int(bones.y)],visibility[int(bones.z)],visibility[int(bones.w)]));
 vec3 q=orbit((T*vec4(pos,1.)).xyz-vec3(0.,.885,.017));
 gl_Position=vec4(q.xy*screen.xy+screen.zw,-q.z*.5,1.);
 norm=orbit(mat3(T)*normal);coord=uv;deep=q.z;
}`],[gl.FRAGMENT_SHADER,`#version 300 es
precision highp float;
in vec2 coord;
in vec3 norm;
in float deep;
in float confidence;
uniform float px;
uniform int ghost;
out vec4 color;
void main(){
 if(confidence<.08)discard;
 vec2 dx=dFdx(coord),dy=dFdy(coord);
 vec2 dist=coord*inversesqrt(max(dx*dx+dy*dy,vec2(0.000000001)));
 float d=min(dist.x,dist.y);
 vec3 n=normalize(norm);
 float sun=clamp(dot(n,vec3(-.48,.66,.57)),0.,1.);
 float rim=pow(clamp(1.-n.z,0.,1.),2.7);
 vec3 base=vec3(.033,.096,.18)+vec3(.064,.15,.209)*sun+vec3(.087,.236,.28)*rim;
 vec3 wire=mix(vec3(.16,.58,.87),vec3(.672,.942,1.),.31+sun*.69);
 float width=px*(.437+.087*max(n.z,0.));
 float line=1.-smoothstep(width-.67,width+.67,d);
 float bloom=.075*exp(-d/max(px*1.54,.65));
 float depth=clamp(1.+deep*.44,.74,1.09);
 color=vec4(mix(base,wire*depth,min(1.,line+bloom)),1.);
 if(ghost==1)color=vec4(.21,.67,.90,line*.235);
 if(ghost==2)color=vec4(wire*depth,line*.93);
 color*=confidence;
}`]]){
  let s=gl.createShader(type);gl.shaderSource(s,src);gl.compileShader(s);if(!gl.getShaderParameter(s,gl.COMPILE_STATUS))throw new Error(gl.getShaderInfoLog(s));gl.attachShader(program,s);
 }
 gl.linkProgram(program);
 if(!gl.getProgramParameter(program,gl.LINK_STATUS))throw new Error(gl.getProgramInfoLog(program));
 gl.useProgram(program);
 function attr(i,data,size,byte=false){
  gl.bindBuffer(gl.ARRAY_BUFFER,gl.createBuffer());gl.bufferData(gl.ARRAY_BUFFER,data,gl.STATIC_DRAW);
  gl.enableVertexAttribArray(i);gl.vertexAttribPointer(i,size,byte?gl.UNSIGNED_BYTE:gl.FLOAT,false,0,0);
 }
 attr(0,positions,3);attr(1,normals,3);attr(2,uv,2);attr(3,weights,4);attr(4,bones,4,true);
 gl.bindBuffer(gl.ELEMENT_ARRAY_BUFFER,gl.createBuffer());gl.bufferData(gl.ELEMENT_ARRAY_BUFFER,idx,gl.STATIC_DRAW);
 const u=name=>gl.getUniformLocation(program,name),uc=u('cam'),us=u('screen'),ub=u('skin[0]'),uviz=u('visibility[0]'),up=u('px'),ug=u('ghost');
 gl.clearColor(0,0,0,0);gl.enable(gl.CULL_FACE);gl.cullFace(gl.BACK);gl.depthFunc(gl.LEQUAL);
 return (c,s,cp,sp,scale,px)=>{
  gl.viewport(0,0,stage.width,stage.height);
  gl.clear(gl.COLOR_BUFFER_BIT|gl.DEPTH_BUFFER_BIT);
  gl.uniform4f(uc,c,s,cp,sp);gl.uniform1f(up,px);
  gl.uniform4f(us,2*scale/stage.width,2*scale/stage.height,2*panX,-2*panY);
  gl.uniformMatrix4fv(ub,false,skin);gl.uniform1fv(uviz,alpha);
  const pass=i=>{gl.uniform1i(ug,i);gl.drawElements(gl.TRIANGLES,idx.length,gl.UNSIGNED_SHORT,0)};
  gl.enable(gl.CULL_FACE);gl.enable(gl.DEPTH_TEST);gl.disable(gl.BLEND);
  if(!xray)pass(0);
  else{
   gl.colorMask(false,false,false,false);pass(0);gl.colorMask(true,true,true,true);
   gl.enable(gl.BLEND);gl.blendFuncSeparate(gl.SRC_ALPHA,gl.ONE_MINUS_SRC_ALPHA,gl.ONE,gl.ONE_MINUS_SRC_ALPHA);
   gl.disable(gl.CULL_FACE);gl.depthMask(false);gl.depthFunc(gl.GREATER);pass(1);
   gl.enable(gl.CULL_FACE);gl.depthFunc(gl.LEQUAL);pass(2);gl.depthMask(true);
  }
 };
}
function software(canvas){
 const ctx=canvas.getContext('2d'),v=new Float32Array(positions.length),opacity=new Float32Array(positions.length/3);
 let image,z;
 return (c,s,cp,sp,scale,px)=>{
  const W=canvas.width,H=canvas.height;
  if(!image||image.width!==W||image.height!==H){image=ctx.createImageData(W,H);z=new Float32Array(W*H)}
  const rgba=image.data;rgba.fill(0);z.fill(-2);
  for(let i=0,a=0;i<positions.length;i+=3,a+=4){
   let X=0,Y=-.885,Z=-.017,confidence=0,x=positions[i],y=positions[i+1],zz=positions[i+2];
   for(let k=a;k<a+4;k++){
    let b=bones[k]*16,t=weights[k];if(t<.000001)break;
    confidence+=alpha[bones[k]]*t;
    X+=(x*skin[b]+y*skin[b+4]+zz*skin[b+8]+skin[b+12])*t;
    Y+=(x*skin[b+1]+y*skin[b+5]+zz*skin[b+9]+skin[b+13])*t;
    Z+=(x*skin[b+2]+y*skin[b+6]+zz*skin[b+10]+skin[b+14])*t;
   }
   opacity[i/3]=confidence;
   const q=c*Z-s*X;v[i]=(X*c+Z*s)*scale+W*(.5+panX);
   v[i+1]=H*(.5+panY)-(Y*cp-q*sp)*scale;v[i+2]=Y*sp+q*cp;
  }
  for(let n=0;n<idx.length;n+=3){
   const ia=idx[n]*3,ib=idx[n+1]*3,ic=idx[n+2]*3;
   const ax=v[ia],ay=v[ia+1],az=v[ia+2],ux=v[ib]-ax,uy=v[ib+1]-ay,uz=v[ib+2]-az;
   const vx=v[ic]-ax,vy=v[ic+1]-ay,vz=v[ic+2]-az,det=ux*vy-uy*vx;
   if(det>=-.000001)continue;
   const x0=Math.max(0,Math.floor(ax+Math.min(ux,vx,0))),x1=Math.min(W-1,Math.ceil(ax+Math.max(ux,vx,0)));
   const y0=Math.max(0,Math.floor(ay+Math.min(uy,vy,0))),y1=Math.min(H-1,Math.ceil(ay+Math.max(uy,vy,0)));
   const ex=n%6?vx:ux,ey=n%6?vy:uy;
   const dd=-det/Math.sqrt(ex*ex+ey*ey);
   let nx=(vy*uz-vz*uy)*scale,ny=(vx*uz-vz*ux)*scale,nz=-det;
   const sun=Math.max(0,(-nx*.48+ny*.66+nz*.57)/Math.sqrt(nx*nx+ny*ny+nz*nz));
   for(let y=y0;y<=y1;y++)for(let x=x0;x<=x1;x++){
    let b=((x-ax)*vy-(y-ay)*vx)/det,f=((y-ay)*ux-(x-ax)*uy)/det;
    if(b<0||f<0||b+f>1.0000001)continue;
    let at=y*W+x,d=az+b*uz+f*vz,edge=Math.min(1,Math.max(0,.50*px+.5-(n%6?b:f)*dd)),j=4*at;
    const alphaHere=opacity[ia/3]*(1-b-f)+opacity[ib/3]*b+opacity[ic/3]*f;
    if(d<z[at]||alphaHere<.08)continue;
    z[at]=d;
    rgba[j]=13+21*sun+edge*(75+52*sun);
    rgba[j+1]=28+44*sun+edge*(147+25*sun);
    rgba[j+2]=47+62*sun+edge*(172-26*sun);
    rgba[j+3]=Math.round(alphaHere*(xray?245*edge:255));
   }
  }
  ctx.putImageData(image,0,0);
  if(xray){
   ctx.beginPath();
   for(let i=0;i<idx.length;i+=6){
    const a=idx[i+1]*3,b=idx[i]*3,d=idx[i+5]*3;
    ctx.moveTo(v[a],v[a+1]);ctx.lineTo(v[b],v[b+1]);ctx.lineTo(v[d],v[d+1]);
   }
   ctx.strokeStyle='#66caee41';ctx.lineWidth=px*.9;ctx.stroke();
  }
 };
}
 let draw,canvas=stage;
 try{
  const gl=stage.getContext('webgl2',{antialias:true,alpha:true,powerPreference:'low-power'});
  if(gl)draw=shaders(gl);
 }catch{
  canvas=stage.cloneNode();stage.replaceWith(canvas);
 }
 const cpu=!draw;
 if(cpu)draw=software(canvas);
 return {canvas,cpu,paint(pose,view,scale,width){
  solve(pose);
  alpha=view.visibility31?.length===count?view.visibility31:solid;
  xray=view.xray;panX=view.panX;panY=view.panY;
  draw(Math.cos(view.yaw),Math.sin(view.yaw),Math.cos(view.elev),Math.sin(view.elev),scale,width);
 },free(){if(!cpu)canvas.getContext('webgl2')?.getExtension('WEBGL_lose_context')?.loseContext()}};
}
return {sample,rest,clips,points,drag,turn,track,fingers,fit,handles,renderer,exportAnimation,groundMesh,joints:Object.freeze(names.slice())};
}
