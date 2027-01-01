const {studio,startupMeters}=await import('./ddd-editor-v1.js'+new URL(import.meta.url).search);

export async function mountWire({root,panel,asset,options,signal,requestDraw}){
 const stage=root.querySelector('.ddd-stage'),dock=root.querySelector('.ddd-body');
 const get=async(name,kind)=>{
  const r=await fetch(asset(name),{signal,credentials:'same-origin'});
  if(!r.ok)throw Error('Missing wireframe asset');
  return r[kind]();
 };
 const [raw,style]=await Promise.all([get('assets/ddd-human-v1.glb','arrayBuffer'),get('modules/ddd-editor-v1.css','text')]);
 if(signal.aborted||!options.live())return;
 if(new DataView(raw).getUint32(0,true)!==0x46546c67||!style.includes('.pose-stage'))throw Error('Invalid wireframe assets');
 const bar=document.createElement('div');bar.className='ddd-motion';
 bar.innerHTML='<span class="ddd-camera-controls"><button type="button" data-camera>Start Agent Eyes camera</button>'+
  '<button type="button" data-selfie hidden title="Preview on this device without recognition">Mirror</button>'+
  '<button type="button" data-pipe role="switch" aria-checked="false" title="Follow one body with local pose tracking">MediaPipe Off</button>'+
  '<button type="button" data-room hidden title="Estimate a local wireframe from one camera frame">Map room</button>'+
  '<button type="button" data-pair hidden title="Pause recognition and gestures for two local wireframes. Closing turns off the camera.">Two people</button>'+
  '<button type="button" data-viewfinder hidden aria-pressed="false" title="Show or hide a mirrored preview on this device">Preview</button></span>'+
  '<span><select aria-label="Wireframe animation" data-animation><option>Idle</option><option>Walk</option><option>Run</option><option disabled>Custom</option></select>'+
  '<select aria-label="Wireframe view" data-angle><option>Front</option><option>Three-quarter</option><option>Left</option><option>Back</option><option>Right</option><option>Overhead</option><option>Below</option><option>360°</option><option disabled selected>Orbit</option></select>'+
  '<button type="button" data-editor>Pose Studio</button></span><div class="ddd-feedback"><small role="status"></small></div>';
 const showMeters=startupMeters(bar.querySelector('.ddd-feedback'));
 const $=a=>bar.querySelector(a),camera=$('[data-camera]'),pipe=$('[data-pipe]'),clip=$('[data-animation]'),angle=$('[data-angle]'),editor=$('[data-editor]');
 const scope=new AbortController();
 signal.addEventListener('abort',()=>scope.abort(),{once:true});
 const enabled=()=>root.dataset.still!=='true'&&!root.hidden&&!root.hasAttribute('data-history');
 const room=$('[data-room]'),pair=$('[data-pair]'),selfie=$('[data-selfie]');
 let roomNotice='',roomRetry=0;
 const preview=$('[data-viewfinder]'),mirror=document.createElement('canvas');
 mirror.hidden=true;mirror.className='ddd-mirror';mirror.setAttribute('aria-label','Local camera preview');
 let lastPaint=0;
 function closePreview(){
  preview.setAttribute('aria-pressed','false');mirror.hidden=true;mirror.width=mirror.height=0;
 }
 function paintFrame(video){
  if(preview.getAttribute('aria-pressed')!=='true'||performance.now()-lastPaint<120)return;
  lastPaint=performance.now();
  try{
   const k=Math.min(1,360/Math.max(video.videoWidth,video.videoHeight));
   const w=Math.max(1,Math.round(k*video.videoWidth)),h=Math.max(1,Math.round(k*video.videoHeight));
   if(mirror.width!==w||mirror.height!==h){mirror.width=w;mirror.height=h}
   mirror.getContext('2d').drawImage(video,0,0,w,h);mirror.hidden=false;
  }catch{closePreview()}
 }
 let studioView;
 try{
  studioView=studio({raw,style,scope,embedded:true,owner:Number(window.STONEFELLOW_CHAT?.userId)||0,agent:Number(options.agentId),
   conversation:Number(options.conversationId),base:new URL('../assets/mediapipe',import.meta.url).href,
   dock,panel,paintFrame,eyes:()=>window.VP3AgentEyes,live:options.live,enabled,
   paused:()=>root.hidden||root.hasAttribute('data-history'),pairActive:()=>pair.disabled,
   onDraw(points){dock.poseAnchors=points;requestDraw()},
   changeView(name){angle.value=name},
   changeClip(name,count){clip.options[3].disabled=!count;clip.value=name},
   status(s,text){
    showMeters(s);
    room.hidden=!s.active||s.starting||s.busy||s.poseOnly;
    pair.hidden=room.hidden||!window.VP3AgentEyes?.claimPairCamera;
    selfie.hidden=s.active||s.starting||s.busy||!window.VP3AgentEyes?.openMirror;
    preview.hidden=!s.enabled||s.waiting;
    if(preview.hidden||s.poseStage==='multiple'||s.reason==='stalled'||s.reason==='queued')closePreview();
    bar.dataset.poseStage=s.poseStage;bar.dataset.poseSource=s.poseSource;bar.dataset.poseFailure=s.poseFailure;
    bar.dataset.pinchHeaders=s.pinchHealth||'';bar.dataset.cloudHeaders=s.health||'';
    bar.dataset.pinchTypeMissing=String(s.pinchIssues.some(issue=>issue.endsWith('model present, content type missing')));
    camera.textContent=text;camera.title=text+(s.poseOnly?' · pose only, recognition off':' · shared with Agent Eyes and Pinch');
    camera.setAttribute('aria-pressed',String(s.active));
    pipe.textContent=s.waiting?'Cancel load':'MediaPipe '+(s.enabled?'On':'Off');pipe.setAttribute('aria-checked',String(s.enabled));
    pipe.title=[s.poseSource,s.poseStage,s.poseFailure&&'Load issue · '+s.poseFailure,s.pinchHealth&&'Pinch · '+s.pinchHealth,
      ...s.pinchIssues,'Cloud · '+s.health,...s.issues].filter(Boolean).join('\n');
    clip.disabled=s.enabled;if(room.hidden)roomNotice='';
    bar.querySelector('small').textContent=roomNotice||s.message;
   },
   focus(){editor.focus({preventScroll:true})}
  });
 }catch(err){scope.abort();throw err}
 bar.poseMetrics=studioView.metrics;
 stage.append(mirror,bar);stage.classList.add('ddd-interactive');
 const on=(node,type,fn)=>node.addEventListener(type,fn,{signal});
 on(preview,'click',()=>{
  if(preview.getAttribute('aria-pressed')==='true')closePreview();
  else if(!preview.hidden)preview.setAttribute('aria-pressed','true');
 });
 function roomSession(){
  const api=window.VP3AgentEyes,id=api?.motionSource?.()?.capture_id;
  const owner=Number(window.STONEFELLOW_CHAT?.userId),agent=Number(options.agentId),chat=Number(options.conversationId);
  const current=()=>!signal.aborted&&enabled()&&options.live()&&window.VP3AgentEyes===api&&!!id&&
    owner>0&&(agent>0||options.agentId===0||options.agentId==='0')&&chat>0&&owner===Number(window.STONEFELLOW_CHAT?.userId)&&
    agent===Number(options.agentId)&&chat===Number(options.conversationId);
  const valid=()=>{
   const source=api?.motionSource?.(),ctx=source?.context;
   return current()&&source?.capture_id===id&&ctx&&ctx.owner_user_id===owner&&ctx.agent_id===agent&&ctx.conversation_id===chat;
  };
  return {api,id,current,valid};
 }
 on(pair,'click',async event=>{
  if(pair.hidden||pair.disabled||!event.isTrusted)return;
  const {api,id,current,valid}=roomSession(),life=new AbortController();
  const lease=valid()&&api.claimPairCamera?.(id,event,life.signal);
  if(!lease){$('small').textContent='Finish Pinch recording, recognition tests or TV Watching and return to your live camera.';return}
  const close=()=>life.abort();
  signal.addEventListener('abort',close,{once:true});
  window.addEventListener('vp3:agent-eyes-stopped',close,{signal:life.signal});
  window.addEventListener('blur',close,{signal:life.signal});
  document.addEventListener('visibilitychange',()=>{if(document.hidden)close()},{signal:life.signal});
  pair.disabled=true;closePreview();studioView.haltTracking();
  let deadline;
  try{
   const {pairView}=await Promise.race([
    import(new URL(asset('modules/ddd-pair-r30.js'),document.baseURI).href),
    new Promise((_,reject)=>{
     deadline=setTimeout(()=>reject(Error('Pair view load timed out')),15000);
     life.signal.addEventListener('abort',()=>reject(life.signal.reason),{once:true});
    })
   ]);
   clearTimeout(deadline);
   if(current()&&lease.active())await pairView({raw,lease,current,life});
  }catch{
   if(!life.signal.aborted)$('small').textContent='Unable to open Two people. Check the local pose files and restart the camera.';
  }finally{clearTimeout(deadline);signal.removeEventListener('abort',close);close();pair.disabled=false}
 });
 on(room,'click',async()=>{
  if(room.disabled||room.hidden||signal.aborted)return;
  const {api,id,valid}=roomSession();
  roomNotice='';
  if(!valid()||!api?.detectBodyFrame){$('small').textContent=roomNotice='Keep this live Chat in focus and wait for the camera.';return}
  room.disabled=true;room.textContent='Preparing…';closePreview();
  const done=()=>{room.disabled=false;room.textContent='Map room'};
  try{
   // Browsers remember a failed module import, including failed dependencies.
   const load=()=>{
    const url=new URL(asset('modules/ddd-room-v1.js'),document.baseURI);
    if(roomRetry)url.searchParams.set('retry',roomRetry);
    return import(url.href)
   };
   await openSnapshot({raw,signal,asset,api,capture:id,valid,done,motion:studioView.roomMotion,load,
    failedLoad:()=>{roomRetry=Date.now()}})
  }catch{done();if(!signal.aborted)$('small').textContent=roomNotice='Unable to open the room viewer. Try Map room again.'}
 });
 on(editor,'click',closePreview);
 on(selfie,'click',async event=>{
  if(selfie.hidden||root.hidden||root.hasAttribute('data-history'))return;
  const started=await studioView.selfie(event);
  if(!started&&!signal.aborted&&options.live())$('small').textContent='Camera unavailable. Check permissions and the active Chat.';
 });
 on(camera,'click',studioView.camera);
 on(pipe,'click',()=>{if(root.hasAttribute('data-history')){$('small').textContent='Return to live activity to track.';return}studioView.pipe()});
 on(clip,'change',()=>studioView.choose(clip.value));
 on(angle,'change',()=>studioView.view(angle.value));
 on(editor,'click',studioView.open);
 signal.addEventListener('abort',()=>{closePreview();mirror.remove();bar.remove();delete dock.poseAnchors;stage.classList.remove('ddd-interactive')},{once:true});
 return studioView;
}

