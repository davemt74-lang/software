// Load only after the owner selects local face motion on an existing selfie.
// Raw frames, scores, baselines and prompts stay inside the lens lease.
import {faceControls} from './ddd-gnm-r7.js?v=1';
const modelPin='64184e229b263107bc2b804c6625db1341ff2bb731874b0bcc2fe6544e0bc9ff';
const clamp=x=>Math.min(1,Math.max(0,x));
const same=(a,b)=>!!a&&!!b&&['owner_user_id','agent_id','conversation_id'].every(k=>a[k]===b[k]);
export async function faceTasks(signal){
 const dir=new URL('../assets/mediapipe/',import.meta.url);
 if(dir.origin!==location.origin||!isSecureContext)throw Error();
 const url=new URL('face_landmarker.task',dir);
 const response=await fetch(url,{signal,mode:'same-origin',credentials:'omit',redirect:'error'});
 if(!response.ok||Number(response.headers.get('Content-Length'))>3758596)throw Error();
 const bytes=new Uint8Array(await response.arrayBuffer());
 const hash=Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256',bytes)),n=>n.toString(16).padStart(2,'0')).join('');
 if(bytes.length!==3758596||hash!==modelPin)throw Error();
 signal.throwIfAborted();
 const {FaceLandmarker, FaceDetector, FilesetResolver}=await import(new URL('vision_bundle.mjs',dir));
 const files=await FilesetResolver.forVisionTasks(new URL('wasm',dir).href);
 const base=modelAssetBuffer=>({baseOptions:{modelAssetBuffer,delegate:'CPU'},runningMode:'VIDEO'});
 // First stored ZIP member in the exact pinned archive is face_detector.tflite.
 // Use a separate detector each frame, independent of the tracking ROI.
 let detector,tracker;
 const close=()=>{
  signal.removeEventListener('abort',close);
  const active=[tracker,detector];tracker=detector=null;
  for(const task of active){try{task?.close()}catch{}}
 };
 try{
  signal.throwIfAborted();
  signal.addEventListener('abort',close,{once:true});
  detector=await FaceDetector.createFromOptions(files,{...base(bytes.slice(52,52+229746)),minDetectionConfidence:.42});
  signal.throwIfAborted();
  tracker=await FaceLandmarker.createFromOptions(files,{...base(bytes),numFaces:2,outputFaceBlendshapes:true,
    minFaceDetectionConfidence:.65,minFacePresenceConfidence:.65,minTrackingConfidence:.65});
  signal.throwIfAborted();
  return {close,read(input,t){
   const faces=detector.detectForVideo(input,t).detections;
   if(faces?.length!==1||!(faces[0].categories[0]?.score>=.68))return null;
   const frame=tracker.detectForVideo(input,t);
   if(frame.faceLandmarks?.length!==1)return null;
   const scores=faceControls(frame),p=frame.faceLandmarks[0],box=faces[0].boundingBox;
   const centre=p[1],span=Math.hypot(p[234].x-p[454].x,p[234].y-p[454].y);
   const x=centre.x*(input.displayWidth??input.width),y=centre.y*(input.displayHeight??input.height);
   if(![span,x,y].every(Number.isFinite)||span<.14||x<box.originX||x>box.originX+box.width||
      y<box.originY||y>box.originY+box.height||[10,152,234,454].some(i=>!(p[i].x>.01&&p[i].x<.99&&p[i].y>.01&&p[i].y<.99)))return null;
   return {scores,x:centre.x,y:centre.y,span};
  }};
 }catch(error){close();throw error}
}

