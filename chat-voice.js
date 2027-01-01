(() => {
  'use strict';

  const BUILD='chat-voice-proactive-v244-20260922-speech-recovery-20261031-mic-startup-20261101-quiet-abort-20261102';
  const POST_SPEECH_ECHO_MS=4000;
  const POST_SPEECH_LISTEN_DELAY=360;
  const TURN_END_PAUSE_MS=1800;
  const BARGE_RELEASE_TIMEOUT_MS=650;
  const NEAR_FIELD_WINDOW_MS=1100;
  const BARGE_FINAL_GRACE_MS=2500;
  const bargeTime=()=>globalThis.performance?.now?.()??Date.now();
  const START_WATCHDOG_MS=2200;
  const RESTORE_WAIT_MS=12000;
  const SHORT_COMMANDS=new Set(['yes','no','stop','pause','play','mute','solo','cancel','continue','resume','next','back','save','undo','redo','listen']);
  const SHORT_PROACTIVE_ANSWERS=new Set(['ok','okay','yeah','yep']);
  const TAB_SETUP_NUMBERS=['zero','one','two','three','four','five','six','seven','eight','nine','ten','eleven','twelve','thirteen','fourteen','fifteen','sixteen','seventeen','eighteen','nineteen','twenty'];
  const cfg=window.STONEFELLOW_CHAT||{};
  const replyWindowMs=cfg.replyWindowMs;
  const RESPONSE_WINDOW_MS=Number.isSafeInteger(replyWindowMs)&&replyWindowMs>=1000&&replyWindowMs<=60000?replyWindowMs:15000;
  const boot=window.STONEFELLOW_CHAT_VOICE_BOOT||{};
  const form=document.getElementById('chatForm');
  const input=document.getElementById('chatInput');
  const send=document.getElementById('sendChatButton');
  const status=document.getElementById('chatVoiceStatus');
  const button=boot.button||document.getElementById('chatVoiceButtonLegacyDormant')||document.getElementById('chatVoiceButton');
  const SpeechRecognitionCtor=window.SpeechRecognition||window.webkitSpeechRecognition||null;
  const AgentContext=window.StonefellowAgentContext||null;
  const identityCfg=window.STONEFELLOW_AGENT_IDENTITY_V236||{};
  const PremiumVoice=window.StonefellowPremiumVoiceV122||null;

  if(!form||!input||!send||!button)return;

  if(button.id!=='chatVoiceButton')button.id='chatVoiceButton';
  button.disabled=typeof SpeechRecognitionCtor!=='function';
  button.title=button.disabled?'Live speech recognition is not supported by this browser.':'Start or stop voice conversation with Stonefellow';
  button.setAttribute('aria-description','While you enable listening, coarse local sound activity and silence help the Agent time its replies. These activity signals contain no microphone audio, transcript or classified sounds.');

  const userId=Number(cfg.userId||0);
  const MODE_KEY=`stonefellow:voice-mode:${userId}`;
  const AGENT_VOICE_SYNC_KEY=`vp3:agent-voice-sync:${userId}`;
  const previousFetch=window.fetch;
  const nativeFetch=previousFetch.bind(window);
  const chatUrl=(()=>{try{return new URL(String(cfg.endpoint||''),location.href);}catch(error){return null;}})();
  const chatStreamUrl=(()=>{try{return chatUrl?new URL('chat-stream-v121.php',chatUrl).toString():'';}catch(error){return '';}})();
  const premium=typeof PremiumVoice==='function'?PremiumVoice({agentEndpoint:String(cfg.endpoint||'/api/chat.php'),csrf:String(cfg.csrf||'')}):null;

  let agentVoiceMaster=identityCfg.agentVoiceEnabled!==false;
  // Saved continuous mode never opens capture on a new page. Auto Greet can
  // open a bounded reply window after a separate permission check.
  let voiceOn=false;
  let waitingForChat=false;
  let responseWindowOwned=false,responseWindowClosing=false,responseWindowTimer=0,responseCleanupTimer=0,responseWindowUntil=0;
  let greetingResponseWindow=false;
  let autoGreet=cfg.autoGreetEnabled===true,greetingListenText=null;
  let proactiveTurn=null;
  let suspendedResponseCapture=false;
  const voiceFocused=()=>!document.hidden&&document.hasFocus?.()!==false;
  const traceReply=(state,code,record=proactiveTurn)=>window.VP3VoiceDiagnostics?.record('reply',state,code,record?.messageId);
  const traceAnnouncement=(state,code,messageId)=>window.VP3VoiceDiagnostics?.record('announcement',state,code,messageId);

  // Keep the recognizer's candidate separate from the request that may still
  // be speaking. A rejected interruption never takes ownership of its reply.
  let heardTrace,replyTrace,lastInputLevel=0;
  window.VP3VoiceTurnTrace=()=>voiceSubmitPending?replyTrace:undefined;
  function newVoiceTrace(){
    try{return window.VP3ConversationTrace?.begin?.('voice');}catch{}
  }
  function markVoice(id,code,details={}){
    if(id==null)return;
    try{window.VP3ConversationTrace?.emit?.(code,details,id);}catch{}
  }
  function heard(code,details){
    heardTrace??=newVoiceTrace();
    markVoice(heardTrace,code,details);
  }
  function speechOnset(interrupting=false){
    const levels=proof.micMonitorReady
      ?{level:lastInputLevel,noiseFloor:inputNoiseFloor,threshold:Math.max(.018,inputNoiseFloor*2.65+.004)}
      :{};
    heard('mic.speech',interrupting?{...levels,status:'interrupting'}:levels);
  }
  function micIssue(reason){
    markVoice(heardTrace??replyTrace??newVoiceTrace(),'mic.error',{reason});
  }
  const micFault=kind=>['network','not-allowed','service-not-allowed','audio-capture','language-not-supported','bad-grammar'].includes(kind)?kind:'recognition-failed';
  function profileEvidence(decision){
    // Only fixed reason codes and the local display label of a confirmed
    // match. No audio, speaker vectors, participant IDs, notes or transcripts.
    const allowedReasons=['noise','quiet','overlap','unavailable','clipping','steady-noise','too-short','stale-audio',
      'unknown','ambiguous','mixed','corrected','unassigned','camera-voice-conflict','stale-camera','cancelled','revoked',
      'recognition-check','guided-enrollment','enrollment','invited-introduction','participant-correction','speaker-check-failed'];
    const reason=decision?.noiseKind||decision?.reason;
    const score=decision?.participant?.confidence??decision?.confidence;
    const speaker=decision?.participant?.display_name;
    return {
      ...(allowedReasons.includes(reason)?{reason}:{}),
      ...(Number.isFinite(score)&&score>=0&&score<=1?{confidence:score}:{}),
      ...(decision?.allowed&&typeof speaker==='string'?{speaker:speaker.slice(0,80)}:{})
    };
  }
  function voiceEngine(){
    try{
      if(!window.VP3VoiceGuard)return 'unavailable';
      if(window.VP3VoiceGuard.isEnabled?.()===false)return 'disabled';
      return window.VP3TrainedVoice?.enabled?.()?'trained':'lightweight';
    }catch{return 'unavailable';}
  }
  const activeRecognizers=new Set();
  const releaseTimers=new Map();let releaseBlocked=false;
  function nativeEnded(current){activeRecognizers.delete(current);if(!activeRecognizers.size)releaseBlocked=false;clearTimeout(releaseTimers.get(current));releaseTimers.delete(current);}
  function awaitNativeEnd(current){
    if(!activeRecognizers.has(current)||releaseTimers.has(current))return;
    releaseTimers.set(current,setTimeout(()=>{
      releaseTimers.delete(current);if(!activeRecognizers.has(current)||!voiceOn)return;
      releaseBlocked=true;micIssue('release-timeout');proof.lastError='The browser speech service did not release the microphone. Reload this page to reconnect.';log('SR_RELEASE_BLOCKED',{});
      if(suspendedResponseCapture&&(speaking||processing||voiceSubmitPending||activeRequest))return;
      disableVoice({persist:false});setAgentState('error',proof.lastError);
    },5000));
  }
  function resumeAfterRelease(){
    if(!recognition){recognitionStarting=false;recognitionListening=false;}
    if(!bargeRecognition){bargeStarting=false;bargeListening=false;}
    if(!voiceOn||responseWindowClosing||bargeCapturing)return;
    if(canListenForBarge()){
      if(!bargeRecognition&&!bargeRestartTimer)setTimeout(()=>startBarge(),0);
    }else if(!processing&&!speaking&&!textBusy&&!voiceSubmitPending&&!restartTimer&&!recognition){
      scheduleListening(POST_SPEECH_LISTEN_DELAY,'native-released');
    }
  }
  let recognition=null;
  let recognitionStarting=false;
  let recognitionListening=false;
  let recognitionStopReason='';
  let recognitionFailures=0;
  let lastRecognitionFailureAt=0;
  let speechRetryAt=0,speechRetryQuiet=false,speechOffline=navigator.onLine===false;
  const SPEECH_RETRY_MAX_MS=30000;
  let restartTimer=0;
  let recognitionStartTimer=0;
  let recognitionRestoreTimer=0;
  let inputStream=null;
  let inputTrack=null;
  let inputTrackPromise=null;
  let micGeneration=0,captureTicket=null;
  function claimCapture(takeover=false){
    const lease=window.StonefellowVoiceLeaseV122;
    if(!lease)return true;
    if(captureTicket?.isCurrent())return true;
    captureTicket?.release();captureTicket=lease.acquireCapture('chat',{takeover});
    return !!captureTicket;
  }
  function releaseCapture(){captureTicket?.release();captureTicket=null;}
  let inputTrackMode='default',enrollmentPcmOnly=false,draftDictation=null;
  let inputContext=null;
  let inputAnalyser=null;
  let inputMonitorFrame=0;
  let inputNoiseFloor=.012;
  let lastNearFieldAt=0,quietFrames=0,lastQuietAt=0;
  const microphonePageAgent=Number(cfg.agentId||0);
  let microphoneSequence=0,microphoneBinding=null,microphoneCaptureBinding=null,microphoneQuietSince=0,microphoneLastEmit=0,microphoneLastActivity='',microphoneWindowStarted=0;

  let bargeRecognition=null;
  let bargeStarting=false,bargeFailures=0,bargeStartTimer=0;
  let bargeListening=false;
  let bargeCapturing=false;
  let bargeLastText='';
  let bargeRestartTimer=0;
  let bargeCandidateText='';
  let bargeCandidateNormalized='';
  let bargeCandidateHits=0;
  let bargeCandidateAt=0;
  let bargeCaptureTimer=0;
  let bargeArmPending=false;
  let bargeArmTimer=0;

  let processing=false;
  let speaking=false;
  let textBusy=false;
  // Fetch resolves at headers. The originating Chat turn owns microphone
  // suspension through response decoding, rendering and composer recovery.
  let typedTurn=null;
  function beginTypedTurn(id){
    typedTurn=id;textBusy=true;resetPendingFinal();
    if(voiceOn){stopRecognition('text-send',true);setAgentState('thinking');}
  }
  function finishTypedTurn(id){
    if(typedTurn!==id)return;
    typedTurn=null;textBusy=false;
    if(voiceOn&&!speaking&&!processing&&!bargeCapturing){
      recognition=null;scheduleListening(120,'text-send-end');
    }
  }
  document.addEventListener('stonefellow:chat-turn',({detail})=>{
    if(!Number.isSafeInteger(detail?.turn)||detail.voice)return;
    if(detail.state==='pending')beginTypedTurn(detail.turn);
    else if(detail.state==='ready'||detail.state==='cancelled')finishTypedTurn(detail.turn);
  });
  let voiceSubmitPending=false;
  let queuedTranscript='';
  let activeRequest=null;
  let voiceDispatchGeneration=0;
  let voiceSubmitTimer=0;
  let voiceRouteId='';
  let voiceBinding=null;
  // An explicit, continuous conversation owns the interruption listener from
  // dispatch through playback. A bounded greeting, dictation or enrollment
  // must never acquire a second, unbounded microphone window.
  function canListenForBarge(){
    return voiceOn&&!responseWindowOwned&&!responseWindowClosing&&!draftDictation&&!enrollmentPcmOnly
      &&voiceFocused()&&(speaking||(processing&&voiceBinding!==null));
  }
  let lastConversationId=Math.max(0,Number(cfg.initialConversationId||AgentContext?.conversationId?.()||0));
  let pendingFinalTranscript='';
  let interimComposer=null;
  let turnEndTimer=0;
  let currentSpokenText='';
  let lastSpokenText='';
  let lastSpeechEndedAt=0;
  let speechEpoch=0;
  let activeSpeechEpoch=0;
  // Only an already enabled, continuously authorized local mirror can consume
  // the private clock. Never dispatch raw audio or observations as DOM events.
  let visibleSpeech=null;
  function clearVisibleSpeech(completed=false){
    visibleSpeech?.stop(completed);visibleSpeech=null;
  }
  function bindVisibleSpeech(data){
    clearVisibleSpeech();
    if(data&&!data.replayed&&!data.phone_tracking_context&&!data.private_email_read&&!data.owner_takeover&&!data.pending
      &&(!data.role||data.role==='assistant')&&!data.music_chat_v1&&!data.music_session_v1){
      visibleSpeech=window.VP3AgentEyes?.presentation?.start({
        conversation_id:data.conversation_id,agent_id:data.agent_id,assistant_message_id:data.assistant_message_id,
        user_message_id:data.user_message_id,role:'assistant'
      });
    }
  }
  function speechClock(epoch){
    return (audio,blob,index)=>{if(epoch===activeSpeechEpoch)visibleSpeech?.chunk(audio,blob,index)};
  }
  let externalSpeechEpoch=0;
  const events=[];
  let systemFallbackAnnounced=false;

  const proof=window.STONEFELLOW_CHAT_VOICE={
    build:BUILD,
    lifecycleBuild:'v157',
    microphoneStabilityBuild:'v1351',
    echoGuardBuild:'v157',
    fastVoiceBuild:'v144',
    pauseWindowMs:TURN_END_PAUSE_MS,
    pauseExtensions:0,
    aiTextStreaming:true,
    elevenLabsExclusive:false,
    elevenLabsPrimary:true,
    fastStreamTurns:0,
    fastStreamDeltas:0,
    premiumReady:false,
    premiumAudibleStarts:0,
    premiumPrestartFailures:0,
    premiumFullRetries:0,
    processedMicReady:false,
    processedTrackStarts:0,
    defaultMicStarts:0,
    micErrors:0,
    micMonitorReady:false,
    nearFieldSignals:0,
    noiseRejects:0,
    fillerRejects:0,
    lowConfidenceRejected:0,
    duplicatesRejected:0,
    recognitionStartTimeouts:0,
    speechReconnects:0,
    speechRetryDelayMs:0,
    speechConnectionState:'idle',
    recognizerReleaseWaits:0,
    recognizerReleaseTimeouts:0,
    echoCancellationMode:'pending',
    echoCancellationFallbacks:0,
    systemFallbacks:0,
    loaded:true,
    directOwner:true,
    singleChatApi:true,
    sharedConversationController:false,
    webAudioBarge:false,
    speechRecognitionBarge:true,
    startCalls:0,
    starts:0,
    results:0,
    finals:0,
    errors:0,
    ends:0,
    submits:0,
    apiTurns:0,
    apiSuccess:0,
    apiErrors:0,
    speechStarts:0,
    speechEnds:0,
    interruptions:0,
    stopControls:0,
    bargeStartCalls:0,
    bargeStarts:0,
    bargeResults:0,
    bargeErrors:0,
    bargeSubmits:0,
    bargeCandidates:0,
    bargeFastCuts:0,
    bargeCaptureTimeouts:0,
    echoRejects:0,
    bargeEchoRejects:0,
    postSpeechEchoRejects:0,
    echoCommandOverrides:0,
    premiumUnlockRequests:0,
    lastError:'',
    lastTranscript:'',
    lastBargeTranscript:'',
    lastConversationId
  };

  function log(type,detail={}){
    const item={at:new Date().toISOString(),type:String(type),detail};
    events.push(item);
    if(events.length>220)events.splice(0,events.length-220);
    try{window.dispatchEvent(new CustomEvent('stonefellow:chat-voice',{detail:{build:BUILD,...item}}));}catch(error){}
    renderDebug();
  }

  function requestPremiumUnlock(reason='gesture'){
    if(typeof premium?.unlock!=='function')return Promise.resolve(false);
    proof.premiumUnlockRequests+=1;
    log('PREMIUM_UNLOCK_REQUEST',{reason,count:proof.premiumUnlockRequests,userActivation:!!navigator.userActivation?.isActive});
    try{
      return Promise.resolve(premium.unlock()).then(unlocked=>{
        log(unlocked?'PREMIUM_UNLOCKED':'PREMIUM_UNLOCK_DEFERRED',{reason});
        return !!unlocked;
      }).catch(error=>{
        log('PREMIUM_UNLOCK_ERROR',{reason,message:String(error?.message||error||'Audio unlock failed')});
        return false;
      });
    }catch(error){
      log('PREMIUM_UNLOCK_ERROR',{reason,message:String(error?.message||error||'Audio unlock failed')});
      return Promise.resolve(false);
    }
  }

  function setStatus(text='',state=''){
    if(!status)return;
    status.hidden=!text;
    status.textContent=text;
    status.dataset.state=state;
  }

  function syncButton(){
    button.classList.toggle('active',voiceOn);
    button.setAttribute('aria-pressed',voiceOn?'true':'false');
    button.setAttribute('aria-label',voiceOn?'Stop voice conversation':'Start voice conversation');
  }

  function setAgentState(state,text=''){
    const visual=state||'idle';
    document.body.dataset.stonefellowAgentState=visual;
    button.dataset.agentState=visual;
    button.classList.toggle('ai-listening',visual==='listening');
    button.classList.toggle('ai-thinking',visual==='processing');
    button.classList.toggle('ai-responding',visual==='speaking');
    if(visual==='starting')setStatus(text||'Connecting microphone…','ready');
    else if(visual==='listening')setStatus(text||'Listening…','listening');
    else if(visual==='processing')setStatus(text||'Thinking…','processing');
    else if(visual==='speaking')setStatus(text||'Stonefellow is responding…','speaking');
    else if(visual==='error')setStatus(text||'Voice conversation is unavailable.','error');
    else if(voiceOn)setStatus(text||'Voice conversation on','ready');
    else setStatus('','');
  }

  function writeMode(){
    try{localStorage.setItem(MODE_KEY,voiceOn?'1':'0');}catch(error){}
    syncButton();
    try{window.dispatchEvent(new CustomEvent('stonefellow:voice-mode',{detail:{userId,enabled:voiceOn,source:'agent-chat'}}));}catch(error){}
  }

  async function setAgentVoiceMaster(enabled){
    const endpoint=String(identityCfg.chatSettingsEndpoint||'').trim();
    if(!endpoint){agentVoiceMaster=Boolean(enabled);return agentVoiceMaster;}
    try{
      const response=await nativeFetch(endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'save_agent_voice',csrf_token:String(cfg.csrf||''),agent_voice_enabled:Boolean(enabled)})});
      const data=await response.json().catch(()=>null);
      if(!response.ok||!data?.ok)throw new Error(data?.error||'Agent Voice could not be updated.');
      agentVoiceMaster=data.chat?.agent_voice_enabled!==false;
      window.dispatchEvent(new CustomEvent('stonefellow:agent-voice',{detail:{enabled:agentVoiceMaster,source:'agent-chat'}}));
      return agentVoiceMaster;
    }catch(error){
      proof.lastError=String(error?.message||error||'Agent Voice could not be updated.');
      setAgentState('error',proof.lastError);
      return false;
    }
  }

  async function ensureAgentVoiceMaster(){
    if(agentVoiceMaster)return true;
    return await setAgentVoiceMaster(true);
  }

  const ChatRuntime=window.STONEFELLOW_CHAT_CONTINUITY_V87||window.STONEFELLOW_CHAT_CONTINUITY;
  function activeConversationId(){
    const runtime=ChatRuntime;
    if(typeof runtime?.conversationId==='function')return Math.max(0,Number(runtime.conversationId()||0));
    const active=document.querySelector('.chat-history-item.active[data-conversation-id]');
    return Math.max(0,Number(active?.dataset.conversationId||lastConversationId||cfg.initialConversationId||0));
  }

  function syncConversation(id){
    const next=Math.max(0,Number(id||0));
    if(next<1)return;
    lastConversationId=next;
    proof.lastConversationId=next;
    AgentContext?.setConversationId?.(next);
  }

  function writeComposer(text){
    input.value=String(text||'');
    input.dispatchEvent(new Event('input',{bubbles:true}));
  }

  function currentInterimComposer(){
    return interimComposer&&interimComposer.text===input.value?interimComposer:null;
  }

  function previewComposer(recognizer,text){
    const current=currentInterimComposer();
    const draft=current?.recognizer===recognizer?current.draft:input.value;
    interimComposer={recognizer,text,draft};
    writeComposer(text);
  }

  function clearInterimComposer(recognizer){
    if(interimComposer?.recognizer!==recognizer)return;
    const current=currentInterimComposer();
    interimComposer=null;
    if(current)writeComposer(current.draft);
  }

  function updateComposer(text){
    interimComposer=null;
    writeComposer(text);
  }

  input.addEventListener('input',event=>{
    if(event.isTrusted)interimComposer=null;
    if(!voiceOn||processing||speaking||voiceSubmitPending||bargeCapturing)return;
    if(!event.isTrusted){
      // In-app draft controls may clear the composer without a real speech
      // result. Don't leave that draft as the prefix of the next voice turn.
      if(!turnEndTimer&&!input.value.trim())resetPendingFinal();
      return;
    }
    resetPendingFinal();pendingFinalTranscript=input.value.trim();
  });

  function clearRestart(){if(restartTimer)clearTimeout(restartTimer);restartTimer=0;}
  function clearRestoreWait(){if(recognitionRestoreTimer)clearTimeout(recognitionRestoreTimer);recognitionRestoreTimer=0;}
  function clearStartWatchdog(){if(recognitionStartTimer)clearTimeout(recognitionStartTimer);recognitionStartTimer=0;}
  function clearTurnEndTimer(){if(turnEndTimer)clearTimeout(turnEndTimer);turnEndTimer=0;}
  function resetPendingFinal(){clearTurnEndTimer();pendingFinalTranscript='';}
  function clearBargeStart(){clearTimeout(bargeStartTimer);bargeStartTimer=0;}
  function clearBargeRestart(){if(bargeRestartTimer)clearTimeout(bargeRestartTimer);bargeRestartTimer=0;}
  function clearBargeCaptureTimer(){if(bargeCaptureTimer)clearTimeout(bargeCaptureTimer);bargeCaptureTimer=0;}
  function clearBargeArmTimer(){if(bargeArmTimer)clearTimeout(bargeArmTimer);bargeArmTimer=0;}
  function clearBargeCandidate(){bargeCandidateText='';bargeCandidateNormalized='';bargeCandidateHits=0;bargeCandidateAt=0;}

  function recordBargeCandidate(text){
    const heard=String(text||'').trim();
    const normalized=normalizeSpeechText(heard);
    const now=Date.now();
    const related=bargeCandidateNormalized&&now-bargeCandidateAt<1200&&(normalized.startsWith(bargeCandidateNormalized)||bargeCandidateNormalized.startsWith(normalized));
    if(related)bargeCandidateHits+=1;else bargeCandidateHits=1;
    bargeCandidateText=heard;bargeCandidateNormalized=normalized;bargeCandidateAt=now;proof.bargeCandidates+=1;return bargeCandidateHits;
  }

  function scheduleBargeCaptureFinish(){
    clearBargeCaptureTimer();if(!bargeCapturing)return;
    bargeCaptureTimer=setTimeout(()=>{if(!bargeCapturing)return;proof.bargeCaptureTimeouts+=1;log('BARGE_CAPTURE_TIMEOUT',{text:bargeLastText,count:proof.bargeCaptureTimeouts});finishBargeCapture(bargeLastText,'silence-timeout');},1400);
  }

  function scheduleListening(delay=180,reason='resume'){
    if(responseWindowClosing||proactiveTurn?.captureExpired)return;
    clearRestart();
    if(!voiceOn||speaking||processing||textBusy||voiceSubmitPending||bargeCapturing||suspendedResponseCapture&&!voiceFocused())return;
    voiceBinding=null;
    if(bargeRecognition||bargeRestartTimer||bargeArmPending){
      bargeArmPending=false;clearBargeArmTimer();stopBarge('resume-listening');
    }
    delay=Math.max(Number(delay)||0,speechRetryAt-Date.now());
    if(speechRetryAt>Date.now()){
      if(speechRetryQuiet)setAgentState('starting','Resuming listening…');
      else setAgentState('reconnecting',`${speechOffline?'Browser appears offline.':'Browser speech disconnected.'} Retrying in ${Math.ceil(delay/1000)} seconds…`);
    }
    else if(!recognitionListening&&!recognitionStarting)setAgentState('starting',reason==='conversation-restore'?'Restoring your conversation before listening…':pendingFinalTranscript?`Continuing · ${pendingFinalTranscript}`:'Connecting microphone…');
    restartTimer=setTimeout(()=>{restartTimer=0;startListening(reason);},Math.max(0,Number(delay)||0));
  }

  function stopRecognition(reason='pause',abort=false){
    clearRestart();clearStartWatchdog();clearRestoreWait();recognitionStopReason=reason;const current=recognition;if(!current)return;
    clearInterimComposer(current);
    // A pending monitor acquisition has no native session to abort. Fence its launch.
    if(!activeRecognizers.has(current)){recognition=null;recognitionStarting=false;recognitionListening=false;return;}
    awaitNativeEnd(current);try{abort?current.abort():current.stop();}catch(error){}
  }

  function normalizeSpeechText(value){return String(value||'').normalize('NFC').toLowerCase().replace(/[^\p{L}\p{M}\p{N}\s']/gu,' ').replace(/\s+/g,' ').trim();}
  function speechTokens(value){return normalizeSpeechText(value).split(' ').filter(Boolean);}
  function normalizeTranscriptText(value){return String(value||'').normalize('NFC').toLowerCase().replace(/[^\p{L}\p{M}\p{N}'-]+/gu,' ').replace(/\s+/g,' ').trim();}
  function transcriptWords(value){return normalizeTranscriptText(value).split(/\s+/).filter(Boolean);}

  function confidenceFor(result){
    const value=Number(result?.[0]?.confidence);
    return Number.isFinite(value)&&value>0&&value<=1?value:0;
  }
  function noteTranscript(final,confidence){
    heard(final?'speech.final':'speech.interim',confidence>0?{confidence}:{});
  }
  function rejectTranscript(reason,barge=false,final=true){
    markVoice(heardTrace,barge?'barge.rejected':'speech.rejected',{reason});
    if(final&&!pendingFinalTranscript)heardTrace=undefined;
  }
  function acceptTranscript(text,confidence){
    const clean=String(text||'').trim();if(!clean)return {ok:false,reason:'empty'};
    const words=transcriptWords(clean);if(!words.length)return {ok:false,reason:'empty'};
    if(confidence<=0)return {ok:true,reason:'unreported'};
    const threshold=words.length<=1?.58:.34;
    if(words.length===1&&(SHORT_COMMANDS.has(words[0])
      ||proactiveTurn?.phase==='listening'&&SHORT_PROACTIVE_ANSWERS.has(words[0])))return {ok:confidence>=.28,reason:'short-command'};
    return {ok:confidence>=threshold,reason:confidence>=threshold?'confidence':'low-confidence'};
  }
  function containsTokenSequence(haystack,needle){if(!needle.length||needle.length>haystack.length)return false;outer:for(let i=0;i<=haystack.length-needle.length;i+=1){for(let j=0;j<needle.length;j+=1){if(haystack[i+j]!==needle[j])continue outer;}return true;}return false;}

  function isLikelyStonefellowEcho(value,reference=currentSpokenText,{allowSingle=true}={}){
    const heard=speechTokens(value);const spoken=speechTokens(reference);if(!heard.length||!spoken.length)return false;
    if(heard.length>=2&&containsTokenSequence(spoken,heard))return true;
    const significant=heard.filter(word=>word.length>2);const spokenSignificant=spoken.filter(word=>word.length>2);
    if(!significant.length||!spokenSignificant.length)return false;const spokenSet=new Set(spokenSignificant);
    if(allowSingle&&significant.length===1&&spokenSet.has(significant[0]))return true;if(significant.length<2)return false;
    const overlap=significant.filter(word=>spokenSet.has(word)).length/significant.length;if(significant.length===2&&overlap===1)return true;if(overlap>=0.78)return true;
    let ordered=0;let cursor=0;for(const word of significant){const index=spokenSignificant.indexOf(word,cursor);if(index<0)continue;ordered+=1;cursor=index+1;}
    return significant.length>=4&&overlap>=0.55&&(ordered/significant.length)>=0.7;
  }

  function isPostSpeechEcho(value){if(!lastSpokenText||!lastSpeechEndedAt)return false;const age=Date.now()-lastSpeechEndedAt;if(age<0||age>POST_SPEECH_ECHO_MS)return false;return isLikelyStonefellowEcho(value,lastSpokenText,{allowSingle:false});}
  function isImmediateBargeCommand(value){const heard=normalizeSpeechText(value);return /^(?:stop|wait|pause|cancel|hold on|hang on|one second|just a second)\b/.test(heard)||/^(?:that(?:'s|s| s) not me|that is not me|you have the wrong person)[.!]?$/.test(heard);}
  function tabSetupCommandTarget(transcript){
    const command=transcript.replace(/[.!]+$/u,'').trim();
    const match=/^(?:please\s+)?load\s+(?:(?:the|my)\s+)?(?:tab\s+setup|agent\s+eyes\s+(?:tab\s+)?setup)\s+(.+)$/iu.exec(command);
    if(!match||command.endsWith('?'))return null;
    const target=match[1].trim();
    const quoted=/^(?:"([^"]+)"|“([^”]+)”)$/u.exec(target);
    if(quoted)return (quoted[1]??quoted[2]).trim()||null;
    if(/^["“]/u.test(target))return null;
    const numeric=target.replace(/^(?:number\s+|#\s*)/iu,'').toLowerCase();
    if(/^\d+$/u.test(numeric))return Number(numeric);
    const spokenNumber=TAB_SETUP_NUMBERS.indexOf(numeric);
    return spokenNumber<0?target:spokenNumber;
  }
  function reportTabSetupCommand(transcript,{ok,message}){
    if(input.value.trim()===transcript)updateComposer('');
    if(responseWindowOwned)finishResponseWindow();
    else if(voiceOn)scheduleListening(750,'tab-setup-command');
    setStatus(message,ok?'ready':'error');
    window.VP3AgentOrb?.bubble?.(message);
  }
  function applyTabSetupCommand(transcript,target){
    let result={ok:false,message:'Saved tab setups are unavailable in this view.'};
    try{result=window.VP3AgentScreenShare?.loadSetupCommand?.(target)||result;}
    catch(error){result={ok:false,message:'The saved tab setup could not be loaded.'};}
    reportTabSetupCommand(transcript,result);
    log('TAB_SETUP_COMMAND',{ok:result.ok===true});
  }
  function isStopListeningControl(value){const heard=normalizeSpeechText(value);if(/\b(?:don't|do not|never)\s+(?:stop|pause|disable|turn off)\b|\b(?:how|why|if|say|explain|phrase|command)\b/.test(heard))return false;return /\b(?:stop|pause|disable|turn off)\s+(?:the\s+)?(?:listening|microphone|mic|voice conversation)(?:\s+(?:now|please))?$/.test(heard);}
  function isStopControl(value){const heard=normalizeSpeechText(value);return isStopListeningControl(heard)||/^(?:stop|stop now|please stop|cancel|cancel that|pause|pause now|never mind|nevermind|that(?:'s| is) enough)$/.test(heard)||/\b(?:okay|ok|please|you can)\s+stop(?:\s+now)?$/.test(heard);}
  function isLowValueTranscript(value){
    const heard=normalizeSpeechText(value);if(!heard)return true;
    if(/^(?:(?:ok(?:ay)?|um+|uh+|hmm+|yeah|yep|mhm|right|alright)\s*)+$/.test(heard))return true;
    return /^(?:(?:ok(?:ay)?|um+|uh+|yeah|yep|hmm+)\s+)*(?:this is|this is going|it is|it is going|it's|it's going)$/.test(heard);
  }

  function hasRecentNearFieldSpeech(windowMs=NEAR_FIELD_WINDOW_MS){
    if(!proof.micMonitorReady)return true;
    return performance.now()-lastNearFieldAt<=Math.max(200,Number(windowMs)||NEAR_FIELD_WINDOW_MS);
  }

  function microphoneContext(){
    const live=window.STONEFELLOW_CHAT_CONTINUITY_V87||window.STONEFELLOW_CHAT_CONTINUITY,current=window.STONEFELLOW_CHAT;
    if(document.hidden||!document.hasFocus()||!current||Number(current.userId)!==userId
      ||Number(current.agentId||0)!==microphonePageAgent||live?.isReady?.()!==true||live?.isRestoring?.()!==false)return null;
    const conversation=Number(live.conversationId?.()),agent=Number(live.agentId?.());
    if(!Number.isSafeInteger(userId)||userId<1||!Number.isSafeInteger(conversation)||conversation<1
      ||!Number.isSafeInteger(agent)||agent<0||agent!==microphonePageAgent)return null;
    return {owner_user_id:userId,agent_id:agent,conversation_id:conversation};
  }

  function clearMicrophoneActivity(){
    const context=microphoneBinding;microphoneBinding=null;microphoneQuietSince=0;microphoneLastEmit=0;microphoneLastActivity='';microphoneWindowStarted=0;
    if(context)window.dispatchEvent(new CustomEvent('vp3:microphone-activity',{detail:{active:false,context_allowed:false,activity:'uncertain',quiet_duration_ms:0,observed_window_ms:0,observed_at:new Date().toISOString(),sequence:++microphoneSequence,capture_generation:micGeneration,context}}));
  }

  function observeMicrophoneActivity(rms,threshold,quiet){
    const context=microphoneContext(),track=inputTrack;
    if(!voiceOn||responseWindowOwned||!track||track.readyState!=='live'||track.muted||track.enabled===false||!context||!microphoneCaptureBinding){clearMicrophoneActivity();return;}
    if(JSON.stringify(microphoneCaptureBinding)!==JSON.stringify(context)){
      // A capture started for one conversation cannot silently migrate to another.
      clearMicrophoneActivity();disableVoice({persist:false});return;
    }
    microphoneBinding=context;
    const now=performance.now();if(!microphoneWindowStarted)microphoneWindowStarted=now;
    // Energy is deliberately not speech or a classified sound. Agent playback
    // and enrollment make this evidence uncertain, never an owner-intent signal.
    const uncertain=speaking||externalSpeechEpoch>0||enrollmentPcmOnly||window.VP3VoiceGuard?.enrolling?.()===true||!Number.isFinite(rms);
    const activity=uncertain?'uncertain':rms>=threshold?'energy':quiet?'quiet':'uncertain';
    window.VP3AgentEyes?.presentation?.mic(context,now,activity!=='quiet',micGeneration);
    if(activity==='quiet'){if(!microphoneQuietSince)microphoneQuietSince=now;}else microphoneQuietSince=0;
    if(activity===microphoneLastActivity&&now-microphoneLastEmit<5000)return;
    if(now-microphoneLastEmit<500&&microphoneLastActivity)return;
    window.dispatchEvent(new CustomEvent('vp3:microphone-activity',{detail:{active:true,context_allowed:true,activity,quiet_duration_ms:activity==='quiet'?Math.min(300000,Math.max(0,Math.round(now-microphoneQuietSince))):0,observed_window_ms:Math.min(30000,Math.max(0,Math.round(now-microphoneWindowStarted))),observed_at:new Date().toISOString(),sequence:++microphoneSequence,capture_generation:micGeneration,context}}));
    microphoneLastEmit=now;microphoneLastActivity=activity;
  }

  // Voice profiles can finish loading after the live microphone starts.
  // Reuse its track and audio context. These events never open a microphone.
  let speakerFilterRevision=0;
  function syncVoiceGuard(event){
    speakerFilterRevision++;
    if(event.detail?.enabled===false||!voiceOn||!inputStream||!inputContext||inputTrack?.readyState!=='live')return;
    window.VP3VoiceGuard?.attach?.(inputStream,inputContext);
  }
  window.addEventListener('vp3:voice-guard-ready',syncVoiceGuard);
  window.addEventListener('vp3:voice-filter-change',syncVoiceGuard);

  function startInputMonitor(stream){
    if(inputMonitorFrame||!stream||typeof (window.AudioContext||window.webkitAudioContext)!=='function')return;
    try{
      microphoneCaptureBinding=microphoneContext();
      const Context=window.AudioContext||window.webkitAudioContext;
      inputContext=new Context();
      window.VP3VoiceGuard?.attach?.(stream,inputContext);
      const source=inputContext.createMediaStreamSource(stream);
      inputAnalyser=inputContext.createAnalyser();
      inputAnalyser.fftSize=512;inputAnalyser.smoothingTimeConstant=.18;source.connect(inputAnalyser);
      const samples=new Float32Array(inputAnalyser.fftSize);proof.micMonitorReady=true;
      const tick=()=>{
        if(!inputAnalyser||!inputStream){inputMonitorFrame=0;return;}
        inputAnalyser.getFloatTimeDomainData(samples);let sum=0;
        for(const sample of samples)sum+=sample*sample;
        const rms=Math.sqrt(sum/Math.max(1,samples.length));
        lastInputLevel=rms;
        const quiet=rms<inputNoiseFloor*1.8;
        if(quiet)inputNoiseFloor=(inputNoiseFloor*.94)+(Math.max(.004,rms)*.06);
        const threshold=Math.max(.018,inputNoiseFloor*2.65+.004);
        if(rms>=threshold){lastNearFieldAt=performance.now();proof.nearFieldSignals+=1;}
        // A soft voice can remain below the absolute threshold. Require a
        // sustained rise over the room noise and a native speech onset.
        if(bargeListening&&rms<threshold&&rms>=Math.max(.012,inputNoiseFloor*2.8)){
          if(++quietFrames>=6)lastQuietAt=performance.now();
        }else quietFrames=0;
        observeMicrophoneActivity(rms,threshold,quiet);
        if(!inputAnalyser||!inputStream){inputMonitorFrame=0;return;}
        inputMonitorFrame=requestAnimationFrame(tick);
      };
      inputMonitorFrame=requestAnimationFrame(tick);
      log('MIC_MONITOR_READY',{noiseFloor:inputNoiseFloor});
    }catch(error){proof.micMonitorReady=false;micIssue('monitor-failed');log('MIC_MONITOR_ERROR',{message:String(error?.message||error||'')});}
  }

  function releaseProcessedMic(reason='release',{keepVoiceEvidence=false}={}){
    clearMicrophoneActivity();
    microphoneCaptureBinding=null;
    if(!keepVoiceEvidence)window.VP3VoiceGuard?.detach?.();
    micGeneration+=1;
    const stream=inputStream;inputStream=null;inputTrack=null;inputTrackMode='default';proof.processedMicReady=false;proof.micMonitorReady=false;lastNearFieldAt=0;lastQuietAt=0;quietFrames=0;
    if(inputMonitorFrame)cancelAnimationFrame(inputMonitorFrame);inputMonitorFrame=0;inputAnalyser=null;
    if(inputContext){try{inputContext.close();}catch(error){}}inputContext=null;
    if(stream){for(const track of stream.getTracks?.()||[]){try{track.stop();}catch(error){}}}log('MIC_TRACK_RELEASED',{reason});
  }

  async function ensureProcessedMic(){
    if(!voiceOn||!claimCapture())return null;
    if(inputTrack&&inputTrack.readyState==='live')return inputTrack;if(inputTrackPromise)return inputTrackPromise;if(!navigator.mediaDevices?.getUserMedia)return null;
    const generation=micGeneration;const ticket=captureTicket;
    const current=()=>voiceOn&&generation===micGeneration&&(!ticket||ticket.isCurrent());
    const acquisition=(async()=>{
      let stream=null;
      try{
        const supported=navigator.mediaDevices.getSupportedConstraints?.()||{};const audio={echoCancellation:'all',noiseSuppression:true,autoGainControl:true,channelCount:1};if(supported.voiceIsolation)audio.voiceIsolation=true;
        try{stream=await navigator.mediaDevices.getUserMedia({audio,video:false});proof.echoCancellationMode='all';log('MIC_ECHO_MODE',{mode:'all'});}
        catch(error){if(!current())return null;const name=String(error?.name||'');const compatibleFallback=name==='TypeError'||name==='OverconstrainedError'||name==='NotSupportedError';if(!compatibleFallback)throw error;audio.echoCancellation=true;proof.echoCancellationFallbacks+=1;proof.echoCancellationMode='default';log('MIC_ECHO_MODE_FALLBACK',{from:'all',to:'default',name,count:proof.echoCancellationFallbacks});stream=await navigator.mediaDevices.getUserMedia({audio,video:false});}
        if(!current()){for(const track of stream.getTracks?.()||[])track.stop();return null;}
        if(ticket&&!ticket.ownStream(stream))return null;
        const track=stream.getAudioTracks?.()[0]||null;if(!track||track.readyState!=='live')throw new Error('Processed microphone track is not live.');
        try{track.contentHint='speech-recognition';}catch(error){try{track.contentHint='speech';}catch(ignore){}}
        inputStream=stream;inputTrack=track;inputTrackMode='monitor';proof.processedMicReady=true;startInputMonitor(stream);log('MIC_TRACK_READY',{label:String(track.label||''),settings:track.getSettings?.()||{},constraints:track.getConstraints?.()||{}});
        track.addEventListener?.('mute',()=>{if(inputTrack===track)clearMicrophoneActivity();});
        track.addEventListener?.('ended',()=>{if(inputTrack!==track)return;micIssue('input-ended');disableVoice({persist:false});proof.lastError='The microphone input ended. Select the microphone to reconnect.';setAgentState('error',proof.lastError);log('MIC_INPUT_ENDED',{});},{once:true});return track;
      }catch(error){for(const track of stream?.getTracks?.()||[]){try{track.stop();}catch(ignore){}}if(!current())return null;proof.micErrors+=1;micIssue(error?.name==='NotAllowedError'?'not-allowed':'audio-capture');proof.processedMicReady=false;inputTrackMode='default';log('MIC_TRACK_ERROR',{message:String(error?.message||error||'Microphone processing failed'),count:proof.micErrors});return null;}
    })();inputTrackPromise=acquisition;acquisition.finally(()=>{if(inputTrackPromise===acquisition)inputTrackPromise=null;});return acquisition;
  }

  function afterPendingMic(current,purpose,launch){
    // First native startup is immediate. Only an already-running monitor request
    // must settle before a later native handoff can touch the device again.
    const pending=inputTrackPromise;if(!pending)return launch();
    const generation=micGeneration;
    const owns=()=>voiceOn&&!responseWindowClosing&&generation===micGeneration&&(purpose==='barge'?bargeRecognition===current&&canListenForBarge():recognition===current&&!processing&&!speaking);
    const timeout=setTimeout(()=>{if(!owns())return;disableVoice({persist:false});proof.lastError='The microphone monitor did not finish connecting. Close any microphone permission prompt, then select the microphone to retry.';setAgentState('error',proof.lastError);log('MIC_MONITOR_WAIT_TIMEOUT',{purpose});},10000);
    if(purpose==='barge')bargeStartTimer=timeout;else recognitionStartTimer=timeout;
    void pending.then(()=>{if(!owns())return;if(purpose==='barge')clearBargeStart();else clearStartWatchdog();launch();});return true;
  }

  function startRecognizer(current,purpose='listen'){
    activeRecognizers.add(current);try{current.start();}catch(error){activeRecognizers.delete(current);throw error;}proof.defaultMicStarts+=1;inputTrackMode=inputTrack?.readyState==='live'?'monitor':'default';log('SR_DEFAULT_MIC_START',{purpose,count:proof.defaultMicStarts,processedMonitor:proof.micMonitorReady});return true;
  }

  function queueFinalTranscript(text){
    const part=String(text||'').trim();if(!part)return;
    if(pendingFinalTranscript)proof.pauseExtensions+=1;
    pendingFinalTranscript=[pendingFinalTranscript,part].filter(Boolean).join(' ').replace(/\s+/g,' ').trim();
    proof.lastTranscript=pendingFinalTranscript;updateComposer(pendingFinalTranscript);setAgentState('listening',`Listening · ${pendingFinalTranscript}`);
    clearTurnEndTimer();
    turnEndTimer=setTimeout(commitPendingFinal,TURN_END_PAUSE_MS);
  }

  async function commitPendingFinal(){
    clearTurnEndTimer();
    const proactive=proactiveTurn?.phase==='listening'?proactiveTurn:null;
    if(proactive)proactive.finalPending=true;
    try{
      if(!voiceOn||responseWindowClosing||processing||speaking||textBusy||voiceSubmitPending||bargeCapturing||!pendingFinalTranscript)return;
      const transcript=pendingFinalTranscript;pendingFinalTranscript='';
      stopRecognition('submit',true);
      log('TURN_END_COMMIT',{pauseMs:TURN_END_PAUSE_MS,text:transcript});
      await submitVoiceTranscript(transcript);
    }finally{
      if(proactive){
        proactive.finalPending=false;
        if(proactiveTurn===proactive&&proactive.captureExpired&&!responseWindowClosing)finishResponseWindow('reply_timeout');
      }
    }
  }

  function resetSpeechRecovery(){speechRetryAt=0;speechRetryQuiet=false;proof.speechRetryDelayMs=0;proof.speechConnectionState='idle';}
  function deferSpeechReconnect(attempt,reason){
    // An aborted native session is not evidence of a network outage. Preserve
    // the current monitor through brief restarts instead of reopening capture.
    speechRetryQuiet=!speechOffline&&attempt<=2&&(reason==='browser-interruption'||reason==='barge:aborted');
    const delay=speechOffline?SPEECH_RETRY_MAX_MS:Math.min(SPEECH_RETRY_MAX_MS,350*2**Math.min(7,Math.max(0,attempt-1)));
    speechRetryAt=Date.now()+delay;proof.speechReconnects+=1;proof.speechRetryDelayMs=delay;proof.speechConnectionState=speechOffline?'offline':speechRetryQuiet?'restarting':'reconnecting';
    if(!speechRetryQuiet)releaseProcessedMic('speech-reconnect');
    log('SR_RECONNECT_WAIT',{reason,attempt,delayMs:delay,offline:speechOffline,quiet:speechRetryQuiet});return delay;
  }
  function stopForMicrophoneError(kind,persist){
    const automatic=greetingResponseWindow;
    const policy=document.permissionsPolicy||document.featurePolicy;
    const blocked=policy?.allowsFeature?.('microphone')===false;
    let reason='microphone_start_failed';
    if(window.isSecureContext===false)reason='microphone_insecure_page';
    else if(blocked)reason='microphone_page_policy';
    else if(kind==='service-not-allowed')reason='speech_service_refused';
    else if(kind==='audio-capture')reason='microphone_input_unavailable';
    const messages={
      microphone_insecure_page:'Open Agent Chat over HTTPS to use Listen.',
      microphone_page_policy:'This page blocks microphone access. Open Agent Chat directly to use Listen.',
      speech_service_refused:'The browser refused the speech recognition service.',
      microphone_input_unavailable:'No usable microphone input is available.',
      microphone_start_failed:'The browser could not start speech recognition.',
      microphone_permission_denied:'Microphone permission is denied for this site.',
      microphone_allowed:'Microphone permission is granted. The browser could not start speech recognition.'
    };
    disableVoice({persist,replyFailure:reason});
    const attempt=micGeneration;
    const show=code=>{
      setAgentState('error',messages[code]+(automatic?' Select Listen to retry.':''));
      window.VP3VoiceDiagnostics?.record?.('microphone','failed',code);
    };
    show(reason);
    if(reason==='microphone_start_failed')navigator.permissions?.query?.({name:'microphone'}).then(result=>{
      if(attempt!==micGeneration||voiceOn||button.dataset.agentState!=='error')return;
      if(result.state==='denied')show('microphone_permission_denied');
      if(result.state==='granted')show('microphone_allowed');
    }).catch(()=>{});
  }
  function recoverRecognition(message,reason){
    if(greetingResponseWindow&&!responseWindowUntil){
      disableVoice({persist:false,replyFailure:reason==='error:network'?'speech_service_unavailable':'microphone_start_failed'});
      setAgentState('error','Select Listen to start the voice conversation.');
      return;
    }
    const now=Date.now();const transient=reason==='browser-interruption'||reason==='error:network';
    if(!transient&&now-lastRecognitionFailureAt>30000)recognitionFailures=0;
    lastRecognitionFailureAt=now;recognitionFailures+=1;proof.lastError=message;
    log('SR_RECOVERY',{reason,attempt:recognitionFailures});
    if(transient){const delay=deferSpeechReconnect(recognitionFailures,reason);if(speechRetryQuiet)proof.lastError='';scheduleListening(delay,reason);return;}
    if(recognitionFailures>=3){disableVoice({persist:false,replyFailure:'speech_service_unavailable'});setAgentState('error',message+' Select the microphone to retry.');return;}
    scheduleListening(Math.min(4000,350*2**(recognitionFailures-1)),reason);
  }

  function createRecognition(){
    const current=new SpeechRecognitionCtor();const deliveredFinals=new Set();let startedAt=0;current.continuous=true;current.interimResults=true;current.lang=document.documentElement.lang||'en-US';
    current.onstart=()=>{
      if(recognition!==current)return;
      clearStartWatchdog();recognitionStarting=false;recognitionListening=true;proof.starts+=1;startedAt=Date.now();
      resetSpeechRecovery();proof.speechConnectionState='connected';proof.lastError='';
      if(responseWindowOwned){
        if(!responseWindowUntil)responseWindowUntil=Date.now()+RESPONSE_WINDOW_MS;
        clearTimeout(responseWindowTimer);responseWindowTimer=setTimeout(expireResponseWindow,Math.max(0,responseWindowUntil-Date.now()));
        if(greetingResponseWindow)traceReply('listening','reply_listening');
        window.dispatchEvent(new CustomEvent('vp3:reply-window',{detail:{active:true,durationMs:RESPONSE_WINDOW_MS}}));
      }
      setAgentState('listening',pendingFinalTranscript?`Listening · ${pendingFinalTranscript}`:greetingResponseWindow?`Listening for your reply · up to ${Math.ceil(RESPONSE_WINDOW_MS/1000)} seconds`:'Listening…');
      log('SR_STARTED',{starts:proof.starts});void ensureProcessedMic();
    };
    current.onspeechstart=()=>{
      if(recognition===current&&!speaking&&!processing&&!responseWindowClosing)speechOnset();
    };
    current.onspeechend=()=>{
      if(recognition===current)markVoice(heardTrace,'mic.end');
    };
    current.onresult=event=>{
      if(recognition!==current||responseWindowClosing||proactiveTurn?.captureExpired)return;
      if(speaking||processing){log('SR_RESULT_IGNORED_BUSY',{speaking,processing});return;}
      recognitionFailures=0;proof.results+=1;let interim='';let finalText='';let finalConfidence=0;const start=Math.max(0,Number(event.resultIndex||0));
      for(let i=start;i<event.results.length;i+=1){const result=event.results[i];const text=String(result?.[0]?.transcript||'');if(result?.isFinal){if(deliveredFinals.has(i)){proof.duplicatesRejected+=1;continue;}deliveredFinals.add(i);finalText+=[finalText?' ':'',text].join('');finalConfidence=Math.max(finalConfidence,confidenceFor(result));}else interim+=text;}
      const heard=String(finalText||interim||'').trim();if(!heard){clearInterimComposer(current);return;}const commandOverride=isStopControl(heard)||isImmediateBargeCommand(heard);
      noteTranscript(finalText,finalConfidence);
      if(isPostSpeechEcho(heard)&&!commandOverride){proof.echoRejects+=1;proof.postSpeechEchoRejects+=1;rejectTranscript('echo',false,!!finalText);log('SR_ECHO_REJECTED',{phase:'post-speech',final:!!finalText,text:heard,ageMs:Date.now()-lastSpeechEndedAt,count:proof.postSpeechEchoRejects});if(finalText.trim()){recognitionStopReason='echo-tail';try{current.stop();}catch(error){}}return;}
      if(commandOverride&&isPostSpeechEcho(heard)){proof.echoCommandOverrides+=1;log('SR_ECHO_COMMAND_OVERRIDE',{text:heard,count:proof.echoCommandOverrides});}
      const preview=[pendingFinalTranscript,heard].filter(Boolean).join(' ').replace(/\s+/g,' ').trim();proof.lastTranscript=preview;
      setAgentState('listening',`Listening · ${preview}`);log('SR_RESULT',{final:!!finalText,text:preview});
      if(!finalText.trim()){previewComposer(current,preview);return;}
      const finalTranscript=finalText.trim();const acceptance=acceptTranscript(finalTranscript,finalConfidence);
      if(!acceptance.ok){proof.lowConfidenceRejected+=1;rejectTranscript(acceptance.reason);clearInterimComposer(current);log('TRANSCRIPT_LOW_CONFIDENCE_REJECTED',{text:finalTranscript,confidence:finalConfidence,reason:acceptance.reason,count:proof.lowConfidenceRejected});recognitionStopReason='rejected';try{current.stop();}catch(error){}return;}proof.finals+=1;if(applyStopControl(finalTranscript,'recognition'))return;queueFinalTranscript(finalTranscript);
    };
    current.onerror=event=>{
      if(recognition!==current)return;clearInterimComposer(current);const kind=String(event?.error||'unknown');
      if(startedAt&&Date.now()-startedAt>10000)recognitionFailures=0;
      if(kind==='aborted'){
        clearStartWatchdog();awaitNativeEnd(current);log('SR_ABORTED',{reason:recognitionStopReason||'browser-interruption'});
        if(recognitionStopReason)return;
        recognition=null;recognitionStarting=false;recognitionListening=false;
        if(voiceOn&&!processing&&!speaking)recoverRecognition('The browser speech connection was interrupted.','browser-interruption');return;
      }
      clearStartWatchdog();awaitNativeEnd(current);recognitionStarting=false;recognitionListening=false;proof.errors+=1;proof.lastError=kind;if(kind!=='no-speech'||heardTrace!=null)micIssue(kind==='no-speech'?'no-speech':micFault(kind));log('SR_ERROR',{error:kind,message:String(event?.message||'')});
      if(['not-allowed','service-not-allowed','audio-capture'].includes(kind)){
        stopForMicrophoneError(kind,!greetingResponseWindow && kind!=='audio-capture');
        return;
      }
      recognition=null;
      if(!pendingFinalTranscript)heardTrace=undefined;
      if(canListenForBarge()&&bargeArmPending){bargeArmPending=false;clearBargeArmTimer();setTimeout(()=>startBarge(),0);return;}
      if(voiceOn&&!processing&&!speaking&&!bargeCapturing){
        if(kind==='no-speech'&&(!greetingResponseWindow||responseWindowUntil))scheduleListening(100,'error:no-speech');
        else recoverRecognition(kind==='network'?'Speech recognition could not connect. Check your connection.':'Speech recognition failed ('+kind+').',`error:${kind}`);
      }
    };
    current.onend=()=>{
      nativeEnded(current);clearInterimComposer(current);if(recognition!==current){resumeAfterRelease();return;}const endedBeforeStart=recognitionStarting;clearStartWatchdog();recognitionStarting=false;recognitionListening=false;proof.ends+=1;const reason=recognitionStopReason;recognitionStopReason='';log('SR_ENDED',{reason,ends:proof.ends});
      recognition=null;
      if(!pendingFinalTranscript)heardTrace=undefined;
      if(canListenForBarge()&&bargeArmPending){bargeArmPending=false;clearBargeArmTimer();setTimeout(()=>startBarge(),0);return;}
      if(!voiceOn||processing||speaking||voiceSubmitPending||textBusy||bargeCapturing)return;if(reason==='submit'||reason==='response'||reason==='off'||reason==='pagehide')return;
      if(endedBeforeStart&&!reason){recoverRecognition('Speech recognition ended before the microphone connected. Check this site’s microphone permission.','end-before-start');return;}
      scheduleListening(reason==='pause-window'?100:reason==='echo-tail'?260:180,'onend');
    };return current;
  }

  function startListening(reason='manual'){
    clearRestart();if(draftDictation||enrollmentPcmOnly||!voiceOn||responseWindowClosing||proactiveTurn?.captureExpired||processing||speaking||textBusy||voiceSubmitPending||bargeCapturing||recognitionStarting||recognitionListening||suspendedResponseCapture&&!voiceFocused())return false;
    if(speechRetryAt>Date.now()){scheduleListening(speechRetryAt-Date.now(),'reconnect-wait');return false;}
    if(activeRecognizers.size){scheduleListening(120,'wait-native-end');return false;}
    const runtime=ChatRuntime;
    if(runtime?.isRestoring?.()){
      if(!recognitionRestoreTimer)recognitionRestoreTimer=setTimeout(()=>{
        recognitionRestoreTimer=0;
        if(!voiceOn||!runtime.isRestoring())return;
        waitingForChat=true;disableVoice({persist:false});setAgentState('error','Your conversation could not finish loading. Check the connection message below, then select the microphone to retry.');
      },RESTORE_WAIT_MS);
      scheduleListening(120,'conversation-restore');return false;
    }
    clearRestoreWait();
    if(runtime?.isReady?.()===false){waitingForChat=true;disableVoice({persist:false});setAgentState('error','Chat has not connected. Check the connection message below, then select the microphone.');return false;}
    waitingForChat=false;
    // Dictation can continue an existing draft. Selecting the microphone must
    // not submit it; only newly recognized speech starts the turn-end timer.
    if(['enable','manual','already-enabled'].includes(reason)&&input.value.trim()&&!pendingFinalTranscript)pendingFinalTranscript=input.value.trim();
    if(typeof SpeechRecognitionCtor!=='function'){disableVoice({persist:false});setAgentState('error','Browser speech recognition is unavailable.');return false;}
    if(!claimCapture()){disableVoice({persist:false});setAgentState('error','Another tab is using voice capture. Stop it there or switch capture here.');return false;}
    try{if(!recognition)recognition=createRecognition();}
    catch(error){proof.errors+=1;micIssue('recognition-unavailable');log('SR_CONSTRUCTOR_ERROR',{name:String(error?.name||'Error'),message:String(error?.message||error||'')});recognition=null;recognitionStarting=false;recoverRecognition('Speech recognition could not initialize: '+String(error?.message||error?.name||'browser error')+'.','constructor-failed');return false;}
    const current=recognition;proof.startCalls+=1;recognitionStopReason='';recognitionStarting=true;setAgentState('starting',pendingFinalTranscript?`Continuing · ${pendingFinalTranscript}`:'Connecting microphone…');log('SR_START_CALL',{reason,call:proof.startCalls,userActivation:!!navigator.userActivation?.isActive});
    // A first connection can include the browser's microphone permission prompt.
    const startTimeoutMs=proof.starts===0?10000:START_WATCHDOG_MS;
    const launch=()=>{try{
      clearStartWatchdog();recognitionStartTimer=setTimeout(()=>{
        if(recognition!==current||!recognitionStarting)return;
        proof.recognitionStartTimeouts+=1;recognitionStarting=false;recognitionListening=false;recognition=null;
        proof.lastError='Speech recognition start timed out';micIssue('start-timeout');log('SR_START_TIMEOUT',{count:proof.recognitionStartTimeouts,timeoutMs:startTimeoutMs});
        awaitNativeEnd(current);try{current.abort();}catch(error){}
        if(voiceOn&&!processing&&!speaking)recoverRecognition('Speech recognition did not start. Check this site’s microphone permission.','start-watchdog');
      },startTimeoutMs);
      startRecognizer(current,'listen');return true;
    }catch(error){clearStartWatchdog();recognitionStarting=false;proof.errors+=1;proof.lastError=String(error?.message||error||'start failed');micIssue('start-failed');log('SR_START_THROW',{name:String(error?.name||'Error'),message:proof.lastError});recognition=null;if(error?.name==='NotAllowedError')stopForMicrophoneError('not-allowed',!greetingResponseWindow);else if(voiceOn)recoverRecognition(proof.lastError,'start-throw');return false;}};
    // Native capture starts first; its onstart can prepare the optional monitor.
    return afterPendingMic(current,'listen',launch);
  }

  function stopBarge(reason='stop',abort=true){clearBargeStart();clearBargeRestart();clearBargeCaptureTimer();clearBargeCandidate();const current=bargeRecognition;bargeRecognition=null;bargeStarting=false;bargeListening=false;if(current&&abort&&activeRecognizers.has(current)){awaitNativeEnd(current);try{current.abort();}catch(error){}}log('BARGE_SR_STOP',{reason});}
  function finishBargeCapture(text,reason='final'){
    const transcript=String(text||bargeLastText||'').trim();
    clearBargeCaptureTimer();bargeCapturing=false;bargeLastText='';stopBarge(`capture-${reason}`);
    if(!transcript){if(voiceOn&&!processing&&!speaking)scheduleListening(80,'barge-empty');return;}
    if(applyStopControl(transcript,`barge-${reason}`))return;
    if(reason!=='final'&&tabSetupCommandTarget(transcript)!==null){
      reportTabSetupCommand(transcript,{ok:false,message:'Please say the complete tab setup command again.'});
      return;
    }
    proof.bargeSubmits+=1;proof.lastBargeTranscript=transcript;
    log('BARGE_SUBMIT',{text:transcript,reason,count:proof.bargeSubmits});
    submitVoiceTranscript(transcript,true);
  }
  function applyParticipantCorrection(text){if(!window.VP3ParticipantContinuity?.hear?.(text))return false;updateComposer('');queuedTranscript='';resetPendingFinal();if(voiceOn)scheduleListening(160,'participant-correction');return true;}
  function cutOffForBarge(text){
    if(bargeCapturing)return;
    const seed=String(text||'').trim();
    clearBargeCandidate();resetPendingFinal();bargeCapturing=true;bargeLastText=seed;
    proof.interruptions+=1;log('INTERRUPT',{trigger:'speech-recognition-barge',count:proof.interruptions});
    activeSpeechEpoch=++speechEpoch;
    if(currentSpokenText)lastSpokenText=currentSpokenText;
    lastSpeechEndedAt=Date.now();
    try{premium?.stop?.();}catch(error){}
    try{window.speechSynthesis?.cancel();}catch(error){}
    cancelActiveRequest('barge');speaking=false;processing=false;currentSpokenText='';
    recognition=null;recognitionStarting=false;recognitionListening=false;
    updateComposer(seed);setAgentState('listening',seed?'Listening · '+seed:'Listening…');
    scheduleBargeCaptureFinish();
  }

  function recoverBarge(kind){
    if(!canListenForBarge())return;
    if(kind==='not-allowed'||kind==='service-not-allowed'||kind==='audio-capture'){
      stopForMicrophoneError(kind,false);return;
    }
    if(kind!=='no-speech')bargeFailures++;
    if(kind==='aborted'||kind==='network'){const delay=deferSpeechReconnect(bargeFailures,`barge:${kind}`);clearBargeRestart();bargeRestartTimer=setTimeout(()=>{bargeRestartTimer=0;startBarge();},delay);return;}
    if(bargeFailures>=3){disableVoice({persist:false});setAgentState('error','The browser speech connection was interrupted repeatedly. Select the microphone to retry.');return;}
    clearBargeRestart();bargeRestartTimer=setTimeout(()=>{bargeRestartTimer=0;startBarge();},Math.min(2000,350*2**Math.max(0,bargeFailures-1)));
  }
  function createBargeRecognition(){
    const current=new SpeechRecognitionCtor();let startedAt=0;
    // Scope sound evidence to this recognizer and consume it on each final.
    // Browsers that omit speechstart/end can still deliver a delayed final.
    let evidenceSince=bargeTime()-120,onset=0,endedAt=0;
    let pendingCheck=null,nativeClosed=false;
    function discardCheck(){
      if(pendingCheck)clearTimeout(pendingCheck.timer);
      pendingCheck=null;
    }
    function resumeIfClosed(){
      if(!nativeClosed||bargeRecognition!==current)return;
      bargeRecognition=null;
      if(canListenForBarge()){
        clearBargeRestart();
        bargeRestartTimer=setTimeout(()=>{bargeRestartTimer=0;startBarge();},120);
      }
    }
    // A model result belongs only to the current utterance. A final replaces
    // any pending partial. An ended recognizer may still have one check in flight.
    function checkInterruption(text,kind=''){
      discardCheck();clearBargeCandidate();bargeLastText='';
      const trace=heardTrace,engine=voiceEngine();
      markVoice(trace,'barge.attempt',{engine,status:speaking?'speaking':'thinking'});
      if(applyStopControl(text,'barge'))return;
      const guard=window.VP3VoiceGuard;
      const revision=speakerFilterRevision,epoch=activeSpeechEpoch,dispatch=voiceDispatchGeneration;
      const conversation=activeConversationId(),agent=Number(cfg.agentId||0);
      const check=pendingCheck={timer:0},evidence={};
      const complete=(approved,fault)=>{
        if(pendingCheck!==check||bargeRecognition!==current)return;
        discardCheck();
        if(approved!==true||guard!==window.VP3VoiceGuard||revision!==speakerFilterRevision
          ||!ownsCapture()||dispatch!==voiceDispatchGeneration||epoch!==activeSpeechEpoch
          ||conversation!==activeConversationId()||agent!==Number(window.STONEFELLOW_CHAT?.agentId||0)){
          const detail=profileEvidence(evidence);
          markVoice(trace,'barge.rejected',{...detail,engine,reason:fault||detail.reason||(approved===true?'context-changed':'speaker-rejected')});
          if(kind&&heardTrace===trace)heardTrace=undefined;
          log('BARGE_SPEAKER_REJECTED',{});
          resumeIfClosed();
          return;
        }
        if(applyParticipantCorrection(text)){markVoice(trace,'barge.rejected',{reason:'participant-correction'});heardTrace=undefined;resumeIfClosed();return;}
        markVoice(trace,'barge.accepted',{engine,...profileEvidence(evidence)});
        proof.lastBargeTranscript=text;
        cutOffForBarge(text);
        if(kind||nativeClosed)finishBargeCapture(text,kind||'end');
      };
      let approval;
      try{approval=guard?.canInterrupt?guard.canInterrupt(evidence):!guard?.isKnownOnly?.();}
      catch{complete(false,'speaker-check-failed');return;}
      if(typeof approval==='boolean'){complete(approval);return;}
      check.timer=setTimeout(()=>complete(false,'timeout'),5000);
      Promise.resolve(approval).then(complete,()=>complete(false,'speaker-check-failed'));
    }
    const ownsCapture=()=>bargeRecognition===current&&voiceOn&&voiceFocused()&&(canListenForBarge()||bargeCapturing);
    current.continuous=true;current.interimResults=true;current.lang=document.documentElement.lang||'en-US';
    current.onstart=()=>{if(bargeRecognition!==current)return;clearBargeStart();startedAt=Date.now();bargeStarting=false;bargeListening=true;resetSpeechRecovery();proof.speechConnectionState='connected';proof.bargeStarts+=1;log('BARGE_SR_STARTED',{count:proof.bargeStarts});void ensureProcessedMic();};
    current.onspeechstart=()=>{
      if(!ownsCapture())return;
      discardCheck();clearBargeCandidate();
      onset=bargeTime();evidenceSince=Math.max(evidenceSince,onset-120);endedAt=0;
      speechOnset(true);
      log('BARGE_SR_SPEECHSTART',{});
    };
    current.onspeechend=()=>{if(ownsCapture()){endedAt=bargeTime();markVoice(heardTrace,'mic.end');}};
    current.onresult=event=>{
      if(!ownsCapture())return;
      bargeFailures=0;let interim='';let finalText='';const start=Math.max(0,Number(event.resultIndex||0));
      for(let i=start;i<event.results.length;i+=1){const result=event.results[i];const text=String(result?.[0]?.transcript||'');if(result?.isFinal)finalText+=text;else interim+=text;}
      const heard=String(finalText||interim||'').trim();if(!heard)return;
      discardCheck();
      noteTranscript(finalText,0);
      proof.bargeResults+=1;
      const immediate=isStopControl(heard)||isImmediateBargeCommand(heard);
      const semanticEcho=speaking?isLikelyStonefellowEcho(heard,currentSpokenText||lastSpokenText,{allowSingle:true}):isPostSpeechEcho(heard);
      const now=bargeTime();
      const inUtterance=at=>at>0&&at>=evidenceSince&&(!endedAt||at<=endedAt+120);
      const recent=!proof.micMonitorReady||(inUtterance(lastNearFieldAt)&&hasRecentNearFieldSpeech(immediate?760:NEAR_FIELD_WINDOW_MS));
      const delayed=!!finalText&&inUtterance(lastNearFieldAt)&&now-lastNearFieldAt<=BARGE_FINAL_GRACE_MS;
      const soft=!!finalText&&onset>0&&lastQuietAt>=onset&&inUtterance(lastQuietAt)&&now-lastQuietAt<=BARGE_FINAL_GRACE_MS;
      const nearField=recent||delayed||soft;
      const echo=semanticEcho&&(!immediate||!recent);
      if(finalText){evidenceSince=now;onset=0;endedAt=0;}
      log('BARGE_SR_RESULT',{final:!!finalText,echo,semanticEcho,nearField,immediate,capturing:bargeCapturing,
        evidence:!proof.micMonitorReady?'native-only':recent?'recent':delayed?'utterance':soft?'quiet-speech':'none',count:proof.bargeResults});
      if(echo){rejectTranscript('echo',true,!!finalText);proof.echoRejects+=1;proof.bargeEchoRejects+=1;log('BARGE_ECHO_REJECTED',{final:!!finalText,count:proof.bargeEchoRejects});if(!bargeCapturing)clearBargeCandidate();return;}
      if(!nearField&&!bargeCapturing){rejectTranscript('no-near-speech',true,!!finalText);proof.noiseRejects+=1;clearBargeCandidate();log('BARGE_NOISE_REJECTED',{count:proof.noiseRejects});return;}
      if(immediate&&semanticEcho&&nearField){proof.echoCommandOverrides+=1;log('BARGE_ECHO_COMMAND_OVERRIDE',{text:heard,count:proof.echoCommandOverrides});}
      if(!bargeCapturing){
        const hits=recordBargeCandidate(heard);
        const enoughSpeech=speechTokens(heard).filter(word=>word.length>1).length>=2;
        const stableInterim=!finalText.trim()&&enoughSpeech&&hits>=2;
        if(!finalText.trim()&&!immediate&&!stableInterim){
          log('BARGE_CANDIDATE',{hits,enoughSpeech,reason:'await-confirmation'});return;
        }
        if(stableInterim)proof.bargeFastCuts+=1;
        checkInterruption(heard,finalText.trim()?'final':'');
        return;
      }
      bargeLastText=heard;proof.lastBargeTranscript=heard;updateComposer(heard);
      setAgentState('listening','Listening · '+heard);scheduleBargeCaptureFinish();
      if(finalText.trim())finishBargeCapture(finalText.trim(),'final');
    };
    current.onerror=event=>{
      if(bargeRecognition!==current)return;
      discardCheck();clearBargeStart();bargeStarting=false;bargeListening=false;proof.bargeErrors+=1;awaitNativeEnd(current);
      const kind=String(event?.error||'unknown');if(startedAt&&Date.now()-startedAt>10000)bargeFailures=0;
      if(heardTrace!=null&&!bargeCapturing)rejectTranscript(micFault(kind),true);
      else if(!['no-speech','aborted'].includes(kind))micIssue(micFault(kind));
      log('BARGE_SR_ERROR',{error:kind,count:proof.bargeErrors});bargeRecognition=null;
      if(['not-allowed','service-not-allowed','audio-capture'].includes(kind)){recoverBarge(kind);return;}
      if(bargeCapturing&&bargeLastText){finishBargeCapture(bargeLastText,`error:${kind}`);return;}recoverBarge(kind);
    };
    current.onend=()=>{
      nativeEnded(current);
      if(bargeRecognition!==current){resumeAfterRelease();return;}
      nativeClosed=true;
      clearBargeStart();bargeStarting=false;bargeListening=false;
      log('BARGE_SR_ENDED',{capturing:bargeCapturing});
      if(pendingCheck)return;
      if(bargeCapturing&&bargeLastText){finishBargeCapture(bargeLastText,'end');return;}
      const candidate=bargeCandidateText;
      if(candidate&&speechTokens(candidate).filter(word=>word.length>1).length>=2){
        checkInterruption(candidate,'candidate-end');return;
      }
      if(heardTrace!=null)rejectTranscript('unconfirmed',true);
      clearBargeCandidate();bargeLastText='';resumeIfClosed();
    };
    return current;
  }

  function startBarge(){
    clearBargeRestart();if(!canListenForBarge())return false;
    if(speechRetryAt>Date.now()){bargeRestartTimer=setTimeout(()=>{bargeRestartTimer=0;startBarge();},speechRetryAt-Date.now());return false;}if(activeRecognizers.size||bargeCapturing||bargeStarting||bargeListening||recognitionStarting||recognitionListening||recognition||typeof SpeechRecognitionCtor!=='function'||!claimCapture())return false;
    let current;try{current=createBargeRecognition();}catch(error){recoverBarge('constructor');return false;}bargeRecognition=current;bargeStarting=true;
    const launch=()=>{
      proof.bargeStartCalls+=1;log('BARGE_SR_START_CALL',{call:proof.bargeStartCalls});
      try{bargeStartTimer=setTimeout(()=>{if(bargeRecognition!==current||!bargeStarting)return;stopBarge('start-timeout');recoverBarge('start-timeout');},5000);startRecognizer(current,'barge');return true;}catch(error){clearBargeStart();if(bargeRecognition===current)bargeRecognition=null;bargeStarting=false;proof.bargeErrors+=1;log('BARGE_SR_START_THROW',{name:String(error?.name||'Error'),message:String(error?.message||error||''),count:proof.bargeErrors});recoverBarge(error?.name==='NotAllowedError'?'not-allowed':'start-throw');return false;}
    };
    return afterPendingMic(current,'barge',launch);
  }

  function armBargeAfterRecognizerRelease(){
    clearBargeArmTimer();
    if(!canListenForBarge()||bargeRecognition)return;
    if(!recognition){bargeArmPending=false;startBarge();return;}
    bargeArmPending=true;proof.recognizerReleaseWaits+=1;stopRecognition('response',true);
    bargeArmTimer=setTimeout(()=>{
      if(!canListenForBarge()||!bargeArmPending)return;
      proof.recognizerReleaseTimeouts+=1;bargeArmPending=false;
      recognition=null;recognitionStarting=false;recognitionListening=false;
      log('SR_RELEASE_TIMEOUT',{count:proof.recognizerReleaseTimeouts});startBarge();
    },BARGE_RELEASE_TIMEOUT_MS);
  }
  function onSpeechStart(epoch,engine='premium'){
    if(epoch!==activeSpeechEpoch)return;
    markVoice(replyTrace,'audio.first',{engine});
    window.VP3VoiceGuard?.reset();resetPendingFinal();processing=false;speaking=true;proof.speechStarts+=1;setAgentState('speaking','Stonefellow is responding…');log('SPEECH_STARTED',{count:proof.speechStarts,epoch});if(!responseWindowClosing)armBargeAfterRecognizerRelease();}
  function onSpeechEnd(epoch,played=true){
    if(epoch!==activeSpeechEpoch)return;
    clearVisibleSpeech(played);
    if(played)markVoice(replyTrace,'audio.end');
    replyTrace=undefined;
    window.VP3VoiceGuard?.reset();bargeArmPending=false;clearBargeArmTimer();stopBarge('speech-end');if(currentSpokenText)lastSpokenText=currentSpokenText;lastSpeechEndedAt=Date.now();currentSpokenText='';speaking=false;processing=false;proof.speechEnds+=1;log('SPEECH_ENDED',{count:proof.speechEnds,epoch});if(responseWindowClosing||releaseBlocked){disableVoice({persist:false});if(releaseBlocked)setAgentState('error',proof.lastError);return;}if(voiceOn){recognition=null;recognitionStarting=false;recognitionListening=false;if(suspendedResponseCapture&&!voiceFocused())setAgentState('idle');else scheduleListening(POST_SPEECH_LISTEN_DELAY,'speech-end');}else setAgentState('idle');}
  function browserSpeak(text,epoch,voice=null){
    const message=String(text||'').trim();
    if(!message||!('speechSynthesis' in window)||!window.SpeechSynthesisUtterance){markVoice(replyTrace,'audio.error',{engine:'system',reason:'unavailable'});onSpeechEnd(epoch,false);return;}
    let finished=false;let watchdog=0;
    const finish=()=>{if(finished)return;finished=true;clearTimeout(watchdog);if(epoch===activeSpeechEpoch)onSpeechEnd(epoch);};
    const fail=()=>{if(finished||epoch!==activeSpeechEpoch)return;finished=true;clearTimeout(watchdog);markVoice(replyTrace,'audio.error',{engine:'system',reason:'playback-failed'});disableVoice({persist:true});setAgentState('error','Voice playback failed. Your reply is in chat. Select Voice to try again.');};
    const utterance=new window.SpeechSynthesisUtterance(message);
    if(voice)utterance.voice=voice;
    utterance.onboundary=()=>{if(!finished&&epoch===activeSpeechEpoch)visibleSpeech?.boundary()};
    utterance.onpause=()=>{if(epoch===activeSpeechEpoch)clearVisibleSpeech()};
    utterance.onstart=()=>{if(!finished)onSpeechStart(epoch,'system');};utterance.onend=finish;utterance.onerror=fail;
    watchdog=setTimeout(fail,Math.min(180000,Math.max(15000,message.length*100+5000)));
    try{window.speechSynthesis.cancel();window.speechSynthesis.speak(utterance);}catch(error){fail();}
  }
  function finishPremiumOnlyFailure(epoch,error){
    if(epoch!==activeSpeechEpoch)return;
    clearVisibleSpeech();
    const message=String(error?.message||error||'Premium voice failed');
    markVoice(replyTrace,'audio.error',{engine:'premium',reason:speaking?'playback-failed':'start-failed'});
    log('PREMIUM_SPEECH_ERROR',{message,fallback:false});
    if(speaking){disableVoice({persist:true});setAgentState('error','Voice playback stopped. Your reply is in chat. Select Voice to try again.');return;}
    const fallbackText=String(currentSpokenText||'').trim();proof.lastError=String(error?.message||error||'ElevenLabs voice could not start.');log('PREMIUM_NO_AUDIO',{message:proof.lastError});if(voiceOn&&fallbackText){processing=true;currentSpokenText=fallbackText;setAgentState('processing','Switching to system voice…');startSystemVoiceFallback(fallbackText,epoch,'elevenlabs-playback-failed');return;}currentSpokenText='';processing=false;setAgentState('error','ElevenLabs voice could not start.');if(voiceOn){recognition=null;scheduleListening(320,'premium-failed');}
  }
  function startSystemVoiceFallback(message,epoch,reason='premium-not-ready'){markVoice(replyTrace,'audio.fallback',{engine:'system',reason});proof.systemFallbacks+=1;proof.premiumReady=false;log('SYSTEM_VOICE_FALLBACK',{reason,count:proof.systemFallbacks});const notice='ElevenLabs failed. Switching to system voice.';const spoken=systemFallbackAnnounced?String(message||'').trim():`${notice} ${String(message||'').trim()}`.trim();systemFallbackAnnounced=true;browserSpeak(spoken,epoch);}

  function speakAnswer(text,{localOnly=false}={}){
    const message=String(text||'').trim();if(!voiceOn||!message){processing=false;if(voiceOn)scheduleListening(160,'empty-answer');return;}
    markVoice(replyTrace,'audio.prepare',{engine:localOnly?'system':'premium'});
    stopRecognition('response',true);resetPendingFinal();processing=true;currentSpokenText=message;lastSpokenText=message;lastSpeechEndedAt=0;const epoch=++speechEpoch;activeSpeechEpoch=epoch;setAgentState('processing','Preparing voice…');
    if(localOnly){
      const voice=localSpeechVoice();
      if(voice)browserSpeak(message,epoch,voice);else{markVoice(replyTrace,'audio.error',{reason:'unavailable',engine:'system'});onSpeechEnd(epoch,false);}
      return;
    }
    if(!premium?.speak){startSystemVoiceFallback(message,epoch,'premium-module-unavailable');return;}
    const readyPromise=typeof premium.warm==='function'?Promise.resolve(premium.warm()).catch(()=>false):Promise.resolve(true);
    readyPromise.then(ready=>{if(epoch!==activeSpeechEpoch)return;proof.premiumReady=!!ready;if(ready)systemFallbackAnnounced=false;if(!ready){startSystemVoiceFallback(message,epoch,'elevenlabs-not-configured');return;}log('PREMIUM_READY',{primary:true,fallback:'system-tts'});return Promise.resolve(premium.speak(message,{onPlayback:speechClock(epoch),onStart:()=>onSpeechStart(epoch),onEnd:()=>onSpeechEnd(epoch),onError:error=>finishPremiumOnlyFailure(epoch,error)})).catch(error=>finishPremiumOnlyFailure(epoch,error));}).catch(error=>{if(epoch!==activeSpeechEpoch)return;log('PREMIUM_WARM_ERROR',{message:String(error?.message||error||'Premium voice warm-up failed')});startSystemVoiceFallback(message,epoch,'elevenlabs-not-configured');});
  }

  function interruptResponse(trigger='manual'){if(!speaking&&!processing)return false;proof.interruptions+=1;log('INTERRUPT',{trigger,count:proof.interruptions});activeSpeechEpoch=++speechEpoch;bargeArmPending=false;clearBargeArmTimer();stopBarge('interrupt');bargeCapturing=false;bargeLastText='';resetPendingFinal();if(currentSpokenText)lastSpokenText=currentSpokenText;lastSpeechEndedAt=Date.now();currentSpokenText='';try{premium?.stop?.();}catch(error){}try{window.speechSynthesis?.cancel();}catch(error){}cancelActiveRequest(trigger==='button'?'button':trigger==='participant-changed'?'participant':'speech');speaking=false;processing=false;recognition=null;recognitionStarting=false;recognitionListening=false;if(voiceOn)startListening('interrupt');else setAgentState('idle');return true;}
  function applyStopControl(text,source='voice'){
    const transcript=String(text||'').trim();
    if(!isStopControl(transcript))return false;
    // An idle music control must pass the normal speaker/proactive guards below.
    // Bare stop/pause still interrupt an Agent reply, and stop-listening keeps
    // its existing microphone meaning.
    if(!isStopListeningControl(transcript)&&!speaking&&!processing&&!textBusy&&!activeRequest&&!proactiveTurn
        &&['pause','stop'].includes(window.VP3_MUSIC_CHAT_V1?.command(transcript)))return false;
    if(source==='barge')markVoice(heardTrace,'barge.accepted',{reason:'stop-control'});
    markVoice(heardTrace??replyTrace,'voice.stop',{reason:isStopListeningControl(transcript)?'stop-listening':'stop-control'});
    heardTrace=undefined;
    const keepDraft=(speaking||processing)&&!input.disabled&&input.value.trim()&&input.value.trim()!==voiceBinding?.transcript;
    proof.stopControls+=1;queuedTranscript='';voiceSubmitPending=false;resetPendingFinal();
    if(!keepDraft)updateComposer('');
    if(isStopListeningControl(transcript)){
      disableVoice({persist:true});
      try{window.dispatchEvent(new CustomEvent('stonefellow:agent-stop',{detail:{source,transcript,conversationId:activeConversationId(),interrupted:true,captureStopped:true}}));}catch(error){}
      log('STOP_LISTENING_CONTROL',{source,count:proof.stopControls});return true;
    }
    const interrupted=interruptResponse('voice-stop:'+source);
    try{window.dispatchEvent(new CustomEvent('stonefellow:agent-stop',{detail:{source,transcript,conversationId:activeConversationId(),interrupted}}));}catch(error){}
    log('STOP_CONTROL',{source,text:transcript,count:proof.stopControls,interrupted});
    if(!interrupted&&voiceOn&&!speaking&&!processing){recognition=null;scheduleListening(120,'stop-control');}
    return true;
  }
  function isChatSend(inputArg,init,payload){if(!chatUrl||String(init?.method||'GET').toUpperCase()!=='POST'||payload?.action!=='send')return false;try{const target=new URL(typeof inputArg==='string'?inputArg:inputArg?.url||'',location.href);return target.origin===chatUrl.origin&&target.pathname===chatUrl.pathname;}catch(error){return false;}}
  async function attachContext(payload,proactive,voiceTurn=payload.input_mode==='voice',binding=null){
    // Speech never inherits the typed participant, even after a slow route.
    // The guard consumes one match and rechecks its freshness and consent.
    const guard=window.VP3VoiceGuard;
    let speaker;
    if(proactive)speaker=proactive.replySpeaker;
    else if(!voiceTurn)speaker=window.VP3ParticipantContinuity?.selectedContext?.();
    else if(binding?.speakerId&&guard?.takeVerifiedContext)speaker=await guard.takeVerifiedContext(payload.message);
    else speaker=guard?.takeContext?.(payload.message);
    if(binding&&(binding.transcript!==payload.message||binding.conversationId!==Number(payload.conversation_id||0)
      ||binding.agentId!==Number(window.STONEFELLOW_CHAT?.agentId||0)
      ||binding.speakerId!==(speaker?.participant_id||null))){
      const error=new Error('The Chat or speaker match changed. Please repeat your request.');
      error.code='voice_turn_changed';
      throw error;
    }
    let context=payload.agent_context;
    const transcriptKeys=['transcript_session_id','transcript_selected_text','transcript_source_selected','transcript_source_cleared'];
    // Optional suggestions refresh independently on visibility, startup and
    // proactive updates. Never start a competing POST or wait for it on Send.
    let local;
    try{local=AgentContext?.snapshot?.();}catch{}
    const sameChat=local?.surface==='chat'&&Number(local.conversation_id)===Number(payload.conversation_id)
      &&Number(local.user_agent_id)===Number(window.STONEFELLOW_CHAT?.agentId||0);
    const initialTranscript=transcriptKeys.some(key=>Object.hasOwn(context||{},key))?context:sameChat?local:null;
    if(sameChat)context=local;
    // A background context refresh must not replace the source selected when this turn was sent.
    if(context){
      context={...context};
      for(const key of transcriptKeys){
        if(Object.hasOwn(initialTranscript||{},key))context[key]=initialTranscript[key];
        else delete context[key];
      }
    }
    const screenContext=window.VP3AgentScreenShare?.contextForPrompt?.(payload.message);
    if(screenContext){
      context={...context};
      delete context.screen_observation;
      delete context.screen_observations;
      Object.assign(context,screenContext);
    }
    if(speaker)context={...context,voice_speaker:speaker};
    else if(context?.voice_speaker){context={...context};delete context.voice_speaker;}
    return context?{...payload,agent_context:context}:payload;
  }

  function cancelActiveRequest(source='cancel'){
    clearVisibleSpeech();
    if(activeRequest||voiceSubmitPending||speaking||processing)markVoice(replyTrace,'voice.cancel',{source,status:speaking?'speaking':'thinking'});
    replyTrace=undefined;
    voiceDispatchGeneration+=1;clearTimeout(voiceSubmitTimer);
    const turn=voiceBinding;
    voiceBinding=null;voiceSubmitPending=false;queuedTranscript='';
    if(voiceRouteId){
      const id=voiceRouteId;voiceRouteId='';
      window.dispatchEvent(new CustomEvent('vp3:chat-route-cancel',{detail:{id}}));
    }
    const request=activeRequest;activeRequest=null;
    if(request){request.interrupted=true;request.controller.abort();}
    // Retire only this ordinary voice request. Its old async cleanup must not
    // restore cancelled speech or release controls owned by the next request.
    if(turn?.dispatched)ChatRuntime?.retireInterruptedVoiceTurn?.();
  }
  function awaitTurn(promise,request){
    const signal=request.controller.signal;
    return new Promise((resolve,reject)=>{
      const aborted=()=>reject(new DOMException('Voice turn cancelled.','AbortError'));
      if(signal.aborted){Promise.resolve(promise).catch(()=>{});aborted();return;}
      signal.addEventListener('abort',aborted,{once:true});
      Promise.resolve(promise).then(resolve,reject).finally(()=>signal.removeEventListener('abort',aborted));
    });
  }
  function checkPhoneReply(data){
    if(data?.phone_tracking_context && !window.STONEFELLOW_CHAT_CONTINUITY?.phoneReplyCurrent?.(data)){
      throw new Error('The private Chat changed before the phone reply arrived.');
    }
  }
  function voiceAnswer(data,fallback=''){
    if(data?.private_email_read)return 'I put the private Gmail result in Chat.';
    if(data?.private_meeting_prep)return 'I put the private meeting prep in Chat.';
    return String(data?.answer||fallback);
  }
  function localSpeechVoice(){
    return window.speechSynthesis?.getVoices?.()?.find(item=>item.localService===true);
  }
  function speakPrivateEmail(data){
    if(data?.private_email_read!==true||data?.gmail_local_read_aloud!==true)return false;
    const voice=localSpeechVoice();
    if(!voice||!window.SpeechSynthesisUtterance){
      speakAnswer('I opened the email in Chat. Local read aloud is unavailable on this device.');
      return true;
    }
    stopRecognition('response',true);
    resetPendingFinal();
    processing=true;
    currentSpokenText=String(data.answer||'');
    lastSpokenText=currentSpokenText;
    lastSpeechEndedAt=0;
    const epoch=++speechEpoch;
    activeSpeechEpoch=epoch;
    markVoice(replyTrace,'audio.prepare',{engine:'system'});
    setAgentState('processing','Preparing private read aloud…');
    browserSpeak(currentSpokenText,epoch,voice);
    return true;
  }
  function interruptedVoiceResponse(){return new Response(JSON.stringify({ok:false,error:'Voice response interrupted.'}),{status:499,headers:{'Content-Type':'application/json'}});}
  async function handleVoiceApiFetch(inputArg,init,payload,localOnly=false){
    if(init.signal?.aborted)return interruptedVoiceResponse();
    proof.apiTurns+=1;processing=true;setAgentState('processing','Thinking…');stopRecognition('submit',true);const request={controller:new AbortController(),interrupted:false};activeRequest=request;const ownsTurn=()=>activeRequest===request&&!request.interrupted&&!request.controller.signal.aborted;let completedOwned=false;const timeout=setTimeout(()=>request.controller.abort(),120000);payload={...payload,input_mode:'voice'};const nextInit={...init,body:JSON.stringify(payload),signal:request.controller.signal};log('VOICE_API_START',{turn:proof.apiTurns,conversationId:Number(payload.conversation_id||0)});
    const ownerAbort=()=>{if(activeRequest===request)disableVoice({persist:true});};
    init.signal?.addEventListener('abort',ownerAbort,{once:true});
    const trace=replyTrace;
    clearVisibleSpeech();
    const useFastStream=!localOnly&&!!(chatStreamUrl&&premium?.createStream&&typeof premium?.warm==='function');
    if(!useFastStream){
      try{const response=await awaitTurn(nativeFetch(inputArg,nextInit),request);const copy=response.clone();let data=null;try{data=await awaitTurn(copy.json(),request);}catch(error){}if(!ownsTurn())throw new DOMException("Voice turn cancelled.","AbortError");activeRequest=null;processing=false;if(!response.ok||!data?.ok){const message=String(data?.error||data?.message||`Chat HTTP ${response.status}`);markVoice(trace,'voice.error',{reason:'request-failed'});proof.apiErrors+=1;proof.lastError=message;setAgentState('idle');log('VOICE_API_ERROR',{status:response.status,message});if(voiceOn){recognition=null;scheduleListening(320,'voice-api-error');}return response;}checkPhoneReply(data);proof.apiSuccess+=1;syncConversation(data.conversation_id);log('VOICE_API_SUCCESS',{conversationId:Number(data.conversation_id||0),assistantMessageId:Number(data.assistant_message_id||0),fast:false});if(!data.replayed&&!speakPrivateEmail(data)){bindVisibleSpeech(data);speakAnswer(voiceAnswer(data),{localOnly});}else if(data.replayed&&voiceOn){recognition=null;scheduleListening(160,'replay');}return response;}
      catch(error){if(activeRequest!==request||request.interrupted)return interruptedVoiceResponse();activeRequest=null;processing=false;const message=String(error?.message||error||'Voice conversation failed.');markVoice(trace,'voice.error',{reason:request.controller.signal.aborted?'timeout':'request-failed'});proof.apiErrors+=1;proof.lastError=message;setAgentState('idle');log('VOICE_API_FETCH_ERROR',{message});if(voiceOn){recognition=null;scheduleListening(320,'voice-api-fetch-error');}return new Response(JSON.stringify({ok:false,error:message}),{status:502,headers:{'Content-Type':'application/json; charset=UTF-8','Cache-Control':'no-store'}});}
      finally{clearTimeout(timeout);init.signal?.removeEventListener('abort',ownerAbort);if(activeRequest===null&&voiceOn&&!request.interrupted&&queuedTranscript&&!processing&&!speaking){const next=queuedTranscript;queuedTranscript='';setTimeout(()=>submitVoiceTranscript(next),0);}}
    }

    markVoice(trace,'audio.prepare',{engine:'premium'});
    proof.fastStreamTurns+=1;const warmPromise=Promise.resolve(premium.warm()).catch(()=>false);let premiumStream=null;let premiumAudible=false;let premiumPrestartError=null;let epoch=0;let completedData=null;let streamedAnswer='';let streamError='';let streamErrorStatus=0;let followthroughReason;
    try{
      const headers={'Content-Type':'application/json'};
      if(cfg.workingAttentionBinding)headers['X-VP3-Working-Attention']=String(cfg.workingAttentionBinding);
      const monitor=window.VP3ConversationTrace;
      try{if(monitor&&monitor.enabled?.()!==false)headers['X-VP3-Conversation-Trace']='1';}catch{}
      const responsePromise=nativeFetch(chatStreamUrl,{method:'POST',credentials:'same-origin',headers,body:JSON.stringify(payload),signal:request.controller.signal});
      if(trace!=null)void Promise.resolve(responsePromise).then(response=>{
        if(ownsTurn())monitor?.headers?.(response,trace);
      }).catch(()=>{});
      const [response,premiumReady]=await awaitTurn(Promise.all([responsePromise,warmPromise]),request);if(!ownsTurn())throw new DOMException("Voice turn cancelled.","AbortError");proof.premiumReady=!!premiumReady;if(premiumReady)systemFallbackAnnounced=false;log('FAST_STREAM_OPEN',{status:response.status,premiumReady:!!premiumReady,turn:proof.fastStreamTurns});if(!response.ok||!response.body){const error=new Error(`Voice stream HTTP ${response.status}`);error.status=response.ok?502:response.status;throw error;}
      if(premiumReady){currentSpokenText='';lastSpokenText='';lastSpeechEndedAt=0;epoch=++speechEpoch;activeSpeechEpoch=epoch;premiumStream=premium.createStream({onPlayback:speechClock(epoch),onStart:()=>{premiumAudible=true;proof.premiumAudibleStarts+=1;log('FAST_PREMIUM_AUDIBLE',{count:proof.premiumAudibleStarts});onSpeechStart(epoch);},onEnd:()=>onSpeechEnd(epoch),onError:error=>{if(premiumAudible){finishPremiumOnlyFailure(epoch,error);return;}premiumPrestartError=error||new Error('ElevenLabs failed before playback started.');proof.premiumPrestartFailures+=1;log('FAST_PREMIUM_PRESTART_ERROR',{message:String(premiumPrestartError?.message||premiumPrestartError||''),count:proof.premiumPrestartFailures});}});Promise.resolve(premiumStream.started).catch(error=>{if(premiumAudible)return;premiumPrestartError=error||new Error('ElevenLabs failed before playback started.');proof.premiumPrestartFailures+=1;log('FAST_PREMIUM_STARTED_REJECTED',{message:String(premiumPrestartError?.message||premiumPrestartError||''),count:proof.premiumPrestartFailures});});}
      const reader=response.body.getReader();request.reader=reader;const decoder=new TextDecoder();let pending='';
      let replayed=false,streamReply=null,streamTurn=null;
      const consume=line=>{if(!ownsTurn())return;const clean=String(line||'').trim();if(!clean)return;let event=null;try{event=JSON.parse(clean);}catch(error){return;}
        // A replay flag can precede the first speech delta. Inspect it before
        // queueing any audio. Keep ordinary text reconstruction unchanged.
        if(event?.replayed===true||event?.data?.replayed===true)replayed=true;
        if(event?.type==='start'){
          syncConversation(event.conversation_id);
          if(!replayed&&!streamReply&&!payload.phone_tracking_context){
            streamReply=event.assistant_message_id;streamTurn=event;bindVisibleSpeech(event);
          }else clearVisibleSpeech();
          return;
        }
        if(event?.type==='delta'){const delta=String(event.delta||'');if(!delta)return;if(!streamedAnswer)markVoice(trace,'token.first');streamedAnswer+=delta;proof.fastStreamDeltas+=1;if(premiumStream&&!replayed){currentSpokenText+=delta;lastSpokenText=currentSpokenText;premiumStream.push(delta);}return;}if(event?.type==='done'){completedData=event.data&&typeof event.data==='object'?event.data:null;if(completedData?.conversation_id)syncConversation(completedData.conversation_id);return;}if(event?.type==='error'){try{if(trace!=null)monitor?.server?.(event.conversation_trace_v1,trace);}catch{}streamError=String(event.error||'Voice conversation failed.');followthroughReason=event.followthrough_reason;const status=Number(event.status||event.code||0);if([400,401,403,409,419,422,429,503].includes(status))streamErrorStatus=status;}};
      while(true){const {value,done}=await awaitTurn(reader.read(),request);if(!ownsTurn()){void reader.cancel().catch(()=>{});throw new DOMException('Voice turn cancelled.','AbortError');}if(done)break;pending+=decoder.decode(value,{stream:true});let newline=-1;while((newline=pending.indexOf('\n'))>=0){consume(pending.slice(0,newline));pending=pending.slice(newline+1);}}pending+=decoder.decode();if(pending.trim())consume(pending);if(!ownsTurn())throw new DOMException("Voice turn cancelled.","AbortError");if(streamError){const error=new Error(streamError);if(streamErrorStatus)error.status=streamErrorStatus;error.followthroughReason=followthroughReason;throw error;}
      if(!completedData||completedData.ok!==true)throw new Error(String(completedData?.error||'Voice stream ended before a completed answer was confirmed.'));
      const data=completedData;checkPhoneReply(data);if(!data.answer)data.answer=streamedAnswer;
      if(!streamTurn||data.assistant_message_id!==streamReply||data.user_message_id!==streamTurn.user_message_id||
         data.conversation_id!==streamTurn.conversation_id||data.agent_id!==streamTurn.agent_id||data.phone_tracking_context||
         data.owner_takeover||data.private_email_read||data.music_chat_v1||data.music_session_v1)clearVisibleSpeech();
      if(replayed){
        data.replayed=true;clearVisibleSpeech();premiumStream?.stop?.();processing=false;
        if(premiumAudible&&epoch===activeSpeechEpoch)onSpeechEnd(epoch,false);
        if(voiceOn&&!speaking){recognition=null;scheduleListening(160,'replay');}
      }else if(data?.private_email_read===true&&data?.gmail_local_read_aloud===true){
        try{premiumStream?.stop?.();}catch(error){}
        speakPrivateEmail(data);
      }else if(premiumStream){if(!currentSpokenText.trim()&&voiceAnswer(data).trim()){currentSpokenText=voiceAnswer(data);lastSpokenText=currentSpokenText;premiumStream.push(currentSpokenText);}premiumStream.end();if(!premiumAudible){const started=await Promise.race([Promise.resolve(premiumStream.started).then(()=>true).catch(()=>false),new Promise(resolve=>setTimeout(()=>resolve(false),3200))]);if(!ownsTurn())throw new DOMException("Voice turn cancelled.","AbortError");if(!started&&voiceOn){try{premiumStream.stop?.();}catch(error){}markVoice(trace,'audio.fallback',{engine:'premium',reason:premiumPrestartError?'start-failed':'first-audio-timeout'});proof.premiumFullRetries+=1;const retryMessage=voiceAnswer(data,streamedAnswer||currentSpokenText).trim();log('FAST_PREMIUM_FULL_RETRY',{count:proof.premiumFullRetries,reason:String(premiumPrestartError?.message||'first-audio-timeout'),chars:retryMessage.length});if(retryMessage){const retryEpoch=++speechEpoch;activeSpeechEpoch=retryEpoch;currentSpokenText=retryMessage;lastSpokenText=retryMessage;processing=true;setAgentState('processing','Preparing ElevenLabs voice…');try{await awaitTurn(Promise.resolve(premium.speak(retryMessage,{onPlayback:speechClock(retryEpoch),onStart:()=>{premiumAudible=true;proof.premiumAudibleStarts+=1;log('FAST_PREMIUM_RETRY_AUDIBLE',{count:proof.premiumAudibleStarts});onSpeechStart(retryEpoch);},onEnd:()=>onSpeechEnd(retryEpoch),onError:error=>finishPremiumOnlyFailure(retryEpoch,error)})),request);}catch(error){if(!ownsTurn())throw error;finishPremiumOnlyFailure(retryEpoch,error);}}}}}
      else{const message=voiceAnswer(data,streamedAnswer).trim();processing=!!message;if(message){currentSpokenText=message;lastSpokenText=message;lastSpeechEndedAt=0;epoch=++speechEpoch;activeSpeechEpoch=epoch;startSystemVoiceFallback(message,epoch,'elevenlabs-not-configured');}else if(voiceOn){recognition=null;scheduleListening(160,'empty-answer');}}
      if(!ownsTurn())throw new DOMException("Voice turn cancelled.","AbortError");completedOwned=true;activeRequest=null;proof.apiSuccess+=1;log('VOICE_API_SUCCESS',{conversationId:Number(data.conversation_id||0),assistantMessageId:Number(data.assistant_message_id||0),fast:true,deltas:proof.fastStreamDeltas,premiumReady:proof.premiumReady});return new Response(JSON.stringify(data),{status:200,headers:{'Content-Type':'application/json; charset=UTF-8','Cache-Control':'no-store'}});
    }catch(error){if(ownsTurn())clearVisibleSpeech();try{premiumStream?.stop?.();}catch(stopError){}if(activeRequest!==request||request.interrupted)return interruptedVoiceResponse();completedOwned=true;activeRequest=null;activeSpeechEpoch=++speechEpoch;speaking=false;currentSpokenText='';processing=false;const message=String(error?.message||error||'Voice conversation failed.');markVoice(trace,'voice.error',{reason:request.controller.signal.aborted?'timeout':'request-failed'});proof.apiErrors+=1;proof.lastError=message;setAgentState('idle');log('VOICE_API_FETCH_ERROR',{message,fast:true});if(voiceOn&&!speaking){recognition=null;scheduleListening(320,'voice-api-fetch-error');}return new Response(JSON.stringify({ok:false,error:message,followthrough_reason:error.followthroughReason}),{status:Number(error.status)||502,headers:{'Content-Type':'application/json; charset=UTF-8','Cache-Control':'no-store'}});}
    finally{clearTimeout(timeout);init.signal?.removeEventListener('abort',ownerAbort);if(request.reader){void request.reader.cancel().catch(()=>{});}if(completedOwned&&voiceOn&&queuedTranscript&&!processing&&!speaking){const next=queuedTranscript;queuedTranscript='';setTimeout(()=>submitVoiceTranscript(next),0);}}
  }

  const routedFetch=async function(inputArg,init={}){
    let payload=null;if(typeof init?.body==='string'){try{payload=JSON.parse(init.body);}catch(error){}}
    const chatSend=isChatSend(inputArg,init,payload);if(!chatSend)return nativeFetch(inputArg,init);
    const voiceTurn=voiceSubmitPending,dispatch=voiceDispatchGeneration;
    const proactive=voiceTurn&&proactiveTurn?.phase==='answering'?proactiveTurn:null;
    if(voiceTurn){
      voiceSubmitPending=false;clearTimeout(voiceSubmitTimer);
      if(voiceBinding)voiceBinding.dispatched=true;
    }
    const ownerAbort=()=>{if(voiceTurn&&dispatch===voiceDispatchGeneration)disableVoice({persist:true});};
    init.signal?.addEventListener('abort',ownerAbort,{once:true});
    try{
      if(init.signal?.aborted){ownerAbort();return interruptedVoiceResponse();}
      if(proactive&&payload?.initiative_reply?.message_id!==proactive.messageId){
        processing=false;
        traceReply('failed','reply_post_changed',proactive);
        return new Response(JSON.stringify({ok:false,error:'initiative_reply_stale'}),{status:409,headers:{'Content-Type':'application/json'}});
      }
      if(payload){
        const context=attachContext(payload,proactive,voiceTurn||payload.input_mode==='voice',voiceTurn?voiceBinding:null);
        payload=init.signal?await awaitTurn(context,{controller:{signal:init.signal}}):await context;
        init={...init,body:JSON.stringify(payload)};
      }
      if(voiceTurn){
        if(!voiceOn||dispatch!==voiceDispatchGeneration||init.signal?.aborted)return interruptedVoiceResponse();
        if(proactive&&proactiveTurn!==proactive){processing=false;return interruptedVoiceResponse();}
        return await handleVoiceApiFetch(inputArg,init,payload||{},Boolean(proactive));
      }
      if(init.signal?.aborted)throw new DOMException('Chat request cancelled.','AbortError');
      if(typedTurn!==null)return await nativeFetch(inputArg,init);
      // Legacy callers outside the composer have no turn lifecycle.
      const fallback=Symbol('text-send');
      beginTypedTurn(fallback);
      try{return await nativeFetch(inputArg,init);}finally{finishTypedTurn(fallback);}
    }catch(error){
      if(voiceTurn&&dispatch!==voiceDispatchGeneration)return interruptedVoiceResponse();
      if(voiceTurn&&!activeRequest){
        markVoice(replyTrace,'voice.error',{reason:error?.code==='voice_turn_changed'?'context-changed':'preparation-failed'});
        voiceSubmitPending=false;processing=false;proof.apiErrors+=1;proof.lastError=String(error?.message||'Voice request preparation failed.');
        setAgentState('idle');if(voiceOn)scheduleListening(320,'voice-prepare-error');
        if(error.code==='voice_turn_changed'){
          ChatRuntime?.retireInterruptedVoiceTurn?.();
          ChatRuntime?.showTurnNotice?.(error.message);
          log('VOICE_TURN_CHANGED',{});
          return new Response(JSON.stringify({ok:false,error:error.message}),{status:409,headers:{'Content-Type':'application/json'}});
        }
      }
      throw error;
    }finally{init.signal?.removeEventListener('abort',ownerAbort);}
  };
  window.fetch=routedFetch;

  async function submitVoiceTranscript(text,replacement=false){
    const transcript=String(text||'').trim();
    if(!transcript)return;
    if(applyStopControl(transcript,'transcript'))return;
    const trace=heardTrace??newVoiceTrace();
    heardTrace=undefined;
    const proactive=proactiveTurn?.phase==='listening'?proactiveTurn:null;
    if(!proactive&&applyParticipantCorrection(transcript)){markVoice(trace,'speech.rejected',{reason:'participant-correction'});return;}
    resetPendingFinal();
    if(isLowValueTranscript(transcript)&&!isImmediateBargeCommand(transcript)
      &&!(proactive&&SHORT_PROACTIVE_ANSWERS.has(normalizeSpeechText(transcript)))){
      markVoice(trace,'speech.rejected',{reason:'filler'});
      proof.fillerRejects+=1;processing=false;voiceSubmitPending=false;updateComposer('');
      log('TRANSCRIPT_FILLER_REJECTED',{text:transcript,count:proof.fillerRejects});if(voiceOn)scheduleListening(40,'filler');return;
    }
    if(processing||speaking||textBusy||activeRequest){queuedTranscript=transcript;log('TRANSCRIPT_QUEUED',{text:transcript});return;}
    const filterGeneration=voiceDispatchGeneration;
    const current=()=>voiceOn&&filterGeneration===voiceDispatchGeneration&&!textBusy&&!processing&&!speaking;
    let decision={allowed:true};
    const guard=window.VP3VoiceGuard,revision=speakerFilterRevision;
    const engine=voiceEngine();
    if(guard){
      markVoice(trace,'speaker.start',{engine});
      try{decision=await guard.check(transcript,current);}
      catch{decision={allowed:false,reason:'speaker-check-failed'};}
    }
    if(!voiceOn||filterGeneration!==voiceDispatchGeneration){markVoice(trace,'voice.cancel',{reason:'context-changed'});return;}
    const rejectSpeech=()=>{
      const evidence=profileEvidence(decision);
      const reason=guard!==window.VP3VoiceGuard||revision!==speakerFilterRevision?'context-changed':evidence.reason||'speaker-rejected';
      markVoice(trace,'speaker.rejected',{engine,reason,confidence:evidence.confidence});
      if(proactive)traceReply('blocked','reply_speech_filtered',proactive);
      if(input.value.trim()===transcript)updateComposer('');
      log('VOICE_SPEAKER_REJECTED',{});
      scheduleListening(150,'background-voice-filter');
    };
    if(decision?.allowed!==true||guard!==window.VP3VoiceGuard||revision!==speakerFilterRevision){
      rejectSpeech();return;
    }
    markVoice(trace,decision.participant?'speaker.match':'speaker.unknown',{engine,...profileEvidence(decision)});
    // A cancelled mission route releases its form in finally, possibly after
    // a final-only interruption. Wait for that release before one submission.
    if(replacement&&(input.disabled||ChatRuntime?.isBusy?.())){
      const conversation=activeConversationId();
      const deadline=bargeTime()+2000;
      processing=true;
      while(input.disabled||ChatRuntime?.isBusy?.()){
        await new Promise(resolve=>setTimeout(resolve,25));
        if(!voiceOn||filterGeneration!==voiceDispatchGeneration)return;
        if(!voiceFocused()||activeConversationId()!==conversation||bargeTime()>=deadline){
          processing=false;
          ChatRuntime?.showTurnNotice?.('The previous reply is still closing. Please repeat your request.');
          markVoice(trace,'voice.error',{reason:'replacement-not-ready'});
          scheduleListening(160,'replacement-not-ready');
          return;
        }
      }
      processing=false;
    }
    if(proactive){
      if(!proactiveCurrent(proactive)||!selectProactiveReply(proactive)){
        cancelProactivePost('reply_post_changed');return;
      }
      // Closing the bounded mic releases the guard and its evidence. Preserve
      // the checked speaker only for the matching private Chat submission.
      proactive.replySpeaker=window.VP3VoiceGuard?.takeContext(transcript)||null;
      proactive.replySelected=true;
      proactive.phase='answering';
      traceReply('submitting','reply_submitting',proactive);
    }
    const setupTarget=proactive?null:tabSetupCommandTarget(transcript);
    if(setupTarget!==null){
      if(current()){markVoice(trace,'voice.dispatch',{status:'local'});applyTabSetupCommand(transcript,setupTarget);markVoice(trace,'reply.done',{status:'local'});}
      return;
    }
    const musicAction = proactive?null:window.VP3_MUSIC_CHAT_V1?.command(transcript);
    const youtubeAction = musicAction || (proactive?null:window.VP3_CHAT_YOUTUBE_V1?.command(transcript));
    if(youtubeAction&&!decision.participant&&guard?.isKnownOnly?.()){
      rejectSpeech();return;
    }
    const runLocalMusic = musicAction ? ChatRuntime?.runMusicLocalTurn : ChatRuntime?.runYoutubeLocalTurn;
    if (youtubeAction && runLocalMusic && !decision.participant
        && (!window.VP3VoiceGuard?.isEnabled?.() || !decision.reason)) {
      replyTrace=trace;markVoice(trace,'voice.dispatch',{status:'local'});
      processing = true;
      if (responseWindowOwned) finishResponseWindow();
      setAgentState('processing','Thinking…');
      try {
        const answer = await runLocalMusic(transcript, youtubeAction);
        if (!voiceOn || filterGeneration !== voiceDispatchGeneration) return;
        if (answer) speakAnswer(answer);
        else { markVoice(trace,'voice.cancel',{reason:'context-changed'});processing = false; scheduleListening(160,'music-context-changed'); }
      } catch (error) {
        if (!voiceOn || filterGeneration !== voiceDispatchGeneration) return;
        processing = false;
        markVoice(trace,'voice.error',{reason:'player-failed'});
        setAgentState('idle','The player could not complete that command. Try again.');
        scheduleListening(160,'music-command-error');
      }
      return;
    }
    voiceBinding=proactive||responseWindowOwned?null:{
      transcript,conversationId:activeConversationId(),agentId:Number(cfg.agentId||0),
      speakerId:decision.participant?.participant_id||null
    };
    replyTrace=trace;
    markVoice(trace,'voice.dispatch',{status:replacement?'replacement':proactive?'reply':'chat'});
    proof.submits+=1;voiceSubmitPending=true;processing=true;if(responseWindowOwned)finishResponseWindow();
    if(voiceBinding)armBargeAfterRecognizerRelease();
    updateComposer(transcript);setAgentState('processing','Thinking…');log('TRANSCRIPT_SUBMIT',{text:transcript,count:proof.submits});
    clearTimeout(voiceSubmitTimer);
    const parkFailedReply=()=>{
      if(!proactive)return false;
      traceReply('failed','reply_send_failed',proactive);
      return ChatRuntime?.parkFailedProactiveReply?.()===true;
    };
    const submitFailed=message=>{
      markVoice(trace,'voice.error',{reason:'not-submitted'});
      const saved=parkFailedReply();
      voiceSubmitPending=false;processing=false;
      setAgentState('idle');
      ChatRuntime?.showTurnNotice?.(saved?'Your reply is saved with the original Agent update.':message);
    };
    voiceSubmitTimer=setTimeout(()=>{
      if(!voiceOn||!voiceSubmitPending||activeRequest)return;
      submitFailed('Chat was not submitted. Try again.');
      scheduleListening(320,'submit-not-dispatched');
    },2200);
    try{form.requestSubmit();}catch(error){
      clearTimeout(voiceSubmitTimer);
      proof.lastError=String(error?.message||error||'Submit failed');
      submitFailed('Chat was not submitted. Try again.');
      if(voiceOn)scheduleListening(320,'submit-error');
    }
  }

  function enableVoice({persist=true,start=true,takeover=false}={}){if(releaseBlocked){setAgentState('error','The browser speech service did not release the microphone. Reload this page to reconnect.');return false;}if(voiceOn&&!responseWindowClosing){if(persist){clearTimeout(responseWindowTimer);clearTimeout(responseCleanupTimer);responseWindowOwned=false;greetingResponseWindow=false;responseWindowUntil=0;writeMode();}if(start&&!recognition&&!bargeRecognition&&!processing&&!speaking)startListening('already-enabled');return true;}if(!agentVoiceMaster){voiceOn=false;if(persist)writeMode();else syncButton();setAgentState('error','Turn on Agent Voice before starting a voice conversation.');return false;}if(typeof SpeechRecognitionCtor!=='function'){voiceOn=false;if(persist)writeMode();else syncButton();setAgentState('error','Browser speech recognition is unavailable.');return false;}if(!claimCapture(takeover)){setAgentState('error','Another tab is using voice capture. Stop it there or switch capture here.');return false;}resetSpeechRecovery();recognitionFailures=0;bargeFailures=0;voiceOn=true;if(persist)writeMode();else syncButton();recognition=null;setAgentState('starting','Connecting microphone…');if(start)startListening('enable');return true;}
  function disableVoice({persist=true,replyFailure=null}={}){
    clearVisibleSpeech();
    heardTrace=undefined;
    suspendedResponseCapture=false;
    if(greetingResponseWindow&&responseWindowOwned&&!responseWindowClosing)
      traceReply(replyFailure?'failed':'closed',replyFailure||'reply_cancelled');
    releaseProactivePost(proactiveTurn);enrollmentPcmOnly=false;clearTimeout(responseWindowTimer);clearTimeout(responseCleanupTimer);responseWindowOwned=false;greetingResponseWindow=false;responseWindowClosing=false;responseWindowUntil=0;resetSpeechRecovery();window.dispatchEvent(new CustomEvent('vp3:reply-window',{detail:{active:false}}));voiceOn=false;if(persist)writeMode();else syncButton();resetPendingFinal();bargeArmPending=false;clearBargeArmTimer();clearRestart();clearStartWatchdog();clearBargeRestart();stopRecognition('off',true);releaseProcessedMic('voice-off');releaseCapture();recognition=null;recognitionStarting=false;recognitionListening=false;stopBarge('off');bargeCapturing=false;bargeLastText='';activeSpeechEpoch=++speechEpoch;currentSpokenText='';lastSpokenText='';lastSpeechEndedAt=0;try{premium?.stop?.();}catch(error){}try{window.speechSynthesis?.cancel();}catch(error){}cancelActiveRequest();processing=false;speaking=false;queuedTranscript='';setAgentState('idle');
  }
  async function toggleVoice(){if(voiceOn){disableVoice({persist:true});return;}if(!agentVoiceMaster&&!(await ensureAgentVoiceMaster()))return;let takeover=false;if(!claimCapture()){if(!window.confirm('Another tab is using voice capture. Switch capture to this tab?'))return;takeover=true;}enableVoice({takeover});}

  function renderDebug(){if(!new URLSearchParams(location.search).has('voice_debug'))return;let panel=document.getElementById('stonefellowVoiceDebug');if(!panel){panel=document.createElement('aside');panel.id='stonefellowVoiceDebug';panel.style.cssText='position:fixed;right:12px;bottom:12px;width:min(460px,calc(100vw - 24px));max-height:52vh;overflow:auto;z-index:99999;background:#111;color:#ddd;border:1px solid #444;border-radius:10px;padding:10px;font:11px/1.4 ui-monospace,SFMono-Regular,Consolas,monospace;white-space:pre-wrap;box-shadow:0 10px 35px rgba(0,0,0,.35)';document.body.appendChild(panel);}const premiumProof=window.STONEFELLOW_PREMIUM_VOICE_V122||{};const latest=events.slice(-34).map(item=>`${item.at.slice(11,19)} ${item.type} ${JSON.stringify(item.detail)}`).join('\n');panel.textContent=`Stonefellow Voice Debug ${BUILD}\n\nvoice=${voiceOn?'ON':'OFF'} listening=${recognitionListening?'yes':'no'} processing=${processing?'yes':'no'} speaking=${speaking?'yes':'no'}\npause window=${TURN_END_PAUSE_MS}ms extensions=${proof.pauseExtensions} pending=${pendingFinalTranscript||'-'}\nnormal starts=${proof.starts} finals=${proof.finals} submits=${proof.submits}\nbarge starts=${proof.bargeStarts} results=${proof.bargeResults} captures=${proof.bargeSubmits} errors=${proof.bargeErrors}\nbarge candidates=${proof.bargeCandidates} fastCuts=${proof.bargeFastCuts} timeouts=${proof.bargeCaptureTimeouts}\necho rejects=${proof.echoRejects} bargeEcho=${proof.bargeEchoRejects} postSpeechEcho=${proof.postSpeechEchoRejects} commandOverrides=${proof.echoCommandOverrides}\nelevenLabs ready=${proof.premiumReady?'yes':'no'} credential=${premiumProof.credentialState||'unknown'} unlocked=${premiumProof.audioUnlocked?'yes':'no'} unlocks=${premiumProof.unlockSuccesses||0}/${premiumProof.unlockAttempts||0} playback=${premiumProof.lastPlaybackError||'ok'}\ninterruptions=${proof.interruptions} stopControls=${proof.stopControls} api=${proof.apiSuccess}/${proof.apiTurns} apiErrors=${proof.apiErrors}\nlast transcript=${proof.lastTranscript||'-'}\nlast barge=${proof.lastBargeTranscript||'-'}\nlast error=${proof.lastError||'-'}\n\n${latest}`;}

  button.addEventListener('click',event=>{
    if(greetingListenText!==null){
      event.preventDefault();event.stopImmediatePropagation();openResponseWindow(greetingListenText,true);return;
    }
    if(proactiveTurn?.phase==='listening'){
      event.preventDefault();event.stopImmediatePropagation();cancelProactivePost();return;
    }
    if(proactiveTurn?.phase==='speaking')cancelProactivePost();
    if(voiceOn&&(speaking||processing)){event.preventDefault();event.stopImmediatePropagation();interruptResponse('button');return;}
    if(!voiceOn)void requestPremiumUnlock('listen-button');
    void toggleVoice();
  },true);
  const unlockFromGesture=event=>{if(event?.type==='keydown'&&event.repeat)return;void requestPremiumUnlock(event?.type||'user-gesture');};document.addEventListener('pointerdown',unlockFromGesture,{capture:true,once:true,passive:true});document.addEventListener('keydown',unlockFromGesture,{capture:true,once:true});
  document.addEventListener('click',event=>{const link=event.target.closest?.('a[href*="/admin/stems.php"],a[href*="/video-editor.php"]');if(!link)return;try{const target=new URL(link.href,location.href);if(target.origin!==location.origin)return;if(voiceOn)target.searchParams.set('voice','1');const cid=activeConversationId();if(cid>0)target.searchParams.set('conversation_id',String(cid));link.href=target.toString();}catch(error){}},true);

  // A reviewed HomeServer route may take longer than the direct-submit watchdog.
  // Preserve this exact voice intent until it reaches Chat or finishes as a review.
  window.addEventListener('vp3:chat-route',event=>{
    const route=event.detail||{};
    if(!route.voiceTurn)return;
    if(route.state==='started'&&voiceSubmitPending){
      voiceRouteId=route.id;clearTimeout(voiceSubmitTimer);
      setAgentState('processing','Preparing your request…');return;
    }
    if(!voiceRouteId||voiceRouteId!==route.id)return;
    voiceRouteId='';
    if(route.state==='chat')return;
    voiceSubmitPending=false;processing=false;
    if(route.state==='failed'){proof.lastError=String(route.message||'Task routing failed.');setAgentState('error',proof.lastError);}
    if(voiceOn&&!speaking)scheduleListening(160,'route-'+route.state);
  });

  function expireResponseWindow(){
    const proactive=proactiveTurn?.phase==='listening'?proactiveTurn:null;
    if(proactive&&responseWindowUntil&&(pendingFinalTranscript||proactive.finalPending)){
      // Finish an already recognized reply while stopping capture on time.
      proactive.captureExpired=true;
      releaseProcessedMic('response-window',{keepVoiceEvidence:true});
      releaseCapture();
      if(!proactive.finalPending)void commitPendingFinal();
      return;
    }
    finishResponseWindow(responseWindowUntil?'reply_timeout':'microphone_start_failed');
  }
  function finishResponseWindow(reason='reply_closed'){
    if(!responseWindowOwned||responseWindowClosing)return;
    responseWindowClosing=true;clearTimeout(responseWindowTimer);clearRestart();
    stopRecognition('response-window',true);releaseProcessedMic('response-window');releaseCapture();
    if(greetingResponseWindow)traceReply(['microphone_start_failed','reply_post_changed'].includes(reason)?'failed':'closed',reason);
    window.dispatchEvent(new CustomEvent('vp3:reply-window',{detail:{active:false}}));
    const settle=()=>{
      if(!responseWindowOwned||!responseWindowClosing)return;
      if(processing||speaking||voiceSubmitPending||activeRequest){responseCleanupTimer=setTimeout(settle,250);return;}
      disableVoice({persist:false});
    };settle();
  }
  function responseWindow({automatic=false,greetingText=''}={}){
    if(!automatic)return openResponseWindow();
    if(!autoGreet||!agentVoiceMaster||voiceOn||button.disabled||!button.isConnected||document.hidden||!document.hasFocus()
      ||document.getElementById('chatThread')?.dataset.view!=='chat'||window.VP3ParticipantContinuity?.selectedContext?.())return false;
    // A greeting reuses Listen without the ordinary click's persistent mode,
    // permission prompt, or cross-tab takeover confirmation.
    greetingListenText=greetingText;
    try{button.click();return greetingResponseWindow&&voiceOn;}
    finally{greetingListenText=null;}
  }
  function openResponseWindow(greetingText='',automatic=false){
    if(greetingResponseWindow)return true;
    if(responseWindowOwned&&!responseWindowClosing){responseWindowUntil=Date.now()+RESPONSE_WINDOW_MS;clearTimeout(responseWindowTimer);responseWindowTimer=setTimeout(expireResponseWindow,RESPONSE_WINDOW_MS);return true;}
    if(voiceOn)return true;
    if(!agentVoiceMaster||document.hidden||input.value.trim()||processing||speaking||textBusy)return false;
    responseWindowOwned=true;responseWindowClosing=false;responseWindowUntil=0;
    greetingResponseWindow=automatic;
    if(automatic)traceReply('opening','reply_opening');
    if(greetingText){lastSpokenText=greetingText;lastSpeechEndedAt=Date.now();}
    if(!enableVoice({persist:false,start:true})||!voiceOn){if(automatic)traceReply('failed','microphone_start_failed');responseWindowOwned=false;greetingResponseWindow=false;return false;}
    if(!responseWindowUntil)responseWindowTimer=setTimeout(expireResponseWindow,RESPONSE_WINDOW_MS);
    return true;
  }

  function proactiveScopeReason(){
    if(!agentVoiceMaster)return 'agent_voice_off';
    if(!autoGreet)return 'auto_greet_off';
    if(document.hidden||!document.hasFocus()||document.getElementById('chatThread')?.dataset.view!=='chat')return 'chat_not_focused';
    if(window.VP3ParticipantContinuity?.selectedContext?.())return 'participant_chat';
    if(window.STONEFELLOW_CHAT!==cfg||!ChatRuntime?.isReady?.()||ChatRuntime.isRestoring?.()||!button.isConnected)
      return 'live_context_changed';
    return null;
  }
  function proactiveIdleReason(){
    const scopeReason=proactiveScopeReason();
    if(scopeReason)return scopeReason;
    if(draftDictation||voiceOn||responseWindowOwned||activeRecognizers.size||releaseBlocked||enrollmentPcmOnly)return 'another_announcement';
    if(input.value.trim())return 'draft_in_composer';
    if(processing||speaking||textBusy||voiceSubmitPending||activeRequest||ChatRuntime?.isBusy?.()
      ||['speaking','processing','thinking','listening'].includes(document.body.dataset.stonefellowAgentState))return 'chat_busy';
    return window.VP3LiveContext?.voiceDeferral?.()?.defer?'microphone_active':null;
  }
  function proactiveBlockReason(){
    const reason=proactiveIdleReason();
    if(reason)return reason;
    if(proactiveTurn)return 'another_announcement';
    if(typeof window.STONEFELLOW_NOTIFICATION_CENTER?.announceWhen!=='function')return 'voice_unavailable';
    if(!window.speechSynthesis||typeof window.SpeechSynthesisUtterance!=='function')
      return typeof PremiumVoice==='function'?null:'no_speech_output';
    return null;
  }
  function proactiveReady(){return proactiveBlockReason()===null;}
  async function proactivePermission(record,guard){
    let timer;
    let permission;
    try{
      const deadline=new Promise(resolve=>{timer=setTimeout(resolve,2000);});
      permission=await Promise.race([navigator.permissions.query({name:'microphone'}),deadline]);
    }catch(_){/* Some browsers do not support this permission query. */}
    finally{clearTimeout(timer);}
    if(permission?.state==='granted')return permission;
    const reason=permission?.state==='denied'?'microphone_permission_denied':
      permission?.state==='prompt'?'microphone_permission_prompt':'microphone_permission_unavailable';
    if(guard())traceReply('blocked',reason,record);
    return null;
  }
  function proactiveCurrent(record){
    return proactiveTurn===record&&!record.controller.signal.aborted&&proactiveScopeReason()===null
      &&(!['listening','answering'].includes(record.phase)||record.permission?.state==='granted')&&record.current()===true;
  }
  function selectProactiveReply(record){
    try{return record.selectReply()===true;}catch(_){return false;}
  }
  function releaseProactivePost(record){
    if(!record||proactiveTurn!==record)return;
    proactiveTurn=null;
    record.permission?.removeEventListener?.('change',record.permissionChanged);
    record.signal?.removeEventListener('abort',record.abort);
    record.controller.abort();
    if(!voiceOn)releaseCapture();
    if(record.replySelected)try{record.clearReply?.();}catch(_){}
  }
  function cancelProactivePost(reason){
    const record=proactiveTurn;
    if(!record)return;
    if(record.phase==='speaking'){
      const scopeReason=proactiveScopeReason();
      const detail=typeof reason==='string'?reason:scopeReason||'playback_cancelled';
      record.suppress(detail==='playback_timeout'?'failed':'cancelled',detail);
    }else if(record.phase==='checking_reply'){
      traceReply('closed','reply_cancelled',record);
    }else if(record.phase==='listening'||record.phase==='answering'){
      finishResponseWindow(typeof reason==='string'?reason:'reply_cancelled');
    }
    releaseProactivePost(record);
  }
  async function proactivePost({messageId,text,current,ready=current,onPlaybackStart,onSuppressed,selectReply=null,clearReply=null,signal}={}){
    const suppress=(state,reason)=>{
      traceAnnouncement(state,reason,messageId);
      onSuppressed?.(reason);
      return false;
    };
    const message=typeof text==='string'?text.trim():'';
    const blocked=proactiveBlockReason();
    if(blocked)return suppress('blocked',blocked);
    if(!message||message.length>16000||typeof current!=='function'||!current()||signal?.aborted){
      return suppress('blocked','post_changed');
    }
    const voice=typeof window.SpeechSynthesisUtterance==='function'?localSpeechVoice():null;
    // Private specialist text stays on the device. The fallback gets a fixed cue only.
    const speech=voice?message:typeof selectReply==='function'?'I have a new question for you in Chat.':'You have a new Agent update in Chat.';
    const controller=new AbortController();
    const record={messageId,phase:'speaking',started:false,controller,current,permission:null,signal,selectReply,clearReply,suppress,
      abort:cancelProactivePost,permissionChanged:()=>{if(record.permission?.state!=='granted')cancelProactivePost('microphone_permission_denied');}};
    proactiveTurn=record;
    signal?.addEventListener('abort',record.abort,{once:true});
    const guard=()=>proactiveCurrent(record)&&ready()&&proactiveIdleReason()===null;
    let completed=false;
    let playbackIssue=null;
    traceAnnouncement('starting',voice?'local_playback_starting':'private_cue_starting',messageId);
    try{
      completed=await new Promise(resolve=>{
        const finish=ok=>{clearTimeout(timer);controller.signal.removeEventListener('abort',aborted);resolve(ok===true);};
        const aborted=()=>finish(false);
        const timer=setTimeout(()=>cancelProactivePost('playback_timeout'),Math.min(210000,Math.max(30000,speech.length*100+10000)));
        controller.signal.addEventListener('abort',aborted,{once:true});
        Promise.resolve(window.STONEFELLOW_NOTIFICATION_CENTER.announceWhen(speech,guard,{
          voice,premium:voice?null:premium,signal:controller.signal,onComplete:finish,autoReply:false,
          onPlaybackStart:()=>{
            record.started=true;
            onPlaybackStart?.();
            traceAnnouncement('speaking',voice?'local_playback_started':'private_cue_started',messageId);
          },
          onPlaybackIssue:code=>{playbackIssue=code;},
        })).then(started=>{if(started!==true)finish(false);},()=>finish(false));
      });
      if(!completed){
        if(!controller.signal.aborted)return suppress(playbackIssue==='playback_cancelled'?'cancelled':'failed',
          playbackIssue||proactiveIdleReason()||'playback_failed',messageId);
        return false;
      }
      traceAnnouncement('completed',voice?'playback_completed':'private_cue_completed',messageId);
      if(typeof selectReply!=='function'){traceReply('blocked','reply_no_followup',record);return true;}
      if(!guard()){traceReply('blocked',proactiveIdleReason()||'live_context_changed',record);return true;}
      if(typeof SpeechRecognitionCtor!=='function'||button.disabled){traceReply('blocked','no_recognizer',record);return true;}
      record.phase='checking_reply';
      const permission=await proactivePermission(record,guard);
      if(!permission||!guard()||permission.state!=='granted')return true;
      if(!claimCapture()){traceReply('blocked','capture_in_use',record);return true;}
      record.permission=permission;
      permission.addEventListener?.('change',record.permissionChanged);
      record.phase='listening';
      if(!openResponseWindow(speech,true))record.phase='complete';
      return true;
    }finally{
      if(record.phase!=='listening')releaseProactivePost(record);
    }
  }
  function beginEnrollmentCapture({pcmOnly=false,resumeListening=false,signal}={}){
    if(draftDictation)return null;
    if(pcmOnly&&(processing||speaking||textBusy||voiceSubmitPending||resumeListening&&enrollmentPcmOnly))return null;
    const keepListening=voiceOn&&!responseWindowOwned;
    clearTimeout(responseWindowTimer);clearTimeout(responseCleanupTimer);responseWindowOwned=false;greetingResponseWindow=false;responseWindowClosing=false;responseWindowUntil=0;
    if(pcmOnly){clearRestart();resetPendingFinal();stopRecognition('voice-enrollment',true);stopBarge('voice-enrollment');enrollmentPcmOnly=true;}
    if(!voiceOn){if(!enableVoice({persist:false,start:!pcmOnly})){enrollmentPcmOnly=false;return null;}}else if(!pcmOnly)startListening('voice-enrollment');
    // Guided recordings use the existing local PCM monitor without submitting
    // sample speech to the browser's transcription service.
    let finished=false;
    const finish=()=>{
      if(finished)return;
      finished=true;clearTimeout(deadline);signal?.removeEventListener('abort',finish);
      if(!pcmOnly||!keepListening||resumeListening)enrollmentPcmOnly=false;
      if(!keepListening)disableVoice({persist:false});
      else if((!pcmOnly||resumeListening)&&voiceOn)scheduleListening(160,'voice-enrollment-complete');
    };
    const deadline=setTimeout(()=>{window.VP3VoiceGuard?.cancelEnrollment();finish();},60000);
    signal?.addEventListener('abort',finish,{once:true});if(signal?.aborted){finish();return null;}
    if(pcmOnly)return (async()=>{
      const track=await ensureProcessedMic(),started=Date.now();
      while(voiceOn&&activeRecognizers.size&&Date.now()-started<3000)await new Promise(resolve=>setTimeout(resolve,50));
      if(!voiceOn||!track||activeRecognizers.size){finish();return null;}
      return finish;
    })();
    return finish;
  }
  async function beginDraftDictation(){
    if(draftDictation||enrollmentPcmOnly||processing||speaking||textBusy||voiceSubmitPending||window.VP3VoiceGuard?.enrolling?.())return null;
    const hold={};draftDictation=hold;clearRestart();resetPendingFinal();queuedTranscript='';
    stopRecognition('draft-dictation',true);stopBarge('draft-dictation');releaseProcessedMic('draft-dictation');releaseCapture();
    const release=()=>{if(draftDictation!==hold)return;draftDictation=null;if(voiceOn&&voiceFocused())scheduleListening(160,'draft-dictation-complete');};
    const started=Date.now();while(activeRecognizers.size&&Date.now()-started<3000&&draftDictation===hold)await new Promise(resolve=>setTimeout(resolve,30));
    if(activeRecognizers.size||draftDictation!==hold){release();return null;}
    return release;
  }
  window.VP3ConversationControls=Object.freeze({beginDraftDictation,suspendForDictation:()=>{
    if(draftDictation||processing||speaking||textBusy||voiceSubmitPending||activeRequest)return null;
    const restore=voiceOn&&!responseWindowOwned, cid=activeConversationId();
    if(voiceOn)disableVoice({persist:false});
    return ()=>{if(restore&&activeConversationId()===cid&&!document.hidden&&!voiceOn)enableVoice({persist:false,start:true});};
  },endEnrollmentSession:()=>{enrollmentPcmOnly=false;resetPendingFinal();queuedTranscript='';stopRecognition('voice-enrollment',true);if(voiceOn)scheduleListening(160,'guided-setup-complete');},beginEnrollmentCapture,responseWindow,cancelResponseWindow:finishResponseWindow,
    proactivePost,proactiveReady,proactiveBlockReason,acceptsProactivePosts:()=>autoGreet&&agentVoiceMaster,
    isProactivePostActive:()=>proactiveTurn!==null,
    isSubmittingProactiveReply:()=>voiceSubmitPending&&proactiveTurn?.phase==='answering',
    ownsProactiveReply:messageId=>proactiveTurn?.phase==='answering'&&proactiveTurn.messageId===messageId,
    isReplyCapturePending:()=>greetingResponseWindow||!voiceOn&&activeRecognizers.size>0,stop:()=>disableVoice({persist:true}),isBusy:()=>processing||speaking||textBusy||voiceSubmitPending,isEnabled:()=>voiceOn,listen:()=>enableVoice({start:true}),state:()=>({state:speaking?'speaking':processing||textBusy||voiceSubmitPending?'thinking':recognitionListening?'listening':recognitionStarting?'connecting':voiceOn&&speechRetryAt>Date.now()?(speechRetryQuiet?'connecting':'reconnecting'):'idle'})});
  // Voice decorates the canonical Chat contract; consumers still need its
  // readiness, exact Agent identity, restore, and conversation operations.
  const continuity={...ChatRuntime,isBusy:()=>processing||speaking||textBusy||voiceSubmitPending||!!activeRequest||!!turnEndTimer||!!ChatRuntime?.isBusy?.(),isVoice:()=>voiceOn,pendingVoiceSubmit:()=>voiceSubmitPending,
    hasVoicePreview:()=>currentInterimComposer()!==null,composerDraftValue:()=>currentInterimComposer()?.draft??input.value,
    participantChanged:()=>{if(processing||speaking||textBusy||activeRequest||voiceSubmitPending){if(!interruptResponse('participant-changed'))cancelActiveRequest();}},conversationId:activeConversationId,startListening,interrupt:interruptResponse};window.STONEFELLOW_CHAT_CONTINUITY=continuity;

  syncConversation(lastConversationId);syncButton();if(button.disabled){voiceOn=false;writeMode();setAgentState('error','Voice recognition is not available in this browser.');}else setAgentState('idle');renderDebug();
  window.addEventListener('storage',event=>{if(event.key===AGENT_VOICE_SYNC_KEY&&event.newValue){try{const sync=JSON.parse(event.newValue);if(sync?.enabled===false){agentVoiceMaster=false;if(voiceOn)disableVoice({persist:true});}}catch(error){}return;}if(event.key!==MODE_KEY)return;const next=event.newValue==='1'&&agentVoiceMaster;if(next===voiceOn)return;if(!next)disableVoice({persist:false});});
  window.addEventListener('stonefellow:voice-lease-lost',()=>{if(voiceOn)disableVoice({persist:false});});
  window.addEventListener('stonefellow:chat-context-changing',event=>{queuedTranscript='';disableVoice({persist:event.detail?.initialRestore!==true});});
  window.addEventListener('vp3:chat-context-ready',()=>{
    if(waitingForChat&&ChatRuntime?.isReady?.()===true&&!ChatRuntime?.isRestoring?.()){
      waitingForChat=false;if(!voiceOn)setAgentState('idle');
    }
  });
  const stopGreetingCapture=reason=>{cancelProactivePost(reason);if(greetingResponseWindow)finishResponseWindow();};
  function suspendForFocusLoss(){
    clearMicrophoneActivity();
    if(!proactiveTurn?.started||!['speaking','answering'].includes(proactiveTurn.phase))stopGreetingCapture();
    if(!voiceOn||responseWindowClosing||suspendedResponseCapture||!(speaking||processing||activeRequest||voiceSubmitPending))return;
    // A response owns its audio independently of the microphone used to request it.
    suspendedResponseCapture=true;
    bargeArmPending=false;
    clearBargeArmTimer();
    stopBarge('chat-not-focused');
    stopRecognition('chat-not-focused',true);
    releaseProcessedMic('chat-not-focused');
    releaseCapture();
  }
  function resumeAfterFocus(){
    if(!suspendedResponseCapture||!voiceOn||!voiceFocused())return;
    if(canListenForBarge()){startBarge();return;}
    if(!processing&&!activeRequest&&!voiceSubmitPending&&!releaseBlocked){
      suspendedResponseCapture=false;
      scheduleListening(POST_SPEECH_LISTEN_DELAY,'chat-focused');
    }
  }
  window.addEventListener('vp3:agent-auto-greet',event=>{
    if(event.detail?.enabled===false){autoGreet=false;stopGreetingCapture('auto_greet_off');return;}
    if(event.detail?.enabled===true&&event.detail.source==='account-menu'&&event.detail.fromStorage!==true)autoGreet=true;
  });
  window.addEventListener('vp3:participant-selection-changed',stopGreetingCapture);
  window.addEventListener('vp3:participant-task-context',cancelProactivePost);
  window.addEventListener('stonefellow:voice-lease-lost',cancelProactivePost);
  document.addEventListener('visibilitychange',()=>{if(document.hidden)suspendForFocusLoss();else resumeAfterFocus();});
  window.addEventListener('blur',suspendForFocusLoss);
  window.addEventListener('focus',resumeAfterFocus);
  window.addEventListener('vp3:chat-canvas-view-changed',()=>{if(document.getElementById('chatThread')?.dataset.view!=='chat'){
    if(!proactiveTurn?.started||!['speaking','answering'].includes(proactiveTurn.phase))stopGreetingCapture();
  }});
  input.addEventListener('input',event=>{if(event.isTrusted)stopGreetingCapture(input.value.trim()?'draft_in_composer':undefined);});
  form.addEventListener('submit',()=>{if(proactiveTurn&&proactiveTurn.phase!=='answering')cancelProactivePost();},true);
  window.addEventListener('stonefellow:agent-stop',cancelProactivePost);
  window.addEventListener('vp3:live-context-changed',()=>{if(voiceFocused()&&proactiveTurn?.phase==='speaking'&&window.VP3LiveContext?.voiceDeferral?.()?.defer)cancelProactivePost('microphone_active');});
  window.addEventListener('stonefellow:agent-voice',event=>{const enabled=event.detail?.enabled!==false;agentVoiceMaster=enabled;if(!enabled){cancelProactivePost();if(voiceOn)disableVoice({persist:true});}});
  window.addEventListener('stonefellow:agent-proactive-speech',event=>{
    const state=String(event.detail?.state||'');
    if(state==='start'){
      if(!voiceOn)return;
      if(greetingResponseWindow){stopGreetingCapture();return;}
      const message=String(event.detail?.text||'').trim();
      if(!message)return;
      stopRecognition('proactive-response',true);resetPendingFinal();
      currentSpokenText=message;lastSpokenText=message;lastSpeechEndedAt=0;
      clearVisibleSpeech();externalSpeechEpoch=++speechEpoch;activeSpeechEpoch=externalSpeechEpoch;
      replyTrace=newVoiceTrace();onSpeechStart(externalSpeechEpoch,'announcement');
      log('PROACTIVE_SPEECH_ATTACHED',{epoch:externalSpeechEpoch,chars:message.length});
      return;
    }
    if(state==='end'&&externalSpeechEpoch>0){
      const epoch=externalSpeechEpoch;externalSpeechEpoch=0;
      if(epoch===activeSpeechEpoch&&speaking)onSpeechEnd(epoch);
      log('PROACTIVE_SPEECH_RELEASED',{epoch});
    }
  });
  window.dispatchEvent(new CustomEvent('stonefellow:conversation-engine-ready',{detail:{build:BUILD,source:'agent-chat'}}));log('READY',{voiceOn,ctor:typeof SpeechRecognitionCtor,barge:'speech-recognition',echoGuard:'canonical',fastVoice:'streaming',premiumUnlock:true,pauseWindowMs:TURN_END_PAUSE_MS,lifecycle:'canonical'});

  window.addEventListener('offline',()=>{
    speechOffline=true;if(!voiceOn)return;
    stopRecognition('offline',true);stopBarge('offline');recognitionStarting=false;recognitionListening=false;
    deferSpeechReconnect(Math.max(1,recognitionFailures),'offline-event');
    if(!speaking&&!processing)scheduleListening(SPEECH_RETRY_MAX_MS,'offline-probe');
  });
  window.addEventListener('online',()=>{
    const wasOffline=speechOffline;speechOffline=navigator.onLine===false;
    if(!voiceOn||!wasOffline||speechOffline)return;
    resetSpeechRecovery();log('SR_NETWORK_RETURNED',{});
    if(canListenForBarge())startBarge();else scheduleListening(120,'network-returned');
  });
  window.addEventListener('pagehide',()=>{voiceOn=false;resetSpeechRecovery();syncButton();clearTimeout(responseWindowTimer);clearTimeout(responseCleanupTimer);externalSpeechEpoch=0;resetPendingFinal();bargeArmPending=false;clearBargeArmTimer();clearRestart();clearStartWatchdog();clearBargeRestart();clearBargeCaptureTimer();stopBarge('pagehide');bargeCapturing=false;stopRecognition('pagehide',true);releaseProcessedMic('pagehide');releaseCapture();recognition=null;recognitionStarting=false;recognitionListening=false;activeSpeechEpoch=++speechEpoch;currentSpokenText='';lastSpokenText='';lastSpeechEndedAt=0;try{premium?.stop?.();}catch(error){}try{window.speechSynthesis?.cancel();}catch(error){}cancelActiveRequest();if(window.fetch===routedFetch)window.fetch=previousFetch;delete document.body.dataset.stonefellowAgentState;},{once:true});
})();
