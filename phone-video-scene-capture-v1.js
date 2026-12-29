'use strict';

// A capture region is one specific video element. Never sample the page, another
// player's controls, or a rectangle left behind by a previously connected phone.
window.VP3PhoneSceneCapture = function(request) {
  const jobs = new Map();
  let device = null, live = null;
  const current = job => jobs.get(job.key) === job && device?.id === job.device && device?.generation === job.generation;
  function frame(job) {
    const video=job.video;
    if (!current(job) || video.dataset.previewOnly==='true' || video.dataset.sceneSource !== job.id || !video.videoWidth || !video.videoHeight || video.readyState<2) return null;
    const canvas=document.createElement('canvas');
    // The endpoint accepts at most 100,000 characters including the data URL.
    // High-detail camera frames can exceed that limit even at a modest size.
    for (const [edge,quality] of job.kind==='live'?[[640,.76],[480,.63],[320,.5]]:[[480,.65],[320,.5]]) {
      const scale=Math.min(1,edge/Math.max(video.videoWidth,video.videoHeight));
      canvas.width=Math.max(1,Math.round(video.videoWidth*scale));
      canvas.height=Math.max(1,Math.round(video.videoHeight*scale));
      canvas.getContext('2d').drawImage(video,0,0,canvas.width,canvas.height);
      const image=canvas.toDataURL('image/jpeg',quality);
      if(image.startsWith('data:image/jpeg;base64,')&&image.length<=100000)return image;
    }
    return null;
  }
  async function deliver(job,ms) {
    const image=frame(job);
    if (!image) return false;
    const result=await request('video_scene_frame',{kind:job.kind,source_id:job.id,device_id:job.device,
      generation:job.generation,offset_ms:ms,image});
    return result?.accepted===true;
  }
  function start(kind,id,video) {
    const key=kind+':'+id;
    const job={key,kind,id,video,device:device.id,generation:device.generation};
    jobs.set(key,job);
    video.dataset.agentEyesRegion=kind;
    video.dataset.sceneSource=id;
    return job;
  }
  function endLive() {
    if (!live) return;
    clearTimeout(live.timer);
    jobs.delete(live.key);
    delete live.video.dataset.sceneSource;
    live=null;
  }
  function sync(session,stream) {
    if (!session || !stream) { endLive(); return; }
    if (!device || (live?.id===session && live.stream===stream)) return;
    endLive();
    const video=document.getElementById('phone-camera-preview');
    if(!video||video.dataset.previewOnly==='true')return;
    const job=live=start('live',session,video);
    const started=performance.now();
    job.stream=stream;
    // Never sample a preview, the viewer popup, or a recorded clip. The
    // holder hands over the exact stream only after camera_start succeeds.
    async function tick() {
      if (!current(job) || document.hidden) return;
      try {
        const track=stream.getVideoTracks()[0];
        if(video.srcObject===stream&&track?.readyState==='live'&&!track.muted&&
          await deliver(job,Math.round(performance.now()-started)))return;
      } catch (error) {
        if([401,403,409,419].includes(error?.status))return;
      }
      if(current(job)&&performance.now()-started<30000)job.timer=setTimeout(tick,750);
    }
    job.timer=setTimeout(tick,250);
  }
  async function uploaded(id,file) {
    if (!device || !file || jobs.has('upload:'+id)) return;
    const video=document.createElement('video');
    video.muted=true;video.playsInline=true;video.preload='auto';
    const job=start('upload',id,video);
    const url=URL.createObjectURL(file);
    const waitFor=(event,init)=>new Promise((resolve,reject)=>{
      const done=error=>{
        clearTimeout(timer);
        video.removeEventListener(event,ready);video.removeEventListener('error',fail);
        if(error)reject(error);else resolve();
      };
      const ready=()=>done(),fail=()=>done(Error('Frame unavailable'));
      const timer=setTimeout(fail,3500);
      video.addEventListener(event,ready,{once:true});video.addEventListener('error',fail,{once:true});
      try{init();}catch(error){done(error);}
    });
    try {
      await waitFor('loadeddata',()=>{video.src=url;});
      // Some browser recordings omit duration. The server decoder can also sample the saved asset.
      const times=Number.isFinite(video.duration)&&video.duration>0?[.1,.5,.9].map(n=>n*video.duration):[0,.5,1];
      for(const at of times){
        if(!current(job))break;
        if(Math.abs(video.currentTime-at)>.001)await waitFor('seeked',()=>{video.currentTime=at;});
        await deliver(job,Math.round(video.currentTime*1000));
      }
    } catch { /* The persistent upload job can decode the original file on the worker. */ }
    finally { jobs.delete(job.key);video.removeAttribute('src');video.load();URL.revokeObjectURL(url); }
  }
  return {sync,uploaded,bind(next){
    if(device?.id!==next?.id||device?.generation!==next?.generation){endLive();jobs.clear();}
    device=next;
  }};
};