// An isolated, write-only consumer of a focused live turn. No callbacks to a
// server, permission store, transcript, diagnostics bus, memory or chat history.
export function checkIns({offer,now=()=>performance.now()}){
 let enabled=false,baseline=null,pending=null,last=0,cooldown=0,quietAfter=0;
 function clear(){pending=null;offer(false)}
 function reset(){clear();baseline=null}
 function allow(value){reset();enabled=value===true}
 function present(id,spoken=false){
  if(!Number.isSafeInteger(id)||id<=last)return;
  last=id;clear();
  const at=now();
  // A verified spoken turn starts with a quiet interval and a new baseline.
  if(enabled&&spoken&&at>=cooldown){
   quietAfter=at+350;baseline=null;pending={start:at,base:null,since:null,shown:false};return;
  }
  if(enabled&&baseline?.count>=4&&at-baseline.at<220&&at>=cooldown&&at>=quietAfter)
   pending={start:at,base:baseline.level,since:null,shown:false};
 }
 function busy(){quietAfter=now()+350;reset()}
 function expire(){
  const t=now();
  if(pending&&(t-pending.start>=5000||t-pending.start<0||(baseline&&t-baseline.at>240)))clear();
 }
 function observe(scores,at){
  expire();
  if(!enabled)return;
  if(!(now()-at>=0&&now()-at<220)||scores.jaw_drop>.15||scores.lip_funneler_lt>.15||
     scores.eyes_closed_l>.48||scores.eyes_closed_r>.48||scores.lid_tightener_l>.4||scores.lid_tightener_r>.4){
   busy();return;
  }
  if(at<quietAfter)return;
  const level=(scores.inner_brow_raiser_l+scores.inner_brow_raiser_r+scores.outer_brow_raiser_l+scores.outer_brow_raiser_r)/4;
  if(!Number.isFinite(level)||baseline&&(at<=baseline.at||at-baseline.at>240)){reset();return}
  if(!baseline)baseline={level,count:0};
  baseline.level=.85*baseline.level+.15*level;baseline.count++;baseline.at=at;
  if(!pending||pending.shown||at<pending.start)return;
  if(pending.base===null){if(baseline.count>=4)pending.base=baseline.level;return}
  if(Math.abs(level-pending.base)<.23){pending.since=null;return}
  pending.since??=at;
  if(at-pending.since>=380&&at-pending.start<4200){
   pending.shown=true;cooldown=now()+20000;offer(true);
  }
 }
 return {allow,reset,busy,present,expire,observe,clear};
}

// Speech is driven by PCM amplitude at the player playhead. Do not reroute
// existing audio, use transcript time, or sample an unrelated media element.
export function amplitude(pcm,rate,time){
 if(!Number.isFinite(time)||time<0||!Number.isFinite(rate)||rate<8000)return 0;
 const i=Math.floor(rate*time),end=Math.min(pcm.length,i+Math.floor(rate*.025));
 let sum=0;
 for(let j=i;j<end;j++)sum+=pcm[j]*pcm[j];
 return end>i?clamp((Math.sqrt(sum/(end-i))-.008)*5):0;
}
function draw(canvas,jaw,brow=0,blink=0,side=0){
 const c=canvas.getContext('2d',{willReadFrequently:true});
 c.clearRect(0,0,120,120);c.lineWidth=5;c.lineCap='round';
 c.strokeStyle=canvas.dataset.you!==undefined?'#8bead1':'#8fd5ff';
 const oval=(x,y,w,h)=>{c.beginPath();c.ellipse(x,y,w,h,0,0,Math.PI*2);c.stroke()};
 oval(60,60,44,51);
 for(const x of [43,77]){
  oval(x,48,4,Math.max(.1,6-6*blink));oval(x,34-9*brow,8,.3);
 }
 oval(60+side*6,78,15,Math.max(.2,jaw*15));
}

// Keep one closeable snapshot for both checks. Copying the live video into a
// canvas on every tick can retain hundreds of MB of native backing surfaces.
export function faceInputSize(width,height){
 if(!Number.isInteger(width)||!Number.isInteger(height)||Math.min(width,height)<96)return null;
 const scale=Math.min(1,640/Math.max(width,height),Math.sqrt((640*480)/(width*height)));
 const w=Math.floor(width*scale),h=Math.floor(height*scale);
 return Math.min(w,h)<96?null:[w,h];
}

export async function attach(options){
 const tasks=await faceTasks(options.signal);
 try{
  if(!options.valid()||options.signal.aborted)throw Error();
  return bindMotion(options,tasks);
 }catch(error){tasks.close();throw error}
}

