// Pose inference is optional. No module requests or camera access on page load.
const vendor='https://cdn.jsdelivr.net/npm/@mediapipe/tasks-vision@0.10.14';
const model='https://storage.googleapis.com/mediapipe-models/pose_landmarker/pose_landmarker_lite/float16/1/pose_landmarker_lite.task';
// Pinch and Chat share a deployment on VP3. Other Cloud installs keep their own assets.
function poseSources(local){
 const base=new URL(import.meta.url),sources=[];
 if(base.protocol==='https:'&&['vp3.me','www.vp3.me'].includes(base.hostname)&&base.origin===location.origin)
  sources.push(['pinch',base.origin+'/pinch/vendor']);
 if(local)sources.push(['local',local]);
 sources.push(['public',null]);
 return sources;
}
// Module failures are cached by URL in the document. Retry only a failed
// import with a new URL. A stalled script must leave time for the fallback.
const importRetries=new Map();
async function runtime(dir,signal){
 const attempt=importRetries.get(dir)||0;
 let timer,cancel;
 try{
  return await Promise.race([
   import(dir+'/vision_bundle.mjs'+(attempt?'?vp3_retry='+attempt:'')),
   new Promise((_,reject)=>{
    cancel=()=>reject(new Error('MediaPipe import cancelled'));
    timer=setTimeout(cancel,8000);
    signal.addEventListener('abort',cancel,{once:true});
   })
  ]);
 }catch(error){
  if(!signal.aborted)importRetries.set(dir,attempt+1);
  throw error;
 }finally{
  clearTimeout(timer);
  signal.removeEventListener('abort',cancel);
 }
}
async function loadPose(local,signal,stage){
 const dir=local||vendor;
 const {FilesetResolver,PoseLandmarker}=await runtime(dir,signal);
 signal.throwIfAborted();
 stage('wasm');
 const wasm=await FilesetResolver.forVisionTasks(dir+'/wasm');
 signal.throwIfAborted();
 stage('model');
 return PoseLandmarker.createFromOptions(wasm,{
  baseOptions:{modelAssetPath:local?dir+'/pose_landmarker_lite.task':model,delegate:'CPU'},
  runningMode:'VIDEO',numPoses:2,minPoseDetectionConfidence:.55,
  minPosePresenceConfidence:.55,minTrackingConfidence:.55,outputSegmentationMasks:true
 });
}
// Preserve only a bounded, transient alpha plane. Never store camera frames.
export function bodyMask(mask){
 if(!mask?.width||!mask.height)return null;
 const {width:w,height:h}=mask,src=mask.getAsFloat32Array();
 const ratio=Math.min(1,384/Math.max(w,h)),width=Math.max(1,Math.round(w*ratio)),height=Math.max(1,Math.round(h*ratio));
 const canvas=document.createElement('canvas');canvas.width=width;canvas.height=height;
 const ctx=canvas.getContext('2d'),im=ctx.createImageData(width,height);
 for(let y=0;y<height;y++)for(let x=0;x<width;x++){
  const k=(y*width+x)*4;
  im.data[k]=84;im.data[k+1]=205;im.data[k+2]=255;
  im.data[k+3]=255*(src[Math.floor(y*h/height)*w+Math.floor(x*w/width)]-.37)/.23;
 }
 ctx.putImageData(im,0,0);return canvas;
}
export function bodyController({eyes,allowed,owner,agent,conversation,local,rig,onPose,onChange,signal}){
 let token=null,owned=null,waiting=false,lastMessage='',starting=0;
 let poseStage='off',poseSource='',poseFailure='';
 const say=text=>{lastMessage=text;onChange()};
 function camera(){
  const state=eyes()?.diagnostics?.()||{};
  return {starting:state.state==='starting',active:!!eyes()?.isActive?.()||state.startup?.state==='ready'||!!eyes()?.motionSource?.(),generation:state.capture_generation};
 }
 const getSource=()=>{
  if(signal.aborted||document.hidden||!allowed())return null;
  const src=eyes()?.motionSource?.(),c=src?.context;
  return src?.capture_id && c && c.owner_user_id===owner && c.agent_id===agent && c.conversation_id===conversation ?src:null;
 };
 function off(message='',stage='off'){
  poseStage=stage;
  const old=token;token=null;waiting=false;
  if(old){old.abort();onPose(null)}
  say(message);
 }
 async function toggleCamera(){
  const api=eyes(),s=camera();
  if(!api?.start||!api?.stop){say('Agent Eyes is unavailable in this Chat.');return}
  if(s.active||s.starting||starting){
   ++starting;owned=null;off();await api.stop();starting=0;onChange();return;
  }
  if(!allowed()||document.hidden){say('Return to live activity to start the camera.');return}
  const request=++starting;
  say('Starting camera…');
  try{
   const pending=api.start();owned=camera().generation;
   await pending;
   if(signal.aborted||request!==starting)return;
   if(!camera().active){
    const failure=api.diagnostics?.()?.startup?.failure;
    const detail={camera_denied:'Camera access denied. Check browser permissions.',camera_busy:'Close other camera apps and retry.',camera_not_found:'Connect a camera and retry.'};
    say(failure?.stage==='inference'&&failure.code==='stage_timeout'?'Camera opened but the first frame timed out. Start the camera again.':
     detail[failure?.code]||'Camera unavailable. Check Agent Eyes and retry.');
   }else say('');
  }catch{say('Camera unavailable. Check permission and retry.')}
  finally{if(starting===request)starting=0;onChange()}
 }
 async function toggle(){
  if(token){off();return}
  const src=getSource();
  poseSource='';poseFailure='';
  if(!src||!eyes()?.detectBodyFrame){
   poseStage='camera';
   say(starting||camera().starting?'Wait for camera startup, then turn on MediaPipe.':camera().active?'Keep this saved Chat active and in focus.':'Start the camera first.');return;
  }
  const session=token=new AbortController(),active=()=>token===session&&getSource()?.capture_id===src.capture_id;
  waiting=true;poseStage='runtime';say('Loading MediaPipe…');
  let tracker,timer,prev=null,previousTime=-1,good=0;
  const timeout=setTimeout(()=>{if(token===session){
   poseFailure=poseSource+' '+poseStage;
   off('MediaPipe timed out during '+poseStage+' loading. Retry tracking.','timeout');
  }},30000);
  session.signal.addEventListener('abort',()=>{
   clearTimeout(timeout);clearTimeout(timer);prev=null;tracker?.close();tracker=null;
  },{once:true});
  try{
   let pose;
   for(const [name,dir] of poseSources(local)){
    if(!active())break;
    poseSource=name;poseStage='runtime';
    say(name==='pinch'?'Loading MediaPipe from Pinch…':'Loading MediaPipe…');
    try{
     pose=await loadPose(dir,session.signal,step=>{poseStage=step;onChange()});
     break;
    }catch{
     if(token!==session)return;
     if(!poseFailure)poseFailure=name+' '+poseStage;
    }
   }
   if(!active()){pose?.close();if(token===session)off();return}
   if(!pose)throw Error('No usable pose model');
   tracker=pose;clearTimeout(timeout);waiting=false;poseStage='ready';say('Step into view');
  }catch{if(token===session)off('MediaPipe unavailable. Check the runtime and pose files, then retry.','failed');return}
  function missing(multiple){
   if(multiple||performance.now()-good>460){prev=null;onPose(null)}
   poseStage=multiple?'multiple':'ready';
   const msg=multiple?'One person at a time':'Step into view';
   if(lastMessage!==msg)say(msg);
  }
  function detect(video){
   if(!active())return null;
   if(video.currentTime===previousTime||video.readyState<2){
    if(performance.now()-good>600)missing(false);return true;
   }
   previousTime=video.currentTime;
   const aspect=video.videoWidth/video.videoHeight;
   if(!Number.isFinite(aspect)||aspect<=0)return null;
   const result=tracker.detectForVideo(video,performance.now());
   try{
    const mapped=rig.track(result,prev,aspect);
    if(!mapped){missing(result.landmarks?.length>1);return true}
    if(!active())return null;
    good=performance.now();
    const mask=bodyMask(result.segmentationMasks?.[0]);
    prev=onPose(mapped,mask,aspect);
    poseStage='tracking';
    const msg=mask?'Tracking':'Tracking · no mask';
    if(lastMessage!==msg)say(msg);
    return true;
   }finally{result.close?.()}
  }
  async function tick(){
   if(!active()){if(token===session)off();return}
   const start=performance.now();
   try{
    const ok=await eyes().detectBodyFrame(src.capture_id,session.signal,detect);
    if(token!==session)return;
    if(!ok||!active()){off();return}
    if(ok==='multiple')missing(true);
    timer=setTimeout(tick,Math.max(20,74-(performance.now()-start)));
   }catch{if(token===session)off('Tracking stopped. Check camera and retry.','frame_error')}
  }
  void tick();
 }
 function release(){
  off();
  const s=camera();
  if(owned!=null&&s.generation===owned&&(s.active||s.starting))void eyes()?.stop();
  owned=null;
 }
 window.addEventListener('vp3:agent-eyes-started',onChange,{signal});
 window.addEventListener('vp3:eyes-diagnostics-changed',onChange,{signal});
 window.addEventListener('vp3:agent-eyes-stopped',()=>{owned=null;off();queueMicrotask(onChange)},{signal});
 window.addEventListener('blur',()=>{if(token)off()},{signal});
 document.addEventListener('visibilitychange',()=>{if(document.hidden)release()},{signal});
 window.addEventListener('pagehide',release,{signal});
 signal.addEventListener('abort',release,{once:true});
 return {toggleCamera,toggle,off,release,tracking:()=>!!token,status:()=>({...camera(),busy:!!starting,waiting,enabled:!!token,message:lastMessage,poseStage,poseSource,poseFailure})};
}
