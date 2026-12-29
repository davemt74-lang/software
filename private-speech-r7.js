// Only a separately reviewed client can supply this adapter and live policy.
// Never discover a provider from page globals, URLs, messages or saved settings.
// The adapter must process locally, abort work on signal and revoke its own
// signal immediately on loss of the client, session, grant or local engine.
export function createPrivateSpeech({local,policy}={}) {
  let selection=null, provider=null, active=null, pending=null;
  const current=run=>active===run&&!run.life.signal.aborted;
  function release(run) {
    if(!run)return;
    if(active===run)active=null;
    clearInterval(run.watch);
    run.life.abort();
    run.stream?.getTracks().forEach(track=>track.stop());
  }
  function stop() {
    selection=null;
    provider?.life.abort();provider=null;
    release(active);
  }
  const id=value=>typeof value==='string'&&value.length<=256&&value.trim().length>0;
  function allowed(binding) {
    try {
      return binding!==null && window.isSecureContext && !document.hidden && document.hasFocus()
        && local?.trusted===true && local.signal instanceof AbortSignal && !local.signal.aborted
        && (!provider || (local.signal===provider.signal && local.recognize===provider.recognize
          && local.speak===provider.speak))
        && Date.now()<binding.expires && policy(binding,'client',local)===true
        && (!binding.microphone || (typeof navigator.mediaDevices?.getUserMedia==='function'
          && typeof navigator.mediaDevices.addEventListener==='function' && local.recognizer===binding.recognizer
          && typeof local.recognize==='function' && policy(binding,'microphone',local)===true
          && policy(binding,'recognize',local)===true))
        && (!binding.voice || (local.voice===binding.voice && typeof local.speak==='function'
          && policy(binding,'speak',local)===true));
    } catch {
      return false;
    }
  }

  // Voice and dictation have separate grants. Null voice selects text output.
  // Bind a specific device, never the OS default that can change mid-utterance.
  function configure({owner,profile,person,device,record,purpose,session,revision,expires,
                      microphone=null,recognizer=null,voice=null}={}) {
    stop();
    if(![owner,profile,person,device,record,purpose,session].every(id)
        || !Number.isSafeInteger(revision) || revision<1 || !Number.isSafeInteger(expires)
        || (voice!==null && !id(voice)) || (microphone===null && (recognizer!==null || voice===null))
        || (microphone!==null && (!id(microphone) || ['default','communications'].includes(microphone)
          || !id(recognizer))))return false;
    const binding=Object.freeze({owner,profile,person,device,record,purpose,session,revision,expires,
      microphone,recognizer,voice});
    if(!allowed(binding))return false;
    selection=binding;
    provider={life:new AbortController(),signal:local.signal,recognize:local.recognize,speak:local.speak};
    const options={signal:provider.life.signal};
    const cancel=()=>{if(selection===binding)stop()};
    window.addEventListener('pagehide',cancel,options);
    window.addEventListener('blur',cancel,options);
    document.addEventListener('freeze',cancel,options);
    document.addEventListener('visibilitychange',cancel,options);
    navigator.mediaDevices?.addEventListener?.('devicechange',cancel,options);
    local.signal.addEventListener('abort',cancel,options);
    return true;
  }

  function begin(field) {
    if(active || pending || !selection?.[field])return null;
    if(!allowed(selection)){stop();return null}
    const run=active={binding:selection,life:new AbortController()};
    run.watch=setInterval(()=>{if(current(run)&&!valid(run))stop()},100);
    return run;
  }
  function valid(run) {
    try {
      return current(run) && selection===run.binding && allowed(run.binding)
        && (!run.stream || (run.stream.getTracks().length===1 && run.track.kind==='audio'
          && run.track.readyState==='live' && !run.track.muted && run.track.enabled
          && run.stream.getAudioTracks()[0]===run.track
          && run.track.getSettings().deviceId===run.binding.microphone));
    } catch {return false}
  }
  function runLocal(run,operation) {
    // Drop late results even if a stopped engine takes time to shut down.
    const {signal}=run.life;
    return new Promise((resolve,reject)=>{
      signal.addEventListener('abort',()=>reject(Error()),{once:true});
      if(!valid(run))throw Error();
      Promise.resolve(operation(signal)).then(resolve,reject);
    });
  }

  // One explicit press, one utterance. Return only the final result to the
  // caller. No partials, provider errors, retries, exported events or logging.
  async function dictate(press) {
    if(typeof MouseEvent==='undefined' || !(press instanceof MouseEvent) || !press.isTrusted || !press.eventPhase || press.type!=='click')return null;
    const run=begin('microphone');
    if(!run)return null;
    try {
      const request=pending=navigator.mediaDevices.getUserMedia({
        audio:{deviceId:{exact:run.binding.microphone}},video:false
      });
      try{run.stream=await request}finally{if(pending===request)pending=null}
      run.track=run.stream.getAudioTracks()[0];
      if(!valid(run))throw Error();
      for(const type of ['ended','mute'])run.track.addEventListener(type,stop,{signal:run.life.signal});
      const text=await runLocal(run,signal=>provider.recognize.call(local,run.stream,signal,run.binding));
      if(!valid(run) || typeof text!=='string' || text.length>6000)throw Error();
      return text;
    } catch {
      if(current(run))stop();
      return null;
    } finally {release(run)}
  }
  async function speak(text) {
    if(typeof text!=='string' || !text || text.length>6000)return false;
    const run=begin('voice');
    if(!run)return false;
    try {
      await runLocal(run,signal=>provider.speak.call(local,text,signal,run.binding));
      if(!valid(run))throw Error();
      return true;
    } catch {
      if(current(run))stop();
      return false;
    } finally {release(run)}
  }
  return Object.freeze({configure,dictate,speak,stop});
}
