(() => {
  'use strict';
  const cfg=window.VP3_ORB_CONFIG;if(!cfg)return;
  if(window.STONEFELLOW_AGENT_CONTEXT?.surface==='stem')cfg.agentId=Number(window.STONEFELLOW_STUDIO_AGENT?.agentId||0);
  const sensoryPageOwner=Number(cfg.ownerKey),sensoryPageAgent=window.STONEFELLOW_CHAT?Number(window.STONEFELLOW_CHAT.agentId||0):null;
  const $=id=>document.getElementById(id);let audible=false,preparing=false,voiceEpoch=0;
  window.addEventListener('stonefellow:agent-proactive-speech',event=>{audible=event.detail?.state==='start';});
  const loadScript=url=>new Promise((resolve,reject)=>{const s=document.createElement('script');s.src=url;s.onload=resolve;s.onerror=reject;document.head.append(s);});
  if(window.STONEFELLOW_NOTIFICATION_DRAWER)window.STONEFELLOW_NOTIFICATION_DRAWER.agentEndpoint=cfg.chatEndpoint;
  const drawerReady=(async()=>{
    if(!window.STONEFELLOW_NOTIFICATION_CENTER){
      window.STONEFELLOW_NOTIFICATION_DRAWER={endpoint:cfg.notificationsEndpoint,csrf:cfg.csrf,agentVoiceEnabled:cfg.agentVoiceEnabled,agentEndpoint:cfg.chatEndpoint,orbOnly:true,
        userId:Number(cfg.ownerKey||0),agentId:Number(cfg.agentId||0),workingAttentionBinding:cfg.workingAttentionBinding||'',topOfMindEndpoint:cfg.topOfMindEndpoint||''};
      await loadScript(cfg.drawerScript);
    }
  })().catch(()=>{});
  const voiceReady=(async()=>{if(!window.StonefellowPremiumVoiceV122)await loadScript(cfg.voiceScript);await drawerReady;})().catch(()=>{});

  async function api(url,body,keepalive=false,signal){const r=await fetch(url,{method:body?'POST':'GET',credentials:'same-origin',cache:'no-store',keepalive,signal,headers:body?{'Content-Type':'application/json'}:{},body:body?JSON.stringify({...body,csrf_token:cfg.csrf}):undefined});const data=await r.json();if(!r.ok||data.ok===false)throw Error(data.error||'Agent request failed.');return data;}
  async function samples(mode,id,value,isCurrent=()=>true){
    const db=await new Promise((resolve,reject)=>{const request=indexedDB.open(`vp3-eyes-local-${cfg.ownerKey}`,1);request.onupgradeneeded=()=>request.result.createObjectStore('samples',{keyPath:'id'});request.onsuccess=()=>resolve(request.result);request.onerror=()=>reject(request.error);});
    try{return await new Promise((resolve,reject)=>{
      if(mode!=='read'&&!isCurrent())return reject(Error('Enrollment stopped.'));
      const tx=db.transaction('samples',mode==='read'?'readonly':'readwrite'),store=tx.objectStore('samples');let result;
      const request=mode==='read'?store.getAll():mode==='remove'?store.delete(String(id)):mode==='update'?store.get(String(id)):store.put({id:String(id),...(Array.isArray(value)?{embeddings:value}:value)});
      request.onsuccess=()=>{
        if(mode!=='read'&&!isCurrent()){tx.abort();return;}
        if(mode==='update'){
          try{const next=value(request.result);if(!next){result={saved:false};return;}const put=store.put({...next,id:String(id)});put.onsuccess=()=>{if(!isCurrent())tx.abort();else result={saved:true,record:next};};}
          catch(error){tx.abort();reject(error);}
        }else result=request.result;
      };
      tx.oncomplete=()=>resolve(result);tx.onerror=()=>reject(tx.error);tx.onabort=()=>reject(tx.error||Error('Local samples could not be saved.'));
    });}finally{db.close();}
  }
  async function saveTrainedLocal(id,vector,lib,isCurrent){
    const db=await new Promise((resolve,reject)=>{const r=indexedDB.open(`vp3-eyes-local-${cfg.ownerKey}`,1);r.onupgradeneeded=()=>r.result.createObjectStore('samples',{keyPath:'id'});r.onsuccess=()=>resolve(r.result);r.onerror=()=>reject(r.error);});
    try{return await new Promise((resolve,reject)=>{const tx=db.transaction('samples','readwrite'),store=tx.objectStore('samples'),key='trained-voice:'+id,r=store.get(key);let profile;
      r.onsuccess=()=>{if(!isCurrent()){tx.abort();return;}const previous=lib.cleanProfile(r.result?.profile);profile={feature:lib.FEATURE,revision:lib.REVISION,consentedAt:previous?.consentedAt||new Date().toISOString(),embeddings:[...(previous?.embeddings||[]),vector].slice(-lib.MAX_SAMPLES),rawAudioStored:false};const put=store.put({id:key,profile});put.onsuccess=()=>{if(!isCurrent())tx.abort();};};
      tx.oncomplete=()=>resolve(profile);tx.onerror=()=>reject(tx.error);tx.onabort=()=>reject(tx.error||Error('Trained voice enrollment stopped.'));});}finally{db.close();}
  }
  const recording=()=>Boolean(document.querySelector('[data-recording="true"],.is-recording,.chat-media-studio button.recording,[data-agent-state="recording"]'));
  const state=()=>{const current=window.VP3ConversationControls?.state().state||document.body.dataset.stonefellowAgentState;const pending=(!current||current==='idle')&&$('sendChatButton')?.disabled;return {state:audible||current==='speaking'?'speaking':preparing||pending?'thinking':current||'idle',recording:recording(),voiceEnabled:window.VP3ConversationControls?.isEnabled?.()??$('chatVoiceButton')?.getAttribute('aria-pressed')==='true'};};
  // Recognition is local. Only a ready, focused owner Chat can export coarse
  // sensor observations to its existing proactive loop.
  function liveSensoryContext(){
    const chat=window.STONEFELLOW_CHAT,live=window.STONEFELLOW_CHAT_CONTINUITY_V87||window.STONEFELLOW_CHAT_CONTINUITY;
    if(!$('chatForm')||document.hidden||!document.hasFocus()||!chat||Number(chat.userId)!==sensoryPageOwner||sensoryPageAgent===null
      ||live?.isReady?.()!==true||live?.isRestoring?.()!==false)return null;
    const owner=Number(chat.userId),agent=Number(chat.agentId||0),cid=Number(live.conversationId?.()),runtimeAgent=Number(live.agentId?.());
    if(!Number.isSafeInteger(owner)||owner<1||!Number.isSafeInteger(agent)||agent<0
      ||!Number.isSafeInteger(cid)||cid<1||runtimeAgent!==agent||agent!==sensoryPageAgent)return null;
    return {owner_user_id:owner,agent_id:agent,conversation_id:cid};
  }
  const adapter={tvRequest:(body,{keepalive=false}={})=>api(cfg.tvEndpoint,body,keepalive),
    orbShapeReady:cfg.orbShapeReady===true,
    saveOrbShape:cfg.settingsEndpoint?async(shape,signal)=>{
      const data=await api(cfg.settingsEndpoint,{action:'save_agent_orb_shape',agent_orb_shape:shape},false,signal);
      return data.chat?.agent_orb_shape;
    }:null,
    openBrain:async()=>{await drawerReady;window.STONEFELLOW_NOTIFICATION_CENTER?.openBrain?.();},
    screenRequest:async(body,{signal}={})=>{const response=await fetch(cfg.screenEndpoint,{method:'POST',credentials:'same-origin',cache:'no-store',signal,headers:{'Content-Type':'application/json'},body:JSON.stringify({...body,owner_key:String(cfg.ownerKey),csrf_token:cfg.csrf})});const data=await response.json();if(!response.ok||!data.ok){const error=Error(data.error||'Screen analysis unavailable.');error.status=response.status;throw error;}return data;},
    screenHistory:async(body={}, {signal,read=false}={})=>{const endpoint=cfg.screenSessionsEndpoint;const query=read?'?'+new URLSearchParams({...body,owner_key:String(cfg.ownerKey)}):'';const r=await fetch(endpoint+query,{method:read?'GET':'POST',credentials:'same-origin',cache:'no-store',signal,headers:read?{}:{'Content-Type':'application/json'},body:read?undefined:JSON.stringify({...body,owner_key:String(cfg.ownerKey),csrf_token:cfg.csrf})});const data=await r.json();if(!r.ok||!data.ok||String(data.owner_key)!==String(cfg.ownerKey)){const e=Error(data.error||'Sharing history account changed. Refresh this page.');e.status=r.ok?409:r.status;throw e;}return data;},
    screenAudio:async(blob,body,{signal}={})=>{const form=new FormData();form.append('audio',blob,'tab-audio.wav');for(const [key,value] of Object.entries({...body,owner_key:String(cfg.ownerKey),csrf_token:cfg.csrf}))form.append(key,String(value));const r=await fetch(cfg.screenAudioEndpoint,{method:'POST',credentials:'same-origin',cache:'no-store',signal,body:form});const data=await r.json();if(!r.ok||!data.ok){const e=Error(data.error||'Tab transcription unavailable.');e.status=r.status;throw e;}return data;},
    screenToChat:text=>{const input=$('chatInput');if(!input){location.href=cfg.chatUrl;return false;}input.value=text;input.dispatchEvent(new Event('input',{bubbles:true}));input.focus();return true;},
    ownerKey:cfg.ownerKey,chatUrl:cfg.chatUrl,state,liveSensoryContext,voiceFeatureUrl:cfg.voiceFeatureUrl,
    trainedVoiceUrl:cfg.trainedVoiceUrl,trainedVoiceSource:'cloud',
    conversationRef:()=>window.STONEFELLOW_CHAT_CONTINUITY?.isRestoring?.()||window.STONEFELLOW_CHAT_CONTINUITY?.isReady?.()===false?null:({id:window.STONEFELLOW_CHAT_CONTINUITY?.conversationId?.()||0,agent:Number(window.STONEFELLOW_CHAT?.agentId||0)}),
    conversationUrl:ref=>{const u=new URL(cfg.chatUrl,location.href);if(Number.isSafeInteger(Number(ref?.id))&&Number(ref.id)>0){u.searchParams.set('conversation_id',String(ref.id));u.searchParams.set('agent',Number(ref.agent)>0?String(Number(ref.agent)):'system');}return u.href;},
    participantUpdates:body=>api(cfg.participantUpdatesEndpoint,{...body,agent_id:Number(adapter.conversationRef()?.agent)||0}),
    participantDetails:async id=>(await api(cfg.participantsEndpoint+'?action=agent_details&participant_id='+encodeURIComponent(id))).participant,
    saveParticipantDetails:async({id,name,note,isCurrent})=>{if(!isCurrent())throw Error('Participant update stopped.');return (await api(cfg.participantsEndpoint,{action:'save_agent_details',participant_id:Number(id),display_name:name,conversation_note:note})).participant;},
    participantSyncStatus:async()=>({text:'Saved in Cloud. A paired HomeServer receives participant text through workspace sync. Recognition samples stay local.'}),
    removeParticipant:async id=>api(cfg.participantsEndpoint,{action:'delete_agent_participant',participant_id:Number(id)}),
    isMainChat:()=>!!$('chatForm'),focusChat:()=>$('chatInput')?.focus(),
    busy:()=>Boolean(['processing','thinking','speaking','starting'].includes(state().state)||recording()||$('sendChatButton')?.disabled||$('chatInput')?.value.trim()),
    beginVoiceEnrollment:options=>window.VP3ConversationControls?.beginEnrollmentCapture?.(options),
    listen:()=>{if(!window.VP3ConversationControls?.isEnabled?.())$('chatVoiceButton')?.click();},
    toggleVoice:()=>$('chatVoiceButton')?.click(),
    responseWindow:()=>window.VP3AgentOrb?.listenForResponse?.(),
    cancelResponseWindow:()=>window.VP3AgentOrb?.cancelResponseWindow?.(),
    stop:()=>{window.VP3AgentScreenShare?.stop();voiceEpoch++;preparing=false;audible=false;window.VP3ConversationControls?.stop();window.STONEFELLOW_NOTIFICATION_CENTER?.cancelSpeech();if(recording())window.StonefellowMediaStudio?.close?.();},
    greet:async(text,isCurrent=()=>true)=>{
      const epoch=++voiceEpoch;preparing=true;
      try{await voiceReady;if(epoch!==voiceEpoch||!isCurrent())return false;return await window.STONEFELLOW_NOTIFICATION_CENTER?.announceWhen(text,()=>epoch===voiceEpoch&&isCurrent());}
      finally{if(epoch===voiceEpoch)preparing=false;}
    },
    cameraAllowed:async({allowHidden=false}={})=>(allowHidden||!document.hidden)&&!!window.isSecureContext&&!!navigator.mediaDevices?.getUserMedia&&!Array.from(document.querySelectorAll('video')).some(v=>!v.closest('.vp3-eyes-camera')&&v.srcObject?.active===true),
    loadEyesProfiles:async()=>{
      const [data,local]=await Promise.all([api(cfg.participantsEndpoint),samples('read')]);
      return data.profiles.map(p=>({id:String(p.id),name:p.display_name,recognitionEnabled:p.recognition_consent===true,portraitRefreshEnabled:p.recognition_consent===true&&local.find(x=>x.id===String(p.id))?.portraitRefreshEnabled===true,portraitUpdatedAt:p.recognition_consent===true?(local.find(x=>x.id===String(p.id))?.portraitUpdatedAt||0):0,portraits:p.recognition_consent===true?window.VP3EyesCore.cleanPortraits(local.find(x=>x.id===String(p.id))?.portraits):[],embeddings:p.recognition_consent===true?(local.find(x=>x.id===String(p.id))?.embeddings||[]):[]}));
    },
    introduceEyes:async({name,isCurrent=()=>true})=>{
      const data=await api(cfg.participantsEndpoint);if(!isCurrent())throw Error('Introduction stopped.');
      const existing=data.profiles.filter(p=>p.display_name.normalize('NFKC').toLocaleLowerCase()===name.normalize('NFKC').toLocaleLowerCase());
      if(existing.length>1)throw Error('More than one participant has that name. Choose the participant in Eyes.');
      if(existing.length)return {id:String(existing[0].id),name:existing[0].display_name};
      const created=await api(cfg.participantsEndpoint,{action:'save_profile',display_name:name,relationship:'guest'});
      const p=created.profiles.find(p=>String(p.id)===String(created.participant_id));if(!p)throw Error('Participant name could not be saved.');return {id:String(p.id),name:p.display_name};
    },
    enrollEyes:async({id,name,embeddings,portraits=[],portraitRefreshEnabled=false,isCurrent=()=>true})=>{
      if(!isCurrent())throw Error('Enrollment stopped.');
      let data=await api(cfg.participantsEndpoint);
      if(!isCurrent())throw Error('Enrollment stopped.');
      if(!id){const created=await api(cfg.participantsEndpoint,{action:'save_profile',display_name:name,relationship:'guest'});id=String(created.participant_id);data=created;}
      const profile=data.profiles.find(p=>String(p.id)===String(id));if(!profile)throw Error('Participant unavailable.');
      if(!isCurrent())throw Error('Enrollment stopped.');
      await api(cfg.participantsEndpoint,{action:'allow_local_visual_recognition',participant_id:Number(id),consent_confirmed:true});
      if(!isCurrent())throw Error('Enrollment stopped.');
      const pictures=window.VP3EyesCore.cleanPortraits(portraits);
      if(pictures.length!==3)throw Error('Three valid photos are required. Please try again.');
      const saved=await samples('update',id,previous=>({embeddings,portraits:window.VP3EyesCore.cleanPortraits([...(previous?.portraits||[]),...pictures]),portraitRefreshEnabled:portraitRefreshEnabled===true,portraitUpdatedAt:Date.now()}),isCurrent);if(!saved?.saved)throw Error('Photos were not saved. Please try again.');return {id,saved:true,portraitsSaved:pictures.length};
    },
    setEyesPhotoRefresh:async({id,enabled,isCurrent=()=>true})=>{
      const p=(await adapter.loadEyesProfiles()).find(p=>p.id===String(id));
      if(!p?.recognitionEnabled||!p.embeddings.length||!isCurrent())throw Error('Save local recognition samples first.');
      await samples('update',id,previous=>previous?{...previous,portraitRefreshEnabled:enabled===true}:null,isCurrent);
    },
    refreshEyesPortrait:async({id,portrait,isCurrent=()=>true})=>{
      // Refresh never grants consent or changes the original recognition embeddings.
      const p=(await adapter.loadEyesProfiles()).find(p=>p.id===String(id));
      if(!window.VP3EyesCore.portraitDue(p)||!isCurrent())return {saved:false};
      const pictures=window.VP3EyesCore.cleanPortraits([portrait]);if(pictures.length!==1)throw Error('No photo was captured.');
      return samples('update',id,previous=>{
        if(!previous||!window.VP3EyesCore.portraitDue({...p,portraits:previous.portraits,portraitUpdatedAt:previous.portraitUpdatedAt,portraitRefreshEnabled:previous.portraitRefreshEnabled}))return null;
        return {...previous,portraits:window.VP3EyesCore.cleanPortraits([...(previous.portraits||[]),...pictures]),portraitUpdatedAt:Date.now()};
      },isCurrent);
    },
    loadVoiceProfiles:async()=>{const [data,local]=await Promise.all([api(cfg.participantsEndpoint),samples('read')]);return data.profiles.map(p=>{const voice=local.find(v=>v.id==='voice:'+p.id);return {id:String(p.id),name:p.display_name,voiceTrainedProfile:p.recognition_consent===true?local.find(v=>v.id==='trained-voice:'+p.id)?.profile||null:null,voiceEmbeddings:voice?.embeddings||[],voiceRecognitionEnabled:p.recognition_consent===true&&!!voice,voiceProfileReady:p.recognition_consent===true&&(voice?.embeddings?.length||0)>=3};});},
    saveTrainedVoiceProfile:async({id,embeddings,isCurrent=()=>true})=>{
      const lib=await import(new URL('./voice-trained-core.js',new URL(cfg.trainedVoiceUrl,location.href)).href),vectors=embeddings.map(lib.unitVector);
      if(vectors.length!==3||vectors.some(v=>!v)||!isCurrent())throw Error('Three accepted voice samples are required.');
      const p=(await adapter.loadVoiceProfiles()).find(p=>p.id===String(id));if(!p||!isCurrent())throw Error('Participant is unavailable.');
      await api(cfg.participantsEndpoint,{action:'allow_local_voice_recognition',participant_id:Number(id),consent_confirmed:true});if(!isCurrent())throw Error('Voice setup cancelled.');
      const profile={feature:lib.FEATURE,revision:lib.REVISION,consentedAt:new Date().toISOString(),embeddings:vectors,rawAudioStored:false};
      await samples('write','trained-voice:'+id,{profile},isCurrent);return {id:String(id),name:p.name,samples:3};
    },
    saveTrainedVoiceSample:async({id,embedding,isCurrent})=>{const lib=await import(new URL('./voice-trained-core.js',new URL(cfg.trainedVoiceUrl,location.href)).href),vector=lib.unitVector(embedding);const rows=await adapter.loadVoiceProfiles(),p=rows.find(p=>p.id===String(id));if(!vector||!p||!isCurrent())throw Error('Trained voice enrollment stopped.');await api(cfg.participantsEndpoint,{action:'allow_local_voice_recognition',participant_id:Number(id),consent_confirmed:true});if(!isCurrent())throw Error('Trained voice enrollment stopped.');const profile=await saveTrainedLocal(id,vector,lib,isCurrent);return {...p,voiceTrainedProfile:profile,voiceEmbeddings:profile.embeddings,voiceProfileReady:profile.embeddings.length>=lib.MIN_SAMPLES};},
    saveVoiceSample:async({id,embedding,isCurrent})=>{const rows=await adapter.loadVoiceProfiles(),p=rows.find(p=>p.id===String(id));if(!p||!isCurrent())throw Error('Voice enrollment stopped.');await api(cfg.participantsEndpoint,{action:'allow_local_voice_recognition',participant_id:Number(id),consent_confirmed:true});if(!isCurrent())throw Error('Voice enrollment stopped.');const embeddings=[...p.voiceEmbeddings,embedding].slice(-5);await samples('write','voice:'+id,embeddings);return {...p,voiceEmbeddings:embeddings,voiceRecognitionEnabled:true,voiceProfileReady:embeddings.length>=3};},
    forgetVoice:async id=>{await samples('remove','voice:'+id);await samples('remove','trained-voice:'+id);},
    forgetEyes:id=>samples('remove',id),recordEyes:event=>api(cfg.eyesEndpoint,event,true),
  };
  if($('chatForm')&&$('chatThread'))adapter.attachChat=host=>{
    const thread=$('chatThread'),marker=document.createElement('div');
    marker.className='vp3-cloud-chat-placeholder';marker.setAttribute('aria-hidden','true');
    const view=thread.dataset.view,scroll=thread.scrollTop;
    let changed=false;const invalidate=()=>{changed=true;};
    const contextEvents=['stonefellow:chat-context-changing','vp3:participant-selection-changed','vp3:participant-task-context'];
    for(const name of contextEvents)window.addEventListener(name,invalidate);
    const canvases=Array.from(thread.querySelectorAll('[data-chat-view]'),node=>({node,hidden:node.hidden}));
    thread.before(marker);thread.dataset.view='chat';canvases.forEach(({node})=>{node.hidden=true;});host.append(thread);
    // Keep the one live composer and conversation runtime in place; move the canvas only.
    const navigate=event=>{if(event.target.closest?.('[data-chat-view-target]'))window.VP3AgentOrb?.close();};
    document.addEventListener('click',navigate,true);
    return ()=>{
      document.removeEventListener('click',navigate,true);marker.replaceWith(thread);
      for(const name of contextEvents)window.removeEventListener(name,invalidate);
      if(changed)thread.dataset.view='chat';else if(view===undefined)delete thread.dataset.view;else thread.dataset.view=view;
      canvases.forEach(({node,hidden})=>{node.hidden=changed?true:hidden;});
      if(!changed&&view&&view!=='chat')thread.scrollTop=scroll;
    };
  };
  // The Studio surface retains the same verified tool/runtime and one composer.
  // Both the header AI button and the floating orb mount this existing panel.
  if(window.STONEFELLOW_AGENT_CONTEXT?.surface==='stem'&&window.STONEFELLOW_STEM_AGENT_V131?.mount){
    const studio=window.STONEFELLOW_STEM_AGENT_V131;
    adapter.hideBar=true;
    adapter.attachChat=host=>studio.mount(host);
    adapter.conversationRef=()=>studio.conversationRef();
    adapter.focusChat=()=>studio.focus();
    adapter.submitDraft=text=>studio.submitDraft(text);
    adapter.listen=()=>studio.listen();
    adapter.stop=()=>studio.stop();
    adapter.state=()=>studio.state();
    adapter.busy=()=>['thinking','speaking','listening'].includes(studio.state().state)||studio.state().recording;
    cfg.agentId=studio.conversationRef().agent;
  }
  window.VP3_ORB_ADAPTER=adapter;
})();
