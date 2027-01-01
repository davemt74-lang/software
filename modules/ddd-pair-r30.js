// Camera ownership and identity checks remain with Agent Eyes. These temporary
// actors never touch a recognition profile, Pose Studio draft or report.
const version=new URL(import.meta.url).search;
const [{humanRig,mixPose},{openPairPose},{openHands}]=await Promise.all([
 import('./ddd-rig-v1.js'+version),import('./ddd-body-v1.js'+version),import('./ddd-hands-r7.js'+version),
 import('../vp3-scene30.js'+version)
]);

// Require a unique nearest wrist among *all four* before letting the existing
// single-body finger solver choose the anatomical side. Reject duplicates too.
export function assignHands(views,hands,aspect){
 const result=[0,1].map(()=>({landmarks:[],worldLandmarks:[]}));
 if(!hands?.landmarks?.length||hands.landmarks.length>4||!views.every(Boolean))return result;
 const matches=new Map();
 for(const [i,hand] of hands.landmarks.entries()){
  const w=hands.worldLandmarks?.[i];
  if(hand?.length!==21||w?.length!==21)continue;
  const choices=views.flatMap((v,actor)=>[15,16].map(j=>{
   const wrist=v.landmarks[j];
   const distance=(wrist?.visibility??0)>.6&&(wrist.presence??1)>.5?
    Math.hypot((hand[0]?.x-wrist.x)*aspect,hand[0]?.y-wrist.y):Infinity;
   return {distance,actor,j};
  })).sort((a,b)=>a.distance-b.distance);
  const [first,next]=choices;
  if(!(first.distance<.09&&next.distance-first.distance>.045))continue;
  const key=first.actor*2+first.j;
  matches.set(key,matches.has(key)?null:{actor:first.actor,hand,w});
 }
 for(const m of matches.values())if(m){
  result[m.actor].landmarks.push(m.hand);
  result[m.actor].worldLandmarks.push(m.w);
 }
 return result;
}

export function actor(rig,scale=1){
 let pose=null,root=null,last=-Infinity;
 const observed=new Float64Array(33).fill(-Infinity);
 const reset=()=>{pose=null;root=null;last=-Infinity;observed.fill(-Infinity)};
 // An arm requires a continuous shoulder-elbow-wrist chain. Never carry
 // rotation from the other actor or from an earlier consent interval.
 const dependencies=rig.joints.map(name=>{
  const k=name.endsWith('.R')?1:0;
  if(name.startsWith('Thigh'))return [23+k,25+k];
  if(/^(Shin|Foot|Toe)/.test(name))return [23+k,25+k,27+k];
  if(name.startsWith('UpperArm'))return [11+k,13+k];
  if(/^(Forearm|Hand|Thumb|Index|Middle|Ring|Little)/.test(name))return [11+k,13+k,15+k];
  return [];
 });
 function solve(view,hands,position){
  if(!view){reset();return null}
  const dt=view.t-last;
  if(!(dt>0&&dt<.32))reset();
  for(let j=0;j<33;j++){
   const p=view.landmarks[j],w=view.world[j];
   if(p?.visibility>=.5&&(p.presence??1)>.45&&p.x>=0&&p.x<=1&&p.y>=0&&p.y<=1&&
      [w?.x,w?.y,w?.z].every(Number.isFinite)&&!['unknown','estimate'].includes(view.joint31?.[j]?.source))observed[j]=view.t;
  }
  const visibility31=Float32Array.from(dependencies,(indices,j)=>{
   const age=indices.reduce((m,k)=>Math.max(m,view.t-observed[k]),0);
   if(age>=.16&&pose)pose.set(rig.rest.subarray(j*7,j*7+7),j*7);
   return age>=.16?0:1-age/.16;
  });
  const data=rig.track({landmarks:[view.landmarks],worldLandmarks:[view.world]},pose,view.aspect);
  if(!data){reset();return null}
  const current=hands?rig.fingers(data.pose,view.landmarks,hands,view.aspect):data.pose;
  pose=pose?mixPose(pose,current,1-Math.exp(-dt*18)):current;
  // Never retain a physical root for a missing foot or an out-of-bounds solve.
  if(!position)root=null;
  else if(!root)root=position.slice();
  else root=root.map((x,i)=>x+(position[i]-x)*(1-Math.exp(-dt*14)));
  last=view.t;
  return {pose:pose.slice(),root,scale,visibility31};
 }
 return {solve,reset};
}

