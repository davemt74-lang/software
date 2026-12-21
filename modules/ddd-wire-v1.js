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
  '<button type="button" data-pipe role="switch" aria-checked="false" title="Follow one body with local pose tracking">MediaPipe Off</button></span>'+
  '<span><select aria-label="Wireframe animation" data-animation><option>Idle</option><option>Walk</option><option>Run</option><option disabled>Custom</option></select>'+
  '<select aria-label="Wireframe view" data-angle><option>Front</option><option>Three-quarter</option><option>Left</option><option>Back</option><option>Right</option><option>Overhead</option><option>Below</option><option>360°</option><option disabled selected>Orbit</option></select>'+
  '<button type="button" data-editor>Pose Studio</button></span><div class="ddd-feedback"><small role="status"></small></div>';
 const showMeters=startupMeters(bar.querySelector('.ddd-feedback'));
 const $=a=>bar.querySelector(a),camera=$('[data-camera]'),pipe=$('[data-pipe]'),clip=$('[data-animation]'),angle=$('[data-angle]'),editor=$('[data-editor]');
 const scope=new AbortController();
 signal.addEventListener('abort',()=>scope.abort(),{once:true});
 const enabled=()=>root.dataset.still!=='true'&&!root.hidden&&!root.hasAttribute('data-history');
 let studioView;
 try{
  studioView=studio({raw,style,scope,embedded:true,owner:Number(window.STONEFELLOW_CHAT?.userId)||0,agent:Number(options.agentId),
   conversation:Number(options.conversationId),base:new URL('../assets/mediapipe',import.meta.url).href,
   dock,panel,eyes:()=>window.VP3AgentEyes,live:options.live,enabled,
   paused:()=>root.hidden||root.hasAttribute('data-history'),
   onDraw(points){dock.poseAnchors=points;requestDraw()},
   changeView(name){angle.value=name},
   changeClip(name,count){clip.options[3].disabled=!count;clip.value=name},
   status(s,text){
    showMeters(s);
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
 stage.append(bar);stage.classList.add('ddd-interactive');
 const on=(node,type,fn)=>node.addEventListener(type,fn,{signal});
 on(camera,'click',studioView.camera);
 on(pipe,'click',()=>{if(root.hasAttribute('data-history')){$('small').textContent='Return to live activity to track.';return}studioView.pipe()});
 on(clip,'change',()=>studioView.choose(clip.value));
 on(angle,'change',()=>studioView.view(angle.value));
 on(editor,'click',studioView.open);
 signal.addEventListener('abort',()=>{bar.remove();delete dock.poseAnchors;stage.classList.remove('ddd-interactive')},{once:true});
 return studioView;
}
