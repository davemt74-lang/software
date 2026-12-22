// The room is kept in the camera's original orientation. A view change must never
// change the mapping from a detected foot to a position on the floor.
const distance=(a,b)=>Math.hypot(a[0]-b[0],a[1]-b[1]);
const lerp=(p,q,t)=>[p[0]+(q[0]-p[0])*t,p[1]+(q[1]-p[1])*t];

export function footPosition(frame,camera){
 if(frame?.upper||frame?.soles?.length!==2)return null;
 if(!frame.soles.every(foot=>foot?.length===2&&foot.every(f=>Number.isFinite(f)&&f>=0&&f<=1)))return null;
 const [[x,y],[a,b]]=frame.soles;
 const u=(x+a)*.5,v=Math.max(y,b);
 if(!camera){
  // Demo rooms do not share the user's camera. Estimate relative movement only.
  const aspect=frame.aspect;
  if(!(aspect>.1&&aspect<10))return null;
  return [(u-.5)*3.4*aspect,(v-.8)*4.6];
 }
 const ray=camera.up.map((n,i)=>camera.right[i]*(u-.5)*camera.span[0]+n*(.5-v)*camera.span[1]-camera.back[i]);
 if(ray[1]>=-.055||!(camera.height>0))return null;
 const d=-camera.height/ray[1];
 if(!Number.isFinite(d)||d<.2||d>18)return null;
 return [ray[0]*d,ray[2]*d];
}

// Hold the root on partial detections. Do not integrate motion across a dropout
// or teleport the body through a gap between two patches of visible floor.
export function floorFollower({camera,allowed,project=true}){
 let anchor=null,place=null,smooth=null,last=0,stable=0,initial=project;
 function reset(absolute=false){anchor=smooth=place=null;last=stable=0;initial=absolute}
 function step(frame,pos,time){
  if(camera&&frame?.aspect&&Math.abs(frame.aspect*camera.span[1]/camera.span[0]-1)>.04){
   reset(false);return {pos,state:'orientation'}
  }
  const foot=footPosition(frame,camera);
  if(!foot){
   // Allow a brief occlusion in mid-stride. Hold still until both feet return.
   if(!anchor||time-last>360)reset(initial);
   return {pos,state:frame?.upper?'upper':'feet'}
  }
  // A delayed render is not evidence that the person left the camera.
  // Explicit loss resets immediately. A long stream gap needs a new stance.
  if(last&&time-last>2200)reset(initial);
  const dt=last?Math.min(190,Math.max(1,time-last)):65;last=time;
  if(!anchor){
   if(!smooth||distance(foot,smooth)>.17){smooth=foot;stable=1}
   else{smooth=lerp(smooth,foot,.36);stable++}
   if(stable<3)return {pos,state:'aligning'};
   anchor=smooth;place=initial&&camera?allowed(...anchor,.22)||pos:pos;
   initial=false;
   return {pos:place,state:'live'}
  }
  smooth=lerp(smooth,foot,1-Math.exp(-dt/98));
  const target=[place[0]+smooth[0]-anchor[0],place[1]+smooth[1]-anchor[1]];
  const delta=distance(target,pos);
  if(delta<.037)return {pos,state:'live'};
  // Even on a slow feed, request a step shorter than the continuity limit.
  const wanted=lerp(pos,target,Math.min(1,Math.min(.23,.00215*dt)/delta));
  const canStand=allowed(...wanted,.126);
  if(!canStand||distance(canStand,pos)>.34||distance(canStand,target)>delta+.003)return {pos,state:'edge'};
  if(distance(canStand,pos)<.006&&delta>.13)return {pos,state:'edge'};
  if(distance(pos,canStand)>.10&&!allowed(...lerp(pos,canStand,.5),.084))return {pos,state:'edge'};
  return {pos:canStand,state:'live'}
 }
 return {reset,step}
}

export function roomTracking({motion,signal,camera,allowed,initial,getPos,apply,clear,info}){
 let run=null,current=null,id=0,expiry=0,shared=false;
 const follow=floorFollower({camera,allowed,project:initial()});
 const messages={
  orientation:'Camera framing changed · map the room again',
  upper:'Upper body · show both feet to move',
  feet:'Pose active · bring both feet into view',
  aligning:'Stand still briefly to set your position',
  live:'Tracking · feet on the floor',
  edge:'At the edge of the mapped floor',
  multiple:'Tracking paused · one person at a time',
  no_pose:'Step into view with good lighting',
  framing:'Bring both shoulders into view',
  queued:'Waiting for the camera',
  stalled:'Camera paused · waiting for a new frame',
  waiting:'Waiting for a body in view',
  loading:'Starting MediaPipe on this device…'
 };
 function forget(keepPlace=false){
  clearTimeout(expiry);cancelAnimationFrame(id);id=0;current=null;
  if(!keepPlace)follow.reset();
  clear()
 }
 function stop(reason=''){
  if(!run)return;
  const r=run;run=null;forget();r.abort();info(false,reason,shared);shared=false
 }
 function recenter(){if(run){follow.reset();info(true,messages.aligning,shared)}}
 function start(){
  if(signal.aborted||run)return;
  const session=run=new AbortController();
  follow.reset(initial());shared=false;
  const active=()=>run===session&&!signal.aborted;
  let lastStatus=messages.loading,missing=messages.waiting,previous=0;
  const show=msg=>{lastStatus=msg;if(active())info(true,msg,shared)};
  show(messages.loading);
  function lost(key){previous=0;forget();show(messages[key]||missing)}
  function frame(next){
   if(!active())return;
   if(!next){lost();return}
   const time=performance.now(),delay=previous?time-previous:0;
   previous=time;missing=messages.waiting;current={...next,time};
   clearTimeout(expiry);
   // Clear a stale pose even if inference stalls. Retain the floor reference
   // across a short slow frame, but never after a missing or ambiguous pose.
   const ttl=Math.max(820,Math.min(1500,2.2*delay));
   expiry=setTimeout(()=>{if(active()){forget(true);show(missing)}},ttl);
   if(id)return;
   id=requestAnimationFrame(()=>{
    id=0;if(!active()||!current)return;
    const sample=current;current=null;
    const r=follow.step(sample,getPos(),sample.time);
    if(!apply(sample.pose,r.pos)){lost();return}
    show(messages[r.state])
   })
  }
  function status(s){
   if(!active())return;
   if(!s.enabled){stop(s.message||'Tracking stopped');return}
   if(s.waiting){show(s.message||messages.loading);return}
   if(s.reason==='multiple'){lost('multiple');return}
   if(s.reason==='no_pose'||s.reason==='framing'||s.reason==='queued'||s.reason==='stalled'){
    if(s.reason==='queued'||s.reason==='stalled')forget();
    missing=s.reason==='no_pose'&&s.message?.includes('light')?s.message:messages[s.reason];
    show(missing);return
   }
   if(s.poseStage!=='tracking')show(messages.waiting)
  }
  try{
   const owned=motion.connect({frame,status},session.signal);
   if(active()&&!owned){shared=true;show(lastStatus)}
  }catch{stop('Cannot start tracking. Check camera permission.')}
 }
 signal.addEventListener('abort',()=>stop(),{once:true});
 return {start,stop,recenter,active:()=>!!run}
}
