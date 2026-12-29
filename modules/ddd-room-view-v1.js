// Shared viewer for estimated geometry and the separately labelled sample scene.
const {roomTracking}=await import('./ddd-room-motion-v1.js'+new URL(import.meta.url).search);
export function roomView(root,file,paths,signal,close,openPhoto,motion,trial=null){
 root.innerHTML=`<style>
*{box-sizing:border-box}:host,.screen{display:block;height:100%;margin:0;background:#080f19;color:#e7f1fc;font:14px/1.35 -apple-system,BlinkMacSystemFont,"Segoe UI",Arial,sans-serif}.screen{display:flex;flex-direction:column;overflow:hidden;user-select:none;-webkit-user-select:none;--line:rgba(157,191,232,.19);--ink:#97abc3;--accent:#63f2d0}
header,button,.bar,.file,.toolbar,.group,.legend,.dpad,summary{display:flex;align-items:center}header{min-height:62px;padding:0 clamp(15px,2.2vw,34px);background:#0b1320;border-bottom:1px solid var(--line);gap:15px}h1{font-size:16px;letter-spacing:-.24px;margin:0;font-weight:550}header b{font-size:18px;letter-spacing:-.5px;font-weight:750}.file{margin-left:auto}.divider{width:1px;height:21px;background:var(--line)}.logo{display:flex;align-items:center;gap:9px}.logo svg{width:30px;height:32px;color:var(--accent);stroke-width:1.32}
main{flex:1;min-height:0;position:relative;isolation:isolate;background:radial-gradient(ellipse closest-side at 51% 56%,#15273f 0,#0d1929 68%,#080f19 125%);overflow:hidden}
main:before{content:"";pointer-events:none;position:absolute;inset:0;background-image:radial-gradient(circle,#9db5ec20 .65px,transparent .9px);background-size:24px 24px;mask-image:linear-gradient(#0008,#000)}
canvas{position:absolute;inset:0;width:100%;height:100%;touch-action:none;cursor:grab;outline:none}canvas:active{cursor:grabbing}canvas.place{cursor:crosshair}
button,summary{border:0;background:none;color:#c7d5e8;gap:8px;cursor:pointer;justify-content:center;height:37px;min-width:37px;border-radius:8px;padding:0 12px;font:550 13px/1 -apple-system,BlinkMacSystemFont,"Segoe UI",Arial,sans-serif;white-space:nowrap;touch-action:manipulation}
svg{width:18px;height:18px;fill:none;stroke:currentColor;stroke-linecap:round;stroke-linejoin:round;stroke-width:1.7;flex-shrink:0}button:hover,summary:hover{background:#ffffff0e;color:white}button:focus-visible,summary:focus-visible,canvas:focus-visible{outline:2px solid var(--accent);outline-offset:-2px}
button[aria-pressed=true],button[aria-pressed=true]:hover{background:#263b51;color:white}
#save{border:1px solid #43566b;color:#dbeafb;padding:0 14px}#save svg{width:16px}
.top{position:absolute;left:2.25%;right:2.25%;top:21px;display:flex;align-items:center;justify-content:space-between;pointer-events:none}.top>*{pointer-events:auto}
.meta{display:flex;align-items:flex-start;flex-direction:column;gap:5px}.meta b{font-size:15px;font-weight:560;letter-spacing:.1px}.dims{font:12px/1.2 ui-monospace,Consolas,monospace;color:var(--ink)}
.bar,.toolbar,details .popup,summary,.dpad{padding:4px;border:1px solid var(--line);background:#0e1929ed;box-shadow:0 7px 23px #02091538;border-radius:12px}.bar{position:absolute;left:50%;transform:translateX(-50%);gap:2px}.bar button{height:33px;padding:0 16px;font-size:12px;color:#a8bbd3}
summary{height:39px;list-style:none;padding:0 13px;border-radius:10px;font-size:13px}summary::-webkit-details-marker{display:none}details{position:relative}details .popup{position:absolute;top:calc(100% + 8px);right:0;width:175px;background:#101e30;padding:8px;z-index:8}
label{display:flex;align-items:center;gap:9px;cursor:pointer;padding:9px 7px;font-size:13px;color:#d4e0ef;border-radius:7px}label:hover{background:#ffffff0e}input{margin:0;accent-color:var(--accent);width:15px;height:15px}hr{border:none;border-top:1px solid var(--line);margin:5px 0}
.dpad{position:absolute;right:2.25%;bottom:24px;flex-direction:column}.dpad button{width:35px;padding:0}.dpad hr{width:24px;margin:3px 0}
.bottom{position:absolute;bottom:24px;left:50%;transform:translateX(-50%);display:flex;align-items:center;flex-direction:column;gap:10px}
.toolbar{gap:1px;padding:5px;border-radius:14px}.toolbar .divider{margin:0 5px}.toolbar button{height:40px;padding:0 10px}.toolbar button.sq{padding:0;min-width:39px}.toolbar #move{color:#79f9d3;background:#123732;padding:0 15px}.toolbar #move:hover{background:#145047}.toolbar #move[aria-pressed=true]{background:var(--accent);color:#062722}
#guide{font:12px/1.2 -apple-system,BlinkMacSystemFont,"Segoe UI",Arial,sans-serif;letter-spacing:.1px;color:#99acc2;white-space:nowrap;text-shadow:0 1px 3px #00101b;text-align:center}.bottom.moving #guide{color:#94ffe2}
.legend{position:absolute;bottom:30px;left:2.25%;line-height:1.54;gap:10px;pointer-events:none}.legend i{width:8px;height:8px;border-radius:50%;background:var(--accent);box-shadow:0 0 12px #42edb981}.legend b{font-weight:550;font-size:13px}#coords{color:var(--ink);font:11px/1.6 ui-monospace,Consolas,monospace;white-space:nowrap;display:block}
#note{position:absolute;top:83px;left:50%;transform:translateX(-50%);background:#193349f7;border:1px solid #31506b;box-shadow:0 4px 24px #040b13a8;border-radius:10px;padding:11px 18px;font-size:13px;text-align:center;max-width:92%;width:max-content;pointer-events:none}
@media(max-width:850px){.legend{display:none}.top{left:16px;right:16px}.dpad{right:16px}.meta b{font-size:14px}.dims{font-size:11px}.bar button{padding:0 13px}}
@media(max-width:680px){header{min-height:54px;gap:11px}header b{font-size:16px}.logo{gap:5px}.logo svg{width:25px}h1{font-size:14px}#save{padding:0 11px;height:34px;font-size:12px}#save svg{width:15px}.top{top:15px}.bar{position:static;transform:none}.bar button{height:31px}.meta{position:absolute;top:52px;gap:4px}.meta b{font-size:13px}.dpad{bottom:110px}.dpad button{height:34px;min-width:32px;width:32px}.bottom{bottom:max(17px,env(safe-area-inset-bottom))}.toolbar button{padding:0 7px}.toolbar #move{padding:0 11px}.toolbar .divider{margin:0 3px}#note{top:115px}.toolbar{gap:0}#guide{font-size:11px}summary{font-size:12px}.toolbar button.sq{min-width:35px}}
@media(max-height:560px){header{min-height:43px}#save{height:31px}.top{top:8px}.bottom{bottom:8px}.toolbar{padding:3px}.toolbar button{height:31px}.dpad{bottom:10px}.legend,#guide{display:none}.meta{display:none}.bar{position:static;transform:none}.top{justify-content:space-between}#note{top:56px}}

[hidden]{display:none!important}.screen{width:100%;--accent:#63f2d0}#backBtn{margin-left:8px;border:1px solid var(--line)}.legend{bottom:25px}.file{gap:3px}
@media(max-width:740px){header{gap:9px;padding-inline:10px}.logo b,.divider.topline{display:none}#backBtn{padding:0 9px;margin-left:2px}header h1{font-size:13px}#save{padding:0 7px}.file button{gap:4px}}
@media(max-width:510px){header h1{display:none}.logo b{display:inline}.logo svg{width:23px}.file button{font-size:12px}header{gap:2px}}
@media(max-width:350px){.logo b{display:none}.file button{padding:0 5px}.toolbar #move{padding:0 8px}}
#track{background:#56e8c5;color:#042b28;padding:0 13px;font-weight:650}
#track:hover{background:#80f6d8}#track[aria-pressed=true]{background:#4a2533;color:#ffb5bd}
#track .stopIcon,#track[aria-pressed=true] .runIcon{display:none}#track[aria-pressed=true] .stopIcon{display:block;fill:currentColor;stroke:none}
#calibrate{padding-inline:13px}
.bottom.live .toolbar>*:not(#track,#calibrate){display:none}
.bottom.live #guide{color:#adffeb;max-width:min(480px,72vw);white-space:normal;line-height:1.3}
.bottom.live .toolbar{gap:5px}
#move[aria-pressed=false]{background:transparent;color:#e3f0f8}
.toolbar button:disabled{opacity:.5}
@media(max-width:970px){.legend{display:none}}
@media(max-width:680px){
 .toolbar{gap:0}.toolbar #track,.toolbar #move{padding:0 9px;gap:5px;font-size:12px}
 .toolbar #move span{display:none}.toolbar #reset{font-size:0;gap:0}.toolbar .divider{margin:0 2px}
 .toolbar button.sq,.toolbar #move,.toolbar #reset{width:35px;min-width:35px}
 .bottom.live #guide{max-width:90vw}.toolbar button#track{height:39px}
}
@media(max-height:560px){.bottom.live #guide{display:block;max-width:65vw;font-size:11px}}
</style><div class="screen">
<header><div class="logo"><svg viewBox="0 0 32 34"><path d="M16 2 30 10v15l-14 7-14-7V10zM2 10l14 8 14-8M16 18v14M9 14l14-8M9 14v14M23 14v14M2 18l14 7 14-7M9 6l14 8"/></svg><b>VP3</b></div><span class="divider topline"></span><h1>Room wireframe</h1>
<div class="file"><button id="openFile" hidden>Test photo</button><button id="save" title="Save this mesh and the current pose as a single GLB snapshot"><svg viewBox="0 0 24 24"><path d="M12 3v12m-5-5 5 5 5-5M4 15v5h16v-5"/></svg>Save GLB</button><button id="backBtn">Close</button></div></header>
<main><canvas tabindex="0" aria-label="Sample office with a VP3 wireframe avatar. Drag to orbit, scroll to zoom. Use the arrow keys to move the avatar."></canvas>
<div class="top"><div class="meta"><b>Sample studio</b><span class="dims">6.0 × 4.5 × 2.8 m</span></div>
<div class="bar" aria-label="View"><button data-cam="3D" aria-pressed="true">3D</button><button data-cam="Top" aria-pressed="false">Top</button><button data-cam="Front" aria-pressed="false">Front</button></div>
<details id="layers"><summary><svg viewBox="0 0 24 24"><path d="m2 7 10-5 10 5-10 5zM2 12l10 5 10-5M2 17l10 5 10-5"/></svg>Layers</summary><div class="popup">
<label><input type="checkbox" checked id="walls">Walls</label>
<label><input type="checkbox" checked id="items">Furniture</label>
<label><input type="checkbox" checked id="person">Avatar</label>
<hr><label><input type="checkbox" id="xray">See through</label>
</div></details></div>
<div class="legend"><i></i><div><b>VP3 avatar</b><span id="coords"></span></div></div>
<div class="dpad">
<button id="zin" aria-label="Zoom in" title="Zoom in"><svg viewBox="0 0 24 24"><path d="M5 12h14M12 5v14"/></svg></button>
<button id="zout" aria-label="Zoom out" title="Zoom out"><svg viewBox="0 0 24 24"><path d="M5 12h14"/></svg></button>
<hr><button id="home" aria-label="Fit view" title="Fit view"><svg viewBox="0 0 24 24"><path d="M4 9V4h5m6 0h5v5m0 6v5h-5m-6 0H4v-5"/><circle cx="12" cy="12" r="3"/></svg></button>
</div>
<div class="bottom"><div class="toolbar">
<button id="track" hidden aria-pressed="false" title="Use MediaPipe on this device to follow one person"><svg viewBox="0 0 24 24" class="runIcon"><circle cx="12" cy="4.5" r="2.5"/><path d="m3 8 9 2 9-2M12 10v5l-5 6m5-6 5 6"/></svg><svg viewBox="0 0 24 24" class="stopIcon"><rect x="5" y="5" width="14" height="14" rx="2"/></svg><span>Track motion</span></button>
<button id="calibrate" hidden title="Keep the avatar here and set your current stance as the reference"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="7"/><path d="M2 12h5m10 0h5M12 2v5m0 10v5"/><circle cx="12" cy="12" r="1"/></svg>Recenter</button>
<button id="move" aria-label="Move avatar" aria-pressed="false" title="Select a new spot on the floor"><svg viewBox="0 0 24 24"><path d="M12 3v18m-3-15 3-3 3 3M9 18l3 3 3-3M3 12h18M6 9l-3 3 3 3m12-6 3 3-3 3"/></svg><span>Move avatar</span></button>
<span class="divider"></span>
<button class="sq" id="left" aria-label="Turn avatar left" title="Turn left 15°"><svg viewBox="0 0 24 24"><path d="M3 4v6h6M3 10a9 9 0 1 1 .8 6"/></svg></button>
<button class="sq" id="right" aria-label="Turn avatar right" title="Turn right 15°"><svg viewBox="0 0 24 24"><path d="M21 4v6h-6m6 0a9 9 0 1 0-.8 6"/></svg></button>
<span class="divider"></span>
<button id="reset" title="Restore the initial placement and camera"><svg viewBox="0 0 24 24"><path d="M3 12a9 9 0 1 0 3-6.71L3 8m0-5v5h5M12 7v5l3 2"/></svg>Reset</button>
</div><div id="guide">Drag to orbit · Scroll to zoom</div></div>
<div id="note" role="status" hidden></div>
</main>
</div>`;
"use strict";
const $=s=>root.querySelector(s),ctx=$('main');
let cv=$('canvas');
const dv=new DataView(file.buffer),lengthJSON=dv.getUint32(12,true),model=JSON.parse(new TextDecoder().decode(file.slice(20,20+lengthJSON))),bin=28+lengthJSON,scene=model.scenes[0];
function array(i){let a=model.accessors[i],v=model.bufferViews[a.bufferView],t=({5123:Uint16Array,5126:Float32Array,5125:Uint32Array})[a.componentType];return new t(file.buffer,bin+(v.byteOffset||0)+(a.byteOffset||0),a.count*({SCALAR:1,VEC3:3,VEC2:2})[a.type])}
const {sin,cos,PI,abs,min,max,hypot}=Math,rad=PI/180,clamp=(a,l,h)=>Math.min(h,Math.max(l,a)),dot=(p,q)=>p[0]*q[0]+p[1]*q[1]+p[2]*q[2],plus=(p,q)=>p.map((n,i)=>n+q[i]),mul=(p,n)=>p.map(x=>x*n);
let camMode=false;const sourceCam=scene.extras.camera;
const capture=!!scene.extras.capture,hasAvatar=!capture||scene.extras.placed;
let editor=null;
if(trial){
 if(capture||motion||openPhoto)throw Error('Expected a standalone sample.');
 // The trial cannot start tracking, import a picture or export a draft.
 $('#save').remove();
 $('.screen').classList.add('trial');
 $('h1').textContent='Studio 01';
 $('.meta b').textContent='Original sample';
}
$('#backBtn').onclick=close;
if(!close)$('#backBtn').hidden=true;
if(openPhoto){$('#openFile').hidden=false;$('#openFile').onclick=openPhoto}
if(capture){
 $('.meta b').textContent=(openPhoto?'Photo':'Agent Eyes')+' · Estimate';
 const cameraButton=$('[data-cam="Front"]');cameraButton.textContent='Camera';cameraButton.dataset.cam='Camera';
 $('.dims').textContent=scene.extras.meshPoints.toLocaleString()+' visible points';
 cv.setAttribute('aria-label','Room surfaces estimated from one snapshot. Drag to orbit, scroll to zoom.');
 $('#walls').parentElement.lastChild.textContent='Floor';
 if(!model.nodes.some(n=>n.extras?.kind==='floor'))$('#walls').parentElement.hidden=true;
 $('#items').parentElement.lastChild.textContent='Surfaces';
 if(!hasAvatar){
  $('#person').checked=false;$('#person').parentElement.hidden=true;
  for(const el of root.querySelectorAll('#move,#left,#right,.toolbar .divider'))el.hidden=true;
 }
}
const M=model.nodes,blocks=M.filter(n=>n.extras?.block).map(n=>n.extras.block),av=model.meshes[0].primitives[0],modelY=hasAvatar?-model.accessors[av.attributes.POSITION].min[1]:0;
const occupants=M.filter(n=>n.extras?.block).map(n=>n.extras);
const identities=new Map(Object.values(trial?.objects||{}).map(({nodeIndex,id})=>[M[nodeIndex].extras,id]));
const shadows=new Float32Array(6*4);
function updateShadows(){
 shadows.fill(0);
 if(capture)return;
 for(const [index,meta] of occupants.entries()){
  if(!visible(meta))continue;
  const [x,z,w,d]=meta.block;
  shadows.set([x,z,w,d],index*4);
 }
}
let [px,pz,rot]=scene.extras.pose,yaw=.515,pitch=.48,zoom=1,pan=[0,0],mode='3D',W,H,R,U,D,scale,CX,CY,moving=false,queued=false,ntimer,ratio;
function note(msg){let el=$('#note');el.textContent=msg;el.hidden=false;clearTimeout(ntimer);ntimer=setTimeout(()=>el.hidden=true,2450)}
function camera(){
 W=cv.clientWidth;H=cv.clientHeight;
 // Budget fewer pixels while streaming, especially on high-DPI displays.
 const live=tracker?.active();
 ratio=Math.min(live?1.55:gl?2.5:2,Math.max(live?1:1.45,devicePixelRatio||1),Math.sqrt((live?1450000:6200000)/Math.max(1,W*H)));
 let bw=Math.round(W*ratio),bh=Math.round(H*ratio);
 if(bw!==cv.width||bh!==cv.height){cv.width=bw;cv.height=bh}
 R=[cos(yaw),0,-sin(yaw)];U=[-sin(yaw)*sin(pitch),cos(pitch),-cos(yaw)*sin(pitch)];D=[sin(yaw)*cos(pitch),sin(pitch),cos(yaw)*cos(pitch)];
 let minx=Infinity,miny=Infinity,maxx=-Infinity,maxy=-Infinity;
 const [low,high]=scene.extras.bounds||[[-3,-.17,-2.25],[3,2.8,2.25]];
 for(let x of [low[0],high[0]])for(let y of [low[1],high[1]])for(let z of [low[2],high[2]]){
  let v=[x,y,z];if(!capture&&y>0&&x*D[0]>.0001&&z*D[2]>.0001)continue;
  minx=min(minx,dot(v,R));maxx=max(maxx,dot(v,R));miny=min(miny,dot(v,U));maxy=max(maxy,dot(v,U))
 }
 let tight=(trial?H:innerHeight)<=560,small=W<=680;
 let head=tight?57:small?108:84,foot=tight?60:small?117:119;
 if(camMode){
  R=sourceCam.right;U=sourceCam.up;D=sourceCam.back;
  CX=W/2+pan[0];CY=(H+head-foot)/2+pan[1];
  scale=min((W-(small?37:150))/sourceCam.span[0],max(80,H-head-foot)/sourceCam.span[1])*zoom;return
 }
 scale=min((W-(small?34:151))/(maxx-minx),max(80,H-head-foot)/(maxy-miny))*zoom;
 CX=W/2+pan[0]-scale*(maxx+minx)/2;CY=(H+head-foot)/2+pan[1]+scale*(maxy+miny)/2
}
const me=()=>[px,modelY,pz],posepoint=([x,y,z])=>[px+x*cos(rot*rad)+z*sin(rot*rad),y+modelY,pz+z*cos(rot*rad)-x*sin(rot*rad)];
function proj(p){
 if(camMode){
  const q=[p[0],p[1]-sourceCam.height,p[2]],d=-dot(D,q);
  if(d<.05)return [NaN,NaN,-Infinity];
  return [CX+scale*dot(R,q)/d,CY-scale*dot(U,q)/d,1/d]
 }
 return [CX+scale*dot(R,p),CY-scale*dot(U,p),dot(D,p)]}
function floorPoint(x,y){
 if(camMode){
  let ray=plus(plus(mul(R,(x-CX)/scale),mul(U,(CY-y)/scale)),mul(D,-1));
  if(ray[1]>=-.0001)return null;
  return plus([0,sourceCam.height,0],mul(ray,-sourceCam.height/ray[1]))
 }
 if(D[1]<.045)return null;let p=plus(mul(R,(x-CX)/scale),mul(U,(CY-y)/scale));return plus(p,mul(D,-p[1]/D[1]))}
function visible(meta){
 const {side,kind}=meta;
 if(meta.overlay){
  if(!editor||!meta.count)return false;
  if(meta.selection){
   const target=trial.objects[editor.selected];
   return !!target&&visible(M[target.nodeIndex].extras);
  }
  return true;
 }
 if(editor?.hidden.has(identities.get(meta)))return false;
 if(kind==='spots')return moving;
 if(kind==='floor')return !capture||$('#walls').checked;
 if(kind==='ceiling')return false;
 if(kind==='avatar')return hasAvatar&&$('#person').checked;
 if(side)return $('#walls').checked&&({N:D[2]>.0001,W:D[0]>.0001,E:D[0]<-.0001,S:D[2]<-.0001})[side];
 return $('#items').checked
}
function draw(){if(!queued){queued=true;requestAnimationFrame(()=>{
 queued=false;
 if(signal.aborted||!cv.clientWidth||!cv.clientHeight)return;
 camera();updateShadows();render();
 $('#coords').textContent='X '+(abs(px)<.005?0:px).toFixed(2)+' m   Z '+(abs(pz)<.005?0:pz).toFixed(2)+' m';
 $('.legend').style.visibility=hasAvatar&&$('#person').checked?'visible':'hidden';
})}}
function getPieces(){
 const p=[];
 for (let n of M.slice(hasAvatar?53:0)){
  for(let prim of model.meshes[n.mesh].primitives){
   let human=hasAvatar&&n===M[53],m=model.materials[prim.material],v=array(prim.attributes.POSITION),color=m.pbrMetallicRoughness.baseColorFactor.slice(0,3).map(f=>Math.pow(f,1/2.2));
   p.push({v,idx:array(prim.indices),human,uv:human?array(prim.attributes.TEXCOORD_0):null,off:n.translation||[0,0,0],meta:human?{kind:'avatar'}:n.extras,color,edge:prim.mode===1})
   if(n.extras?.side==='S'||n.extras?.side==='E'){
    const ix=array(prim.indices),edges=[];
    for(let k=0;k<ix.length;k+=6)edges.push(ix[k],ix[k+1],ix[k+1],ix[k+2],ix[k+2],ix[k+5],ix[k+5],ix[k]);
    p.push({v,idx:new Uint16Array(edges),off:n.translation,meta:n.extras,color:[.18,.32,.44],edge:true})
   }
  }
 }
 if(capture&&paths.length){
  const markers=[],seen=new Set();
  for(const [x,z] of paths){
   const key=Math.round(x/.125)*10000+Math.round(z/.125);if(seen.has(key))continue;
   seen.add(key);
   markers.push(x-.033,.017,z,x+.033,.017,z,x,.017,z-.033,x,.017,z+.033)
  }
  p.push({v:new Float32Array(markers),idx:Uint16Array.from({length:markers.length/3},(_,i)=>i),off:[0,0,0],edge:true,color:[.22,.99,.71],meta:{kind:'spots'}})
 }
 const ring=[];
 for(let i=0;i<96;i++){
  let a=i*PI/48,b=(i+1)*PI/48;
  ring.push(.415*cos(a),.013,.415*sin(a),.415*cos(b),.013,.415*sin(b));
  if(i%4===0)ring.push(.443*cos(a),.013,.443*sin(a),.462*cos(a),.013,.462*sin(a))
 }
 ring.push(-.075,.014,.45,0,.014,.555,0,.014,.555,.075,.014,.45,.075,.014,.45,-.075,.014,.45);
 p.push({v:new Float32Array(ring),idx:new Uint16Array(Array.from({length:ring.length/3},(_,i)=>i)),human:true,color:[.32,.99,.8],meta:{kind:'avatar'},edge:true});return p
}
const pieces=getPieces();
// Reuse the same world-space geometry for the hardware and software views.
// A room edit changes transforms only. Mesh buffers, rig and material indices
// still belong to the verified sample, independent of their display order.
function overlay(color,vertices,selection=false){
 const layer={v:new Float32Array(vertices*3),idx:Uint16Array.from({length:vertices},(_,i)=>i),
  edge:true,meta:{overlay:true,selection,count:0},color,off:[0,0,0]};
 pieces.push(layer);
 return data=>{
  if(data.length>layer.v.length)throw RangeError('Too many guide points');
  layer.v.set(data);layer.meta.count=data.length/3;layer.modified=true;
 };
}
const placement=trial&&overlay([.33,.67,.89],48);
const aisle=trial&&overlay([.99,.77,.31],256);
const highlight=trial&&overlay([.33,1,.78],24,true);
const yaws=[[1,0],[0,1],[-1,0],[0,-1]];
function orientation(p){
 if(p.human)return [cos(rot*rad),sin(rot*rad)];
 return editor?.angles.get(p.meta)||yaws[0];
}
const countOf=p=>p.meta.overlay?p.meta.count:p.idx.length;
const avatar=pieces.find(p=>p.human&&!p.edge);
const bindPositions=avatar?.v;
const deformed=avatar&&new Float32Array(avatar.v.length);
let livePose=null,manual=false,tracker=null;
function buildGPU(gl){
 let pr=gl.createProgram();
 function shader(type,src){let sh=gl.createShader(type);gl.shaderSource(sh,src);gl.compileShader(sh);if(!gl.getShaderParameter(sh,gl.COMPILE_STATUS))throw Error(gl.getShaderInfoLog(sh));gl.attachShader(pr,sh)}
 shader(gl.VERTEX_SHADER,`#version 300 es
 precision highp float;
 layout(location=0) in vec3 v;
 layout(location=1) in vec2 coord;
 uniform vec3 right,up,dir,offset;
 uniform vec4 cam;uniform float eyeHeight;
 uniform vec2 angle;
 out vec3 p;
 out vec2 uv;
 void main(){
 p=vec3(v.x*angle.x+v.z*angle.y,v.y,v.z*angle.x-v.x*angle.y)+offset;
 if(eyeHeight>=0.){
   vec3 q=p-vec3(0.,eyeHeight,0.);
   float d=-dot(q,dir);
   gl_Position=vec4(dot(q,right)*cam.x+cam.z*d,dot(q,up)*cam.y+cam.w*d,d*.999-.1,d);
 }else gl_Position=vec4(dot(p,right)*cam.x+cam.z,dot(p,up)*cam.y+cam.w,-dot(p,dir)*.029,1.);
 uv=coord;
 }`);
 shader(gl.FRAGMENT_SHADER,`#version 300 es
 precision highp float;
 in vec3 p;in vec2 uv;
 uniform vec3 dir,paint;
 uniform float ratio,fade;
 uniform vec4 shadow[6];
 uniform int style;
 uniform vec2 marker;
 out vec4 color;
 float shade(vec2 origin,vec2 radius){vec2 q=(p.xz-origin)/radius;return exp(-dot(q,q)*1.7);}
 void main(){
 vec3 normal=normalize(cross(dFdx(p),dFdy(p)));
 float diffuse=max(0.,dot(normal,vec3(-.50,.82,.32)));
 float depth=clamp(1.+.028*dot(p,dir),.86,1.13);
 vec3 base=paint*(.82+.44*diffuse)*depth;
 if(style==1){color=vec4(paint*1.13*depth,fade);return;}
 if(style==2){
  vec2 stepUV=uv*inversesqrt(max(dFdx(uv)*dFdx(uv)+dFdy(uv)*dFdy(uv),vec2(1.e-9)));
  float d=min(stepUV.x,stepUV.y);
  float line=1.-smoothstep(.08*ratio-.35,.46*ratio+.35,d);
  float rim=pow(1.-abs(dot(normal,dir)),2.0);
  vec3 dark=vec3(.027,.34,.33)*(.51+.83*diffuse)+rim*vec3(.03,.19,.18);
  vec3 light=mix(vec3(.09,.95,.79),vec3(.71,1.,.92),.31+.64*diffuse);
  color=vec4(mix(dark,light,line),fade);return;
 }
 if(style==5){float side=clamp(normal.y,-1.,1.);base=paint*(.38+1.16*diffuse)+vec3(.017,.031,.04)*side;}
 if(style==3){
  float contact=.46*exp(-min(3.-abs(p.x),2.25-abs(p.z))*4.7);
  float ground=contact;
  for(int i=0;i<6;i++){
   vec4 block=shadow[i];
   if(block.z>0.)ground+=.68*shade(block.xy,block.zw*.75+.06);
  }
  base*=clamp(1.-ground,.31,1.);
  base+=vec3(0.,.135,.104)*shade(marker,vec2(.71,.69));
  base*=1.-.62*shade(marker,vec2(.36,.21));
 }
 if(style==4){base*=.55+.54*smoothstep(0.,2.8,p.y);}
 color=vec4(base,1.);
 }`);
 gl.linkProgram(pr);if(!gl.getProgramParameter(pr,gl.LINK_STATUS))throw Error(gl.getProgramInfoLog(pr));
 gl.useProgram(pr);const u=n=>gl.getUniformLocation(pr,n);
 const keys=Object.fromEntries(['right','up','dir','eyeHeight','offset','angle','cam','paint','ratio','style','marker','fade','shadow'].map(n=>[n,u(n)]));
 function upload(type,v){let b=gl.createBuffer();gl.bindBuffer(type,b);gl.bufferData(type,v,gl.STATIC_DRAW);return b}
 for(let p of pieces){
  p.vao=gl.createVertexArray();gl.bindVertexArray(p.vao);
  p.buffer=upload(gl.ARRAY_BUFFER,p.v);p.modified=false;gl.enableVertexAttribArray(0);gl.vertexAttribPointer(0,3,gl.FLOAT,false,0,0);
  if(p.uv){upload(gl.ARRAY_BUFFER,p.uv);gl.enableVertexAttribArray(1);gl.vertexAttribPointer(1,2,gl.FLOAT,false,0,0)}
  upload(gl.ELEMENT_ARRAY_BUFFER,p.idx)
 }
 gl.clearColor(0,0,0,0);gl.depthFunc(gl.LEQUAL);
 function drawOne(p){
  if(p.modified){
   gl.bindBuffer(gl.ARRAY_BUFFER,p.buffer);gl.bufferSubData(gl.ARRAY_BUFFER,0,p.v);p.modified=false;
  }
  gl.uniform2fv(keys.angle,orientation(p));gl.uniform3fv(keys.offset,p.human?me():p.off);
  gl.uniform3fv(keys.paint,p.color);let kind=p.meta.kind;gl.uniform1i(keys.style,p.edge?1:p.human?2:capture?5:(kind==='floor'||kind==='rug')?3:kind==='wall'?4:0);
  gl.bindVertexArray(p.vao);gl.drawElements(p.edge?gl.LINES:gl.TRIANGLES,countOf(p),p.idx instanceof Uint32Array?gl.UNSIGNED_INT:gl.UNSIGNED_SHORT,0)
 }
 return ()=>{
  gl.viewport(0,0,cv.width,cv.height);gl.clear(gl.COLOR_BUFFER_BIT|gl.DEPTH_BUFFER_BIT);
  gl.uniform1f(keys.eyeHeight,camMode?sourceCam.height:-1);gl.uniform3fv(keys.right,R);gl.uniform3fv(keys.up,U);gl.uniform3fv(keys.dir,D);
  gl.uniform4f(keys.cam,scale*2/W,scale*2/H,CX*2/W-1,1-CY*2/H);
  gl.uniform4fv(keys.shadow,shadows);gl.uniform1f(keys.ratio,ratio);gl.uniform2fv(keys.marker,$('#person').checked?[px,pz]:[30,30]);
  gl.enable(gl.DEPTH_TEST);gl.disable(gl.BLEND);gl.uniform1f(keys.fade,1);
  const pass=pieces.filter(p=>visible(p.meta));gl.enable(gl.POLYGON_OFFSET_FILL);gl.polygonOffset(1.,1.);
  for(let p of pass)if(!p.edge)drawOne(p);
  gl.disable(gl.POLYGON_OFFSET_FILL);
  if($('#xray').checked){
   gl.enable(gl.BLEND);gl.blendFunc(gl.SRC_ALPHA,gl.ONE_MINUS_SRC_ALPHA);gl.disable(gl.DEPTH_TEST);gl.uniform1f(keys.fade,.19);
   for(let p of pass)if(p.edge)drawOne(p);
   gl.uniform1f(keys.fade,.52);for(let p of pass)if(p.human&&!p.edge)drawOne(p);gl.disable(gl.BLEND);gl.enable(gl.DEPTH_TEST);gl.uniform1f(keys.fade,1)
  }
  for(let p of pass)if(p.edge&&!p.meta.overlay)drawOne(p);
  if(editor){
   gl.disable(gl.DEPTH_TEST);
   for(let p of pass)if(p.meta.overlay)drawOne(p);
   gl.enable(gl.DEPTH_TEST);
  }
 }
}
// Software depth buffer for devices without WebGL2. Both passes use the original 3D vertices.
function buildCPU(){
 const c=cv.getContext('2d');
 const rgb=a=>(255<<24)|(Math.round(min(1,a[2])*255)<<16)|(Math.round(min(1,a[1])*255)<<8)|Math.round(min(1,a[0])*255);
 function shade(i,j,h,fill){
  // Reconstruct the world point from orthographic pixel depth. Shadows
  // follow live placement footprints, not the centres of the GLB nodes.
  const x=(i/ratio-CX)/scale,z=(CY-j/ratio)/scale;
  const worldX=x*R[0]+z*U[0]+h*D[0],worldZ=x*R[2]+z*U[2]+h*D[2];
  let light=1-.46*Math.exp(-min(3-abs(worldX),2.25-abs(worldZ))*4.7);
  for(let k=0;k<shadows.length;k+=4){
   if(!shadows[k+2])continue;
   const u=(worldX-shadows[k])/(shadows[k+2]*.75+.06);
   if(abs(u)>2)continue;
   const v=(worldZ-shadows[k+1])/(shadows[k+3]*.75+.06);
   if(abs(v)<2)light-=.68*Math.exp(-1.7*(u*u+v*v));
  }
  const l=max(.31,light);
  return (255<<24)|(Math.round((fill>>16&255)*l)<<16)|(Math.round((fill>>8&255)*l)<<8)|Math.round((fill&255)*l);
 }
 let dep,frame,col,wide,high;
 return ()=>{
  if(wide!==cv.width||high!==cv.height){
   wide=cv.width;high=cv.height;dep=new Float32Array(wide*high);frame=c.createImageData(wide,high);col=new Uint32Array(frame.data.buffer)
  }
  col.fill(0);dep.fill(-Infinity);
  const ghost=$('#xray').checked,projected=new Map();
  for(let b of pieces)if(visible(b.meta)){
   let g=b.v,pp=new Float32Array(g.length),t=b.human?me():b.off;
   const [A,B]=orientation(b);
   for(let k=0;k<g.length;k+=3){
    const x=A*g[k]+B*g[k+2]+t[0],y=g[k+1]+t[1],z=A*g[k+2]-B*g[k]+t[2];
    if(camMode){
     const [u,v,h]=proj([x,y,z]);pp[k]=u*ratio;pp[k+1]=v*ratio;pp[k+2]=h;continue
    }
    pp[k]=(CX+scale*(R[0]*x+R[2]*z))*ratio;pp[k+1]=(CY-scale*(U[0]*x+U[1]*y+U[2]*z))*ratio;
    pp[k+2]=D[0]*x+D[1]*y+D[2]*z
   }
   projected.set(b,pp);if(b.edge)continue;
   let fill=rgb(b.human?[.03,.33,.31]:b.color),ix=b.idx;
   const ground=editor&&(b.meta.kind==='floor'||b.meta.kind==='rug');
   for(let k=0;k<ix.length;k+=3){
    const a=3*ix[k],d=3*ix[k+1],e=3*ix[k+2],x=pp[a],y=pp[a+1],z=pp[a+2],bx=pp[d]-x,by=pp[d+1]-y,dx=pp[e]-x,dy=pp[e+1]-y;
    const det=bx*dy-by*dx;if(abs(det)<.0001||!Number.isFinite(det))continue;
    const L=max(0,Math.ceil(x+min(0,bx,dx))),H=min(wide-1,Math.floor(x+max(0,bx,dx)));
    const T=max(0,Math.ceil(y+min(0,by,dy))),B=min(high-1,Math.floor(y+max(0,by,dy)));
    for(let j=T;j<=B;j++)for(let i=L;i<=H;i++){
     let f=((i-x)*dy-(j-y)*dx)/det,g=((j-y)*bx-(i-x)*by)/det;
     if(f<-.0001||g<-.0001||f+g>1.0001)continue;
     const h=z+f*(pp[d+2]-z)+g*(pp[e+2]-z),q=j*wide+i;
     if(h>=dep[q]){dep[q]=h;col[q]=ground?shade(i,j,h,fill):fill}
    }
   }
  }
  const cut=camMode?.0015:1.47/(ratio*scale);
  for(let [p,g] of projected){
   if(!p.edge&&!p.human)continue;
   let wireCol=rgb(p.human?[.37,1,.82]:p.color),idx=p.idx;
   function segment(a,b){
    let x=g[a],y=g[a+1],z=g[a+2],dx=g[b]-x,dy=g[b+1]-y,dz=g[b+2]-z;
    const n=max(1,Math.ceil(max(abs(dx),abs(dy))));if(!Number.isFinite(n)||n>wide*12+high*12)return;
    for(let i=0;i<=n;i++){
     const f=i/n,u=Math.round(x+f*dx),v=Math.round(y+f*dy);if(u<0||u>=wide||v<0||v>=high)continue;
     const k=v*wide+u;
     if(p.meta.overlay||z+f*dz+cut>=dep[k])col[k]=wireCol;
     else if(ghost&&!p.human)col[k]=rgb(p.color.map(l=>l*.43))
    }
   }
   if(p.edge){for(let i=0;i<countOf(p);i+=2)segment(3*idx[i],3*idx[i+1])}
   else{
    for(let i=0;i<idx.length;i+=6){
     // The DDD rig encodes a single coarse edge in the zero-UV sides of each quad.
     segment(3*idx[i],3*idx[i+1]);segment(3*idx[i],3*idx[i+5])
    }
   }
  }
  c.putImageData(frame,0,0)
 }
}
const originalCanvas=cv,hardware=cv.getContext('webgl2',{alpha:true,antialias:true,powerPreference:'low-power',preserveDrawingBuffer:true});
let gl=hardware,render,lost=false;
function swapCanvas(next){
 if(cv===next)return;
 const focused=root.activeElement===cv;
 for(const key of ['onwheel','oncontextmenu','onpointerdown','onpointermove','onpointerup','onpointercancel','onlostpointercapture']){
  next[key]=cv[key];cv[key]=null;
 }
 next.className=cv.className;
 cv.replaceWith(next);cv=next;
 if(focused)cv.focus({preventScroll:true});
}
function setRenderer(){
 gl=lost?null:hardware;
 if(gl){
  try{render=buildGPU(gl);swapCanvas(originalCanvas)}
  catch{gl=null}
 }
 if(!gl){
  if(hardware&&cv===originalCanvas)swapCanvas(originalCanvas.cloneNode(false));
  render=buildCPU();
 }
 cv.dataset.renderer=gl?'gpu':'cpu';
 cv.dataset.contextLost=String(lost);
}
setRenderer();
originalCanvas.addEventListener('webglcontextlost',ev=>{
 ev.preventDefault();
 if(signal.aborted)return;
 ptr.clear();gesture=null;lost=true;setRenderer();draw();
 note('Graphics interrupted. Showing the software view.');
},{signal});
originalCanvas.addEventListener('webglcontextrestored',()=>{
 if(signal.aborted)return;
 ptr.clear();gesture=null;lost=false;setRenderer();draw();
 if(gl)$('#note').hidden=true;
},{signal});
function choose(v){
 camMode=v==='Camera';mode=v;for(let b of root.querySelectorAll('[data-cam]'))b.setAttribute('aria-pressed',String(v===b.dataset.cam));
 if(v==='Top'){yaw=0;pitch=PI/2}else if(v==='Front'){yaw=0;pitch=0}else{yaw=capture?.22:.515;pitch=capture?.30:.48}
 if(v==='Front')place(false);
 fit()
}
function fit(){zoom=1;pan=[0,0];draw()}
function guide(){
 if(tracker?.active())return;
 if(!hasAvatar){$('#guide').textContent='No clear spot. Retake with more open floor visible.';return}
 const touch=matchMedia('(pointer:coarse)').matches;
 $('#guide').textContent=moving?(capture?'Select a green mark on the floor':'Choose an open spot on the floor'):touch?'Drag to orbit · Pinch to zoom':'Drag to orbit · Scroll to zoom · Shift + drag to pan'
}
function place(yes){
 if(yes&&(pitch<.18||camMode))choose('Top');
 moving=yes;cv.classList.toggle('place',yes);$('.bottom').classList.toggle('moving',yes);
 $('#move').setAttribute('aria-label',yes?'Cancel move':'Move avatar');$('#move').setAttribute('aria-pressed',String(yes));$('#move span').textContent=yes?'Cancel move':'Move avatar';guide();
 if(yes){$('#person').checked=true;if(capture)$('#walls').checked=true;cv.focus({preventScroll:true})}draw()
}
function clearAt(x,z,angle){
 let t=angle*rad,c=cos(t),s=sin(t);
 // The torso, extended arms and feet all have to clear the same wall or furniture footprint.
 for(let q of [[0,0,.245],[.355,-.009,.15],[-.355,-.009,.15],[0,.122,.154]]){
  const xx=x+c*q[0]+s*q[1],zz=z-s*q[0]+c*q[1],r=q[2];
  if(abs(xx)+r>2.94||abs(zz)+r>2.19||blocks.some(([u,v,w,h])=>hypot(max(0,abs(xx-u)-w/2),max(0,abs(zz-v)-h/2))<r))return false;
 }
 return true
}
function change(x,z,theta,quiet=false){
 if(!hasAvatar||tracker?.active())return false;
 if(editor){
  const walk=editor.onWalk;
  if(!walk)return false;
  const next=[Math.round(x*1e6),Math.round(z*1e6),(theta%360+360)%360];
  // The controller owns the swept move, including on drag, turn and key
  // repeat. Never move speculatively when only the endpoint would clear.
  if(walk(next)===false)return false;
  $('#person').checked=true;
  return true;
 }
 if(capture){
  let best=.23**2,nearest=null;
  for(const p of paths){let k=(p[0]-x)**2+(p[1]-z)**2;if(k<best){nearest=p;best=k}}
  if(!nearest){if(!quiet)note('Choose a visible patch of open floor.');return false}
  [x,z]=nearest
 }else if(!clearAt(x,z,theta)){if(!quiet)note('Too close to a wall or furniture. Choose more open space.');return false}
 manual=true;px=x;pz=z;rot=(theta%360+360)%360;$('#person').checked=true;$('#note').hidden=true;draw();return true
}
function turn(amount){change(px,pz,rot+amount)}
function magnify(f,x=W/2,y=H/2){const z=clamp(zoom*f,.55,5);pan=[pan[0]+(x-CX)*(1-z/zoom),pan[1]+(y-CY)*(1-z/zoom)];zoom=z;draw()}
for(let b of root.querySelectorAll('[data-cam]'))b.onclick=()=>choose(b.dataset.cam);
$('#move').onclick=()=>place(!moving);
$('#zin').onclick=()=>magnify(1.196);$('#zout').onclick=()=>magnify(1/1.196);$('#home').onclick=fit;
function resetView(){place(false);choose(capture?'Camera':'3D');$('#note').hidden=true}
$('#reset').onclick=()=>{
 if(!editor){
  tracker?.stop();manual=false;[px,pz,rot]=scene.extras.pose;
  for(let el of root.querySelectorAll('#layers input'))el.checked=el.id!=='xray'&&(hasAvatar||el.id!=='person');
 }
 resetView();
};
$('#left').onclick=()=>turn(-15);$('#right').onclick=()=>turn(15);
for(let i of root.querySelectorAll('input'))i.onchange=()=>{if(!$('#person').checked){tracker?.stop();place(false)}draw()};
root.addEventListener('pointerdown',ev=>{if(!ev.target.closest('details'))$('#layers').open=false},{signal});
cv.onwheel=e=>{e.preventDefault();magnify(Math.exp(-clamp(e.deltaY*(e.deltaMode===1?18:1),-110,110)*.00185),e.offsetX,e.offsetY)};
cv.oncontextmenu=e=>e.preventDefault();
const ptr=new Map();let gesture=null;
const screen=e=>{let b=cv.getBoundingClientRect();return[e.clientX-b.left,e.clientY-b.top]};
const distance=()=>{let [[x,y],[a,b]]=Array.from(ptr.values());return max(1,hypot(x-a,y-b))};
cv.onpointerdown=e=>{
 if(ptr.size===2)return;
 cv.setPointerCapture(e.pointerId);let [x,y]=screen(e);ptr.set(e.pointerId,[x,y]);let [u,v]=proj(me()),[_u,t]=proj([px,1.78,pz]);
 if(ptr.size===2){gesture={kind:'pinch',gap:distance()};return}
 let hit=hasAvatar&&!tracker?.active()&&abs(x-u)<max(18,.38*scale/(camMode?max(1,-pz):1))&&y<max(v,t)+max(9,.16*scale)&&y>min(t,v)-max(8,.15*scale)&&$('#person').checked&&pitch>.12;
 gesture={kind:(e.shiftKey||e.button>0)?'pan':moving?'place':hit?'model':'orbit',x,y,yaw,pitch,pan:pan.slice(),px,pz,walked:false}
};
cv.onpointermove=e=>{
 if(!ptr.has(e.pointerId)||!gesture)return;
 const [x,y]=screen(e),g=gesture;ptr.set(e.pointerId,[x,y]);
 if(g.kind==='pinch'){let gap=distance();magnify(gap/g.gap);g.gap=gap;return}
 let dx=x-g.x,dy=y-g.y;if(!g.walked&&hypot(dx,dy)<4)return;g.walked=true;
 if(g.kind==='pan')pan=[g.pan[0]+dx,g.pan[1]+dy];
 if(g.kind==='orbit'){
  camMode=false;yaw=g.yaw-dx*.007;pitch=clamp(g.pitch+dy*.006,.04,PI/2);mode='3D';
  for(let b of root.querySelectorAll('[data-cam]'))b.setAttribute('aria-pressed',String('3D'===b.dataset.cam))
 }
 if(g.kind==='model'){let a=floorPoint(g.x,g.y),b=floorPoint(x,y);if(a&&b)change(g.px+b[0]-a[0],g.pz+b[2]-a[2],rot,true)}
 draw()
};
cv.onpointerup=e=>{
 if(!ptr.has(e.pointerId))return;
 const g=gesture;
 if(g?.kind==='place'){
  const p=floorPoint(...screen(e));
  if(p&&change(p[0],p[2],rot))place(false);
 }else if(editor?.onSelect&&g?.kind==='orbit'&&!g.walked){
  const id=pick(...screen(e));
  if(id)editor.onSelect(id);
 }
 ptr.delete(e.pointerId);gesture=null
};
cv.onpointercancel=()=>{ptr.clear();gesture=null};
cv.onlostpointercapture=e=>{if(ptr.has(e.pointerId))cv.onpointercancel()};
root.addEventListener('keydown',e=>{
 if(e.key==='Escape'){place(false);$('#layers').open=false}
 if((!editor||e.target===cv)&&!['INPUT','BUTTON','SUMMARY','SELECT','TEXTAREA'].includes(e.target.tagName)){
 let dir={ArrowLeft:[-1,0],ArrowRight:[1,0],ArrowUp:[0,-1],ArrowDown:[0,1]}[e.key];
 if(dir){
  e.preventDefault();const step=e.shiftKey?.25:capture?.11:.05;
  change(px+step*(dir[0]*R[0]+dir[1]*-R[2]),pz+step*(dir[1]*R[0]+dir[0]*R[2]),rot)
 }
 if(e.key==='+'||e.key==='=')magnify(1.15);if(e.key==='-')magnify(.87)
 }
},{signal});
if(!trial)$('#save').onclick=()=>{
 const m=JSON.parse(JSON.stringify(model));
 if(livePose){
  // Explicit GLB save uses just the visible joint transforms. No camera data or timeline.
  for(let i=1;i<m.skins[0].joints.length;i++){
   const node=m.nodes[m.skins[0].joints[i]],a=i*7;
   node.translation=Array.from(livePose.subarray(a,a+3));
   node.rotation=Array.from(livePose.subarray(a+3,a+7));
  }
 }
 if(hasAvatar){m.nodes[0].translation=me();m.nodes[0].rotation=[0,sin(rot*rad/2),0,cos(rot*rad/2)];m.scenes[0].extras.pose=[px,pz,rot]}
 const j=new TextEncoder().encode(JSON.stringify(m)),pad=new Uint8Array((4-j.length%4)%4).fill(32),len=j.length+pad.length;
 const header=new Uint32Array([0x46546c67,2,20+len+file.length-20-lengthJSON,len,0x4e4f534a]);
 const blob=new Blob([header,j,pad,file.subarray(20+lengthJSON)],{type:'model/gltf-binary'});
 const a=document.createElement('a');a.href=URL.createObjectURL(blob);a.download=capture?'VP3-Agent-Eyes-Mesh.glb':'VP3-Studio-Placed.glb';root.append(a);a.click();a.remove();setTimeout(()=>URL.revokeObjectURL(a.href),40000)
};
if(hasAvatar&&motion){
 const track=$('#track'),center=$('#calibrate'),bar=$('.bottom'),hint=$('#guide');
 track.hidden=false;hint.setAttribute('role','status');
 function allowed(x,z,range){
  if(!capture)return clearAt(x,z,rot)?[x,z]:null;
  let best=range*range,spot=null;
  for(const p of paths){
   const d=(p[0]-x)**2+(p[1]-z)**2;
   if(d<best){best=d;spot=p}
  }
  return spot
 }
 tracker=roomTracking({
  motion,signal,camera:capture&&!openPhoto?sourceCam:null,allowed,
  initial:()=>capture&&!openPhoto&&!manual,getPos:()=>[px,pz],
  apply(pose,pos){
   const adjusted=motion.rig.groundMesh(pose,deformed,modelY);
   if(!adjusted)return false;
   [px,pz]=pos;livePose=adjusted;avatar.v=deformed;avatar.modified=true;draw();return true
  },
  clear(){
   livePose=null;avatar.v=bindPositions;avatar.modified=true;
   if(!signal.aborted)draw()
  },
  info(on,message,shared){
   if(signal.aborted)return;
   bar.classList.toggle('live',on);
   track.setAttribute('aria-pressed',String(on));
   const label=on?(shared?'Unlink motion':'Stop tracking'):'Track motion';
   if(track.lastElementChild.textContent!==label)track.lastElementChild.textContent=label;
   center.hidden=!on;
   if(on){
    if(hint.textContent!==message)hint.textContent=message;
   }else{
    guide();if(message||shared)note(message||'Room motion stopped. DDD MediaPipe is still on.')
   }
  }
 });
 track.onclick=()=>{
  if(tracker.active()){tracker.stop();return}
  $('#person').checked=true;$('#note').hidden=true;place(false);
  tracker.start()
 };
 center.onclick=()=>tracker.recenter();
}
guide();
const resize=new ResizeObserver(()=>draw());resize.observe(ctx);
signal.addEventListener('abort',()=>{clearTimeout(ntimer);resize.disconnect();hardware?.getExtension('WEBGL_lose_context')?.loseContext();root.replaceChildren()},{once:true});
choose(capture?'Camera':'3D');

// Use the same transform as both renderers. Test triangles in projection,
// then take the frontmost hit. This also distinguishes the two screens from
// one another and from their supporting desktop in an overhead view.
function pick(x,y){
 let depth=-Infinity,id=null;
 for(const p of pieces){
  if(p.edge||p.human||!visible(p.meta))continue;
  const key=identities.get(p.meta);
  if(!key)continue;
  const [c,s]=orientation(p),g=p.v,t=p.off,points=[];
  for(let k=0;k<g.length;k+=3){
   points.push(proj([t[0]+c*g[k]+s*g[k+2],t[1]+g[k+1],t[2]+c*g[k+2]-s*g[k]]));
  }
  const ix=p.idx;
  for(let k=0;k<ix.length;k+=3){
   const a=points[ix[k]],b=points[ix[k+1]],d=points[ix[k+2]];
   const ux=b[0]-a[0],uy=b[1]-a[1],vx=d[0]-a[0],vy=d[1]-a[1];
   const det=ux*vy-vx*uy;
   if(abs(det)<1e-7)continue;
   const f=((x-a[0])*vy-(y-a[1])*vx)/det,h=((y-a[1])*ux-(x-a[0])*uy)/det;
   if(f<0||h<0||f+h>1)continue;
   const z=a[2]+f*(b[2]-a[2])+h*(d[2]-a[2]);
   if(z>depth){depth=z;id=key}
  }
 }
 return id;
}

if(trial){
 const entries=Object.values(trial.objects);
 const localBounds=new Map(entries.map(({id,nodeIndex})=>{
  const positions=model.meshes[M[nodeIndex].mesh].primitives.map(p=>model.accessors[p.attributes.POSITION]);
  const a=[0,1,2].map(i=>min(...positions.map(p=>p.min[i])));
  const b=[0,1,2].map(i=>max(...positions.map(p=>p.max[i])));
  return [id,[a,b]];
 }));
 function corners(id,position,angle){
  const [[x,y,z],[u,v,w]]=localBounds.get(id),[c,s]=angle;
  return [y,v].flatMap(h=>[[x,z],[u,z],[u,w],[x,w]].map(([a,b])=>
   [position[0]+a*c+b*s,position[1]+h,position[2]+b*c-a*s]));
 }
 function edges(out,ring){
  for(let i=0;i<4;i++)out.push(...ring[i],...ring[(i+1)%4]);
 }
 function guides(active){
  const focus=[],footprints=[],line=[];
  const target=active.objects.get(active.selected);
  if(target&&!active.hidden.has(active.selected)){
   const box=target.corners;
   edges(focus,box);edges(focus,box.slice(4));
   for(let i=0;i<4;i++)focus.push(...box[i],...box[i+4]);
  }
  if(active.route){
   for(const obj of active.objects.values()){
    if(obj.footprint)edges(footprints,obj.footprint);
   }
   for(const points of active.paths){
    for(let i=1;i<points.length;i++){
     const [x,z]=points[i-1],[u,v]=points[i],n=max(1,Math.ceil(hypot(u-x,v-z)/.13));
     for(let k=0;k<n;k++)line.push(
      x+(u-x)*k/n,.029,z+(v-z)*k/n,
      x+(u-x)*(k+.64)/n,.029,z+(v-z)*(k+.64)/n
     );
    }
    for(const [x,z] of points)for(let i=0;i<16;i++){
     const a=i*PI/8,b=(i+1)*PI/8;
     line.push(x+cos(a)*.045,.029,z+sin(a)*.045,x+cos(b)*.045,.029,z+sin(b)*.045);
    }
   }
  }
  // Validate the only variable-length buffer before modifying any geometry.
  aisle(line);placement(footprints);highlight(focus);
 }
 function bind(id,pose,expectedBlock){
  const {xyzUm,yawDeg}=pose.world;
  const triple=(v,n)=>Array.isArray(v)&&v.length===n&&v.every(k=>Number.isSafeInteger(k)&&abs(k)<1e7);
  if(pose.id!==id||!triple(xyzUm,3)||![0,90,180,270].includes(yawDeg)||!!pose.block!==expectedBlock)
   throw Error('Invalid Studio 01 placement');
  const position=xyzUm.map(x=>x/1e6),angle=yaws[yawDeg/90];
  const obj={position,angle,yaw:yawDeg,corners:corners(id,position,angle)};
  if(expectedBlock){
   const pts=pose.block.cornersUm;
   if(!Array.isArray(pts)||pts.length!==4||!pts.every(v=>triple(v,2)))throw Error('Invalid Studio 01 footprint');
   const x=pts.map(p=>p[0]),z=pts.map(p=>p[1]);
   obj.footprint=pts.map(([u,v])=>[u/1e6,.022,v/1e6]);
   obj.block=[(min(...x)+max(...x))/2e6,(min(...z)+max(...z))/2e6,
    (max(...x)-min(...x))/1e6,(max(...z)-min(...z))/1e6];
  }
  return obj;
 }
 function setMode(edit){
  ptr.clear();gesture=null;place(false);
  const reset=$('#reset'),label=edit?'Reset view':'Reset';
  reset.lastChild.textContent=label;
  reset.title=edit?'Reset view':'Restore the initial placement and camera';
  reset.setAttribute('aria-label',label);
 }
 // getPieces() and clearAt() use these arrays from the private parsed model.
 // Never touch file, the frozen reference, or the ordinary Map room path.
 function show(layout,label){
  if(signal.aborted)return;
  if(editor){editor=null;setMode(false);[px,pz,rot]=scene.extras.pose}
  for(const {nodeIndex,position,block} of Object.values(layout.objects)){
   const node=M[nodeIndex];
   node.translation.splice(0,3,...position);
   if(block)node.extras.block.splice(0,4,...block);
  }
  if(!clearAt(px,pz,rot)){
   [px,pz,rot]=scene.extras.pose;
   note('Avatar returned to the start to clear the desk.');
  }
  $('.meta b').textContent=label;
  draw();
 }
 show.edit=(layout,{selected,hidden=[],actor=[520000,1390000,7],route=false,onSelect,onWalk}={})=>{
  if(signal.aborted)return;
  if(layout.baseSha256!==trial.sha256||Object.keys(layout.objects).length!==entries.length||
     layout.routes.length!==1||layout.routes[0].pathUm.length!==3||
     !layout.routes[0].pathUm.every(pair=>pair.length===2&&pair.every(n=>Number.isSafeInteger(n)&&abs(n)<=3000000))||
     !Array.isArray(actor)||![2,3].includes(actor.length)||!actor.every(Number.isFinite))
   throw Error('Expected the approved Studio 01 layout and an actor');
  const next={selected,hidden:new Set(hidden),route,onSelect,onWalk,objects:new Map(),angles:new Map(),
   paths:layout.routes.map(path=>path.pathUm.map(([x,z])=>[x/1e6,z/1e6]))};
  for(const {id,nodeIndex,block} of entries){
   const obj=bind(id,layout.objects[id],!!block);
   next.objects.set(id,obj);
   next.angles.set(M[nodeIndex].extras,obj.angle);
  }
  guides(next);
  // Swap the complete set before drawing. In particular, a hidden item
  // retains its collision block and continues to appear on the route map.
  for(const {id,nodeIndex} of entries){
   const obj=next.objects.get(id),node=M[nodeIndex];
   node.translation.splice(0,3,...obj.position);
   if(obj.block)node.extras.block.splice(0,4,...obj.block);
  }
  [px,pz,rot]=[actor[0]/1e6,actor[1]/1e6,actor[2]??7];
  if(!editor){setMode(true);$('.meta b').textContent='Studio 01 layout'}
  editor=next;
  draw();
 };
 show.resetView=resetView;
 // Read-only verification projection. No labels, notes or private session
 // identity are recorded on the canvas, emitted or added to diagnostics.
 show.state=()=>{
  if(signal.aborted)return null;
  const objects={};
  if(editor)for(const {id,nodeIndex} of entries){
   const obj=editor.objects.get(id),node=M[nodeIndex];
   const x=obj.corners.map(v=>v[0]),z=obj.corners.map(v=>v[2]),shown=visible(node.extras);
   objects[id]={position:[...node.translation],yaw:obj.yaw,visible:shown,
    bounds:[min(...x),min(...z),max(...x),max(...z)],screen:R?proj(node.translation).slice(0,2):null,
    block:obj.block?[...node.extras.block]:null,shadow:obj.block&&shown?[...node.extras.block]:null};
  }
  return {renderer:gl?'gpu':'cpu',lost,objects,actor:[Math.round(px*1e6),Math.round(pz*1e6),rot],
   selected:editor?.selected,hidden:[...(editor?.hidden||[])],route:!!editor?.route,
   camera:{mode,yaw,pitch,zoom,pan:[...pan]}};
 };
 return show;
}
}
