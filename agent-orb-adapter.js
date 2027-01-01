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

  async function api(url,body,keepalive=false,signal){
    const response=await fetch(url,{method:body?'POST':'GET',credentials:'same-origin',cache:'no-store',keepalive,signal,
      headers:body?{'Content-Type':'application/json'}:{},body:body?JSON.stringify({...body,csrf_token:cfg.csrf}):undefined});
    const data=await response.json().catch(()=>null);
    if(!response.ok||!data||data.ok===false)throw Object.assign(Error(data?.error||'Agent request failed.'),{status:response.status});
    return data;
  }
  function participantApi(body,signal){
    const url=new URL(cfg.participantsEndpoint,location.href);
    url.searchParams.set('owner_key',String(cfg.ownerKey));
    return api(url,body,false,signal);
  }
  function profileFor(data,id){
    return data.profiles.find(p=>String(p.id)===String(id));
  }
  const consentRevision=(profile,modality)=>profile['local_'+modality+'_consent_revision']||'';
  const activeConsent=(profile,modality)=>profile['local_'+modality+'_consent']===true&&!!consentRevision(profile,modality);
  async function allowLocalConsent(profile,modality,expected,signal){
    const result=await participantApi({action:'allow_local_'+modality+'_recognition',participant_id:Number(profile.id),
      consent_confirmed:true,consent_revision:expected??consentRevision(profile,modality)},signal);
    if(!/^[a-f0-9]{32}$/.test(result.consent_revision||''))throw Error('Participant consent could not be verified.');
    return result.consent_revision;
  }
  const cancelled=()=>new DOMException('Enrollment stopped.','AbortError');
  const alwaysCurrent=()=>true;

  async function samples(mode,id,value,isCurrent=alwaysCurrent,signal){
    const db=await new Promise((resolve,reject)=>{
      const request=indexedDB.open('vp3-eyes-local-'+cfg.ownerKey,1);
      request.onupgradeneeded=()=>request.result.createObjectStore('samples',{keyPath:'id'});
      request.onsuccess=()=>resolve(request.result);request.onerror=()=>reject(request.error);
    });
    const current=()=>!signal?.aborted&&isCurrent();
    let abort;
    try{
      return await new Promise((resolve,reject)=>{
        if(!current())return reject(cancelled());
        const tx=db.transaction('samples',mode==='read'?'readonly':'readwrite'),store=tx.objectStore('samples');
        let result,problem;
        abort=()=>{try{tx.abort();}catch(error){if(error.name!=='InvalidStateError')throw error;}};
        signal?.addEventListener('abort',abort,{once:true});
        tx.oncomplete=()=>resolve(result);
        tx.onerror=event=>reject(!current()?cancelled():event.target.error||tx.error||Error('Local samples could not be saved.'));
        tx.onabort=()=>reject(problem||(!current()?cancelled():tx.error)||Error('Local samples could not be saved.'));
        if(mode==='forgetVoice'){
          const forgotten=crypto.randomUUID();
          for(const key of ['voice:'+id,'trained-voice:'+id])store.put({id:key,forgotten});
          return;
        }
        const request=mode==='read'?store.getAll():mode==='remove'?store.delete(String(id)):store.get(String(id));
        request.onsuccess=()=>{
          if(!current()){abort();return;}
          if(mode!=='update'){result=request.result;return;}
          try{
            const next=value(request.result);
            if(!next){result={saved:false};return;}
            const put=store.put({...next,id:String(id)});
            put.onsuccess=()=>{if(!current())abort();else result={saved:true,record:next};};
          }catch(error){problem=error;abort();}
        };
      });
    }finally{
      if(abort)signal?.removeEventListener('abort',abort);
      db.close();
    }
  }
  async function updateVoiceRecord({id,consentRevision:expected,isCurrent=alwaysCurrent,signal},key,build){
    const current=()=>!signal?.aborted&&isCurrent();
    if(!current())throw cancelled();
    const [local,data]=await Promise.all([samples('read',null,null,current,signal),participantApi(undefined,signal)]);
    const profile=profileFor(data,id);
    if(!profile||!current())throw cancelled();
    const forgotten=local.find(row=>row.id===key)?.forgotten;
    const revision=await allowLocalConsent(profile,'voice',expected,signal);
    const saved=await samples('update',key,previous=>{
      if(previous?.forgotten!==forgotten)return null;
      return {...build(previous?.consentRevision===revision?previous:null),consentRevision:revision,forgotten};
    },current,signal);
    if(!saved?.saved)throw cancelled();
    return {id:String(id),name:profile.display_name,consentRevision:revision,record:saved.record};
  }

  const displayTracks=new WeakSet(),remoteTracks=new WeakSet();
  const recording=()=>Boolean(document.querySelector('[data-recording="true"],.is-recording,.chat-media-studio button.recording,[data-agent-state="recording"]'));
  const state=()=>{const current=window.VP3ConversationControls?.state().state||document.body.dataset.stonefellowAgentState;const pending=$('chatThread')?.querySelector('.message.assistant.typing')||((!current||current==='idle')&&$('sendChatButton')?.disabled);return {state:audible||current==='speaking'?'speaking':preparing||pending?'thinking':current||'idle',recording:recording(),voiceEnabled:window.VP3ConversationControls?.isEnabled?.()??$('chatVoiceButton')?.getAttribute('aria-pressed')==='true'};};
  // A focused first draft can bind one local voice turn before Chat is saved.
  // Only the runtime's explicit numeric zero represents a draft.
  function voiceTurnContext(){
    const chat=window.STONEFELLOW_CHAT,live=window.STONEFELLOW_CHAT_CONTINUITY_V87||window.STONEFELLOW_CHAT_CONTINUITY;
    if(!$('chatForm')||document.hidden||!document.hasFocus()||!chat||Number(chat.userId)!==sensoryPageOwner||sensoryPageAgent===null
      ||live?.isReady?.()!==true||live?.isRestoring?.()!==false)return null;
    const owner=Number(chat.userId),agent=Number(chat.agentId||0),rawId=live.conversationId?.(),cid=Number(rawId),runtimeAgent=Number(live.agentId?.());
    if(!Number.isSafeInteger(owner)||owner<1||!Number.isSafeInteger(agent)||agent<0
      ||!Number.isSafeInteger(cid)||(cid<1&&rawId!==0)||runtimeAgent!==agent||agent!==sensoryPageAgent)return null;
    return {owner_user_id:owner,agent_id:agent,conversation_id:cid};
  }
  // Sensor observations can only be exported for an existing conversation.
  function liveSensoryContext(){
    const context=voiceTurnContext();
    return context?.conversation_id>0?context:null;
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
    ownerKey:cfg.ownerKey,chatUrl:cfg.chatUrl,state,liveSensoryContext,voiceTurnContext,voiceFeatureUrl:cfg.voiceFeatureUrl,
    trainedVoiceUrl:cfg.trainedVoiceUrl,trainedVoiceSource:'cloud',
    conversationRef:()=>window.STONEFELLOW_CHAT_CONTINUITY?.isRestoring?.()||window.STONEFELLOW_CHAT_CONTINUITY?.isReady?.()===false?null:({id:window.STONEFELLOW_CHAT_CONTINUITY?.conversationId?.()||0,agent:Number(window.STONEFELLOW_CHAT?.agentId||0)}),
    conversationUrl:ref=>{const u=new URL(cfg.chatUrl,location.href);if(Number.isSafeInteger(Number(ref?.id))&&Number(ref.id)>0){u.searchParams.set('conversation_id',String(ref.id));u.searchParams.set('agent',Number(ref.agent)>0?String(Number(ref.agent)):'system');}return u.href;},
    participantUpdates:body=>api(cfg.participantUpdatesEndpoint,{...body,agent_id:Number(adapter.conversationRef()?.agent)||0}),
    creativePhoto:async(id,data,signal)=>(await participantApi({...data,action:'allow' in data?'creative_photo_save':'creative_photo_status',
      participant_id:Number(id)},signal)).permission,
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
    stop:()=>{window.VP3AgentScreenShare?.stop();voiceEpoch++;preparing=false;audible=false;window.VP3ConversationControls?.stop();window.STONEFELLOW_NOTIFICATION_CENTER?.cancelSpeech?.();if(recording())window.StonefellowMediaStudio?.close?.();},
    greet:async(text,isCurrent=()=>true)=>{
      const epoch=++voiceEpoch;preparing=true;
      try{await voiceReady;if(epoch!==voiceEpoch||!isCurrent())return false;return await window.STONEFELLOW_NOTIFICATION_CENTER?.announceWhen(text,()=>epoch===voiceEpoch&&isCurrent());}
      finally{if(epoch===voiceEpoch)preparing=false;}
    },
    registerDisplayStream:stream=>stream.getVideoTracks().forEach(track=>displayTracks.add(track)),
    // Register the exact receiver tracks. New local tracks on the same stream still
    // block another camera request, regardless of element attributes.
    registerRemoteViewer:stream=>stream.getVideoTracks().forEach(track=>remoteTracks.add(track)),
    cameraAllowed:async({allowHidden=false,source=null}={})=>(allowHidden||!document.hidden)&&!!window.isSecureContext&&!!navigator.mediaDevices?.getUserMedia
      &&!Array.from(document.querySelectorAll('video')).some(video=>{
        const stream=video.srcObject;
        return stream!==source&&stream?.getVideoTracks?.().some(track=>track.readyState==='live'
          &&!displayTracks.has(track)&&!remoteTracks.has(track)&&!track.getSettings?.()?.displaySurface);
      }),
    loadEyesProfiles:async({signal}={})=>{
      const [data,local]=await Promise.all([participantApi(undefined,signal),samples('read',null,null,alwaysCurrent,signal)]);
      return data.profiles.map(p=>{
        const id=String(p.id),saved=local.find(row=>row.id===id);
        const revision=consentRevision(p,'visual'),enabled=activeConsent(p,'visual');
        const record=enabled&&saved?.consentRevision===revision?saved:null;
        return {id,name:p.display_name,consentRevision:revision,recognitionEnabled:enabled,
          portraitRefreshEnabled:record?.portraitRefreshEnabled===true,portraitUpdatedAt:record?.portraitUpdatedAt||0,
          portraits:window.VP3EyesCore.cleanPortraits(record?.portraits),embeddings:record?.embeddings||[],
          inactivePortraitCount:record?0:window.VP3EyesCore.cleanPortraits(saved?.portraits).length};
      });
    },
    introduceEyes:async({name,isCurrent=alwaysCurrent})=>{
      const data=await participantApi();if(!isCurrent())throw Error('Introduction stopped.');
      const existing=data.profiles.filter(p=>p.display_name.normalize('NFKC').toLocaleLowerCase()===name.normalize('NFKC').toLocaleLowerCase());
      if(existing.length>1)throw Error('More than one participant has that name. Choose the participant in Eyes.');
      if(existing.length)return {id:String(existing[0].id),name:existing[0].display_name,consentRevision:consentRevision(existing[0],'voice')};
      const created=await participantApi({action:'save_profile',display_name:name,relationship:'guest'});
      const p=profileFor(created,created.participant_id);if(!p)throw Error('Participant name could not be saved.');
      return {id:String(p.id),name:p.display_name,consentRevision:consentRevision(p,'voice')};
    },
    enrollEyes:async({id,name,embeddings,portraits=[],portraitRefreshEnabled=false,consentRevision:expected,isCurrent=alwaysCurrent,signal})=>{
      const pictures=window.VP3EyesCore.cleanPortraits(portraits);
      if(pictures.length!==3)throw Error('Three valid photos are required. Please try again.');
      if(!isCurrent()||signal?.aborted)throw cancelled();
      let data=await participantApi(undefined,signal);
      if(!isCurrent())throw cancelled();
      if(!id){
        data=await participantApi({action:'save_profile',display_name:name,relationship:'guest'},signal);
        id=String(data.participant_id);
      }
      const profile=profileFor(data,id);
      if(!profile)throw Error('Participant unavailable.');
      if(!isCurrent()||signal?.aborted)throw cancelled();
      const revision=await allowLocalConsent(profile,'visual',expected,signal);
      const saved=await samples('update',id,previous=>({consentRevision:revision,embeddings,
        portraits:window.VP3EyesCore.cleanPortraits([...(previous?.consentRevision===revision?previous.portraits||[]:[]),...pictures]),
        portraitRefreshEnabled:portraitRefreshEnabled===true,portraitUpdatedAt:Date.now()}),isCurrent,signal);
      if(!saved?.saved)throw Error('Photos were not saved. Please try again.');
      return {id,saved:true,portraitsSaved:pictures.length};
    },
    setEyesPhotoRefresh:async({id,enabled,isCurrent=()=>true})=>{
      const p=(await adapter.loadEyesProfiles()).find(p=>p.id===String(id));
      if(!p?.recognitionEnabled||!p.embeddings.length||!isCurrent())throw Error('Save local recognition samples first.');
      await samples('update',id,previous=>previous?.consentRevision===p.consentRevision?{...previous,portraitRefreshEnabled:enabled===true}:null,isCurrent);
    },
    refreshEyesPortrait:async({id,portrait,isCurrent=()=>true,signal})=>{
      // Refresh never grants consent or changes the original recognition embeddings.
      const p=(await adapter.loadEyesProfiles({signal})).find(p=>p.id===String(id));
      if(!window.VP3EyesCore.portraitDue(p)||!isCurrent())return {saved:false};
      const pictures=window.VP3EyesCore.cleanPortraits([portrait]);if(pictures.length!==1)throw Error('No photo was captured.');
      return samples('update',id,previous=>{
        if(previous?.consentRevision!==p.consentRevision||!window.VP3EyesCore.portraitDue({...p,portraits:previous.portraits,portraitUpdatedAt:previous.portraitUpdatedAt,portraitRefreshEnabled:previous.portraitRefreshEnabled}))return null;
        return {...previous,portraits:window.VP3EyesCore.cleanPortraits([...(previous.portraits||[]),...pictures]),portraitUpdatedAt:Date.now()};
      },isCurrent,signal);
    },
    loadVoiceProfiles:async({signal}={})=>{
      const [data,local]=await Promise.all([participantApi(undefined,signal),samples('read',null,null,alwaysCurrent,signal)]);
      return data.profiles.map(p=>{
        const id=String(p.id),revision=consentRevision(p,'voice'),enabled=activeConsent(p,'voice');
        const voice=local.find(row=>row.id==='voice:'+id),trained=local.find(row=>row.id==='trained-voice:'+id);
        const embeddings=enabled&&voice?.consentRevision===revision?voice.embeddings||[]:[];
        const updated=embeddings.filter(v=>v?.length===64);
        const ready=updated.length>=3?updated:embeddings.filter(v=>v?.length!==64);
        return {id,name:p.display_name,consentRevision:revision,voiceConsent:enabled,
          voiceEmbeddings:ready.length>=3?ready:embeddings,voiceProfileLegacy:ready.length>=3&&ready[0]?.length===32,
          voiceTrainedProfile:enabled&&trained?.consentRevision===revision?trained.profile||null:null,
          voiceRecognitionEnabled:enabled&&embeddings.length>0,voiceProfileReady:enabled&&ready.length>=3};
      });
    },
    saveTrainedVoiceProfile:async request=>{
      const lib=await import(new URL('./voice-trained-core.js',new URL(cfg.trainedVoiceUrl,location.href)).href);
      const vectors=request.embeddings.map(lib.unitVector);
      if(vectors.length!==3||vectors.some(v=>!v))throw Error('Three accepted voice samples are required.');
      const {id,name,record}=await updateVoiceRecord(request,'trained-voice:'+request.id,previous=>{
        const old=request.append?lib.cleanProfile(previous?.profile):null;
        return {profile:{feature:lib.FEATURE,revision:lib.REVISION,consentedAt:new Date().toISOString(),
          embeddings:[...(old?.embeddings||[]),...vectors].slice(-lib.MAX_SAMPLES),rawAudioStored:false}};
      });
      return {id,name,samples:record.profile.embeddings.length};
    },
    saveLightweightVoiceProfile:async request=>{
      const lib=await import(new URL(cfg.voiceFeatureUrl,location.href).href);
      const vectors=request.embeddings.map(lib.normalizeVoiceEmbedding);
      const dimensions=vectors[0]?.length;
      if(vectors.length!==3||vectors.some(vector=>!lib.validVoiceEmbedding(vector,dimensions)))
        throw Error('Three compatible voice samples are required.');
      const {id,name,record}=await updateVoiceRecord(request,'voice:'+request.id,previous=>{
        const existing=request.append?(previous?.embeddings||[]).filter(vector=>lib.validVoiceEmbedding(vector,dimensions)&&lib.voiceCosine(vector,vector)>0):[];
        return {embeddings:[...existing,...vectors].slice(-lib.VOICE_PROFILE_MAX_SAMPLES)};
      });
      return {id,name,samples:record.embeddings.length};
    },
    saveTrainedVoiceSample:async request=>{
      const lib=await import(new URL('./voice-trained-core.js',new URL(cfg.trainedVoiceUrl,location.href)).href);
      const vector=lib.unitVector(request.embedding);
      if(!vector)throw Error('Trained voice sample is unavailable.');
      const {id,name,consentRevision,record}=await updateVoiceRecord(request,'trained-voice:'+request.id,previous=>{
        const saved=lib.cleanProfile(previous?.profile);
        const profile={feature:lib.FEATURE,revision:lib.REVISION,consentedAt:saved?.consentedAt||new Date().toISOString(),
          embeddings:[...(saved?.embeddings||[]),vector].slice(-lib.MAX_SAMPLES),rawAudioStored:false};
        return {profile};
      });
      return {id,name,consentRevision,voiceTrainedProfile:record.profile,voiceEmbeddings:record.profile.embeddings,
        voiceProfileReady:record.profile.embeddings.length>=lib.MIN_SAMPLES};
    },
    saveVoiceSample:async request=>{
      const compatible=v=>v?.length===request.embedding.length;
      const {id,name,consentRevision,record}=await updateVoiceRecord(request,'voice:'+request.id,previous=>{
        // Keep an older working set until three compatible replacements
        // have been accepted. Cancellation never erases the earlier voice.
        const old=previous?.embeddings||[],next=[...old.filter(compatible),request.embedding].slice(-5);
        return {embeddings:next.length>=3?next:[...old.filter(v=>!compatible(v)).slice(-3),...next]};
      });
      const voiceEmbeddings=record.embeddings.filter(compatible);
      return {id,name,consentRevision,voiceEmbeddings,voiceRecognitionEnabled:true,voiceProfileReady:voiceEmbeddings.length>=3};
    },
    revokeLocalRecognition:(id,modality)=>participantApi({action:'revoke_local_'+modality+'_recognition',participant_id:Number(id)}),
    forgetVoice:id=>samples('forgetVoice',id),
    forgetEyes:id=>samples('remove',id),recordEyes:(event,signal)=>api(cfg.eyesEndpoint,event,true,signal),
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
