(() => {
  'use strict';
  const endpoint=document.currentScript?.dataset.reviewEndpoint,thread=document.getElementById('chatThread');
  if(!endpoint||!thread)return;
  const active=new Set(),queued=new Map(),make=(tag,text)=>{const n=document.createElement(tag);if(text!==undefined)n.textContent=text;return n;};
  const labels={received:'Received',reviewed:'Owner reviewed',retake_requested:'Retake requested',retake_expired:'Retake expired',new_take_received:'New take received',approved:'Approved'};
  function valid(s){const cfg=window.STONEFELLOW_CHAT,page=window.STONEFELLOW_CHAT_CONTINUITY?.phoneCameraScope?.();return s.post.isConnected&&thread.contains(s.post)&&page&&cfg
    &&page.owner===Number(cfg.userId)&&page.agent===s.origin.agent_id&&page.conversation===s.origin.conversation_id
    &&Number(s.post.dataset.chatMessageId)===s.origin.message_id&&s.post.dataset.chatMessageRole==='assistant'
    &&Number(s.post.dataset.chatConversationId)===s.origin.conversation_id
    &&!window.VP3ParticipantContinuity?.selectedContext?.()&&cfg.csrf===s.csrf&&cfg.workingAttentionBinding===s.binding;}
  function stopVoice(s){const rec=s.rec;s.rec=null;if(rec){rec.onresult=null;rec.onend=null;rec.onerror=null;try{rec.abort();}catch{}}
    clearTimeout(s.voiceTimer);s.ticket?.release();s.ticket=null;s.resume?.();s.resume=null;s.voiceEpoch++;}
  function stop(s){s.controller?.abort();stopVoice(s);s.body.replaceChildren();s.view=null;s.pending=null;s.plan=null;s.details.open=false;}
  async function call(s,action,fields={}){
    if(!valid(s)||document.hidden)throw Error('Open the original private Chat to review this take.');
    const controller=new AbortController();s.controller=controller;const timer=setTimeout(()=>controller.abort(),15000);
    try{const response=await fetch(endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',signal:controller.signal,
      headers:{'Content-Type':'application/json','X-VP3-Working-Attention':s.binding},body:JSON.stringify({action,csrf_token:s.csrf,...s.target,...fields})});
      const data=await response.json();if(!response.ok||data.ok!==true){const e=Error(data.error||'Could not save this review.');e.status=response.status;throw e;}
      if(!valid(s)||!s.details.open||document.hidden)throw Error('Chat changed. Open this review again.');return data;
    }finally{clearTimeout(timer);if(s.controller===controller)s.controller=null;}
  }
  function controls(s){s.body.querySelectorAll('button,textarea').forEach(n=>n.disabled=!!s.controller);}
  async function load(s){if(s.controller)return;stopVoice(s);if(!s.body.contains(s.status))s.body.append(s.status);s.status.textContent='Reading current review…';
    try{const data=await call(s,'media_review_get');s.view=data.review;s.pending=null;s.plan=null;render(s);}
    catch(e){if(valid(s))s.status.textContent=e.message;}finally{controls(s);}}
  async function act(s,action,extra={}){
    if(s.controller||!s.view||!valid(s))return;stopVoice(s);
    const pending=s.pending||{action,fields:{operation_id:crypto.randomUUID().replaceAll('-',''),expected_revision:s.view.revision,...extra}};
    if(pending.action!==action)return;s.pending=pending;s.status.textContent='Saving…';
    const promise=call(s,pending.action,pending.fields);controls(s);
    try{const data=await promise;s.pending=null;s.view=data.review;s.plan=data.preview||null;render(s);s.status.textContent=data.preview?'Review this exact replacement, then confirm.':'Saved.';}
    catch(e){if(valid(s)&&s.details.open){if([401,403,404,409,419,422,503].includes(e.status)){s.pending=null;s.plan=null;s.status.textContent=e.message+' Use Refresh review before another action.';}
      else s.status.textContent='Delivery could not be confirmed. Retry the same action or refresh its saved status.';}}
    finally{controls(s);if(s.pending&&valid(s)){const retry=make('button','Retry saved action');retry.type='button';retry.onclick=()=>{retry.remove();void act(s,pending.action);};s.status.append(retry);}}
  }
  function button(s,label,handler){const n=make('button',label);n.type='button';n.className='chat-agent-action-button';n.onclick=handler;s.actions.append(n);return n;}
  function render(s){
    if(!valid(s)||!s.view)return;stopVoice(s);const v=s.view;s.body.replaceChildren();s.status=make('p');s.status.role='status';
    s.body.append(make('strong',v.title),make('p',labels[v.state]||'Review unavailable'));
    const media=make(v.media_type==='photo'?'img':'video');media.src=v.media_url;if(v.media_type==='photo')media.alt='Submitted photo';else{media.controls=true;media.playsInline=true;media.preload='metadata';}s.body.append(media);
    if(v.retake)s.body.append(make('p',v.retake.instructions),make('p','Retake: '+v.retake.state.replaceAll('_',' ')));
    s.actions=make('div');s.actions.className='phone-media-review-actions';s.body.append(s.actions);
    button(s,'Refresh review',()=>void load(s));
    if(v.state==='received')button(s,'Mark reviewed',()=>void act(s,'media_review_mark'));
    if(['received','reviewed','retake_expired'].includes(v.state))button(s,'Approve take',()=>void act(s,'media_review_approve'));
    if(['pending','permission_changed'].includes(v.retake?.state)||v.state==='retake_expired')button(s,'Cancel retake request',()=>void act(s,'media_review_cancel'));
    if(v.can_request){
      const form=make('form'),label=make('label','Retake instructions'),input=make('textarea');input.rows=3;input.maxLength=1000;input.required=true;
      input.value=s.note||'';input.addEventListener('input',()=>s.note=input.value);label.append(input);form.append(label);
      const row=make('div');row.className='phone-media-review-actions';
      if(window.SpeechRecognition||window.webkitSpeechRecognition){const voice=make('button','Dictate instructions');voice.type='button';voice.onclick=async()=>{
        if(s.rec){stopVoice(s);s.status.textContent='Dictation stopped. Review the instructions before sending.';return;}
        if(!valid(s)||document.hidden||s.controller)return;const epoch=++s.voiceEpoch;
        const controls=window.VP3ConversationControls;
        try{
          const resume=controls?.beginDraftDictation?await controls.beginDraftDictation():null;
          if(controls?.isEnabled?.()&&!resume)throw Error('Finish the current Chat voice turn before dictating.');
          if(!valid(s)||document.hidden||!s.details.open||epoch!==s.voiceEpoch){resume?.();return;}s.resume=resume;
          if(window.StonefellowVoiceLeaseV122){s.ticket=window.StonefellowVoiceLeaseV122.acquireCapture('media-review');if(!s.ticket)throw Error('Microphone is in use. Finish that capture and try again.');}
          const rec=new (window.SpeechRecognition||window.webkitSpeechRecognition)();s.rec=rec;rec.continuous=false;rec.interimResults=false;rec.lang=document.documentElement.lang||'en-US';
          rec.onresult=e=>{if(s.rec!==rec||!valid(s)||document.hidden||epoch!==s.voiceEpoch||s.ticket&&!s.ticket.isCurrent())return;let text='';
            for(let i=e.resultIndex;i<e.results.length;i++)if(e.results[i].isFinal)text+=' '+(e.results[i][0]?.transcript||'');
            input.value=(input.value+' '+text).trim().slice(0,1000);s.note=input.value;s.status.textContent='Instructions transcribed. Review them, then choose Send retake request.';};
          rec.onend=()=>{if(s.rec===rec)stopVoice(s);};rec.onerror=()=>{stopVoice(s);s.status.textContent='Dictation stopped. You can type the instructions.';};
          rec.start();s.voiceTimer=setTimeout(()=>stopVoice(s),30000);s.status.textContent='Listening for instructions. Nothing is sent by voice.';
        }catch(e){stopVoice(s);s.status.textContent=e.message;}
      };row.append(voice);}
      const send=make('button','Send retake request');send.type='submit';row.append(send);form.append(row);s.body.append(form);
      form.onsubmit=e=>{e.preventDefault();if(input.value.trim())void act(s,'media_review_retake',{instructions:input.value.trim()});};
    }
    if(v.can_replace&&!s.plan)button(s,'Preview timeline replacement',()=>void act(s,'media_review_replace_preview'));
    if(s.plan){const p=s.plan;s.body.append(make('p',`Replace “${p.original_title}” with “${p.new_title}” in “${p.project_title}” at ${p.start}s for ${p.duration}s. Trim starts at 0. Other clips keep their positions; both files remain saved.`));
      button(s,'Confirm timeline replacement',()=>void act(s,'media_review_replace',{preview_digest:p.digest,project_revision:p.project_revision}));}
    if(v.versions?.length>1){const history=make('details'),summary=make('summary','Take history');history.append(summary);
      for(const take of v.versions){const row=make('p',take.title+' · '+(labels[take.state]||take.state)+' '),b=make('button','Review this take');b.type='button';b.disabled=take.asset_id===v.asset_id;
        b.onclick=()=>{if(s.controller||!valid(s))return;s.note='';s.target={asset_id:take.asset_id,agent_id:take.agent_id,conversation_id:take.conversation_id,message_id:take.message_id};void load(s);};row.append(b);history.append(row);}s.body.append(history);}
    s.body.append(s.status);
  }
  function mount(post,source){
    if(!source)queued.delete(post);
    const old=[...active].find(s=>s.post===post);if(old){if(!source||source.asset_id!==old.origin.asset_id){stop(old);old.details.remove();active.delete(old);}else return;}
    if(!source||!['asset_id','agent_id','conversation_id','message_id'].every(k=>Number.isSafeInteger(source[k])&&source[k]>=(k==='agent_id'?0:1))
      ||Number(post.dataset.chatMessageId)!==source.message_id||post.dataset.chatMessageRole!=='assistant')return;
    const cfg=window.STONEFELLOW_CHAT,details=make('details'),body=make('div'),summary=make('summary','Review take / request retake');details.className='phone-media-owner-review';details.append(summary,body);
    const s={post,origin:{...source},target:{...source},csrf:cfg?.csrf,binding:cfg?.workingAttentionBinding,details,body,status:make('p'),controller:null,voiceEpoch:0};
    if(!valid(s)){queued.set(post,{...source});return;}queued.delete(post);active.add(s);post.querySelector('.message-body')?.append(details);
    details.addEventListener('toggle',()=>{if(details.open){if(!s.view)void load(s);}else stop(s);});
  }
  function sweep(){for(const s of active)if(!valid(s)){stop(s);s.details.remove();active.delete(s);if(s.post.isConnected&&thread.contains(s.post))queued.set(s.post,{...s.origin});}
    for(const [post,source]of [...queued]){if(!post.isConnected){queued.delete(post);continue;}if(window.STONEFELLOW_CHAT_CONTINUITY?.phoneCameraScope?.())mount(post,source);}}
  new MutationObserver(sweep).observe(thread,{childList:true,subtree:true});
  for(const event of ['stonefellow:chat-context-changing','vp3:participant-selection-changed','pagehide'])window.addEventListener(event,()=>{queued.clear();for(const s of active)stop(s);sweep();});
  for(const event of ['vp3:chat-context-ready','vp3:chat-conversation-bound','vp3:chat-canvas-view-changed'])window.addEventListener(event,sweep);
  document.addEventListener('visibilitychange',()=>{if(document.hidden)for(const s of active)stop(s);});
  window.addEventListener('stonefellow:voice-lease-lost',()=>{for(const s of active)stopVoice(s);});
  window.VP3PhoneMediaReviewOwnerV1={mount};
})();
