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
// Header checks are independent of camera permission and inference. They never
// request the public fallback, follow redirects or transfer video.
const poseFiles=['vision_bundle.mjs','pose_landmarker_lite.task',
 ...['internal','nosimd_internal'].flatMap(s=>['js','wasm'].map(ext=>'wasm/vision_wasm_'+s+'.'+ext))];
export async function checkCloudPose(base,signal){
 const root=new URL(base,location.href);
 if(root.origin!==location.origin||!/^https?:$/.test(root.protocol))return ['Cloud path unavailable'];
 const ctrl=new AbortController(),stop=()=>ctrl.abort();
 if(signal.aborted)return [];
 signal.addEventListener('abort',stop,{once:true});
 const timeout=setTimeout(stop,5000);
 try{
  return await Promise.all(poseFiles.map(async file=>{
   const types=file.endsWith('.wasm')?['application/wasm']:file.endsWith('.task')?['application/octet-stream']:['text/javascript','application/javascript'];
   try{
    const r=await fetch(root.href+'/'+file,{method:'HEAD',mode:'same-origin',redirect:'error',cache:'no-store',signal:ctrl.signal});
    const mime=(r.headers.get('content-type')||'').split(';')[0].trim().toLowerCase();
    const issue=r.status!==200?'HTTP '+r.status:r.headers.get('content-length')==='0'?'empty':
     !types.includes(mime)?'expected '+types[0]+', got '+(mime||'no type'):'';
    if(!mime&&file.endsWith('.task')&&r.status===200&&Number(r.headers.get('content-length'))>0)
     return file+' · model present, content type missing';
    return issue?file+' · '+issue:'';
   }catch{return file+(ctrl.signal.aborted?' · timed out':' · unreachable')}
  }));
 }finally{clearTimeout(timeout);signal.removeEventListener('abort',stop)}
}
// Give a stalled model its own deadline. A late tracker cannot claim a
// different session or leak a WASM instance after cancellation.
async function trySource(dir,parent,stage,pair=false){
 const child=new AbortController(),stop=()=>child.abort();
 parent.addEventListener('abort',stop,{once:true});
 const timer=setTimeout(stop,12000);
 // Once tracking is explicitly enabled, let same-origin model download
 // overlap module evaluation. Preserve the usual loader and fallback rules.
 let hint;
 if(dir&&document.head&&new URL(dir,location.href).origin===location.origin){
  hint=document.createElement('link');hint.rel='preload';hint.as='fetch';
  hint.crossOrigin='anonymous';hint.href=dir+'/pose_landmarker_lite.task';document.head.append(hint);
 }
 try{
  return await Promise.race([
   loadPose(dir,child.signal,stage,pair).then(pose=>{
    if(child.signal.aborted){pose.close();child.signal.throwIfAborted()}
    return pose;
   }),
   new Promise((_,reject)=>child.signal.addEventListener('abort',()=>reject(child.signal.reason),{once:true}))
  ]);
 }finally{hint?.remove();clearTimeout(timer);parent.removeEventListener('abort',stop)}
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
// Keep the same runtime, deadline and CPU path. A third candidate is a
// bystander signal only. No segmentation or remote model fallback in a pair.
export function openPairPose(signal){
 const base=new URL('../assets/mediapipe',import.meta.url);
 if(base.origin!==location.origin||!isSecureContext)throw Error('A secure local pose runtime is required.');
 signal.throwIfAborted();
 return trySource(base.href,signal,()=>{},true);
}
async function loadPose(local,signal,stage,pair){
 const dir=local||vendor;
 const {FilesetResolver,PoseLandmarker}=await runtime(dir,signal);
 signal.throwIfAborted();
 stage('wasm');
 const wasm=await FilesetResolver.forVisionTasks(dir+'/wasm');
 signal.throwIfAborted();
 stage('model');
 return PoseLandmarker.createFromOptions(wasm,{
  baseOptions:{modelAssetPath:local?dir+'/pose_landmarker_lite.task':model,delegate:'CPU'},
  runningMode:'VIDEO',numPoses:pair?3:2,minPoseDetectionConfidence:.55,
  minPosePresenceConfidence:.55,minTrackingConfidence:.55,outputSegmentationMasks:!pair
 });
}
// Preserve only a bounded, transient alpha plane. Never store camera frames.
export function bodyMask(mask,cache={},limit=384){
 if(!mask?.width||!mask.height)return null;
 const {width:w,height:h}=mask,src=mask.getAsFloat32Array();
 const ratio=Math.min(1,limit/Math.max(w,h)),width=Math.max(1,Math.round(w*ratio)),height=Math.max(1,Math.round(h*ratio));
 const canvas=cache.canvas??=document.createElement('canvas');
 const ctx=canvas.getContext('2d');
 if(!cache.image||canvas.width!==width||canvas.height!==height){
  canvas.width=width;canvas.height=height;cache.image=ctx.createImageData(width,height);
 }
 const im=cache.image;
 for(let y=0;y<height;y++)for(let x=0;x<width;x++){
  const k=(y*width+x)*4;
  im.data[k]=84;im.data[k+1]=205;im.data[k+2]=255;
  im.data[k+3]=255*(src[Math.floor(y*h/height)*w+Math.floor(x*w/width)]-.37)/.23;
 }
 ctx.putImageData(im,0,0);return canvas;
}
export function bodyController({eyes,allowed,owner,agent,conversation,local,rig,onPose,onChange,signal,paintFrame,maskVisible=()=>true}){
 const primary=poseSources(local).find(([name])=>name==='pinch')?.[1];
 let check=null,health='Not checked',issues=[],pinchHealth=primary?'Not checked':'',pinchIssues=[];
 async function verify(manual=true){
  if(signal.aborted||!local)return;
  if(check)return check;
  // The manual test should inspect the first source. Avoid retrying an
  // unavailable primary during automatic Cloud fallback.
  const inspectPinch=!!primary&&manual;
  if(inspectPinch){pinchHealth='Checking…';pinchIssues=[]}
  check=Promise.all([checkCloudPose(local,signal),inspectPinch?checkCloudPose(primary,signal):null]);
  health='Checking…';issues=[];onChange();
  try{
   const [rows,pinch]=await check;
   if(signal.aborted)return;
   if(pinch){
    pinchIssues=pinch.filter(Boolean);
    pinchHealth=(pinch.length-pinchIssues.length)+'/6 file headers OK';
   }
   issues=rows.filter(Boolean);
   health=(rows.length-issues.length)+'/6 file headers OK';
  }catch{health='Check unavailable';if(inspectPinch)pinchHealth='Check unavailable'}
  finally{check=null;if(!signal.aborted)onChange()}
 }
 let token=null,owned=null,waiting=false,lastMessage='',starting=0;
 let poseStage='off',poseSource='',poseFailure='';
 // Retain only counters, timings and fixed codes for the latest explicit
 // attempt. No camera data or landmarks belong in a diagnostic report.
 let attempt=null;
 let latencies=[],lastCaptureAt=0,lastPainted=0;
 let handTask=null,handScope=null;
 function closeHands(){
  handScope?.abort();handScope=null;handTask?.close();handTask=null;
 }
 async function toggleHands(){
  if(handScope){closeHands();onChange();return}
  const pose=getSource(),owned=token;
  if(!pose?.pose_only||!owned||waiting)return;
  const scope=handScope=new AbortController();
  onChange();
  try{
   const {openHands}=await import('./ddd-hands-r7.js?v=1');
   scope.signal.throwIfAborted();
   const task=await openHands(scope.signal);
   if(owned!==token||scope.signal.aborted||getSource()?.capture_id!==pose.capture_id){task.close();return}
   handTask=task;onChange();
  }catch{
   if(scope!==handScope)return;
   closeHands();say('Hand pack unavailable. Body tracking is still active.');
  }
 }
 const metrics=()=>{
  if(!attempt)return null;
  const values=latencies.slice().sort((a,b)=>a-b);
  return {...attempt,source:poseSource,stage:poseStage,
    frameP95:values.length?values[Math.ceil(.95*values.length)-1]:0};
 };
 function painted(cpu){
  if(!token||!lastCaptureAt||!attempt.mapped)return;
  const age=Math.max(0,Math.round(performance.now()-lastCaptureAt));
  attempt.display++;attempt.cpu=cpu;
  if(lastPainted!==attempt.mapped){
   lastPainted=attempt.mapped;attempt.distinctDisplays++;latencies.push(age);
   if(latencies.length>120)latencies.shift();
  }
 }
 const say=text=>{lastMessage=text;onChange()};
 function camera(){
  const state=eyes()?.diagnostics?.()||{},poseOnly=!!eyes()?.isPoseCamera?.(signal);
  return {poseOnly,starting:state.state==='starting',active:poseOnly||!!eyes()?.isActive?.()||state.startup?.state==='ready'||!!eyes()?.motionSource?.(),
   generation:state.capture_generation,cameraStage:state.startup?.stage,cameraMs:state.startup?.elapsed_ms};
 }
 const getSource=()=>{
  if(signal.aborted||document.hidden||!allowed())return null;
  const src=eyes()?.poseSource?.(signal)||eyes()?.motionSource?.(),c=src?.context;
  return src?.capture_id && c && c.owner_user_id===owner && c.agent_id===agent && c.conversation_id===conversation ?src:null;
 };
 function off(message='',stage='off',reason='stopped'){
  poseStage=stage;
  closeHands();
  const old=token;token=null;waiting=false;
  if(old){
   attempt.ended=stage==='off'?reason:stage;
   old.abort();onPose(null);
  }
  say(message);
 }
 async function toggleCamera(){
  const api=eyes(),s=camera();
  if(!api?.start||!api?.stop){say('Agent Eyes is unavailable in this Chat.');return}
  if(s.active||s.starting||starting){
   ++starting;owned=null;off('','off','camera_stopped');await api.stop();starting=0;onChange();return;
  }
  if(!allowed()||document.hidden){say('Return to live activity to start the camera.');return}
  if(!window.isSecureContext){say('Open Chat over HTTPS to start the camera.');return}
  const request=++starting;
  say('Starting camera…');
  try{
   const pending=api.start('ddd');owned=camera().generation;
   await pending;
   if(signal.aborted||request!==starting)return;
   if(!camera().active){
    const failure=api.diagnostics?.()?.startup?.failure;
    const detail={camera_denied:'Camera access denied. Check browser permissions.',camera_busy:'Close other camera apps and retry.',camera_not_found:'Connect a camera and retry.'};
    say(failure?.stage==='inference'&&failure.code==='stage_timeout'?'Camera opened but the first frame timed out. Start the camera again.':
     detail[failure?.code]||'Camera unavailable. Check Agent Eyes and retry.');
   }else say('');
  }catch(err){
   if(request!==starting||signal.aborted)return;
   say(({NotAllowedError:'Camera access denied. Allow this site in browser and Windows camera settings.',
    NotFoundError:'Connect a camera and retry.',NotReadableError:'Close other camera apps and retry.',
    SecurityError:'Use HTTPS and enable camera access.'})[err?.name]||'Camera unavailable. Check permission and retry.')
  }
  finally{if(starting===request)starting=0;onChange()}
 }
 async function toggle(sameOriginOnly=false){
  if(token){off();return}
  const src=getSource();
  if(!src||!eyes()?.detectBodyFrame){
   poseStage='camera';
   say(starting||camera().starting?'Wait for camera startup, then turn on MediaPipe.':camera().active?'Keep this saved Chat active and in focus.':'Start the camera first.');return;
  }
  poseSource='';poseFailure='';
  const began=performance.now();
  latencies=[];lastCaptureAt=lastPainted=0;
  attempt={display:0,distinctDisplays:0,dropped:0,stale:0,frames:0,mapped:0,anchors:0,peak:0,sparse:0,queueMs:0,computeMs:0,scaled:0,empty:0,partial:0,multiple:0,upper:0,recovery:false,loadMs:null,firstMs:null,reason:'loading',ended:''};
  const session=token=new AbortController(),active=()=>token===session&&getSource()?.capture_id===src.capture_id;
  waiting=true;poseStage='runtime';say('Loading MediaPipe…');
  // The retry uses the same authorized stream, WASM instance and model.
  // Never send a frame or lower the rig's landmark validity requirements.
  let misses=0,adjusting=false,adjusted=false,buffer;
  let slow=0,fast=0,reduce=false,queuedAt=0;
  const target=matchMedia('(pointer: coarse)').matches?20:30;
  const maskCache={};
  let tracker,timer,watch,prev=null,previousTime=-1,good=0,lastFrame=0;
  const timeout=setTimeout(()=>{if(token===session){
   poseFailure=poseSource+' '+poseStage;
   off('MediaPipe timed out during '+poseStage+' loading. Retry tracking.','timeout');
  }},37000);
  session.signal.addEventListener('abort',()=>{
   clearTimeout(timeout);clearTimeout(timer);clearTimeout(watch);prev=null;
   if(buffer)buffer.width=buffer.height=0;
   if(maskCache.canvas)maskCache.canvas.width=maskCache.canvas.height=0;
   maskCache.image=null;
   if(!adjusting)tracker?.close();tracker=null;
  },{once:true});
  try{
   let pose;
   for(const [name,dir] of poseSources(local)){
    if((sameOriginOnly||src.pose_only)&&(!dir||new URL(dir,location.href).origin!==location.origin))continue;
    if(!active())break;
    poseSource=name;poseStage='runtime';
    if(name==="local")void verify(false);
    say(name==='pinch'?'Loading MediaPipe from Pinch…':'Loading MediaPipe…');
    try{
     pose=await trySource(dir,session.signal,step=>{if(token===session){poseStage=step;onChange()}});
     break;
    }catch{
     if(token!==session)return;
     if(!poseFailure)poseFailure=name+' '+poseStage;
    }
   }
   if(!active()){pose?.close();if(token===session)lostSource();return}
   if(!pose)throw Error('No usable pose model');
   tracker=pose;clearTimeout(timeout);waiting=false;poseStage='ready';
   lastFrame=performance.now();attempt.loadMs=Math.round(lastFrame-began);attempt.reason='first_frame';
   say('Model ready. Waiting for a camera frame…');
  }catch{if(token===session)off('MediaPipe unavailable. Check the runtime and pose files, then retry.','failed');return}
  function lostSource(){
   off('Camera feed unavailable. Check the active Chat and restart tracking.','off','source_lost');
  }
  function missing(reason){
   // Never reuse the previous person's joints after a failed solve.
   if(prev){prev=null;lastCaptureAt=0;onPose(null)}
   poseStage=reason==='multiple'?'multiple':'ready';
   attempt.reason=reason;
   const msg={
    multiple:'One person at a time',
    no_pose:attempt.light==='dark'?'No person detected. Add light in front of you or check for a covered lens.':
     attempt.recovery?'No person detected. Check the Agent Eyes preview and center your head and shoulders.':
     'No person detected. Face the camera and step back into good light.',
    framing:'Move back until both shoulders and hips are in view.',
    stalled:'No fresh camera frames. Check the camera preview or restart the camera.',
    queued:'Waiting for camera processing. Restart the camera if this continues.'
   }[reason];
   if(lastMessage!==msg)say(msg);
  }
  function detect(video){
   if(!active())return null;
   const aspect=video.videoWidth/video.videoHeight;
   if(video.currentTime===previousTime||video.readyState<2||!Number.isFinite(aspect)||aspect<=0){
    if(performance.now()-lastFrame>1500)missing('stalled');
    return true;
   }
   if(previousTime>=0&&src.frame_rate>0){
    const skipped=Math.round((video.currentTime-previousTime)*Math.min(src.frame_rate,120))-1;
    if(skipped>0)attempt.dropped+=skipped;
   }
   previousTime=video.currentTime;
   lastFrame=performance.now();
   if(lastFrame-queuedAt>240){attempt.stale++;missing('queued');return true}
   attempt.samplingMs=Math.max(1,Math.round(lastFrame-began-attempt.loadMs));
   attempt.width=video.videoWidth;attempt.height=video.videoHeight;
   // Use a fresh, bounded 2D copy on recovery. Some browser video textures
   // give the detector an empty plane even though the preview is playing.
   let input=video;
   attempt.queueMs+=Math.round(Math.max(0,lastFrame-queuedAt));
   if(attempt.recovery||reduce||Math.max(video.videoWidth,video.videoHeight)>960){
    try{
     buffer??=document.createElement('canvas');
     const ratio=Math.min(1,(reduce?480:720)/Math.max(video.videoWidth,video.videoHeight));
     const w=Math.max(1,Math.round(video.videoWidth*ratio)),h=Math.max(1,Math.round(video.videoHeight*ratio));
     if(buffer.width!==w||buffer.height!==h){buffer.width=w;buffer.height=h}
     const ctx=buffer.getContext('2d',{willReadFrequently:true});
     ctx.drawImage(video,0,0,w,h);
     if(attempt.frames%10===6||!attempt.light){
      const pixels=ctx.getImageData(0,0,w,h).data;
      let sum=0,n=0;
      for(let i=0;i<pixels.length;i+=4*131){sum+=pixels[i]+pixels[i+1]+pixels[i+2];n++}
      attempt.light=sum/n<90?'dark':sum/n>705?'bright':'normal';
     }
     input=buffer;if(ratio<1)attempt.scaled++;
    }catch{ /* Keep the original input on browsers without canvas readback. */ }
   }
   const result=tracker.detectForVideo(input,queuedAt);
   try{
    attempt.frames++;
    if(performance.now()-queuedAt>240){attempt.stale++;missing('stalled');return true}
    if(active()&&(result.landmarks?.length||0)<=1)paintFrame?.(video);
    const mapped=rig.track(result,prev,aspect);
    if(!mapped){
     const count=result.landmarks?.length||0;
     misses=count?0:misses+1;
     if(count>1)attempt.multiple++;else if(count)attempt.partial++;else attempt.empty++;
     missing(count>1?'multiple':count?'framing':'no_pose');return true;
    }
    misses=0;
    if(!active())return null;
    if(handTask){
     try{
      // Serial, same image and capture time. Never queue a second hand task.
      const hands=reduce?null:handTask.detectForVideo(input,queuedAt);
      mapped.pose=rig.fingers(mapped.pose,result.landmarks[0],hands,aspect);
     }catch{closeHands();onChange()}
    }
    if(!active())return null;
    good=performance.now();
    if(good-queuedAt>240){attempt.stale++;missing('stalled');return true}
    lastCaptureAt=queuedAt;
    const mask=maskVisible()?bodyMask(result.segmentationMasks?.[0],maskCache,reduce?256:384):null;
    prev=onPose(mapped,mask,aspect);
    attempt.firstMs??=Math.round(good-began);
    attempt.mapped++;attempt.anchors=mapped.pairs.length;attempt.reason='tracking';
    attempt.peak=Math.max(attempt.peak,attempt.anchors);
    if(attempt.anchors<=2)attempt.sparse++;
    poseStage='tracking';
    if(mapped.upper)attempt.upper++;
    const msg=attempt.anchors<=2?'Shoulders only · bring both elbows into view or step back':mapped.upper?'Tracking upper body · step back to include hips and legs':mask?'Tracking':'Tracking · no mask';
    if(lastMessage!==msg)say(msg);
    return true;
   }finally{
    result.close?.();
    const ms=performance.now()-lastFrame;
    attempt.computeMs+=Math.round(ms);
    // Never pile up frames. Adapt the next input after sustained slow
    // inference. Keep full precision for reacquisition on missing poses.
    slow=ms>105?slow+1:0;fast=ms<60?fast+1:0;
    if(misses>=3){reduce=false;slow=0}
    else if(slow>=3)reduce=true;
    else if(fast>=20)reduce=false;
   }
  }
  async function tick(){
   if(!active()){if(token===session)lostSource();return}
   const start=performance.now();
   try{
    // A blocked shared inference queue may never call detect(). Surface that
    // separately from a working model which found nobody in a fresh frame.
    watch=setTimeout(()=>{if(token===session)missing('queued')},3000);
    queuedAt=performance.now();
    const ok=await eyes().detectBodyFrame(src.capture_id,session.signal,detect);
    clearTimeout(watch);
    if(token!==session)return;
    if(!ok||!active()){lostSource();return}
    if(ok==='multiple'){misses=0;missing('multiple')}
    if(misses>=6&&!adjusted){
     adjusted=true;attempt.recovery=true;
     const current=tracker;
     if(current.setOptions){
      adjusting=true;
      try{
       await current.setOptions({minPoseDetectionConfidence:.35,minPosePresenceConfidence:.4});
      }catch{ /* The canvas input still works with the original thresholds. */ }
      finally{adjusting=false;if(token!==session)current.close()}
      if(token!==session)return;
     }
    }
    // One solve at a time. Slow CPUs trade detail and rate for headroom.
    const interval=reduce?84:1000/Math.max(5,Math.min(target,src.frame_rate||target));
    timer=setTimeout(tick,Math.max(6,interval-(performance.now()-start)));
   }catch{if(token===session)off('Tracking stopped. Check camera and retry.','frame_error')}
  }
  void tick();
 }
 function release(){
  off('','off',document.hidden?'hidden':'released');
  const s=camera();
  if(s.poseOnly||(owned!=null&&s.generation===owned&&(s.active||s.starting)))void eyes()?.stop();
  owned=null;
 }
 window.addEventListener('vp3:agent-eyes-started',onChange,{signal});
 window.addEventListener('vp3:eyes-diagnostics-changed',onChange,{signal});
 window.addEventListener('vp3:agent-eyes-stopped',()=>{owned=null;off('','off','camera_stopped');queueMicrotask(onChange)},{signal});
 window.addEventListener('blur',()=>{if(token)off('Tracking paused. Turn MediaPipe on again when this window is active.','off','blur')},{signal});
 document.addEventListener('visibilitychange',()=>{if(document.hidden)release()},{signal});
 window.addEventListener('pagehide',release,{signal});
 signal.addEventListener('abort',release,{once:true});
 return {verify,toggleCamera,toggle,off,release,metrics,painted,toggleHands,tracking:()=>!!token,status:()=>({...camera(),handMode:handTask?'On':handScope?'Cancel':'Off',reason:attempt?.reason,health,issues,pinchHealth,pinchIssues,checking:!!check,busy:!!starting,waiting,enabled:!!token,message:lastMessage,poseStage,poseSource,poseFailure})};
}
