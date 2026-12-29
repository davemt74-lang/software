// Read-only Studio 01 session. The host supplies a verified room read, a
// monotonic clock and a current, exclusive source grant on every delivery.
// No camera, persistence, identity matching or location API lives here.
import {checkWalk,checkPlacement} from './ddd-studio-motion-v1.js';
import {calibrateFloor} from './ddd-studio-floor-v1.js';
import {STUDIO01_SHA256} from './ddd-studio-reference-v1.js';

const start=[520000,1390000,7], lagLimit=125, gapLimit=200;
const need=(ok,message)=>{if(!ok)throw new Error(message)};
const same=(a,b)=>JSON.stringify(a)===JSON.stringify(b);
const good=n=>Number.isFinite(n)&&n>=.8&&n<=1;
const inside=n=>Number.isFinite(n)&&n>0&&n<1;
const mid=([x,z],[u,v])=>[(x+u)/2,(z+v)/2];
const distance=([x,z],[u,v])=>Math.hypot(x-u,z-v);
const clear=p=>p&&['occluded','hidden','inferred','synthetic','clipped','cropped','estimated']
 .every(key=>!(key in p)||p[key]===false);
const coords=p=>p.slice(0,2).map(n=>n/1e6);
const geometry=({version,width,height,K,distortion,crop,rotation,mirrored})=>
 ({version,width,height,K,distortion,crop,rotation,mirrored});

// R1 blockers are axis-aligned even after quarter turns. Clip each sole
// segment to each blocker before computing a midpoint for the body sweep.
function hits(heel,toe,block){
 let lo=0,hi=1;
 for(let k=0;k<2;k++){
  const values=block.cornersUm.map(p=>p[k]/1e6);
  const d=toe[k]-heel[k],a=Math.min(...values)-heel[k],b=Math.max(...values)-heel[k];
  if(!d){if(a>0||b<0)return false;continue}
  lo=Math.max(lo,Math.min(a/d,b/d));hi=Math.min(hi,Math.max(a/d,b/d));
 }
 return lo<=hi;
}
function supportedFoot(floor,frame,side,[width,height],blocks){
 const sample=frame.contacts[side],points=frame.result.landmarks[0];
 need(clear(sample)&&sample.side===side&&sample.source==='observed'&&sample.onPlane===true&&
  sample.visible===true&&sample.support===true&&sample.capturedMs===frame.capturedMs&&
  sample.frameId===frame.frameId&&good(sample.confidence),'Both feet must have fresh, visible support.');
 const read=i=>{
  const p=points[i+side],world=frame.result.worldLandmarks[0][i+side];
  need(clear(p)&&clear(world)&&[world.x,world.y,world.z].every(Number.isFinite)&&
   inside(p.x)&&inside(p.y)&&good(p.visibility)&&good(p.presence),'Keep both legs and feet visible.');
  return [p.x*width,p.y*height];
 };
 read(25);read(27);
 // A heel and toe on opposite sides of a boundary must fail separately.
 const heel=floor.project(read(29)),toe=floor.project(read(31));
 need(distance(heel,toe)>=.05&&distance(heel,toe)<=.37,'Heel and toe disagree.');
 need(!blocks.some(b=>hits(heel,toe,b)),'A foot crosses furniture.');
 return {heel,toe,center:mid(heel,toe)};
}