// Open immediately, even on a slow connection. No frame is read while loading.
async function openSnapshot({raw,signal,asset,api,capture,valid,done,motion,load,failedLoad}) {
 if(!valid()||signal.aborted){done();return}
 const dlg=document.createElement('dialog'),holder=document.createElement('div');
 dlg.setAttribute('aria-label','Agent Eyes room mesh');
 dlg.style.cssText='padding:0;margin:auto;width:100vw;height:100dvh;max-height:100%;max-width:100%;border:0;background:#080f19;overflow:hidden;color:#ecf4ff;';
 holder.style.cssText='width:100%;height:100%;';dlg.append(holder);
 const root=holder.attachShadow({mode:'open'});
 root.innerHTML=`<style>
   :host{font:15px/1.5 system-ui,sans-serif;color:#e6f2ff;color-scheme:dark}
   main{height:100%;display:grid;align-items:safe center;justify-items:center;overflow:auto;
     background:radial-gradient(ellipse at 50% 46%,#132a40,transparent 68%)}
   section{display:grid;justify-items:center;gap:17px;text-align:center;padding:20px 0;width:min(90%,445px)}
   h2{font-size:23px;letter-spacing:-.4px;margin:0}
   small{color:#b3c7db;text-wrap:balance}
   button{color:#d1e4f2;background:#132739;border:1px solid #385269;border-radius:9px;
     font:600 14px system-ui;padding:11px 16px;cursor:pointer}
   [data-now]{background:#68edd2;color:#032c2a;border-color:#68edd2}
   [data-cancel]{background:none;border-color:transparent;color:#afc4dd}
   nav{display:flex;align-items:center;gap:7px;justify-content:center;flex-wrap:wrap}
   progress{accent-color:#68edd2;width:min(300px,90%);height:8px}
   [role=status]{color:#85f1db;font-size:17px;font-variant-numeric:tabular-nums;text-wrap:balance}
   [hidden]{display:none}
   @media(max-height:420px){section{gap:10px}}
 </style>
 <main><section>
  <h2>Map room</h2>
  <span role="status"></span>
  <progress aria-label="Room mapping progress" max="1"></progress>
  <small>Point the camera at open floor and step out of view. One snapshot stays on this device. Dimensions are estimates.</small>
  <nav><button data-now>Capture now</button><button data-sample>Use sample room</button><button data-cancel>Cancel</button></nav>
 </section></main>`;
 const $=selector=>root.querySelector(selector);
 const bar=$('progress'),status=$('[role=status]'),now=$('[data-now]'),sample=$('[data-sample]'),cancel=$('[data-cancel]');
 let deadline,gate,timer,closed=false,job=null;
 function close(){
  if(closed)return;
  closed=true;clearTimeout(deadline);clearInterval(gate);clearInterval(timer);
  job?.abort();signal.removeEventListener('abort',close);dlg.close();dlg.remove();done()
 }
 function progress(message,fraction){
  status.textContent=message;
  if(fraction==null)bar.removeAttribute('value');else bar.value=fraction
 }
 function failed(message){
  clearTimeout(deadline);job?.abort();bar.hidden=true;progress(message);
  cancel.textContent='Close';sample.hidden=false;
  $('small').textContent='The sample room lets you track motion without taking another snapshot.'
 }
 async function begin(example){
  if(closed||job&&!job.signal.aborted)return;
  clearInterval(timer);
  if(!valid()){close();return}
  now.hidden=sample.hidden=true;cancel.textContent='Cancel';bar.hidden=false;
  const current=job=new AbortController(),life=current.signal;
  const live=()=>{
   if(life.aborted||closed)return false;
   if(!valid()){close();return false}
   return true
  };
  deadline=setTimeout(()=>failed('Room processing timed out. Close and try a fresh snapshot.'),90000);
  try{
   let bytes,paths=[];
   if(example){
    progress('Opening the sample studio…');
    $('small').textContent='No room snapshot needed. Movement in this studio is relative.';
    const response=await fetch(asset('assets/ddd-room-v1/studio.glb'),{mode:'same-origin',redirect:'error',signal:life});
    if(!response.ok)throw Error('Sample room unavailable. Check the studio file.');
    bytes=new Uint8Array(await response.arrayBuffer());
    if(bytes.length<20||new DataView(bytes.buffer).getUint32(0,true)!==0x46546c67)throw Error('Sample room file is invalid.');
   }else{
    progress('Taking one Agent Eyes snapshot…');
    let issue='';
    const frame=await api.detectBodyFrame(capture,life,video=>{
     if(life.aborted||!valid())return null;
     try{return sampleFrame(video)}catch(e){issue=e.message;return null}
    });
    if(!live()){frame?.rgba?.fill(0);return}
    if(!frame||frame==='multiple'){
     failed(frame==='multiple'?'More than one person in view. Try a clear room snapshot.':issue||'Camera frame unavailable. Wait for the camera, then try again.');return
    }
    $('small').textContent='You can step back into view. Keep the camera still. Only visible surfaces can be estimated.';
    progress('Starting local depth processing…');
    ({bytes,paths}=await makeMesh(frame,raw,life,progress,{worker:asset('assets/ddd-room-v1/depth-worker.js')}));
   }
   clearTimeout(deadline);
   if(!live())return;
   roomView(root,bytes,paths,life,close,null,motion)
  }catch(e){
   if(life.aborted)return;
   if(!$('section')){close();return}
   failed(e.message||'Unable to map this snapshot.')
  }
 }
 signal.addEventListener('abort',close,{once:true});
 // Escape dismisses only this child dialog, leaving the DDD dashboard running.
 dlg.addEventListener('keydown',event=>{if(event.key==='Escape')event.stopPropagation()});
 dlg.addEventListener('cancel',ev=>{ev.preventDefault();close()});
 cancel.onclick=close;now.hidden=sample.hidden=true;
 progress('Preparing room mapping…');
 document.body.append(dlg);
 try{dlg.showModal()}catch(error){close();throw error}
 gate=setInterval(()=>{if(!valid())close()},250);
 let sampleFrame,makeMesh,roomView;
 try{
  ({sampleFrame,makeMesh,roomView}=await Promise.race([load(),new Promise((_,reject)=>{
   deadline=setTimeout(reject,20000)
  })]));
 }catch{
  failedLoad();
  if(closed||!valid()){close();return}
  bar.hidden=true;cancel.textContent='Close';
  progress('Room mapping could not load.');
  $('small').textContent='No snapshot was taken. Close this window and select Map room to retry.';
  return
 }finally{clearTimeout(deadline)}
 if(closed||!valid()){close();return}
 now.hidden=sample.hidden=false;
 now.onclick=()=>begin(false);sample.onclick=()=>begin(true);
 const until=performance.now()+5000;
 function count(){
  const left=Math.ceil((until-performance.now())/1000);
  if(left<=0){void begin(false);return}
  progress('Snapshot in '+left+(left===1?' second':' seconds'),left/5)
 }
 count();timer=setInterval(count,200)
}
