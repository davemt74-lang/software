(()=>{
  'use strict';
  const cfg=window.STONEFELLOW_STEM_STUDIO;
  const workerUrl=document.currentScript?.dataset.worker;
  if(!cfg?.stems||!workerUrl||window.VP3StemAnalysis)return;
  const rows=cfg.stems.filter(row=>Number(row.id)>0&&!row.isEmptyRecordingTrack).map(row=>({...row,id:Number(row.id)}));
  const results=new Map(),issues=new Map(),generations=new Map();
  const media=()=>window.StonefellowStemMediaV235;
  let active=null,dialog,status,list,action;
  const source=id=>media()?.snapshot().stems.find(s=>s.id===Number(id));
  function snapshot(){
    const sources=new Map(media()?.snapshot().stems.map(s=>[s.id,s]));
    return rows.flatMap(row=>{
      const current=sources.get(row.id),data=results.get(row.id);
      return data&&current?.state==='ready'&&data.version===current.version?[data]:[];
    });
  }
  const display=(v,unit)=>v===null?'—':v+unit;
  const bands=['Bass','Low mids','Mids','Presence','Highs'];
  function element(tag,text,parent){
    const node=document.createElement(tag);
    if(text!==null)node.textContent=text;
    parent.append(node);return node;
  }
  function render(){
    if(!dialog?.open)return;
    const data=new Map(snapshot().map(s=>[s.id,s]));
    status.textContent=active?active.label:('Measured '+data.size+' of '+rows.length+' stems');
    action.textContent=active?'Cancel':data.size===rows.length?'Analyze again':data.size?'Analyze remaining':'Analyze stems';
    action.disabled=!rows.length||!!active?.controller.signal.aborted;
    list.replaceChildren();
    for(const row of rows){
      const card=element('article',null,list),m=data.get(row.id);
      element('h3',String(row.name||'Stem '+row.id),card);
      if(!m){element('p',issues.get(row.id)||'Waiting for analysis',card);continue;}
      const grid=element('dl',null,card);
      const pair=(name,value)=>{const box=element('div',null,grid);element('dt',name,box);element('dd',value,box);};
      pair('Sample peak',m.peak===null?'Silent':m.peak+' dBFS at '+m.peakAt+'s');
      pair('Integrated loudness',display(m.lufs,' LUFS'));
      pair('Possible clipping',m.fullScale?m.fullScale+' samples · first at '+m.firstAt+'s':'None detected');
      pair('Quiet time',m.quietPct+'% · longest '+m.longestQuiet+'s');
      pair('Stereo energy',m.channels===1?'Mono':m.rightPct===null?'Silent':(100-m.rightPct).toFixed(1)+'% L / '+m.rightPct.toFixed(1)+'% R');
      const chart=element('div',null,card);chart.className='stem-analysis-bands';
      m.bands.forEach((v,i)=>{
        const label=element('label',bands[i]+' '+v.toFixed(1)+'%',chart);
        const meter=element('progress',null,label);meter.max=100;meter.value=v;
      });
    }
  }
  function measure(audio,signal){
    return new Promise((resolve,reject)=>{
      const worker=new Worker(workerUrl);
      const stop=()=>finish(null,Error('Cancelled'));
      const timer=setTimeout(()=>finish(null,Error('Analysis timed out. Retry this source.')),120000);
      function finish(result,error){
        clearTimeout(timer);signal.removeEventListener('abort',stop);worker.terminate();
        if(error)reject(error);else resolve(result);
      }
      signal.addEventListener('abort',stop,{once:true});
      worker.onmessage=e=>finish(e.data.result,e.data.error&&Error(e.data.error));
      worker.onerror=()=>finish(null,Error('Audio analysis worker unavailable.'));
      try{
        const planes=Array.from({length:audio.numberOfChannels},(_,i)=>audio.getChannelData(i).slice());
        worker.postMessage(planes,planes.map(p=>p.buffer));
      }catch(error){finish(null,error);}
    });
  }
  async function scan(row,signal){
    const current=source(row.id),generation=generations.get(row.id);
    if(current?.state!=='ready'||!current.version)throw Error('Audio unavailable. Load or repair the source first.');
    const maxBytes=128*1024*1024;
    if(!(row.duration>0)||row.duration*48000*4*Math.max(2,Number(row.channels)||2)>maxBytes)
      throw Error('Source exceeds the analysis memory limit or has unknown duration.');
    let blob=await media().getBlob(row.url);
    signal.throwIfAborted();
    if(!blob){
      // The playback pool may be full. Read one approved source without retaining it.
      const response=await media().fetchAudio(row.url,{signal,credentials:'same-origin'});
      const size=Number(response.headers.get('Content-Length'));
      if(response.status!==200||!(size>0&&size<=64*1024*1024)||!/^audio\//i.test(response.headers.get('Content-Type')||'')){
        await response.body?.cancel();
        throw Error('Streaming source unavailable or over 64 MiB.');
      }
      blob=await response.blob();
      if(blob.size!==size)throw Error('Incomplete audio transfer.');
    }
    const context=new OfflineAudioContext(2,1,48000);
    const audio=await context.decodeAudioData(await blob.arrayBuffer());
    signal.throwIfAborted();
    if(audio.sampleRate!==48000||audio.numberOfChannels>2||audio.length*audio.numberOfChannels*4>maxBytes)
      throw Error('Use a shorter mono or stereo source.');
    const values=await measure(audio,signal);
    signal.throwIfAborted();
    if(generations.get(row.id)!==generation||source(row.id)?.state!=='ready')throw Error('Audio changed. Analyze again.');
    results.set(row.id,{id:Number(row.id),version:current.version,...values});
  }
  async function run(){
    if(active)return active.promise;
    if(window.STONEFELLOW_STUDIO_RUNTIME_V87?.isCoreRecording?.())throw Error('Finish recording before analyzing stems.');
    const done=new Set(snapshot().map(m=>m.id));
    if(done.size===rows.length){done.clear();results.clear();}
    const job={controller:new AbortController(),label:'Preparing analysis…'};
    active=job;
    job.promise=(async()=>{
      try{
        for(const [i,row] of rows.entries()){
          if(done.has(Number(row.id)))continue;
          if(job.controller.signal.aborted||window.STONEFELLOW_STUDIO_RUNTIME_V87?.isCoreRecording?.())break;
          issues.delete(row.id);job.label='Analyzing '+(i+1)+' of '+rows.length+' · '+row.name;render();
          try{await scan(row,job.controller.signal);}
          catch(error){if(!job.controller.signal.aborted)issues.set(row.id,error.message||'Could not analyze audio.');}
        }
      }finally{active=null;render();}
      job.controller.signal.throwIfAborted();
      return snapshot();
    })();
    return job.promise;
  }
  const mixKey=()=>{
    const mix=window.StonefellowStemStudioV91.getMixState();
    return JSON.stringify([mix.stems,mix.groups,mix.masterVolume]);
  };
  const setting=(control,value)=>control==='volume'?Math.round(value*10000)/100+'%':value===null?'Off':control==='pan'?(value===0?'Center':Math.round(Math.abs(value)*100)+'% '+(value<0?'left':'right')):value+' dB';
  // Only audition the live Web Audio graph. Never touch the saved mix.
  function current(plan,audition=false){
    const r=window.STONEFELLOW_STUDIO_RUNTIME_V87,s=r?.getStem(plan.stem_id);
    return !!s&&!r.isCoreRecording()&&!window.StonefellowStemLiveRecordingV87?.masterEnabled?.()
      &&(plan.control?plan.mixKey===mixKey():s.trimDb===plan.previous)&&!s.muted&&s.userGain>0
      // Seeking can temporarily drop readyState below HAVE_FUTURE_DATA. During
      // playback retain this measurement until replacement or a media failure.
      &&!s.mediaUnavailable&&!s.audio?.error&&results.get(plan.stem_id)?.version===plan.version
      &&(audition||source(plan.stem_id)?.state==='ready');
  }
  function compare(plan){
    if(!current(plan))throw Error('Audio or trim changed, or recording is active. Request another suggestion.');
    const r=window.STONEFELLOW_STUDIO_RUNTIME_V87;
    r.ensureAudioGraph();
    const stem=r.getStem(plan.stem_id),param=stem.trimNode?.gain,ctx=r.getContext();
    if(!param||!ctx)throw Error('Audio preview unavailable.');
    const pan=plan.control==='pan',effect=Number.isInteger(plan.plugin_index);
    if(pan&&!stem.panNode)throw Error('Stereo panning unavailable.');
    if(effect&&!r.engineeringEffect)throw Error('Reload the editor to preview effects.');
    const format=v=>setting(plan.control,v);
    const box=element('dialog',null,document.body);
    box.className='vp3-stem-analysis vp3-trim-preview';box.setAttribute('aria-label','Compare mix adjustment');
    element('h2',plan.name,box);
    if(plan.control)element('p',plan.label+' · '+plan.reason,box);
    else element('p','Source peak '+plan.peak+' dBFS. Compare input trim in the mix. Only Apply changes the editor.',box);
    const controls=element('div',null,box);
    const button=(title,fn,parent=controls)=>{
      const b=element('button',title,parent);b.type='button';b.onclick=fn;return b;
    };
    let useB=false,value=plan.value,closed=false,started=false;
    const set=next=>{
      if(effect){r.engineeringEffect(plan,next?value:null);return;}
      if(pan){
        if(next)stem.auditionPan=value;else delete stem.auditionPan;
        stem.panNode.pan.setTargetAtTime(next?value:Number(stem.pan.value),ctx.currentTime,.008);
        return;
      }
      param.cancelScheduledValues(ctx.currentTime);param.setTargetAtTime(10**((next?value:stem.trimDb)/20),ctx.currentTime,.008);
    };
    const a=button('A · Original '+format(plan.previous),()=>select(false));
    const b=button('B · Suggested',()=>select(true));
    const play=button('Play',async()=>{
      if(r.isPlaying()){r.pause();return;}
      started=true;play.disabled=true;
      try{await r.play();if(!closed)select(useB);}
      catch{notice.textContent='Playback unavailable. Check the audio sources.';}
      finally{play.disabled=false;}
    });
    const label=element('label','Adjust B '+(plan.label||'trim'),box);
    const slider=element('input',null,label);
    slider.type='range';slider.min=String(plan.min??Math.max(-12,plan.previous-6));slider.max=String(plan.max??plan.previous);slider.step=pan?'0.01':'0.1';slider.value=String(value);
    const notice=element('p','',box);notice.setAttribute('role','status');
    const actions=element('div',null,box);
    const apply=button('Apply B',()=>finish('apply'),actions);
    button('Reject',()=>finish('reject'),actions);
    button('Cancel',()=>finish('cancel'),actions);
    function select(next){
      if(!current(plan,true)){finish('expired');return;}
      useB=next;try{set(next);}catch{finish('expired');return;}
      a.setAttribute('aria-pressed',String(!next));b.setAttribute('aria-pressed',String(next));
      b.textContent='B · '+format(value);
      apply.disabled=plan.control?value===plan.previous:value>=plan.previous;
      apply.textContent=value===plan.value?'Apply B':'Apply adjusted B';
      notice.textContent=plan.control?(next?'B · '+format(value):'A · Original'):(next?'B · Preview':'A · Original')+' · estimated peak '+(plan.peak+(next?value:plan.previous)).toFixed(1)+' dBFS';
    }
    slider.oninput=()=>{value=slider.valueAsNumber;select(true);};
    let resolve;
    const result=new Promise(done=>{resolve=done;});
    function dismiss(){finish('cancel');}
    function finish(choice){
      if(closed)return;
      closed=true;clearInterval(timer);
      window.removeEventListener('pagehide',dismiss);
      document.removeEventListener('visibilitychange',dismiss);
      if(choice!=='cancel'&&!current(plan))choice='expired';
      set(false);
      if(started)r.pause();
      box.close();box.remove();resolve({choice,value});
    }
    const timer=setInterval(()=>{
      if(!current(plan,true))finish('expired');
      else play.textContent=r.isPlaying()?'Pause':'Play';
    },200);
    box.oncancel=dismiss;box.onclose=dismiss;
    window.addEventListener('pagehide',dismiss);
    document.addEventListener('visibilitychange',dismiss);
    box.showModal();select(false);
    return result;
  }
  function install(){
    const header=document.querySelector('.daw-canvas-actions');
    if(!header||!rows.length)return;
    const trigger=element('button','Analyze',header);trigger.type='button';trigger.className='daw-header-button';
    trigger.setAttribute('aria-label','Analyze stems');
    dialog=element('dialog',null,document.body);dialog.className='vp3-stem-analysis';dialog.setAttribute('aria-label','Stem analysis');
    const top=element('header',null,dialog);
    element('h2','Stem analysis',top);
    action=element('button','Analyze stems',top);
    const refine=element('button','Refine mix',top);
    refine.onclick=()=>{
      const agent=window.STONEFELLOW_STEM_AGENT_V131;
      if(active||!agent?.refine||agent.state().state==='thinking'){
        status.textContent='Finish analysis and wait for the Studio agent to be ready.';return;
      }
      dialog.close();agent.refine();
    };
    if(window.VP3StemListening){
      const listen=element('button','AI listening',top);
      listen.onclick=()=>{
        if(active){status.textContent='Finish source analysis first.';return;}
        dialog.close();window.VP3StemListening.open();
      };
    }
    const close=element('button','Close',top);close.onclick=()=>dialog.close();
    status=element('p','',dialog);status.setAttribute('role','status');
    element('p','Original audio before mixer settings. Quiet time uses 50 ms windows below −60 dBFS. Full-scale samples may indicate clipping. Loudness needs at least 0.4 seconds above the gate.',dialog);
    element('p','Band boundaries · 120 Hz, 500 Hz, 2 kHz and 6 kHz. Measurements stay in this tab until you ask the agent. Try “Analyze my mix”, “Suggest EQ”, “Suggest compression”, “Check masking”, “Improve vocal clarity” or “Suggest stereo placement” in Studio chat.',dialog);
    list=element('section',null,dialog);
    trigger.onclick=()=>{dialog.showModal();render();};
    action.onclick=()=>{if(active){active.controller.abort();render();}else run().catch(e=>{status.textContent=e.name==='AbortError'?'Analysis cancelled.':e.message;});};
  }
  for(const event of ['stonefellow:stem-media-online','stonefellow:stem-media-offline']){
    window.addEventListener(event,e=>{
      // Health reports canplay again after every seek. Only a loader refresh
      // or an offline event invalidates an existing source measurement.
      if(event==='stonefellow:stem-media-online'&&e.detail?.build===window.StonefellowStemMediaHealthV235?.build&&e.detail?.build)return;
      const id=Number(e.detail?.stemId);
      generations.set(id,(generations.get(id)||0)+1);
      results.delete(id);issues.delete(id);render();
    });
  }
  window.addEventListener('pagehide',()=>{active?.controller.abort();results.clear();});
  window.VP3StemAnalysis=Object.freeze({run,snapshot,compare,current,mixKey,setting,measure,inspect:async()=>{
    if(active||snapshot().length<rows.length){
      const opened=dialog&&!dialog.open;
      if(opened)dialog.showModal();
      try{await run();}finally{if(opened)dialog.close();}
    }
    return snapshot();
  },cancel:()=>active?.controller.abort()});
  if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',install,{once:true});else install();
})();
