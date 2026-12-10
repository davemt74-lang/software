'use strict';

// A capture region is one specific video element. Never sample the page, another
// player's controls, or a rectangle left behind by a previously connected phone.
window.VP3PhoneSceneCapture = function(request) {
  const jobs = new Map();
  let device = null, live = null;
  const current = job => jobs.get(job.key) === job && device?.id === job.device && device?.generation === job.generation;
  function frame(job) {
    const video=job.video;
    if (!current(job) || video.dataset.sceneSource !== job.id || !video.videoWidth || video.readyState<2) return null;
    const scale=Math.min(1,480/Math.max(video.videoWidth,video.videoHeight));
    const canvas=document.createElement('canvas');
    canvas.width=Math.max(1,Math.round(video.videoWidth*scale));
    canvas.height=Math.max(1,Math.round(video.videoHeight*scale));
    canvas.getContext('2d').drawImage(video,0,0,canvas.width,canvas.height);
    return canvas.toDataURL('image/jpeg',.65);
  }
  async function deliver(job,ms) {
    const image=frame(job);
    if (!image) return false;
    await request('video_scene_frame',{kind:job.kind,source_id:job.id,device_id:job.device,
      generation:job.generation,offset_ms:ms,image});
    return true;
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
    if (live?.id===session || !device) return;
    endLive();
    const video=document.getElementById('phone-camera-preview');
    if(!video)return;
    const job=live=start('live',session,video);
    const started=performance.now();
    let samples=0;
    async function tick() {
      if (!current(job) || document.hidden) return;
      try {
        if(video.srcObject===stream && await deliver(job,Math.round(performance.now()-started)))samples++;
      } catch { /* Retry only while this source is still sharing. */ }
      if(current(job)&&samples<3&&performance.now()-started<30000)job.timer=setTimeout(tick,samples?6000:750);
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