function bindMotion({signal,video,dialog,valid,context,stop},tasks){
 const card=document.createElement('section');
 card.className='vp3-avatar-pair';
 card.innerHTML='<div><figure><canvas data-you width="120" height="120"></canvas><figcaption>You</figcaption></figure><figure><canvas data-agent width="120" height="120"></canvas><figcaption>Agent</figcaption></figure></div>'+
  '<span role="status">Center one face</span><button type="button" data-calibrate disabled>Mirror my face</button>'+
  '<label hidden><input type="checkbox"> Offer local check-ins</label><small>Only on this device. Approximate lip sync. Nothing is sent.</small>'+
  '<div hidden data-offer><button type="button" data-explain>Explain that step?</button><button type="button" data-dismiss>Dismiss</button></div>';
 const q=s=>card.querySelector(s),you=q('[data-you]'),agent=q('[data-agent]'),prompt=q('[data-offer]'),label=q('label'),status=q('span'),calibrate=q('[data-calibrate]');
 const cues=checkIns({offer:on=>{prompt.hidden=!on}});
 let nextAt=0,workMs=18,sizeMisses=0,rgba=null,copySupported=true;
 const copyOptions={format:'RGBA'};
 const options={signal};let locked=false,face=null,neutral=0,lastAt=0,seen=0,frame,raf,playback=null,highest=0,activity=0,epoch=0,micRevision=null,permission=0;
 const alive=()=>!signal.aborted&&valid()&&!document.hidden&&document.hasFocus();
 function reset(){
  cues.allow(false);q('input').checked=false;label.hidden=true;
  locked=false;face=null;seen=0;playback=null;epoch++;
  status.textContent='Center one face';calibrate.hidden=false;calibrate.disabled=true;draw(you,0);draw(agent,0);
 }
 function miss(){if(locked||seen)reset()}
 async function read(time,metadata){
  if(!alive()){stop();return}
  const t=metadata?.captureTime??metadata?.presentationTime??time;
  const age=performance.now()-t;
  if(age>220||age< -20||!Number.isFinite(t)||video.readyState<2||!video.videoWidth||t<=lastAt){miss();return}
  if(t<nextAt)return;
  const size=faceInputSize(video.videoWidth,video.videoHeight);
  if(!size){stop('Camera stopped. Unsupported camera dimensions.');return}
  const [w,h]=size,started=performance.now();
  let input,next,pixels;
  try{
   if(w===video.videoWidth&&h===video.videoHeight&&typeof VideoFrame==='function'){
    try{input=new VideoFrame(video)}catch{} // Some browsers only support bitmap capture.
   }
   if(!input)input=await createImageBitmap(video,{resizeWidth:w,resizeHeight:h,resizeQuality:'low'});
   if(!alive())return;
   if((input.displayWidth??input.width)!==w||(input.displayHeight??input.height)!==h){
    miss();
    if(++sizeMisses>=3)stop('Camera stopped. This browser could not resize the video for face motion.');
    return;
   }
   sizeMisses=0;
   if(performance.now()-t>220){miss();return}
   // Two independent tasks can each retain a texture pool when they upload
   // native video directly. Reuse a single CPU buffer and erase it on exit.
   let source=input;
   if(copySupported&&input.copyTo&&input.allocationSize&&input.visibleRect?.width===w&&
      input.visibleRect.height===h&&!input.rotation&&!input.flip){
    try{
     if(input.allocationSize(copyOptions)!==w*h*4)throw Error();
     if(rgba?.width!==w||rgba.height!==h)rgba=new ImageData(w,h);
     pixels=rgba;
     const layout=await input.copyTo(pixels.data,copyOptions);
     if(layout.length!==1||layout[0].offset!==0||layout[0].stride!==w*4)throw Error();
     source=pixels;
    }catch{copySupported=false;rgba=null}
   }
   if(!alive())return;
   if(performance.now()-t>220){miss();return}
   next=tasks.read(source,t);
  }finally{
   pixels?.data.fill(0);
   input?.close();
  }
  // Leave time for the UI and speech. Never queue a second acquisition.
  workMs=.8*workMs+.2*(performance.now()-started);
  nextAt=t+Math.max(28,Math.min(66,workMs*1.55));
  if(!alive()||!next||performance.now()-t>220){miss();return}
  if(face&&(t-lastAt>240||Math.hypot(face.x-next.x,face.y-next.y)>.28*face.span||Math.abs(face.span-next.span)>.26*face.span)){
   reset();return;
  }
  face=next;lastAt=t;
  const s=next.scores;
  if(!locked){
   if(seen<3&&++seen===3){calibrate.disabled=false;status.textContent='Relax your face to set neutral'}
   return;
  }
  draw(you,clamp((s.jaw_drop-neutral)*1.6),s.inner_brow_raiser_l,Math.max(s.eyes_closed_l,s.eyes_closed_r),s.mouth_right-s.mouth_left);
  if(playback||performance.now()<activity)cues.busy();else cues.observe(s,t);
 }
 const next=()=>{
  if(!alive()){stop();return}
  frame=video.requestVideoFrameCallback(async(time,metadata)=>{
   try{
    await read(time,metadata);
    if(!signal.aborted)next();
   }catch{stop()}
  });
 };
 function paint(){
  if(!alive()){stop();return}
  const t=performance.now();
  if(t-lastAt>240)miss();
  cues.expire();
  const run=playback;
  if(run){
   let jaw=0;
   const a=run.audio;
   if(a&&!a.paused&&!a.ended&&!a.seeking&&!a.muted&&a.volume>0&&a.readyState>=3&&a.src===run.src){
    if(a.currentTime!==run.time){run.moved=t;run.time=a.currentTime}
    if(run.pcm&&t-run.moved<90){
     jaw=amplitude(run.pcm,run.rate,a.currentTime);
     if(jaw>.1)run.heard=true;
    }
   }else if(!a&&run.pulse>t)jaw=.46;
   draw(agent,jaw);
  }
  raf=requestAnimationFrame(paint);
 }
 function mic(binding,at,active,revision){
  if(!same(binding,context)||!Number.isFinite(at)||Math.abs(performance.now()-at)>200){cues.reset();return}
  if(revision!==micRevision){
   if(micRevision!=null){cues.busy();activity=at+350}
   micRevision=revision;
  }
  if(active){activity=at+350;cues.busy()}
 }
 function live(data){
  return locked&&alive()&&data&&Number(data.conversation_id)===context.conversation_id&&
   Number(data.agent_id)===context.agent_id&&Number.isSafeInteger(data.assistant_message_id)&&data.assistant_message_id>0&&
   Number.isSafeInteger(data.user_message_id)&&data.user_message_id>0&&!data.phone_tracking_context&&!data.owner_takeover&&
   !data.private_email_read&&!data.replayed&&!data.pending&&(!data.role||data.role==='assistant');
 }
 function turn(data,element){
  if(!live(data)||playback||Number(element?.dataset.chatMessageId)!==data.assistant_message_id||
      Number(element.dataset.chatConversationId)!==context.conversation_id||element.dataset.chatMessageRole!=='assistant')return;
  const grant=epoch,revision=permission;
  requestAnimationFrame(()=>requestAnimationFrame(()=>{
   if(grant!==epoch||permission!==revision||!live(data)||!element.isConnected||!element.closest('#chatThread, .chat-thread, [role="log"]'))return;
   const box=element.getBoundingClientRect(),x=Math.min(innerWidth-1,Math.max(0,box.x+box.width/2)),y=(Math.max(0,box.top)+Math.min(innerHeight,box.bottom))/2;
   if(box.width>0&&box.height>0&&box.bottom>0&&box.top<innerHeight&&element.contains(document.elementFromPoint(x,y)))cues.present(data.assistant_message_id);
  }));
 }
 function start(data){
  if(!live(data)||data.assistant_message_id<=highest)return null;
  highest=data.assistant_message_id;playback=null;draw(agent,0);
  const grant=++epoch,revision=permission;
  let run=null,chunk=0;
  const current=()=>grant===epoch&&alive()&&locked;
  cues.reset();
  return {
   chunk(audio,blob,index){
    if(!current())return;
    if(index!==++chunk){this.stop();return}
    run=playback={audio,src:audio.src};cues.busy();
    if(!blob||blob.size>4194304||typeof OfflineAudioContext!=='function')return;
    const ctx=new OfflineAudioContext(1,1,24000),part=run;
    void blob.arrayBuffer().then(buf=>ctx.decodeAudioData(buf)).then(decoded=>{
     if(current()&&part===playback&&decoded.duration<120){part.rate=decoded.sampleRate;part.pcm=decoded.getChannelData(0)}
    }).catch(()=>{});
   },
   boundary(){if(current()){run=playback={pulse:performance.now()+105,heard:true};cues.busy()}},
   stop(completed=false){
    if(!current())return;
    playback=null;++epoch;draw(agent,0);cues.reset();
    if(completed&&run?.heard&&revision===permission&&performance.now()>=activity)
     cues.present(data.assistant_message_id,true);
   }
  };
 }
 calibrate.addEventListener('click',e=>{
  if(!e.isTrusted||!face||seen<3||!alive()||performance.now()-lastAt>220||face.scores.jaw_drop>.4)return;
  locked=true;neutral=face.scores.jaw_drop;calibrate.hidden=true;label.hidden=false;status.textContent='Mirroring locally';epoch++;
 },options);
 q('input').addEventListener('change',e=>{if(e.isTrusted&&locked&&alive()){permission++;cues.allow(e.target.checked)}},options);
 q('[data-dismiss]').addEventListener('click',()=>cues.clear(),options);
 q('[data-explain]').addEventListener('click',e=>{
  cues.expire();
  if(!e.isTrusted||!alive()||prompt.hidden)return;
  cues.clear();const input=document.getElementById('chatInput');
  // Deliberate choice only. Leave a draft for the user to review and send.
  if(input&&!input.disabled&&!input.value){input.value='Could you explain that step?';input.focus()}
 },options);
 document.getElementById('chatInput')?.addEventListener('input',()=>cues.clear(),options);
 for(const event of ['blur','offline','pagehide','stonefellow:chat-context-changing','vp3:voice-enrollment-started'])window.addEventListener(event,stop,options);
 navigator.mediaDevices?.addEventListener('devicechange',stop,options);
 signal.addEventListener('abort',()=>{
  video.cancelVideoFrameCallback?.(frame);cancelAnimationFrame(raf);tasks.close();
  rgba?.data.fill(0);rgba=null;playback=face=null;card.remove();
 },{once:true});
 dialog.append(card);reset();next();paint();
 return Object.freeze({mic,turn,start,cancel:()=>{++epoch;playback=null;cues.reset();draw(agent,0)}});
}