const colors=['#60dfef','#ffb875'];
function stageView(stage,raw){
 const floor=stage.querySelector('canvas'),ctx=floor.getContext('2d');
 const actors=[0,1].map(i=>{
  const rig=humanRig(raw),layer=document.createElement('canvas');
  layer.setAttribute('aria-hidden','true');stage.append(layer);
  const renderer=rig.renderer(layer);
  // Prepare the GPU before the first assignment. Loading the shaders between
  // observations would otherwise look like a camera interruption.
  renderer.paint(rig.rest,{yaw:0,elev:0,xray:false,panX:0,panY:0},60,1);
  if(i)renderer.canvas.style.filter='hue-rotate(193deg) saturate(1.4)';
  return {rig,renderer,state:actor(rig)};
 });
 const cpu=actors.some(a=>a.renderer.cpu);
 function paint(rows,map,yaw){
  const pixel=Math.min(cpu?1:1.5,devicePixelRatio||1,Math.sqrt((cpu?460000:930000)/Math.max(1,stage.clientWidth*stage.clientHeight)));
  const W=Math.max(1,Math.round(stage.clientWidth*pixel)),H=Math.max(1,Math.round(stage.clientHeight*pixel));
  if(floor.width!==W||floor.height!==H){floor.width=W;floor.height=H}
  ctx.clearRect(0,0,W,H);
  const width=map?.width??4,depth=map?.depth??1.6,elev=map ? .48 : .1;
  const c=Math.cos(yaw),s=Math.sin(yaw),ce=Math.cos(elev),se=Math.sin(elev);
  const scale=Math.min(W/(Math.abs(c)*width+Math.abs(s)*depth+.95),H/(se*(Math.abs(s)*width+Math.abs(c)*depth)+2.65));
  const project=(x,z)=>{
   const a=x-width/2,b=z-depth/2,q=c*b-s*a;
   return [W/2+scale*(a*c+b*s),H/2+scale*(1.04*ce+q*se),q];
  };
  if(map){
   // The grid is the user's measured rectangle, never the estimated DDD mesh.
   ctx.lineWidth=pixel;ctx.strokeStyle='#40647e88';ctx.beginPath();
   for(let x=0;x<width;x+=.5){ctx.moveTo(...project(x,0));ctx.lineTo(...project(x,depth))}
   for(let z=0;z<depth;z+=.5){ctx.moveTo(...project(0,z));ctx.lineTo(...project(width,z))}
   ctx.stroke();ctx.beginPath();ctx.moveTo(...project(0,0));
   for(const point of [[width,0],[width,depth],[0,depth]])ctx.lineTo(...project(...point));
   ctx.closePath();ctx.strokeStyle='#74adc4';ctx.stroke();
  }else{
   ctx.fillStyle='#456175';ctx.fillRect(W/2,0,pixel,H);
  }
  const anchors=rows.map((row,i)=>row&&project(...(row.root||[i?3:1,.8])));
  actors.forEach(({renderer},i)=>{
   const canvas=renderer.canvas,row=rows[i];
   canvas.hidden=!row;
   if(!row)return;
   if(canvas.width!==W||canvas.height!==H){canvas.width=W;canvas.height=H}
   const inset=!!map&&!row.root;
   const [x,y,d]=inset?[W*(i?.84:.16),H*.9,Infinity]:anchors[i],bodyScale=inset?Math.min(H*.1,W*.115):scale*row.scale;
   canvas.style.opacity=inset?'.65':'1';
   canvas.style.zIndex=d>(anchors[1-i]?.[2]??0)?'2':'1';
   ctx.strokeStyle=colors[i];ctx.lineWidth=1.5*pixel;
   if(!inset){ctx.beginPath();ctx.ellipse(x,y,.28*bodyScale,.28*bodyScale*Math.max(.17,se),0,0,Math.PI*2);ctx.stroke()}
   ctx.fillStyle=colors[i];ctx.font='bold '+14*pixel+'px system-ui';ctx.textAlign='center';
   ctx.fillText((i?'B':'A')+(inset?' · unmapped':''),x,y+.16*bodyScale+14*pixel);
   renderer.paint(row.pose,{yaw,elev,visibility31:row.visibility31,xray:false,panX:x/W-.5,panY:(y-.885*bodyScale*ce)/H-.5},bodyScale,pixel);
  });
 }
 function reset(){
  floor.width=1;
  for(const {state,renderer} of actors){state.reset();renderer.canvas.hidden=true;renderer.canvas.width=1}
 }
 return {paint,cpu,actors,reset,free:()=>actors.forEach(a=>a.renderer.free())};
}

