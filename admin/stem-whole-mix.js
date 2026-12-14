(()=>{
  'use strict';
  const meterUrl=document.currentScript.dataset.meter;
  const runtime=()=>window.STONEFELLOW_STUDIO_RUNTIME_V87;
  const studio=()=>window.StonefellowStemStudioV91;
  const loader=()=>window.StonefellowStemMediaV235;
  const modules=new WeakMap();
  const intent=text=>/\b(?:analy[sz]e|measure|review|improve|compare|balance|check|preview) (?:my |the |this )?(?:(?:whole|full|entire|combined) )?mix(?:es)?\b/i.test(text)&&!/\b(?:preferences|learning|adjustment|change|improvement)\b/i.test(text);
  function key(){
    const mix=studio().getMixState();
    return JSON.stringify([mix,loader().snapshot().stems.map(s=>[s.id,s.version,runtime().getStem(s.id)?.audio?.dataset.stemMediaGenerationV235])]);
  }
  function safe(){
    return runtime()?.canMeasureMix()&&!window.StonefellowStemLiveRecordingV87?.masterEnabled?.()
      &&loader()?.snapshot().stems.every(s=>s.state==='ready');
  }
  function current(plan){return safe()&&key()===plan.mixKey;}
  async function readPcm({left,right,n,energy,mid},rate,ids,from,signal,retain,inspect){
    if(n<rate*.4)throw Error('Choose a passage with at least 0.4 seconds of playback.');
    const readings=()=>Object.fromEntries(ids.map((id,i)=>[id,{power:energy[i]/n,mid:mid?.[i]/n||0}]));
    if(inspect&&rate===48000)return inspect({length:n,numberOfChannels:2,sampleRate:rate,getChannelData:i=>i?right:left},readings());
    const offline=new OfflineAudioContext(2,Math.round(n*48000/rate),48000);
    const audio=offline.createBuffer(2,n,rate);
    audio.copyToChannel(left.subarray(0,n),0);audio.copyToChannel(right.subarray(0,n),1);
    const src=offline.createBufferSource();src.buffer=audio;src.connect(offline.destination);src.start();
    const buffer=await offline.startRendering();signal.throwIfAborted();
    if(inspect)return inspect(buffer,readings());
    const m=await window.VP3StemAnalysis.measure(buffer,signal);
    if(m.peak===null||m.lufs===null||m.rightPct===null)throw Error('No measurable master signal. Choose a louder passage.');
    retain?.(buffer);
    const levels={};
    ids.forEach((id,i)=>{if(energy[i]>0)levels[id]=Math.round(1000*Math.log10(energy[i]/n))/100;});
    return {from,seconds:m.duration,peak:m.peak,lufs:m.lufs,rightPct:m.rightPct,levels};
  }
  async function pass(from,seconds,moves,stamp,signal,progress,retain,inspect,local=false){
    const r=runtime();
    if(!safe()||stamp!==key())throw Error('Load all audio, finish recording and compare the current mix.');
    r.ensureAudioGraph();
    const ctx=r.getContext();
    if(!ctx?.audioWorklet)throw Error('This browser needs Web Audio worklet support over HTTPS.');
    if(inspect&&seconds*ctx.sampleRate*8>128*1024*1024)throw Error('This live mix exceeds the capture budget. Inspect the saved song instead.');
    const ids=inspect&&!local?[]:loader().snapshot().stems.map(s=>s.id);
    const taps=[r.getMasterSource(),...ids.map(id=>r.getStemCaptureSource(id))];
    if(taps.some(t=>!t))throw Error('Mixer channels are unavailable.');
    if(ctx.state==='suspended')await ctx.resume();
    if(!modules.has(ctx))modules.set(ctx,ctx.audioWorklet.addModule(meterUrl).catch(e=>{modules.delete(ctx);throw e;}));
    await modules.get(ctx);signal.throwIfAborted();
    const node=new AudioWorkletNode(ctx,'vp3-stem-mix-meter',{numberOfInputs:taps.length,numberOfOutputs:1,outputChannelCount:[1],
      processorOptions:{limit:Math.round(seconds*ctx.sampleRate),count:ids.length,local}});
    let timer,pcm;
    const stop=()=>r.pause();
    try{
      if(!r.canMeasureMix()||key()!==stamp)throw Error('Mix changed before playback.');
      r.pause();
      if(!await r.seekTo(from))throw Error('Could not cue the comparison.');
      signal.throwIfAborted();
      taps.forEach((tap,i)=>tap.connect(node,0,i));node.connect(ctx.destination);
      for(const move of moves){
        const stem=r.getStem(move.id);
        if(stem.trimDb!==move.before)throw Error('Trim changed. Compare again.');
        const gain=stem.trimNode.gain;
        gain.cancelScheduledValues(ctx.currentTime);gain.setValueAtTime(10**(move.after/20),ctx.currentTime);
      }
      signal.addEventListener('abort',stop,{once:true});
      await r.play();signal.throwIfAborted();
      if(!r.isPlaying())throw Error('Could not start playback.');
      pcm=await new Promise((resolve,reject)=>{
        const start=performance.now();
        node.onprocessorerror=()=>reject(Error('Master measurement failed.'));
        node.port.onmessage=e=>resolve(e.data);
        node.port.postMessage({type:'start',at:r.getPlaybackAnchor?.()??ctx.currentTime});
        timer=setInterval(()=>{
          const elapsed=(performance.now()-start)/1000;
          progress(Math.min(elapsed,seconds).toFixed(1)+' / '+seconds+' s');
          if(signal.aborted||!r.canMeasureMix()||window.StonefellowStemLiveRecordingV87?.masterEnabled?.()||elapsed>seconds+5)
            reject(Error('Measurement interrupted.'));
          else if(!r.isPlaying())node.port.postMessage('stop');
        },50);
      });
    }finally{
      clearInterval(timer);signal.removeEventListener('abort',stop);r.pause();
      node.port.close();node.disconnect();
      taps.forEach((tap,i)=>{try{tap.disconnect(node,0,i);}catch{}});
      for(const {id} of moves){
        const stem=r.getStem(id);
        if(stem?.trimNode){
          stem.trimNode.gain.cancelScheduledValues(ctx.currentTime);
          stem.trimNode.gain.setValueAtTime(10**(stem.trimDb/20),ctx.currentTime);
        }
      }
      if(r.canMeasureMix())await r.seekTo(from);
    }
    signal.throwIfAborted();progress('Measuring the master…');
    if(inspect&&pcm.n<ctx.sampleRate*(seconds-.075))throw Error('Playback ended early. Start the full mix scan again.');
    const reading=await readPcm(pcm,ctx.sampleRate,ids,from,signal,retain,inspect);
    if(stamp!==key()||!safe())throw Error('Mix changed while playing. Measure again.');
    return reading;
  }
  function show(plan=null){
    if(!safe()||(plan&&!current(plan)))throw Error('Load all current audio and finish recording first.');
    const state=studio().getAgentState(),stamp=key();
    const from=plan?.a.from??(state.loop?.active?state.loop.start:Math.max(0,runtime().getPosition()));
    const remaining=(state.loop?.active?state.loop.end:state.duration)-from;
    if(remaining<.4)throw Error('Move the playhead earlier or extend the loop.');
    const box=document.createElement('dialog');box.className='vp3-stem-analysis vp3-trim-preview';
    box.setAttribute('aria-label','Whole mix');document.body.append(box);
    const add=(tag,text,parent=box)=>{const el=document.createElement(tag);el.textContent=text;parent.append(el);return el;};
    add('h2',plan?'Compare the whole mix':'Measure the whole mix');
    add('p','Playback starts at '+from.toFixed(2)+'s and returns there. Only numerical summaries go to Studio chat.');
    const length=add('select','');length.setAttribute('aria-label','Passage duration');
    for(const time of [15,30,60]){const option=add('option',time+' seconds',length);option.value=time;}
    length.hidden=!!plan;
    const describe=(side,m)=>side+' · '+m.seconds+'s · '+m.peak+' dBFS peak · '+m.lufs+' LUFS · '+m.rightPct+'% right';
    if(plan)plan.labels.forEach(text=>add('p',text));
    const original=add('p',plan?describe('A',plan.a):'');
    const adjusted=add('p','');
    const status=add('p',plan?'Play B to measure the proposed changes.':'The passage ends at the loop or song boundary.');status.setAttribute('role','status');
    const controls=add('div','');
    const button=(text,fn)=>{const b=add('button',text,controls);b.type='button';b.onclick=fn;return b;};
    const playA=button(plan?'Play A':'Play and measure',()=>run(false));
    const playB=button('Play B',()=>run(true));
    const apply=button('Apply B',()=>close('apply'));
    const reject=button('Keep A',()=>close('reject'));
    for(const b of [playB,apply,reject])b.hidden=!plan;
    apply.disabled=reject.disabled=true;
    let active=null,bReading=null,resolve,closed=false;
    const promise=new Promise(done=>{resolve=done;});
    async function run(b){
      if(active||closed)return;
      active=new AbortController();playA.disabled=playB.disabled=length.disabled=apply.disabled=reject.disabled=true;
      status.textContent='Preparing playback…';
      try{
        const seconds=plan?.a.seconds??Math.min(remaining,Number(length.value));
        const m=await pass(from,seconds,b?plan.moves:[],stamp,active.signal,t=>status.textContent=(b?'B · ':'A · ')+t);
        if(!plan){close('measured',m);return;}
        if(b){
          if(Math.abs(m.seconds-plan.a.seconds)>.25)throw Error('Playback length changed. Play B again.');
          adjusted.textContent=describe('B',m);bReading=m;
        }else original.textContent=describe('A',m);
        status.textContent=bReading?'Choose the version you prefer.':'Play B to compare.';
      }catch(e){status.textContent=e.message;bReading=null;}
      finally{
        active=null;playA.disabled=playB.disabled=length.disabled=false;
        apply.disabled=reject.disabled=!bReading;
        if(cancelled)close('cancel');
      }
    }
    let cancelled=false;
    function close(choice,reading){
      if(closed)return;
      if(active&&choice==='cancel'){cancelled=true;active.abort();status.textContent='Restoring the mix…';return;}
      closed=true;box.close();box.remove();
      document.removeEventListener('visibilitychange',dismiss);window.removeEventListener('pagehide',dismiss);
      resolve({choice,reading:reading||bReading,mixKey:stamp});
    }
    function dismiss(){close('cancel');}
    button('Cancel',dismiss);box.oncancel=e=>{e.preventDefault();dismiss();};
    document.addEventListener('visibilitychange',dismiss);window.addEventListener('pagehide',dismiss);
    box.showModal();return promise;
  }
  window.VP3WholeMix=Object.freeze({intent,show,current,key,safe,pass});
})();
