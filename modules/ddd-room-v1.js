// Processing begins only after Map room. Optional motion starts independently. No uploads or persistent storage.
const version=new URL(import.meta.url).search;
const [{captureModel,surface,strokes},{roomView}]=await Promise.all([
 import('./ddd-room-mesh-v1.js'+version),import('./ddd-room-view-v1.js'+version)
]);
export {roomView};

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