const panel=`<style>
:host{display:flex;height:100%;flex-direction:column;color:#ebf6ff;background:#0a1522;font:15px/1.45 system-ui,sans-serif;color-scheme:dark;--mint:#7ef0d5}
*{box-sizing:border-box}[hidden]{display:none!important}
header,footer,nav,.line{display:flex;align-items:center;gap:12px;flex-wrap:wrap}
header,footer{background:#0f2032;padding:12px clamp(12px,3vw,30px);justify-content:space-between}
header{border-bottom:1px solid #29415a}footer{border-top:1px solid #29415a}
header strong{font-size:17px}small,output{display:block;font-size:13px;color:#adbed0}
button,input,select{font:inherit;border:1px solid #43617a;border-radius:9px;color:inherit;background:#142c40;padding:8px 12px;min-height:40px}
[type=number]{width:88px;padding:7px}
[type=checkbox]{width:19px;height:19px;min-height:0;accent-color:var(--mint);flex-shrink:0;margin:0}
button,select,[type=checkbox]{cursor:pointer}button:disabled{opacity:.42;cursor:default}
button:not(:disabled):hover{border-color:#fff}:focus-visible{outline:2px solid white;outline-offset:3px}
.primary{background:var(--mint);font-weight:650;color:#032b2c}
main{position:relative;flex:1;min-height:0;overflow:auto;background:radial-gradient(ellipse at 50% 45%,#182f44,#08111e);display:grid;place-items:safe center}
section{width:min(520px,95%);display:grid;gap:15px;padding:24px 14px}
h2,p{margin:0}h2{font-size:24px;line-height:1.2}p{color:#c0d2e3}
label{display:flex;align-items:center;gap:9px}.role{justify-content:space-between}
.a{color:#60dfef}.b{color:#ffb875}.role b{font-size:16px}
#status{color:var(--mint);flex:1;min-width:min(100%,275px)}
#stage,#stage canvas{position:absolute;inset:0;width:100%;height:100%;pointer-events:none}
#floor{width:min(940px,98%);padding:12px;justify-items:center;gap:10px}
#image{position:relative;max-width:100%}#marks{display:block;cursor:crosshair;max-height:48dvh;max-width:100%;height:auto}
#image span{position:absolute;pointer-events:none;border-radius:50%;border:2px solid #061224;background:var(--mint);color:#031927;text-align:center;font:bold 13px/22px system-ui;width:26px;transform:translate(-50%,-50%)}
#legend{position:absolute;top:8px;left:10px;right:10px;display:flex;justify-content:space-between;z-index:3;pointer-events:none}
#legend span{background:#071826dc;padding:5px 8px;border-radius:8px;font-size:13px}
@media(max-width:530px),(max-height:450px){:host{font-size:13px}header,footer{padding:9px}section{gap:11px}h2{font-size:20px}button{padding:6px 10px}header small{display:none}}
</style>
<header><div><strong>Two people</strong><small>Local preview · Recognition and Pinch paused</small></div><button id="end">End &amp; stop camera</button></header>
<main>
<section id="setup">
 <h2>Two independent wireframes</h2>
 <p>Both people must agree before tracking. Keep bystanders out of view. Select Reassign before changing partners. This local preview keeps no recording, face profile or workout history. Ending it turns off the camera.</p>
 <small>Use camera left and right as seen in an unmirrored photo. Optional heights in centimetres change only the wireframe size.</small>
 <div class="line role"><label><input type="checkbox" id="a"><b class="a">A</b> I agree to local tracking</label><input id="ha" type="number" aria-label="A height in centimetres" min="60" max="250" placeholder="cm"></div>
 <div class="line role"><label><input type="checkbox" id="b"><b class="b">B</b> I agree to local tracking</label><input id="hb" type="number" aria-label="B height in centimetres" min="60" max="250" placeholder="cm"></div>
 <label>A starts on <select id="side"><option value="left">Camera left</option><option value="right">Camera right</option></select></label>
 <label><input type="checkbox" id="hands">Show fingers on both bodies</label>
 <label><input type="checkbox" id="measure">Map a measured rectangle on the floor</label>
 <small id="instructions">Comparison keeps bodies in separate lanes. Lane spacing does not indicate distance or contact.</small>
 <button data-approve class="primary" disabled>Start comparison</button>
</section>
<section id="floor" hidden>
 <h2 id="prompt"></h2>
 <div id="image"><canvas id="marks" aria-label="Unmirrored room snapshot. Select the five physical floor markers in order."></canvas></div>
 <div class="line"><label>Width (m) <input type="number" min=".5" max="30" step=".01" id="width"></label>
 <label>Depth (m) <input type="number" min=".5" max="30" step=".01" id="depth"></label></div>
 <label><input type="checkbox" id="clear">The floor was clear and the center was measured separately.</label>
 <nav><button id="undo">Undo point</button><button id="retake">Retake</button><button id="accept" class="primary" disabled>Use floor</button></nav>
</section>
<div id="stage" hidden><canvas aria-hidden="true"></canvas></div>
<div id="legend" hidden><span class="a"></span><span class="b"></span></div>
</main>
<footer><div><div id="status" role="status"></div><output id="detail"></output></div>
<nav><button id="skip" hidden>Compare only</button><button id="rotate" hidden>Rotate view</button><button id="reset" hidden>Reassign</button></nav></footer>`;

