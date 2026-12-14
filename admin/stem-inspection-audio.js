(()=>{
  'use strict';
  const runtime=()=>window.STONEFELLOW_STUDIO_RUNTIME_V87;
  const media=()=>window.StonefellowStemMediaV235;
  const maxBytes=128*1024*1024;
  const maxDecoded=256*1024*1024;
  const hex=async bytes=>Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256',bytes)),b=>b.toString(16).padStart(2,'0')).join('');
  function mixSettings(){
    const {markers,regions,loop,recording,...settings}=window.StonefellowStemStudioV91.getMixState();
    return JSON.stringify(settings);
  }
  function mixFingerprint(){
    return hex(new TextEncoder().encode(mixSettings()));
  }
  function canInspect(){
    const r=runtime();
    return r?.canMeasureMix()&&!r.isCoreRecording()&&!window.StonefellowStemLiveRecordingV87?.masterEnabled?.();
  }
  // Project source ranges onto every visible use of a clip. Muted and cut
  // regions stay in the source report, never on the arrangement ruler.
  function placements(event,stem,duration){
    const start=event.from/1000,end=event.to/1000;
    if(!stem)return start<duration?[{time:start,end:Math.min(end,duration)}]:[];
    const ratio=Number(stem.timelineRatio)||1;
    const out=[];
    for(const clip of stem.clips||[]){
      if(clip.muted)continue;
      const a=Math.max(start,clip.sourceStart),b=Math.min(end,clip.sourceEnd);
      const time=clip.timelineStart+(a-clip.sourceStart)*ratio;
      const until=Math.min(duration,clip.timelineStart+clip.timelineLength,clip.timelineStart+(b-clip.sourceStart)*ratio);
      if(b>a&&time>=0&&until>time)out.push({time,end:until});
    }
    return out.sort((a,b)=>a.time-b.time);
  }
  async function blobFor(row,signal){
    signal.throwIfAborted();
    const url=new URL(row.url,location.href);
    if(url.origin!==location.origin)throw Error('Only VP3 audio can be inspected.');
    const loader=media();
    if(row.id){
      const item=loader?.snapshot().stems.find(s=>s.id===row.id);
      if(item?.state!=='ready'||item.version!==row.mediaVersion)throw Error('Reload this stem first.');
      const cached=await loader.getBlob(row.url);
      signal.throwIfAborted();
      if(cached&&cached.size<=maxBytes)return cached;
    }
    const result=await fetch(url,{mode:'same-origin',credentials:'same-origin',redirect:'error',cache:'no-store',signal});
    const size=Number(result.headers.get('Content-Length'));
    if(result.status!==200||result.redirected||result.headers.get('X-Stonefellow-Media-Fallback')||
      !/^audio\//i.test(result.headers.get('Content-Type')||'')||!(size>0&&size<=maxBytes)){
      await result.body?.cancel();
      if(size>maxBytes)throw Error('File exceeds the 128 MiB source limit.');
      throw Error(row.id?'Audio unavailable. Retry loading this stem.':'No readable saved master. Use Play and inspect mix for a stem project.');
    }
    const blob=await result.blob();
    if(blob.size!==size)throw Error('Incomplete download. Retry this source.');
    return blob;
  }
  function durationOf(blob,signal){
    return new Promise((resolve,reject)=>{
      signal.throwIfAborted();
      const player=new Audio(),url=URL.createObjectURL(blob);
      const stop=()=>finish(false);
      const timer=setTimeout(stop,15000);
      function finish(ok){
        const duration=player.duration;
        clearTimeout(timer);signal.removeEventListener('abort',stop);
        player.onerror=player.onloadedmetadata=null;player.removeAttribute('src');player.load();URL.revokeObjectURL(url);
        if(ok&&duration>0&&isFinite(duration))resolve(duration);
        else reject(Error('Could not read this file’s duration.'));
      }
      player.onloadedmetadata=()=>finish(true);player.onerror=stop;player.preload='metadata';player.src=url;
      signal.addEventListener('abort',stop,{once:true});
    });
  }
  function measure(buffer,workerUrl,signal,progress,origin){
    return new Promise((resolve,reject)=>{
      signal.throwIfAborted();
      const frames=buffer.length,count=buffer.numberOfChannels;
      if(buffer.sampleRate!==48000||count>2||frames*count*4>maxDecoded||frames>48000*1200)
        throw Error('Choose a shorter mono or stereo source.');
      const worker=new Worker(workerUrl);
      let cursor=0,timer;
      const abort=()=>finish(null,Error('Inspection cancelled.'));
      function finish(result,error){
        clearTimeout(timer);signal.removeEventListener('abort',abort);worker.terminate();
        if(error)reject(error);else resolve(result);
      }
      function send(){
        try{
          signal.throwIfAborted();
          if(!canInspect())throw Error('Inspection paused for recording. Start again when finished.');
          const end=Math.min(frames,cursor+5*48000);
          const planes=Array.from({length:count},(_,i)=>buffer.getChannelData(i).slice(cursor,end));
          cursor=end;clearTimeout(timer);
          timer=setTimeout(()=>finish(null,Error('Inspection timed out. Retry this source.')),30000);
          worker.postMessage({inspect:true,origin,frames,planes,last:end===frames},planes.map(p=>p.buffer));
        }catch(e){finish(null,e);}
      }
      signal.addEventListener('abort',abort,{once:true});
      worker.onerror=()=>finish(null,Error('Local audio worker unavailable.'));
      worker.onmessage=({data})=>{
        progress(cursor/frames);
        if(data.next)send();
        else if(origin&&data.result&&!data.result.origin)finish(null,Error('Reload the editor to update the origin detector.'));
        else finish(data.result,data.error&&Error(data.error));
      };
      send();
    });
  }
  async function source(row,worker,signal,progress,origin=false){
    const blob=await blobFor(row,signal);
    const seconds=await durationOf(blob,signal);
    if(seconds*48000*8>maxDecoded)throw Error('Decoded stereo audio exceeds 256 MiB. Use a shorter source.');
    const bytes=await blob.arrayBuffer();
    const fingerprint=await hex(bytes);
    signal.throwIfAborted();
    const ctx=new OfflineAudioContext(2,1,48000);
    const buffer=await ctx.decodeAudioData(bytes);
    signal.throwIfAborted();
    if(buffer.duration<seconds*.98-.1)throw Error('The audio ended before its declared duration.');
    const metrics=await measure(buffer,worker,signal,progress,origin);
    return {key:row.key,fingerprint,...metrics};
  }
  async function mix(worker,signal,progress,origin=false){
    const whole=window.VP3WholeMix,r=runtime(),{duration,loop}=r.inspectionClock();
    if(!whole.safe()||!canInspect()||r.isPlaying()||loop)
      throw Error('Load all stems, stop playback and turn off looping before inspecting the mix.');
    const stamp=whole.key(),position=r.getPosition(),fingerprint=mixFingerprint();
    try{
      const metrics=await whole.pass(0,duration,[],stamp,signal,t=>progress(t),null,
        b=>measure(b,worker,signal,p=>progress('Measuring · '+Math.round(p*100)+'%'),origin));
      return {key:'mix',fingerprint:await fingerprint,...metrics};
    }finally{
      if(canInspect()&&!r.isPlaying())await r.seekTo(position);
    }
  }
  const api={placements,canInspect,source,mix,blobFor,durationOf,hex,mixFingerprint,mixSettings};
  if(typeof module==='object')module.exports=api;
  else window.VP3InspectionAudio=Object.freeze(api);
})();
