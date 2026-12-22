// Processing begins only after Map room. Optional motion starts independently. No uploads or persistent storage.
import {captureModel,surface,strokes} from './ddd-room-mesh-v1.js';
import {roomView} from './ddd-room-view-v1.js';

export function sampleFrame(source){
 const w=source.videoWidth||source.naturalWidth||source.width,h=source.videoHeight||source.naturalHeight||source.height;
 if(!w||!h||Math.min(w,h)<32||Math.max(w/h,h/w)>8||source.readyState<2)throw Error('Wait for a clear camera frame and try again.');
 const cv=document.createElement('canvas'),s=37/Math.max(w,h);
 cv.width=14*Math.max(2,Math.round(w*s));cv.height=14*Math.max(2,Math.round(h*s));
 try{
  const c=cv.getContext('2d',{willReadFrequently:true});c.imageSmoothingQuality='high';
  c.drawImage(source,0,0,cv.width,cv.height);
  const rgba=c.getImageData(0,0,cv.width,cv.height).data;
  let sum=0,sq=0,count=0;
  for(let i=0;i<rgba.length;i+=20){
   const y=rgba[i]*.213+rgba[i+1]*.715+rgba[i+2]*.072;
   sum+=y;sq+=y*y;count++
  }
  if(sum/count<14){rgba.fill(0);throw Error('Too dark to map. Turn on a light and retake the snapshot.')}
  if(sq/count-(sum/count)**2<42){rgba.fill(0);throw Error('Too little detail. Face the room with the floor in view.')}
  return {rgba,width:cv.width,height:cv.height,aspect:w/h}
 }finally{cv.width=cv.height=0}
}

export async function makeMesh(frame,raw,signal,progress,resources){
 const {rgba,width,height,aspect}=frame;
 const contours=strokes(rgba,width,height);
 const worker=new Worker(resources.worker);
 const stage={weights:'Loading the indoor depth model…',loading:'Preparing the depth model…',depth:'Estimating surface depth…'};
 try{
  const depth=await new Promise((ok,fail)=>{
   if(signal.aborted)return fail(new Error('Stopped.'));
   signal.addEventListener('abort',()=>fail(new Error('Stopped.')),{once:true});
   worker.onmessage=({data})=>{
    if(data.failure){
     const issues={
      depth:'Depth estimation failed. Try another frame.',
      weights:'Room model missing or damaged. Check the seven model files or try the sample room.'
     };
     fail(new Error(issues[data.failure]||'Room model unavailable. Check the local room assets and WebAssembly support.'))
    }
    else if(data.depth)ok(data.depth);
    else if(data.received)progress('Loading the indoor depth model · '+data.received+' of '+data.total,data.received/data.total);
    else if(stage[data.step])progress(stage[data.step])
   };
   worker.onerror=()=>fail(new Error('Cannot start local room processing. Check the worker and browser settings.'));
   worker.postMessage({rgba,width,height,...resources},[rgba.buffer])
  });
  if(signal.aborted)throw Error('Stopped.');
  progress('Building the room mesh and checking the floor…');
  await new Promise(r=>setTimeout(r,16));
  if(signal.aborted)throw Error('Stopped.');
  const mesh=surface(depth,width,height,aspect,contours);depth.fill(0);
  const bytes=new Uint8Array(await captureModel(raw,mesh).arrayBuffer());
  return {bytes,paths:mesh.paths}
 }finally{worker.terminate();if(rgba.byteLength)rgba.fill(0)}
}
// Keep the existing Agent Eyes session as the sole camera owner. A countdown,
// inference or viewer is invalidated when its original chat or camera changes.
export function openSnapshot({raw,signal,asset,api,capture,valid,done,motion}) {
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
 cancel.onclick=close;now.onclick=()=>begin(false);sample.onclick=()=>begin(true);
 document.body.append(dlg);
 try{dlg.showModal()}catch{close();return}
 gate=setInterval(()=>{if(!valid())close()},250);
 const until=performance.now()+5000;
 function count(){
  const left=Math.ceil((until-performance.now())/1000);
  if(left<=0){void begin(false);return}
  progress('Snapshot in '+left+(left===1?' second':' seconds'),left/5)
 }
 count();timer=setInterval(count,200)
}
