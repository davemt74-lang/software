/* Local microphone features. No raw audio is retained or uploaded by this module. */
(() => {
  'use strict';
  const boot=()=>{
    const adapter=window.VP3_ORB_ADAPTER;if(!adapter||window.VP3VoiceGuard)return;
    let processor=null,source=null,high=null,low=null,mute=null,rate=0,chunks=[],length=0,lastAudio=0,noise=.004,epoch=0,turn=0,learning=null,pendingContext=null,features=null,cachedProfiles=[],cachedAt=0,attachment=null,lastChecked=null;
    let voiceWrite=null,voiceCheck=null;const revokingVoice=new Set();
    const voiceSession=crypto.randomUUID();const prefs=`vp3:voice-filter:${adapter.ownerKey}`;let enabled=true,knownOnly=false,invitation='',invitationUntil=0;
    let policy='auto',profileRead=0,rosterKnown=false;
    const turnContext=()=>adapter.voiceTurnContext?adapter.voiceTurnContext():adapter.liveSensoryContext?.();
    const trainedOn=()=>window.VP3TrainedVoice?.enabled()===true;
    const hasLocal=p=>p.voiceConsent!==false&&p.voiceRecognitionEnabled&&p.voiceProfileReady;
    const hasTrained=p=>p.voiceConsent!==false&&p.voiceTrainedProfile?.embeddings?.length>=3;
    function preferences(raw){
      const p=JSON.parse(raw||'{}');
      enabled=p.enabled!==false;
      // Previous versions wrote knownOnly:false during enrollment, even if
      // nobody chose to allow unknown speakers. Retain explicit Off and Strict.
      policy=['auto','known','all'].includes(p.policy)?p.policy:p.knownOnly?'known':'auto';
      knownOnly=enabled&&policy==='known';
    }
    try{preferences(localStorage.getItem(prefs));}catch(_){}
    const module=()=>features||(features=import(adapter.voiceFeatureUrl).catch(e=>{features=null;throw e;}));
    const panel=document.createElement('section');panel.className='vp3-voice-filter vp3-eyes-group';panel.setAttribute('aria-label','Voice profiles');
    panel.innerHTML=`<h3>Voice profiles</h3>
      <label>Participant<select data-voice-person aria-label="Voice participant"></select></label>
      <label><input type="checkbox" data-voice-consent> This participant agrees to save local voice features for recognition.</label>
      <div class="vp3-eyes-actions"><button type="button" data-voice-learn>Learn this voice</button><button type="button" data-voice-cancel hidden>Cancel voice learning</button><button type="button" data-voice-forget>Forget voice features</button><button type="button" data-voice-revoke hidden>Turn off voice recognition</button></div>
      <p data-voice-status role="status">Agent Voice can match a speaker during listening. Voice features are saved locally.</p>
      <details data-eyes-voice-settings><summary>Voice settings</summary>
        <label><input type="checkbox" data-voice-filter> Filter background noise</label>
        <label><input type="checkbox" data-voice-auto> Automatically filter other speakers after voice setup</label>
        <label><input type="checkbox" data-voice-known> Respond only to learned voices</label>
        <p data-voice-policy></p>
        <div data-eyes-trained-voice></div>
      </details>`;
    const q=s=>panel.querySelector(s),say=t=>{q('[data-voice-status]').textContent=t;window.dispatchEvent(new CustomEvent('vp3:voice-filter-status',{detail:{message:t}}));};
    const mount=()=>{
      const host=document.querySelector('[data-eyes-voice], .vp3-eyes-content:not(.vp3-eyes-tab-pane)');
      if(!host||panel.isConnected)return;
      host.append(panel);
      if(!host.closest('[data-eyes-pane]')?.hidden&&!host.closest('.vp3-eyes-panel')?.hidden)void refresh();
    };mount();
    const mounting=setInterval(()=>{mount();if(panel.isConnected||new URLSearchParams(location.search).get('orb_embed')==='1')clearInterval(mounting);},100);
    window.addEventListener('vp3:voice-filter-remote-status',event=>{q('[data-voice-status]').textContent=String(event.detail?.message||'');});
    function syncPolicy(){
      const active=cachedProfiles.filter(trainedOn()?hasTrained:hasLocal);
      // A short-lived lookup error or revocation must never switch a protected
      // session into open listening in the middle of a turn.
      knownOnly=enabled&&(policy==='known'||(policy==='auto'&&(knownOnly||cachedProfiles.some(p=>hasLocal(p)||hasTrained(p)))));
      q('[data-voice-filter]').checked=enabled;
      q('[data-voice-auto]').checked=policy==='auto';
      q('[data-voice-known]').checked=knownOnly;
      const mode=trainedOn()?'Trained':'Lightweight';
      q('[data-voice-policy]').textContent=!enabled?'Background filtering is off.':
        !rosterKnown?'Checking local voice profiles…':
        knownOnly&&!active.length?mode+' matching has no usable profile. Review the selected voice settings or learn a voice.':
        mode+' matching · '+active.length+' ready on this device. '+(knownOnly?'Other speakers are ignored.':
        policy==='auto'?'Learn a voice to filter other speakers.':'Unrecognized speakers can also speak to Chat.');
      if(enabled&&!trainedOn()&&active.some(p=>p.voiceProfileLegacy)){
        q('[data-voice-policy]').textContent+=' Earlier profiles may miss speech. Choose Learn this voice and record three phrases to update one.';
      }
    }
    const strict=()=>enabled&&(knownOnly||(policy==='auto'&&!rosterKnown));
    function changed(){
      syncPolicy();
      if(!enabled)detach();else clear();
      window.dispatchEvent(new CustomEvent('vp3:voice-filter-change',{detail:{enabled}}));
    }
    window.addEventListener('vp3:voice-engine-changed',changed);
    function persist(){
      try{localStorage.setItem(prefs,JSON.stringify({enabled,knownOnly,policy}));}catch(_){}
      changed();
    }
    syncPolicy();
    function showVoiceControls(){
      const id=q('[data-voice-person]').value,revoke=q('[data-voice-revoke]');
      revoke.hidden=!adapter.revokeLocalRecognition||!cachedProfiles.some(p=>String(p.id)===id&&p.voiceConsent===true);
      revoke.disabled=revokingVoice.has(id);
      q('[data-voice-cancel]').hidden=!learning&&!startingId;
    }
    async function profiles(){
      const serial=++profileRead;
      const rows=(await adapter.loadVoiceProfiles()).filter(p=>!revokingVoice.has(String(p.id)));
      // Only the most recently requested roster may update the display.
      if(serial===profileRead){
        cachedProfiles=rows;cachedAt=Date.now();rosterKnown=true;syncPolicy();
      }
      return rows;
    }
    async function refresh(){
      try{
        const rows=await profiles(),select=q('[data-voice-person]'),selected=select.value;
        select.replaceChildren(...rows.map(p=>{
          const local=p.voiceProfileLegacy?' · earlier voice profile':p.voiceProfileReady?' · learned':'';
          const trained=p.voiceTrainedProfile?.embeddings?.length>=3?' · trained samples saved':'';
          return new Option(p.name+local+trained,p.id);
        }));
        if(rows.some(p=>String(p.id)===selected))select.value=selected;
        showVoiceControls();
      }catch(_){say('Voice participant list is unavailable.');}
    }
    window.addEventListener('vp3:eyes-tab-shown',event=>{if(event.detail?.id==='participants'&&panel.isConnected)void refresh();});
    document.addEventListener('vp3:voice-setup-progress',event=>{if(event.detail?.state==='saved'&&panel.isConnected)void refresh();});
    q('[data-voice-filter]').addEventListener('change',()=>{
      enabled=q('[data-voice-filter]').checked;
      if(!enabled){voiceCheck?.abort.abort();window.VP3VoiceEnrollment?.cancel?.();cancelEnrollment();}
      persist();
    });
    q('[data-voice-auto]').addEventListener('change',()=>{
      policy=q('[data-voice-auto]').checked?'auto':knownOnly?'known':'all';
      enabled=true;knownOnly=policy==='known';persist();void refresh();
    });
    q('[data-voice-known]').addEventListener('change',()=>{
      policy=q('[data-voice-known]').checked?'known':'all';
      enabled=true;persist();void refresh();
    });
    let enrollmentSerial=0,startingId='',enrollmentEnd=null;
    function releaseEnrollment(){const end=enrollmentEnd;enrollmentEnd=null;end?.();}
    function cancelEnrollment(){enrollmentSerial++;startingId='';learning=null;q('[data-voice-consent]').checked=false;clear();releaseEnrollment();showVoiceControls();}
    q('[data-voice-person]').addEventListener('change',()=>{cancelEnrollment();window.VP3AgentOrb?.cancelVoiceEnrollment?.();});
    q('[data-voice-cancel]').addEventListener('click',()=>{
      cancelEnrollment();window.VP3AgentOrb?.cancelVoiceEnrollment?.();say('Voice learning cancelled.');
    });
    q('[data-voice-consent]').addEventListener('change',()=>{
      if(!q('[data-voice-consent]').checked){cancelEnrollment();window.VP3AgentOrb?.cancelVoiceEnrollment?.();return;}
      void startLearning();
    });
    async function beginEnrollment(id){
      id=String(id);if(startingId===id||learning?.id===id)return;
      voiceCheck?.abort.abort();
      const serial=++enrollmentSerial;startingId=id;q('[data-voice-consent]').checked=true;showVoiceControls();
      try{
        await refresh();const p=(await profiles()).find(p=>String(p.id)===id);
        if(serial!==enrollmentSerial||!q('[data-voice-consent]').checked)return;
        if(!p)throw Error('Choose an existing participant.');
        q('[data-voice-person]').value=id;enabled=true;q('[data-voice-filter]').checked=true;persist();learning={id,epoch,consentRevision:p.consentRevision};
        say(window.VP3TrainedVoice?.enabled()?'Speak three clean phrases of at least three seconds each, alone and without music.':'Speak three short phrases, alone and without music. Each clean phrase adds one local sample.');
        const end=await adapter.beginVoiceEnrollment?.();
        if(serial!==enrollmentSerial){end?.();return;}
        enrollmentEnd=typeof end==='function'?end:null;if(!enrollmentEnd)adapter.listen();
      }catch(error){if(serial===enrollmentSerial){cancelEnrollment();say(String(error.message||'Voice enrollment is unavailable.'));}}
      finally{if(serial===enrollmentSerial){startingId='';showVoiceControls();}}
    }
    async function startLearning(){
      const id=q('[data-voice-person]').value;
      if(!id||!q('[data-voice-consent]').checked)return say('Choose a participant and allow local voice features first.');
      if(window.VP3AgentOrb?.startVoiceEnrollment?.(id)){q('[data-voice-consent]').checked=false;say('Voice learning opened in the existing chat. Speak three clean phrases.');return;}
      await beginEnrollment(id);
    }
    q('[data-voice-learn]').addEventListener('click',()=>void startLearning());
    q('[data-voice-forget]').addEventListener('click',async()=>{
      const id=q('[data-voice-person]').value;if(!id)return;
      const p=cachedProfiles.find(p=>String(p.id)===id);
      if(voiceCheck?.id===id)voiceCheck.abort.abort();
      cancelEnrollment();window.VP3VoiceEnrollment?.cancel?.();window.VP3AgentOrb?.cancelVoiceEnrollment?.();
      try{
        await adapter.forgetVoice(id);
        window.dispatchEvent(new CustomEvent('vp3:participant-forgotten',{detail:{id,name:p?.name||''}}));
        await refresh();say('Local voice features removed. Participant names and visual samples are preserved.');
      }catch(_){say('Voice features could not be removed.');}
    });
    q('[data-voice-revoke]').addEventListener('click',async()=>{
      const id=q('[data-voice-person]').value;if(!id||revokingVoice.has(id))return;
      revokingVoice.add(id);if(voiceCheck?.id===id)voiceCheck.abort.abort();
      cancelEnrollment();window.VP3VoiceEnrollment?.cancel?.();window.VP3AgentOrb?.cancelVoiceEnrollment?.();
      try{await adapter.revokeLocalRecognition(id,'voice');say('Voice recognition turned off.');}
      catch(error){say(String(error.message||'Voice recognition could not be turned off.'));}
      finally{revokingVoice.delete(id);await refresh();}
    });
    function clear(){
      for(const frame of chunks)frame.data.fill(0);
      voiceWrite?.abort();chunks=[];length=0;lastAudio=0;pendingContext=null;epoch++;
      window.VP3TrainedVoice?.clear();window.VP3ParticipantContinuity?.clearSpeaker?.();
    }
    function detach(keepLearning=false){if(!keepLearning&&guidedCapture?.started)guidedSerial++;if(!keepLearning&&voiceCheck?.started&&!voiceCheck.closing)voiceCheck.abort.abort();clear();attachment=null;if(keepLearning&&learning)learning.epoch=epoch;else {learning=null;enrollmentSerial++;startingId='';releaseEnrollment();showVoiceControls();}for(const n of [processor,source,high,low,mute])try{n?.disconnect();}catch(_){}if(processor)processor.onaudioprocess=null;processor=source=high=low=mute=null;}
    function attach(stream,context){
      if(attachment?.stream===stream&&attachment?.context===context&&processor&&enabled)return true;
      detach(true);noise=.004;if(!enabled||!stream||!context?.createScriptProcessor)return false;
      void module().catch(()=>{});void profiles().catch(()=>{});
      try{attachment={stream,context};rate=context.sampleRate;source=context.createMediaStreamSource(stream);high=context.createBiquadFilter();high.type='highpass';high.frequency.value=100;low=context.createBiquadFilter();low.type='lowpass';low.frequency.value=Math.min(7600,rate*.45);processor=context.createScriptProcessor(2048,1,1);mute=context.createGain();mute.gain.value=0;source.connect(high);high.connect(low);low.connect(processor);processor.connect(mute);mute.connect(context.destination);
        processor.onaudioprocess=event=>{const data=event.inputBuffer.getChannelData(0),copy=Float32Array.from(data);let power=0;for(const n of copy)power+=n*n;const rms=Math.sqrt(power/copy.length);if(rms<Math.max(.012,noise*1.7))noise=noise*.97+Math.max(.001,rms)*.03;const capture=guidedCapture||voiceCheck;
          if(capture?.frames){capture.frames.push({data:copy,rms});return;}
          if(capture?.started)return;
          chunks.push({data:copy,rms});length+=copy.length;while(length>rate*10&&chunks.length>1)length-=chunks.shift().data.length;lastAudio=performance.now();};return true;
      }catch(_){detach();say('Local voice filtering is unavailable in this browser.');return false;}
    }
    let guidedSession='',guidedCapture=null,guidedSerial=0,guidedMuteUntil=0;
    const guidedCurrent=token=>guidedSession&&token===guidedSerial&&!document.hidden;
    function captureAborted(){return new DOMException('Voice recording stopped.','AbortError');}
    function captureWait(ms,signal){
      return new Promise(resolve=>{
        const done=()=>{clearTimeout(timer);signal.removeEventListener('abort',done);resolve();};
        const timer=setTimeout(done,ms);
        if(signal.aborted)done();
        else signal.addEventListener('abort',done,{once:true});
      });
    }
    function mergePcm(frames){
      const pcm=new Float32Array(frames.reduce((size,frame)=>size+frame.data.length,0));let offset=0;
      for(const {data} of frames){pcm.set(data,offset);offset+=data.length;}
      return pcm;
    }
    const speechFrames=frames=>frames.filter(frame=>frame.rms>=Math.max(.008,noise*2.5));
    async function capturePcm(marker,current,onProgress,{resumeListening=false}={}){
      const signal=marker.abort.signal;
      let abort;
      const cancelled=new Promise(resolve=>{abort=()=>resolve(null);signal.addEventListener('abort',abort,{once:true});});
      try{
        if(!current())throw captureAborted();
        const pending=Promise.resolve(adapter.beginVoiceEnrollment?.({pcmOnly:true,resumeListening,signal})).then(finish=>{
          if(!current()){finish?.();return null;}
          marker.finish=finish;
          return finish;
        });
        const finish=await Promise.race([cancelled,pending]);
        if(!current())throw captureAborted();
        if(typeof finish!=='function')throw Error('Microphone unavailable. Open Chat, turn on Agent Voice, and check microphone access.');
        const start=Date.now();
        while(!processor||!rate){
          if(!current())throw captureAborted();
          if(Date.now()-start>10000)throw Error('Microphone audio did not become ready. Check microphone access and try again.');
          await captureWait(50,signal);
        }
        if(!current())throw captureAborted();
        marker.started=true;marker.frames=[];chunks=[];length=0;lastAudio=0;const sampleRate=rate;
        for(let second=0;second<5;second++){
          onProgress(second);
          await captureWait(1000,signal);
          if(!current())throw captureAborted();
        }
        const frames=marker.frames;marker.frames=null;onProgress(5);
        return {frames,sampleRate};
      }finally{signal.removeEventListener('abort',abort);}
    }
    async function captureGuidedSample({session,engine='trained',isCurrent=()=>true,onProgress=()=>{}}){
      const trained=engine==='trained';
      if(!['trained','lightweight'].includes(engine)||guidedSession!==session||guidedCapture||voiceCheck||learning
        ||(window.VP3TrainedVoice?.enabled()===true)!==trained)throw Error('Voice learning is not ready. Check the selected voice settings.');
      const token=++guidedSerial,marker={abort:new AbortController()};
      const current=()=>!marker.abort.signal.aborted&&guidedCurrent(token)&&guidedCapture===marker&&isCurrent();
      guidedCapture=marker;
      let expired=false,stop;
      const deadline=setTimeout(()=>{expired=true;marker.abort.abort();},20000);
      const stopped=new Promise((_,reject)=>{
        stop=()=>reject(expired?Error('Voice sample timed out. Check your microphone and try again.'):captureAborted());
        marker.abort.signal.addEventListener('abort',stop,{once:true});
      });
      const capture=async()=>{
        const {frames,sampleRate}=await capturePcm(marker,current,onProgress);
        const pcm=mergePcm(frames);
        let result;
        if(trained)result=await window.VP3TrainedVoice.extract(pcm,sampleRate,{enrollment:true});
        else{
          const qualityLib=await import(new URL('./voice-trained-core.js',new URL(adapter.voiceFeatureUrl,location.href)).href);
          const quality=qualityLib.assessPcm(pcm,sampleRate,{enrollment:true});
          if(!quality.ok)throw Error(quality.message);
          const clean=speechFrames(frames),speech=mergePcm(clean);
          if(speech.length<sampleRate*1.5)throw Error('Speak clearly for several seconds.');
          const lib=await module();
          result={quality,embedding:lib.voiceEmbeddingFromPcm(speech,sampleRate)};
        }
        if(!current())throw captureAborted();
        if((window.VP3TrainedVoice?.enabled()===true)!==trained)throw Error('Voice settings changed. Start the improvement again.');
        if(!result.embedding)throw Error(result.quality?.message||'That sample could not be learned. Try a clear five-second phrase.');
        return {embedding:result.embedding,pcm,sampleRate,quality:result.quality};
      };
      try{return await Promise.race([capture(),stopped]);}
      finally{
        if(marker.abort.signal.aborted&&trained)window.VP3TrainedVoice?.clear();
        marker.abort.signal.removeEventListener('abort',stop);
        clearTimeout(deadline);
        if(guidedCapture===marker)guidedCapture=null;
        chunks=[];length=0;guidedMuteUntil=guidedSession?Date.now()+5000:0;marker.finish?.();
      }
    }
    async function testRecognition({id,signal,onProgress=()=>{}}){
      if(!enabled)return {status:'filter-off'};
      if(voiceCheck||learning||startingId||guidedSession||guidedCapture||adapter.busy?.())return {status:'busy'};
      if(!adapter.loadVoiceProfiles||!adapter.beginVoiceEnrollment)return {status:'microphone-unavailable'};
      const marker={id:String(id),abort:new AbortController()};
      const abort=()=>marker.abort.abort();
      const current=()=>voiceCheck===marker&&!marker.abort.signal.aborted&&!signal?.aborted&&!document.hidden;
      voiceCheck=marker;
      signal?.addEventListener('abort',abort,{once:true});
      let expired=false,phase='profile';
      const deadline=setTimeout(()=>{expired=true;abort();},20000);
      const trained=window.VP3TrainedVoice?.enabled()===true;
      const read=async()=>(await adapter.loadVoiceProfiles({signal:marker.abort.signal})).filter(person=>!revokingVoice.has(String(person.id)));
      const getPerson=rows=>rows.find(person=>String(person.id)===marker.id);
      const ready=person=>trained?person?.voiceTrainedProfile?.embeddings?.length>=3:person?.voiceProfileReady===true;
      const check=async()=>{
        try{
          if(!current())return {status:'cancelled'};
          const selected=getPerson(await read());
          if(!current())return {status:expired?'timeout':'cancelled'};
          if(!selected)return {status:'missing'};
          if(!selected.voiceConsent)return {status:'consent-off'};
          if(!ready(selected))return {status:trained?'needs-trained-profile':selected.voiceTrainedProfile?.embeddings?.length>=3?'trained-off':'needs-profile'};
          clear();phase='microphone';
          const {frames,sampleRate}=await capturePcm(marker,current,onProgress,{resumeListening:true});
          const clean=speechFrames(frames);
          if(clean.reduce((sum,frame)=>sum+frame.data.length,0)<sampleRate*.45)return {status:'no-speech'};
          // The one-shot recording uses the same feature extraction and matchers as Agent Voice.
          phase='matching';
          const first=frames.indexOf(clean[0]),last=frames.indexOf(clean.at(-1));
          const pcm=mergePcm(trained?frames.slice(Math.max(0,first-1),last+2):clean);
          if(steadyOrClipped(pcm,sampleRate))return {status:'sample-quality',message:'Use a quiet room and a natural speaking voice.'};
          const lib=await module();
          if(!current())return {status:expired?'timeout':'cancelled'};
          const result=trained?await window.VP3TrainedVoice.extract(pcm,sampleRate):null;
          const embedding=trained?result.embedding:lib.voiceEmbeddingFromPcm(pcm,sampleRate);
          if(!current())return {status:expired?'timeout':'cancelled'};
          if(!embedding)return {status:'sample-quality',message:result?.quality?.message};
          phase='profile';
          const rows=await read(),profile=getPerson(rows);
          if(!current())return {status:expired?'timeout':'cancelled'};
          if(!profile?.voiceConsent||profile.consentRevision!==selected.consentRevision||!ready(profile))return {status:'consent-changed'};
          phase='matching';
          const match=trained?await window.VP3TrainedVoice.match(embedding,rows):localMatch(lib,pcm,embedding,rows,sampleRate);
          if(!current())return {status:expired?'timeout':'cancelled'};
          if((window.VP3TrainedVoice?.enabled()===true)!==trained)return {status:'engine-changed'};
          if(!match.matched)return {status:match.ambiguous||match.reason==='ambiguous'?'ambiguous':'unrecognized'};
          return {status:String(match.participant.id)===marker.id?'matched':'different',name:match.participant.name};
        }catch(error){
          if(expired)return {status:'timeout'};
          if(!current()||error.name==='AbortError')return {status:'cancelled'};
          return {status:phase==='profile'?'profiles-unavailable':phase==='microphone'?'microphone-unavailable':'matcher-unavailable'};
        }
      };
      let onAbort;
      const stopped=new Promise(resolve=>{
        onAbort=()=>resolve({status:expired?'timeout':'cancelled'});
        if(marker.abort.signal.aborted)onAbort();
        else marker.abort.signal.addEventListener('abort',onAbort,{once:true});
      });
      try{return await Promise.race([check(),stopped]);}
      finally{
        marker.abort.signal.removeEventListener('abort',onAbort);
        marker.closing=true;clearTimeout(deadline);signal?.removeEventListener('abort',abort);
        try{marker.finish?.();}finally{if(voiceCheck===marker)voiceCheck=null;}
      }
    }
    // Select the latest utterance. Quiet gaps between speakers must not
    // splice an earlier match into a different voice's command.
    function utterance(frames){
      const threshold=Math.max(.008,noise*2.5);
      let first=-1,last=-1,gap=0;
      for(let i=frames.length-1;i>=0;i--){
        if(frames[i].rms>=threshold){
          if(last===-1)last=i;
          first=i;gap=0;
        }else if((gap+=frames[i].data.length)>rate*(last===-1?2.4:.75))break;
      }
      if(first<0)return [];
      return frames.slice(Math.max(0,first-1),last+2);
    }
    function steadyOrClipped(pcm,sampleRate=rate){
      if(!sampleRate||pcm.length<sampleRate*.45)return false;
      const step=Math.round(sampleRate*.02),levels=[];
      let clipped=0;
      for(let i=0;i+step<=pcm.length;i+=step){
        let sum=0;
        for(let j=i;j<i+step;j++){
          const sample=pcm[j];sum+=sample*sample;
          if(Math.abs(sample)>=.995)clipped++;
        }
        levels.push(Math.sqrt(sum/step));
      }
      levels.sort((a,b)=>a-b);
      if(clipped>pcm.length*.01)return 'clipping';
      return levels[Math.floor(.85*levels.length)]<1.12*levels[Math.floor(.15*levels.length)]?'steady-noise':false;
    }
    function localMatch(lib,pcm,embedding,people,sampleRate=rate){
      const match=lib.bestVoiceParticipantMatch(embedding,people);
      if(!match.matched||pcm.length<sampleRate*1.2)return match;
      // A strong aggregate match must not authorize a different person at
      // the end of a mixed turn. Compare each half with the same references.
      const middle=Math.floor(pcm.length/2);
      for(const segment of [pcm.subarray(0,middle),pcm.subarray(middle)]){
        const part=lib.bestVoiceParticipantMatch(lib.voiceEmbeddingFromPcm(segment,sampleRate),people);
        if(part.ambiguous||part.similarity<.78||(part.matched&&part.participant.id!==match.participant.id))
          return {matched:false,ambiguous:true,reason:'mixed'};
      }
      return match;
    }
    async function evaluateVoice(text,isCurrent=()=>true){
      const ownerChat=adapter.isMainChat?.()===true,scope=ownerChat?turnContext():null;
      const historyBinding=scope?{...scope}:null;
      if(voiceCheck)return {allowed:false,reason:'recognition-check'};
      if(guidedSession||Date.now()<guidedMuteUntil)return {allowed:false,learning:true,reason:'guided-enrollment'};
      if(/^(?:that['’]s not me|that is not me|you have the wrong person)[.!]?$/i.test(String(text).trim())){pendingContext=null;return {allowed:true,reason:'participant-correction'};}
      const turnSerial=++turn;voiceWrite?.abort();
      if(window.VP3ParticipantContinuity?.beginVoiceAttribution)window.VP3ParticipantContinuity.beginVoiceAttribution();else window.VP3ParticipantContinuity?.clearSpeaker?.();
      lastChecked={text:String(text),at:Date.now()};
      if(Date.now()<invitationUntil&&((invitation==='name'&&window.VP3EyesCore?.explicitIntroductionName(text))||(invitation==='visual-consent'&&window.VP3EyesCore?.visualReply(text)))){invitation='';pendingContext=null;return {allowed:true,reason:'invited-introduction'};}
      pendingContext=null;
      if(/^(?:stop|cancel|pause|stop listening|stop the microphone)[.!]?$/i.test(String(text).trim())
        &&!window.VP3_MUSIC_CHAT_V1?.command?.(String(text)))return {allowed:true};
      if(window.VP3AgentEyes?.expectingIntroduction?.()&&window.VP3EyesCore?.explicitIntroductionName(text))return {allowed:true,reason:'invited-introduction'};if(!enabled)return {allowed:true};const token=epoch;
      const current=()=>token===epoch&&turnSerial===turn&&isCurrent()&&(!ownerChat
        ||historyBinding&&JSON.stringify(historyBinding)===JSON.stringify(turnContext()));
      const captured=utterance(chunks),hadFrames=chunks.length>0;chunks=[];length=0;
      if(!captured.length&&hadFrames&&lastAudio&&performance.now()-lastAudio<=2200)return {allowed:false,reason:'noise',noiseKind:'quiet'};
      if(!rate||!captured.length||performance.now()-lastAudio>2200){if(strict())say('No current microphone evidence. Please speak again.');return {allowed:!strict(),reason:'unavailable'};}
      const clean=speechFrames(captured);const count=clean.reduce((n,c)=>n+c.data.length,0);
      if(count<rate*.12){say('Background noise ignored. Listening continues.');return {allowed:false,reason:'noise',noiseKind:'too-short'};}
      const trained=window.VP3TrainedVoice?.enabled()===true;
      // Trained embeddings need natural within-utterance timing, including pauses. Never join separate turns.
      const first=captured.indexOf(clean[0]),last=captured.indexOf(clean.at(-1));
      const rowsForMatch=trained?captured.slice(Math.max(0,first-1),last+2):clean;
      const pcm=mergePcm(rowsForMatch);
      const noiseKind=steadyOrClipped(pcm);
      if(noiseKind){say('Steady or clipped audio ignored. Listening continues.');return {allowed:false,reason:'noise',noiseKind};}
      const lib=await module();if(!current())return {allowed:false,reason:'cancelled'};
      const result=trained?await window.VP3TrainedVoice.extract(pcm,rate,{enrollment:!!learning}):null;
      if(!current())return {allowed:false,reason:'cancelled'};
      if(trained&&!result.embedding){say(result.quality?.reason==='too-short'?'That phrase is too short to identify a speaker. Try “Hello Longfellow, this is my normal speaking voice.”':result.quality?.message||'No trained voice match is available.');return {allowed:!strict(),reason:result.quality?.reason||'unavailable'};}
      const embedding=trained?result.embedding:lib.voiceEmbeddingFromPcm(pcm,rate),rows=await profiles();if(!current())return {allowed:false,reason:'cancelled'};
      if(learning&&learning.epoch===token&&embedding&&q('[data-voice-consent]').checked){
        const selected=learning,controller=new AbortController();
        const saving=()=>current()&&learning===selected&&q('[data-voice-consent]').checked;
        voiceWrite=controller;
        try{
          const saved=await adapter[trained?'saveTrainedVoiceSample':'saveVoiceSample']({
            id:selected.id,embedding,consentRevision:selected.consentRevision,isCurrent:saving,signal:controller.signal
          });
          if(!saving())return {allowed:false,reason:'cancelled'};
          selected.consentRevision=saved.consentRevision;
          if(saved.voiceProfileReady){
            learning=null;q('[data-voice-consent]').checked=false;releaseEnrollment();
            showVoiceControls();void refresh();
            say(saved.name+' voice learned. Local matches remain provisional.');
          }else say(saved.voiceEmbeddings.length+' of 3 local voice samples saved.');
        }catch(error){
          if(!saving()||controller.signal.aborted||error.name==='AbortError')return {allowed:false,reason:'cancelled'};
          cancelEnrollment();say(String(error.message||'Voice sample could not be saved.'));
        }finally{if(voiceWrite===controller)voiceWrite=null;}
        return {allowed:false,learning:true,reason:'enrollment'};
      }
      const eligible=rows.filter(p=>p.voiceConsent!==false);
      const match=trained?await window.VP3TrainedVoice.match(embedding,eligible):localMatch(lib,pcm,embedding,eligible);
      if(!current()||trainedOn()!==trained)return {allowed:false,reason:'cancelled'};
      if(!match.matched){say((match.ambiguous||match.reason==='ambiguous')?'Speaker is ambiguous. No participant was assigned.':knownOnly?'Unknown voice ignored. Listening continues.':'Unrecognized speaker. No participant was assigned.');return {allowed:!strict(),reason:match.ambiguous?'ambiguous':'unknown',noiseKind:match.reason==='mixed'?'mixed':undefined,confidence:match.similarity};}
      const note=adapter.voiceParticipantNote?await adapter.voiceParticipantNote(String(match.participant.id)).catch(()=>''):'';
      if(!current())return {allowed:false,reason:'cancelled'};
      // Check consent again after all other asynchronous work.
      const fresh=(await profiles()).find(p=>p.id===match.participant.id&&(trained?window.VP3TrainedVoice.readyProfile(p):p.voiceRecognitionEnabled&&p.voiceProfileReady));
      if(!current()||!fresh||fresh.voiceConsent===false||fresh.consentRevision!==match.participant.consentRevision||trained!==trainedOn())return {allowed:false,reason:'revoked'};
      const person={participant_id:String(fresh.id),display_name:fresh.name};
      const attribution=window.VP3ParticipantContinuity?.assessVoice(person);
      if(attribution&&!attribution.accepted){say('Speaker attribution is uncertain. No participant assigned.');return {allowed:!strict(),reason:attribution.reason};}
      if(window.VP3ParticipantContinuity?.confirmedVoice)window.VP3ParticipantContinuity.confirmedVoice({participant_id:String(fresh.id),display_name:fresh.name});else window.VP3ParticipantUpdates?.heard({participant_id:String(fresh.id)});
      pendingContext={text:String(text),at:Date.now(),historyBinding,trained,revision:fresh.consentRevision,value:{conversation_note:String(note).slice(0,1000),participant_id:String(fresh.id),display_name:String(fresh.name).slice(0,120),source:'local_voice_similarity',confidence:match.similarity,authentication_authority:false}};
      if(!ownerChat||historyBinding?.conversation_id>0){
        void Promise.resolve(adapter.recordEyes?.({event_id:crypto.randomUUID(),session_id:voiceSession,track_id:crypto.randomUUID(),event_type:'voice_turn',participant_id:String(fresh.id),display_name:fresh.name,identity_source:'local_voice_similarity',authentication_authority:false,...(historyBinding?{conversation_id:historyBinding.conversation_id}:{})})).catch(()=>{});
      }
      say(`Last voice match: ${fresh.name} · provisional ${trained?'trained':'local'} match.`);return {allowed:true,participant:pendingContext.value};
    }
    async function check(text,isCurrent=()=>true){const task=evaluateVoice(text,isCurrent),record=lastChecked;try{return await task;}finally{if(lastChecked===record&&record)record.at=Date.now();}}
    // Routing can outlive the local match. Check the same profile, consent
    // revision, tab and conversation before consuming that one-use context.
    async function takeVerifiedContext(text){
      const pending=pendingContext;
      if(!pending||pending.text!==String(text)||Date.now()-pending.at>=5000)return null;
      const id=pending.value.participant_id;
      const rows=await profiles().catch(()=>[]);
      if(pending!==pendingContext)return null;
      const current=rows.find(row=>String(row.id)===id);
      if(!enabled||revokingVoice.has(id)||!current||current.voiceConsent===false||pending.trained!==trainedOn()||current.consentRevision!==pending.revision
        ||(pending.trained?!window.VP3TrainedVoice?.readyProfile(current):!current.voiceRecognitionEnabled||!current.voiceProfileReady)
        ||(pending.historyBinding&&JSON.stringify(pending.historyBinding)!==JSON.stringify(turnContext()))){
        pendingContext=null;
        return null;
      }
      return takeContext(text);
    }
    function takeContext(text){const p=pendingContext;pendingContext=null;if(!p||Date.now()-p.at>=5000||p.text!==String(text))return null;return window.VP3ParticipantContinuity&&!window.VP3ParticipantContinuity.assessVoice(p.value,{notify:false}).accepted?null:p.value;}
    function reset(){clear();if(learning)learning.epoch=epoch;}
    async function matchInterruption(evidence){
      const reject=reason=>{if(evidence)evidence.reason=reason;return false;};
      const token=epoch,serial=turn,trained=trainedOn(),ownerChat=adapter.isMainChat?.()===true;
      const scope=ownerChat?turnContext():null;
      const current=()=>token===epoch&&serial===turn&&enabled&&trained===trainedOn()
        &&(!ownerChat||scope&&JSON.stringify(scope)===JSON.stringify(turnContext()));
      const sample=utterance(chunks),clean=speechFrames(sample);
      if(!rate)return reject('unavailable');
      if(!clean.length)return reject('quiet');
      if(performance.now()-lastAudio>700)return reject('stale-audio');
      if(!current())return reject('cancelled');
      const pcm=mergePcm(trained?sample:clean);
      if(pcm.length<rate*(trained?1.5:.45))return reject('too-short');
      const noiseKind=steadyOrClipped(pcm);
      if(noiseKind)return reject(noiseKind);
      try{
        const lib=await module();
        if(!current())return reject('cancelled');
        const vector=trained?(await window.VP3TrainedVoice.extract(pcm,rate)).embedding:lib.voiceEmbeddingFromPcm(pcm,rate);
        if(!vector||!current())return reject(!vector?'unavailable':'cancelled');
        const rows=(await profiles()).filter(p=>p.voiceConsent!==false);
        if(!current())return reject('cancelled');
        if(!strict())return true;
        const match=trained?await window.VP3TrainedVoice.match(vector,rows):localMatch(lib,pcm,vector,rows);
        if(!current())return reject('cancelled');
        if(evidence)evidence.confidence=match.similarity;
        if(!match.matched)return reject(match.reason==='mixed'?'mixed':match.ambiguous||match.reason==='ambiguous'?'ambiguous':'unknown');
        if(revokingVoice.has(String(match.participant.id)))return reject('revoked');
        const person={participant_id:String(match.participant.id),display_name:match.participant.name};
        if(!window.VP3ParticipantContinuity)return true;
        const assessment=window.VP3ParticipantContinuity.assessVoice(person,{notify:false});
        return assessment.accepted||reject(assessment.reason);
      }catch(_){return reject('speaker-check-failed');}
      finally{pcm.fill(0);}
    }
    function canInterrupt(evidence){
      if(voiceCheck||learning||guidedSession){
        if(evidence)evidence.reason=voiceCheck?'recognition-check':'enrollment';
        return false;
      }
      if(!enabled||policy==='all'||(!strict()&&Date.now()-cachedAt<5000))return true;
      return matchInterruption(evidence);
    }
    window.VP3VoiceGuard={beginGuidedSession:session=>{voiceCheck?.abort.abort();cancelEnrollment();enabled=true;q('[data-voice-filter]').checked=true;persist();guidedSession=String(session);guidedSerial++;},endGuidedSession:session=>{if(guidedSession===session){guidedSession='';guidedSerial++;guidedCapture?.abort.abort();guidedCapture?.finish?.();guidedMuteUntil=0;window.VP3ConversationControls?.endEnrollmentSession?.();chunks=[];length=0;window.VP3TrainedVoice?.clear();}},captureGuidedSample,testRecognition,enrolling:()=>!!learning,attach,detach,check,takeContext,takeVerifiedContext,hasRecognizedTurn:text=>!!pendingContext&&pendingContext.text===String(text)&&Date.now()-pendingContext.at<5000&&(!window.VP3ParticipantContinuity||window.VP3ParticipantContinuity.assessVoice(pendingContext.value,{notify:false}).accepted),wasVoiceTurn:text=>!!lastChecked&&lastChecked.text===String(text)&&Date.now()-lastChecked.at<5000,clear,beginEnrollment,canInterrupt,inviteIntroduction:mode=>{invitation=['name','visual-consent'].includes(mode)?mode:'';invitationUntil=Date.now()+90000;},cancelEnrollment,reset,isKnownOnly:strict,isEnabled:()=>enabled};
    window.addEventListener('homeserver:voice-playback',event=>{if(event.detail?.active===false)reset();});
    window.addEventListener('stonefellow:agent-proactive-speech',event=>{if(event.detail?.state==='end')reset();});
    window.dispatchEvent(new Event('vp3:voice-guard-ready'));
    window.addEventListener('storage',event=>{
      if(event.key!==prefs)return;
      try{
        preferences(event.newValue);
        if(!enabled){voiceCheck?.abort.abort();window.VP3VoiceEnrollment?.cancel?.();}
        changed();
      }catch(_){}
    });
    window.addEventListener('pagehide',()=>{voiceCheck?.abort.abort();detach();clearInterval(mounting);},{once:true});
    document.addEventListener('visibilitychange',()=>{if(document.hidden){voiceCheck?.abort.abort();const previous=attachment;detach();attachment=previous;}else if(attachment&&attachment.context.state!=='closed'&&attachment.stream.getTracks?.().some(t=>t.readyState==='live')){const previous=attachment;attach(previous.stream,previous.context);}});
  };
  if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',boot,{once:true});else boot();
})();
