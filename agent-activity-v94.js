(() => {
  'use strict';
  const cfg=window.STONEFELLOW_ACTIVITY||{};if(!cfg.endpoint||!cfg.csrf)return;
  let lastMeaningful=Date.now(),hiddenAt=document.hidden?Date.now():0,lastState='',taskTitle=String(cfg.taskTitle||''),taskKey=String(cfg.taskKey||'');
  let timer=0,sending=false,lastSentContext='',closed=false,activitySequence=0,clockOffset=0,clockAnchored=false;
  let lastCoreContext=null,lastCoreKey='',lastCoreAt=0,heartbeatController=null,lastSentAvailability='',liveTimer=0,lastLiveAt=0;
  let ownerInteractionAt=0,ownerInteractionChat=0;
  const chatSurface=(cfg.surface||'chat')==='chat';
  const pageCsrf=String(cfg.csrf),pageEndpoint=String(cfg.endpoint),pageOwner=Number(window.STONEFELLOW_CHAT?.userId||0);
  const pageAgent=Number(window.STONEFELLOW_CHAT?.agentId||0);
  const pageBinding=String(window.STONEFELLOW_CHAT?.workingAttentionBinding||'');
  const currentBinding=()=>window.STONEFELLOW_ACTIVITY===cfg&&String(cfg.csrf)===pageCsrf&&String(cfg.endpoint)===pageEndpoint
    &&(!pageOwner||(Number(window.STONEFELLOW_CHAT?.userId||0)===pageOwner
      &&Number(window.STONEFELLOW_CHAT?.agentId||0)===pageAgent
      &&String(window.STONEFELLOW_CHAT?.workingAttentionBinding||'')===pageBinding));
  // A document-scoped key distinguishes a late background heartbeat/pagehide
  // from the tab that currently owns the account's foreground activity row.
  const activityTab=(()=>{try{const bytes=new Uint8Array(16);crypto.getRandomValues(bytes);return [...bytes].map(byte=>byte.toString(16).padStart(2,'0')).join('');}catch(_error){return '';}})();
  if(activityTab&&pageOwner)window.VP3DddDocumentV14=()=>currentBinding()?activityTab:"";
  const observation=()=>({activity_observed_at:Math.round(Date.now()+clockOffset),activity_sequence:++activitySequence});
  function acceptClock(data){
    if(clockAnchored||!currentBinding()||!Number.isSafeInteger(data?.server_time_ms)||!Number.isSafeInteger(data?.owner_user_id)
        ||data.owner_user_id<1||(pageOwner&&data.owner_user_id!==pageOwner))return;
    const offset=data.server_time_ms-Date.now();
    if(Math.abs(offset)>86400000)return;
    // Ordinary network latency must not give otherwise synchronized tabs
    // different clocks. Material skew is corrected from this bound response.
    clockOffset=Math.abs(offset)>5000?offset:0;clockAnchored=true;
    if(clockOffset!==0)lastSentContext='';
  }
  const canonicalChat=()=>window.STONEFELLOW_CHAT_CONTINUITY_V87||window.STONEFELLOW_CHAT_CONTINUITY;
  const linkedConversation=()=>Number(canonicalChat()?.conversationId?.()??cfg.conversationId??new URLSearchParams(location.search).get('conversation_id')??0);
  const contextKey=value=>JSON.stringify({...value,live_context:value.live_context
    ?window.VP3LiveContext?.semantic?.(value.live_context)||null:null});
  // Activity timestamps change on every keystroke. The actual observation
  // still sends the newest timestamp, but it must not reset Retry-After.
  const availabilityKey=value=>JSON.stringify({...value,live_context:null,owner_interaction_at_ms:null});
  function scheduleLive(){
    if(closed||!currentBinding()||liveTimer)return;
    liveTimer=setTimeout(()=>{liveTimer=0;lastLiveAt=Date.now();if(contextKey(context())!==lastSentContext)void heartbeat('live_context_changed',true);},Math.max(100,2000-(Date.now()-lastLiveAt)));
  }
  function context(){
    const focused=!document.hidden&&document.hasFocus();
    const value={track_id:Number(cfg.trackId||0),project_id:Number(cfg.projectId||0),conversation_id:linkedConversation(),task_title:taskTitle,task_kind:cfg.surface||'chat',task_key:taskKey,path:location.pathname+location.search,visible:!document.hidden};
    if(activityTab){value.activity_tab=activityTab;value.focused=focused;}
    const canonical=canonicalChat();
    const facade=window.STONEFELLOW_CHAT_CONTINUITY;
    const input=document.getElementById('chatInput');
    if(activityTab&&(cfg.surface||'chat')==='chat'&&value.conversation_id>0&&input&&typeof canonical?.isReady==='function'){
      const voiceState=String(document.body?.dataset.stonefellowAgentState||'');
      const ready=canonical.isReady()&&!canonical.isRestoring?.()
        &&Number(canonical.agentId?.()??pageAgent)===pageAgent&&currentBinding();
      let busyReason=null;
      if(!ready)busyReason='restore';
      else if(voiceState==='speaking')busyReason='voice_playback';
      else if(canonical.isBusy?.())busyReason='chat_request';
      else if(facade?.hasVoicePreview?.())busyReason='voice_preview';
      else if(String(input.value||'').trim()!=='')busyReason=canonical.composerDraftOrigin?.()||'draft';
      else if(facade?.isBusy?.()||['thinking','processing'].includes(voiceState))busyReason='voice_turn';
      value.chat_focused=focused&&ready;
      value.chat_busy=busyReason!==null;
      if(busyReason!==null)value.chat_busy_reason=busyReason;
      value.media_playing=Array.from(document.querySelectorAll('audio,video')).some(player=>!player.paused&&!player.ended)
        ||window.VP3_CHAT_YOUTUBE_V1?.isPlaying?.()===true;
    }
    if((cfg.surface||'chat')==='chat'&&activityTab&&pageOwner&&pageBinding&&currentBinding()&&canonical?.isReady?.()&&!canonical.isRestoring?.()
      &&value.conversation_id>0&&Number(canonical.agentId?.()??pageAgent)===pageAgent){
      window.VP3LiveContext?.bindActivity?.(activityTab,clockOffset);
      const live=window.VP3LiveContext?.snapshot?.()||null;
      value.owner_user_id=pageOwner;value.agent_id=pageAgent;
      value.live_context=value.chat_focused===true&&clockAnchored?live:null;
      if(value.chat_focused===true&&clockAnchored&&ownerInteractionChat===value.conversation_id
        &&ownerInteractionAt>0&&Date.now()-ownerInteractionAt<=90000){
        value.owner_interaction_at_ms=Math.round(ownerInteractionAt+clockOffset);
      }
      const source=window.STONEFELLOW_TRANSCRIPTION_CANVAS?.sourceContext?.();
      if(value.chat_focused===true&&Number.isSafeInteger(source?.session_id)&&source.session_id>0){
        value.transcript_source_id=source.session_id;
      }
    }
    return value;
  }
  const activeMedia=()=>{if(!['stem','video'].includes(String(cfg.surface||'')))return false;return [...document.querySelectorAll('audio,video')].some(el=>!el.paused&&!el.ended&&el.readyState>1&&!el.closest('.chat-media-studio'));};
  const recording=()=>!!document.querySelector('.recording,[data-recording="true"],[data-live-recording="true"]');
  function classify(){const now=Date.now(),elapsed=(now-lastMeaningful)/1000;if(recording()||activeMedia())return 'working';if(document.hidden){const hidden=(now-(hiddenAt||now))/1000;return hidden>120?'idle':'paused';}if(elapsed<=120)return 'working';if(elapsed<=480)return 'paused';return 'idle';}
  function publishCoreContext(data,sentContext,sentKey){
    const core=data?.agent_core_context,chat=canonicalChat();
    if(!core||!pageOwner||!pageBinding||!currentBinding()||closed||document.hidden||!document.hasFocus()
      ||contextKey(context())!==sentKey||!chat?.isReady?.()||chat.isRestoring?.()
      ||core.owner_user_id!==pageOwner||core.agent_id!==pageAgent
      ||core.working_attention_binding!==pageBinding||core.conversation_id!==sentContext.conversation_id
      ||Number(chat.conversationId?.())!==core.conversation_id
      ||Number(chat.agentId?.()??pageAgent)!==pageAgent||!core.health
      ||core.health.agent_id!==pageAgent||core.health.conversation_id!==core.conversation_id)return;
    if(core.budget_cards_posted>0||core.recovery_cards_posted>0)void chat.syncConversation?.(core.conversation_id)?.catch(()=>{});
    lastCoreContext=core;lastCoreKey=sentKey;lastCoreAt=Date.now();
    window.dispatchEvent(new CustomEvent('vp3:agent-core-context',{detail:core}));
  }
  function publishCoreError(reason,sentContext,sentKey){
    const chat=canonicalChat();
    if(!pageOwner||!pageBinding||closed||!currentBinding()||document.hidden||!document.hasFocus()
      ||contextKey(context())!==sentKey||!chat?.isReady?.()||chat.isRestoring?.()
      ||!Number.isSafeInteger(sentContext.conversation_id)||sentContext.conversation_id<1
      ||Number(chat.conversationId?.())!==sentContext.conversation_id
      ||Number(chat.agentId?.()??pageAgent)!==pageAgent)return;
    window.dispatchEvent(new CustomEvent('vp3:agent-core-context-error',{detail:{owner_user_id:pageOwner,
      agent_id:pageAgent,conversation_id:sentContext.conversation_id,working_attention_binding:pageBinding,reason}}));
  }
  // One timer per document. A retry replaces the next poll so a stalled
  // request can't be followed by both a timer and an immediate retry.
  let busyCount=0,busyUntil=0,busyAvailability='',retired=false;
  let lastAttempt=-Infinity,lastAttemptState='',wasFocused=false;
  const stagger=(base,spread)=>base+Math.floor(Math.random()*spread);
  const pollDelay=focused=>!chatSurface?30000:focused?stagger(27000,5000):stagger(45000,10000);
  function schedule(reason,delay){
    clearTimeout(timer);
    timer=setTimeout(()=>void heartbeat(reason,true),delay);
  }
  function retire(){
    retired=closed=true;
    clearTimeout(timer);clearTimeout(liveTimer);
  }
  async function heartbeat(reason='timer',force=false){
    if(closed||sending||window.VP3PageLeavingV1?.()||!currentBinding())return;
    const state=classify();if(!force&&state===lastState&&reason!=='timer')return;
    const sentContext=context(),sentKey=contextKey(sentContext),sentAvailability=availabilityKey(sentContext);
    const now=performance.now();
    // Coalesce typing, duplicate startup events and live changes while busy.
    // A different conversation, focus or privacy state must be sent promptly.
    if(sentAvailability===busyAvailability&&now<busyUntil){
      if(reason==='busy_retry'||reason==='timer')schedule(reason,Math.ceil(busyUntil-now));
      return;
    }
    if(chatSurface&&lastSentContext!==''&&sentAvailability===lastSentAvailability&&state===lastAttemptState&&now-lastAttempt<2000
      &&!['retry','timer','busy_retry','live_context_changed'].includes(reason)){
      if(sentKey!==lastSentContext)scheduleLive();
      return;
    }
    const focused=sentContext.visible&&document.hasFocus(),releasing=wasFocused&&!focused;
    wasFocused=focused;lastAttempt=now;lastAttemptState=state;
    clearTimeout(timer);
    sending=true;lastSentContext=sentKey;lastSentAvailability=sentAvailability;
    const controller=new AbortController();heartbeatController=controller;
    const requestTimeout=window.setTimeout(()=>controller.abort(),15000);
    let outcome='connection_failed',delay=0,next='timer',report;
    // Scope the passive timing report to the current saved Chat.
    try{if(chatSurface)report=window.VP3ChatConnectionDiagnosticsV1?.beginHeartbeat?.(sentContext.conversation_id);}catch{}
    function backoff(response){
      busyCount=Math.min(busyCount+1,4);
      const seconds=Number(response?.headers?.get?.('Retry-After'));
      const floor=Number.isFinite(seconds)&&seconds>0?Math.min(300,seconds)*1000:0;
      // Give a failed focus release one quick retry. Other background
      // requests can wait for the next periodic Chat check.
      const fast=busyCount<=3&&(!chatSurface||focused||(releasing&&busyCount===1));
      if(fast){
        next='busy_retry';
        const base=2000*2**(busyCount-1);
        delay=stagger(Math.max(floor,base),base/5);
      }else{
        // After the burst, resample on a slower, staggered cadence. Avoid
        // locking into the same phase as another tab or a periodic worker.
        delay=Math.max(floor,chatSurface&&focused?stagger(18000,8000):pollDelay(focused));
      }
      busyUntil=performance.now()+delay;busyAvailability=sentAvailability;
    }
    try{
      const headers={'Content-Type':'application/json'};
      if(pageBinding)headers['X-VP3-Working-Attention']=pageBinding;
      const r=await fetch(pageEndpoint,{method:'POST',credentials:'same-origin',headers,signal:controller.signal,
        body:JSON.stringify({action:'heartbeat',csrf_token:pageCsrf,surface:cfg.surface||'chat',state,reason,context:{...sentContext,...observation()}})});
      const d=await r.json().catch(()=>null);
      if(closed||heartbeatController!==controller||!currentBinding())return;
      if(controller.signal.aborted)throw new Error('Heartbeat timed out');
      const issue=r.status===409?r.headers?.get?.('X-VP3-Activity-Issue'):null;
      const staleBinding=r.status===409&&(d?.code==='activity_changed'||issue==='activity_changed');
      if(staleBinding){
        // A pageshow may restart a cached page, never a retired account.
        retire();outcome='activity_changed';
      }
      if((r.status===401||r.status===403||r.status===419||staleBinding)
        &&reason!=='timer'&&reason!=='busy_retry'&&document.hasFocus()&&!document.hidden){
        window.dispatchEvent?.(new Event('vp3:browser-check'));
      }
      if(staleBinding)return;
      if((r.status===409&&(d?.code==='activity_busy'||issue==='activity_busy'))||r.status===503){
        outcome=r.status===409?'activity_busy':'activity_unavailable';backoff(r);
        return;
      }
      if(r.ok&&d?.ok&&pageOwner&&Number.isSafeInteger(d.owner_user_id)&&d.owner_user_id!==pageOwner){
        retire();outcome='activity_changed';return;
      }
      if(r.ok&&d?.ok){
        busyCount=0;busyUntil=0;busyAvailability='';
        acceptClock(d);
        // A fenced or ignored observation can return an HTTP 200 snapshot.
        // It cannot renew this document's activity or confirm a recovery.
        if(availabilityKey(context())!==sentAvailability)return;
        if(d.activity_saved===false){
          outcome='skipped';document.documentElement.dataset.agentActivity='skipped';return;
        }
        outcome=d.activity_saved===true&&d.owner_user_id===pageOwner?'saved':'unconfirmed';
        publishCoreContext(d,sentContext,sentKey);
        const failed=d.agent_core_context_error;
        if(failed&&failed.owner_user_id===pageOwner&&failed.conversation_id===sentContext.conversation_id
          &&failed.working_attention_binding===pageBinding
          &&['storage_unavailable','context_unavailable','runtime_unavailable'].includes(failed.reason)){
          publishCoreError('connection_failed',sentContext,sentKey);
        }
        if(lastState&&lastState!==state)document.dispatchEvent(new CustomEvent('stonefellow:proactive-refresh',{detail:{activity:d.activity}}));
        lastState=state;document.documentElement.dataset.agentActivity=state;
      }else publishCoreError('connection_failed',sentContext,sentKey);
    }catch(e){
      if(!closed&&heartbeatController===controller&&currentBinding()){
        outcome=controller.signal.aborted?'timeout':'connection_failed';
        if(chatSurface)backoff();
        publishCoreError(outcome,sentContext,sentKey);
      }
    }finally{
      window.clearTimeout(requestTimeout);
      // A departed document can no longer affect a restored one.
      if(heartbeatController===controller){
        heartbeatController=null;
        sending=false;
        if(currentBinding()){
          const latest=context(),transition=availabilityKey(latest)!==sentAvailability;
          if(!closed){
            if(!delay)delay=pollDelay(focused);
            schedule(next,delay);
            if(transition||lastSentContext==='')queueMicrotask(()=>heartbeat('availability_changed',true));
            else if(contextKey(latest)!==sentKey)scheduleLive();
          }
          if(!transition)try{report?.(outcome,delay,focused&&sentContext.chat_focused===true);}catch{}
        }
      }
    }
  }
  function meaningful(reason='interaction'){lastMeaningful=Date.now();if(document.hidden)return;const prior=lastState;lastState='';heartbeat(reason,true);if(prior==='idle'||prior==='paused')document.dispatchEvent(new CustomEvent('stonefellow:proactive-refresh'));}
  function rememberOwnerInteraction(event,kind){
    if(!event.isTrusted||!(event.target instanceof Element)||document.hidden||!document.hasFocus()||(cfg.surface||'chat')!=='chat'
      ||!pageOwner||!pageBinding||!currentBinding()||window.VP3ParticipantContinuity?.selectedContext?.())return false;
    const chat=canonicalChat(),cid=linkedConversation();
    if(!chat?.isReady?.()||chat.isRestoring?.()||cid<1||Number(chat.agentId?.()??pageAgent)!==pageAgent)return false;
    if(kind==='composer'&&!event.target.closest('#chatInput'))return false;
    if(kind==='player'&&!event.target.closest('button[data-player-toggle],button[data-player-prev],button[data-player-next],'
      +'input[data-player-seek],button[data-listening-toggle],button[data-resume-track],button[data-drawer-play],'
      +'button[data-play-album],button[data-play-playlist],button[data-queue-play],button.vp3-youtube-play,button.vp3-youtube-close,'
      +'a.vp3-youtube-watch'))return false;
    ownerInteractionAt=Date.now();ownerInteractionChat=cid;
    return true;
  }
  ['pointerdown','keydown','input','change','submit','dragstart','drop'].forEach(type=>document.addEventListener(type,e=>{
    if(type==='keydown'&&['Shift','Control','Alt','Meta'].includes(e.key))return;
    if((type==='pointerdown'||type==='keydown')&&(cfg.surface||'chat')==='chat')window.VP3LiveContext?.noteChatInput?.(e);
    if(type==='input'&&e.target instanceof Element&&e.target.matches('input[data-player-seek]'))rememberOwnerInteraction(e,'player');
    else if(type==='pointerdown'||type==='keydown'||type==='input')rememberOwnerInteraction(e,'composer');
    // Chat labels a typed draft at the input target. Read its state once
    // after that listener instead of sending a generic draft first.
    if(type==='input'&&e.bubbles&&e.target===document.getElementById('chatInput'))return;
    meaningful(type);
  },{capture:true,passive:type==='pointerdown'}));
  document.addEventListener('input',e=>{
    if(e.target===document.getElementById('chatInput'))meaningful('input');
  });
  document.addEventListener('click',event=>{
    if(rememberOwnerInteraction(event,'player'))meaningful('player_control');
  },{capture:true});
  document.addEventListener('stonefellow:task-start',e=>{taskTitle=String(e.detail?.title||taskTitle);taskKey=String(e.detail?.key||taskKey);meaningful('task_start');});
  document.addEventListener('visibilitychange',()=>{hiddenAt=document.hidden?Date.now():0;heartbeat(document.hidden?'hidden':'visible',true);});
  window.addEventListener('focus',()=>heartbeat('focus',true));
  window.addEventListener('blur',()=>heartbeat('blur',true));
  window.addEventListener('pagehide',()=>{
    const valid=!closed&&currentBinding();
    closed=true;clearTimeout(timer);clearTimeout(liveTimer);liveTimer=0;
    heartbeatController?.abort();heartbeatController=null;sending=false;
    if(!valid)return;
    lastMeaningful=0;
    const priorContext=context(),departed={...priorContext,...observation(),visible:false,focused:false,
      chat_focused:false,chat_busy:true,...(Object.hasOwn(priorContext,'live_context')?{live_context:null}:{})};
    const form=new FormData();
    form.append('action','heartbeat');form.append('csrf_token',String(cfg.csrf));form.append('surface',String(cfg.surface||'chat'));
    form.append('state','idle');form.append('reason','pagehide');form.append('context',JSON.stringify(departed));
    if(pageBinding)form.append('working_attention_binding',pageBinding);
    try{navigator.sendBeacon?.(cfg.endpoint,form);}catch(e){}
  });
  window.addEventListener('pageshow',()=>{
    if(retired)return;
    if(closed){closed=false;lastSentContext='';lastAttempt=-Infinity;busyUntil=0;}
    void heartbeat('pageshow',true);
  });
  window.addEventListener('vp3:chat-context-ready',()=>void heartbeat('chat_ready',true));
  window.addEventListener('vp3:live-context-changed',scheduleLive);
  window.addEventListener('vp3:transcript-source-changed',scheduleLive);
  window.addEventListener('vp3:live-context-ready',()=>{window.VP3LiveContext?.bindActivity?.(activityTab,clockOffset);scheduleLive();});
  window.StonefellowAgentActivity={activityTab:()=>activityTab,markTask:(title,key='')=>{taskTitle=String(title||taskTitle);taskKey=String(key||taskKey);meaningful('task_mark');},snapshot:()=>({state:classify(),taskTitle,taskKey}),
    refreshCoreContext:()=>{lastSentContext='';return heartbeat('retry',true);},
    coreContext:()=>!closed&&currentBinding()&&!document.hidden&&document.hasFocus()
      &&lastCoreContext&&contextKey(context())===lastCoreKey&&Date.now()-lastCoreAt<90000
      ?{...lastCoreContext,health:{...lastCoreContext.health}}:null};
  schedule('load',250);
  // Only semantic availability changes produce an extra request; this is not
  // another inference loop and does not turn mouse movement into Chat activity.
  if(chatSurface)setInterval(()=>{
    if(!closed&&currentBinding()&&availabilityKey(context())!==lastSentAvailability)void heartbeat('availability_changed',true);
  },1000);
})();
