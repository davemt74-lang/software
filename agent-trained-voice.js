/* Optional trained speaker engine; existing voice owner supplies all microphone PCM. */
(() => {
  'use strict';
  function boot(){
    const adapter=window.VP3_ORB_ADAPTER;if(!adapter?.trainedVoiceUrl||window.VP3TrainedVoice)return;
    const pref='vp3:trained-voice:'+adapter.ownerKey;
    let enabled=false,lib=null,client=null,generation=0,installing=false,installAbort=null;
    try{enabled=localStorage.getItem(pref)==='enabled';}catch(_){}
    const panel=document.createElement('div');
    panel.innerHTML='<p>Optional trained matching uses a 124 MB download and three clean phrases of at least three seconds each. Processing stays on this device.</p><div class="vp3-eyes-actions"><button type="button" data-trained-install>Install and enable trained matching</button><button type="button" data-trained-disable>Disable trained matching</button></div><p data-trained-state role="status"></p>';
    const progressListeners=new Set();const q=s=>panel.querySelector(s),say=text=>{q('[data-trained-state]').textContent=text;for(const fn of progressListeners)fn(String(text));};
    async function load(){if(!lib)lib=await import(adapter.trainedVoiceUrl);if(!client)client=lib.createTrainedVoiceClient({onProgress:say});return lib;}
    function clear(){generation++;client?.cancelInference();}
    const mount=()=>{
      if(panel.isConnected)return;
      const settings=document.querySelector('[data-eyes-trained-voice]');
      if(settings){settings.append(panel);return;}
      const host=document.querySelector('.vp3-eyes-content:not(.vp3-eyes-tab-pane)');
      if(!host)return;
      const details=document.createElement('details'),summary=document.createElement('summary');
      details.className='vp3-trained-voice';summary.textContent='Trained voice profiles · optional';
      details.append(summary,panel);host.append(details);
    };mount();
    window.addEventListener('vp3:voice-guard-ready',mount);
    const timer=setInterval(mount,1000);
    function engineChanged(){
      window.dispatchEvent(new CustomEvent('vp3:voice-engine-changed'));
    }
    async function enable({signal,isCurrent=()=>true,onProgress=()=>{}}={}){
      if(installing)throw Error('Voice model setup is already running.');
      const token=++generation;installing=true;installAbort=new AbortController();progressListeners.add(onProgress);
      const cancel=()=>{if(token===generation){generation++;installAbort?.abort();client?.cancel();}},deadline=setTimeout(cancel,180000);
      signal?.addEventListener('abort',cancel,{once:true});q('[data-trained-install]').disabled=true;
      try{
        if(signal?.aborted||!isCurrent())throw Error('Voice model setup cancelled.');
        say('Preparing the local voice model…');await load();
        if(token!==generation||!isCurrent())throw Error('Voice model setup cancelled.');
        await adapter.installTrainedVoice?.({signal:installAbort.signal});
        if(token!==generation||!isCurrent())throw Error('Voice model setup cancelled.');
        await client.install(adapter.trainedVoiceSource||'cloud');
        if(token!==generation||!isCurrent())throw Error('Voice model setup cancelled.');
        enabled=true;try{localStorage.setItem(pref,'enabled');}catch(_){}
        window.VP3VoiceGuard?.cancelEnrollment?.();engineChanged();say('Local voice model ready.');return true;
      }catch(error){if(token===generation){enabled=false;client?.cancel();engineChanged();say(String(error.message||'The voice component could not start.'));}throw error;}
      finally{clearTimeout(deadline);signal?.removeEventListener('abort',cancel);progressListeners.delete(onProgress);installAbort=null;installing=false;q('[data-trained-install]').disabled=false;}
    }
    q('[data-trained-install]').addEventListener('click',()=>void enable().catch(()=>{}));
    q('[data-trained-disable]').addEventListener('click',()=>{enabled=false;generation++;installAbort?.abort();client?.cancel();try{localStorage.removeItem(pref);}catch(_){}window.VP3VoiceGuard?.cancelEnrollment?.();engineChanged();say('Trained matching disabled. Your saved profiles are kept.');});
    if(enabled)void load().catch(()=>{});
    say(enabled?'Trained matching selected. The cached component loads when needed.':'Optional component is off. The existing lightweight matcher remains available.');
    window.VP3TrainedVoice={
      enabled:()=>enabled,enable,
      // The guard owns speaker decisions. Each inference returns only the
      // current utterance, never an earlier successful interruption.
      async extract(pcm,rate,options){
        const token=generation;
        const current=()=>{
          if(!enabled||token!==generation)throw new DOMException('Voice check cancelled.','AbortError');
        };
        await load();current();
        try{
          const result=await client.extract(pcm,rate,options);
          current();return result;
        }catch(error){
          if(token===generation)say('Trained component unavailable. Install it again or disable trained matching. '+String(error.message||''));
          throw error;
        }
      },
      async match(embedding,people){await load();return lib.profileMatch(embedding,people);},
      readyProfile:person=>!!lib?.cleanProfile(person?.voiceTrainedProfile)?.embeddings?.length&&lib.cleanProfile(person.voiceTrainedProfile).embeddings.length>=lib.MIN_SAMPLES,
      clear,
    };
    window.addEventListener('pagehide',()=>{enabled=false;clearInterval(timer);generation++;installAbort?.abort();client?.cancel();},{once:true});
    document.addEventListener('visibilitychange',()=>{if(document.hidden)clear();});
  }
  if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',boot,{once:true});else boot();
})();