export function createTracker({layout,grant,current,rig}){
 const room=structuredClone(layout),scope=structuredClone(grant);
 need(room.schema==='vp3.studio01.layout.v1'&&room.baseSha256===STUDIO01_SHA256&&
  room.frame?.up==='Y'&&room.frame?.units==='um'&&room.frame?.north==='-Z'&&
  same(room.placementUm,[5880000,4380000])&&room.routes?.length===1&&
  room.routes[0].surfaceId==='studio01/floor'&&room.routes[0].clearanceUm===520000&&
  same(room.routes[0].pathUm,[[0,1350000],[1800000,1350000],[1800000,200000]])&&
  checkPlacement(room,start),'View only. Reload the verified floor and route.');
 need(['owner','site','profile','device','actor','room','revision','camera','lens','lease','session']
  .every(key=>typeof scope[key]==='string'&&scope[key].trim())&&
  scope.exclusive===true&&scope.approved===true&&scope.previousReleased===true&&
  scope.purpose==='studio-motion'&&Number.isFinite(scope.zoom)&&scope.zoom>0&&
  Number.isFinite(scope.untilMs)&&scope.untilMs>0&&typeof current==='function','A fresh motion grant is required.');
 const {crop,rotation}=scope.geometry;
 const blocks=Object.values(room.objects).map(o=>o.block).filter(Boolean);
 const size=rotation%180?[crop[3],crop[2]]:[crop[2],crop[3]];
 let actor=[...start],pose=null,floor=null,checking=null,closed=false;
 let lastTime=-1,lastCapture=-1,lastId=-1,aligned=-1,first=true;
 let area=null,state='Relative only',reason='Check the floor to enable registered movement.',frozen=true;
 function hold(label,why,drop=false){
  area=null;frozen=true;state=label;reason=why;
  if(drop){checking=floor=pose=null;aligned=-1;first=true}
 }
 function close(){
  closed=true;actor=[...start];hold('Session ended','Reopen the room with a fresh grant.',true);
 }
 function allowed(now){
  if(closed)return false;
  try{
   if(Number.isFinite(now)&&now>=0&&now>=lastTime&&now<scope.untilMs&&same(current(),scope)){
    lastTime=now;return true;
   }
  }catch{}
  close();return false;
 }
 function output(now){
  allowed(now);
  return {state,reason,frozen,pos:closed?null:coords(actor),yaw:actor[2],pose:pose?.slice()??null,
   aligned:!!floor,maxErrorM:floor?.maxErrorM??null,area:area?.label??null,dwell:area?.dwell??false};
 }
 function realign(why){hold('Realign camera',why,true)}
 function tick(now){
  if(allowed(now)&&floor&&now-Math.max(aligned,lastCapture)>gapLimit)
   realign('Source stopped. Check the camera and measure again.');
  return output(now);
 }
 function begin(now){
  if(allowed(now)){
   hold('Checking the floor','Measure all four corners and independent check points.',true);
   checking=now;
  }
  return output(now);
 }
 function finish(sample,now){
  if(allowed(now)){
   try{
    need(checking!==null&&same(sample.grant,scope)&&same(geometry(sample.floor),geometry(scope.geometry))&&
     Number.isFinite(sample.measuredMs)&&sample.measuredMs>checking&&sample.measuredMs<=now&&
     now-sample.measuredMs<=gapLimit&&sample.independent===true,'Repeat the entire floor check.');
    floor=calibrateFloor(sample.floor);
    aligned=sample.measuredMs;checking=null;first=true;
    hold('Floor verified','Waiting for fresh contact and timing evidence.');
   }catch(e){realign(e.message)}
  }
  return output(now);
 }
 function zone(x,z,time){
  // UI hint only. No subscription, outbox or callback. Ignore the seam.
  const key=Math.abs(z-.8)<.06?null:z>.8?'Front aisle':'Desk side';
  if(!key){area=null;return}
  if(area?.key!==key)area={key,since:time,count:0};
  if(++area.count>=3&&time-area.since>=1800)area.label=key;
  area.dwell=time-area.since>=15000;
 }
 function frame(input,now){
  if(!allowed(now))return output(now);
  try{
   const {capturedMs:t,frameId:id,marks,result,yaw}=input;
   need(same(input.grant,scope),'Source changed. Recheck alignment.');
   need(Number.isSafeInteger(id)&&id>lastId&&Number.isFinite(t)&&t>lastCapture&&t>=0&&
    t<=now&&now-t<=lagLimit,'Late or repeated frame. Check the source.');
   const dt=t-Math.max(aligned,lastCapture);
   need(result?.capturedMs===t&&result?.frameId===id&&result?.session===scope.session,
     'Pose and source frame disagree.');
   if(floor)need(dt>0&&now-Math.max(aligned,lastCapture)<=gapLimit&&(!first||t>aligned)&&
    (first||id===lastId+1),'Frame gap. Recheck alignment.');
   lastCapture=t;lastId=id;
   if(floor){
    need(input.shift===false&&input.marksMs===t,'Check fixed landmarks.');
    floor.recheck(marks);
   }
   pose=null;
   if(input.actor!==scope.actor||input.live!==true||input.people!==1||input.overlap!==false||
      result?.landmarks?.length!==1||result?.worldLandmarks?.length!==1){
    if(floor)realign('A single authorized actor is required.');
    return output(now);
   }
   const body=rig.track(result,null,size[0]/size[1]);
   if(body?.pose?.every(Number.isFinite))pose=body.pose;
   if(!floor)return output(now);
   first=false;
   let position;
   try{
    need(pose&&!body.upper&&input.stance==='standing'&&input.surface==='flat'&&
      input.contacts?.length===2&&Number.isFinite(yaw)&&Math.abs(yaw)<=360,
      'Show both feet on the flat floor.');
    const a=supportedFoot(floor,input,0,size,blocks),b=supportedFoot(floor,input,1,size,blocks);
    need(distance(a.center,b.center)>=.06&&distance(a.center,b.center)<=.85&&
     [a.heel,a.toe].every(p=>[b.heel,b.toe].every(q=>distance(p,q)>.02)),'Foot contacts disagree.');
    position=mid(a.center,b.center);
    need(distance(position,coords(actor))<=Math.min(dt,100)*.003,'Step too large. Return to the last position.');
   }catch(e){
    hold('Contact uncertain',e.message);
    return output(now);
   }
   const next=[...position.map(n=>Math.round(n*1e6)),yaw];
   try{checkWalk(room,actor,next);checkPlacement(room,next)}
   catch{hold('Path blocked','The move or turn crosses a wall or furniture.');return output(now)}
   if(allowed(now)){
    actor=next;frozen=false;state='Registered';reason='Both feet verified. Movement follows the checked route.';
    zone(...position,t);
   }
  }catch(e){realign(e.message)}
  return output(now);
 }
 function manual(next,now){
  if(allowed(now)){
   const lost=state==='Realign camera';
   hold(lost?state:'Relative only',lost?reason:'Manual position. Recheck the floor before replay.',true);
   try{
    need(next?.length===3,'Choose a full position.');
    checkWalk(room,actor,next);checkPlacement(room,next);actor=[...next];
   }catch{reason='Manual move blocked by the room.'}
  }
  return output(now);
 }
 return Object.freeze({begin,finish,frame,tick,manual,recenter:now=>manual(start,now),close});
}