export async function pairView({raw,lease,current,life}){
 const {signal}=life;
 const valid=()=>!signal.aborted&&current()&&lease.active();
 if(!valid())return;
 const scene=window.VP3Scene30,tracker=scene.tracking31(),roomId=crypto.randomUUID();
 const dialog=document.createElement('dialog'),host=document.createElement('div');
 dialog.setAttribute('aria-label','Two people · Local DDD camera');
 dialog.style.cssText='margin:auto;border:0;padding:0;width:100vw;height:100dvh;max-width:100%;max-height:100%;overflow:hidden;background:#08111e';
 host.style.height='100%';dialog.append(host);
 const root=host.attachShadow({mode:'open'});root.innerHTML=panel;
 const $=selector=>root.querySelector(selector);
 const set=(node,text)=>{if(node.textContent!==text)node.textContent=text};
 const say=(text,detail='')=>{set($('#status'),text);set($('#detail'),detail)};
 const close=()=>life.abort();
 let state='setup',model=null,hands=null,stage=null,map=null,check=null,points=[],revision=0,yaw=0;
 let cycle=0,raf=0,lastRead=0,lastVideo=-1,lastFresh=0,seen=false,empty=0,handWarning='';
 const source=document.createElement('canvas'),input=source.getContext('2d',{willReadFrequently:true});
 const snapshot=$('#marks'),image=snapshot.getContext('2d',{willReadFrequently:true});
 const consent=[$('#a'),$('#b')],heights=[$('#ha'),$('#hb')],approve=$('[data-approve]');
 function discard(){
  snapshot.width=snapshot.height=0;points=[];$('#clear').checked=false;
  $('#image').querySelectorAll('span').forEach(n=>n.remove());
 }
 function show(next){
  state=next;
  for(const [id,mode] of [['setup','setup'],['floor','floor'],['stage','run'],['legend','run']])$('#'+id).hidden=next!==mode;
  $('#reset').hidden=next!=='run';$('#rotate').hidden=true;
  $('#skip').hidden=next!=='capture'&&next!=='floor';
 }
 function setup(reason){
  cycle++;cancelAnimationFrame(raf);show('setup');stage?.reset();tracker.reset();seen=false;
  discard();source.width=source.height=0;
  for(const input of consent)input.checked=false;
  for(const node of $('#legend').children)node.textContent='';
  approve.disabled=true;$('#hands').checked=false;
  hands?.close();hands=null;model?.close();model=null;
  if(map)$('#measure').checked=true;
  map=null;check=null;yaw=0;empty=0;lastVideo=-1;
  for(const height of heights)height.value='';
  instructions();say(reason,'Confirm both people and the starting sides for a new interval.');
 }
 function instructions(){
  const measured=$('#measure').checked;
  set(approve,measured?'Capture clear floor':'Start comparison');
  set($('#instructions'),measured?'Keep the camera fixed. Mark four corners of a measured rectangle and its center. Everyone must step out before capture.':'Comparison keeps bodies in separate lanes. Lane spacing does not indicate distance or contact.');
  approve.disabled=!consent.every(i=>i.checked)||!heights.every(i=>i.validity.valid);
 }
 function run(){
  discard();tracker.reset($('#side').value==='right');stage.reset();seen=false;
  show('run');stage.paint([null,null],null,0);
  lens().forEach((side,i)=>set($('#legend').children[i],(i?'B':'A')+' · Camera '+side));
  say('Step into view side by side. Keep both torsos visible.',handWarning);
 }
 function capture(){
  discard();show('capture');empty=0;
  say('Step out of the frame. Waiting for an empty floor…','Leave the camera fixed. The snapshot is discarded after calibration.');
 }
 function labels(){
  $('#image').querySelectorAll('span').forEach(n=>n.remove());
  points.forEach(([x,y],i)=>{
   const n=document.createElement('span');n.style.left=x*100+'%';n.style.top=y*100+'%';n.textContent=i+1;$('#image').append(n);
  });
  const order=['far left','far right','near right','near left','measured center'];
  set($('#prompt'),points.length===5?'Check the rectangle':(points.length+1)+' of 5 · Select '+order[points.length]);
  $('#undo').disabled=!points.length;$('#accept').disabled=points.length!==5||!$('#clear').checked;
 }
 $('#setup').oninput=instructions;
 snapshot.onclick=event=>{
  if(points.length===5)return;
  const r=snapshot.getBoundingClientRect();
  points.push([(event.clientX-r.left)/r.width,(event.clientY-r.top)/r.height]);labels();
 };
 $('#clear').onchange=labels;
 $('#undo').onclick=()=>{points.pop();labels()};
 $('#retake').onclick=capture;
 $('#accept').onclick=()=>{
  if(state!=='floor'||!valid()||!$('#clear').checked)return;
  try{
   const next=scene.calibrate({width:$('#width').valueAsNumber,depth:$('#depth').valueAsNumber,
    points,aspect:snapshot.width/snapshot.height,roomId,revision:revision+1});
   check=scene.guard(image,next);map=next;revision++;run();
  }catch(error){say(error.message,'Undo a point or retake the empty floor.')}
 };
 $('#skip').onclick=()=>{map=null;check=null;run()};
 $('#rotate').onclick=()=>{yaw=yaw?0:.65};
 $('#reset').onclick=()=>setup('Tracking paused.');
 $('#end').onclick=close;dialog.oncancel=close;
 const lens=()=>$('#side').value==='right'?['right','left']:['left','right'];
 function process(video){
  if(!valid())return false;
  const now=performance.now();
  if(video.readyState<2||video.currentTime===lastVideo)return true;
  lastFresh=now;lastVideo=video.currentTime;
  const ratio=Math.min(1,720/Math.max(video.videoWidth,video.videoHeight));
  const w=Math.round(video.videoWidth*ratio),h=Math.round(video.videoHeight*ratio);
  if(w<80||h<80)return false;
  if(source.width!==w||source.height!==h){source.width=w;source.height=h}
  input.drawImage(video,0,0,w,h);
  const result=model.detectForVideo(source,now);
  try{
   if(!valid())return false;
   if(state==='capture'){
    empty=result.landmarks?.length===0?empty+1:0;
    if(empty>=3){
     snapshot.width=w;snapshot.height=h;image.drawImage(source,0,0);
     source.width=source.height=0;show('floor');labels();
     say('Mark the floor in the unmirrored photo.','Enter measured distances in metres. The room stays on this device.');
    }
    return true;
   }
   if(state!=='run')return true;
   const update=tracker.update({result,t:now/1000,aspect:w/h,map,camera:'local'});
   if(update.blocked){setup(update.reason+'. Both assignments paused.');return true}
   const views=update.out;
   if(check&&!check(input,result.landmarks.map(landmarks=>({landmarks})))){
    setup('Camera position or background changed. Recheck the floor or compare only.');return true;
   }
   if(update.uncertain&&!update.partial){
    stage.reset();stage.paint([null,null],map,yaw);
    for(const el of $('#legend').children)el.textContent='';
    say(update.reason+'. Stand separately with A on camera '+lens()[0]+'.',handWarning);return true
   }
   let matches;
   if(hands&&!update.uncertain){
    try{matches=assignHands(views,hands.detectForVideo(source,now),w/h)}
    catch{hands.close();hands=null;handWarning='Finger tracking unavailable. Body tracking continues.'}
   }
   const positions=update.positions;
   const measured=map&&positions.some(Boolean);
   const rows=stage.actors.map(({state},i)=>state.solve(views[i],matches?.[i],positions[i]));
   if(rows.some((row,i)=>!row&&views[i])||performance.now()-now>650){
    setup('Tracking uncertain. Check lighting and framing.');return true;
   }
   seen=true;
   const layout=measured?map:null;
   stage.paint(rows,layout,layout?yaw:0);
   $('#rotate').hidden=!layout;
   lens().forEach((side,i)=>{
    const id=i?'B':'A',pos=positions[i];
    const view=views[i],position=pos?pos.map(x=>x.toFixed(2)).join(', ')+' m':map?'Position unknown':view?'Camera '+(view.x<views[1-i]?.x?'left':views[1-i]?'right':side):'';
    const partial=rows[i]?.visibility31?.some(x=>x<1);
    const height=heights[i].valueAsNumber;
    const figure=Number.isFinite(height)?' · '+height+' cm figure':'';
    set($('#legend').children[i],id+' · '+(!view?'Obscured':position+(partial?' · partial':'')+figure));
   });
   say(update.uncertain?'Tracking paused · '+update.reason:layout?'Shared floor · '+map.width+' × '+map.depth+' m':map?'Comparison only · Keep both feet inside the marked floor.':'Comparison only · Separate lanes',
    ['One camera · '+views.filter(Boolean).length+'/2 visible.',update.recovered?'Both in view again.':'',layout?'Estimated X, Z from far left · Center error '+Math.round(map.error*100)+' cm. Heights are display only. No hand distance.':'No physical distance or contact inferred.',handWarning].filter(Boolean).join(' '));
   return true;
  }finally{for(const mask of result.segmentationMasks||[])mask.close()}
 }
 async function frame(now){
  if(!valid())return close();
  const interval=cycle;
  if((state==='run'||state==='capture')&&now-lastRead>(stage.cpu?95:63)){
   lastRead=now;
   const before=state;
   try{
    const ok=await lease.frame(video=>interval===cycle&&state===before?process(video):true);
    if(!ok||!valid())return close();
   }catch{return close()}
  }
  if(valid()&&interval===cycle)raf=requestAnimationFrame(frame);
 }
 approve.onclick=async event=>{
  if(!event.isTrusted||state!=='setup'||approve.disabled||!consent.every(i=>i.checked))return;
  show('loading');say('Loading local tracking…');
  const deadline=setTimeout(close,24000);
  try{
   if(!await lease.approve(event)||!valid())return close();
   stage??=stageView($('#stage'),raw);
   model=await openPairPose(signal);
   if(!valid())return close();
   handWarning='';
   if($('#hands').checked){
    try{hands=await openHands(signal,true)}
    catch{handWarning='Finger tracking unavailable. Body tracking continues.'}
   }
   if(!valid())return close();
   stage.actors.forEach((a,i)=>{a.state=actor(a.rig,(heights[i].valueAsNumber||177)/177)});
   if($('#measure').checked)capture();else run();
   lastFresh=performance.now();raf=requestAnimationFrame(frame);
  }catch{if(valid())setup('Local tracking unavailable. Check the installed pose files and retry.');else close()}
  finally{clearTimeout(deadline)}
 };
 const guard=setInterval(()=>{
  if(!valid())return close();
  if(seen&&state==='run'&&performance.now()-lastFresh>700)setup('Camera interrupted. Assignments paused.');
  if((state==='capture'||state==='run')&&performance.now()-lastFresh>4500)setup('Camera stalled. Check the preview and try again.');
 },150);
 const done=new Promise(resolve=>signal.addEventListener('abort',resolve,{once:true}));
 try{
  document.body.append(dialog);dialog.showModal();
  say('Local only · Face recognition and gesture controls paused.');
  await done;
 }finally{
  clearInterval(guard);cancelAnimationFrame(raf);dialog.close();dialog.remove();
  discard();source.width=source.height=0;tracker.reset();
  hands?.close();model?.close();stage?.free();
 }
}
