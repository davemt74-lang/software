/* Guided voice learning. Recordings are temporary local previews; only voice features are saved. */
(() => {
 'use strict';
 if(window.VP3VoiceEnrollment)return;
 const make=(tag,text)=>{const node=document.createElement(tag);if(text!==undefined)node.textContent=String(text);return node;};
 const prompts=['Hello Longfellow. This is my normal speaking voice, and I would like you to recognize me.','I am speaking clearly from where I usually sit. Please learn the sound of my voice.','When I say hello, use my saved voice profile to help identify who is speaking.'];
 let current=null,disposed=false;
 function wav(pcm,rate){const buffer=new ArrayBuffer(44+pcm.length*2),v=new DataView(buffer);const text=(at,s)=>{for(let i=0;i<s.length;i++)v.setUint8(at+i,s.charCodeAt(i));};text(0,'RIFF');v.setUint32(4,36+pcm.length*2,true);text(8,'WAVE');text(12,'fmt ');v.setUint32(16,16,true);v.setUint16(20,1,true);v.setUint16(22,1,true);v.setUint32(24,rate,true);v.setUint32(28,rate*2,true);v.setUint16(32,2,true);v.setUint16(34,16,true);text(36,'data');v.setUint32(40,pcm.length*2,true);for(let i=0;i<pcm.length;i++)v.setInt16(44+i*2,Math.round(Math.max(-1,Math.min(1,pcm[i]))*32767),true);return new Blob([buffer],{type:'audio/wav'});}
 function button(text,fn){const node=make('button',text);node.type='button';node.addEventListener('click',()=>void fn());return node;}
 function release(s){s.abort.abort();window.VP3VoiceGuard?.endGuidedSession(s.id);for(const sample of s.samples)URL.revokeObjectURL(sample.url);s.samples=[];s.preview=null;s.root.querySelectorAll('audio').forEach(a=>{a.pause();a.removeAttribute('src');a.load();});s.root.dataset.recording='false';}
 function log(s,text){
  if(!s.options.participantId){
   s.history.push(new Date().toLocaleTimeString()+' · '+text);s.history=s.history.slice(-40);
   try{localStorage.setItem(s.historyKey,JSON.stringify(s.history));}catch(_){}
   s.log.append(make('li',new Date().toLocaleTimeString()+' · '+text));
  }
  s.status.textContent=text;s.root.dispatchEvent(new CustomEvent('vp3:voice-setup-progress',{bubbles:true,detail:{state:s.state,text}}));
 }
 function cancel(s,reason='Voice learning cancelled. Your previously saved profile is unchanged.'){
  if(!s||s.done)return;
  s.done=true;s.state='cancelled';release(s);s.controls.replaceChildren();log(s,reason);
  if(current===s)current=null;
  if(s.options.participantId){s.options.onCancel?.();return;}
  s.controls.append(button('Start again',()=>open(s.host)));
 }
 function valid(s){return current===s&&!s.done&&!disposed&&s.root.isConnected&&!document.hidden&&(s.options.isCurrent?.()??true);}
 function showSamples(s){s.gallery.querySelectorAll('audio').forEach(a=>a.pause());s.gallery.replaceChildren();for(const [i,sample] of s.samples.entries()){const row=make('section'),title=make('strong',`Sample ${i+1} · ${sample.accepted?'accepted':'review'}`),audio=make('audio');audio.controls=true;audio.preload='metadata';audio.src=sample.url;audio.setAttribute('aria-label',`Play voice sample ${i+1}`);row.append(title,audio);s.gallery.append(row);}}
 function controls(s,...buttons){s.controls.replaceChildren(...buttons,button('Cancel setup',()=>cancel(s)));}
 function next(s){if(!valid(s))return;s.preview=null;s.state='ready';s.root.dataset.recording='false';
  if(s.samples.filter(p=>p.accepted).length===3){log(s,'Three samples accepted. Save this voice profile to this device?');controls(s,button(s.options.participantId?'Save and retest voice':'Save voice profile',()=>save(s)));return;}
  s.prompt.textContent=prompts[s.samples.length];log(s,`Sample ${s.samples.length+1} of 3: read the phrase aloud after selecting Record.`);controls(s,button('Record sample',()=>record(s)));
 }
 async function record(s){if(!valid(s)||s.state!=='ready')return;if(window.VP3ConversationControls?.isBusy?.()){log(s,'Wait for the agent to finish speaking, then select Record sample.');return;}s.gallery.querySelectorAll('audio').forEach(a=>{a.pause();a.controls=false;});s.state='recording';s.root.dataset.recording='true';controls(s);log(s,'Connecting microphone…');
  try{const result=await window.VP3VoiceGuard.captureGuidedSample({session:s.id,engine:s.trained?'trained':'lightweight',isCurrent:()=>valid(s),onProgress:second=>{if(valid(s))s.status.textContent=second<5?`Recording sample ${s.samples.length+1} · ${second+1} / 5 seconds`:'Checking this voice sample…';}});if(!valid(s))return;
   s.root.dataset.recording='false';const sample={embedding:result.embedding,url:URL.createObjectURL(wav(result.pcm,result.sampleRate)),accepted:false};s.samples.push(sample);s.preview=sample;s.state='review';showSamples(s);log(s,'Sample captured. Play it back, then accept it or record it again.');
   controls(s,button('Use this sample',()=>{if(!valid(s)||s.preview!==sample)return;sample.accepted=true;showSamples(s);log(s,`Sample ${s.samples.length} accepted.`);next(s);}),button('Record again',()=>{if(!valid(s)||s.preview!==sample)return;URL.revokeObjectURL(sample.url);s.samples.pop();showSamples(s);log(s,'Sample discarded.');next(s);}));
  }catch(error){if(!valid(s))return;s.root.dataset.recording='false';s.gallery.querySelectorAll('audio').forEach(a=>a.controls=true);s.state='ready';log(s,String(error.message||'Sample recording failed.'));controls(s,button('Try sample again',()=>record(s)));}
 }
 async function save(s){
  if(!valid(s)||s.state!=='ready'||s.samples.length!==3||s.samples.some(p=>!p.accepted))return;
  s.state='saving';controls(s);log(s,'Saving your voice features on this device…');
  try{
   if((window.VP3TrainedVoice?.enabled()===true)!==s.trained)throw Error('Voice settings changed. Start the improvement again.');
   const adapter=window.VP3_ORB_ADAPTER,save=s.trained?adapter.saveTrainedVoiceProfile:adapter.saveLightweightVoiceProfile;
   const result=await save({id:s.participant.id,embeddings:s.samples.map(p=>p.embedding),append:!!s.options.participantId,
    consentRevision:s.participant.consentRevision,isCurrent:()=>valid(s),signal:s.abort.signal});
   if(!valid(s))return;
   s.done=true;s.state='saved';release(s);s.gallery.replaceChildren();s.prompt.textContent='';current=null;
   if(s.options.participantId){
    log(s,'Three new voice samples saved. Retesting voice recognition…');
    s.options.onSaved?.(result);return;
   }
   log(s,result.name+'’s voice profile saved with three samples. Sample recordings have been cleared.');
   s.controls.replaceChildren(button('Try a greeting',()=>{adapter.listen();log(s,'Listening for a greeting. Try a clear phrase such as “Hello Longfellow, how are you doing today?” Short greetings may need more speech.');}),button('Learn another voice',()=>open(s.host)));
  }catch(error){if(!valid(s))return;s.state='ready';log(s,String(error.message||'Voice profile could not be saved.'));controls(s,button('Retry save',()=>save(s)));}
 }
 async function prepare(s){if(!valid(s)||s.state!=='choose')return;const adapter=window.VP3_ORB_ADAPTER,id=s.options.participantId?String(s.options.participantId):s.select.value,name=s.name.value.trim();
  if(!s.consent.checked){log(s,'Allow local voice recognition before continuing.');return;}if(!id&&!name){log(s,'Choose a participant or enter your name.');return;}
  s.state='preparing';s.select.disabled=s.name.disabled=s.consent.disabled=true;controls(s);log(s,'Preparing your voice profile…');
  try{
   s.participant=id?s.people.find(p=>String(p.id)===id):await adapter.introduceEyes({name,isCurrent:()=>valid(s)});if(!s.participant||!valid(s))return;
   if(s.trained)await window.VP3TrainedVoice.enable({signal:s.abort.signal,isCurrent:()=>valid(s),onProgress:text=>{if(valid(s)){const friendly=text.startsWith('Downloading')?'Downloading the local voice model…':text.startsWith('Verifying')?'Checking the downloaded voice model…':text.startsWith('Starting')?'Starting voice recognition on this device…':text;s.status.textContent=friendly;if(s.lastProgress!==friendly){s.lastProgress=friendly;log(s,friendly);}}}});if(!valid(s))return;
   window.VP3VoiceGuard.beginGuidedSession(s.id);log(s,'Voice model ready. Microphone recording starts only when you select Record sample.');next(s);
  }catch(error){if(!valid(s))return;s.state='choose';s.select.disabled=!!s.options.participantId;s.name.disabled=s.consent.disabled=false;log(s,String(error.message||'Voice setup could not start.'));controls(s,button('Try setup again',()=>prepare(s)));}
 }
 async function open(host,options={}){
  if(disposed||options.isCurrent?.()===false)return;
  if(current)cancel(current);
  if(options.isCurrent?.()===false)return;
  host=host||document.querySelector('#chatThread .message:last-child .message-body')||document.getElementById('chatThread');
  if(!host)return;
  const targeted=!!options.participantId,trained=!targeted||window.VP3TrainedVoice?.enabled()===true;
  const root=make('section');root.className='vp3-voice-learning';root.setAttribute('aria-label',targeted?'Improve voice recognition':'Learn my voice');
  const ref=window.VP3_ORB_ADAPTER.conversationRef?.()||{};
  const historyKey='vp3:voice-learning:'+window.VP3_ORB_ADAPTER.ownerKey+':'+(Number(ref.agent)||0)+':'+(Number(ref.id)||0);
  const s={historyKey,history:[],id:crypto.randomUUID(),root,host,options,trained,state:'choose',done:false,abort:new AbortController(),samples:[],people:[],
   status:make('p'),prompt:make('blockquote'),gallery:make('div'),controls:make('div'),log:make('ol'),select:make('select'),name:make('input'),consent:make('input')};
  current=s;
  s.status.setAttribute('role','status');s.status.setAttribute('aria-live','polite');s.log.setAttribute('aria-label','Voice learning activity');
  s.gallery.className='vp3-voice-learning-samples';s.controls.className='vp3-voice-learning-actions';s.select.setAttribute('aria-label','Voice profile participant');
  s.name.placeholder='Or enter your name';s.name.maxLength=120;s.name.setAttribute('aria-label','New voice participant name');
  s.name.addEventListener('input',()=>{if(s.name.value.trim())s.select.value='';});
  s.select.addEventListener('change',()=>{if(s.select.value)s.name.value='';});
  s.consent.type='checkbox';const consentLabel=make('label');
  consentLabel.append(s.consent,document.createTextNode(targeted?' This participant agrees to save new local voice features.':' I agree to save voice features for this participant on this device.'));
  if(targeted){
   s.select.hidden=s.name.hidden=true;
   root.append(make('strong','Improve voice recognition'),make('p','Record and review three new phrases using your current '+(trained?'trained':'lightweight')+' voice matcher. Save the accepted samples to run another recognition check.'),
    s.select,s.name,consentLabel,s.status,s.prompt,s.gallery,s.controls);
  }else{
   root.append(make('strong','Learn my voice'),make('p','Prepare the local voice model (about 124 MB once per browser), record three five-second samples while speaking alone without music, play back or retry, then save. Sample recordings are temporary and are not uploaded. Existing profiles stay in place until you save.'),
    s.select,s.name,consentLabel,s.status,s.prompt,s.gallery,s.controls,s.log);
  }
  host.append(root);
  if(!targeted)try{
   const rows=JSON.parse(localStorage.getItem(historyKey)||'[]');
   if(Array.isArray(rows)){
    s.history=rows.filter(x=>typeof x==='string').slice(-30);
    if(s.history.length){
     s.log.append(make('li','Earlier setup activity on this device (recording previews do not survive a reload):'));
     for(const text of s.history)s.log.append(make('li',text));
    }
   }
  }catch(_){}
  root.scrollIntoView({block:'nearest'});log(s,'Loading your participant profiles…');controls(s);
  try{
   if(trained&&!window.VP3TrainedVoice?.enable||!window.VP3VoiceGuard?.captureGuidedSample)throw Error('Voice setup is not ready. Reload Chat and try again.');
   s.people=await window.VP3_ORB_ADAPTER.loadVoiceProfiles({signal:s.abort.signal});
   if(!valid(s))return;
   const empty=make('option','Choose participant');empty.value='';s.select.append(empty);
   for(const p of s.people){
    const option=make('option',p.name+(s.people.filter(other=>other.name===p.name).length>1?' · #'+p.id:''));
    option.value=String(p.id);s.select.append(option);
   }
   if(targeted){
    const selected=s.people.find(p=>String(p.id)===String(options.participantId));
    if(!selected)throw Error('The selected participant is unavailable.');
    s.select.value=String(selected.id);s.select.disabled=true;
    log(s,'Confirm consent to improve '+selected.name+'’s voice profile.');
   }else{
    if(s.people.length===1)s.select.value=String(s.people[0].id);
    log(s,'Choose who is learning their voice, then continue.');
   }
   controls(s,button(targeted?'Prepare voice samples':'Prepare voice model and continue',()=>prepare(s)));
  }catch(error){
   if(!valid(s))return;
   log(s,String(error.message||'Participant list unavailable.'));
   controls(s,button('Try again',()=>{if(targeted){options.onCancel?.();return;}return open(host);}));
  }
 }
 document.addEventListener('click',event=>{const b=event.target.closest?.('[data-voice-enrollment-open]');if(b){event.preventDefault();void open(b.closest('.message-body')||b.parentElement);}});
 const stop=()=>cancel(current);for(const name of ['stonefellow:chat-context-changing','homeserver:chat-context-changing'])window.addEventListener(name,stop);
 document.addEventListener('visibilitychange',()=>{if(document.hidden)stop();});document.addEventListener('click',event=>{if(event.target.closest?.('[data-orb-stop]'))stop();},true);
 window.addEventListener('pagehide',()=>{disposed=true;stop();},{once:true});window.addEventListener('stonefellow:agent-voice',event=>{if(event.detail?.enabled===false)stop();});
 window.VP3VoiceEnrollment={open,cancel:stop,cancelWithin:host=>{if(current?.host===host)cancel(current);}};
})();
