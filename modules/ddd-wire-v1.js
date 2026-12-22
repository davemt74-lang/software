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
  '<button type="button" data-pipe role="switch" aria-checked="false" title="Follow one body with local pose tracking">MediaPipe Off</button>'+
  '<button type="button" data-room hidden title="Estimate a local wireframe from one camera frame">Map room</button>'+
  '<button type="button" data-viewfinder hidden aria-pressed="false" title="Show or hide a mirrored preview on this device">Preview</button></span>'+
  '<span><select aria-label="Wireframe animation" data-animation><option>Idle</option><option>Walk</option><option>Run</option><option disabled>Custom</option></select>'+
  '<select aria-label="Wireframe view" data-angle><option>Front</option><option>Three-quarter</option><option>Left</option><option>Back</option><option>Right</option><option>Overhead</option><option>Below</option><option>360°</option><option disabled selected>Orbit</option></select>'+
  '<button type="button" data-editor>Pose Studio</button></span><div class="ddd-feedback"><small role="status"></small></div>';
 const showMeters=startupMeters(bar.querySelector('.ddd-feedback'));
 const $=a=>bar.querySelector(a),camera=$('[data-camera]'),pipe=$('[data-pipe]'),clip=$('[data-animation]'),angle=$('[data-angle]'),editor=$('[data-editor]');
 const scope=new AbortController();
 signal.addEventListener('abort',()=>scope.abort(),{once:true});
 const enabled=()=>root.dataset.still!=='true'&&!root.hidden&&!root.hasAttribute('data-history');
 const room=$('[data-room]');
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
   paused:()=>root.hidden||root.hasAttribute('data-history'),
   onDraw(points){dock.poseAnchors=points;requestDraw()},
   changeView(name){angle.value=name},
   changeClip(name,count){clip.options[3].disabled=!count;clip.value=name},
   status(s,text){
    showMeters(s);
    room.hidden=!s.active||s.starting||s.busy;
    preview.hidden=!s.enabled||s.waiting;
    if(preview.hidden||s.poseStage==='multiple'||s.reason==='stalled'||s.reason==='queued')closePreview();
    bar.dataset.poseStage=s.poseStage;bar.dataset.poseSource=s.poseSource;bar.dataset.poseFailure=s.poseFailure;
    bar.dataset.pinchHeaders=s.pinchHealth||'';bar.dataset.cloudHeaders=s.health||'';
    bar.dataset.pinchTypeMissing=String(s.pinchIssues.some(issue=>issue.endsWith('model present, content type missing')));
    camera.textContent=text;camera.title=text+' · shared with Agent Eyes and Pinch';
    camera.setAttribute('aria-pressed',String(s.active));
    pipe.textContent=s.waiting?'Cancel load':'MediaPipe '+(s.enabled?'On':'Off');pipe.setAttribute('aria-checked',String(s.enabled));
    pipe.title=[s.poseSource,s.poseStage,s.poseFailure&&'Load issue · '+s.poseFailure,s.pinchHealth&&'Pinch · '+s.pinchHealth,
      ...s.pinchIssues,'Cloud · '+s.health,...s.issues].filter(Boolean).join('\n');
    clip.disabled=s.enabled;bar.querySelector('small').textContent=s.message;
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
 on(room,'click',async()=>{
  if(room.disabled||room.hidden||signal.aborted)return;
  const api=window.VP3AgentEyes,id=api?.motionSource?.()?.capture_id;
  const owner=Number(window.STONEFELLOW_CHAT?.userId),agent=Number(options.agentId),chat=Number(options.conversationId);
  const valid=()=>{
   const source=api?.motionSource?.(),ctx=source?.context;
   return !signal.aborted&&!root.hidden&&!root.hasAttribute('data-history')&&options.live()&&
     window.VP3AgentEyes===api&&!!id&&source?.capture_id===id&&ctx&&
     owner>0&&agent>0&&chat>0&&owner===Number(window.STONEFELLOW_CHAT?.userId)&&
     agent===Number(options.agentId)&&chat===Number(options.conversationId)&&
     ctx.owner_user_id===owner&&ctx.agent_id===agent&&ctx.conversation_id===chat
  };
  if(!valid()||!api?.detectBodyFrame){$('small').textContent='Keep this live Chat in focus and wait for the camera.';return}
  room.disabled=true;room.textContent='Preparing…';closePreview();
  const done=()=>{room.disabled=false;room.textContent='Map room'};
  try{
   const {openSnapshot}=await import(asset('modules/ddd-room-v1.js'));
   if(!valid()){done();return}
   openSnapshot({raw,signal,asset,api,capture:id,valid,done,motion:studioView.roomMotion})
  }catch{done();if(!signal.aborted)$('small').textContent='Room mapping unavailable. Check the room assets.'}
 });
 on(editor,'click',closePreview);
 on(camera,'click',studioView.camera);
 on(pipe,'click',()=>{if(root.hasAttribute('data-history')){$('small').textContent='Return to live activity to track.';return}studioView.pipe()});
 on(clip,'change',()=>studioView.choose(clip.value));
 on(angle,'change',()=>studioView.view(angle.value));
 on(editor,'click',studioView.open);
 signal.addEventListener('abort',()=>{closePreview();mirror.remove();bar.remove();delete dock.poseAnchors;stage.classList.remove('ddd-interactive')},{once:true});
 return studioView;
}
