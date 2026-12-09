(() => {
  'use strict';
  const node = (tag,text) => {
    const n=document.createElement(tag);
    if (text) n.textContent=text;
    return n;
  };
  function mount({dialog,take,title,signal,camera,pickup,reopen}) {
    const box=node('section'), status=node('p'), takes=node('div');
    status.setAttribute('role','status');
    box.setAttribute('aria-label','Record pickup');
    function button(label,action,host=box) {
      const b=node('button',label); b.type='button'; b.onclick=action; host.append(b); return b;
    }
    function player(label,src,host) {
      const video=node('video'); video.controls=true; video.playsInline=true; video.preload='metadata';
      video.setAttribute('aria-label',label); video.src=src; host.append(video); return video;
    }
    let mic,recorder,draft,preview,recording=false,saving=false,bytes=0,started=0,recordedEpoch=0;
    const sound=button('Soundcheck',()=>{
      releaseMic();
      window.VP3Soundcheck.open({signal,restore:sound,onUse:input=>{
        if(signal.aborted){input.release();return;}
        mic=input;
        mic.track.addEventListener('ended',micLost);
        mic.track.addEventListener('mute',micLost);
        status.textContent='Pickup microphone · '+(mic.track.label || 'Browser default');
        update();
      }});
    });
    const record=button('Record pickup',()=>{
      if(recording){finish();return;}
      if(!mic?.current() || camera()?.readyState!=='live' || camera().muted){
        status.textContent='Start the camera and check the microphone before recording.';update();return;
      }
      try {
        const raw=new MediaStream([camera(),mic.track]);
        // Only the original hardware tracks reach the recorder. The overlay is a separate DOM element.
        const mime=['video/webm;codecs=vp8,opus','video/mp4','video/webm'].find(t=>MediaRecorder.isTypeSupported(t));
        if(!mime) throw Error('This browser cannot record a supported pickup format.');
        const r=new MediaRecorder(raw,{mimeType:mime,videoBitsPerSecond:2000000});
        const chunks=[];

        recorder=r;
        r.ondataavailable=e=>{
          if(recorder!==r || !e.data.size)return;
          chunks.push(e.data); bytes+=e.data.size;
          if(bytes>take.max_bytes){cancelRecording('Recording exceeded the upload limit. Record a shorter pickup.');}
          else if(bytes>take.max_bytes*0.92 && r.state==='recording')finish();
        };
        r.onstop=()=>{
          if(recorder!==r || signal.aborted)return;
          recorder=null; recording=false;
          if(!chunks.length){status.textContent='No video was recorded. Try again.';update();return;}
          const blob=new Blob(chunks,{type:r.mimeType.split(';')[0]});
          draft={blob,recordedEpoch,ms:Math.max(1,Math.round(performance.now()-started)),id:crypto.randomUUID().replaceAll('-',''),url:URL.createObjectURL(blob)};
          preview=player('Clean pickup preview',draft.url,box);
          status.textContent='Review the clean pickup, then save it to this shot.';
          update();
        };
        r.onerror=()=>cancelRecording('Recording failed. Check the camera and microphone.');
        bytes=0; started=performance.now(); recordedEpoch=Math.floor(Date.now()/1000); r.start(500); recording=true;
        status.textContent='Recording with '+(mic.track.label || 'the checked microphone')+'…';
      } catch(error){cancelRecording(error.message);}
      update();
    });
    const save=button('Save pickup to this shot',async()=>{
      if(!draft || saving)return;
      saving=true;update();
      try {
        const size=draft.blob.size, chunkSize=524288;
        for(let index=0;index*chunkSize<size;){
          const part=draft.blob.slice(index*chunkSize,(index+1)*chunkSize);
          const base64=await new Promise((resolve,reject)=>{
            const reader=new FileReader();reader.onload=()=>resolve(reader.result.split(',')[1]);reader.onerror=()=>reject(Error('Could not read pickup.'));reader.readAsDataURL(part);
          });
          if(signal.aborted)return;
          status.textContent='Saving pickup · '+Math.floor(index*chunkSize/size*100)+'%';
          const result=await pickup('shot_pickup_chunk',{expected_asset:take.asset_id,pickup_id:draft.id,index,total_bytes:size,
            duration_ms:draft.ms,recorded_epoch:draft.recordedEpoch,mime_type:draft.blob.type,chunk:base64},signal);
          if (!Number.isInteger(result.next_index)||result.next_index<=index)throw Error('Could not confirm upload progress. Retry saving.');
          index=result.next_index;
        }
        if(!signal.aborted)reopen();
      } catch(error){if(!signal.aborted)status.textContent=error.message;}
      finally{saving=false;if(!signal.aborted)update();}
    });
    const discard=button('Discard local pickup',()=>{clearDraft();status.textContent='Ready for another pickup.';update();});
    box.append(status,takes);
    dialog.append(box);
    for(const [i,p] of take.pending.entries()){
      const section=node('details');section.append(node('summary','Review pickup '+(i+1)));
      const comparison=node('div'); comparison.className='vp3-pickup-comparison';
      const original=node('figure'), candidate=node('figure');
      original.append(node('figcaption','Currently approved take'));
      candidate.append(node('figcaption','Saved pickup'));
      if(take.media_type==='photo'){
        const image=node('img');image.src=take.media_url;image.alt='Currently approved take';original.append(image);
      } else player('Currently approved take',take.media_url,original);
      player('Saved pickup',p.media_url,candidate);
      comparison.append(original,candidate);section.append(comparison);
      const choose=button('Use pickup as approved take',async()=>{
        choose.disabled=true;
        try {await pickup('shot_pickup_choose',{expected_asset:take.asset_id,expected_revision:take.approval_revision,pickup_id:p.id},signal);if(!signal.aborted)reopen();}
        catch(error){if(!signal.aborted){status.textContent=error.message;choose.disabled=false;}}
      },section);
      takes.append(section);
    }
    if(take.pending.length)status.textContent='Pickup saved for review. Your current take is still approved.';
    function update(){
      record.textContent=recording?'Stop pickup':'Record pickup';
      record.disabled=!!draft || saving || (!recording && (!mic?.current() || camera()?.readyState!=='live'));
      sound.disabled=recording||saving; save.hidden=discard.hidden=!draft; save.disabled=discard.disabled=saving;
    }
    function finish(){if(recorder?.state==='recording'){record.disabled=true;recorder.stop();}}
    function cancelRecording(message){
      const r=recorder;recorder=null;recording=false;
      if(r?.state==='recording')r.stop();
      status.textContent=message;update();
    }
    function releaseMic(){
      mic?.track.removeEventListener('ended',micLost);mic?.track.removeEventListener('mute',micLost);
      mic?.release();mic=null;
    }
    function micLost(){releaseMic();cancelRecording('Microphone disconnected. Run Soundcheck again before recording.');}
    function cameraStopped(){if(recording)cancelRecording('Camera stopped. Start the camera before recording.');update();}
    function clearDraft(){if(preview){preview.pause();preview.removeAttribute('src');preview.load();preview.remove();preview=null;}if(draft)URL.revokeObjectURL(draft.url);draft=null;}
    window.addEventListener('stonefellow:voice-lease-lost',micLost);
    signal.addEventListener('abort',()=>{
      window.removeEventListener('stonefellow:voice-lease-lost',micLost);
      cancelRecording('');releaseMic();clearDraft();
      for(const v of takes.querySelectorAll('video')){v.pause();v.removeAttribute('src');v.load();}
    },{once:true});
    update();return {cameraReady:update,cameraStopped,busy:()=>recording||saving||!!draft};
  }
  window.VP3ProductionPickup=Object.freeze({mount});
})();
