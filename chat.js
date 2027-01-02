(() => {
  const cfg = window.STONEFELLOW_CHAT;
  const initiativePage = {owner:Number(cfg.userId || 0),agent:Number(cfg.agentId || 0),
    binding:String(cfg.workingAttentionBinding || ''),csrf:String(cfg.csrf || ''),endpoint:String(cfg.endpoint || '')};
  // A released publication URL keeps its exact original tuple and period.
  // Normalize only a server-verified predecessor before any plan auto-open.
  (()=>{
    const target=cfg.marketingFollowthroughDestination;
    if(!target||target.ownerUserId!==initiativePage.owner||target.chatAgentId!==initiativePage.agent
      ||target.chatConversationId!==Number(cfg.initialConversationId)||target.workingAttentionBinding!==initiativePage.binding
      ||typeof target.legacyHref!=='string'||typeof target.href!=='string')return;
    try{
      const actual=new URL(location.href),old=new URL(target.legacyHref,actual.origin),next=new URL(target.href,actual.origin);
      if(old.origin!==actual.origin||next.origin!==actual.origin||old.pathname!==actual.pathname||next.pathname!==actual.pathname
        ||old.hash||next.hash||old.username||old.password||next.username||next.password
        ||[...actual.searchParams].length!==[...old.searchParams].length
        ||![...old.searchParams].every(([key,value])=>actual.searchParams.getAll(key).length===1&&actual.searchParams.get(key)===value)
        ||[...next.searchParams].length!==3||next.searchParams.get('marketing_followthrough')!==target.ref
        ||next.searchParams.get('agent')!==(target.chatAgentId===0?'system':String(target.chatAgentId))
        ||next.searchParams.get('conversation_id')!==String(target.chatConversationId))return;
      window.history.replaceState(null,'',next.pathname+next.search+actual.hash);
    }catch{}
  })();
  // Deferred tools may load after Chat has restored and normalized the URL.
  // Keep only the original destination hint; every resume still reads the server.
  const initialMediaCommandIntent=(()=>{
    const params=new URLSearchParams(location.search);
    if(params.has('marketing_publication')||params.has('marketing_period'))return null;
    if(!['marketing_plan','conversation_id','agent'].every(key=>params.getAll(key).length===1))return null;
    const positive=value=>/^[1-9]\d*$/.test(value||'')&&Number.isSafeInteger(Number(value))?Number(value):0;
    const productId=positive(params.get('marketing_plan')),cid=positive(params.get('conversation_id'));
    const value=params.get('agent'),agentId=value==='system'?0:positive(value)||-1;
    return productId&&cid&&agentId===initiativePage.agent?Object.freeze({productId,conversationId:cid,agentId}):null;
  })();
  const initialMediaResearchDestination=(()=>{
    const params=new URLSearchParams(location.search);
    if(!['media_research_run','conversation_id','agent'].every(key=>params.getAll(key).length===1))return null;
    const positive=value=>/^[1-9]\d*$/.test(value||'')&&Number.isSafeInteger(Number(value))?Number(value):0;
    const runId=positive(params.get('media_research_run')),cid=positive(params.get('conversation_id'));
    const value=params.get('agent'),agentId=value==='system'?0:positive(value)||-1;
    return runId&&cid&&agentId===initiativePage.agent&&cid===Number(cfg.initialConversationId)
      ?Object.freeze({runId,conversationId:cid,agentId}):null;
  })();
  let initialMediaResearchCancelled=false;
  function consumeMediaResearchDestinationV1() {
    initialMediaResearchCancelled=true;
    try {
      const url=new URL(location.href);
      if(!url.searchParams.has('media_research_run'))return;
      url.searchParams.delete('media_research_run');
      window.history.replaceState(null,'',url.pathname+url.search+url.hash);
    } catch (_) {}
  }
  if(initialMediaResearchDestination)window.addEventListener('stonefellow:chat-context-changing',event=>{
    if(event.detail?.initialRestore!==true)consumeMediaResearchDestinationV1();
  });
  const initialProfileAnalyticsDestination=(()=>{
    const value=cfg.profileAnalyticsDestination;
    if(!value||value.ownerUserId!==initiativePage.owner||value.chatAgentId!==initiativePage.agent
      ||!Number.isSafeInteger(value.chatConversationId)||value.chatConversationId<1
      ||value.workingAttentionBinding!==initiativePage.binding||typeof value.ref!=='string'
      ||typeof value.href!=='string')return null;
    return Object.freeze({...value});
  })();
  let initialProfileAnalyticsCancelled=false;
  function profileAnalyticsUrlMatchesV1(url) {
    const target=initialProfileAnalyticsDestination;
    return !initialProfileAnalyticsCancelled&&target&&initiativeIdentityMatchesV1()
      &&target.chatConversationId===conversationId
      &&['agent','conversation_id','profile_analytics'].every(key=>url.searchParams.getAll(key).length===1)
      &&url.searchParams.get('agent')===(target.chatAgentId===0?'system':String(target.chatAgentId))
      &&url.searchParams.get('conversation_id')===String(target.chatConversationId)
      &&url.searchParams.get('profile_analytics')===target.ref;
  }
  function cancelProfileAnalyticsDestinationV1() {
    initialProfileAnalyticsCancelled=true;
    try {
      const url=new URL(location.href);
      if(!url.searchParams.has('profile_analytics'))return;
      url.searchParams.delete('profile_analytics');url.searchParams.delete('conversation_id');
      url.searchParams.set('agent',initiativePage.agent===0?'system':String(initiativePage.agent));
      window.history.replaceState(null,'',url.pathname+url.search+url.hash);
    } catch {}
  }
  if(initialProfileAnalyticsDestination)window.addEventListener('stonefellow:chat-context-changing',event=>{
    if(event.detail?.initialRestore!==true)cancelProfileAnalyticsDestinationV1();
  });
  const initialMarketingFollowthroughDestination=(()=>{
    const value=cfg.marketingFollowthroughDestination;
    if(!value||value.ownerUserId!==initiativePage.owner||value.chatAgentId!==initiativePage.agent
      ||!Number.isSafeInteger(value.chatConversationId)||value.chatConversationId<1
      ||value.workingAttentionBinding!==initiativePage.binding||typeof value.ref!=='string'||typeof value.href!=='string')return null;
    return Object.freeze({...value});
  })();
  let initialMarketingFollowthroughCancelled=false;
  function marketingFollowthroughUrlMatchesV1(url) {
    const target=initialMarketingFollowthroughDestination;
    return !initialMarketingFollowthroughCancelled&&target&&initiativeIdentityMatchesV1()
      &&target.chatConversationId===conversationId
      &&['agent','conversation_id','marketing_followthrough'].every(key=>url.searchParams.getAll(key).length===1)
      &&url.searchParams.get('agent')===(target.chatAgentId===0?'system':String(target.chatAgentId))
      &&url.searchParams.get('conversation_id')===String(target.chatConversationId)
      &&url.searchParams.get('marketing_followthrough')===target.ref;
  }
  function cancelMarketingFollowthroughDestinationV1() {
    initialMarketingFollowthroughCancelled=true;
    try{
      const url=new URL(location.href);if(!['marketing_followthrough','marketing_publication','marketing_period'].some(key=>url.searchParams.has(key)))return;
      for(const key of ['marketing_followthrough','marketing_publication','marketing_period','marketing_plan','conversation_id'])url.searchParams.delete(key);
      url.searchParams.set('agent',initiativePage.agent===0?'system':String(initiativePage.agent));
      window.history.replaceState(null,'',url.pathname+url.search+url.hash);
    }catch{}
  }
  if(initialMarketingFollowthroughDestination)window.addEventListener('stonefellow:chat-context-changing',event=>{
    if(event.detail?.initialRestore!==true)cancelMarketingFollowthroughDestinationV1();
  });
  const thread = document.getElementById('chatThread');
  const welcome = document.getElementById('chatWelcome');
  const form = document.getElementById('chatForm');
  const composerShell = document.getElementById('chatComposerShell');
  const input = document.getElementById('chatInput');
  const send = document.getElementById('sendChatButton');
  const voiceButton = document.getElementById('chatVoiceButton');
  const voiceStatus = document.getElementById('chatVoiceStatus');
  const audioFeedbackHosts = new WeakMap();
  let gmailCaptureDraft = null;
  let gmailCaptureRestore = 0;
  const gmailCaptureMountedHostsV1 = new Map();
  const gmailCaptureReadsV1 = new Map();
  const gmailCaptureDeniedV1 = new Set();
  let gmailCaptureCleanupQueuedV1 = false;
  const gmailCaptureDraftHost = document.createElement('div');
  gmailCaptureDraftHost.dataset.gmailCaptureDraft = '';
  gmailCaptureDraftHost.hidden = true;
  if (form) form.before(gmailCaptureDraftHost);
  const connectedSiteAudioStates = new WeakMap();
  const history = document.getElementById('chatHistory');
  const newButton = document.getElementById('newChatButton');
  const playerSearch = document.getElementById('chatPlayerSearch');
  const favoriteCount = document.getElementById('chatFavoriteCount');
  const favoritesEmpty = document.getElementById('chatFavoritesEmpty');
  const savedSongsNav = document.getElementById('chatSavedSongsNav');
  const savedSongsCount = document.getElementById('chatSavedSongsCount');
  const savedSongsEmpty = document.getElementById('chatSavedSongsEmpty');
  const canvasViews = [
    ...document.querySelectorAll('[data-chat-view]')
  ];
  const viewButtons = [
    ...document.querySelectorAll('[data-chat-view-target]')
  ];
  const openSidebar = document.getElementById('openChatSidebar');
  const closeSidebar = document.getElementById('closeChatSidebar');
  const backdrop = document.getElementById('chatSidebarBackdrop');
  const notificationCount = document.getElementById('chatNotificationCount');
  const notificationUnreadLabel = document.getElementById('chatNotificationUnreadLabel');
  const createMenu = document.getElementById('chatCreateMenu');
  const createButton = document.getElementById('chatCreateButton');
  const createDropdown = document.getElementById('chatCreateDropdown');
  const createModal = document.getElementById('chatCreateModal');
  const createModalTitle = document.getElementById('chatCreateModalTitle');
  const createModalKicker = document.getElementById('chatCreateModalKicker');
  const createModalStatus = document.getElementById('chatCreateModalStatus');
  const createAdvanced = document.getElementById('chatCreateAdvanced');
  const createForms = [
    ...document.querySelectorAll('[data-chat-create-form]')
  ];
  const createTypeButtons = [
    ...document.querySelectorAll('[data-chat-create-type]')
  ];
  const notificationMenu = document.getElementById('chatNotificationMenu');
  const notificationButton = document.getElementById('chatNotificationButton');
  const notificationDropdown = document.getElementById('chatNotificationDropdown');
  const profileMenu = document.getElementById('chatProfileMenu');
  const profileButton = document.getElementById('chatProfileButton');
  const profileDropdown = document.getElementById('chatProfileDropdown');
  const nowPlaying = document.getElementById('chatNowPlaying');
  const nowPlayingCover = document.getElementById('chatNowPlayingCover');
  const nowPlayingQueue = document.getElementById('chatNowPlayingQueue');
  const nowPlayingTitle = document.getElementById('chatNowPlayingTitle');
  const nowPlayingAlbum = document.getElementById('chatNowPlayingAlbum');
  const nowPlayingPrev = document.getElementById('chatNowPlayingPrev');
  const nowPlayingToggle = document.getElementById('chatNowPlayingToggle');
  const nowPlayingNext = document.getElementById('chatNowPlayingNext');
  const nowPlayingSeek = document.getElementById('chatNowPlayingSeek');
  const nowPlayingCurrent = document.getElementById('chatNowPlayingCurrent');
  const nowPlayingDuration = document.getElementById('chatNowPlayingDuration');
  const nowPlayingVolumeButton = document.getElementById('chatNowPlayingVolumeButton');
  const nowPlayingVolumePopover = document.getElementById('chatNowPlayingVolumePopover');
  const nowPlayingVolume = document.getElementById('chatNowPlayingVolume');
  const PLAYER_VOLUME_KEY = `stonefellow:player:volume:${cfg.userId || 0}`;
  let playerVolume = 1;

  try {
    const savedVolume = localStorage.getItem(PLAYER_VOLUME_KEY);
    const storedVolume = Number(savedVolume);
    if (savedVolume !== null && savedVolume.trim() !== '' && Number.isFinite(storedVolume)) {
      playerVolume = Math.max(0, Math.min(1, storedVolume));
    }
  } catch (error) {}

  let conversationId = 0;
  let historyAuthority = 0, historyParticipant = 0;
  window.addEventListener('vp3:participant-selection-changed',() => { historyAuthority++; cancelHistorySourceReads(); });
  window.addEventListener('vp3:participant-task-context',event => {
    const participant = Math.max(0, Number(event.detail?.participant_id) || 0);
    if (participant !== historyParticipant) { historyAuthority++; cancelHistorySourceReads(); }
    historyParticipant = participant;
  });
  let lastLoadedMessageId = 0;
  const pendingAssistantMessages = new Map();
  let busy = false;
  let historyView = 0, chatRevision = 0, pendingSend = null, restoringConversation = 0, lastParticipantQuestion = null;
  let youtubeLocalTurn = null;
  let emailInstructionTurn = null;
  let initialRestorePending = true, contextReady = false;
  let composerDraftOrigin = null;
  let composerDraftRevision = 0;
  let initiativeReplyTarget = null, initiativeReplyCandidate = null, initiativeReplyFenceTimer = 0;
  let initiativeVisualRetry = null;
  const initiativePosts = new Map(), initiativeOutcomes = new Map();
  const proactiveVoicePosts = [];
  const PROACTIVE_VOICE_MAX_AGE_MS = 120000;
  const PROACTIVE_VOICE_QUEUE_LIMIT = 8;
  let proactiveVoiceTimer = 0, proactiveVoiceActive = null;
  const initiativeReplyStates = new Set(['open','discussed','deferred','queued','stale']);
  const initiativeStates = new Set(['open','discussed','queued','deferred','declined','owner_resolved','completed','stale']);
  const recoveryKey = `vp3:chat:drafts:${Number(cfg.userId || 0)}:${Number(cfg.agentId || 0)}`;
  const parkedReplyKey = recoveryKey+':parked-replies';
  const parkedReplies = new Map();
  const selectionKey = `vp3:chat:active:${Number(cfg.userId || 0)}:${Number(cfg.agentId || 0)}`;
  const slowHistoryKey = selectionKey + ':slow-open';
  const parkedReplyId = (cid,id) => cid+':'+id;
  try {
    const saved=JSON.parse(sessionStorage.getItem(parkedReplyKey)||'[]');
    if(Array.isArray(saved))for(const record of saved){
      if(record?.binding===initiativePage.binding&&Number.isSafeInteger(record.conversation_id)&&record.conversation_id>0
        &&validInitiativeReplyV1(record.reply)&&typeof record.text==='string'&&record.text.trim()&&record.text.length<=32000){
        parkedReplies.set(parkedReplyId(record.conversation_id,record.reply.message_id),record);
      }
    }
  } catch (_) {}
  function saveParkedReplies() {
    try { sessionStorage.setItem(parkedReplyKey,JSON.stringify([...parkedReplies.values()])); } catch (_) {}
  }
  function privateParkedReplies(cid) {
    if(!initiativeIdentityMatchesV1()||historyParticipant||window.VP3ParticipantContinuity?.selectedContext?.())return [];
    return [...parkedReplies.values()].filter(record=>record.conversation_id===cid);
  }
  function recoveryDrafts() {
    try {
      const value = JSON.parse(sessionStorage.getItem(recoveryKey) || '{}');
      return Object.fromEntries(Object.entries(value).filter(([id, draft]) =>
        /^\d+$/.test(id) && typeof draft?.text === 'string' && draft.text.length <= 32000 &&
        Number.isFinite(draft.at) && draft.at <= Date.now() && Date.now() - draft.at < 86400000));
    } catch (_) { return {}; }
  }
  function keepDraft(text = composerDraftValue(), id = conversationId, replyTarget = initiativeReplyTarget) {
    const canvasComposer=window.VP3CanvasComposerV1;
    if(canvasComposer?.capturesDraft?.()&&Number(id)===Number(conversationId)&&text===input.value)text=canvasComposer.chatDraftValue(id);
    if (gmailReviewActionLabel(text)) return;
    const value = recoveryDrafts();
    const target=replyTarget && replyTarget.conversation_id===Number(id) && initiativeIdentityMatchesV1() ? replyTarget : null;
    const recovery=pendingSend?.conversationId===id&&pendingSend.message===String(text).trim()
      ?pendingSend.submission:value[id]?.text===text?value[id].submission:null;
    const pendingFirstSend = id === 0 && ((pendingSend?.conversationId === 0 && pendingSend.message === text)
      || (value[0]?.pendingFirstSend === true && value[0].text === text));
    if (String(text || '').trim() || target) value[id] = {text:String(text || '').slice(0,32000), at:Date.now(),
      ...(pendingFirstSend ? {pendingFirstSend:true} : {}),
      ...(recovery ? {submission:recovery} : {}),
      ...(target ? {initiative_reply:{message_id:target.message_id,reply_ref:target.reply_ref,revision:target.revision},
        initiative_binding:initiativePage.binding,initiative_stale:target.stale===true,
        initiative_retry:target.retry_message===String(text || '').trim()} : {})};
    else delete value[id];
    try { sessionStorage.setItem(recoveryKey, JSON.stringify(Object.fromEntries(
      Object.entries(value).sort((a,b) => b[1].at-a[1].at).slice(0,8)))); } catch (_) {}
  }
  function composerDraftValue() {
    if(window.VP3CanvasComposerV1?.capturesDraft?.())return window.VP3CanvasComposerV1.chatDraftValue(conversationId);
    return window.STONEFELLOW_CHAT_CONTINUITY?.composerDraftValue?.() ?? input.value;
  }
  function restoreDraft() {
    const saved=recoveryDrafts()[conversationId];
    input.value = saved?.text || ''; autoSize();
    composerDraftOrigin = saved?.text ? {kind:'restored_draft',text:input.value} : null;
    initiativeReplyCandidate=saved?.initiative_reply ? {reply:saved.initiative_reply,binding:saved.initiative_binding,stale:saved.initiative_stale===true,retry:saved.initiative_retry===true} : null;
  }
  function rememberConversation() {
    if(contextReady)try{
      const url=new URL(location.href);
      if(!profileAnalyticsUrlMatchesV1(url)&&!marketingFollowthroughUrlMatchesV1(url)){
        let changed=false;
        if(url.searchParams.has('profile_analytics')){
          url.searchParams.delete('profile_analytics');
          url.searchParams.set('agent',initiativePage.agent===0?'system':String(initiativePage.agent));changed=true;
        }
        if(url.searchParams.has('marketing_followthrough')){
          url.searchParams.delete('marketing_followthrough');
          url.searchParams.set('agent',initiativePage.agent===0?'system':String(initiativePage.agent));changed=true;
        }
        if(url.searchParams.has('marketing_publication')||url.searchParams.has('marketing_period')){
          for(const key of ['marketing_plan','marketing_publication','marketing_period'])url.searchParams.delete(key);
          url.searchParams.set('agent',initiativePage.agent===0?'system':String(initiativePage.agent));changed=true;
        }
        if(url.searchParams.has('conversation_id')){url.searchParams.delete('conversation_id');changed=true;}
        if(changed)window.history.replaceState(null,'',url.pathname+url.search+url.hash);
      }
    }catch(_){}
  }
  function initialConversation() {
    // PHP resolves Main Feed and authorized links. A tab can recover an
    // unsent first turn only when it has no saved feed or explicit destination.
    if (!cfg.mainFeedDestination && !cfg.mainFeedConversationId &&
        !new URLSearchParams(location.search).has('conversation_id') && recoveryDrafts()[0]?.pendingFirstSend === true) return 0;
    return Number(cfg.initialConversationId || 0);
  }
  function showStop() {
    let button=document.getElementById('chatStopButton');
    if(!button){button=document.createElement('button');button.id='chatStopButton';button.type='button';button.textContent='■';button.setAttribute('aria-label','Stop response');form.appendChild(button);button.addEventListener('click',()=>{
      const request=pendingSend;if(!request)return;
      request.stopReason='user_stop';
      leaveChat({preserveInitiativeReply:true});
      if(request.parkedReply&&showParkedReplyAfterSend(request)){
        showChatTurnNotice('Response stopped. Your reply is saved with the original Agent update.');
      }else{
        if(!input.value&&!gmailReviewActionLabel(request.message))input.value=request.message;
        autoSize();keepDraft(input.value,request.conversationId);
        showChatTurnNotice('Response stopped.');
      }
    });}
    button.hidden=!pendingSend;
  }
  function recoveryStatus(message = '') {
    let host = document.getElementById('chatRecoveryStatus');
    if (!host && !message) return;
    if (!host) {
      host = document.createElement('div'); host.id = 'chatRecoveryStatus'; host.setAttribute('role','status');
      (document.getElementById('chatComposerShell') || form.parentElement).appendChild(host);
    }
    host.hidden = !message; host.textContent = message;
  }
  function showChatTurnNotice(message = '', {preserveRecovery = false} = {}) {
    thread.querySelector('[data-chat-turn-notice]')?.remove();
    if (!message) return;
    if (!preserveRecovery) recoveryStatus();
    if (welcome) welcome.hidden = true;
    // Give local feedback the Chat layout without exposing it as an Agent result.
    const element = messageElement('chat-turn-notice', '');
    element.dataset.chatTurnNotice = '';
    element.querySelector('.message-avatar').setAttribute('aria-hidden', 'true');
    const body = element.querySelector('.message-text');
    body.setAttribute('role', 'status');
    thread.insertBefore(element, thread.querySelector(':scope > .chat-listening-continuation'));
    body.textContent = message;
    thread.scrollTop = thread.scrollHeight;
  }
  function leaveChat(options={}) {
    lastParticipantQuestion=null;
    initiativeVisualRetry=null;
    pendingAssistantMessages.clear();
    if (!initialRestorePending&&!pendingSend?.parkedReply) keepDraft(pendingSend?.message ?? composerDraftValue(), pendingSend?.conversationId ?? conversationId);
    if(!options.preserveInitiativeReply){
      clearInitiativeReplyV1();initiativeReplyCandidate=null;initiativePosts.clear();scheduleYoutubeCheckIn();initiativeOutcomes.clear();
      thread.querySelectorAll('[data-parked-initiative-reply]').forEach(node=>node.remove());
      clearConnectedSitePlayback();
    }
    chatRevision++;
    historyView++;
    conversationHistoryRead?.abort();
    conversationHistoryRead = null;
    cancelHistorySourceReads();
    earlierHistoryRead?.abort();earlierHistoryRead=null;historyPaging=null;historyPager?.remove();historyPager=null;historyNewerPager?.remove();historyNewerPager=null;historyFocusUnread=false;
    conversationMessageSync?.controller.abort();
    cancelYoutubeLocalTurn();
    cancelEmailInstructionTurnV1();
    if (pendingSend) { clearTimeout(pendingSend.timer); pendingSend.controller.abort(); pendingSend.typing?.remove(); pendingSend = null; busy = false; send.disabled = false; input.disabled=false; showStop(); }
    window.dispatchEvent(new CustomEvent('stonefellow:chat-context-changing',{detail:{
      preserveTranscriptSource:options.preserveInitiativeReply===true,initialRestore:options.initialRestore===true,
      newChat:options.newChat===true
    }}));
    recoveryStatus();
    showChatTurnNotice();
  }
  function clearPrivateYoutubeHistory() {
    cancelYoutubeLocalTurn();
    thread.querySelectorAll('[data-vp3-youtube-private]').forEach(row => row.remove());
  }
  window.addEventListener('vp3:participant-selection-changed',()=>{
    cancelEmailInstructionTurnV1();
    showChatTurnNotice();
    clearPrivateYoutubeHistory();
    clearConnectedSitePlayback(thread,false);
    renderParkedInitiativeRepliesV1();
  });
  window.addEventListener('vp3:participant-task-context',()=>{
    cancelEmailInstructionTurnV1();
    showChatTurnNotice();
    clearPrivateYoutubeHistory();
    clearConnectedSitePlayback(thread,false);
    renderParkedInitiativeRepliesV1();
    if(initiativeReplyTarget){clearInitiativeReplyV1();keepDraft();recoveryStatus('The participant changed. Choose the Agent update again before replying.');}
    if(!pendingSend)return;
    const request=pendingSend;if(!request.parkedReply)keepDraft(request.message,request.conversationId);chatRevision++;
    clearTimeout(request.timer);request.controller.abort();request.typing?.remove();pendingSend=null;busy=false;send.disabled=false;input.disabled=false;showStop();
    showChatTurnNotice('Participant changed. Previous response stopped.');
  });
  function clearPrivateRecovery() {
    leaveChat();
    historyListRequest?.abort();
    parkedReplies.clear();
    try { sessionStorage.removeItem(slowHistoryKey);sessionStorage.removeItem(recoveryKey);sessionStorage.removeItem(parkedReplyKey);localStorage.removeItem(selectionKey); } catch (_) {}
    conversationId = 0; contextReady=false; input.value = ''; thread.querySelectorAll('.message').forEach(node => node.remove());
    history.replaceChildren(); recoveryStatus('Sign in again to continue.');
  }
  // The displayed conversation owns edits until a history load commits its new
  // selection. Persist them even while loading; Send remains gated separately.
  input.addEventListener('input', event => { composerDraftRevision++;
    if(window.VP3CanvasComposerV1?.capturesDraft?.()){autoSize();return;}
    if (!busy && initialRestorePending && event.isTrusted) keepDraft(input.value,0,null);
    if (!busy && !initialRestorePending) {
    const draft=event.isTrusted ? input.value : composerDraftValue();
    if(event.isTrusted)composerDraftOrigin=draft.trim()?{kind:'typed_draft',text:draft}:null;
    else if(composerDraftOrigin?.text!==draft)composerDraftOrigin=null;
    if(draft!==input.value)return; // A listening preview has not changed the draft.
    if(initiativeVisualRetry&&initiativeVisualRetry.message!==input.value.trim())initiativeVisualRetry=null;
    if(initiativeReplyTarget?.retry_message&&initiativeReplyTarget.retry_message!==input.value.trim()){
      delete initiativeReplyTarget.retry_message;
      if(initiativePosts.get(initiativeReplyTarget.message_id)?.revision!==initiativeReplyTarget.revision)initiativeReplyTarget.stale=true;
      renderInitiativeReplyV1();
    }
    keepDraft(input.value); if(contextReady)recoveryStatus();
  } });
  window.addEventListener('pagehide', () => {
    if (!initialRestorePending&&!pendingSend?.parkedReply) keepDraft(pendingSend?.message ?? composerDraftValue(), pendingSend?.conversationId ?? conversationId);
    pendingSend?.controller.abort();
  });
  // Run before planner interception so offline/restoring turns cannot dispatch tools.
  document.addEventListener('submit', event => {
    if (event.target !== form || (contextReady && !initialRestorePending && !restoringConversation && navigator.onLine !== false)) return;
    event.preventDefault(); event.stopImmediatePropagation();
    if(navigator.onLine===false&&parkCurrentProactiveReplyV1()){
      window.dispatchEvent(new CustomEvent('stonefellow:chat-context-changing',{detail:{preserveTranscriptSource:true}}));
      showChatTurnNotice('You are offline. Your reply is saved with the original Agent update.');
      return;
    }
    if (!initialRestorePending && !restoringConversation) keepDraft();
    window.dispatchEvent(new CustomEvent('stonefellow:chat-context-changing',{detail:{preserveTranscriptSource:true}}));
    if(!contextReady&&document.querySelector('[data-chat-history-retry]'))return;
    recoveryStatus(!contextReady ? 'Open a conversation or start a new chat before sending.' : navigator.onLine === false ? 'You are offline. Your message is kept.' : 'Restoring your conversation. Your message is kept.');
  }, true);
  let voiceMode = false;
  let voiceRecognition = null;
  let voiceListening = false;
  let voiceSpeaking = false;
  let voiceSpeechResolve = null;
  let voiceBargeStream = null;
  let voiceBargeContext = null;
  let voiceBargeSource = null;
  let voiceBargeAnalyser = null;
  let voiceBargeTimer = null;
  let voiceBargeHits = 0;
  const SpeechRecognitionCtor = window.SpeechRecognition || window.webkitSpeechRecognition || null;
  let activityRequest = null;
  let activityWakePending = false;
  let activityTimer = null;
  let activityCursor = 0;
  let pendingConversationSync = 0;
  let conversationMessageSync = null;
  let historyListRequest = null;
  let conversationHistoryRead = null;
  const historySourceReads=new Set();
  const backgroundHistoryQueue=[];
  let backgroundHistoryActive=0;
  function cancelHistorySourceReads(){
    for(const read of historySourceReads)read.abort();
    historySourceReads.clear();
    for(const resume of backgroundHistoryQueue.splice(0))resume(false);
  }
  window.addEventListener('pagehide',cancelHistorySourceReads);
  // Only automatic card checks and recent-page reads share these two slots.
  // Opening Chat, manual paging and Send never wait for a background slot.
  async function backgroundHistoryRead(payload,control,current,ms){
    if(backgroundHistoryActive>=2){
      if(!await new Promise(resolve=>backgroundHistoryQueue.push(resolve)))return null;
    }else backgroundHistoryActive++;
    let timeout;
    try{
      if(control.signal.aborted||!current())return null;
      timeout=setTimeout(()=>control.abort(),ms);
      return await readChat(payload,control.signal);
    }finally{
      clearTimeout(timeout);
      const resume=backgroundHistoryQueue.shift();
      if(resume)resume(true); // Transfer the slot before the next callback runs.
      else backgroundHistoryActive--;
    }
  }
  let earlierHistoryRead=null,historyPaging=null,historyPager=null,historyNewerPager=null,historyFocusUnread=false;
  let canvasMessageStatus = null;
  let canvasActivityStatus = null;
  let canvasFallback = null;
  const audioState = new WeakMap();
  const mediaOfferAudioActions = new WeakMap();
  let activeAudio = null;

  function closeNav() {
    document.body.classList.remove('chat-nav-open');
  }

  const createTypeLabels = {
    track:{
      kicker:'Music',
      title:'Add Track'
    },
    album:{
      kicker:'Music Collection',
      title:'Add Album'
    },
    playlist:{
      kicker:'Your Library',
      title:'Add Playlist'
    },
    event:{
      kicker:'Live',
      title:'Add Event'
    },
    knowledge:{
      kicker:'Agent Knowledge',
      title:'Add Knowledge'
    },
    user:{
      kicker:'Account',
      title:'Add User'
    },
    merch:{
      kicker:'Store',
      title:'Add Merch'
    },
    post:{
      kicker:'Artist Updates',
      title:'Add Post'
    },
    photo:{
      kicker:'Visual Library',
      title:'Add Photo'
    }
  };

  function setCreateModalStatus(
    message = '',
    state = ''
  ) {
    if (!createModalStatus) {
      return;
    }

    createModalStatus.hidden =
      message === '';
    createModalStatus.textContent =
      message;
    createModalStatus.dataset.state =
      state;
  }

  function closeCreateModal() {
    if (!createModal) {
      return;
    }

    createModal.hidden = true;
    createModal.setAttribute(
      'aria-hidden',
      'true'
    );
    document.body.classList.remove(
      'chat-create-modal-open'
    );
    setCreateModalStatus();
  }

  function openCreateModal(
    type,
    adminUrl = ''
  ) {
    if (!createModal) {
      return;
    }

    const cleanType =
      String(type || '');
    const form =
      createForms.find(
        item =>
          item.dataset
            .chatCreateForm ===
          cleanType
      );

    if (!form) {
      if (adminUrl) {
        window.location.href =
          adminUrl;
      }
      return;
    }

    closeTopMenus();

    createForms.forEach(item => {
      item.hidden =
        item !== form;
    });

    const labels =
      createTypeLabels[
        cleanType
      ] || {
        kicker:'Create',
        title:'Add Content'
      };

    if (createModalKicker) {
      createModalKicker.textContent =
        labels.kicker;
    }

    if (createModalTitle) {
      createModalTitle.textContent =
        labels.title;
    }

    if (createAdvanced) {
      createAdvanced.href =
        adminUrl || '#';
      createAdvanced.textContent =
        'Full Editor ↗';
      createAdvanced.hidden =
        !adminUrl;
    }

    setCreateModalStatus();

    createModal.hidden = false;
    createModal.setAttribute(
      'aria-hidden',
      'false'
    );
    document.body.classList.add(
      'chat-create-modal-open'
    );

    window.setTimeout(
      () => {
        form.querySelector(
          'input:not([type="hidden"]), textarea, select'
        )?.focus();
      },
      30
    );
  }

  async function submitCreateForm(
    form
  ) {
    if (form.dataset.submitting === '1') return;
    if (form.dataset.chatCreateForm === 'track') {
      if (!window.VP3MusicMetadataFormV1?.prepare(form)) {
        setCreateModalStatus('Choose an authorized Music Workspace and load its song details before saving.', 'error');
        createModalStatus?.focus();
        return;
      }
    }
    form.dataset.submitting = '1';
    const submit =
      form.querySelector(
        'button[type="submit"]'
      );
    const originalText =
      submit?.textContent || 'Save';

    if (submit) {
      submit.disabled = true;
      submit.textContent =
        'Saving…';
    }

    setCreateModalStatus(
      'Saving…',
      'working'
    );

    try {
      const response =
        await fetch(
          cfg.createEndpoint,
          {
            method:'POST',
            credentials:'same-origin',
            body:new FormData(form)
          }
        );

      const data =
        await response.json()
          .catch(
            () => ({
              ok:false,
              message:
                'Invalid server response.'
            })
          );

      if (
        !response.ok ||
        !data.ok
      ) {
        throw new Error(
          data.message ||
          data.error ||
          'Could not create content.'
        );
      }

      setCreateModalStatus(
        data.message ||
        'Created.',
        'success'
      );

      form.reset();
      if (form.dataset.chatCreateForm === 'track') window.VP3MusicMetadataFormV1?.resetAfterSuccess(form);

      const type =
        String(
          data.type ||
          form.dataset.chatCreateForm ||
          ''
        );

      if (
        data.open_url &&
        createAdvanced
      ) {
        createAdvanced.href =
          String(data.open_url);
        createAdvanced.textContent =
          type === 'track'
            ? 'Edit song details ↗'
            : type === 'album'
              ? 'Edit Album / Tracks ↗'
              : 'Open ↗';
        createAdvanced.hidden = false;
      }

      const refreshView =
        String(
          data.refresh_view ||
          (
            type === 'event'
              ? 'shows'
              : type === 'photo'
                ? 'photos'
                : type === 'merch'
                  ? 'merch'
                  : ''
          )
        );

      if (refreshView) {
        window.setTimeout(
          () => {
            const url =
              new URL(
                window.location.href
              );

            url.searchParams.set(
              'view',
              refreshView
            );

            window.location.href =
              url.toString();
          },
          650
        );
      }
    } catch (error) {
      setCreateModalStatus(
        error instanceof Error
          ? error.message
          : 'Could not create content.',
        'error'
      );
      createModalStatus?.focus();
    } finally {
      delete form.dataset.submitting;
      if (submit) {
        submit.disabled = form.dataset.chatCreateForm === 'track' && !!window.VP3MusicMetadataFormV1?.isBlocked(form);
        submit.textContent =
          originalText;
      }
    }
  }

  function closeCreateDropdown() {
    if (
      !createButton ||
      !createDropdown
    ) {
      return;
    }

    createDropdown.hidden = true;
    createButton.setAttribute(
      'aria-expanded',
      'false'
    );
  }

  function closeNotificationDropdown() {
    if (!notificationButton || !notificationDropdown) {
      return;
    }

    notificationDropdown.hidden = true;
    notificationButton.setAttribute(
      'aria-expanded',
      'false'
    );
  }

  function closeProfileDropdown() {
    if (!profileButton || !profileDropdown) {
      return;
    }

    profileDropdown.hidden = true;
    profileButton.setAttribute(
      'aria-expanded',
      'false'
    );
  }

  function closeTopMenus() {
    closeCreateDropdown();
    closeNotificationDropdown();
    closeProfileDropdown();
  }

  function setChatCanvasView(
    view,
    options = {}
  ) {
    const target =
      String(view || 'chat');
    const isChat =
      target === 'chat';

    thread.dataset.view =
      target;
    window.dispatchEvent(new Event('vp3:chat-canvas-view-changed'));

    canvasViews.forEach(section => {
      section.hidden =
        section.dataset.chatView !==
        target;
    });

    if (composerShell) {
      composerShell.hidden = false;
    }

    viewButtons.forEach(button => {
      button.classList.toggle(
        'active',
        button.dataset.chatViewTarget ===
          target &&
        (
          target !== 'chat' ||
          options.newChat === true
        )
      );
    });

    if (!isChat) {
      closeTopMenus();
    }

    closeNav();
  }

  function beginNewChat() {
    leaveChat({newChat:true});
    conversationId = 0; contextReady=true;
    rememberConversation(); restoreDraft();
    lastLoadedMessageId = 0;

    thread.querySelectorAll(
      '.message'
    ).forEach(el => el.remove());

    if (welcome) {
      welcome.hidden = false;
    }

    document.querySelectorAll(
      '.chat-history-item'
    ).forEach(button => {
      button.classList.remove(
        'active'
      );
    });

    setChatCanvasView(
      'chat',
      {
        newChat:true
      }
    );

    input.focus();
  }

  if (openSidebar) {
    openSidebar.addEventListener('click', () => document.body.classList.add('chat-nav-open'));
  }
  if (closeSidebar) closeSidebar.addEventListener('click', closeNav);
  if (backdrop) backdrop.addEventListener('click', closeNav);

  viewButtons.forEach(button => {
    if (button === newButton) {
      return;
    }

    button.addEventListener(
      'click',
      () => {
        setChatCanvasView(
          button.dataset
            .chatViewTarget ||
          'chat'
        );
      }
    );
  });

  createTypeButtons.forEach(button => {
    button.addEventListener(
      'click',
      event => {
        event.preventDefault();
        event.stopPropagation();

        openCreateModal(
          button.dataset
            .chatCreateType,
          button.dataset
            .chatCreateAdminUrl ||
          ''
        );
      }
    );
  });

  document.querySelectorAll(
    '[data-close-chat-create]'
  ).forEach(button => {
    button.addEventListener(
      'click',
      closeCreateModal
    );
  });

  createForms.forEach(form => {
    form.addEventListener(
      'submit',
      event => {
        event.preventDefault();
        submitCreateForm(form);
      }
    );
  });

  createButton?.addEventListener(
    'click',
    event => {
      event.stopPropagation();
      closeNotificationDropdown();
      closeProfileDropdown();

      const opening =
        createDropdown?.hidden !== false;

      if (createDropdown) {
        createDropdown.hidden =
          !opening;
      }

      createButton.setAttribute(
        'aria-expanded',
        opening ? 'true' : 'false'
      );
    }
  );

  createDropdown?.addEventListener(
    'click',
    event => {
      event.stopPropagation();
    }
  );

  notificationButton?.addEventListener(
    'click',
    event => {
      event.stopPropagation();
      closeCreateDropdown();
      closeProfileDropdown();

      const opening =
        notificationDropdown?.hidden !== false;

      if (notificationDropdown) {
        notificationDropdown.hidden =
          !opening;
      }

      notificationButton.setAttribute(
        'aria-expanded',
        opening ? 'true' : 'false'
      );
    }
  );

  profileButton?.addEventListener(
    'click',
    event => {
      event.stopPropagation();
      closeCreateDropdown();
      closeNotificationDropdown();

      const opening =
        profileDropdown?.hidden !== false;

      if (profileDropdown) {
        profileDropdown.hidden =
          !opening;
      }

      profileButton.setAttribute(
        'aria-expanded',
        opening ? 'true' : 'false'
      );
    }
  );

  notificationDropdown?.addEventListener(
    'click',
    event => {
      event.stopPropagation();
    }
  );

  profileDropdown?.addEventListener(
    'click',
    event => {
      event.stopPropagation();
    }
  );

  document.addEventListener(
    'click',
    event => {
      if (
        createMenu &&
        !createMenu.contains(
          event.target
        )
      ) {
        closeCreateDropdown();
      }

      if (
        notificationMenu &&
        !notificationMenu.contains(
          event.target
        )
      ) {
        closeNotificationDropdown();
      }

      if (
        profileMenu &&
        !profileMenu.contains(
          event.target
        )
      ) {
        closeProfileDropdown();
      }
    }
  );

  // Keep one diagnostic turn from routing through rendering. Never send a
  // trace ID, message, filename or participant selection to the collector.
  function openTurnTrace(kind,existing){
    try{
      const sink=window.VP3ConversationTrace;
      if(!sink||sink.enabled?.()===false)return null;
      const id=existing??(kind==='voice'?window.VP3VoiceTurnTrace?.():null)??sink.begin(kind);
      if(id==null)return null;
      return {
        id,stage:'prepare',
        event(name,fields={}){try{sink.emit(name,fields,id);}catch(_){}},
        headers(response){try{sink.headers?.(response,id);}catch(_){}},
        server(data){try{if(data?.conversation_trace_v1)sink.server?.(data.conversation_trace_v1,id);}catch(_){}}
      };
    }catch(_){return null;}
  }
  function traceFailure(error,stage){
    const status=Number(error?.status);
    const reason=error?.name==='AbortError'?'timeout':status===429?'rate_limit':
      [401,403,419].includes(status)?'access':status>=500?'server':
      status>=400?'rejected':stage==='request'?'network':stage==='decode'?'invalid_response':stage;
    return {stage,reason,...(status>=100&&status<=599?{status}:{})};
  }

  async function api(payload, signal, turn, trace) {
    const headers = {'Content-Type':'application/json'};
    if (cfg.workingAttentionBinding) headers['X-VP3-Working-Attention'] = cfg.workingAttentionBinding;
    const options = {
      method: 'POST',
      ...(['load','send','new','messages_after'].includes(payload.action)?{priority:'high'}:{}),
      headers,
      credentials: 'same-origin',
      signal,
      body: JSON.stringify({...payload, csrf_token: cfg.csrf})
    };
    if(trace&&payload.action==='send'){
      headers['X-VP3-Conversation-Trace']='1';
      trace.stage='request';trace.event('request.start');
    }
    const opening=payload.start_main_feed&&signal?window.VP3TakeOpeningFeed?.(cfg,options):null;
    turn?.('request');
    const response=await (opening||fetch(cfg.endpoint,options));
    turn?.('response');
    if(trace){
      trace.stage='decode';trace.headers(response);
    }
    signal?.throwIfAborted();
    if(payload.action==='load'&&!payload.before_message_id&&!payload.after_message_id&&signal===conversationHistoryRead?.signal)window.VP3ChatConnectionDiagnosticsV1?.historyLoad({state:'loading',phase:'response',conversationId:Number(payload.conversation_id),status:response.status});

    let data;
    if (payload.action === 'load' && response.ok) {
      const failure = code => Object.assign(new Error('Invalid history response.'), {status:response.status, code});
      let body;
      try { body = await response.text(); }
      catch (error) {
        signal?.throwIfAborted();
        throw failure('history_body_read');
      }
      signal?.throwIfAborted();
      if (!body.trim()) throw failure('history_empty');
      if (body.trimStart().startsWith('<')) throw failure('history_markup');
      try { data = JSON.parse(body); }
      catch { throw failure('history_json'); }
      if (!data || typeof data !== 'object' || Array.isArray(data) || typeof data.ok !== 'boolean') {
        throw failure('invalid_history_response');
      }
    } else {
      data = await response.json().catch(() => ({ok:false, error:'Invalid server response.'}));
    }
    signal?.throwIfAborted();
    turn?.('decoded');
    trace?.server(data);

    if (!response.ok || !data.ok) {
      const error = new Error(data.error || 'Request failed.');
      error.status = response.status;
      if (payload.action === 'load' && response.ok) error.code = 'history_rejected';
      error.followthroughReason = data.followthrough_reason;
      if (response.status === 401) clearPrivateRecovery();
      throw error;
    }

    return data;
  }

  async function readChat(payload, signal) {
    signal.throwIfAborted();
    let abort;
    const cancelled = new Promise((_, reject) => {
      abort = () => reject(signal.reason);
      signal.addEventListener('abort', abort, {once:true});
    });
    try {
      const result = await Promise.race([api(payload, signal), cancelled]);
      signal.throwIfAborted();
      return result;
    } finally {
      signal.removeEventListener('abort', abort);
    }
  }

  function writeActivityCursor(value) {
    activityCursor = Math.max(
      activityCursor,
      Number(value || 0)
    );
  }

  function updateNotificationBadge(count) {
    if (!notificationCount) return;

    const clean = Math.max(
      0,
      Number(count || 0)
    );

    notificationCount.hidden =
      clean < 1;
    notificationCount.textContent =
      clean > 99
        ? '99+'
        : String(clean);

    if (notificationUnreadLabel) {
      notificationUnreadLabel.textContent =
        `${clean} unread`;
    }
  }

  function activityTypeLabel(type) {
    if (type === 'agent_supervisor_listen') {
      return 'Listening';
    }

    if (
      type === 'agent_track_share' ||
      type === 'producer_track_share'
    ) {
      return 'Producer';
    }

    if (type === 'stem_region_note' || type === 'production_note' || type === 'stem_work_update') {
      return 'Production Note';
    }

    if (
      type === 'new_track_release' ||
      type === 'new_album_release'
    ) {
      return 'New Release';
    }

    if (type === 'show_reminder') {
      return 'Show Reminder';
    }

    if (type === 'artist_post') {
      return 'Stonefellow Update';
    }

    return 'Update';
  }

  function phoneReplyCurrentV1(data) {
    const scope=data?.phone_tracking_context;
    return scope && pendingSend && pendingSend.revision===chatRevision && pendingSend.historyAuthority===historyAuthority
      && pendingSend.conversationId===conversationId && initiativeIdentityMatchesV1()
      && !historyParticipant && !window.VP3ParticipantContinuity?.selectedContext?.()
      && scope.owner_user_id===initiativePage.owner && scope.agent_id===initiativePage.agent
      && scope.conversation_id===data.conversation_id && (conversationId===0 || conversationId===scope.conversation_id);
  }

  // Every Agent view shares this conversation's saved feed. Keep it live behind
  // tools and overlays without changing their view, focus or unsaved work.
  function conversationFeedActiveV1() {
    return thread.isConnected;
  }

  function phoneChatForegroundV1(cid) {
    return cid>0 && cid===conversationId && initiativeIdentityMatchesV1() && conversationFeedActiveV1()
      && !historyParticipant && !window.VP3ParticipantContinuity?.selectedContext?.()
      && document.visibilityState==='visible' && document.hasFocus?.()===true;
  }

  function presentPhoneUpdatesV1(data, cid, revision) {
    const current=()=>phoneChatForegroundV1(cid) && revision===chatRevision && data.conversation_id===cid
      && window.VP3ConversationControls?.acceptsProactivePosts?.()===true;
    if (!current() || !Array.isArray(data.phone_updates)) return;
    for (const update of data.phone_updates) {
      if (update?.owner_user_id!==initiativePage.owner || update.agent_id!==initiativePage.agent
        || update.conversation_id!==cid || !Number.isSafeInteger(update.message_id) || update.message_id<1
        || typeof update.speech!=='string') continue;
      window.STONEFELLOW_NOTIFICATION_CENTER?.announceWhen?.(update.speech,current,{autoReply:false});
    }
  }

  const hostingActivity=window.VP3HostingChatV1?.({
    scope:()=>contextReady&&!initialRestorePending&&!restoringConversation&&!historyParticipant&&conversationFeedActiveV1()
      &&!window.VP3ParticipantContinuity?.selectedContext?.()&&!window.VP3PageLeavingV1?.()
      ?{owner:Number(cfg.userId),agent:Number(cfg.agentId||0),conversation:conversationId,csrf_token:cfg.csrf,revision:chatRevision}:null,
    thread, append:(message,caption)=>{
      const el=addMessage('assistant',caption||'Stoneward music activity · Media & Entertainment');
      bindStoredMessagePa3(el,message,null,'assistant');return el;
    }
  });
  // Cards use a separate optional read. Wait until the first paint and
  // static assets finish so the request cannot queue ahead of Chat history.
  let hostingDeferred=false;
  function refreshHostingWhenReady(){
    if(!hostingActivity||hostingDeferred)return;
    if(document.readyState==='complete'){hostingActivity.refresh();return;}
    hostingDeferred=true;
    const release=()=>{
      if(!hostingDeferred)return;
      hostingDeferred=false;
      window.removeEventListener('load',release);
      clearTimeout(deadline);
      if(!document.hidden&&!window.VP3PageLeavingV1?.())hostingActivity.refresh();
    };
    const deadline=setTimeout(release,6000);
    window.addEventListener('load',release,{once:true});
  }
  async function pollAgentActivity(force = false) {
    refreshHostingWhenReady();
    if (window.VP3PageLeavingV1?.() || initialRestorePending || navigator.onLine === false || (document.hidden && !force)) return;
    if (activityRequest) {
      if (force && activityRequest.signal.aborted) activityWakePending = true;
      return;
    }

    const controller = new AbortController();
    activityRequest = controller;
    const timeout = window.setTimeout(() => controller.abort(new DOMException('Chat activity timed out.', 'TimeoutError')), 15000);
    const activeConversationId = contextReady && !initialRestorePending && !restoringConversation
      && conversationFeedActiveV1() ? conversationId : 0;
    const activityChatRevision=chatRevision;
    const page=historyPaging, authority=historyAuthority;
    if(activeConversationId>0&&page?.retryTailAt>0&&page.retryTailAt<=Date.now()&&!busy&&!earlierHistoryRead
      &&!historyParticipant&&!document.hidden&&!window.VP3ParticipantContinuity?.selectedContext?.()){
      page.retryTailAt=0;
      void loadMainFeedTail(page,()=>activityChatRevision===chatRevision&&authority===historyAuthority
        &&!historyParticipant&&!window.VP3ParticipantContinuity?.selectedContext?.(),2);
    }
    let activityRead=false;
    // A delayed optional poll must not park every specialist's saved posts
    // behind phone, reminder, playback or follow-through work.
    const readSavedPosts=()=>{
      if(!activityRead&&!window.VP3PageLeavingV1?.()&&navigator.onLine!==false
        &&activeConversationId>0&&activeConversationId===conversationId&&activityChatRevision===chatRevision
        &&initiativeIdentityMatchesV1()&&!historyParticipant&&!window.VP3ParticipantContinuity?.selectedContext?.()
        &&!busy&&!document.hidden&&conversationFeedActiveV1()
        &&(!canvasFallback||canvasFallback.revision!==chatRevision||Date.now()-canvasFallback.at>=6000)){
        canvasFallback={revision:chatRevision,at:Date.now()};
        void syncConversationMessagesV101(activeConversationId)?.catch(()=>{});
      }
    };
    const historyFallback=window.setTimeout(readSavedPosts,1600);

    try {
      const coordinationRefresh=[];
      const selectedInitiativePost=initiativePosts.get(initiativeReplyTarget?.message_id);
      const initiativeMessageIds=activeConversationId>0&&initiativeIdentityMatchesV1()
        ? [...new Set([selectedInitiativePost?.element.isConnected&&selectedInitiativePost.conversation_id===activeConversationId?selectedInitiativePost.message_id:0,...Array.from(initiativePosts.values()).reverse()
          .filter(post=>post.conversation_id===activeConversationId&&post.element.isConnected
            &&(post.coordination||initiativeReplyStates.has(post.state)||post.unavailable)).map(post=>post.message_id)])]
          .filter(id=>Number.isSafeInteger(id)&&id>0).slice(0,12) : [];
      const data = await readChat({
        action:'activity',
        ...(phoneChatForegroundV1(activeConversationId) ? {phone_updates:true} : {}),
        after_id:activityCursor,
        conversation_id:activeConversationId,
        ...(initiativeMessageIds.length?{initiative_message_ids:initiativeMessageIds}:{}),
        agent_context:{user_agent_id:Number(cfg.agentId || 0)}
      }, controller.signal);
      activityRead=true;
      if (Array.isArray(data.phone_updates) && data.phone_updates.length) {
        presentPhoneUpdatesV1(data,activeConversationId,activityChatRevision);
      }
      if(activityChatRevision===chatRevision&&activeConversationId>0&&activeConversationId===conversationId
        &&Number(data.conversation_id||0)===conversationId&&Number.isSafeInteger(data.latest_message_id)&&data.latest_message_id>=0){
        const changed=canvasActivityStatus?.revision!==chatRevision||canvasActivityStatus.knownLatestMessageId!==data.latest_message_id;
        canvasActivityStatus={revision:chatRevision,conversationId,knownLatestMessageId:data.latest_message_id};
        if(changed)window.dispatchEvent(new Event('vp3:chat-canvas-status-changed'));
      }
      if(activityChatRevision===chatRevision&&activeConversationId===conversationId&&Number(data.conversation_id||0)===conversationId&&initiativeIdentityMatchesV1()
        &&Array.isArray(data.initiative_updates)&&data.initiative_updates.length<=12){
        let engagementChanged = false;
        for(const update of data.initiative_updates){
          if(!update||!initiativeMessageIds.includes(update.message_id))continue;
          const post=initiativePosts.get(update.message_id);if(!post)continue;
          const priorState = post.state, priorRevision = post.revision, priorAvailability = post.unavailable;
          if(update.available===false){
            if(post.coordination&&update.coordination_source_unavailable===true)hideCoordinationPostV1(post);
            post.unavailable=true;renderInitiativePostV1(post);
            if(initiativeReplyTarget?.message_id===post.message_id&&!initiativeReplyTarget.unavailable){
              initiativeReplyTarget.unavailable=true;renderInitiativeReplyV1();
            }
          }else if(update.available===true&&applyInitiativeFollowthroughV1(update.initiative_followthrough,true)){
            post.unavailable=false;post.recoverable=update.recoverable===true;
            post.child_execution_state=['failed','cancelled'].includes(update.child_execution_state)?update.child_execution_state:'';renderInitiativePostV1(post);
            if(update.stoneward_played===true&&markStonewardOfferPlayed(update.message_id))engagementChanged=true;
            if(post.coordinationRedacted){
              coordinationRefresh.push(post.message_id);
              for(const reply of thread.querySelectorAll('[data-coordination-reply-origin="'+post.message_id+'"]')){
                const id=Number(reply.dataset.chatMessageId);
                if(Number.isSafeInteger(id)&&id>0)coordinationRefresh.push(id);
              }
            }
            if(initiativeReplyTarget?.message_id===post.message_id&&initiativeReplyTarget.unavailable){
              initiativeReplyTarget.unavailable=false;renderInitiativeReplyV1();
            }
          }
          engagementChanged ||= post.state !== priorState || post.revision !== priorRevision || post.unavailable !== priorAvailability;
        }
        if (engagementChanged) window.dispatchEvent(new Event('vp3:initiative-reply-updated'));
      }

      const hasPendingAssistant=pendingAssistantMessageIds().length>0;
      if(activeConversationId>0&&activeConversationId===conversationId&&Number(data.conversation_id||0)===conversationId
        &&(Number(data.latest_message_id||0)>lastLoadedMessageId||hasPendingAssistant)){
        pendingConversationSync=conversationId;
      }
      if(activityChatRevision===chatRevision&&pendingConversationSync>0&&!busy&&!restoringConversation&&pendingConversationSync===activeConversationId
        &&pendingConversationSync===conversationId&&Number(data.conversation_id||0)===conversationId
        &&(Number(data.latest_message_id||0)>lastLoadedMessageId||hasPendingAssistant)){
        void syncConversationMessagesV101(pendingConversationSync,undefined,coordinationRefresh)?.catch(()=>{});
        pendingConversationSync=0;
      }else if(coordinationRefresh.length){
        void syncConversationMessagesV101(activeConversationId,undefined,coordinationRefresh)?.catch(()=>{});
      }

      const updateIds =
        Array.isArray(data.updates)
          ? data.updates.map(
              update =>
                Number(update.id || 0)
            )
          : [0];

      writeActivityCursor(
        Math.max(
          Number(data.latest_id || 0),
          ...updateIds
        )
      );

      updateNotificationBadge(
        data.unread_count
      );

    } catch (error) {
      if(!controller.signal.aborted||error?.name==='TimeoutError')readSavedPosts();
    } finally {
      window.clearTimeout(timeout);
      window.clearTimeout(historyFallback);
      activityRequest = null;
      if (activityWakePending) {
        activityWakePending = false;
        void pollAgentActivity(true);
      }
    }
  }

  function startAgentActivityPolling() {
    /*
     * Start at zero on each Chat page load so the latest activity remains
     * visible as a small recent-history shelf. Subsequent polls are cursor
     * based and only fetch new events.
     */
    activityCursor = 0;

    pollAgentActivity(true);

    if (activityTimer) {
      clearInterval(activityTimer);
    }

    activityTimer = window.setInterval(
      () => {
        pollAgentActivity(false);
      },
      Math.max(
        2000,
        Number(
          cfg.activityPollMs ||
          3000
        )
      )
    );
  }

  async function favoriteApi(
    trackId,
    action = 'toggle'
  ) {
    const response = await fetch(
      cfg.favoriteEndpoint,
      {
        method:'POST',
        headers:{
          'Content-Type':
            'application/json',
          'Accept':
            'application/json'
        },
        credentials:'same-origin',
        body:JSON.stringify({
          action,
          track_id:Number(trackId || 0),
          csrf_token:cfg.csrf
        })
      }
    );

    const data =
      await response.json().catch(
        () => ({
          ok:false,
          error:'Favorite request failed.'
        })
      );

    if (
      !response.ok ||
      !data.ok
    ) {
      throw new Error(
        data.error ||
        'Favorite request failed.'
      );
    }

    return data;
  }

  function syncSavedSongsView(
    trackId,
    favorite
  ) {
    const id = String(
      Number(trackId || 0)
    );

    document.querySelectorAll(
      `[data-saved-card-track="${id}"]`
    ).forEach(card => {
      card.hidden = !favorite;
    });

    const visibleSavedSongs = [
      ...document.querySelectorAll(
        '[data-saved-card-track]'
      )
    ].filter(card => !card.hidden).length;

    if (savedSongsNav) {
      savedSongsNav.hidden =
        visibleSavedSongs < 1;
    }

    if (savedSongsCount) {
      savedSongsCount.textContent =
        `${visibleSavedSongs} saved`;
    }

    if (savedSongsEmpty) {
      savedSongsEmpty.hidden =
        visibleSavedSongs > 0;
    }

    if (
      visibleSavedSongs < 1 &&
      thread.dataset.view === 'saved'
    ) {
      setChatCanvasView('player');
    }
  }

  function syncFavoriteUi(
    trackId,
    favorite
  ) {
    const id =
      String(
        Number(trackId || 0)
      );

    document.querySelectorAll(
      `[data-favorite-track="${id}"]`
    ).forEach(button => {
      button.classList.toggle(
        'active',
        favorite
      );
      button.setAttribute(
        'aria-pressed',
        favorite
          ? 'true'
          : 'false'
      );
      button.textContent =
        favorite
          ? '♥'
          : '♡';
      button.title =
        favorite
          ? 'Remove favorite'
          : 'Favorite';
    });

    document.querySelectorAll(
      `[data-favorite-card-track="${id}"]`
    ).forEach(card => {
      card.hidden =
        !favorite;
    });

    const visibleFavorites = [
      ...document.querySelectorAll(
        '[data-favorite-card-track]'
      )
    ].filter(
      card => !card.hidden
    ).length;

    if (favoriteCount) {
      favoriteCount.textContent =
        `${visibleFavorites} saved`;
    }

    if (favoritesEmpty) {
      favoritesEmpty.hidden =
        visibleFavorites > 0;
    }

    syncSavedSongsView(
      trackId,
      favorite
    );
  }

  document.addEventListener(
    'click',
    async event => {
      const button =
        event.target.closest(
          '[data-favorite-track]'
        );

      if (!button) {
        return;
      }

      event.preventDefault();
      event.stopPropagation();

      if (button.disabled) {
        return;
      }

      button.disabled = true;

      try {
        const data =
          await favoriteApi(
            button.dataset.favoriteTrack,
            'toggle'
          );

        syncFavoriteUi(
          data.track_id,
          data.favorite
        );
      } catch (error) {
        window.alert(
          error.message ||
          'Could not update favorite.'
        );
      } finally {
        button.disabled = false;
      }
    }
  );

  document.addEventListener(
    'click',
    event => {
      const button =
        event.target.closest(
          '[data-play-track]'
        );

      if (!button) {
        return;
      }

      const trackId =
        String(
          Number(
            button.dataset.playTrack ||
            0
          )
        );

      const candidates = [
        ...document.querySelectorAll(
          `.chat-audio-player[data-track-id="${trackId}"]`
        )
      ];

      let audio =
        candidates.find(candidate =>
          !candidate.closest('[hidden]')
        ) ||
        candidates[0];

      if (!audio && button.dataset.songAudio) {
        const host = document.createElement('div');
        host.hidden = true;
        audio = document.createElement('audio');
        audio.className = 'chat-audio-player';
        audio.preload = 'none';
        audio.src = String(button.dataset.songAudio || '');
        audio.dataset.trackId = trackId;
        audio.dataset.playerTitle = String(button.dataset.songTitle || 'Stonefellow');
        audio.dataset.playerAlbum = String(button.dataset.songAlbum || 'Stonefellow');
        audio.dataset.playerCover = String(button.dataset.songCover || '');
        audio.dataset.playerDetail = String(button.dataset.songDetail || '');
        host.appendChild(audio);
        document.body.appendChild(host);
        attachAudioTracking(host);
      }

      if (!audio) {
        return;
      }

      const feedbackHost = button.closest('.chat-stem-copy');
      if (feedbackHost) audioFeedbackHosts.set(audio, feedbackHost);
      document.querySelectorAll('.chat-stem-preview').forEach(preview => preview.pause());
      audio.play().catch(
        () => {}
      );
    }
  );

  document.addEventListener('play', event => {
    const preview = event.target.closest?.('.chat-stem-preview');
    if (!preview) return;
    document.querySelectorAll('.chat-stem-preview').forEach(other => {
      if (other !== preview) other.pause();
    });
    document.querySelectorAll('.chat-audio-player').forEach(other => other.pause());
  }, true);

  playerSearch?.addEventListener(
    'input',
    () => {
      const query =
        playerSearch.value
          .trim()
          .toLowerCase();

      document.querySelectorAll(
        '[data-player-search-text]'
      ).forEach(card => {
        const text =
          String(
            card.dataset.playerSearchText ||
            ''
          );

        card.style.display =
          query === '' ||
          text.includes(query)
            ? ''
            : 'none';
      });
    }
  );

  function escapeHtml(value) {
    return String(value)
      .replaceAll('&','&amp;')
      .replaceAll('<','&lt;')
      .replaceAll('>','&gt;')
      .replaceAll('"','&quot;')
      .replaceAll("'",'&#039;');
  }

  function sourceHtml(source) {
    const title = escapeHtml(source.title || source.source || 'Source');
    if (source.url) {
      return `<a class="message-source" href="${escapeHtml(source.url)}" target="_blank" rel="noopener noreferrer">${title} ↗</a>`;
    }
    return `<span class="message-source">${title}</span>`;
  }

  function currentStudioReturnTarget() {
    return `${window.location.pathname}${window.location.search}${window.location.hash}`;
  }

  function withStudioReturn(value) {
    const raw = String(value || '');
    if (!raw) return raw;
    try {
      const target = new URL(raw, window.location.origin);
      if (target.origin === window.location.origin && target.pathname.endsWith('/video-editor.php')
        && !target.searchParams.has('conversation_id') && conversationId>0 && !historyParticipant
        && !window.VP3ParticipantContinuity?.selectedContext?.()) {
        target.searchParams.set('agent',String(cfg.agentId||'system'));
        target.searchParams.set('conversation_id',String(conversationId));
        return `${target.pathname}${target.search}${target.hash}`;
      }
      if (target.origin !== window.location.origin || !target.pathname.endsWith('/admin/stems.php')) {
        return raw;
      }
      target.searchParams.set('return', currentStudioReturnTarget());
      if(Number(conversationId)>0)target.searchParams.set('conversation_id',String(conversationId));
      if(window.VP3ConversationControls?.isEnabled?.())target.searchParams.set('voice','1');
      return `${target.pathname}${target.search}${target.hash}`;
    } catch (error) {
      return raw;
    }
  }

  function mediaHtml(media, index) {
    const meta = [
      media.genre,
      media.mood,
      media.energy
        ? `${media.energy} energy`
        : '',
      Number(media.tempo_bpm) > 0
        ? `${media.tempo_bpm} BPM`
        : '',
      media.duration || ''
    ].filter(Boolean).join(' · ');

    return `
      <article
        class="chat-audio-card"
        data-track-id="${Number(media.id)}"
        data-media-index="${index}"
      >
        <img
          class="chat-audio-cover" loading="lazy" decoding="async"
          src="${escapeHtml(media.cover)}"
          alt=""
        >

        <div class="chat-audio-copy">
          <div class="chat-audio-title-row">
            <div>
              <strong>${escapeHtml(media.title)}</strong>
              <span>${escapeHtml(media.album || 'Stonefellow')}</span>
            </div>

            <a
              href="${escapeHtml(media.detail)}"
              aria-label="Open ${escapeHtml(media.title)} details"
            >↗</a>
          </div>

          ${meta
            ? `<p class="chat-audio-meta">${escapeHtml(meta)}</p>`
            : ''
          }

          ${media.description
            ? `<p class="chat-audio-description">${escapeHtml(media.description)}</p>`
            : ''
          }

          ${cfg.canStemStudio
            ? `
              <div class="chat-audio-actions">
                <a
                  class="chat-stem-studio"
                  href="${escapeHtml(withStudioReturn(`${cfg.stemStudioBase}?track=${Number(media.id)}`))}"
                >Stem Studio</a>
              </div>
            `
            : ''
          }

          <audio
            class="chat-audio-player"
            preload="none"
            src="${escapeHtml(media.audio)}"
            data-track-id="${Number(media.id)}"
            data-player-title="${escapeHtml(media.title)}"
            data-player-album="${escapeHtml(media.album || 'Stonefellow')}"
            data-player-cover="${escapeHtml(media.cover)}"
            data-player-detail="${escapeHtml(media.detail)}"
          ></audio>
        </div>
      </article>`;
  }


  function normalizeContext(raw) {
    if (!raw) {
      return {sources:[],media:[],stem_media:[],actions:[],cards:[],system_app_action_card:null,playlist_title:''};
    }

    if (Array.isArray(raw)) {
      return {sources:raw,media:[],stem_media:[],actions:[],cards:[],system_app_action_card:null,playlist_title:''};
    }

    // A retained specialist post is text only. Discard any cached action
    // metadata even if it accompanied the refreshed historical projection.
    if(raw.source==='specialist_event_v1'&&raw.specialist_history_v1===true){
      raw={source:'specialist_event_v1',specialist_history_v1:true};
    }
    return {
      source:typeof raw.source==='string' ? raw.source : '',
      finding_question_v2:raw.source==='specialist_event_v1'&&raw.finding_question_v2===true,
      gmail_capture_card_v1:raw.gmail_capture_card_v1 || null,
      gmail_capture_ref_v1:raw.gmail_capture_ref_v1 || null,
      chat_sources_v1:raw.chat_sources_v1 || null,
      chat_github_watches_v1:raw.chat_github_watches_v1 || null,
      phoneSender:raw.source==='paired_phone_agent' && typeof raw.phone_sender==='string' ? raw.phone_sender : '',
      phoneRecipient:raw.source==='paired_phone_agent' && typeof raw.phone_recipient==='string' ? raw.phone_recipient : '',
      phoneReplyTo:raw.source==='paired_phone_agent' && raw.phone_owner_reply===true ? raw.phone_reply_to : null,
      connected_site_provider_v1:raw.connected_site_provider_v1==='foodmonster'
        || (raw.source==='agent_initiative' && raw.initiative_output?.type==='initiative_coordination'
          && Object.entries(raw.initiative_output.evidence_revisions || {}).some(([ref, revision]) =>
            /^connected-sites:[a-f0-9]{64}$/.test(ref) && typeof revision==='string' && /^[a-f0-9]{64}$/.test(revision)))
        ? 'foodmonster' : null,
      tool_receipt:raw.tool_receipt,
      task_context:raw.task_context || null,
      sticky_notes:Array.isArray(raw.sticky_notes) ? raw.sticky_notes : [],
      reminder:raw.reminder || null,
      sources:Array.isArray(raw.sources) ? raw.sources : [],
      media:raw.music_chat_v1 || raw.music_history_v1 || raw.music_preferences_v1 || raw.music_session_v1 || raw.music_performance_v1 ? [] : Array.isArray(raw.media) ? raw.media : [],
      stem_media:Array.isArray(raw.stem_media) ? raw.stem_media : [],
      actions:Array.isArray(raw.actions) ? raw.actions : [],
      cards:Array.isArray(raw.cards) ? raw.cards : (Array.isArray(raw.cognitive_cards) ? raw.cognitive_cards : []),
      system_app_action_card:raw.system_app_action_card && typeof raw.system_app_action_card === 'object' ? raw.system_app_action_card : null,
      knowledge_actions_r9:raw.knowledge_actions_r9 || null,
      canvas_media:raw.canvas_media && typeof raw.canvas_media==='object' ? raw.canvas_media : null,
      video_submission_v1:raw.source==='private_phone_tracking' ? raw.video_submission_v1 : null,
      media_review_v1:raw.source==='private_phone_tracking' ? raw.media_review_v1 : null,
      youtube_results:!raw.music_chat_v1 && !raw.music_history_v1 && !raw.music_preferences_v1 && !raw.music_session_v1 && !raw.music_performance_v1 && raw.youtube_results && typeof raw.youtube_results==='object' ? raw.youtube_results : null,
      music_chat_v1:raw.music_chat_v1 && typeof raw.music_chat_v1==='object' ? raw.music_chat_v1 : null,
      music_history_v1:raw.music_history_v1 && typeof raw.music_history_v1==='object' ? raw.music_history_v1 : null,
      music_preferences_v1:raw.music_preferences_v1 && typeof raw.music_preferences_v1==='object' ? raw.music_preferences_v1 : null,
      music_session_v1:raw.music_session_v1 && typeof raw.music_session_v1==='object' ? raw.music_session_v1 : null,
      music_performance_v1:raw.music_performance_v1 && typeof raw.music_performance_v1==='object' ? raw.music_performance_v1 : null,
      profile_handoff:raw.profile_handoff && typeof raw.profile_handoff==='object' ? raw.profile_handoff : null,
      profile_call:raw.profile_call && typeof raw.profile_call==='object' ? raw.profile_call : null,
      phone_test_v1:raw.source==='phone_test_mode'&&raw.phone_test_v1&&typeof raw.phone_test_v1==='object'?raw.phone_test_v1:null,
      phone_v1:raw.phone_v1 && typeof raw.phone_v1==='object' ? raw.phone_v1 : null,
      priority_adjustment:raw.source==='specialist_event_v1' && raw.priority_adjustment===true,
      priority_opportunity:raw.source==='specialist_event_v1' && raw.priority_opportunity===true,
      image_opportunity_v1:raw.source==='specialist_event_v1' && raw.priority_opportunity===true
        && typeof raw.image_opportunity_v1==='string' && /^[a-f0-9]{64}$/.test(raw.image_opportunity_v1) ? raw.image_opportunity_v1 : null,
      profile_speech:raw.profile_speech && typeof raw.profile_speech==='object' ? raw.profile_speech : null,
      profile_attention:raw.profile_attention && typeof raw.profile_attention==='object' ? raw.profile_attention : null,
      initiative_work:raw.initiative_work && typeof raw.initiative_work==='object' ? raw.initiative_work : null,
      image_concept:raw.source==='agent_initiative' && raw.initiative_output?.type==='initiative_image_concept',
      coordination_primary:raw.source==='agent_initiative' && raw.initiative_output?.type==='initiative_coordination'
        ? Object.keys(raw.initiative_output.evidence_revisions || {})[0] : null,
      stoneward_played:raw.stoneward_played===true,
      coordination_report:raw.source==='agent_initiative' && raw.initiative_output?.type==='initiative_coordination',
      coordination_question:raw.source==='agent_initiative' && raw.initiative_output?.type==='initiative_coordination'
        && raw.initiative_output.state==='needs_owner',
      coordination_reply:raw.initiative_coordination_reply_v1===true && raw.initiative_coordination_source_changed_v1!==true,
      research_canvas_v1:raw.source==='agent_initiative' || raw.media_research_v1 ? raw.research_canvas_v1 : null,
      media_research_v1:raw.media_research_v1 && typeof raw.media_research_v1==='object' ? raw.media_research_v1 : null,
      advertising_summary:raw.source==='agent_initiative_morning_brief' ? raw.advertising_summary : null,
      brief_actions:raw.source==='agent_initiative_morning_brief'?raw.brief_actions:null,
      operator_brief:['agent_initiative_morning_brief','operator_callback_reminder'].includes(raw.source) ? raw.operator_brief : null,
      ad_recovery_card:raw.source==='advertising_recovery' ? raw.ad_recovery_card : null,
      ad_budget_card:raw.source==='advertising_budget_notice' ? raw.ad_budget_card : null,
      coding_canvas_card_v1:raw.source==='agent_coding_canvas' ? raw.coding_canvas_card_v1 : null,
      screen_insights_v1:raw.source==='agent_screen_insights' ? raw.screen_insights_v1 : null,
      gmail_inbox_review_v1:['agent_connection_gmail_first_review','agent_connection_gmail_inbox_update'].includes(raw.source) ? raw.gmail_inbox_review_v1 : null,
      gmail_content_post_v1:raw.source==='agent_connection_gmail_content'
        || (raw.source==='agent_initiative' && raw.initiative_output?.type==='initiative_coordination'
          && /^gmail:[a-f0-9]{64}$/.test(Object.keys(raw.initiative_output.evidence_revisions || {})[0] || '')),
      gmail_routine_digest_v1:raw.source==='agent_connection_gmail_inbox_update'
        && raw.gmail_inbox_update_v1?.routine_digest===true
        && typeof raw.gmail_inbox_update_v1.run_id==='string' && typeof raw.gmail_inbox_update_v1.report_ref==='string'
        && /^[a-f0-9]{32}$/.test(raw.gmail_inbox_update_v1.run_id)
        && /^[a-f0-9]{64}$/.test(raw.gmail_inbox_update_v1.report_ref),
      gmail_conversation_offer:raw.gmail_conversation_offer === true,
      initiative_followthrough:raw.initiative_followthrough && typeof raw.initiative_followthrough==='object' ? raw.initiative_followthrough : null,
      initiative_action:raw.initiative_action && typeof raw.initiative_action==='object' ? raw.initiative_action : null,
      meeting_action:raw.meeting_action && typeof raw.meeting_action==='object' ? raw.meeting_action : null,
      product_launch:raw.source===(raw.product_launch?.stage==='promotion_outcomes' ? 'agent_promotion_outcome' : 'agent_product_launch')
        ? raw.product_launch : null,
      playlist_title:String(raw.playlist_title || '')
    };
  }

  function stemMediaHtml(item) {
    const meta=[item.role,item.genre,item.mood,Number(item.tempo_bpm)>0?`${item.tempo_bpm} BPM`:''].filter(Boolean).join(' · ');
    const song=String(item.song||'Untitled Song');
    const album=String(item.album||'');
    const studio=withStudioReturn(item.studio||'');
    const art=item.cover
      ? `<img src="${escapeHtml(item.cover)}" alt="" loading="lazy" onerror="this.style.display='none'">`
      : '';
    return `<article class="chat-stem-result">
      <div class="chat-stem-art"><span aria-hidden="true">♪</span>${art}</div>
      <div class="chat-stem-copy">
        <div class="chat-stem-kicker">${escapeHtml(item.role||'Production')} stem</div>
        <strong class="chat-stem-title">${escapeHtml(item.stem_name||'Stem')}</strong>
        <div class="chat-stem-song"><span>Song</span><b>${escapeHtml(song)}</b>${album?`<small>${escapeHtml(album)}</small>`:''}</div>
        ${meta?`<p class="chat-stem-meta">${escapeHtml(meta)}</p>`:''}
        <audio class="chat-stem-preview" controls preload="none" src="${escapeHtml(item.audio||'')}"></audio>
        <div class="chat-stem-result-actions">
          ${item.song_audio?`<button type="button" data-play-track="${Number(item.track_id)}" data-song-audio="${escapeHtml(item.song_audio)}" data-song-title="${escapeHtml(song)}" data-song-album="${escapeHtml(album||'Stonefellow')}" data-song-cover="${escapeHtml(item.cover||'')}" data-song-detail="${escapeHtml(item.song_detail||'')}">Play Full Song</button>`:'<span>Full song audio is not available.</span>'}
          <a href="${escapeHtml(item.song_detail||'#')}">Song Info</a>
          ${studio?`<a href="${escapeHtml(studio)}">Stem Studio</a>`:''}
        </div>
      </div>
    </article>`;
  }

  function showChatMediaError(audio, failed) {
    const connected = connectedSiteAudioStates.get(audio);
    if (connected) {
      connected.retry.hidden = !failed;
      connected.error.hidden = !failed;
      connected.error.textContent = failed ? 'The artist site couldn’t play this track. Try again or open the artist site.' : '';
      return;
    }
    const host = audioFeedbackHosts.get(audio) || audio.closest('.chat-stem-copy') || audio.parentElement;
    if (!host) return;
    let status = host.querySelector('[data-chat-media-status]');
    if (!status && failed) {
      status = document.createElement('p');
      status.dataset.chatMediaStatus = '';
      status.setAttribute('role', 'status');
      status.setAttribute('aria-live', 'polite');
      status.style.whiteSpace='pre-wrap';
      host.appendChild(status);
    }
    if(!status)return;
    const marker={};status.mediaDebugMarker=marker;
    status.hidden=!failed;
    if(!failed){status.textContent='';return;}
    const source=audio.currentSrc||audio.getAttribute('src')||'';
    let url;try{url=new URL(source,location.href);}catch{status.textContent='Audio is unavailable. Debug: no valid audio URL.';return;}
    const track=url.searchParams.get('track')||audio.dataset.trackId||'';
    const stem=url.searchParams.get('id')||'';
    const browserCode=Number(audio.error?.code||0);
    const heading=`Audio is unavailable. Playback debug${track?' · track #'+track:stem?' · stem #'+stem:''} · browser error ${browserCode}.`;
    status.textContent=heading+' Checking the media endpoint…';
    if(url.origin!==location.origin||!/^\/(?:.*\/)?(?:media|stem-media(?:-v34)?)\.php$/.test(url.pathname)){
      status.textContent=heading+' Diagnostic request skipped for an external or unsupported endpoint.';return;
    }
    url.searchParams.set('debug','1');
    const controller=new AbortController(),timer=setTimeout(()=>controller.abort(),8000);
    fetch(url.href,{method:'HEAD',credentials:'same-origin',cache:'no-store',redirect:'manual',signal:controller.signal}).then(response=>{
      if(status.mediaDebugMarker!==marker||!status.isConnected||(audio.currentSrc||audio.getAttribute('src')||'')!==source)return;
      const raw=response.headers.get('X-Stonefellow-Media-Status')||'unknown';
      const reason=/^[a-z0-9_-]{1,64}$/i.test(raw)?raw:'unknown';
      const meanings={track_unavailable:'Track not found or unavailable to this account.',access_denied:'Track access denied.',audio_path_empty:'No audio path is saved on this track.',stored_file_unavailable:'The saved file path could not be resolved to readable, non-empty audio.',file_empty:'The saved audio file is empty.',file_unreadable:'The audio file could not be opened.',unsupported_audio:'The server did not recognize a supported audio format.',ok:'The server can serve audio. Check browser format/decoding if playback still fails.'};
      const type=(response.headers.get('Content-Type')||'unknown').split(';')[0].slice(0,80);
      let detail='';try{const encoded=response.headers.get('X-Stonefellow-Media-Debug');if(encoded){const d=JSON.parse(new TextDecoder().decode(Uint8Array.from(atob(encoded),c=>c.charCodeAt(0))));detail='\nSaved path: '+String(d.stored_path||'(empty)').slice(0,1200)+'\nChecked location: '+String(d.checked_path||'').slice(0,1600)+'\nFile exists: '+(d.file_exists===true?'yes':'no')+' · readable: '+(d.readable===true?'yes':'no')+' · bytes: '+(Number.isFinite(d.bytes)?d.bytes:'unknown');}}catch{}
      status.textContent=heading+'\n'+url.pathname+' · HTTP '+response.status+' · '+reason+' · '+type+'\n'+(response.type==='opaqueredirect'?'The request redirected; your sign-in may have expired.':meanings[reason]||'Copy this notification so we can trace the server response.')+detail;
    }).catch(error=>{
      if(status.mediaDebugMarker===marker&&status.isConnected)status.textContent=heading+' Debug request '+(error.name==='AbortError'?'timed out.':'failed before an HTTP response was received.');
    }).finally(()=>clearTimeout(timer));
  }

  // Media errors do not bubble. Capture them for native stem controls and custom players.
  document.addEventListener('error', event => {
    const audio = event.target;
    if (audio.matches?.('.chat-audio-player, .chat-stem-preview')) showChatMediaError(audio, true);
  }, true);
  document.addEventListener('playing', event => {
    const audio = event.target;
    if (audio.matches?.('.chat-audio-player, .chat-stem-preview')) showChatMediaError(audio, false);
  }, true);

  function systemAppActionCardHtml(card) {
    if (!card || typeof card !== 'object') return '';
    const status=String(card.status||'prepared');
    const details=Array.isArray(card.details)?card.details:[];
    const actions=Array.isArray(card.actions)?card.actions:[];
    const recordedLabels=['Queued','Pending','Saved locally','Verified'];
    const statusLabel=status==='recorded'?(recordedLabels.includes(card.outcome_label)?card.outcome_label:'Recorded'):status==='completed'?'Completed':status==='failed'?'Needs attention':'Confirmation required';
    const detailsHtml=details.length
      ? '<dl class="chat-system-app-action-details">'+details.map(item=>'<div><dt>'+escapeHtml(item.label||'')+'</dt><dd>'+escapeHtml(item.value||'')+'</dd></div>').join('')+'</dl>'
      : '';
    const code=String(card.confirmation_code||'');
    const codeHtml=status==='prepared'&&code
      ? '<div class="chat-system-app-action-code"><span>Confirmation code</span><strong>'+escapeHtml(code)+'</strong></div>'
      : '';
    const actionHtml=actions.length
      ? '<div class="chat-system-app-action-buttons">'+actions.map(action=>{
          if(action.type==='prompt'&&action.prompt){
            return '<button type="button" class="chat-system-app-action-button '+escapeHtml(action.kind||'secondary')+'" data-chat-prompt-action="'+escapeHtml(action.prompt)+'">'+escapeHtml(action.label||'Continue')+'</button>';
          }
          if(action.type==='open_url'&&action.url){
            return '<a class="chat-system-app-action-button '+escapeHtml(action.kind||'secondary')+'" href="'+escapeHtml(withStudioReturn(action.url))+'">'+escapeHtml(action.label||'Open')+'</a>';
          }
          return '';
        }).join('')+'</div>'
      : '';
    const pending=card.reconcile_pending
      ? '<div class="chat-system-app-action-note">Hosting or app reconciliation remains pending. Check Apps before preparing another request.</div>'
      : '';
    const error=card.error
      ? '<div class="chat-system-app-action-error">'+escapeHtml(card.error)+'</div>'
      : '';
    return '<section class="chat-system-app-action-card '+escapeHtml(status)+'" data-system-app-action-card data-system-app-action-id="'+escapeHtml(card.action_id||'')+'">'
      +'<header><div><small>System App action</small><strong>'+escapeHtml(card.title||'System App action')+'</strong></div><span>'+escapeHtml(statusLabel)+'</span></header>'
      +'<p>'+escapeHtml(card.summary||'')+'</p>'
      +detailsHtml+codeHtml+pending+error+actionHtml
      +'</section>';
  }

  const offerButton = window.VP3AdOfferActions?.(cfg.csrf, () =>
    !historyParticipant && !window.VP3ParticipantContinuity?.selectedContext?.());

  function agentActionHtml(action) {
    if (!action) return '';
    if (action.type === 'open_url' && typeof action.url === 'string') {
      const clip = codingCanvasLocalUrl(action.url);
      if (clip?.pathname === new URL('ad-offer.php', location.href).pathname) return offerButton?.(clip,action) || '';
      if (clip?.pathname.endsWith('/ad-clip.php') && /^[a-f0-9]{32}$/.test(clip.searchParams.get('p') || '')) {
        return '<audio controls preload="none" aria-label="'+escapeHtml(action.label || 'Sponsored music excerpt')+'" src="'+escapeHtml(clip.href)+'"></audio>';
      }
    }
    if (action.type==='production_video_review') {
      if(!/^[a-f0-9]{32}$/.test(action.id)||!/^[a-f0-9]{32}$/.test(action.production_id)||!/^[a-f0-9]{64}$/.test(action.review_token)
        ||!Number.isSafeInteger(action.revision)||action.revision<1||!Number.isSafeInteger(action.task_revision)||action.task_revision<0
        ||!Number.isSafeInteger(action.message_id)||action.message_id<1||action.agent_id!==0||initiativePage.agent!==0||action.conversation_id!==conversationId)return '';
      const options=Array.from({length:30},(_,i)=>'<option value="'+(i+1)+'">'+(i+1)+'</option>').join('');
      const b=(command,label)=>'<button type="button" class="chat-agent-action-button" data-video-review-command="'+command+'">'+label+'</button>';
      return '<span class="production-video-review-chat" data-production-video-review="'+action.id+'" data-production-id="'+action.production_id+
        '" data-revision="'+action.revision+'" data-task-revision="'+action.task_revision+'" data-review-token="'+action.review_token+'" data-can-schedule="'+String(action.can_schedule===true)+'" data-message-id="'+action.message_id+'">'+
        b('approve','Approve this cut')+b('text','Request revisions')+b('voice','🎤 Review by voice')+
        (action.can_schedule===true?b('remind','Remind in')+'<select aria-label="Remind in days">'+options+'</select><span>days</span>':'')+
        '<span data-review-reply hidden><textarea rows="3" maxlength="1000" aria-label="Revision instructions"></textarea>'+b('request','Send revision request')+'</span><span role="status" data-review-status></span></span>';
    }
    if (action.type==='production_video_revision') {
      if (!/^[a-f0-9]{32}$/.test(action.id)||!/^[a-f0-9]{32}$/.test(action.production_id)
          ||!Number.isSafeInteger(action.revision)||action.revision<1||!Number.isSafeInteger(action.message_id)||action.message_id<1
          ||action.agent_id!==initiativePage.agent||action.conversation_id!==conversationId) return '';
      const options=Array.from({length:30},(_,i)=>'<option value="'+(i+1)+'">'+(i+1)+'</option>').join('');
      const button=(kind,label,hidden=false)=>'<button type="button" class="chat-agent-action-button" data-video-revision-command="'+kind+'"'+(hidden?' hidden':'')+'>'+label+'</button>';
      return '<span class="production-video-revision-chat" data-production-video-revision="'+action.id+'" data-production-id="'+action.production_id
        +'" data-revision="'+action.revision+'" data-message-id="'+action.message_id+'">'
        +button('acknowledge','Acknowledge',action.acknowledged===true)+button('start','Start revisions',action.in_progress===true)
        +'<label>Remind in <select aria-label="Remind in days">'+options+'</select> days</label>'+button('remind','Remind me')
        +button('voice','🎤 Reply')
        +'<span data-revision-reply hidden><textarea maxlength="1000" rows="3" aria-label="Revision reply"></textarea>'+button('reply','Send reply')+'</span>'
        +'<span role="status" data-revision-status></span></span>';
    }
    if (action.type==='video_export_production') {
      if (!/^[a-f0-9]{32}$/.test(action.export_id) || !Number.isSafeInteger(action.message_id) || action.message_id<1
        || !Number.isSafeInteger(action.asset_id) || action.asset_id<1 || action.agent_id!==initiativePage.agent
        || action.conversation_id!==conversationId) return '';
      return `<button class="chat-agent-action-button" type="button" data-production-video-export="${action.export_id}" data-production-video-message="${action.message_id}" data-production-video-asset="${action.asset_id}">Add to Production</button>`;
    }
    if (action.type==='video_export_preview' || action.type==='video_export_download') {
      const href=codingCanvasLocalUrl(action.url);
      if (!Number.isSafeInteger(action.asset_id) || action.asset_id<1 || !href?.pathname.endsWith('/media-library-file-v86.php')
        || href.searchParams.get('id')!==String(action.asset_id)) return '';
      const options=action.type==='video_export_preview' ? 'target="_blank" rel="noopener noreferrer"' : 'download="Video export.mp4"';
      return `<a class="chat-agent-action" href="${escapeHtml(href.href)}" ${options}>${action.type==='video_export_preview'?'Preview':'Download MP4'}</a>`;
    }
    if (action.type==='video_export_retry') {
      if (!/^[a-f0-9]{32}$/.test(action.export_id) || !Number.isSafeInteger(action.message_id) || action.message_id<1
        || action.agent_id!==initiativePage.agent || action.conversation_id!==conversationId) return '';
      return `<button class="chat-agent-action-button" type="button" data-video-export-retry="${action.export_id}" data-video-export-message="${action.message_id}">Retry export</button><span role="status" data-video-export-status></span>`;
    }
    if (action.type === 'specialist_example' && /^[a-z-]{1,30}$/.test(action.specialist || '')
      && typeof action.label === 'string' && action.label.trim() && action.label.length <= 80) {
      return `<button class="chat-agent-action-button" type="button" data-chat-specialist-example="${escapeHtml(action.specialist)}">${escapeHtml(action.label)}</button>`;
    }
    if (action.type === 'email_review' && /^[a-f0-9]{32}$/.test(String(action.id || '')) && Number.isSafeInteger(action.conversation_id) && action.conversation_id > 0) {
      const title = typeof action.invitation_title === 'string' ? action.invitation_title.trim().slice(0,100) : '';
      const label = action.sent === true ? 'View sent reply' : (title ? 'Review: '+title : (action.is_reply === true ? 'Review reply' : 'Review email'));
      const queued = action.writing === true ? ' data-chat-email-writing="1"' : '';
      return '<button class="chat-agent-action-button" type="button" data-chat-email-review="'+escapeHtml(action.id)+'" data-chat-email-conversation="'+action.conversation_id+'"'+queued+'>'+escapeHtml(label)+'</button>';
    }
    if (action.type === 'gmail_followup' && Number.isSafeInteger(action.message_id) && action.message_id > 0
        && Number.isSafeInteger(action.conversation_id) && action.conversation_id > 0) {
      const buttons = [['open','Open message']];
      if (action.can_reply === true) buttons.push(['reply','Reply'],['compose','Auto Compose (uses tokens)']);
      return buttons.map(([kind,label]) => `<button class="chat-agent-action-button" type="button" data-chat-email-followup="${action.message_id}" data-chat-email-conversation="${action.conversation_id}" data-chat-email-followup-action="${kind}">${label}</button>`).join('');
    }
    if (action.type === 'gmail_message' && typeof action.item_ref === 'string' && /^[a-f0-9]{2,1500}$/.test(action.item_ref)
        && Number.isSafeInteger(action.conversation_id) && action.conversation_id > 0) {
      return `<button class="chat-agent-action-button" type="button" data-chat-email-search="${action.item_ref}" data-chat-email-conversation="${action.conversation_id}">${escapeHtml(action.label || 'Open email')}</button>`;
    }
    if(action.type==='participant_setup'&&/^[a-f0-9]{32}$/.test(String(action.token||''))&&Number.isInteger(action.conversation_id)&&action.conversation_id>0)return '<button class="chat-agent-action-button" type="button" data-participant-setup-token="'+escapeHtml(action.token)+'" data-participant-setup-conversation="'+action.conversation_id+'">Review participant setup</button>';
    if (action.type==='phone_chat_video' && Number.isSafeInteger(action.asset_id) && action.asset_id>0) {
      return `<video data-agent-eyes-region="upload" data-scene-asset="${action.asset_id}" controls playsinline preload="none" aria-label="Video from connected phone" style="max-width:100%;max-height:55vh" src="media-library-file-v86.php?id=${action.asset_id}"></video>`;
    }
    if (action.type==='phone_live_stream') {
      if (!/^[0-9a-f]{32}$/.test(action.session_id) || !/^[0-9a-f]{32}$/.test(action.device_id)
          || !Number.isSafeInteger(action.agent_id) || action.agent_id<0
          || !Number.isSafeInteger(action.conversation_id) || action.conversation_id<1) return '';
      return `<button type="button" class="chat-agent-action-button" aria-expanded="false" data-phone-live-stream="${escapeHtml(action.session_id)}" data-phone-live-device="${escapeHtml(action.device_id)}" data-phone-live-agent="${action.agent_id}" data-phone-live-conversation="${action.conversation_id}">Show live stream</button>`;
    }
    if (action.type === 'voice_enrollment') return '<button class="chat-agent-action-button" type="button" data-voice-enrollment-open>Learn my voice</button>';
    if (action.type === 'media_capture') {
      return `<button class="chat-agent-action-button" type="button" data-media-agent-mode="${escapeHtml(action.mode||'camera')}" data-media-camera-index="${Number(action.camera_index||0)}">${escapeHtml(action.label||'Open Camera')}</button>`;
    }
    if (action.type === 'prompt' && action.prompt) {
      return `<button class="chat-agent-action-button" type="button" data-chat-prompt-action="${escapeHtml(action.prompt)}">${escapeHtml(action.label||'Continue')}</button>`;
    }
    if (!action.url) return '';
    return `<a class="chat-agent-action" href="${escapeHtml(withStudioReturn(action.url))}">${escapeHtml(action.label||'Open')}</a>`;
  }

  function codingCanvasLocalUrl(value) {
    if (typeof value !== 'string' || !value) return null;
    try {
      const url = new URL(value,location.href);
      return /^https?:$/.test(url.protocol) && url.origin === location.origin && !url.username && !url.password ? url : null;
    } catch (_) { return null; }
  }

  function updateCodingCanvasArtwork(section, artwork) {
    const heading = section.querySelector('.vp3-chat-app-result-heading');
    for (const [url,slot,container] of [
      [artwork.thumbnail_url,'preview',section],[artwork.icon_url,'icon',heading]
    ]) {
      const image = codingCanvasLocalUrl(url);
      if (!image || !container) continue;
      let node = container.querySelector('.vp3-chat-app-result-' + slot);
      if (!node) {
        node = document.createElement('img');
        node.className = 'vp3-chat-app-result-' + slot;
        node.alt = '';
        if (slot === 'icon') node.width = node.height = 15;
        container.prepend(node);
      }
      node.loading = 'lazy';
      node.decoding = 'async';
      node.src = image.href;
    }
  }

  function bindBriefCallbackActions(item,group,element,reminder=false) {
    if (![group.number_id,group.message_id,group.through].every(id=>Number.isSafeInteger(id)&&id>0)) return;
    const binding={owner_id:Number(cfg.userId),agent_id:Number(cfg.agentId||0),conversation_id:conversationId};
    const active=()=>item.isConnected&&contextReady&&conversationId===binding.conversation_id
      &&Number(window.STONEFELLOW_CHAT?.userId)===binding.owner_id&&Number(window.STONEFELLOW_CHAT?.agentId||0)===binding.agent_id
      &&!historyParticipant&&!window.VP3ParticipantContinuity?.selectedContext?.();
    const controls=document.createElement('div'),status=document.createElement('span');
    controls.className='brief-callback-actions';
    status.setAttribute('role','status');
    function button(label,fn){
      const control=document.createElement('button');control.type='button';control.textContent=label;
      control.addEventListener('click',fn);controls.append(control);return control;
    }
    async function submit(action,extra={},source){
      if(!active()||controls.getAttribute('aria-busy')==='true')return;
      controls.setAttribute('aria-busy','true');status.textContent='';
      try {
        const headers={'Content-Type':'application/json','X-VP3-Working-Attention':cfg.workingAttentionBinding};
        const res=await fetch(new URL('api/phone-workspace-v1.php',location.href),{method:'POST',headers,credentials:'same-origin',
          body:JSON.stringify({action:'brief_callback_'+action,anchor:group.message_id,through:group.through,number_id:group.number_id,
            agent_id:binding.agent_id,conversation_id:binding.conversation_id,csrf_token:cfg.csrf,...extra})});
        const result=await res.json();
        if(!active())return;
        if(!res.ok||!result.ok)throw new Error(result.message||'Refresh the briefing and try again.');
        if(action==='review'){
          if(!await window.VP3PhoneWorkspaceV1?.openBriefCallback?.(result,group.caller,source,binding))throw new Error('Phone is unavailable for this callback. Check your phone connection.');
        }else status.textContent=action==='dismiss'?'Cleared.':'Callback scheduled.';
      }catch(error){if(active())status.textContent=error.message||'Could not confirm this action.';}
      finally{
        controls.removeAttribute('aria-busy');
        if(active())await syncConversationMessagesV101(binding.conversation_id,undefined,[],[Number(element.dataset.chatMessageId)])?.catch(()=>{});
      }
    }
    button('Call back',e=>void submit('review',{},e.currentTarget)).className='brief-callback-primary';
    if(Number.isSafeInteger(group.scheduled_event_id)&&group.scheduled_event_id>0){
      const link=document.createElement('a'),time=new Date(group.scheduled_at);
      link.href=new URL('calendar-event.php?id='+group.scheduled_event_id,location.href).href;
      link.textContent='Scheduled for '+time.toLocaleString();item.append(link);
    }
    if(!group.scheduled_event_id||reminder){
      const schedule=button(reminder?'Reschedule':'Schedule callback',()=>{
        const existing=controls.querySelector('form');
        if(existing){existing.querySelector('input').focus();return;}
        const form=document.createElement('form'),when=document.createElement('input'),label=document.createElement('label');
        const zone=Intl.DateTimeFormat().resolvedOptions().timeZone||'UTC';
        label.textContent='Callback time ('+zone+') ';when.type='datetime-local';when.required=true;label.append(when);
        const save=document.createElement('button'),cancel=document.createElement('button');
        save.type='submit';save.textContent='Save callback';cancel.type='button';cancel.textContent='Cancel';
        save.className='brief-callback-primary';
        cancel.addEventListener('click',()=>{
          form.remove();schedule.setAttribute('aria-expanded','false');schedule.focus();
        });
        form.append(label,save,cancel);
        form.addEventListener('submit',event=>{
          event.preventDefault();const [date,time]=when.value.split('T');void submit(reminder?'reschedule':'schedule',{date,time,timezone:zone,
            ...(reminder?{event_id:group.scheduled_event_id,scheduled_at:group.scheduled_at}:{})});
        });
        controls.append(form);schedule.setAttribute('aria-expanded','true');when.focus();
      });
      schedule.setAttribute('aria-expanded','false');
    }
    button('No callback needed',()=>void submit('dismiss')).className='brief-callback-dismiss';
    item.append(controls,status);
  }

  function bindAdvertisingBrief(element, summary) {
    const body=element.querySelector('.message-body');
    const previous=body?.querySelector('[data-advertising-brief]');
    if(!body || !Array.isArray(summary?.campaigns) || !summary.campaigns.length){
      previous?.remove();
      return;
    }
    const signature=JSON.stringify(summary);
    if(previous?._advertisingSummary===signature)return;
    const panel=document.createElement('section');
    panel.className='vp3-chat-app-result-card';
    panel.dataset.advertisingBrief='';
    panel._advertisingSummary=signature;
    const heading=document.createElement('h3');
    heading.textContent='Yesterday’s advertising · '+summary.date;
    panel.append(heading);
    const spend=new Intl.NumberFormat('en-US',{style:'currency',currency:'USD'});
    for(const campaign of summary.campaigns){
      if(!/^[a-f0-9]{32}$/.test(campaign.id))continue;
      const item=document.createElement('p'),name=document.createElement('strong');
      name.textContent=campaign.product;
      item.append(name,document.createElement('br'),spend.format(campaign.spend/100)+' spent');
      for(const [key,label] of [['renders','render'],['clicks','click'],['saves','save'],['orders','confirmed order']]){
        item.append(' · '+campaign[key]+' '+label+(campaign[key]===1?'':'s'));
      }
      const link=document.createElement('a');
      link.href=new URL('ad-history.php?id='+campaign.id,location.href).href;
      link.textContent='View delivery history';
      link.setAttribute('aria-label','View delivery history for '+campaign.product);
      item.append(document.createElement('br'),link);
      panel.append(item);
    }
    if(previous)previous.replaceWith(panel);else body.append(panel);
  }

  function bindMorningBrief(element,rows,original) {
    const body=element?.querySelector('.message-body'),text=body?.querySelector('.message-text');
    if(!text)return;
    const prior=body.querySelector('[data-morning-brief]');
    if(!Array.isArray(rows)||rows.length>12){
      if(prior){
        prior.remove();text.hidden=false;text.textContent=original||'Morning brief unavailable.';
        body.querySelectorAll('.message-sources').forEach(node=>node.remove());
      }
      return;
    }
    const signature=JSON.stringify([rows,original]);
    if(prior?._state===signature){prior._checked=Date.now();return;}
    const node=(tag,value,cls)=>{
      const el=document.createElement(tag);
      if(value)el.textContent=value;
      if(cls)el.className=cls;
      return el;
    };
    const id=value=>Number.isSafeInteger(value)&&value>0;
    const scope={owner:Number(cfg.userId),agent:Number(cfg.agentId||0),cid:conversationId};
    const panel=node('section','','vp3-chat-app-result-card');
    panel.dataset.morningBrief='';panel._state=signature;panel._checked=Date.now();
    const current=()=>panel.isConnected&&contextReady&&conversationId===scope.cid&&initiativeIdentityMatchesV1()
      &&!historyParticipant&&!window.VP3ParticipantContinuity?.selectedContext?.()&&!initialRestorePending&&!restoringConversation;
    const heading=node('h3','Morning briefing');
    panel.append(heading);
    const list=node('div','','brief-items');
    const labels={gmail:'Gmail',task:'Tasks',calendar:'Calendar'};
    const positiveDate=value=>typeof value==='string'&&/^\d{4}-\d{2}-\d{2}$/.test(value);
    for(const row of rows){
      if(!row||!Object.hasOwn(labels,row.kind)||typeof row.title!=='string')continue;
      const item=node('section','','brief-item');
      item.setAttribute('aria-label',labels[row.kind]+' · '+row.title);
      const kicker=node('small',labels[row.kind]);
      if(row.urgent===true)kicker.append(node('span','Time sensitive'));
      if(row.kind==='task'&&positiveDate(row.due))kicker.append(node('span','Due '+row.due));
      if(row.kind==='calendar'&&Number.isFinite(Date.parse(row.start)))
        kicker.append(node('span',new Date(row.start).toLocaleString(undefined,{dateStyle:'medium',timeStyle:'short'})));
      item.append(kicker,node('strong',row.title));
      if(row.next)item.append(node('p',row.next));
      const bar=node('div','','brief-callback-actions'),status=node('div','','brief-item-status');
      status.setAttribute('role','status');
      const button=(label,handler,primary=false)=>{
        const control=node('button',label,primary?'brief-callback-primary':'');
        control.type='button';
        control.addEventListener('click',event=>{if(event.isTrusted&&current())handler(control);});
        bar.append(control);
        return control;
      };
      const save=async op=>{
        if(!current()||bar.hasAttribute('aria-busy'))return;
        const controller=new AbortController(),timeout=setTimeout(()=>controller.abort(),12000);
        status.textContent='Saving…';
        bar.setAttribute('aria-busy','true');
        for(const control of bar.querySelectorAll('button,input'))control.disabled=true;
        try{
          const result=await op(controller.signal);
          if(!current())return;
          if(!result)throw Error();
          status.textContent=result;
          panel._checked=0;
        }catch(error){
          if(current()){
            status.textContent=error.status===409?'This item changed. Checking the latest version…':'Could not verify this change. Check the current item before retrying.';
            panel._checked=0;
          }
        }finally{
          clearTimeout(timeout);bar.removeAttribute('aria-busy');
          for(const control of bar.querySelectorAll('button,input'))control.disabled=false;
        }
      };
      if(row.kind==='gmail'&&/^[0-9a-f]{64}$/.test(row.item_ref)&&id(row.generation)){
        const mail={id:row.item_ref,generation:row.generation,revision:row.revision,agent:scope.agent,conversation:scope.cid,binding:cfg.workingAttentionBinding};
        const open=reviewReply=>{
          if(!window.VP3GmailInboxInitialV1?.openTriageItem({...mail,reviewReply}))status.textContent='Gmail is unavailable in this Chat.';
        };
        button('Open email',()=>open(false),true);
        button('Review reply',()=>open(true));
        if(row.priority)kicker.append(node('span','Prioritized'));
        else if(id(row.revision))button('Prioritize',control=>save(async signal=>{
          if(!await window.VP3GmailInboxInitialV1?.prioritizeBriefItem(mail,signal))return false;
          control.remove();return 'Marked for attention in Gmail review.';
        }));
      }else if(row.kind==='task'&&id(row.id)&&/^[0-9a-f]{64}$/.test(row.revision)){
        let pending=null;
        const change=payload=>save(async signal=>{
          const key=JSON.stringify(payload);
          if(pending?.key!==key)pending={key,request_id:crypto.randomUUID()};
          const result=await window.VP3TaskWorkspaceV1.request(scope,{kind:'task',id:row.id,revision:row.revision,
            request_id:pending.request_id,...payload},signal);
          if(!current()||result?.record?.id!==row.id||result.record.kind!=='task')return false;
          pending=null;
          bar.replaceChildren();
          window.dispatchEvent(new CustomEvent('vp3:task-record-changed',{detail:{kind:'task',id:row.id}}));
          window.VP3TaskNotes?.refresh?.();
          return result.message||'Task updated.';
        });
        button('Complete',()=>change({action:'status',status:'completed'}),true);
        if(id(row.occurrence))button('Snooze 10 min',()=>change({action:'occurrence',operation:'snooze',minutes:10,expected_revision:row.occurrence}));
        else if(row.can_remind)button('Remind tomorrow',()=>change({action:'remind',schedule:{days:1,
          timezone:window.VP3_ORB_CONFIG?.taskControlsTimezone||Intl.DateTimeFormat().resolvedOptions().timeZone||'UTC',
          recurrence:'none',delivery:'both'}}));
        const toggle=button('Reschedule',()=>{
          const existing=bar.querySelector('form');
          if(existing){existing.remove();toggle.setAttribute('aria-expanded','false');return;}
          toggle.setAttribute('aria-expanded','true');
          const form=node('form'),label=node('label','New due date'),date=node('input');
          date.type='date';date.required=true;
          if(positiveDate(row.due))date.value=row.due;
          label.append(date);
          const submit=node('button','Save date','brief-callback-primary');submit.type='submit';
          const cancel=node('button','Cancel');cancel.type='button';
          cancel.addEventListener('click',()=>{form.remove();toggle.setAttribute('aria-expanded','false');toggle.focus();});
          form.append(label,submit,cancel);
          form.addEventListener('submit',event=>{
            event.preventDefault();
            if(event.isTrusted&&current()&&positiveDate(date.value))change({action:'reschedule',due_at:date.value});
          });
          bar.append(form);date.focus();
        });
        toggle.setAttribute('aria-expanded','false');
      }else if(row.kind==='calendar'&&id(row.id)){
        const link=(eventId,label)=>{
          const a=node('a',label);
          const target=new URL('calendar-event.php',location.href);
          target.searchParams.set('id',eventId);
          a.href=target.href;bar.append(a);
        };
        if(id(row.conflict?.id)){
          item.append(node('p','Overlaps '+row.conflict.title));
          link(row.id,'Open event');link(row.conflict.id,'Review conflict');
        }else link(row.id,'Open event');
      }else continue;
      item.append(bar,status);list.append(item);
    }
    panel.append(list);
    if(original&&original.trim()!=='Morning brief'){
      const details=node('details');
      details.open=prior?.querySelector('details')?.open===true;
      details.append(node('summary','Briefing details'),node('div',original,'brief-details'));
      panel.append(details);
    }
    text.hidden=true;
    if(prior)prior.replaceWith(panel);else text.after(panel);
    if(list.childElementCount)panel.dataset.refreshBrief='true';
  }

  function bindOperatorBrief(element, card) {
    const body=element?.querySelector('.message-body');
    if(!body)return;
    const prior=body.querySelector('[data-operator-brief]');
    if(!card||!Number.isSafeInteger(card.count)||card.count<0||!Array.isArray(card.items)){
      prior?.remove();return;
    }
    const signature=JSON.stringify(card);
    if(prior?._operatorState===signature){prior._operatorCheckedAt=Date.now();return;}
    const panel=document.createElement('section');
    panel.dataset.operatorBrief=card.count>0?'outstanding':'clear';
    panel.className='vp3-chat-app-result-card';
    panel._operatorState=signature;
    panel._operatorCheckedAt=Date.now();
    const header=document.createElement('header'),heading=document.createElement('h3'),summary=document.createElement('p');
    heading.textContent=card.reminder==='due'?'Callback due':card.reminder==='scheduled'?'Callback rescheduled':'Operator · Calls to return';
    summary.textContent=card.count===0?'All calls in this briefing have cleared.':
      card.count+(card.count===1?' callback outstanding.':' callbacks outstanding.');
    header.append(heading);if(!card.reminder)header.append(summary);panel.append(header);
    for(const group of card.items){
      const item=document.createElement('div'),caller=document.createElement('strong'),meta=document.createElement('p');
      item.className='brief-callback-item';
      caller.textContent=group.caller;
      meta.textContent=group.attempts+(group.attempts===1?' missed call':' missed calls')+' · Line '+group.line;
      item.append(caller,meta);
      if(card.reminder&&group.voicemail_message_id>0&&typeof group.voicemail_quote==='string'&&group.voicemail_quote){
        const request=document.createElement('p');
        request.textContent=group.caller+' said, “'+group.voicemail_quote+'”';
        item.append(request);
      }
      const sources=document.createElement('div');sources.className='brief-callback-sources';
      for(const [id,label] of [[group.message_id,'Open original call'],[group.voicemail_message_id,'Open voicemail']]){
        if(!Number.isSafeInteger(id)||id<1)continue;
        const link=document.createElement('a'),href=new URL('chat.php',location.href);
        href.search=new URLSearchParams({agent:cfg.agentId||'system',conversation_id:conversationId,message_id:id});
        link.href=href.href;link.textContent=label;
        sources.append(link);
      }
      if(sources.childElementCount)item.append(sources);
      bindBriefCallbackActions(item,group,element,Boolean(card.reminder));
      panel.append(item);
    }
    if(card.count>card.items.length){
      const more=document.createElement('p');more.textContent='Showing the '+card.items.length+' most recent. Open Phone for the return list.';panel.append(more);
    }
    if(prior)prior.replaceWith(panel);else body.append(panel);
  }

  function bindAdRecoveryCard(element, card) {
    const body=element?.querySelector('.message-body');
    if(!body)return;
    const previous=body.querySelector('[data-ad-recovery]');
    if(!card||!Array.isArray(card.campaigns)){
      if(previous)body.textContent='Advertising update unavailable.';
      return;
    }
    const signature=JSON.stringify(card);
    if(previous?._recoveryState===signature){previous._checkedAt=Date.now();return;}
    const panel=document.createElement('section');
    panel.className='vp3-chat-app-result-card';
    panel.dataset.adRecovery='';
    panel._recoveryState=signature;
    panel._checkedAt=Date.now();
    function line(tag,text,parent=panel){
      const node=document.createElement(tag);node.textContent=text;parent.append(node);return node;
    }
    line('strong',card.title);
    line('p',card.balance);
    if(!card.campaigns.length)line('p','No campaigns at the time of funding.');
    for(const campaign of card.campaigns){
      const item=document.createElement('p');
      line('strong',campaign.product,item);
      item.append(' · '+campaign.status);
      if(campaign.at_funding){item.append(document.createElement('br'));line('small','At funding: '+campaign.at_funding,item);}
      if(/^[a-f0-9]{32}$/.test(campaign.id)){
        for(const action of campaign.actions){
          const link=document.createElement('a');
          const target=new URL('advertising.php',location.href);
          target.searchParams.set('id',campaign.id);target.hash=action.anchor;
          link.href=target.href;link.textContent=action.label;item.append(' ',link);
        }
      }
      panel.append(item);
    }
    if(card.delivery){
      line('p',card.delivery);
      if(/^[a-f0-9]{32}$/.test(card.delivery_deposit)){
        const link=line('a','View delivery details');
        link.href=new URL('ad-delivery.php?deposit='+card.delivery_deposit,location.href).href;
      }
      if(/^[a-f0-9]{32}$/.test(card.delivery_campaign)){
        panel.append(' · ');
        line('a','View campaign history').href=new URL('ad-history.php?id='+card.delivery_campaign,location.href).href;
      }
    }
    body.replaceChildren(panel);
  }

  function bindAdBudgetCard(element, card) {
    const body=element?.querySelector('.message-body');
    const funds=/^funds-[1-9][0-9]*$/.test(card?.campaign);
    if(!body||!card||(!funds&&!/^[a-f0-9]{32}$/.test(card.campaign))||typeof card.summary!=='string')return;
    const panel=document.createElement('section');
    panel.className='vp3-chat-app-result-card';
    const title=document.createElement('strong'),summary=document.createElement('p'),action=document.createElement('a');
    title.textContent=funds?'Low advertising funds':'Campaign budget alert · '+card.product;
    summary.textContent=card.summary;action.textContent=funds?'Add funds':'Review campaign budget';
    action.href=new URL(funds?'advertising.php#funds':'advertising.php?id='+card.campaign+'#budget',location.href).href;
    panel.append(title,summary,action);body.replaceChildren(panel);
  }

  function bindCodingCanvasCardV1(element, card) {
    const agent = Number(cfg.agentId || 0);
    const cid = conversationId;
    const body = element?.querySelector('.message-body');
    if (!body || card?.version !== 1 || typeof card.title !== 'string' || !card.title.trim()
      || !['draft','active','saved'].includes(card.status) || card.conversation_id !== cid || card.agent_id !== agent
      || typeof card.canvas_id !== 'string' || !/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/.test(card.canvas_id)
      || !Number.isSafeInteger(card.revision) || card.revision < 1 || typeof card.href !== 'string') return;
    const href = codingCanvasLocalUrl(card.href);
    if (!href?.pathname.endsWith('/chat.php') || href.searchParams.get('agent') !== String(agent || 'system')
      || href.searchParams.get('conversation_id') !== String(cid) || href.searchParams.get('canvas_id') !== card.canvas_id
      || href.searchParams.get('canvas_revision') !== String(card.revision)) return;

    const section = document.createElement('section');
    section.className = 'vp3-chat-app-result';
    section.dataset.canvasId = card.canvas_id;
    section.dataset.canvasRevision = String(card.revision);
    const heading = document.createElement('div');
    heading.className = 'vp3-chat-app-result-heading';
    const title = document.createElement('strong');
    title.textContent = card.title;
    heading.append(title);
    const status = document.createElement('small');
    status.textContent = {draft:'Draft ready',active:'Active',saved:'Saved version'}[card.status];
    heading.append(status);
    const link = document.createElement('a');
    link.className = 'chat-agent-action-button';
    link.href = href.href;
    link.textContent = {draft:'Review draft',active:'Open app',saved:'Open version'}[card.status];
    link.addEventListener('click', event => {
      const current = () => initiativeIdentityMatchesV1() && conversationId === cid
        && element.isConnected && Number(element.dataset.chatConversationId) === cid
        && !window.VP3ParticipantContinuity?.selectedContext?.();
      if (!current()) { event.preventDefault(); return; }
      if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || !window.VP3CodingCanvasV1?.open) return;
      event.preventDefault();
      void window.VP3CodingCanvasV1.open(card.canvas_id,card.revision);
    });
    section.append(heading,link);
    updateCodingCanvasArtwork(section,card);
    body.append(section);
    const text = body.querySelector('.message-text');
    if (text) text.hidden = true;
    window.dispatchEvent(new Event('vp3:canvas-list-updated'));
  }

  window.addEventListener('vp3:canvas-artwork-updated',event => {
    const {artwork,canvasId,revision,conversationId:cid,agentId,ownerId,binding} = event.detail || {};
    if (!artwork || artwork.id !== canvasId || !initiativeIdentityMatchesV1() || binding !== initiativePage.binding
      || cid !== conversationId || agentId !== initiativePage.agent || ownerId !== initiativePage.owner
      || window.VP3ParticipantContinuity?.selectedContext?.()) return;
    for (const section of thread.querySelectorAll('.vp3-chat-app-result[data-canvas-id]')) {
      if (section.dataset.canvasId !== canvasId) continue;
      const exactThumbnail = Number(section.dataset.canvasRevision) === revision && artwork.thumbnail_revision === revision;
      updateCodingCanvasArtwork(section,{icon_url:artwork.icon_url,thumbnail_url:exactThumbnail ? artwork.thumbnail_url : null});
    }
  });

  function catchUpSourceLinks(sources) {
    if (!Array.isArray(sources)) return '';
    const links = [];
    for (const source of sources) {
      if (typeof source?.source !== 'string' || !source.source.startsWith('agent-catch-up:') ||
          typeof source.url !== 'string' || !source.url.trim()) continue;
      let url;
      try { url = new URL(source.url, location.href); } catch (_) { continue; }
      if (!/^https?:$/.test(url.protocol) || url.origin !== location.origin || url.username || url.password) continue;
      links.push(`<a class="message-source" href="${escapeHtml(url.href)}">${escapeHtml(source.title || 'Open source')}</a>`);
      if (links.length === 3) break;
    }
    return links.length ? `<div class="message-sources" aria-label="Priority sources">${links.join('')}</div>` : '';
  }

  function publicResearchSourceLinks(sources, kind = '') {
    if (!Array.isArray(sources)) return '';
    const links = [];
    let groupLabel = 'Artist';
    for (const source of sources) {
      if (typeof source?.source !== 'string' || !/^(artist|topic|location)-web:[a-f0-9]{64}$/.test(source.source) || typeof source.url !== 'string' ||
          (kind && !source.source.startsWith(kind + '-web:')) ||
          !['page_excerpt', 'search_match'].includes(source.coverage)) continue;
      let url;
      try { url = new URL(source.url); } catch (_) { continue; }
      if (url.protocol !== 'https:' || url.username || url.password) continue;
      if (source.source.startsWith('topic-web:')) groupLabel = 'Topic';
      if (source.source.startsWith('location-web:')) groupLabel = 'Local';
      const coverage = source.coverage === 'page_excerpt' ? (kind ? 'Page excerpt' : 'Page read') : 'Search lead';
      const title = typeof source.title === 'string' && source.title.trim() ? source.title : 'Open source';
      links.push(`<a class="message-source" href="${escapeHtml(url.href)}" target="_blank" rel="noopener noreferrer">${escapeHtml(title)} · ${coverage}</a>`);
      if (links.length >= (groupLabel === 'Local' ? 9 : 6)) break;
    }
    return links.length ? `<div class="message-sources" data-public-research-sources role="group" aria-label="${groupLabel} research sources">${links.join('')}</div>` : '';
  }

  function bindResearchCanvasV1(element, report, referenceMarker = null) {
    const direct = report && Number.isSafeInteger(report.message_id) && report.message_id > 0
      && referenceMarker?.owner_user_id === Number(cfg.userId) && referenceMarker.agent_id === Number(cfg.agentId || 0)
      && referenceMarker.conversation_id === conversationId && referenceMarker.reference?.kind === 'chat'
      && referenceMarker.reference.message_id === report.message_id;
    const initiative = report && Number.isSafeInteger(report.run_id) && report.run_id > 0;
    if (!report || !Number.isSafeInteger(report.owner_user_id) || report.owner_user_id < 1
      || report.owner_user_id !== Number(cfg.userId) || report.agent_id !== Number(cfg.agentId || 0)
      || report.conversation_id !== conversationId || !initiative && !direct
      || !['topic', 'artist'].includes(report.kind) || !['read_complete', 'no_matches'].includes(report.status)
      || typeof report.title !== 'string' || !report.title.trim() || report.title.length > 240
      || typeof report.checked_at !== 'string' || !/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/.test(report.checked_at)
      || !Array.isArray(report.sources) || report.sources.length > 6) return;

    const checked = new Date(report.checked_at);
    const hasSources = report.status === 'read_complete';
    const sources = publicResearchSourceLinks(report.sources, report.kind);
    if (Number.isNaN(checked.getTime()) || hasSources !== Boolean(sources) || (!hasSources && report.sources.length)) return;

    const body = element.querySelector('.message-body');
    const summary = body?.querySelector('.message-text');
    if (!summary || !summary.textContent.trim() || body.querySelector('[data-research-canvas]')) return;

    const canvas = document.createElement('section');
    canvas.className = 'vp3-research-canvas';
    canvas.dataset.researchCanvas = '';
    if (initiative) canvas.dataset.researchCanvasRunId = String(report.run_id);
    else canvas.dataset.researchCanvasMessageId = String(report.message_id);
    if (Number.isSafeInteger(report.transcript_session_id) && report.transcript_session_id > 0) {
      canvas.dataset.researchTranscriptSessionId = String(report.transcript_session_id);
    }
    canvas.tabIndex = -1;
    canvas.setAttribute('aria-label', 'Research Canvas');
    canvas.innerHTML = '<header><div><small>Research Canvas</small><h3></h3></div><p></p></header>';
    canvas.querySelector('h3').textContent = report.title;
    const details = canvas.querySelector('header p');
    if (!hasSources) details.append('No eligible sources · ');
    const date = document.createElement('time');
    date.dateTime = report.checked_at;
    date.textContent = new Intl.DateTimeFormat(undefined, {dateStyle:'medium', timeStyle:'short'}).format(checked);
    details.append('Checked ', date);
    summary.before(canvas);
    canvas.append(summary);
    body.querySelector(':scope > [data-public-research-sources]')?.remove();
    if (hasSources) canvas.insertAdjacentHTML('beforeend', sources);

    const meeting = report.meeting_followup;
    if (typeof meeting?.title !== 'string' || !meeting.title.trim() || typeof meeting.url !== 'string') return;
    let meetingUrl;
    try { meetingUrl = new URL(meeting.url, location.href); } catch (_) { return; }
    if (meetingUrl.origin !== location.origin || !meetingUrl.pathname.endsWith('/meeting.php') || meetingUrl.username || meetingUrl.password) return;
    const link = document.createElement('a');
    link.className = 'message-source';
    link.href = meetingUrl.href;
    link.textContent = 'Meeting follow-up · ' + (typeof meeting.commitment === 'string' && meeting.commitment ? meeting.commitment : meeting.title);
    canvas.append(link);
  }

  function bindMediaResearchV1(element, context) {
    const explicit = context?.media_research_v1;
    const canvas = element.querySelector('[data-research-canvas-run-id]');
    const runId = Number(canvas?.dataset.researchCanvasRunId);
    const marker = explicit || (Number.isSafeInteger(runId) && runId > 0 ? {
      owner_user_id:Number(cfg.userId),agent_id:Number(cfg.agentId || 0),conversation_id:conversationId,
      reference:{kind:'initiative',run_id:runId}
    } : null);
    if (!marker || marker.owner_user_id !== Number(cfg.userId) || marker.agent_id !== Number(cfg.agentId || 0)
      || marker.conversation_id !== conversationId) return;
    element._vp3MediaResearchV1 = marker;
    window.VP3MediaResearchV1?.attachMessage?.(element, marker);
  }

  function messageElement(role, text, sources = [], media = [], playlistTitle = '', stemMedia = [], actions = [], cards = [], systemAppActionCard = null, canvasMedia = null, youtubeResults = null) {
    const wrapper = document.createElement('article');
    wrapper.className = `message ${role}`;

    wrapper.innerHTML = `
      <div class="message-avatar"></div>
      <div class="message-body">
        <div class="message-role"></div>
        <div class="message-text"></div>
        ${role === 'assistant' ? catchUpSourceLinks(sources) + publicResearchSourceLinks(sources) : ''}
        ${media.length ? `
          <section class="chat-listening-canvas">
            <div class="chat-listening-head">
              <div>
                <small>${media.length > 1 ? 'Listening canvas' : 'Suggested track'}</small>
                <strong>${escapeHtml(playlistTitle || (media.length > 1 ? 'Stonefellow Picks' : media[0].title))}</strong>
              </div>
              <div class="chat-listening-status">
                <span data-listening-current>
                  ${media.length > 1 ? `Ready · ${media.length} tracks` : 'Ready'}
                </span>
                ${media.length > 1 ? '<small>Plays continue in order</small>' : ''}
              </div>
            </div>
            <div class="chat-audio-list">
              ${media.map(mediaHtml).join('')}
            </div>
          </section>` : ''}
        ${stemMedia.length ? `<section class="chat-stem-results"><div class="chat-listening-head"><div><small>Production search</small><strong>Matching stems</strong></div><span>${stemMedia.length} result${stemMedia.length===1?'':'s'}</span></div>${stemMedia.map(stemMediaHtml).join('')}</section>` : ''}
        ${systemAppActionCard ? systemAppActionCardHtml(systemAppActionCard) : ''}
        ${actions.length ? `<div class="chat-agent-actions">${actions.map(agentActionHtml).join('')}</div>` : ''}
        ${cards.length ? '<div class="vp3-cognitive-card-host" data-cognitive-card-host></div>' : ''}
      </div>`;

    const name = String(window.STONEFELLOW_AGENT_IDENTITY_V236?.displayName || window.STONEFELLOW_CHAT?.agentDisplayName || '').trim() || 'ob1';
    wrapper.querySelector('.message-role').textContent = role === 'user' ? 'You' : name;
    wrapper.querySelector('.message-avatar').textContent = role === 'user' ? 'You' : Array.from(name)[0].toUpperCase();
    wrapper.querySelector('.message-text').textContent = text;
    if(canvasMedia){const host=document.createElement('section');host.className='vp3-canvas-media';host.setAttribute('aria-label','Chat media');host._vp3CanvasMediaRef=canvasMedia;wrapper.querySelector('.message-text').after(host);}
    if (role === 'assistant' && youtubeResults) window.VP3_CHAT_YOUTUBE_V1?.attach(wrapper, youtubeResults);
    if (cards.length) {
      const cardHost = wrapper.querySelector('[data-cognitive-card-host]');
      if (cardHost) {
        cardHost._vp3CognitiveCardRequests = cards;
        queueMicrotask(() => window.VP3_COGNITIVE_CARDS_V520_RUNTIME?.renderRequests(cards,cardHost,{showError:false}));
      }
    }
    attachAudioTracking(wrapper);
    return wrapper;
  }

  function addMessage(role, text, sources = [], media = [], playlistTitle = '', stemMedia = [], actions = [], cards = [], systemAppActionCard = null, knowledgeDraft = null, canvasMedia = null, youtubeResults = null, scrollToEnd = true) {
    if (welcome) welcome.hidden = true;
    const el = messageElement(role, text, sources, media, playlistTitle, stemMedia, actions, cards, systemAppActionCard, canvasMedia, youtubeResults);
    const listening=thread.querySelector(':scope > .chat-listening-continuation');
    if(listening)thread.insertBefore(el,listening);else thread.appendChild(el);
    window.VP3KnowledgeActionsR9?.show(knowledgeDraft,el.querySelector('.message-body')||el);
    if(systemAppActionCard && systemAppActionCard.action_id){
      const actionId=String(systemAppActionCard.action_id);
      if(String(systemAppActionCard.status||'')==='completed'){
        thread.querySelectorAll('[data-system-app-action-id]').forEach(card=>{
          if(card===el.querySelector('[data-system-app-action-id]'))return;
          if(String(card.dataset.systemAppActionId||'')!==actionId)return;
          card.classList.add('superseded');
          card.querySelectorAll('button').forEach(button=>{button.disabled=true;});
          const state=card.querySelector('header span');
          if(state)state.textContent='Completed';
        });
      }
    }
    if (scrollToEnd) thread.scrollTop = thread.scrollHeight;
    return el;
  }

  function bindPairedPhoneMessage(element, context) {
    if (context.phoneReplyTo) window.VP3PhoneOwnerReply?.received(element,context.phoneReplyTo);
    if (context.phoneRecipient) {
      window.VP3PhoneOwnerReply?.mount(element,context.actions,context.phoneRecipient);
      return;
    }
    const sender=context.phoneSender;
    if (!sender) return;
    element.dataset.phoneIncoming='true';
    // The holder can be a guest. Keep the phone's name on its own messages in both restored and live Chat.
    element.querySelector('.message-role').textContent = 'Phone · ' + sender;
    const avatar = element.querySelector('.message-avatar');
    avatar.textContent = Array.from(sender)[0] || '';
    avatar.setAttribute('aria-hidden', 'true');
    window.VP3PhoneOwnerReply?.mount(element,context.actions,sender);
  }

  // Presentation only. PHP authorizes the request and returns the queue receipt.
  function imageRequestHint(message, reference) {
    const text=message.trim().replace(/^(?:(?:please|go ahead and)[\s,]+|(?:can|could|would|will) you\s+|I (?:want|need) you to\s+|let[’']?s\s+)*/i,'');
    if (/\b(?:prompt only|not yet|tomorrow|do not|don[’']t|later|brainstorm|discuss)\b/i.test(text)) return '';
    const direct=/^(?:generate|create|draw|make|render|design|produce)\b[^?!;\n]{0,120}\b(?:images?|pictures?|photos?|photographs?|renders?|illustrations?|posters?|logos?|graphics?|stickers?|thumbnails?|banners?|artworks?|portraits?|wallpapers?|(?:album|single|book|record|podcast|ep)[ -]covers?|(?:cover|album|concept|digital) art|t[ -]?shirt designs?)\b(?!\s+(?:prompts?|ideas?|generation|editors?|tools?|descriptions?)\b)/i.test(text);
    if (reference && (direct || /^(?:use|using|based on|with|from|edit|modify|transform|restyle|remix|rework|change|turn|make|add|put|place|move|remove|erase|replace|blur|recolor|crop|resize|rotate|flip|mirror)\b/i.test(text))) {
      const count=reference.assetIds?.length||1;
      return count===1?'Checking the reference image':'Checking '+count+' reference images';
    }
    return direct?'Preparing your image request':'';
  }

  function addTyping(imageHint='',follow=true) {
    if (welcome) welcome.hidden = true;
    const el = messageElement('assistant', imageHint || 'Thinking…');
    el.classList.add('typing');
    const status=el.querySelector('.message-text');
    status.setAttribute('role','status');
    if(imageHint)el.classList.add('image-request-pending');
    const listening=thread.querySelector(':scope > .chat-listening-continuation');
    if(listening)thread.insertBefore(el,listening);else thread.appendChild(el);
    if(follow)thread.scrollTop = thread.scrollHeight;
    return el;
  }

  // A visitor card is attached to a server-created private Chat message. Its
  // marker contains identities only; the current owner projection is fetched
  // separately so reloading old history cannot restore stale reply authority.
  function bindStoredMessagePa3(element, id, marker = null, role = 'assistant', createdAt = '') {
    const messageId=Number(id);
    if(!element || !Number.isSafeInteger(messageId) || messageId<1)return;
    element.dataset.chatMessageId=String(messageId);
    element.dataset.chatConversationId=String(conversationId);
    element.dataset.chatMessageRole=String(role);
    if (typeof createdAt === 'string' && createdAt) element.dataset.chatCreatedAt = createdAt;
    if(role==='assistant'){
      window.dispatchEvent(new CustomEvent('vp3:chat-message-persisted',{detail:{element,conversationId,agentId:Number(cfg.agentId||0)}}));
    }
    if(!marker || marker.contract!=='vp3.profile-handoff.v1' ||
      !['turn_id','revision','conversation_id'].every(key=>Number.isSafeInteger(marker[key])&&marker[key]>0))return;
    element.dataset.profileHandoffTurn=String(marker.turn_id);
    element.dataset.profileHandoffRevision=String(marker.revision);
    element.dataset.profileHandoffConversation=String(marker.conversation_id);
    window.dispatchEvent(new CustomEvent('vp3:profile-handoff-message',{detail:{element}}));
  }

  function bindScreenInsightsV1(element, report) {
    if (!report && !element._vp3ScreenInsightsV1) return;
    element._vp3ScreenInsightsV1 = report || null;
    window.VP3_CHAT_SCREEN_INSIGHTS_V1?.mount(element,element._vp3ScreenInsightsV1);
  }

  function bindGmailResultTime(element, context, createdAt = '') {
    if (element?.dataset.chatMessageRole === 'assistant') {
      if (context.gmail_conversation_offer === true) element.dataset.gmailConversationOffer = 'true';
      else delete element.dataset.gmailConversationOffer;
    }
    if (!element?.dataset.chatMessageId || element.dataset.chatMessageRole !== 'assistant'
      || ['agent_connection_gmail_first_review','agent_connection_gmail_inbox_update'].includes(context.source)) return;
    const receipt = context.tool_receipt;
    const gmailReceipt = receipt?.contract === 'vp3.tool-receipt.v1'
      && ['email.read','email.send','email.followups'].includes(receipt.capability);
    const gmailPost = ['agent_connection_email','agent_connection_email_followup'].includes(context.source)
      || Array.isArray(context.actions) && context.actions.some(action => ['email_review','gmail_followup','gmail_message'].includes(action?.type));
    if (!gmailReceipt && !gmailPost) return;

    const parse = value => typeof value === 'string'
      ? Date.parse(/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/.test(value) ? value.replace(' ','T')+'Z' : value) : NaN;
    const posted = parse(createdAt);
    const checked = gmailReceipt ? parse(receipt.checked_at) : NaN;
    const at = Number.isFinite(posted) ? posted : checked;
    const heading = element.querySelector('.message-role');
    if (!Number.isFinite(at) || !heading) return;
    const date = new Date(at);
    let time = heading.querySelector('.vp3-chat-gmail-result-time');
    if (!time) {
      time = document.createElement('time');
      time.className = 'vp3-chat-gmail-result-time';
      heading.append(time);
    }
    time.dateTime = date.toISOString();
    time.textContent = (Number.isFinite(posted) ? 'Posted ' : 'Result ')+date.toLocaleString(undefined,{dateStyle:'medium',timeStyle:'short'});
  }

  function bindPrivateGmailDisplayV1(element, data) {
    const message = data.gmail_message_display_v1;
    if (!data.private_email_read || message?.display?.version !== 1
        || !['subject','from','body'].every(key => typeof message[key] === 'string')
        || Number(data.conversation_id) !== conversationId || Number(data.agent_id) !== Number(cfg.agentId || 0)) return;
    const host = element.querySelector('.message-text');
    if (!host || !window.VP3GmailEmailDisplayV1) return;
    const content = document.createElement('div');
    content.className = 'vp3-private-gmail-display';
    const subject = document.createElement('strong');
    subject.textContent = message.subject || '(No subject)';
    const sender = document.createElement('p');
    sender.textContent = 'From: ' + message.from;
    content.append(subject, sender);
    if (!window.VP3GmailEmailDisplayV1.mount(content,message)) return;
    if (data.gmail_conversation_offer) {
      const offer = document.createElement('p');
      offer.textContent = 'Want me to draft a reply?';
      content.append(offer);
    }
    if (message.answered_in_gmail === true) {
      const answered = document.createElement('p');
      answered.textContent = 'You already replied to this message in Gmail.';
      content.append(answered);
    }
    host.replaceChildren(content);
  }

  function bindGmailReviewProjectionV1(element,context) {
    if(context.gmail_content_post_v1)element.dataset.gmailContentPost='true';
    if(context.gmail_routine_digest_v1)element.dataset.gmailRoutinePost='true';
    else delete element.dataset.gmailRoutinePost;
    if(context.gmail_inbox_review_v1)element._vp3GmailInboxReviewV1=context.gmail_inbox_review_v1;
    else delete element._vp3GmailInboxReviewV1;
  }

  function bindVideoSubmissionV1(element,signal) {
    if(!signal || signal.version!==1 || signal.source!=='companion_editor' || signal.specialist!=='video'
      || signal.coordinator!=='top_of_mind' || signal.priority!=='high'
      || signal.owner_user_id!==initiativePage.owner || signal.agent_id!==initiativePage.agent
      || signal.conversation_id!==conversationId || historyParticipant
      || window.VP3ParticipantContinuity?.selectedContext?.()
      || !Number.isSafeInteger(signal.asset_id) || signal.asset_id<1
      || signal.message_id!==Number(element.dataset.chatMessageId)
      || element.dataset.chatMessageRole!=='assistant')return;
    element.dataset.videoSubmission='true';
    element.dataset.priority='high';
    element.querySelector('.message-role').textContent='Video Specialist · High priority';
    const avatar=element.querySelector('.message-avatar');
    avatar.textContent='V';avatar.setAttribute('aria-hidden','true');
  }

  function bindFoodMonsterResultIcon(element, provider) {
    if (!element?.dataset.chatMessageId || element.dataset.chatMessageRole !== 'assistant') return;
    const existing = element.querySelector('.vp3-chat-foodmonster-result-icon');
    if (provider !== 'foodmonster') {
      existing?.remove();
      return;
    }
    const heading = element.querySelector('.message-role');
    const asset = window.VP3_CONNECTED_GELATO_V1?.foodMonsterIcon;
    if (existing || !heading || typeof asset !== 'string' || !asset) return;
    let url;
    try { url = new URL(asset, location.href); } catch { return; }
    if (url.origin !== location.origin || url.protocol !== location.protocol || url.username || url.password) return;
    const icon = document.createElement('img');
    icon.className = 'vp3-chat-foodmonster-result-icon';
    icon.alt = 'FoodMonster data';
    icon.title = icon.alt;
    icon.width = icon.height = 18;
    icon.src = url.href;
    heading.after(icon);
  }

  function connectedSitePlaybackTrack(playback) {
    if (!playback || !['title', 'artist', 'origin', 'url', 'mime'].every(key => typeof playback[key] === 'string')
      || !playback.title.trim() || playback.title.length > 200 || playback.artist.length > 160
      || playback.origin.length > 261 || playback.url.length > 512
      || !/^audio\/[a-z0-9.+-]{1,32}$/.test(playback.mime)) return null;
    const hosted = playback.url.startsWith('/api/stoneward-hosted-v1.php?');
    let url, artistSite;
    try {
      artistSite = new URL(playback.origin);
      url = hosted ? new URL(playback.url, location.origin) : new URL(playback.url);
    } catch { return null; }
    const track = url.searchParams.get('track_id');
    if (artistSite.protocol !== 'https:' || artistSite.origin !== playback.origin || artistSite.port
      || !/^(?:[a-z0-9-]+\.)+[a-z]{2,63}$/.test(artistSite.hostname)
      || url.username || url.password || url.hash || !/^[a-z0-9][a-z0-9_-]{0,119}$/i.test(track || '')) return null;
    if (hosted) {
      const play = url.searchParams.get('play');
      if (url.origin !== location.origin || url.pathname !== '/api/stoneward-hosted-v1.php'
        || !/^[a-f0-9]{32}\.\d{10}\.[a-f0-9]{64}\.[a-f0-9]{64}$/.test(play || '')
        || playback.url !== url.pathname+'?track_id='+track+'&play='+play) return null;
    } else if (url.origin !== playback.origin || url.pathname !== '/api/stoneward-vp3-audio.php'
      || url.search !== '?track_id='+track) return null;
    return {
      title:playback.title, artist:playback.artist, url, artistSite, track,
      position:Number.isFinite(playback.position_seconds) && playback.position_seconds > 0 && playback.position_seconds < 86400
        ? playback.position_seconds : 0,
      ticket:typeof playback.ticket === 'string' && /^[a-zA-Z0-9._-]{16,4161}$/.test(playback.ticket) ? playback.ticket : ''
    };
  }

  function connectedSitePlaybackEndpoint() {
    try {
      const base = new URL(cfg.playbackEndpoint || cfg.endpoint,location.href);
      const url = new URL(cfg.stonewardPlaybackEndpoint || './stoneward-playback-v1.php',base);
      if (url.origin === location.origin && !url.username && !url.password && !url.search && !url.hash
        && /\/api\/stoneward-playback-v1\.php$/.test(url.pathname)) return url.href;
    } catch {}
    return '';
  }

  function connectedSiteEventSnapshot(audio, event) {
    const duration = audio.duration, position = audio.currentTime;
    return Number.isFinite(duration) && duration > 0 && duration <= 86400 && Number.isFinite(position)
      ? {event,position_seconds:Math.min(duration,Math.max(0,position)),duration_seconds:duration} : null;
  }

  function markStonewardOfferPlayed(messageId) {
    if (!initiativeIdentityMatchesV1() || !Number.isSafeInteger(messageId) || messageId < 1) return false;
    const post = initiativePosts.get(messageId);
    if (!post?.stonewardOffer || post.stonewardPlayed || post.conversation_id !== conversationId
      || !post.element.isConnected || !['owner_resolved','completed'].includes(post.state)) return false;
    post.stonewardPlayed = true;
    renderInitiativePostV1(post);
    return true;
  }

  async function postConnectedSitePlayback(state, event) {
    const controller = new AbortController();
    const timeout = window.setTimeout(() => controller.abort(), 8000);
    try {
      const response = await fetch(state.endpoint, {
        method:'POST', credentials:'same-origin', headers:{'Content-Type':'application/json'},
        signal:controller.signal, keepalive:true,
        body:JSON.stringify({csrf_token:state.csrf,ticket:state.ticket,sequence:event.sequence,
          event:event.event,position_seconds:event.position_seconds,duration_seconds:event.duration_seconds})
      });
      if (!response.ok) return {retry:response.status >= 500 || response.status === 429};
      const ack = await response.json();
      return ack?.ok === true && Number.isSafeInteger(ack.sequence) && ack.sequence >= event.sequence && ack.sequence <= 1000000
        ? {ack} : {retry:true};
    } catch {
      return {retry:true};
    } finally {
      window.clearTimeout(timeout);
    }
  }

  async function flushConnectedSitePlayback(state) {
    if (state.sending || state.retryTimer || !state.current() || state.historyBlocked || !state.endpoint) return;
    const event = state.inFlight || state.pending;
    if (!event) return;
    if (!state.inFlight) {
      state.pending = null;
      state.inFlight = {...event,sequence:++state.sequence,retries:0};
    }
    const outgoing = state.inFlight;
    state.sending = true;
    const {ack,retry} = await postConnectedSitePlayback(state,outgoing);
    state.sending = false;
    if (!state.current()) return;
    if (ack) {
      state.sequence = Math.max(state.sequence,ack.sequence);
      state.inFlight = null;
      state.historyError.hidden = true;
      if (outgoing.event === 'playing') state.historyStarted = true;
      if (ack.played === true && markStonewardOfferPlayed(ack.offer_message_id)) {
        window.dispatchEvent(new Event('vp3:initiative-reply-updated'));
      }
      void flushConnectedSitePlayback(state);
    } else if (retry && outgoing.retries < 1) {
      outgoing.retries++;
      state.retryTimer = window.setTimeout(() => {
        state.retryTimer = 0;
        void flushConnectedSitePlayback(state);
      },1000);
    } else {
      state.historyBlocked = true;
      state.historyError.textContent = 'VP3 couldn’t confirm that your playback position was saved.';
      state.historyError.hidden = false;
    }
  }

  function queueConnectedSitePlayback(audio, state, event) {
    if (!state.current() || !state.ticket || !state.endpoint || state.historyBlocked || !state.observedPlaying) return;
    const snapshot = connectedSiteEventSnapshot(audio,event);
    if (!snapshot) return;
    if (!state.historyStarted && !state.inFlight && state.pending?.event === 'playing' && event !== 'playing') {
      // The first credible start must be submitted before position updates.
      void flushConnectedSitePlayback(state);
    }
    state.pending = snapshot;
    void flushConnectedSitePlayback(state);
  }

  function connectSiteAudioTracking(audio, state) {
    const rememberPosition = () => {
      if (audio.readyState < HTMLMediaElement.HAVE_METADATA) return;
      if (state.resumePosition > 0 && Number.isFinite(audio.duration)) {
        if (state.resumePosition < audio.duration) audio.currentTime = state.resumePosition;
        state.resumePosition = 0;
      }
      if (state.observedPlaying && !state.historyStarted && !state.inFlight && !state.pending) {
        queueConnectedSitePlayback(audio,state,'playing');
      }
    };
    audio.addEventListener('loadedmetadata',rememberPosition);
    audio.addEventListener('durationchange',rememberPosition);
    audio.addEventListener('playing',event => {
      if (!state.current()) { audio.pause(); return; }
      if (!event.isTrusted || audio.paused || !state.requested) return;
      state.observedPlaying = true;
      state.nextProgressAt = performance.now()+10000;
      queueConnectedSitePlayback(audio,state,'playing');
    });
    audio.addEventListener('timeupdate',event => {
      if (!audio.paused && !state.current()) {audio.pause();return;}
      if (!event.isTrusted || audio.paused || audio.seeking || activeAudio !== audio || performance.now() < state.nextProgressAt) return;
      state.nextProgressAt = performance.now()+10000;
      queueConnectedSitePlayback(audio,state,'progress');
    });
    audio.addEventListener('pause',event => {
      if (event.isTrusted && !audio.ended) queueConnectedSitePlayback(audio,state,'pause');
    });
    audio.addEventListener('ended',event => {
      if (!event.isTrusted || !state.current() || !state.observedPlaying || !audio.ended) return;
      queueConnectedSitePlayback(audio,state,'ended');
      if (state.queue && activeAudio === audio) playQueueOffset(audio,1);
    });
  }

  function bindConnectedSitePlayback(element, playback, queue) {
    if (!element?.isConnected || element.dataset.chatMessageRole !== 'assistant'
      || Number(element.dataset.chatConversationId) !== conversationId || !Number(cfg.userId)
      || historyParticipant || window.VP3ParticipantContinuity?.selectedContext?.()) return;
    const text = element.querySelector('.message-text');
    const input = Array.isArray(queue) ? queue : [playback];
    if (!text || element.querySelector('[data-connected-site-audio-card]') || input.length < 1 || input.length > 3) return;
    const tracks = input.map(connectedSitePlaybackTrack);
    if (tracks.some(track => !track) || new Set(tracks.map(track => track.track)).size !== tracks.length
      || tracks.some(track => track.artistSite.origin !== tracks[0].artistSite.origin)) return;

    const card = document.createElement('section');
    card.dataset.connectedSiteAudioCard = '';
    card.dataset.playerQueue = '';
    const isQueue = tracks.length > 1;
    card.className = isQueue ? 'chat-connected-site-queue' : 'chat-audio-card chat-connected-site-audio-card';
    card.setAttribute('aria-label',isQueue ? 'Stonefellow queue' : 'Stonefellow playback');
    if (isQueue) {
      card.dataset.connectedSiteQueue = '';
      const heading = document.createElement('h3');
      heading.textContent = 'Stonefellow queue';
      card.append(heading);
    }
    const owner = Number(cfg.userId), agent = Number(cfg.agentId || 0), cid = conversationId;
    const csrf = String(cfg.csrf || ''), binding = String(cfg.workingAttentionBinding || '');
    const endpoint = csrf ? connectedSitePlaybackEndpoint() : '';
    const current = () => {
      const live = window.STONEFELLOW_CHAT;
      return card.isConnected && thread.contains(card) && conversationId === cid
        && Number(live?.userId) === owner && Number(live?.agentId || 0) === agent
        && String(live?.csrf || '') === csrf && String(live?.workingAttentionBinding || '') === binding
        && !historyParticipant && !window.VP3ParticipantContinuity?.selectedContext?.();
    };
    for (const track of tracks) {
      const row = isQueue ? document.createElement('div') : card;
      row.className = 'chat-audio-card chat-connected-site-audio-card';
      if (isQueue) {
        row.setAttribute('role','group');
        row.setAttribute('aria-label',track.title);
      }
      addConnectedSiteAudio(row,track,{current,endpoint,csrf,queue:isQueue});
      if (isQueue) card.append(row);
    }
    text.after(card);
    attachAudioTracking(card);
  }

  function addConnectedSiteAudio(card, playback, context) {
    const {url,artistSite,position,ticket} = playback;
    const title = document.createElement('strong');
    title.textContent = playback.title;
    const source = document.createElement('a');
    source.href = artistSite.origin + '/';
    source.target = '_blank';
    source.rel = 'noopener noreferrer';
    source.textContent = artistSite.hostname;
    const caption = document.createElement('p');
    caption.textContent = playback.artist ? playback.artist + ' · ' : 'Stonefellow · ';
    caption.append(source);
    const audio = document.createElement('audio');
    audio.className = 'chat-audio-player';
    audio.preload = 'none';
    audio.crossOrigin = 'anonymous';
    audio.dataset.playerTitle = playback.title;
    audio.dataset.playerAlbum = [playback.artist, artistSite.hostname].filter(Boolean).join(' · ');
    audio.dataset.connectedSitePlayback = '';
    audio.dataset.queueIgnore = '';
    audio.dataset.mediaSinglePlay = '';
    audio.src = url.href;
    const retry = document.createElement('button');
    retry.type = 'button';
    retry.className = 'chat-player-retry';
    retry.textContent = 'Retry playback';
    retry.hidden = true;
    retry.addEventListener('click',() => requestAudioPlay(audio));
    const error = document.createElement('p');
    error.dataset.chatMediaStatus = '';
    error.setAttribute('role','status');
    error.hidden = true;
    const historyError = document.createElement('p');
    historyError.setAttribute('role','status');
    historyError.hidden = true;
    const controls = document.createElement('div');
    controls.className = 'chat-connected-site-playback-status';
    controls.append(error,retry,historyError);
    card.append(title,caption,audio,controls);
    const state = {
      ...context,ticket,sequence:0,nextProgressAt:0,resumePosition:position,requested:false,observedPlaying:false,
      historyStarted:false,historyBlocked:false,pending:null,inFlight:null,sending:false,retryTimer:0,retry,error,historyError
    };
    connectedSiteAudioStates.set(audio,state);
    connectSiteAudioTracking(audio,state);
  }

  function requestAudioPlay(audio) {
    const state = connectedSiteAudioStates.get(audio);
    if (state) {
      if (!state.current()) return;
      state.requested = true;
      if (audio.error || !state.retry.hidden) {
        if (Number.isFinite(audio.currentTime) && audio.currentTime > 0) state.resumePosition = audio.currentTime;
        showChatMediaError(audio,false);
        audio.load();
      }
    }
    void audio.play().catch(error => {
      if (state?.current() && error.name !== 'AbortError') showChatMediaError(audio,true);
    });
  }

  function clearConnectedSitePlayback(scope = thread, save = true) {
    scope.querySelectorAll('[data-connected-site-audio-card]').forEach(card => {
      card.querySelectorAll('audio[data-connected-site-playback]').forEach(audio => {
        const state = connectedSiteAudioStates.get(audio);
        if (state) {
          window.clearTimeout(state.retryTimer);
          // A final keepalive can advance a recorded session while the browser leaves Chat.
          if (save && state.current() && state.historyStarted && !state.historyBlocked && !audio.ended
            && (!audio.paused || state.pending?.event === 'pause')) {
            const pause = connectedSiteEventSnapshot(audio,'pause');
            if (pause) void postConnectedSitePlayback(state,{...pause,sequence:++state.sequence});
          }
        }
        window.dispatchEvent(new CustomEvent('vp3:audio-player-removed',{detail:audio}));
        audio.removeAttribute('src');
        audio.load();
      });
      card.remove();
    });
  }

  function initiativeIdentityMatchesV1() {
    const current=window.STONEFELLOW_CHAT;
    return Boolean(initiativePage.binding) && current && Number(current.userId)===initiativePage.owner
      && Number(current.agentId || 0)===initiativePage.agent && String(current.workingAttentionBinding || '')===initiativePage.binding
      && String(current.csrf || '')===initiativePage.csrf && String(current.endpoint || '')===initiativePage.endpoint;
  }

  function validInitiativeReplyV1(value) {
    return value && Number.isSafeInteger(value.message_id) && value.message_id>0
      && typeof value.reply_ref==='string' && /^[a-f0-9]{64}$/.test(value.reply_ref)
      && Number.isSafeInteger(value.revision) && value.revision>0;
  }

  function rememberParkedInitiativeReplyV1(cid,reply,text,automaticVoice=false) {
    if(cid!==conversationId||cid<1||!validInitiativeReplyV1(reply)||!text||text.length>32000
      ||!initiativeIdentityMatchesV1()||historyParticipant||window.VP3ParticipantContinuity?.selectedContext?.())return null;
    const record={binding:initiativePage.binding,conversation_id:cid,reply,text};
    const key=parkedReplyId(cid,reply.message_id);
    if(automaticVoice){
      const previous=parkedReplies.get(key);
      const priorKey=previous?.text===text&&previous.reply.reply_ref===reply.reply_ref&&previous.reply.revision===reply.revision
        ? previous.automatic_voice_request_id : null;
      record.automatic_voice_request_id=priorKey||globalThis.crypto?.randomUUID?.()
        ||('voice:'+Date.now().toString(36)+Math.random().toString(36).slice(2));
    }
    parkedReplies.set(key,record);
    saveParkedReplies();
    return record;
  }

  function showParkedReplyAfterSend(request, stale=false) {
    const record=request.parkedReply;
    if(!record||!privateParkedReplies(conversationId).includes(record))return false;
    if(stale){record.stale=true;saveParkedReplies();}
    request.parkedReplyInFlight=false;
    if(initiativeReplyTarget?.message_id===record.reply.message_id)clearInitiativeReplyV1();
    if(lastParticipantQuestion?.message===request.message)lastParticipantQuestion=null;
    request.visualTurn?.elements.forEach(element=>{if(!element.dataset.chatMessageId)element.remove();});
    keepDraft();
    renderParkedInitiativeRepliesV1();
    return true;
  }

  function parkComposerReplyV1(target,automaticVoice=false) {
    if(!target||target!==initiativeReplyTarget||busy||target.conversation_id!==conversationId)return false;
    const text=input.value.trim();
    const reply={message_id:target.message_id,reply_ref:target.reply_ref,revision:target.revision};
    const record=rememberParkedInitiativeReplyV1(conversationId,reply,text,automaticVoice);
    if(!record)return false;
    input.value='';composerDraftOrigin=null;autoSize();
    return showParkedReplyAfterSend({message:text,parkedReply:record},target.stale===true);
  }

  function parkCurrentProactiveReplyV1() {
    const target=initiativeReplyTarget,controls=window.VP3ConversationControls;
    return Boolean(target&&controls?.isSubmittingProactiveReply?.()&&controls.ownsProactiveReply?.(target.message_id)
      &&parkComposerReplyV1(target,true));
  }

  function removeParkedInitiativeReplyV1(record) {
    const key=parkedReplyId(record.conversation_id,record.reply.message_id);
    if(parkedReplies.get(key)!==record)return;
    if(initiativeReplyTarget?.message_id===record.reply.message_id&&initiativeReplyTarget.retry_message===record.text
      &&input.value.trim()===record.text){
      input.value='';composerDraftOrigin=null;autoSize();clearInitiativeReplyV1(true);
    }
    parkedReplies.delete(key);
    saveParkedReplies();
    renderParkedInitiativeRepliesV1();
  }

  function renderParkedInitiativeRepliesV1() {
    const records=privateParkedReplies(conversationId);
    const live=new Set();
    for(const record of records){
      if(pendingSend?.parkedReply===record&&pendingSend.parkedReplyInFlight)continue;
      const id=record.reply.message_id;
      const post=initiativePosts.get(id);
      const samePost=Boolean(post?.element.isConnected&&post.conversation_id===conversationId&&post.reply_ref===record.reply.reply_ref);
      const canRetry=samePost&&!post.unavailable&&!post.coordinationRedacted&&!record.stale;
      const host=samePost?(post.element.querySelector('.message-body')||post.element):thread;
      const previous=thread.querySelector('[data-parked-initiative-reply="'+id+'"]');
      const view=previous?._parkedReply===record&&previous.parentNode===host&&previous._canRetry===canRetry
        ?previous:document.createElement('section');
      if(view!==previous){
        previous?.remove();
        view.className='chat-initiative-parked-reply'+(samePost?'':' is-detached');
        view.dataset.parkedInitiativeReply=String(id);
        view.setAttribute('aria-label','Saved Agent reply');
        view._parkedReply=record;view._canRetry=canRetry;
        const heading=document.createElement('strong'),text=document.createElement('p'),actions=document.createElement('div');
        heading.textContent=canRetry?'Reply saved for retry':!samePost&&!record.stale?'Reply saved. Open the original post to retry.':'Reply saved. Retry is unavailable.';
        text.textContent=record.text;
        actions.className='chat-agent-actions';
        const current=()=>view.isConnected&&privateParkedReplies(conversationId).includes(record);
        const action=(label,handler)=>{
          const button=document.createElement('button');
          button.type='button';button.className='chat-agent-action';button.textContent=label;
          button.addEventListener('click',event=>{if(event.isTrusted&&current())handler(button);});
          actions.append(button);
        };
        if(canRetry)action('Retry reply',()=>{
          if(busy||initialRestorePending||restoringConversation||!contextReady
            ||initiativePosts.get(id)!==post||post.unavailable||record.stale)return;
          if(composerDraftValue().trim()||input.value.trim()||initiativeReplyTarget){
            recoveryStatus('Finish the current draft before retrying this reply.');return;
          }
          input.value=record.text;composerDraftOrigin={kind:'typed_draft',text:record.text};autoSize();
          selectInitiativeRetryV1(post,record.reply);
          input.focus();
        });
        if(!samePost&&!record.stale)action('Open original post',button=>void openParkedHistorySource(record,button));
        action('Copy reply',button=>{
          if(!navigator.clipboard?.writeText){recoveryStatus('Select the saved reply text to copy it.');return;}
          navigator.clipboard.writeText(record.text).then(()=>{if(current())button.textContent='Copied';})
            .catch(()=>recoveryStatus('Select the saved reply text to copy it.'));
        });
        action('Discard reply',()=>removeParkedInitiativeReplyV1(record));
        view.append(heading,text,actions);
        host.append(view);
      }
      live.add(view);
    }
    thread.querySelectorAll('[data-parked-initiative-reply]').forEach(view=>{if(!live.has(view))view.remove();});
  }

  function clearInitiativeReplyV1(persist=false) {
    initiativeReplyTarget=null;
    window.clearInterval(initiativeReplyFenceTimer);initiativeReplyFenceTimer=0;
    document.getElementById('chatInitiativeReplyCue')?.remove();
    thread.querySelectorAll('[data-initiative-reply-selected]').forEach(node=>node.removeAttribute('data-initiative-reply-selected'));
    if(persist)keepDraft();
  }

  function renderInitiativeReplyV1() {
    document.getElementById('chatInitiativeReplyCue')?.remove();
    if(!initiativeReplyTarget)return;
    const target=initiativeReplyTarget,post=initiativePosts.get(target.message_id);
    const cue=document.createElement('div');cue.id='chatInitiativeReplyCue';cue.className='chat-initiative-reply-cue';cue.setAttribute('role','status');
    const copy=document.createElement('div'),title=document.createElement('strong'),detail=document.createElement('span');
    title.textContent=target.unavailable?'This Agent update could not be verified':target.stale?'This Agent update changed':target.retry_message?'Retrying your earlier reply':'Replying to Agent update';
    detail.textContent=target.unavailable?'Its current status is unavailable. Your reply is kept.':target.stale?'Choose Reply on the current update, or remove this reply context.':target.excerpt;
    copy.append(title,detail);
    const cancel=document.createElement('button');cancel.type='button';cancel.textContent='×';cancel.setAttribute('aria-label','Remove Agent reply context');
    cancel.addEventListener('click',()=>{
      const parked=parkedReplies.get(parkedReplyId(conversationId,target.message_id));
      if(parked&&parked.text===target.retry_message&&input.value.trim()===parked.text){
        input.value='';composerDraftOrigin=null;autoSize();
      }
      clearInitiativeReplyV1(true);input.focus();
    });
    cue.append(copy);
    if(input.value.trim()&&(target.retry_message===input.value.trim()||target.stale)){
      const save=document.createElement('button');
      save.type='button';save.className='chat-initiative-save-reply';save.textContent='Save reply for later';
      save.addEventListener('click',event=>{
        if(event.isTrusted&&parkComposerReplyV1(target)){
          showChatTurnNotice('Your reply is saved with the original Agent update.');
        }
      });
      cue.append(save);
    }
    cue.append(cancel);form.before(cue);
    if(post?.element?.isConnected)post.element.dataset.initiativeReplySelected='true';
    if(!initiativeReplyFenceTimer)initiativeReplyFenceTimer=window.setInterval(()=>{
      if(initiativeReplyTarget&&!initiativeIdentityMatchesV1()){
        clearInitiativeReplyV1(true);initiativeReplyCandidate=null;
        recoveryStatus('The account or session changed. Refresh Chat before replying to that update.');
      }
    },250);
  }

  function chooseInitiativeReplyV1(post,stale=false,focus=true) {
    if(!initiativeIdentityMatchesV1()||!post.element.isConnected||!thread.contains(post.element)
      ||post.conversation_id!==conversationId||busy||restoringConversation||!contextReady)return;
    clearInitiativeReplyV1();
    initiativeReplyTarget={message_id:post.message_id,reply_ref:post.reply_ref,revision:post.revision,
      conversation_id:conversationId,excerpt:String(post.element.querySelector('.message-text')?.textContent || 'Saved Agent update').trim().slice(0,150),stale};
    renderInitiativeReplyV1();keepDraft();if(focus)input.focus();
  }

  function selectInitiativeRetryV1(post,reply) {
    clearInitiativeReplyV1();
    initiativeReplyTarget={...reply,conversation_id:conversationId,
      excerpt:String(post.element.querySelector('.message-text')?.textContent || '').trim().slice(0,150),
      retry_message:input.value.trim()};
    renderInitiativeReplyV1();keepDraft();
  }

  function announcementTrace(state,code,messageId) {
    window.VP3VoiceDiagnostics?.record('announcement',state,code,messageId);
  }

  function notifyProactiveVoiceQueue() {
    window.dispatchEvent(new Event('vp3:proactive-voice-queue-changed'));
  }

  function proactiveVoiceWaitReason() {
    if(document.hidden || !document.hasFocus() || thread.dataset.view!=='chat')return 'chat_not_focused';
    if (busy) return 'chat_busy';
    if (initiativeReplyTarget) return 'reply_selected';
    if (input.value.trim()) return 'draft_in_composer';
    return window.VP3InitiativeVoice?.liveBlockReason?.() || null;
  }

  function proactiveVoiceStatus() {
    const now=Date.now(), active=proactiveVoiceActive;
    const wait=proactiveVoiceWaitReason();
    return {
      activeMessageId:active && !active.discarded && active.current() ? active.messageId : null,
      browser:{
        focused:!document.hidden&&document.hasFocus()&&thread.dataset.view==='chat',
        draft:input.value.trim() ? (composerDraftOrigin?.kind==='restored_draft'&&composerDraftOrigin.text===input.value?'restored':'present') : 'empty',
        manualListening:Boolean(proactiveVoiceManuallyListening()),
        waitReason:wait,
      },
      pending:proactiveVoicePosts.filter(post=>now-post.receivedAt<=PROACTIVE_VOICE_MAX_AGE_MS&&post.current()).map((post,index)=>{
        const reason=wait || (active || index>0 ? 'another_announcement' : post.retryReason || null);
        return {messageId:post.messageId,state:reason?'waiting':'queued',reason,attempts:post.attempts,
          expiresAt:post.receivedAt+PROACTIVE_VOICE_MAX_AGE_MS};
      }),
    };
  }

  function clearProactiveVoiceQueue(code) {
    if (code && proactiveVoicePosts.length) announcementTrace('cancelled',code,proactiveVoicePosts.at(-1).messageId);
    proactiveVoicePosts.length = 0;
    if (proactiveVoiceActive) proactiveVoiceActive.discarded = true;
    clearTimeout(proactiveVoiceTimer);
    proactiveVoiceTimer = 0;
    notifyProactiveVoiceQueue();
  }

  function scheduleProactiveVoice(delay = 0) {
    if (!proactiveVoiceTimer && !proactiveVoiceActive && proactiveVoicePosts.length) {
      proactiveVoiceTimer = setTimeout(drainProactiveVoice,delay);
    }
  }

  function proactiveVoiceManuallyListening() {
    const controls = window.VP3ConversationControls;
    return controls?.isEnabled?.() && !controls.isProactivePostActive?.() && !controls.isReplyCapturePending?.();
  }

  async function drainProactiveVoice() {
    proactiveVoiceTimer = 0;
    if (proactiveVoiceActive) return;
    const voice = window.VP3InitiativeVoice;
    if (!voice?.acceptsLive?.()) { clearProactiveVoiceQueue(voice?.liveBlockReason?.() || 'voice_unavailable'); return; }
    while (proactiveVoicePosts.length) {
      const post = proactiveVoicePosts[0];
      const expired = Date.now() - post.receivedAt > PROACTIVE_VOICE_MAX_AGE_MS;
      if (!expired && post.current()) break;
      announcementTrace('cancelled',expired ? 'post_expired' : 'post_changed',post.messageId);
      proactiveVoicePosts.shift();
      notifyProactiveVoiceQueue();
    }
    const next = proactiveVoicePosts[0];
    if (!next) return;
    if (document.hidden || !document.hasFocus() || thread.dataset.view !== 'chat') {
      announcementTrace('waiting','chat_not_focused',next.messageId);
      return;
    }
    if (proactiveVoiceManuallyListening()) {
      clearProactiveVoiceQueue('manual_listening');
      return;
    }
    const reason = proactiveVoiceWaitReason();
    if (reason) {
      const state = ['no_speech_output','voice_unavailable'].includes(reason) ? 'blocked' : 'waiting';
      announcementTrace(state,reason,next.messageId);
      scheduleProactiveVoice(500);
      return;
    }
    proactiveVoicePosts.shift();
    proactiveVoiceActive = next;
    notifyProactiveVoiceQueue();
    let retryDelay = 0;
    try {
      const outcome = await voice.announceLive(next);
      if (outcome?.retry && !next.discarded && next.current() && Date.now() - next.receivedAt <= PROACTIVE_VOICE_MAX_AGE_MS) {
        next.attempts += 1;
        next.retryReason = outcome.reason;
        retryDelay = Math.min(6000,1000 * 2 ** Math.min(next.attempts - 1,3));
        proactiveVoicePosts.unshift(next);
        if (proactiveVoicePosts.length > PROACTIVE_VOICE_QUEUE_LIMIT) announcementTrace('cancelled','queue_full',proactiveVoicePosts.pop().messageId);
      }
    } catch (_) {
      // A canonical message remains available if the browser cannot play it.
    } finally {
      if (proactiveVoiceActive === next) proactiveVoiceActive = null;
      notifyProactiveVoiceQueue();
      scheduleProactiveVoice(retryDelay);
    }
  }

  function queueProactiveVoice(messageId,context,element,revision) {
    if (context.gmail_content_post_v1) return;
    const gmail = context.gmail_inbox_review_v1;
    const priorityEmail = context.source === 'agent_connection_gmail_inbox_update' && gmail?.priority_item === true
      && gmail.message_id === messageId && gmail.conversation_id === conversationId && gmail.agent_id === initiativePage.agent;
    const notice = priorityEmail || context.priority_adjustment === true || context.priority_opportunity === true || ['agent_initiative_morning_brief','agent_initiative_reminder'].includes(context.source);
    if ((!notice && !['agent_initiative','agent_coding_canvas'].includes(context.source)) || !initiativeIdentityMatchesV1()) return;
    const voice = window.VP3InitiativeVoice;
    const post = context.source === 'agent_initiative' ? initiativePosts.get(messageId) : null;
    const marker = context.source === 'agent_initiative' ? context.initiative_work : null;
    const card = context.source === 'agent_coding_canvas' ? context.coding_canvas_card_v1 : null;
    const initiativePost = marker?.owner_user_id === initiativePage.owner && marker?.agent_id === initiativePage.agent
      && marker?.conversation_id === conversationId;
    const canvasPost = card?.conversation_id === conversationId && card?.agent_id === initiativePage.agent
      && element.querySelector('.vp3-chat-app-result');
    const runId = notice ? messageId : initiativePost ? marker.run_id : canvasPost ? card.run_id : null;
    if (!Number.isSafeInteger(runId) || runId<1) {
      announcementTrace('blocked','post_unverified',messageId);return;
    }
    if (!voice?.acceptsLive?.()) {
      announcementTrace('blocked',voice?.liveBlockReason?.() || 'voice_unavailable',messageId);return;
    }
    if (proactiveVoiceManuallyListening()) {
      announcementTrace('blocked','manual_listening',messageId);return;
    }
    const cid = conversationId, postRevision = post?.revision;
    const current = () => initiativeIdentityMatchesV1() && contextReady && !initialRestorePending && !restoringConversation
      && revision === chatRevision && cid === conversationId && !historyParticipant && !window.VP3ParticipantContinuity?.selectedContext?.()
      && thread.contains(element) && (!post || (initiativePosts.get(messageId) === post && !post.unavailable
        && !post.coordinationRedacted && post.revision === postRevision));
    const ready = () => current() && !document.hidden && document.hasFocus() && thread.dataset.view === 'chat';
    let automaticTarget = null;
    const selectReply = reply => {
      if (!post || !ready() || initiativeReplyTarget || !validInitiativeReplyV1(reply) || reply.message_id !== messageId
        || reply.reply_ref !== post.reply_ref || reply.revision !== postRevision || !initiativeReplyStates.has(post.state)) return false;
      chooseInitiativeReplyV1(post,false,false);
      automaticTarget = initiativeReplyTarget;
      return automaticTarget?.message_id === messageId;
    };
    const clearReply = () => {
      if (automaticTarget && initiativeReplyTarget === automaticTarget && !pendingSend && !input.value.trim()) clearInitiativeReplyV1(true);
    };
    if (!current()) {
      announcementTrace('blocked',historyParticipant || window.VP3ParticipantContinuity?.selectedContext?.()
        ? 'participant_chat' : 'post_changed',messageId);
      return;
    }
    const requestId=globalThis.crypto?.randomUUID?.();
    if (!requestId) { announcementTrace('blocked','voice_unavailable',messageId); return; }
    if (proactiveVoicePosts.length === PROACTIVE_VOICE_QUEUE_LIMIT) announcementTrace('cancelled','queue_full',proactiveVoicePosts.shift().messageId);
    proactiveVoicePosts.push({runId,messageId,current,ready,selectReply:post ? selectReply : null,clearReply,notice,
      requestId,attempts:0,receivedAt:Date.now()});
    notifyProactiveVoiceQueue();
    announcementTrace('queued','post_queued',messageId);
    scheduleProactiveVoice();
  }

  window.addEventListener('stonefellow:chat-context-changing',() => clearProactiveVoiceQueue());
  window.addEventListener('vp3:participant-selection-changed',() => clearProactiveVoiceQueue());
  window.addEventListener('vp3:participant-task-context',() => clearProactiveVoiceQueue());
  window.addEventListener('focus',() => { notifyProactiveVoiceQueue(); scheduleProactiveVoice(); });
  window.addEventListener('blur',notifyProactiveVoiceQueue);
  input.addEventListener('input',notifyProactiveVoiceQueue);
  window.addEventListener('pagehide',() => clearProactiveVoiceQueue());
  window.addEventListener('stonefellow:agent-stop',() => clearProactiveVoiceQueue('playback_cancelled'));
  window.addEventListener('vp3:agent-auto-greet',event => {
    if (event.detail?.enabled === false) clearProactiveVoiceQueue('auto_greet_off');
  });
  window.addEventListener('stonefellow:agent-voice',event => {
    if (event.detail?.enabled === false) clearProactiveVoiceQueue('agent_voice_off');
  });
  document.addEventListener('visibilitychange',() => { notifyProactiveVoiceQueue(); if (!document.hidden) scheduleProactiveVoice(); });
  window.addEventListener('vp3:chat-canvas-view-changed',() => {
    if (thread.dataset.view === 'chat') scheduleProactiveVoice();
  });

  function restoreInitiativeReplyV1() {
    const saved=initiativeReplyCandidate;initiativeReplyCandidate=null;
    if(!saved)return;
    const post=validInitiativeReplyV1(saved.reply)?initiativePosts.get(saved.reply.message_id):null;
    if(saved.binding!==initiativePage.binding||!initiativeIdentityMatchesV1()||!post||post.reply_ref!==saved.reply.reply_ref){
      clearInitiativeReplyV1();
      if(validInitiativeReplyV1(saved.reply)&&initiativeIdentityMatchesV1()){
        initiativeReplyTarget={...saved.reply,conversation_id:conversationId,excerpt:'',stale:true};renderInitiativeReplyV1();
      }
      keepDraft();
      recoveryStatus('Your draft is kept. Its earlier Agent reply context is no longer available. Choose an update before replying.');return;
    }
    if(saved.retry&&!saved.stale&&input.value.trim()){selectInitiativeRetryV1(post,saved.reply);return;}
    chooseInitiativeReplyV1(post,saved.stale||post.revision!==saved.reply.revision||!initiativeReplyStates.has(post.state),false);
  }

  function initiativeReplyForSendV1(message) {
    const target=initiativeReplyTarget;
    if(!target)return null;
    if(!initiativeIdentityMatchesV1()){
      clearInitiativeReplyV1(true);recoveryStatus('The account or session changed. Refresh Chat before replying to that update.');return false;
    }
    const post=initiativePosts.get(target.message_id);
    const exactRetry=target.retry_message&&target.retry_message===String(message || '').trim();
    if(target.unavailable||post?.unavailable){
      renderInitiativeReplyV1();keepDraft();
      recoveryStatus('This Agent update could not be verified. Your reply is kept. Try again when its status is available.');return false;
    }
    if(target.stale||!post||post.conversation_id!==conversationId||post.reply_ref!==target.reply_ref
      ||(!exactRetry&&(post.revision!==target.revision||!initiativeReplyStates.has(post.state)))){
      target.stale=true;renderInitiativeReplyV1();keepDraft();
      recoveryStatus('That Agent update changed. Choose its current Reply action or remove the reply context before sending.');return false;
    }
    return {message_id:target.message_id,reply_ref:target.reply_ref,revision:target.revision};
  }

  // Older invitations remain part of the transcript. Only the latest open one gets a live, private shelf.
  let youtubeCheckInTimer, youtubeCheckInPost;
  function scheduleYoutubeCheckIn() {
    clearTimeout(youtubeCheckInTimer);
    youtubeCheckInTimer=setTimeout(()=>{
      const current=post=>!!post&&post.youtubeCheckIn&&post.state==='open'&&!post.unavailable
        &&initiativePosts.get(post.message_id)===post&&post.conversation_id===conversationId&&thread.contains(post.element)
        &&initiativeIdentityMatchesV1()&&!historyParticipant&&!window.VP3ParticipantContinuity?.selectedContext?.();
      const next=[...initiativePosts.values()].filter(current).sort((a,b)=>b.message_id-a.message_id)[0];
      if(next===youtubeCheckInPost)return;
      youtubeCheckInPost?.disposeShelf?.();
      youtubeCheckInPost=next;
      if(next)next.disposeShelf=window.VP3_CHAT_YOUTUBE_V1?.mountCheckIn?.(next,
        ()=>youtubeCheckInPost===next&&current(next),query=>stageSpecialistPrompt('Search YouTube for '+query,next.conversation_id));
    },0);
  }

  // The first request approves the saved suggestion. Only its returned job
  // may be advanced. The ordinary Chat draft and Reply stay independent.
  function imageSuggestionButtonV1(actions,element,cid,messageId,binding){
    const button=document.createElement('button');
    button.type='button';button.className='chat-agent-action';button.textContent='Generate image';
    const status=document.createElement('span');
    status.setAttribute('role','status');status.hidden=true;
    actions.prepend(button,status);
    button.addEventListener('click',async event=>{
      const start=binding();
      const current=()=>thread.contains(element)&&element.contains(button)&&conversationId===cid
        &&initiativeIdentityMatchesV1()&&start.current();
      if(!event.isTrusted||button.disabled||!current())return;
      const scope={...initiativePage,cid};
      const trace=openTurnTrace('image');
      trace?.event('image.submit',{route:'suggestion'});
      button.disabled=true;button.textContent='Queuing image…';
      status.hidden=true;
      let job;
      try{
        if(!window.VP3ImageConceptAction)throw new Error('Image controls did not load. Reopen Chat to restore them.');
        let state=await window.VP3ImageConceptAction(scope,start.action,{message_id:messageId,...start.fields});
        if(!current())return;
        job=state.generation_id;
        let lastStage='';
        const show=()=>{
          if(lastStage!==state.status&&trace){
            const stage=['completed','queued','generating','failed','cancelled','paused'].includes(state.status)?state.status:'unknown';
            trace.event(({completed:'image.done',queued:'image.queued',failed:'image.failed',cancelled:'image.cancelled'})[stage]||'image.progress',{stage});
            lastStage=stage;
          }
          button.textContent=({completed:'Image created',queued:'Image queued',generating:'Creating image…',
            failed:'Image failed',cancelled:'Image cancelled',paused:'Image paused'})[state.status]||'Check Image History';
          status.textContent=state.message||'';status.hidden=!status.textContent;
        };
        show();
        for(let attempt=0;job&&attempt<40&&['queued','generating'].includes(state.status);attempt++){
          if(attempt||state.status==='generating')await new Promise(resolve=>setTimeout(resolve,3000));
          if(!current())return;
          state=await window.VP3ImageConceptAction(scope,'advance_concept',{message_id:messageId,generation_id:job});
          if(!current()||state.generation_id!==job)return;
          show();
        }
        if(state.status==='completed')void syncConversationMessagesV101(cid)?.catch(()=>{});
        else if(job&&['queued','generating'].includes(state.status)){
          trace?.event('image.retry',{reason:'check_status'});
          button.disabled=false;button.textContent='Check image status';
        }
      }catch(error){
        if(!current())return;
        trace?.event('image.failed',traceFailure(error,job?'worker':'queue'));
        button.disabled=false;button.textContent=job?'Check image status':'Generate image';
        status.textContent=error.message;status.hidden=false;
      }
    });
    return {button,status};
  }

  function renderInitiativePostV1(post) {
    if(post.youtubeCheckIn)scheduleYoutubeCheckIn();
    const labels={discussed:'Discussed',queued:'Private work queued',deferred:'Deferred',declined:'Declined',
      owner_resolved:'Marked resolved by you',completed:'Private work completed',stale:'Follow-through needs review'};
    if(post.mediaOffer)Object.assign(labels,{declined:'Skipped',owner_resolved:post.namedMediaOffer&&!post.nativeTrackOffer?'Play requested':'Response recorded',
      completed:'Play requested'});
    if(post.stonewardOffer)Object.assign(labels,{owner_resolved:'Ready to play',completed:'Ready to play'});
    if(post.stonewardPlayed)Object.assign(labels,{owner_resolved:'Played',completed:'Played'});
    const status=post.unavailable?'Status could not be verified.':post.recoverable&&['queued','stale'].includes(post.state)
      ?post.child_execution_state?'Private work interrupted. Reply to review or retry.':'Follow-through needs review'
      :post.state==='open'&&post.coordinationQuestion?'Awaiting your reply':labels[post.state] || '';
    if(post.status.textContent!==status)post.status.textContent=status;
    if(post.unavailable||!initiativeReplyStates.has(post.state)||post.element.querySelector('[data-initiative-action-reply]')){
      post.replyButton?.remove();post.replyButton=null;
    }else if(!post.replyButton){
      const button=document.createElement('button');button.type='button';button.className='chat-agent-action';
      button.dataset.initiativeReply=String(post.message_id);button.textContent='Reply';
      button.addEventListener('click',event=>{
        const voice=event.detail!==0&&window.VP3TaskDictationV1&&(window.SpeechRecognition||window.webkitSpeechRecognition);
        if(voice&&(busy||input.value.trim())){recoveryStatus('Your draft is kept. Send or clear it before using the microphone.');return;}
        chooseInitiativeReplyV1(post,false,!voice);
        if(!voice||initiativeReplyTarget?.message_id!==post.message_id)return;
        const revision=post.revision;
        const live=()=>initiativeReplyTarget?.message_id===post.message_id&&post.revision===revision&&!post.unavailable&&thread.contains(post.element)&&initiativeIdentityMatchesV1();
        window.VP3TaskDictationV1.capture({current:live,onStatus:recoveryStatus,onText:(text,final)=>{
          if(final&&live()&&!busy&&!input.value.trim())void sendMessage(text);
        }});
      });
      post.actions.append(button);post.replyButton=button;
    }
    if(post.imageConcept && post.state==='open' && !post.unavailable){
      if(!post.generateButton){
        const control=imageSuggestionButtonV1(post.actions,post.element,post.conversation_id,post.message_id,()=>{
          const revision=post.revision;
          return {action:'generate_concept',fields:{revision,reply_ref:post.reply_ref},
            current:()=>post.revision===revision&&post.state==='open'&&!post.unavailable};
        });
        post.generateButton=control.button;post.generateStatus=control.status;
      }
    }else if(post.generateButton){
      post.generateButton.remove();post.generateStatus.remove();post.generateButton=null;
    }
    if(post.quickActions){
      post.quickActions.remove();post.quickActions=null;
    }
    if(post.replyButton&&(window.VP3TaskDictationV1||post.nativeTrackOffer||post.coordinationQuestion)){
      const quick=document.createElement('span');quick.className='vp3-task-chat-actions';
      const respond=text=>{
        if(busy||input.value.trim()){recoveryStatus('Your draft is kept. Send or clear it before using a quick reply.');return;}
        chooseInitiativeReplyV1(post,false,false);
        if(initiativeReplyTarget?.message_id===post.message_id)void sendMessage(text);
      };
      const add=(label,fn)=>{const b=document.createElement('button');b.type='button';b.textContent=label;b.addEventListener('click',event=>{if(event.isTrusted&&!post.unavailable&&initiativeReplyStates.has(post.state))fn();});quick.append(b);};
      const text=String(post.element.querySelector('.message-text')?.textContent||'');
      if(post.nativeTrackOffer&&post.state==='open'){
        add('Play song',()=>respond('Play it'));
        add('Make a playlist from this song',()=>respond('More like this'));
      }else if(post.coordinationQuestion&&/(?:^|[.!]\s|\n)\s*(?:would|do|did|does|can|could|should|shall|will|are|is|have|has)\b[^?]*\?\s*$/i.test(text)){
        for(const [label,answer] of [['Yes','Yes'],['No thanks','No thanks'],['Later','Let’s revisit this later']])add(label,()=>respond(answer));
      }
      post.replyButton.textContent=window.VP3TaskDictationV1&&(window.SpeechRecognition||window.webkitSpeechRecognition)?'🎤 Reply':'Reply';
      post.replyButton.title='Reply to this post. Press Enter to type.';
      if(post.coordinationQuestion&&!post.nativeTrackOffer&&post.state==='open'){
        const options=document.createElement('details');options.className='vp3-chat-follow-options';
        const summary=document.createElement('summary');summary.textContent='More';options.append(summary);
        for(const [label,draft] of [['Continue this','Continue this with the next useful step.'],
          ['Why this?','What changed and why did you bring this to me?'],
          ['Keep me updated','Keep me updated when something important changes on this.'],
          ['Handle this','Prepare the next step for my review. Do not send or publish anything.'],
          ['Already handled','I already handled this. Close this discussion.']]){
          const option=document.createElement('button');option.type='button';option.textContent=label;
          option.title='Review in the composer before sending';
          option.addEventListener('click',event=>{
            if(!event.isTrusted||post.unavailable||post.state!=='open'||!post.element.isConnected||busy||input.disabled||
              input.value.trim()||initiativeReplyTarget||historyParticipant||window.VP3ParticipantContinuity?.selectedContext?.()||
              window.VP3ChatSources?.hasSelection?.()){recoveryStatus('Finish your current draft before choosing another reply.');return;}
            chooseInitiativeReplyV1(post,false,false);
            if(initiativeReplyTarget?.message_id!==post.message_id)return;
            options.open=false;input.value=draft;composerDraftOrigin={kind:'typed_draft',text:draft};
            input.dispatchEvent(new Event('input',{bubbles:true}));input.focus();
          });
          options.append(option);
        }
        quick.append(options);
      }
      post.actions.insertBefore(quick,post.replyButton);post.quickActions=quick;
      post.element.querySelector('[data-task-voice-reply]')?.remove();
    }
    if(parkedReplies.size&&!restoringConversation)renderParkedInitiativeRepliesV1();
  }

  window.addEventListener('vp3:task-controls-ready',()=>{for(const post of initiativePosts.values())renderInitiativePostV1(post);});

  function hideCoordinationPostV1(post) {
    const redact = element => {
      const body=element.querySelector('.message-body');
      const text=body?.querySelector('.message-text');
      if(!text)return;
      text.textContent='The information behind this Top of Mind finding is no longer available.';
      clearConnectedSitePlayback(body,false);
      for(const child of [...body.children]){
        if(!child.matches('.message-role, .message-text'))child.remove();
      }
    };
    redact(post.element);
    for(const reply of thread.querySelectorAll('[data-coordination-reply-origin="'+post.message_id+'"]'))redact(reply);
    post.coordinationRedacted=true;
  }

  // Resolve song details only in the uploader's current private Main Feed.
  function bindMusicFolderReviewV1(element) {
    const message=Number(element.dataset.chatMessageId),conversation=conversationId;
    const body=element.querySelector('.message-body'),text=element.querySelector('.message-text');
    const owner=Number(cfg.userId),csrf=cfg.csrf;
    const live=()=>conversationId===conversation&&Number(cfg.userId)===owner&&csrf===cfg.csrf&&thread.contains(element)
      &&!historyParticipant&&!window.VP3ParticipantContinuity?.selectedContext?.();
    if(!body||!text||!Number.isSafeInteger(message)||message<1||!live())return;
    const card=document.createElement('section');
    card.className='music-folder-card';
    const add=(tag,label,parent=card)=>{
      const node=document.createElement(tag);
      node.textContent=label;
      parent.append(node);
      return node;
    };
    const button=(parent,label,action)=>{
      const node=add('button',label,parent);
      node.type='button';
      node.onclick=()=>{node.disabled=true;void load(action);};
    };
    async function load(action) {
      if(!live())return;
      try {
        const response=await fetch(new URL('api/music-folder-v1.php',location.href),{
          method:'POST',credentials:'same-origin',redirect:'error',
          body:new URLSearchParams({action,owner,csrf_token:csrf,message,conversation})});
        const data=await response.json();
        if(!live())return;
        if(!response.ok||!data.ok||!Number.isSafeInteger(data.workspace_id)||!Number.isSafeInteger(data.track_id))throw new Error();
        card.replaceChildren();
        add('small',data.reviewed?'Music upload · Reviewed':'New music upload · Needs review');
        add('strong',data.title);
        add('span',data.workspace+(data.published?' · Published':' · Unpublished draft'));
        const actions=add('div','');
        const link=add('a',data.reviewed?'Open song':'Review song',actions);
        link.href=new URL('music-library.php?workspace='+data.workspace_id+'&tab=tracks&edit='+data.track_id+'#editor',location.href).href;
        if(!data.reviewed)button(actions,'Mark reviewed','reviewed');
      } catch {
        if(!live())return;
        card.replaceChildren();
        add('span','Music upload review unavailable.');
        button(card,'Try again','review');
      }
      text.hidden=true;
      text.after(card);
    }
    void load('review');
  }

  function bindTaskControlsV1(element,context) {
    const mid=Number(element?.dataset.chatMessageId),cid=conversationId;
    if(!Number.isSafeInteger(mid)||mid<1)return;
    const live=()=>initiativeIdentityMatchesV1()&&conversationId===cid&&thread.contains(element)
      &&!historyParticipant&&!window.VP3ParticipantContinuity?.selectedContext?.();
    const hooks={messageId:mid,scope:{owner:Number(cfg.userId),agent:Number(cfg.agentId||0),cid},current:live,
      result:data=>{
        if(!live())return;
        for(const [id,role,text] of [[data.user_message_id,'user',data.reply_text],[data.message_id,'assistant',data.message]]){
          if(!Number.isSafeInteger(id)||id<1||thread.querySelector('[data-chat-message-id="'+id+'"]'))continue;
          const node=addMessage(role,text||'Response saved');bindStoredMessagePa3(node,id,null,role);
        }
      },
      voice:(notice,target)=>{
        if(!live()||busy||input.value.trim()){notice('Your draft is kept. Send or clear it before replying by voice.');return;}
        window.VP3TaskDictationV1?.capture({current:live,onStatus:notice,onText:(text,final)=>{notice(text);if(final&&live()&&!busy&&!input.value.trim())void sendMessage((target?.id?'For '+(target.kind==='list'?'my list “'+target.title+'”':target.kind+' #'+target.id)+': ':'')+text);}});
      }};
    element._vp3TaskControlsBinding=[context,hooks];window.VP3TaskChatActionsV1?.bind(element,context,hooks);
  }

  function bindCoordinationReplyV1(element, context) {
    if(context.source==='music_hosting_v1')hostingActivity?.refresh(true);
    if(context.source==='music_folder_review_v1')bindMusicFolderReviewV1(element);
    bindTaskControlsV1(element,context);
    const root=context.initiative_followthrough?.message_id;
    if(context.coordination_reply && Number.isSafeInteger(root) && root>0)element.dataset.coordinationReplyOrigin=String(root);
  }

  function applyInitiativeFollowthroughV1(value,verifiedProjection=false) {
    if(!initiativeIdentityMatchesV1()||!validInitiativeReplyV1(value)||value.owner_user_id!==initiativePage.owner
      ||value.agent_id!==initiativePage.agent||value.conversation_id!==conversationId
      ||!Number.isSafeInteger(value.run_id)||value.run_id<1||!initiativeStates.has(value.state)
      ||!Number.isSafeInteger(value.reply_message_id)||value.reply_message_id<0
      ||!Number.isSafeInteger(value.continuation_run_id)||value.continuation_run_id<0)return false;
    if(value.reply_message_id===0&&(value.state!=='open'||value.revision!==1||value.continuation_run_id!==0))return false;
    const post=initiativePosts.get(value.message_id);
    const prior=initiativeOutcomes.get(value.message_id);
    // An authenticated current-state projection can supply the first complete
    // receipt binding after a reload whose history contains only the root.
    const sameExecutionCompletion=post?.state==='queued' && value.state==='completed' && post.revision===value.revision
      && (prior?.state==='queued' && prior.revision===value.revision
        && prior.reply_ref===value.reply_ref && prior.run_id===value.run_id && prior.reply_message_id===value.reply_message_id
        && prior.continuation_run_id>0 && prior.continuation_run_id===value.continuation_run_id
        || !prior&&verifiedProjection&&value.reply_message_id>0&&value.continuation_run_id>0);
    if(!post||post.reply_ref!==value.reply_ref||post.run_id!==value.run_id||value.revision<post.revision
      ||(value.revision===post.revision&&value.state!==post.state&&!sameExecutionCompletion))return false;
    if(prior&&(value.revision<prior.revision||(value.revision===prior.revision&&value.state!==prior.state&&!sameExecutionCompletion)))return false;
    initiativeOutcomes.set(value.message_id,{...value});
    if(value.revision>post.revision||value.state==='completed'){post.recoverable=false;post.child_execution_state='';}
    post.revision=value.revision;post.state=value.state;renderInitiativePostV1(post);
    const ownPending=initiativeReplyTarget&&pendingSend?.initiativeReply?.message_id===post.message_id
      &&pendingSend.initiativeReply.reply_ref===initiativeReplyTarget.reply_ref;
    const exactRetry=initiativeReplyTarget?.retry_message&&initiativeReplyTarget.retry_message===input.value.trim();
    if(initiativeReplyTarget?.message_id===post.message_id&&!initiativeReplyTarget.stale&&!ownPending&&!exactRetry
      &&(initiativeReplyTarget.revision!==post.revision||!initiativeReplyStates.has(post.state))){
      initiativeReplyTarget.stale=true;renderInitiativeReplyV1();keepDraft();
    }
    return true;
  }

  function bindInitiativeWorkV1(element, context) {
    if(element&&context.source==='specialist_event_v1'){
      element.querySelector('[data-finding-reply]')?.remove();
      if(context.finding_question_v2===true&&!context.specialist_history_v1){
        const id=Number(element.dataset.chatMessageId),cid=conversationId;
        if(!initiativeIdentityMatchesV1()||!Number.isSafeInteger(id)||id<1||!cid||historyParticipant)return;
        const actions=document.createElement('div'),button=document.createElement('button');
        actions.className='chat-agent-actions';actions.dataset.findingReply=String(id);
        button.type='button';button.className='chat-agent-action';button.textContent='Reply';
        button.addEventListener('click',()=>{
          if(!element.isConnected||!thread.contains(element)||conversationId!==cid||!initiativeIdentityMatchesV1()
            ||busy||restoringConversation||!contextReady||historyParticipant||window.VP3ParticipantContinuity?.selectedContext?.())return;
          if(initiativeReplyTarget){
            showChatTurnNotice('Finish or clear the selected reply before answering this question. Your draft is kept.');return;
          }
          const draft='Regarding question #'+id+' — '+input.value.replace(/^Regarding question #[1-9]\d* —\s*/u,'');
          if(input.maxLength>0&&draft.length>input.maxLength){
            showChatTurnNotice('Shorten your draft before replying to this question.');return;
          }
          input.value=draft;composerDraftOrigin={kind:'typed_draft',text:draft};
          input.dispatchEvent(new Event('input',{bubbles:true}));input.focus();
        });
        actions.append(button);element.querySelector('.message-text').after(actions);
        return;
      }
      const previous=element.querySelector('[data-image-opportunity]');
      const revision=context.image_opportunity_v1;
      // Keep a matching in-flight control intact. Detaching a replaced one
      // also disqualifies its late async callbacks in imageSuggestionButtonV1.
      if(previous&&previous._opportunityRevision===revision)return;
      previous?.remove();
      const id=Number(element.dataset.chatMessageId),cid=conversationId;
      if(!revision||!Number.isSafeInteger(id)||id<1||!cid)return;
      const actions=document.createElement('div');
      actions._opportunityRevision=revision;
      actions.className='chat-agent-actions';actions.dataset.imageOpportunity=String(id);
      imageSuggestionButtonV1(actions,element,cid,id,()=>({action:'generate_opportunity',
        fields:{opportunity_revision:context.image_opportunity_v1},current:()=>true}));
      element.querySelector('.message-text').after(actions);
      return;
    }
    const {initiative_work:marker,source,coordination_report:coordination,coordination_question:coordinationQuestion}=context;
    if (!element || !marker
        || !Number.isSafeInteger(marker.run_id) || marker.run_id < 1
        || marker.owner_user_id !== Number(cfg.userId) || marker.agent_id !== Number(cfg.agentId || 0)
        || marker.conversation_id !== conversationId) return;
    const owner = Number(cfg.userId), agent = Number(cfg.agentId || 0), cid = conversationId;
    const current = () => element.isConnected && thread.contains(element) && conversationId === cid
      && Number(window.STONEFELLOW_CHAT?.userId) === owner && Number(window.STONEFELLOW_CHAT?.agentId || 0) === agent
      && String(window.STONEFELLOW_CHAT?.workingAttentionBinding || '') === String(cfg.workingAttentionBinding || '');
    const actions = document.createElement('div');
    actions.className = 'chat-agent-actions';
    actions.dataset.initiativeReviewActions = String(marker.run_id);
    const seen = new Set();
    for (const item of (Array.isArray(marker.review_actions)?marker.review_actions:[]).slice(0, 8)) {
      if (!item || !['product', 'screen', 'mission', 'marketing', 'research'].includes(item.tool)
          || typeof item.source_id !== 'string' || typeof item.source_revision !== 'string'
          || !/^[a-f0-9]{64}$/.test(item.source_revision)) continue;
      const validId = item.tool === 'product' || item.tool === 'research'
        ? /^[1-9][0-9]*$/.test(item.source_id) && Number.isSafeInteger(Number(item.source_id))
        : item.tool === 'marketing'
          ? /^[1-9][0-9]*-[1-9][0-9]*$/.test(item.source_id) && item.source_id.split('-').every(id => Number.isSafeInteger(Number(id)))
          : /^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i.test(item.source_id);
      const key = item.tool + ':' + item.source_id;
      if (!validId || seen.has(key)) continue;
      seen.add(key);
      const button = document.createElement('button');
      button.type = 'button';
      button.dataset.initiativeReview = item.tool;
      button.textContent = {product:'Review listing draft', marketing:'Review marketing draft', screen:'Review image edit', mission:'Review decision brief', research:'Open result'}[item.tool];
      button.addEventListener('click', () => {
        if (!current()) { button.disabled = true; return; }
        if (item.tool === 'research') {
          if (typeof window.VP3MediaResearchV1?.openResult !== 'function') {
            button.textContent = 'Result unavailable'; button.disabled = true; return;
          }
          void window.VP3MediaResearchV1.openResult({kind:'initiative',run_id:Number(item.source_id)}, {resultHash:item.source_revision});
          return;
        }
        if (typeof window.VP3InitiativeWorkbench?.open !== 'function') {
          button.textContent = 'Review unavailable'; button.disabled = true; return;
        }
        window.VP3InitiativeWorkbench.open(item.tool, item.source_id, item.source_revision);
      });
      actions.appendChild(button);
    }
    const followthrough=marker.followthrough,messageId=Number(element.dataset.chatMessageId);
    if (coordination && context.gmail_content_post_v1 && Number.isSafeInteger(messageId) && messageId > 0) {
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'chat-agent-action';
      button.textContent = 'Open source email';
      button.addEventListener('click',event => {
        if (!event.isTrusted || !current()) return;
        const opened = window.VP3GmailInboxInitialV1?.openReportedItem(messageId,cid);
        button.textContent = opened ? 'Open source email' : 'Email unavailable · retry';
      });
      actions.append(button);
    }
    if(source==='agent_initiative'&&initiativeIdentityMatchesV1()&&Number.isSafeInteger(messageId)&&messageId>0
      &&validInitiativeReplyV1({...followthrough,message_id:messageId})&&initiativeStates.has(followthrough.state)){
      const status=document.createElement('small');status.className='chat-initiative-followthrough-state';status.dataset.initiativeFollowthroughState=String(messageId);actions.append(status);
      const primary=context.coordination_primary;
      const stonewardOffer=coordinationQuestion&&/^media:stoneward(?:[_-]resume)?:/.test(primary||'');
      const namedMediaOffer=stonewardOffer||(coordinationQuestion&&/^media:(resume|track|youtube):/.test(primary||''));
      const mediaOffer=namedMediaOffer||(coordinationQuestion&&['casual:media','casual:music','casual:youtube','casual:youtube_history'].includes(primary));
      const post={message_id:messageId,owner_user_id:owner,agent_id:agent,conversation_id:cid,run_id:marker.run_id,
        reply_ref:followthrough.reply_ref,revision:followthrough.revision,state:followthrough.state,element,actions,status,coordination,coordinationQuestion,
        imageConcept:context.image_concept===true,nativeTrackOffer:coordinationQuestion&&/^media:track:[1-9][0-9]*$/.test(primary||''),
        youtubeCheckIn:coordinationQuestion&&['casual:youtube','casual:youtube_history','casual:media'].includes(primary),
        mediaOffer,namedMediaOffer,stonewardOffer,stonewardPlayed:stonewardOffer&&context.stoneward_played===true};
      initiativePosts.set(messageId,post);renderInitiativePostV1(post);
      const outcome=initiativeOutcomes.get(messageId);if(outcome)applyInitiativeFollowthroughV1(outcome);
    }
    if (actions.children.length) (element.querySelector('.message-body') || element).appendChild(actions);
  }

  const productLaunchActions = {
    listing_review:['Review product listing','product'],
    listing_unavailable:['Review listing setup','product'],
    photo_needed:['Choose a photo for marketing','product'],
    marketing_review:['Review product marketing','photo'],
    design_review:['Design promotion in Canvas','draft'],
    image_pending:['View image progress','creative'],
    creative_ready:['Review creative in Canvas','creative'],
    creative_failed:['Review image job in Canvas','creative'],
    publication_review:['Review promotion in Canvas','creative'],
    published:['Open published promotion in Canvas','creative'],
    paused:['Open paused promotion in Canvas','creative'],
    promotion_outcomes:['Review this creative in Canvas','creative']
  };

  function bindProductLaunchV1(element, marker) {
    if (!element || !marker || !initiativeIdentityMatchesV1() || marker.owner_user_id !== initiativePage.owner
      || marker.agent_id !== initiativePage.agent || marker.conversation_id !== conversationId
      || !Number.isSafeInteger(marker.product_id) || marker.product_id < 1
      || typeof marker.stage !== 'string' || !Object.hasOwn(productLaunchActions, marker.stage)) return;
    const [label, target] = productLaunchActions[marker.stage];
    if (target !== 'product' && (typeof marker.source_id !== 'string' || !/^[1-9][0-9]*$/.test(marker.source_id)
      || !Number.isSafeInteger(Number(marker.source_id)))) return;
    if (['draft','creative'].includes(target) && (typeof marker.draft_id !== 'string' || !/^[a-f0-9]{64}$/.test(marker.draft_id))) return;
    if (target === 'creative' && (typeof marker.creative_id !== 'string' || !/^[a-f0-9]{32}$/.test(marker.creative_id))) return;
    const actions = document.createElement('div');
    actions.className = 'chat-agent-actions';
    const button = document.createElement('button');
    button.type = 'button';
    button.dataset.productLaunch = marker.stage;
    button.textContent = label;
    button.addEventListener('click', () => {
      if (!element.isConnected || !thread.contains(element) || conversationId !== marker.conversation_id
        || !initiativeIdentityMatchesV1()) { button.disabled = true; return; }
      if (initialRestorePending || restoringConversation || !contextReady) return;
      if (window.VP3InitiativeWorkbench?.openProductLaunch?.(marker) !== true) {
        button.textContent = 'Launch review unavailable';
        button.disabled = true;
      }
    });
    actions.appendChild(button);
    (element.querySelector('.message-body') || element).appendChild(actions);
  }

  /** Render the server's frozen action, alongside the Agent's natural reply.
   * This is a review projection, never a client-side executor or approval. */
  function bindInitiativeActionV1(element, action, outcome) {
    if(!element||!initiativeIdentityMatchesV1()||!validInitiativeReplyV1(outcome)
      ||outcome.owner_user_id!==initiativePage.owner||outcome.agent_id!==initiativePage.agent||outcome.conversation_id!==conversationId
      ||!action||!Number.isSafeInteger(action.run_id)||action.run_id<1||typeof action.plan_hash!=='string'||!/^[a-f0-9]{64}$/.test(action.plan_hash)
      ||action.effect_class!=='private_record'||action.review_required!==true||!['approval_pending','completed','cancelled'].includes(action.status)
      ||!Number.isSafeInteger(action.receipt_id)||action.receipt_id<0||action.status==='completed'&&action.receipt_id<1
      ||!action.arguments||typeof action.arguments!=='object'||Array.isArray(action.arguments))return;
    const names={'task.create':'Create task','task.set_status':'Update task status','task_list.create':'Create list','task_list.add':'Add to list',
      'reminder.create':'Create reminder','reminder.update':'Update reminder','reminder.complete':'Complete reminder occurrence',
      'reminder.snooze':'Snooze reminder occurrence','reminder.dismiss':'Dismiss reminder occurrence','reminder.cancel':'Cancel reminder series','reminder.delete':'Delete reminder',
      'proposal.revisit.create':'Schedule one-time revisit','proposal.revisit.update':'Reschedule revisit','proposal.revisit.cancel':'Cancel scheduled revisit',
      'calendar.create':'Create calendar event','calendar.update':'Update calendar event','calendar.cancel':'Cancel calendar event'};
    if(!Object.hasOwn(names,action.adapter))return;
    const targets=action.targets??[];
    if(!Array.isArray(targets)||targets.length>8||targets.some(target=>!target||typeof target.ref!=='string'
      ||!/^(?:task|task-list|reminder|calendar:event):[1-9][0-9]*(?:@[0-9]{8}T[0-9]{6}Z)?$/.test(target.ref)
      ||typeof target.title!=='string'||target.title.length>1000))return;
    const labels={condition:'Condition',milestone:'Milestone',focus:'Revisit focus',followup_id:'Follow-up reminder',title:'Title',name:'List',task_id:'Task',list_id:'List',status:'Status',target_ref:'Record',minutes:'Minutes',
      schedule:'Schedule',event:'Event',description:'Description',location:'Location',timezone:'Time zone',date:'Date',start_local:'Local time',
      start_time:'Start time',end_time:'End time',end_date:'End date',all_day:'All day',recurrence:'Repeat',delivery:'Delivery',agent_notifications:'Agent updates',
      frequency:'Frequency',interval:'Interval',weekdays:'Days',until:'Until',count:'Occurrences',mode:'Mode',text:'Text',voice:'Voice',days:'Days',type:'Type'};
    const entries=[];
    const collect=(object,prefix='',depth=0)=>{
      if(depth>3||!object||typeof object!=='object'||Array.isArray(object))return false;
      for(const [key,value] of Object.entries(object)){
        if(!Object.hasOwn(labels,key)||entries.length>=35)return false;
        const label=prefix?prefix+' · '+labels[key]:labels[key];
        if(value&&typeof value==='object'&&!Array.isArray(value)){if(!collect(value,label,depth+1))return false;}
        else{
          const scalar=item=>item===null||typeof item==='boolean'||typeof item==='string'&&item.length<=10000||typeof item==='number'&&Number.isSafeInteger(item);
          if(Array.isArray(value)?value.length>14||!value.every(scalar):!scalar(value))return false;
          const milestoneNames={mission_completed:'Mission completed'};
          const format=item=>key==='milestone'&&Object.hasOwn(milestoneNames,item)?milestoneNames[item]:item===null?'None':item===true?'Yes':item===false?'No':String(item);
          entries.push([label,Array.isArray(value)?value.map(format).join(', '):format(value)]);
        }
      }
      return true;
    };
    if(!collect(action.arguments)||!entries.length)return;
    // Only one pending review exists for a proposal. A replacement cannot
    // leave an older card offering approval for a different frozen action.
    for(const prior of thread.querySelectorAll('[data-initiative-action-proposal="'+outcome.message_id+'"]')){
      if(prior.dataset.initiativeActionRun===String(action.run_id)||prior.dataset.initiativeActionStatus!=='approval_pending')continue;
      prior.dataset.initiativeActionStatus='cancelled';prior.querySelector('[data-initiative-action-status]').textContent='Replaced by a newer review';prior.querySelector('[data-initiative-action-reply]')?.remove();
    }
    // A later verified completion retires earlier views of this exact review.
    if(action.status!=='approval_pending')for(const prior of thread.querySelectorAll('[data-initiative-action-run="'+action.run_id+'"]')){
      if(prior.dataset.initiativeActionPlan!==action.plan_hash)continue;
      prior.dataset.initiativeActionStatus=action.status;
      prior.querySelector('[data-initiative-action-status]').textContent=action.status==='completed'?'Completed · verified receipt #'+action.receipt_id:'Cancelled';
      prior.querySelector('[data-initiative-action-reply]')?.remove();
    }
    if(element.querySelector('[data-initiative-action-run]'))return;
    const review=document.createElement('section');review.className='chat-initiative-action-review';review.dataset.initiativeActionRun=String(action.run_id);
    review.dataset.initiativeActionProposal=String(outcome.message_id);review.dataset.initiativeActionPlan=action.plan_hash;review.dataset.initiativeActionStatus=action.status;review.setAttribute('aria-label',names[action.adapter]);
    const heading=document.createElement('strong');heading.textContent=names[action.adapter];
    const status=document.createElement('small');status.dataset.initiativeActionStatus='';
    status.textContent=action.status==='approval_pending'?'Review before saving':action.status==='completed'?'Completed · verified receipt #'+action.receipt_id:'Cancelled';
    const details=document.createElement('dl');
    for(const target of targets){const row=document.createElement('div'),term=document.createElement('dt'),description=document.createElement('dd');term.textContent='For';description.textContent=target.title+' · '+target.ref;row.append(term,description);details.append(row);}
    for(const [label,value] of entries){const row=document.createElement('div'),term=document.createElement('dt'),description=document.createElement('dd');term.textContent=label;description.textContent=value;row.append(term,description);details.append(row);}
    review.append(heading,status,details);
    if(action.status==='approval_pending'){
      const hint=document.createElement('p');hint.textContent='Reply to confirm these details, change them, or cancel.';review.append(hint);
      const button=document.createElement('button');button.type='button';button.className='chat-agent-action';button.dataset.initiativeActionReply=String(action.run_id);button.textContent='Reply';
      button.addEventListener('click',()=>{
        const post=initiativePosts.get(outcome.message_id);
        if(!initiativeIdentityMatchesV1()||!review.isConnected||!thread.contains(review)||review.dataset.initiativeActionStatus!=='approval_pending'
          ||!post||post.reply_ref!==outcome.reply_ref||post.revision!==outcome.revision){button.disabled=true;return;}
        chooseInitiativeReplyV1(post);
      });review.append(button);
    }
    (element.querySelector('.message-body')||element).append(review);
    const proposal=initiativePosts.get(outcome.message_id);
    if(proposal?.element===element)renderInitiativePostV1(proposal);
  }

  /** The server freezes and authorizes the action; this card only presents it
   * and sends an exact owner reply through the ordinary Chat turn. */
  function bindMeetingActionV1(element, action) {
    if(!element||!initiativeIdentityMatchesV1()||!action||action.version!==1
      ||action.owner_user_id!==initiativePage.owner||action.agent_id!==initiativePage.agent||action.conversation_id!==conversationId
      ||!Number.isSafeInteger(action.plan_id)||action.plan_id<1||typeof action.plan_hash!=='string'||!/^[a-f0-9]{64}$/.test(action.plan_hash)
      ||!['approval_pending','completed','cancelled','stale'].includes(action.status)
      ||typeof action.label!=='string'||!action.label.trim()||action.label.length>180
      ||typeof action.summary!=='string'||action.summary.length>4000||!Array.isArray(action.details)||action.details.length>20
      ||action.details.some(detail=>!detail||typeof detail.label!=='string'||!detail.label.trim()||detail.label.length>120
        ||typeof detail.value!=='string'||detail.value.length>10000)
      ||action.status==='approval_pending'&&action.confirmation_text!=='Confirm meeting action '+action.plan_id)return;
    const messageId=Number(element.dataset.chatMessageId),planId=String(action.plan_id);
    if(!Number.isSafeInteger(messageId)||messageId<1)return;
    const existing=element.querySelector('[data-meeting-action-plan]');
    const states={approval_pending:'Review before confirming',completed:'Completed',cancelled:'Cancelled',stale:'Review changed · ask for current details'};
    const retire=(card,status,label=states[status])=>{
      card.dataset.meetingActionStatus=status;
      card.querySelector('[data-meeting-action-status]').textContent=label;
      card.querySelector('[data-meeting-action-controls]')?.remove();
    };
    if(existing&&(existing.dataset.meetingActionPlan!==planId||existing.dataset.meetingActionHash!==action.plan_hash)){
      retire(existing,'stale');return;
    }
    let status=action.status,replaced=false;
    for(const prior of thread.querySelectorAll('[data-meeting-action-plan]')){
      const priorId=Number(prior.closest('[data-chat-message-id]')?.dataset.chatMessageId);
      if(prior.dataset.meetingActionPlan===planId){
        if(prior.dataset.meetingActionHash!==action.plan_hash){retire(prior,'stale');return;}
        if(status==='approval_pending'&&prior.dataset.meetingActionCanonicalStatus!=='approval_pending'){
          status=prior.dataset.meetingActionCanonicalStatus;
        }
        if(action.status!=='approval_pending'){
          prior.dataset.meetingActionCanonicalStatus=action.status;retire(prior,action.status);
          prior.querySelector('p').textContent=action.summary;prior.querySelector('dl')?.remove();
        }
      }
      if(priorId<messageId&&prior.dataset.meetingActionStatus==='approval_pending')retire(prior,'cancelled','Replaced by a newer review');
      if(status==='approval_pending'&&priorId>messageId)replaced=true;
    }
    if(existing)return true;
    const review=document.createElement('section');review.className='chat-initiative-action-review chat-meeting-action-review';
    review.dataset.meetingActionPlan=planId;review.dataset.meetingActionHash=action.plan_hash;
    review.dataset.meetingActionCanonicalStatus=status;
    review.dataset.meetingActionStatus=replaced?'cancelled':status;review.setAttribute('aria-label',action.label);
    const heading=document.createElement('strong');heading.textContent=action.label;
    const state=document.createElement('small');state.dataset.meetingActionStatus='';state.textContent=replaced?'Replaced by a newer review':states[status];
    const summary=document.createElement('p');summary.textContent=action.summary;
    review.append(heading,state,summary);
    if(action.details.length&&status==='approval_pending'&&!replaced){
      const details=document.createElement('dl');
      for(const detail of action.details){
        const row=document.createElement('div'),label=document.createElement('dt'),value=document.createElement('dd');
        label.textContent=detail.label;value.textContent=detail.value;row.append(label,value);details.append(row);
      }
      review.append(details);
    }
    if(status==='approval_pending'&&!replaced){
      const controls=document.createElement('div');controls.className='chat-agent-actions';controls.dataset.meetingActionControls='';
      for(const [label,command] of [['Confirm',action.confirmation_text],['Cancel','Cancel meeting action '+planId]]){
        const button=document.createElement('button');button.type='button';button.className='chat-agent-action';button.textContent=label;
        button.addEventListener('click',async()=>{
          if(!initiativeIdentityMatchesV1()||!review.isConnected||!thread.contains(review)||action.conversation_id!==conversationId
            ||review.dataset.meetingActionStatus!=='approval_pending'){button.disabled=true;return;}
          if(busy||!contextReady||initialRestorePending||restoringConversation)return;
          if(input.value.trim()||initiativeReplyTarget){input.focus();return;}
          const buttons=controls.querySelectorAll('button');buttons.forEach(control=>{control.disabled=true;});
          try{await sendMessage(command,'text');}
          finally{if(review.dataset.meetingActionStatus==='approval_pending')buttons.forEach(control=>{control.disabled=false;});}
        });
        controls.append(button);
      }
      review.append(controls);
    }
    (element.querySelector('.message-body')||element).append(review);
    return true;
  }

  function pendingAssistantMessageIds() {
    const cutoff=Date.now()-600000;
    for(const [id,seenAt] of pendingAssistantMessages){
      if(seenAt<cutoff)pendingAssistantMessages.delete(id);
    }
    const reviews=Array.from(thread.querySelectorAll('[data-meeting-action-status="approval_pending"][data-meeting-action-plan]'))
      .map(card=>Number(card.closest('[data-chat-message-id]')?.dataset.chatMessageId))
      .filter(id=>Number.isSafeInteger(id)&&id>0);
    const briefActions=Array.from(thread.querySelectorAll('[data-refresh-brief]'))
      .filter(card=>Date.now()-card._checked>=30000)
      .sort((a,b)=>a._checked-b._checked).slice(0,2)
      .map(card=>Number(card.closest('[data-chat-message-id]')?.dataset.chatMessageId))
      .filter(id=>Number.isSafeInteger(id)&&id>0);
    const operatorBriefs=Array.from(thread.querySelectorAll('[data-operator-brief="outstanding"]'))
      .filter(card=>Date.now()-card._operatorCheckedAt>=15000)
      .sort((left,right)=>left._operatorCheckedAt-right._operatorCheckedAt).slice(0,3)
      .map(card=>Number(card.closest('[data-chat-message-id]')?.dataset.chatMessageId))
      .filter(id=>Number.isSafeInteger(id)&&id>0);
    const recoveries=Array.from(thread.querySelectorAll('[data-ad-recovery]'))
      .filter(card=>Date.now()-card._checkedAt>=15000)
      .sort((left,right)=>left._checkedAt-right._checkedAt).slice(0,3)
      .map(card=>Number(card.closest('[data-chat-message-id]')?.dataset.chatMessageId))
      .filter(id=>Number.isSafeInteger(id)&&id>0);
    return [...new Set([...reviews,...pendingAssistantMessages.keys(),...operatorBriefs,...briefActions,...recoveries])].slice(0,40);
  }

  function unconfirmedAssistantMessage(message,context) {
    const id=Number(message.id);
    const content=['media','stem_media','actions','cards','system_app_action_card','canvas_media']
      .some(key=>context[key]&&Object.keys(context[key]).length>0);
    if(message.role==='assistant'&&!String(message.message||'').trim()&&!content){
      if(Number.isSafeInteger(id)&&id>0&&!pendingAssistantMessages.has(id)&&pendingAssistantMessages.size<40){
        pendingAssistantMessages.set(id,Date.now());
      }
      return true;
    }
    pendingAssistantMessages.delete(id);
    return false;
  }

  function bindProfileCallPa3c(element, marker) {
    if(!element || marker?.contract!=='vp3.profile-call.v1' ||
      !['call_id','revision','conversation_id'].every(key=>Number.isSafeInteger(marker[key])&&marker[key]>0))return;
    element.dataset.profileCallId=String(marker.call_id);
    element.dataset.profileCallRevision=String(marker.revision);
    element.dataset.profileCallConversation=String(marker.conversation_id);
    window.dispatchEvent(new CustomEvent('vp3:profile-call-message',{detail:{element}}));
  }
  function bindPhoneTestV1(element,marker){
    if(!element||marker?.kind!=='call'||!/^[a-f0-9]{32}$/.test(marker.test_id)||typeof marker.status!=='string')return;
    const states=['attempting','submitted','answered','completed','busy','failed','no-answer','canceled','uncertain'];
    if(!states.includes(marker.status))return;
    const text=element.querySelector('.message-text');if(!text)return;
    let card=element.querySelector('[data-phone-test-call]');if(!card){card=document.createElement('section');card.dataset.phoneTestCall=marker.test_id;card.className='chat-phone-test-card';card.setAttribute('aria-label','Outgoing TEST MODE call');text.replaceChildren(card);}card.replaceChildren();
    const title=document.createElement('strong');title.textContent='Outgoing TEST MODE call';
    const status=document.createElement('p');status.textContent='Status: '+marker.status.replaceAll('_',' ');
    const mode=document.createElement('p');mode.textContent=marker.conversation_enabled?'Agent conversation · up to 3 minutes':'Greeting-only test';
    const open=document.createElement('button');open.type='button';open.textContent='View TEST MODE';open.addEventListener('click',()=>window.VP3PhoneTestMode?.open?.());
    card.append(title,status,mode,open);
  }
  function bindPhoneWorkspaceV1(element,marker) {
    if(!element||!marker||typeof marker.call_id!=='string')return;
    const validCall=/^[a-f0-9]{32}$/.test(marker.call_id);
    const validLegacyCall=/^legacy-[1-9][0-9]{0,14}$/.test(marker.call_id);
    const validVoiceId=(Number.isSafeInteger(marker.voicemail_id)&&marker.voicemail_id>0)
      ||(typeof marker.voicemail_id==='string'&&/^(?:job|legacy)-[1-9][0-9]{0,14}$/.test(marker.voicemail_id));
    const validVoicemail=marker.kind==='voicemail'&&validVoiceId
      &&(validCall||validLegacyCall);
    const scheduled=marker.kind==='scheduled_outcome'&&/^scheduled:[1-9][0-9]{0,14}:[1-9][0-9]{0,14}$/.test(marker.call_id)
      &&Number.isSafeInteger(marker.contact_id)&&marker.contact_id>0&&Number.isSafeInteger(marker.conversation_id)&&marker.conversation_id>0;
    if(!(marker.kind==='call'&&(validCall||validLegacyCall))&&!validVoicemail&&!scheduled)return;
    if(validVoicemail&&marker.status==='deleted'){
      // Persisted deletion receipts can arrive while this message is already
      // visible. Remove its transcript and controls without restoring media.
      marker={kind:'voicemail',call_id:marker.call_id,voicemail_id:marker.voicemail_id,status:'deleted'};
      element.dataset.phoneWorkspaceCall=marker.call_id;
      element.dataset.phoneWorkspaceMarker=JSON.stringify(marker);
      const text=element.querySelector('.message-text');if(text)text.textContent='Voice message deleted.';
      for(const card of element.querySelectorAll('[data-phone-workspace-card]'))card.remove();
      return true;
    }
    element.dataset.phoneWorkspaceCall=marker.call_id;
    element.dataset.phoneWorkspaceMarker=JSON.stringify(marker);
    window.VP3PhoneWorkspaceV1?.bindMessage?.(element,marker);
    window.dispatchEvent(new CustomEvent('vp3:phone-call-message',{detail:{element,marker}}));
    return true;
  }
  function bindProfileSpeechPa4a(element,marker){
    if(!element||marker?.contract!=='vp3.profile-speech.v1'||!['item_id','revision'].every(key=>Number.isSafeInteger(marker[key])&&marker[key]>0)||
      !['arrival','visitor_message'].includes(marker.kind)||!Number.isSafeInteger(marker.public_conversation_id)||marker.public_conversation_id<0)return;
    element.dataset.profileSpeechItem=String(marker.item_id);element.dataset.profileSpeechRevision=String(marker.revision);
    element.dataset.profileSpeechKind=marker.kind;element.dataset.profileSpeechConversation=String(marker.public_conversation_id);
    window.dispatchEvent(new CustomEvent('vp3:profile-speech-message',{detail:{element}}));
  }
  function bindProfileAttentionPa4b(element,marker){
    if(!element||marker?.contract!=='vp3.profile-attention.v1'||!['delivery_id','attention_id','notification_id','wake_generation'].every(key=>Number.isSafeInteger(marker[key])&&marker[key]>0))return;
    element.dataset.profileAttentionDelivery=String(marker.delivery_id);element.dataset.profileAttentionId=String(marker.attention_id);
    element.dataset.profileAttentionNotification=String(marker.notification_id);element.dataset.profileAttentionWake=String(marker.wake_generation);
    window.dispatchEvent(new CustomEvent('vp3:profile-attention-message',{detail:{element}}));
  }

  let initializingConversationPa3=null;
  async function ensureConversationPa3(userRequested=false) {
    if(conversationId>0)return conversationId;
    if(initializingConversationPa3)return initializingConversationPa3;
    const canInitialize=()=>thread.dataset.view==='chat'||window.VP3CanvasComposerV1?.canInitializeConversation?.()===true;
    // A + click already cancelled the old history read. Its finally may still be pending.
    if(!contextReady || (!userRequested && (initialRestorePending || restoringConversation)) || busy || !canInitialize())return 0;
    const revision=chatRevision;
    const controller=new AbortController();let timer=0;
    initializingConversationPa3=(async()=>{
      const deadline=new Promise((_,reject)=>{timer=window.setTimeout(()=>{controller.abort();reject(new Error('Chat initialization timed out. Your draft is kept.'));},10000);});
      const data=await Promise.race([api({action:userRequested===true?'new':'first_chat'},controller.signal),deadline]);
      const id=Number(data.conversation_id);
      if(revision!==chatRevision || conversationId!==0 || busy || !canInitialize())return 0;
      if(!id && userRequested!==true)return 0;
      if(!Number.isSafeInteger(id)||id<1)throw new Error('Chat could not be initialized.');
      const draft=composerDraftValue();
      conversationId=id;window.VP3CanvasComposerV1?.conversationCreated?.(0,id);keepDraft(draft,id);keepDraft('',0);rememberConversation();
      window.dispatchEvent(new Event('vp3:chat-context-ready'));
      void refreshHistory().catch(()=>{});
      return id;
    })();
    try{return await initializingConversationPa3;}finally{window.clearTimeout(timer);initializingConversationPa3=null;}
  }

  function mountProfileHandoffPa3(delivery) {
    const marker=delivery?.turn;
    const id=Number(delivery?.chat_message_id || delivery?.message_id);
    if(!contextReady || restoringConversation || thread.dataset.view!=='chat' || conversationId<1 ||
      Number(delivery?.chat_conversation_id)!==conversationId ||
      Number(marker?.chat_agent_id)!==Number(cfg.agentId||0) || marker?.contract!=='vp3.profile-handoff.v1' ||
      !['turn_id','revision','conversation_id'].every(key=>Number.isSafeInteger(marker[key])&&marker[key]>0)||
      !Number.isSafeInteger(id)||id<1)return null;
    const existing=thread.querySelector('[data-chat-message-id="'+id+'"]');
    if(existing){
      // History can arrive before the live card. Reuse only its exact visitor
      // turn within this private Chat, never another row with the same ID.
      if(existing.dataset.chatMessageRole!=='assistant'||Number(existing.dataset.chatConversationId)!==conversationId||
        Number(existing.dataset.profileHandoffTurn)!==marker.turn_id||Number(existing.dataset.profileHandoffConversation)!==marker.conversation_id)return null;
      return existing;
    }
    const previousScroll=thread.scrollTop, nearBottom=thread.scrollHeight-thread.scrollTop-thread.clientHeight<100;
    const element=addMessage('assistant','A Profile visitor sent you a message.');
    bindStoredMessagePa3(element,id,marker);
    if(!nearBottom)thread.scrollTop=previousScroll;
    return element;
  }

  function mountProfileCallPa3c(delivery) {
    const call=delivery?.call,id=Number(delivery?.chat_message_id||delivery?.message_id);
    if(!contextReady||restoringConversation||thread.dataset.view!=='chat'||
      Number(delivery?.chat_conversation_id)!==conversationId||Number(delivery?.chat_agent_id)!==Number(cfg.agentId||0)||
      call?.contract!=='vp3.profile-call.v1'||call.role!=='owner'||!Number.isSafeInteger(id)||id<1||
      !['call_id','revision','conversation_id'].every(key=>Number.isSafeInteger(call[key])&&call[key]>0))return null;
    const existing=thread.querySelector('[data-chat-message-id="'+id+'"]');
    if(existing){
      if(Number(existing.dataset.chatConversationId)!==conversationId||Number(existing.dataset.profileCallId)!==call.call_id||
        Number(existing.dataset.profileCallConversation)!==call.conversation_id)return null;
      return existing;
    }
    const previousScroll=thread.scrollTop,nearBottom=thread.scrollHeight-thread.scrollTop-thread.clientHeight<100;
    const element=addMessage('assistant','Profile visitor call.');
    bindStoredMessagePa3(element,id);bindProfileCallPa3c(element,call);
    if(!nearBottom)thread.scrollTop=previousScroll;
    return element;
  }
  function mountProfileSpeechPa4a(delivery){
    const item=delivery?.item,id=delivery?.chat_message_id;
    if(!contextReady||restoringConversation||thread.dataset.view!=='chat'||delivery?.contract!=='vp3.profile-speech.v1'||
      delivery.chat_conversation_id!==conversationId||delivery.chat_agent_id!==Number(cfg.agentId||0)||
      !Number.isSafeInteger(id)||id<1||!item||!['id','revision'].every(key=>Number.isSafeInteger(item[key])&&item[key]>0)||
      !['arrival','visitor_message'].includes(item.kind)||!Number.isSafeInteger(item.public_conversation_id)||item.public_conversation_id<0)return null;
    const existing=thread.querySelector('[data-chat-message-id="'+id+'"]');
    if(existing)return Number(existing.dataset.chatConversationId)===conversationId&&Number(existing.dataset.profileSpeechItem)===item.id?existing:null;
    const previousScroll=thread.scrollTop,nearBottom=thread.scrollHeight-thread.scrollTop-thread.clientHeight<100;
    const element=addMessage('assistant','Profile visitor announcement.');
    bindStoredMessagePa3(element,id);bindProfileSpeechPa4a(element,{...item,item_id:item.id,contract:'vp3.profile-speech.v1'});
    if(!nearBottom)thread.scrollTop=previousScroll;return element;
  }
  function mountProfileAttentionPa4b(delivery){
    const item=delivery?.item,id=item?.chat_message_id;
    if(!contextReady||restoringConversation||thread.dataset.view!=='chat'||delivery?.contract!=='vp3.profile-attention.v1'||
      !item||item.delivery_location!=='current'||item.chat_conversation_id!==conversationId||item.chat_agent_id!==Number(cfg.agentId||0)||
      !['delivery_id','attention_id','notification_id','wake_generation','chat_message_id'].every(key=>Number.isSafeInteger(item[key])&&item[key]>0))return null;
    const existing=thread.querySelector('[data-chat-message-id="'+id+'"]');
    if(existing)return Number(existing.dataset.chatConversationId)===conversationId&&Number(existing.dataset.profileAttentionDelivery)===item.delivery_id&&Number(existing.dataset.profileAttentionId)===item.attention_id&&Number(existing.dataset.profileAttentionNotification)===item.notification_id&&Number(existing.dataset.profileAttentionWake)===item.wake_generation?existing:null;
    const previousScroll=thread.scrollTop,nearBottom=thread.scrollHeight-thread.scrollTop-thread.clientHeight<100;
    const element=addMessage('assistant','Profile attention update.');bindStoredMessagePa3(element,id);bindProfileAttentionPa4b(element,{contract:'vp3.profile-attention.v1',...item});
    if(!nearBottom)thread.scrollTop=previousScroll;return element;
  }

  function formatPlaybackTime(value) {
    const seconds =
      Math.max(
        0,
        Number(value || 0)
      );
    const whole =
      Math.floor(seconds);
    const minutes =
      Math.floor(whole / 60);
    const remainder =
      String(
        whole % 60
      ).padStart(2, '0');

    return `${minutes}:${remainder}`;
  }

  function playerQueue(audio) {
    const group =
      audio.closest(
        '[data-player-queue],' +
        '.chat-audio-list,' +
        '.chat-canvas-track-grid'
      );

    const connectedQueue = group?.hasAttribute('data-connected-site-queue');
    return [
      ...(
        group || thread
      ).querySelectorAll(
        '.chat-audio-player'
      )
    ].filter(
      candidate =>
        !candidate.closest('[hidden]') &&
        (candidate === audio || (!candidate.hasAttribute('data-listening-resume-audio')
          && (connectedQueue || !candidate.hasAttribute('data-connected-site-playback'))))
    );
  }

  function playerQueuePosition(audio) {
    const queue =
      playerQueue(audio);
    const index =
      queue.indexOf(audio);

    return {
      queue,
      index,
      total:queue.length
    };
  }

  function playerTitle(audio) {
    return String(
      audio.dataset.playerTitle ||
      audio.closest('.chat-audio-card, .chat-canvas-track-card')
        ?.querySelector(
          '.chat-audio-title-row strong,' +
          '.chat-canvas-track-copy>strong'
        )
        ?.textContent ||
      'Stonefellow'
    ).trim();
  }

  function playerAlbum(audio) {
    return String(
      audio.dataset.playerAlbum ||
      audio.closest('.chat-audio-card, .chat-canvas-track-card')
        ?.querySelector(
          '.chat-audio-title-row span,' +
          '.chat-canvas-track-copy>span'
        )
        ?.textContent ||
      'Stonefellow'
    ).trim();
  }

  function setPlaylistStatus(audio) {
    const canvas =
      audio.closest(
        '.chat-listening-canvas'
      );

    if (!canvas) {
      return;
    }

    const status =
      canvas.querySelector(
        '[data-listening-current]'
      );

    if (!status) {
      return;
    }

    const {
      index,
      total
    } = playerQueuePosition(audio);

    status.textContent =
      total > 1
        ? `${Math.max(1, index + 1)} of ${total} · ${playerTitle(audio)}`
        : playerTitle(audio);
  }

  window.VP3RemoteAudio = () => {
    const a = activeAudio;
    if (historyParticipant || !a?.isConnected || !a.dataset.trackId && !a.dataset.playerTitle || a.error) return null;
    const pos = playerQueuePosition(a);
    const music = a.dataset.musicChatToken && window.VP3_MUSIC_CHAT_V1;
    const queue = music?.queueSnapshot?.();
    const library = !music && window.VP3PlayerRemoteQueue?.(a,pos);
    const upcoming = queue ? music.remoteTitles() : library?.titles ?? pos.queue.slice(pos.index+1).map(playerTitle);
    return {upcoming,editable:Boolean(library?.edit||music?.remoteEnqueue),key:a,track:a.dataset.trackId||a.currentSrc,title:playerTitle(a),cover:a.dataset.playerCover,paused:a.paused,
      position:a.currentTime,duration:a.duration,next:upcoming.length>0,
      apply({command,position,track_id}) {
        if(command==='queue_next'||command==='queue_end')return music?music.remoteEnqueue(track_id,command):library?.edit?.(track_id,command);
        if (command === 'play') requestAudioPlay(a);
        if (command === 'pause') a.pause();
        if (command === 'seek' && Number.isFinite(a.duration)) a.currentTime = Math.min(a.duration, position);
        if (command === 'next') return queue ? music.runCommand('next') : library ? library.advance() : playQueueOffset(a,1);
      }
    };
  };
  function updateNowPlaying(audio) {
    if (
      !audio ||
      !audio.isConnected ||
      !nowPlaying
    ) {
      return;
    }

    activeAudio = audio;
    nowPlaying.hidden = false;

    if (nowPlayingCover) {
      const cover =
        String(
          audio.dataset.playerCover ||
          ''
        );

      if (cover) nowPlayingCover.src = cover;
      else nowPlayingCover.removeAttribute('src');
      nowPlayingCover.hidden =
        cover === '';
    }

    if (nowPlayingTitle) {
      nowPlayingTitle.textContent =
        playerTitle(audio);
    }

    if (nowPlayingAlbum) {
      nowPlayingAlbum.textContent =
        playerAlbum(audio);
    }

    const {
      index,
      total
    } = playerQueuePosition(audio);

    if (nowPlayingQueue) {
      nowPlayingQueue.textContent =
        total > 1
          ? `Now Playing · ${index + 1} of ${total}`
          : 'Now Playing';
    }

    if (nowPlayingPrev) {
      nowPlayingPrev.disabled =
        index <= 0;
    }

    if (nowPlayingNext) {
      nowPlayingNext.disabled =
        index < 0 ||
        index >= total - 1;
    }

    if (nowPlayingToggle) {
      nowPlayingToggle.textContent =
        audio.paused
          ? '▶'
          : 'Ⅱ';
      nowPlayingToggle.setAttribute(
        'aria-label',
        audio.paused
          ? 'Play'
          : 'Pause'
      );
    }

    if (nowPlayingVolumeButton) {
      const muted =
        audio.muted ||
        audio.volume <= .001;

      nowPlayingVolumeButton.classList.toggle(
        'muted',
        muted
      );
      nowPlayingVolumeButton.setAttribute(
        'aria-label',
        muted
          ? 'Volume muted'
          : `Volume ${Math.round(audio.volume * 100)}%`
      );
    }

    if (nowPlayingVolume) {
      nowPlayingVolume.value =
        String(
          audio.muted
            ? 0
            : audio.volume
        );
    }

    const duration =
      Number.isFinite(
        audio.duration
      )
        ? audio.duration
        : 0;
    const current =
      Math.max(
        0,
        Number(
          audio.currentTime ||
          0
        )
      );

    if (nowPlayingSeek) {
      nowPlayingSeek.value =
        duration > 0
          ? String(
              Math.max(
                0,
                Math.min(
                  1000,
                  Math.round(
                    current /
                    duration *
                    1000
                  )
                )
              )
            )
          : '0';
    }

    if (nowPlayingCurrent) {
      nowPlayingCurrent.textContent =
        formatPlaybackTime(
          current
        );
    }

    if (nowPlayingDuration) {
      nowPlayingDuration.textContent =
        formatPlaybackTime(
          duration
        );
    }

    setPlaylistStatus(audio);
  }

  function updateInlinePlayer(audio) {
    const state =
      audioState.get(audio);

    if (!state?.controls) {
      if (audio === activeAudio) updateNowPlaying(audio);
      return;
    }

    const controls =
      state.controls;
    const duration =
      Number.isFinite(
        audio.duration
      )
        ? audio.duration
        : 0;
    const current =
      Math.max(
        0,
        Number(
          audio.currentTime ||
          0
        )
      );
    const position =
      duration > 0
        ? Math.max(
            0,
            Math.min(
              1000,
              Math.round(
                current /
                duration *
                1000
              )
            )
          )
        : 0;

    controls.toggle.textContent =
      audio.paused
        ? '▶'
        : 'Ⅱ';
    controls.toggle.setAttribute(
      'aria-label',
      audio.paused
        ? 'Play'
        : 'Pause'
    );

    controls.seek.value =
      String(position);
    controls.current.textContent =
      formatPlaybackTime(
        current
      );
    controls.duration.textContent =
      formatPlaybackTime(
        duration
      );

    const {
      index,
      total
    } = playerQueuePosition(audio);

    controls.prev.disabled =
      index <= 0;
    controls.next.disabled =
      index < 0 ||
      index >= total - 1;

    const card =
      audio.closest(
        '.chat-audio-card,' +
        '.chat-canvas-track-card'
      );

    card?.classList.toggle(
      'playing',
      !audio.paused &&
      !audio.ended
    );

    controls.root.classList.toggle(
      'playing',
      !audio.paused &&
      !audio.ended
    );

    if (audio === activeAudio) {
      updateNowPlaying(audio);
    }
  }

  function playQueueOffset(
    audio,
    offset
  ) {
    const {
      queue,
      index
    } = playerQueuePosition(audio);
    const target =
      queue[
        index + offset
      ];

    if (!target) {
      return;
    }

    requestAudioPlay(target);
  }

  function decorateAudioPlayer(audio) {
    const state =
      audioState.get(audio);

    if (
      !state ||
      state.controls
    ) {
      return;
    }

    audio.controls = false;
    audio.classList.add(
      'chat-audio-native'
    );

    const root =
      document.createElement(
        'div'
      );

    root.className =
      'chat-inline-player';
    root.innerHTML = `
      <button
        class="chat-player-step"
        data-player-prev
        type="button"
        aria-label="Previous track"
      >‹</button>

      <button
        class="chat-player-toggle"
        data-player-toggle
        type="button"
        aria-label="Play"
      >▶</button>

      <span
        class="chat-player-signal"
        aria-hidden="true"
      >
        <i></i><i></i><i></i>
      </span>

      <div class="chat-player-timeline">
        <input
          data-player-seek
          type="range"
          min="0"
          max="1000"
          value="0"
          step="1"
          aria-label="Playback position"
        >

        <div class="chat-player-time">
          <span data-player-current>0:00</span>
          <span data-player-duration>0:00</span>
        </div>
      </div>

      <button
        class="chat-player-step"
        data-player-next
        type="button"
        aria-label="Next track"
      >›</button>
    `;

    audio.insertAdjacentElement(
      'afterend',
      root
    );

    state.controls = {
      root,
      prev:
        root.querySelector(
          '[data-player-prev]'
        ),
      toggle:
        root.querySelector(
          '[data-player-toggle]'
        ),
      seek:
        root.querySelector(
          '[data-player-seek]'
        ),
      current:
        root.querySelector(
          '[data-player-current]'
        ),
      duration:
        root.querySelector(
          '[data-player-duration]'
        ),
      next:
        root.querySelector(
          '[data-player-next]'
        )
    };

    state.controls.toggle
      ?.addEventListener(
        'click',
        () => {
          if (audio.paused) {
            requestAudioPlay(audio);
          } else {
            audio.pause();
          }
        }
      );

    state.controls.seek
      ?.addEventListener(
        'input',
        event => {
          const duration =
            Number(
              audio.duration ||
              0
            );

          if (
            duration <= 0
          ) {
            return;
          }

          audio.currentTime =
            Math.max(
              0,
              Math.min(
                duration,
                Number(
                  event.target.value ||
                  0
                ) /
                1000 *
                duration
              )
            );
        }
      );

    state.controls.prev
      ?.addEventListener(
        'click',
        () =>
          playQueueOffset(
            audio,
            -1
          )
      );

    state.controls.next
      ?.addEventListener(
        'click',
        () =>
          playQueueOffset(
            audio,
            1
          )
      );

    updateInlinePlayer(
      audio
    );
  }

  function pauseOtherAudio(active) {
    const players = new Set([
      ...document.querySelectorAll(
        '.chat-audio-player'
      ),
      ...(activeAudio ? [activeAudio] : [])
    ]);

    players.forEach(audio => {
      if (
        audio !== active &&
        !audio.paused
      ) {
        audio.pause();
      }
    });
  }

  function nativeMusicStartContext(audio, state) {
    const action = mediaOfferAudioActions.get(audio);
    const live = window.STONEFELLOW_CHAT || {};
    const history = typeof action?.history_ref === 'string' && action.history_ref.length > 0 && action.history_ref.length <= 4096
      && Number(live.userId) === Number(cfg.userId) && Number(live.agentId || 0) === Number(cfg.agentId || 0)
      && String(live.csrf || '') === String(cfg.csrf || '');
    const authorized = action && action.track_id === state.trackId && action.expires_at * 1000 > Date.now()
      && action.conversation_id === conversationId && action.owner_user_id === initiativePage.owner && action.agent_id === initiativePage.agent
      && (history || initiativeIdentityMatchesV1()) && !historyParticipant && !window.VP3ParticipantContinuity?.selectedContext?.();
    // The frozen start request keeps the signed offer or exact history selection
    // across retries; the native receipt endpoint revalidates its authority.
    mediaOfferAudioActions.delete(audio);
    return {
      source: audio.closest('[data-chat-view="player"]') ? 'agent_player' : 'agent_chat',
      source_url: location.origin + location.pathname,
      ...(authorized ? {media_offer_playback: action} : {})
    };
  }

  function attachAudioTracking(scope) {
    const players = [...scope.querySelectorAll('.chat-audio-player')];
    players.forEach(audio => {
      if (audioState.has(audio)) return;
      const state = {trackId: Number(audio.dataset.trackId || 0), controls: null, listening: null};
      audioState.set(audio, state);
      audio.volume = playerVolume;
      audio.muted = playerVolume <= .001;
      if (!audio.hasAttribute('data-listening-resume-audio') && !audio.hasAttribute('data-media-queue-audio')) decorateAudioPlayer(audio);

      // This is the signed-in listener, not the profile or Agent workspace owner.
      // The endpoint checks it again, including anonymous/account transitions.
      const listenerId = Number(cfg.userId || 0), listenerCsrf = String(cfg.csrf || '');
      state.listening = window.VP3MusicListeningV1?.attach(audio, {
        trackId: state.trackId, listenerUserId: listenerId, csrf: listenerCsrf, endpoint: cfg.playbackEndpoint,
        isCurrent: () => Number(window.STONEFELLOW_CHAT?.userId || 0) === listenerId
          && String(window.STONEFELLOW_CHAT?.csrf || '') === listenerCsrf,
        startContext: () => nativeMusicStartContext(audio, state),
        onStart: () => window.dispatchEvent(new Event('vp3:playback-history-changed'))
      }) || null;

      ['loadedmetadata', 'durationchange', 'timeupdate', 'volumechange', 'pause', 'seeked'].forEach(event => {
        audio.addEventListener(event, () => updateInlinePlayer(audio));
      });
      audio.addEventListener('playing', () => {
        if (!audio.isConnected || audio.paused) return;
        const connected = connectedSiteAudioStates.get(audio);
        if (connected && !connected.current()) audio.pause();
      });
      audio.addEventListener('play', () => {
        if (!audio.isConnected || audio.paused) return;
        const connected = connectedSiteAudioStates.get(audio);
        if (connected && !connected.current()) { audio.pause(); return; }
        pauseOtherAudio(audio);
        activeAudio = audio;
        updateInlinePlayer(audio);
        updateNowPlaying(audio);
      });
      audio.addEventListener('ended', () => {
        updateInlinePlayer(audio);
        if (audio.hasAttribute('data-media-single-play') || audio.hasAttribute('data-media-queue-audio')) return;
        const {queue, index} = playerQueuePosition(audio);
        const next = queue[index + 1];
        if (next) requestAudioPlay(next);
      });
    });
  }

  function stopAllTrackedAudio(beacon = false) {
    const players = new Set([
      ...document.querySelectorAll('.chat-audio-player'),
      ...(activeAudio ? [activeAudio] : [])
    ]);
    players.forEach(audio => audioState.get(audio)?.listening?.stop(beacon));
  }

  nowPlayingToggle?.addEventListener(
    'click',
    () => {
      if (!activeAudio) {
        return;
      }

      if (activeAudio.paused) {
        requestAudioPlay(activeAudio);
      } else {
        activeAudio.pause();
      }
    }
  );

  nowPlayingPrev?.addEventListener(
    'click',
    () => {
      if (activeAudio) {
        playQueueOffset(
          activeAudio,
          -1
        );
      }
    }
  );

  nowPlayingNext?.addEventListener(
    'click',
    () => {
      if (activeAudio) {
        playQueueOffset(
          activeAudio,
          1
        );
      }
    }
  );

  nowPlayingSeek?.addEventListener(
    'input',
    event => {
      if (!activeAudio) {
        return;
      }

      const duration =
        Number(
          activeAudio.duration ||
          0
        );

      if (duration <= 0) {
        return;
      }

      activeAudio.currentTime =
        Math.max(
          0,
          Math.min(
            duration,
            Number(
              event.target.value ||
              0
            ) /
            1000 *
            duration
          )
        );
    }
  );

  function applyPlayerVolume(value) {
    playerVolume = Math.max(
      0,
      Math.min(
        1,
        Number(value || 0)
      )
    );

    try {
      localStorage.setItem(
        PLAYER_VOLUME_KEY,
        String(playerVolume)
      );
    } catch (error) {}

    const players = new Set([
      ...document.querySelectorAll(
        '.chat-audio-player'
      ),
      ...(activeAudio ? [activeAudio] : [])
    ]);

    players.forEach(audio => {
      audio.volume = playerVolume;
      audio.muted = playerVolume <= .001;
      updateInlinePlayer(audio);
    });

    if (activeAudio) {
      updateNowPlaying(activeAudio);
    } else if (nowPlayingVolumeButton) {
      nowPlayingVolumeButton.classList.toggle(
        'muted',
        playerVolume <= .001
      );
    }
  }

  function closeVolumePopover() {
    if (!nowPlayingVolumePopover) {
      return;
    }

    nowPlayingVolumePopover.hidden = true;
    nowPlayingVolumeButton?.setAttribute(
      'aria-expanded',
      'false'
    );
  }

  nowPlayingVolumeButton?.addEventListener(
    'click',
    event => {
      event.stopPropagation();

      if (!nowPlayingVolumePopover) {
        return;
      }

      const opening =
        nowPlayingVolumePopover.hidden;

      nowPlayingVolumePopover.hidden =
        !opening;
      nowPlayingVolumeButton.setAttribute(
        'aria-expanded',
        opening
          ? 'true'
          : 'false'
      );

      if (opening) {
        nowPlayingVolume?.focus();
      }
    }
  );

  nowPlayingVolume?.addEventListener(
    'input',
    event => {
      applyPlayerVolume(
        event.target.value
      );
    }
  );

  nowPlayingVolumePopover?.addEventListener(
    'click',
    event => event.stopPropagation()
  );

  document.addEventListener(
    'click',
    event => {
      if (
        nowPlayingVolumePopover &&
        !nowPlayingVolumePopover.hidden &&
        !event.target.closest(
          '.chat-now-playing-volume-control'
        )
      ) {
        closeVolumePopover();
      }
    }
  );

  document.addEventListener(
    'keydown',
    event => {
      if (event.key === 'Escape') {
        closeVolumePopover();
      }
    }
  );

  if (nowPlayingVolume) {
    nowPlayingVolume.value =
      String(playerVolume);
  }

  if (nowPlayingVolumeButton) {
    nowPlayingVolumeButton.classList.toggle(
      'muted',
      playerVolume <= .001
    );
  }


  function setVoiceStatus(message = '', state = '') {
    if (!voiceStatus) return;
    voiceStatus.hidden = message === '';
    voiceStatus.textContent = message;
    voiceStatus.dataset.state = state;
  }

  function stopVoiceRecognition() {
    if (!voiceRecognition || !voiceListening) return;
    try { voiceRecognition.stop(); } catch (error) {}
  }

  async function ensureBargeInAudio() {
    if (voiceBargeStream || !navigator.mediaDevices?.getUserMedia) return;
    try {
      voiceBargeStream = await navigator.mediaDevices.getUserMedia({
        audio:{
          echoCancellation:true,
          noiseSuppression:true,
          autoGainControl:true
        },
        video:false
      });
      const AudioContextCtor = window.AudioContext || window.webkitAudioContext;
      if (!AudioContextCtor) return;
      voiceBargeContext = new AudioContextCtor();
      voiceBargeAnalyser = voiceBargeContext.createAnalyser();
      voiceBargeAnalyser.fftSize = 1024;
      voiceBargeAnalyser.smoothingTimeConstant = .65;
      voiceBargeSource = voiceBargeContext.createMediaStreamSource(voiceBargeStream);
      voiceBargeSource.connect(voiceBargeAnalyser);
    } catch (error) {
      // SpeechRecognition can still request/use the microphone on its own.
    }
  }

  function stopBargeInMonitor() {
    if (voiceBargeTimer) {
      clearInterval(voiceBargeTimer);
      voiceBargeTimer = null;
    }
    voiceBargeHits = 0;
  }

  function releaseBargeInAudio() {
    stopBargeInMonitor();
    try { voiceBargeSource?.disconnect(); } catch (error) {}
    voiceBargeSource = null;
    voiceBargeAnalyser = null;
    if (voiceBargeContext) {
      try { voiceBargeContext.close(); } catch (error) {}
    }
    voiceBargeContext = null;
    if (voiceBargeStream) {
      voiceBargeStream.getTracks().forEach(track => track.stop());
    }
    voiceBargeStream = null;
  }

  function interruptAgentSpeech() {
    if (!voiceSpeaking) return;
    stopBargeInMonitor();
    if ('speechSynthesis' in window) window.speechSynthesis.cancel();
    voiceSpeaking = false;
    const done = voiceSpeechResolve;
    voiceSpeechResolve = null;
    if (done) done();
    // The network turn already completed before speech began. Unlocking here
    // lets SpeechRecognition capture the interruption immediately.
    busy = false;
    send.disabled = false;
    setVoiceStatus('Interrupted · listening…', 'listening');
    window.setTimeout(startVoiceRecognition, 60);
  }

  function startBargeInMonitor() {
    stopBargeInMonitor();
    if (!voiceBargeAnalyser || !voiceSpeaking) return;
    const samples = new Uint8Array(voiceBargeAnalyser.fftSize);
    voiceBargeTimer = window.setInterval(() => {
      if (!voiceSpeaking || !voiceBargeAnalyser) {
        stopBargeInMonitor();
        return;
      }
      voiceBargeAnalyser.getByteTimeDomainData(samples);
      let sum = 0;
      for (const value of samples) {
        const normalized = (value - 128) / 128;
        sum += normalized * normalized;
      }
      const rms = Math.sqrt(sum / samples.length);
      // Three consecutive speech-like frames prevents clicks/room noise from
      // cancelling a reply. Browser echo cancellation suppresses TTS bleed.
      voiceBargeHits = rms >= .085 ? voiceBargeHits + 1 : Math.max(0, voiceBargeHits - 1);
      if (voiceBargeHits >= 3) interruptAgentSpeech();
    }, 70);
  }

  function startVoiceRecognition() {
    if (!voiceMode || busy || voiceSpeaking || !voiceRecognition || voiceListening) return;
    try {
      voiceRecognition.start();
      setVoiceStatus('Listening…', 'listening');
    } catch (error) {}
  }

  function speakAgentResponse(text) {
    return new Promise(resolve => {
      if (!voiceMode || !('speechSynthesis' in window) || !window.SpeechSynthesisUtterance) {
        resolve();
        return;
      }
      stopVoiceRecognition();
      window.speechSynthesis.cancel();
      const utterance = new SpeechSynthesisUtterance(String(text || ''));
      voiceSpeechResolve = resolve;
      voiceSpeaking = true;
      setVoiceStatus('Speaking · interrupt anytime…', 'speaking');
      ensureBargeInAudio().finally(startBargeInMonitor);
      const finish = () => {
        stopBargeInMonitor();
        voiceSpeaking = false;
        const done = voiceSpeechResolve;
        voiceSpeechResolve = null;
        if (done) done();
        if (voiceMode) {
          setVoiceStatus('Voice conversation on', 'ready');
          window.setTimeout(startVoiceRecognition, 180);
        }
      };
      utterance.onend = finish;
      utterance.onerror = finish;
      window.speechSynthesis.speak(utterance);
    });
  }

  function configureVoiceConversation() {
    if (!voiceButton) return;
    if (!SpeechRecognitionCtor) {
      voiceButton.disabled = true;
      voiceButton.title = 'Live speech recognition is not supported by this browser. Typed chat still works.';
      setVoiceStatus('Voice recognition is not available in this browser.', 'unavailable');
      return;
    }

    voiceRecognition = new SpeechRecognitionCtor();
    voiceRecognition.continuous = false;
    voiceRecognition.interimResults = true;
    voiceRecognition.lang = document.documentElement.lang || 'en-US';

    voiceRecognition.onstart = () => {
      voiceListening = true;
      voiceButton.classList.add('active');
      setVoiceStatus('Listening…', 'listening');
    };

    voiceRecognition.onresult = event => {
      let interim = '';
      let finalText = '';
      for (let i = event.resultIndex; i < event.results.length; i += 1) {
        const transcript = event.results[i][0]?.transcript || '';
        if (event.results[i].isFinal) finalText += transcript;
        else interim += transcript;
      }
      input.value = (finalText || interim).trimStart();
      autoSize();
      if (finalText.trim()) {
        const transcript = finalText.trim();
        input.value = '';
        autoSize();
        stopVoiceRecognition();
        sendMessage(transcript, 'voice');
      }
    };

    voiceRecognition.onerror = event => {
      voiceListening = false;
      if (event.error === 'not-allowed' || event.error === 'service-not-allowed') {
        voiceMode = false;
        voiceButton.classList.remove('active');
        voiceButton.setAttribute('aria-pressed', 'false');
        releaseBargeInAudio();
        setVoiceStatus('Microphone permission was not granted.', 'error');
        return;
      }
      if (voiceMode) setVoiceStatus('Voice is reconnecting…', 'ready');
    };

    voiceRecognition.onend = () => {
      voiceListening = false;
      if (voiceMode && !busy && !voiceSpeaking) {
        setVoiceStatus('Voice conversation on', 'ready');
        window.setTimeout(startVoiceRecognition, 220);
      }
    };

    voiceButton.addEventListener('click', async () => {
      voiceMode = !voiceMode;
      voiceButton.classList.toggle('active', voiceMode);
      voiceButton.setAttribute('aria-pressed', voiceMode ? 'true' : 'false');
      if (!voiceMode) {
        stopVoiceRecognition();
        stopBargeInMonitor();
        if ('speechSynthesis' in window) window.speechSynthesis.cancel();
        voiceSpeaking = false;
        const done = voiceSpeechResolve;
        voiceSpeechResolve = null;
        if (done) done();
        releaseBargeInAudio();
        setVoiceStatus('Voice conversation off', 'off');
        return;
      }
      setVoiceStatus('Voice conversation on', 'ready');
      await ensureBargeInAudio();
      startVoiceRecognition();
    });
  }

  function autoSize() {
    input.style.height = 'auto';
    input.style.height = `${Math.min(input.scrollHeight, 180)}px`;
  }
  input.addEventListener('input', autoSize);

  async function refreshHistory() {
    if (window.VP3PageLeavingV1?.() || navigator.onLine === false) return;
    historyListRequest?.abort();
    const controller = new AbortController();
    historyListRequest = controller;
    const timeout = window.setTimeout(() => controller.abort(), 15000);
    try {
      const data = await readChat({action:'list'}, controller.signal);
      if (controller.signal.aborted || historyListRequest !== controller) return;
      history.innerHTML = '';

      const conversations = data.conversations.slice();
      const feed = cfg.mainFeedDestination;
      if (feed && !conversations.some(c => Number(c.id) === feed.conversation_id)) {
        conversations.unshift({id:feed.conversation_id, title:'Main Feed', is_main_feed:1});
      }
      conversations.slice(0,50).forEach(c => {
        const row = document.createElement('div');
        row.className = 'chat-history-row';
        row.dataset.conversationRow = c.id;

        const button = document.createElement('button');
        button.type = 'button';
        button.className =
          'chat-history-item' +
          (Number(c.id) === Number(conversationId) ? ' active' : '');
        button.dataset.conversationId = c.id;
        button.innerHTML =
          `<span>${escapeHtml(Number(c.is_main_feed)===1?'Main Feed':c.title)}</span><small>${escapeHtml(String(c.updated_at || '').slice(5,10))}</small>`;

        const deleteButton = document.createElement('button');
        deleteButton.type = 'button';
        deleteButton.className = 'chat-history-delete';
        deleteButton.dataset.deleteConversation = c.id;
        deleteButton.setAttribute('aria-label', `Delete ${c.title || 'chat'}`);
        deleteButton.title = 'Delete chat';
        deleteButton.textContent = '×';

        if (Number(c.is_main_feed) === 1) {
          row.dataset.mainFeed = '';
          row.append(button);
        } else row.append(button, deleteButton);
        history.appendChild(row);
      });
    } catch (_) {
      // The next successful Chat operation can refresh the sidebar again.
    } finally {
      window.clearTimeout(timeout);
      if (historyListRequest === controller) historyListRequest = null;
    }
  }

  function renderSavedHistoryMessage(message) {
      let context = {sources:[],media:[],stem_media:[],actions:[],cards:[],playlist_title:''};

      if (message.context_json) {
        try {
          context = normalizeContext(JSON.parse(message.context_json));
        } catch (error) {}
      }

      if(unconfirmedAssistantMessage(message,context)){
        lastLoadedMessageId=Math.max(lastLoadedMessageId,Number(message.id||0));
        return;
      }

      const renderedMessage=addMessage(
        message.role === 'user' ? 'user' : 'assistant',
        message.message,
        context.sources,
        context.media,
        context.playlist_title,
        context.stem_media || [],
        context.actions || [],
        context.cards || [],
        context.system_app_action_card || null,
        context.knowledge_actions_r9 || null,
        context.canvas_media || null,
        context.youtube_results || null,
        false
      );
      if(message.role==='assistant'){
        bindResearchCanvasV1(renderedMessage,context.research_canvas_v1,context.media_research_v1);
        bindAdvertisingBrief(renderedMessage,context.advertising_summary);
        bindMorningBrief(renderedMessage,context.brief_actions,message.message);
        bindOperatorBrief(renderedMessage,context.operator_brief);
        bindAdBudgetCard(renderedMessage,context.ad_budget_card);
        bindAdRecoveryCard(renderedMessage,context.ad_recovery_card);
        bindCodingCanvasCardV1(renderedMessage,context.coding_canvas_card_v1);
        bindGmailReviewProjectionV1(renderedMessage,context);
        if(context.source==='agent_curiosity_activity')renderedMessage.dataset.vp3DiscoveryPost='1';
      }
      bindStoredMessagePa3(renderedMessage,message.id,message.role==='assistant'?context.profile_handoff:null,String(message.role||'unknown'),message.created_at);
      if(message.role==='assistant')bindVideoSubmissionV1(renderedMessage,context.video_submission_v1);
      window.VP3PhoneMediaReviewOwnerV1?.mount(renderedMessage,context.media_review_v1);
      bindGmailCaptureMessageV1(renderedMessage,context);
      renderedMessage._vp3ChatSources=context.chat_sources_v1;window.VP3ChatSources?.bindMessage?.(renderedMessage,context.chat_sources_v1);
      renderedMessage._vp3ChatGitHubWatches=context.chat_github_watches_v1;window.VP3ChatGitHubWatches?.bindMessage?.(renderedMessage,context.chat_github_watches_v1);
      if(message.role==='assistant')bindMediaResearchV1(renderedMessage,context);
      if(message.role==='assistant'&&context.music_chat_v1)void window.VP3_MUSIC_CHAT_V1?.attach(renderedMessage,context.music_chat_v1,{live:false});
      if(message.role==='assistant'&&context.music_history_v1)void window.VP3_MUSIC_HISTORY_V1?.attach(renderedMessage,context.music_history_v1,{live:false});
      if(message.role==='assistant'&&context.music_preferences_v1)void window.VP3_MUSIC_PREFERENCES_V1?.attach(renderedMessage,context.music_preferences_v1,{live:false});
      if(message.role==='assistant'&&context.music_session_v1)void window.VP3_MUSIC_SESSION_V1?.attach(renderedMessage,context.music_session_v1,{live:false});
      if(message.role==='assistant'&&context.music_performance_v1)void window.VP3_MUSIC_PERFORMANCE_V1?.attach(renderedMessage,context.music_performance_v1,{live:false});
      if (message.role==='user') bindPairedPhoneMessage(renderedMessage,context);
      if(message.role==='assistant')bindScreenInsightsV1(renderedMessage,context.screen_insights_v1);
      bindFoodMonsterResultIcon(renderedMessage,context.connected_site_provider_v1);
      if(message.role==='assistant')bindGmailResultTime(renderedMessage,context,message.created_at);
      if(message.role==='assistant')bindProfileCallPa3c(renderedMessage,context.profile_call);
      if(message.role==='assistant'){bindPhoneWorkspaceV1(renderedMessage,context.phone_v1);bindPhoneTestV1(renderedMessage,context.phone_test_v1);}
      if(message.role==='assistant')bindProfileSpeechPa4a(renderedMessage,context.profile_speech);
      if(message.role==='assistant')bindProfileAttentionPa4b(renderedMessage,context.profile_attention);
      if(message.role==='assistant')bindInitiativeWorkV1(renderedMessage,context);
      if(message.role==='assistant')applyInitiativeFollowthroughV1(context.initiative_followthrough);
      if(message.role==='assistant')bindCoordinationReplyV1(renderedMessage,context);
      if(message.role==='assistant')bindInitiativeActionV1(renderedMessage,context.initiative_action,context.initiative_followthrough);
      if(message.role==='assistant')bindMeetingActionV1(renderedMessage,context.meeting_action);
      if(message.role==='assistant')bindProductLaunchV1(renderedMessage,context.product_launch);
      lastLoadedMessageId=Math.max(lastLoadedMessageId,Number(message.id||0));
    return renderedMessage;
  }

  // Slots reserve the original ordering without a message id, so an unverified
  // card cannot receive a read receipt, a voice announcement or a reply button.
  function historyFindingSlot(id,label) {
    const slot=document.createElement('div');
    slot.className='message';
    slot.dataset.historyFinding=String(id);
    slot.setAttribute('role','status');
    slot.append(document.createElement('span'),document.createElement('small'));
    slot.lastChild.textContent='Checking '+label+'…';
    thread.insertBefore(slot,thread.querySelector(':scope > .chat-listening-continuation'));
    return slot;
  }

  const historyCardTypes={
    brief:{label:'Morning Brief',noun:'brief',request:{briefs:true}},
    specialist:{label:'specialist updates',noun:'specialist update',request:{specialist_events:true}},
    finding:{label:'Top of Mind',noun:'finding',request:{}}
  };
  function checkHistoryFindings(slots,cid,historyIsCurrent,{label,noun,request}) {
    const unavailable='This saved '+noun+' is no longer available.';
    // Sending in this thread changes chatRevision but leaves its history live.
    const view=historyView;
    const current=()=>view===historyView && cid===conversationId && historyIsCurrent()
      && initiativeIdentityMatchesV1() && !window.VP3PageLeavingV1?.();
    const keepEnd=!historyFocusUnread||!historyPaging?.oldest_unread_message_id;
    const show=(slot,text)=>{slot.lastChild.textContent=text;};
    async function read(){
      if(!current())return;
      const pending=slots.filter(slot=>slot.isConnected && thread.contains(slot));
      if(!pending.length)return;
      for(const slot of pending)show(slot,'Checking '+label+'…');
      const controller=new AbortController();
      historySourceReads.add(controller);
      try{
        const data=await backgroundHistoryRead({action:'history_findings',conversation_id:cid,...request,
          message_ids:pending.map(slot=>Number(slot.dataset.historyFinding)),
          agent_context:{user_agent_id:initiativePage.agent}},controller,current,25000);
        if(!data||!current())return;
        if(data.conversation_id!==cid||data.agent_id!==initiativePage.agent||!Array.isArray(data.messages)){
          throw new Error('Saved card scope changed.');
        }
        const byId=new Map(data.messages.map(row=>[Number(row.id),row]));
        const atEnd=thread.scrollHeight-thread.scrollTop-thread.clientHeight<=32;
        for(const slot of pending){
          if(!current())return;
          if(!thread.contains(slot))continue;
          const id=Number(slot.dataset.historyFinding),row=byId.get(id);
          if(thread.querySelector('[data-chat-message-id="'+id+'"]')){slot.remove();continue;}
          if(row?.role!=='assistant'||typeof row.message!=='string'||!row.message.trim()){
            show(slot,unavailable);continue;
          }
          const element=renderSavedHistoryMessage(row);
          if(element)slot.replaceWith(element);
          else show(slot,unavailable);
        }
        if(atEnd&&keepEnd)thread.scrollTop=thread.scrollHeight;
        window.dispatchEvent(new Event('vp3:chat-history-updated'));
      }catch(error){
        if(!current())return;
        const denied=[401,403,404,419].includes(error?.status);
        const remaining=pending.filter(slot=>thread.contains(slot));
        for(const slot of remaining)show(slot,denied?'Refresh Chat to check access.':'Could not check '+label+'. ');
        if(!denied&&remaining.length){
          const retry=document.createElement('button');retry.type='button';retry.textContent='Retry';
          retry.addEventListener('click',()=>void read(),{once:true});
          remaining[0].lastChild.append(retry);
        }
      }finally{
        historySourceReads.delete(controller);
      }
    }
    // Give the rest of the Feed a paint before starting this one bounded read.
    requestAnimationFrame(()=>requestAnimationFrame(()=>void read()));
  }

  function insertHistoryMessage(element,id) {
    const next=[...thread.querySelectorAll('.message[data-chat-message-id],.message[data-history-finding]')]
      .find(node=>node!==element&&Number(node.dataset.chatMessageId||node.dataset.historyFinding)>Number(id));
    const pending=thread.querySelector('.message:not([data-chat-message-id]):not([data-history-finding])');
    thread.insertBefore(element,next||pending||thread.querySelector(':scope > .chat-listening-continuation'));
  }
  async function openParkedHistorySource(record,button) {
    if(busy||restoringConversation||!contextReady)return;
    const cid=conversationId,revision=chatRevision,authority=historyAuthority,controller=new AbortController();historySourceReads.add(controller);
    const current=()=>revision===chatRevision&&cid===conversationId&&authority===historyAuthority&&initiativeIdentityMatchesV1()&&privateParkedReplies(cid).includes(record);
    button.disabled=true;button.textContent='Opening original post…';const timeout=setTimeout(()=>controller.abort(),30000);
    try{
      const data=await readChat({action:'load',conversation_id:cid,source_message_id:record.reply.message_id},controller.signal);
      if(!current())return;
      const row=data.messages?.find(item=>Number(item.id)===record.reply.message_id&&item.role==='assistant');
      if(!row)throw new Error('Original post unavailable.');
      let element=thread.querySelector('[data-chat-message-id="'+record.reply.message_id+'"]');
      if(!element){element=renderSavedHistoryMessage(row);if(element)insertHistoryMessage(element,row.id);}
      renderParkedInitiativeRepliesV1();element?.scrollIntoView({block:'center'});
    }catch(error){if(current())recoveryStatus('The original post could not be opened. Your saved reply is kept.');}
    finally{clearTimeout(timeout);historySourceReads.delete(controller);if(button.isConnected){button.disabled=false;button.textContent='Open original post';}}
  }

  function recentlySlowHistory(id) {
    try {
      const saved = JSON.parse(sessionStorage.getItem(slowHistoryKey));
      return saved?.id === id && saved.until > Date.now();
    } catch { return false; }
  }
  function historyPage(data) {
    const page=data?.history_page;
    if(!page)return null;
    if(page.version!==1||![3,15].includes(page.limit)||typeof page.has_more!=='boolean'
      ||!Number.isSafeInteger(page.before_message_id)||page.before_message_id<0
      ||page.has_more&&page.before_message_id<1)throw new Error('Invalid conversation page.');
    return {...page};
  }
  function renderHistoryPager() {
    historyPager?.remove();historyPager=null;
    renderNewerHistoryPager();
    if(!historyPaging?.has_more)return;
    historyPager=document.createElement('button');historyPager.type='button';historyPager.className='chat-history-earlier';
    historyPager.dataset.chatHistoryEarlier='';historyPager.textContent='LOAD OLDER POSTS';
    historyPager.addEventListener('click',()=>void loadEarlierHistory());thread.prepend(historyPager);
  }
  function renderNewerHistoryPager() {
    const next=[...thread.querySelectorAll('.message[data-chat-message-id],.message[data-history-finding]')]
      .find(node=>Number(node.dataset.chatMessageId||node.dataset.historyFinding)>Number(historyPaging?.after_message_id||0))
      ||thread.querySelector('.message:not([data-chat-message-id]):not([data-history-finding])')
      ||thread.querySelector(':scope > .chat-listening-continuation');
    historyNewerPager?.remove();historyNewerPager=null;
    if(!historyPaging?.has_newer)return;
    historyNewerPager=document.createElement('button');historyNewerPager.type='button';historyNewerPager.className='chat-history-earlier';
    historyNewerPager.dataset.chatHistoryNewer='';historyNewerPager.textContent='LOAD MORE';
    historyNewerPager.addEventListener('click',()=>void loadNewerHistory());
    thread.insertBefore(historyNewerPager,next?.isConnected?next:null);
  }
  // An unread landing point can be many pages behind the newest saved posts.
  // Paint it first, then fetch one bounded recent page through the original high-water
  // mark. Keep LOAD MORE at the gap. The live cursor may already have advanced.
  async function loadMainFeedTail(page,stillCurrent,attempt=0) {
    const cid=conversationId,through=page.latest_message_id,cursor=page.after_message_id;
    if(historyPaging!==page||page.tailReading||page.tailLoaded||!stillCurrent()||!contextReady||earlierHistoryRead||!page.has_newer
      ||!Number.isSafeInteger(through)||through>=Number.MAX_SAFE_INTEGER
      ||!Number.isSafeInteger(cursor)||cursor<1||through<=cursor||!initiativeIdentityMatchesV1())return;
    const control=new AbortController();
    historySourceReads.add(control);
    const current=()=>!control.signal.aborted&&stillCurrent()&&contextReady&&cid===conversationId
      &&initiativeIdentityMatchesV1()&&historyPaging===page&&!earlierHistoryRead;
    page.tailReading=true;
    const retry=()=>{
      if(historyPaging!==page||!stillCurrent()||!contextReady||!initiativeIdentityMatchesV1())return;
      if(attempt<2){
        setTimeout(()=>{
          if(historyPaging===page&&stillCurrent()&&!window.VP3PageLeavingV1?.())
            void loadMainFeedTail(page,stillCurrent,attempt+1);
        },attempt===0?1000:4000);
      }else page.retryTailAt=Date.now()+30000;
    };
    try{
      const data=await backgroundHistoryRead({action:'load',conversation_id:cid,before_message_id:through+1,
        through_message_id:through},control,current,9000);
      if(!data||!current()||Number(data.conversation?.id)!==cid)return;
      const latest=historyPage(data),rows=data.messages;
      if(!latest||!Array.isArray(rows)||!rows.length||rows.length>15||
          latest.latest_message_id!==through||latest.after_message_id!==through||
          Number(rows.at(-1)?.id)!==through||Number(rows[0]?.id)!==latest.before_message_id||
          rows.some((row,i)=>!Number.isSafeInteger(Number(row.id))||Number(row.id)<=Number(rows[i-1]?.id||0)))return;
      const present=new Set([...thread.querySelectorAll('[data-chat-message-id],[data-history-finding]')]
        .map(el=>Number(el.dataset.chatMessageId||el.dataset.historyFinding)));
      const top=thread.scrollTop;
      for(const row of rows){
        if(!current())return;
        if(Number(row.id)<=cursor||present.has(Number(row.id)))continue;
        const element=renderSavedHistoryMessage(row);
        if(element)insertHistoryMessage(element,row.id);
      }
      const end=latest.before_message_id-1;
      historyPaging={...page,has_newer:end>cursor,gapUntil:end,tailLoaded:true,tailReading:false,retryTailAt:0};
      renderHistoryPager();
      thread.scrollTop=top;
      markChatCanvasSync(cid,chatRevision,'complete');
    }catch(error){
      // The live cursor is already past this page. Retrying a normal poll
      // cannot fill these missing posts. Keep the original high-water mark.
      if(!historySourceReads.has(control)||historyPaging!==page||!stillCurrent()||cid!==conversationId
          ||!contextReady||earlierHistoryRead||!initiativeIdentityMatchesV1())return;
      markChatCanvasSync(cid,chatRevision,'failed',control.signal.aborted?'timeout':error?.status?'server':'network');
      if(!error?.status||[408,429].includes(error.status)||error.status>=500)retry();
      else page.retryTailAt=0;
    }finally{page.tailReading=false;historySourceReads.delete(control);}
  }
  async function loadNewerHistory() {
    if(earlierHistoryRead||!historyPaging?.has_newer||!contextReady)return;
    const cid=conversationId,revision=chatRevision,authority=historyAuthority,cursor=historyPaging.after_message_id,through=historyPaging.gapUntil??historyPaging.latest_message_id;
    const controller=new AbortController();earlierHistoryRead=controller;const button=historyNewerPager;
    const current=()=>cid===conversationId&&revision===chatRevision&&authority===historyAuthority
      &&contextReady&&initiativeIdentityMatchesV1()&&historyParticipant<=0&&!window.VP3ParticipantContinuity?.selectedContext?.();
    button.disabled=true;button.textContent='LOADING NEWER POSTS…';
    const timeout=setTimeout(()=>controller.abort(),30000);
    try {
      const data=await readChat({action:'load',conversation_id:cid,after_message_id:cursor,through_message_id:through},controller.signal);
      if(!current())return;
      const page=historyPage(data);if(!page||!Array.isArray(data.messages)||page.has_newer&&page.after_message_id<=cursor)throw new Error('Invalid history page.');
      const existing=new Set([...thread.querySelectorAll('[data-chat-message-id]')].map(node=>Number(node.dataset.chatMessageId)));
      for(const message of data.messages){
        if(!current()||controller.signal.aborted)return;
        if(existing.has(Number(message.id)))continue;
        const el=renderSavedHistoryMessage(message);if(el)insertHistoryMessage(el,message.id);existing.add(Number(message.id));
      }
      historyPaging={...historyPaging,after_message_id:page.after_message_id,has_newer:page.has_newer};renderHistoryPager();
    }catch(error){if(current()&&button.isConnected){button.disabled=false;button.textContent='RETRY NEWER POSTS';}}
    finally{
      clearTimeout(timeout);if(earlierHistoryRead===controller)earlierHistoryRead=null;
    }
  }
  async function loadEarlierHistory() {
    if(earlierHistoryRead||!historyPaging?.has_more||!contextReady)return;
    const cid=conversationId,revision=chatRevision,authority=historyAuthority,cursor=historyPaging.before_message_id;
    const controller=new AbortController();earlierHistoryRead=controller;
    const current=()=>revision===chatRevision&&cid===conversationId&&authority===historyAuthority
      &&contextReady&&initiativeIdentityMatchesV1()&&historyParticipant<=0&&!window.VP3ParticipantContinuity?.selectedContext?.();
    const button=historyPager;button.disabled=true;button.textContent='LOADING OLDER POSTS…';
    const timeout=setTimeout(()=>controller.abort(new Error('Earlier messages took too long. Try again.')),30000);
    try {
      const data=await readChat({action:'load',conversation_id:cid,before_message_id:cursor},controller.signal);
      if(!current())return;
      if(!Array.isArray(data.messages))throw new Error('Invalid conversation response.');
      const page=historyPage(data);if(!page||page.before_message_id>=cursor&&page.has_more)throw new Error('Invalid conversation page.');
      const anchor=thread.querySelector('.message'),top=anchor?.getBoundingClientRect().top||0;
      const existing=new Set([...thread.querySelectorAll('[data-chat-message-id]')].map(node=>Number(node.dataset.chatMessageId)));
      for(const message of data.messages){
        if(!current()||controller.signal.aborted)return;
        if(existing.has(Number(message.id)))continue;
        const el=renderSavedHistoryMessage(message);if(el)insertHistoryMessage(el,message.id);existing.add(Number(message.id));
      }
      historyPaging={...historyPaging,before_message_id:page.before_message_id,has_more:page.has_more};renderHistoryPager();
      if(anchor)thread.scrollTop+=anchor.getBoundingClientRect().top-top;
    } catch(error) {
      if(current()&&button?.isConnected){button.disabled=false;button.textContent='RETRY OLDER POSTS';button.title=controller.signal.aborted?'Earlier messages took too long. Try again.':'Earlier messages could not load. Try again.';}
    } finally {clearTimeout(timeout);if(earlierHistoryRead===controller)earlierHistoryRead=null;}
  }

  async function loadConversation(id, sourceMessageId = 0, {initialRestore = false, preserveDraft = false} = {}) {
    const historyAtRequest = historyAuthority, ownerAtRequest = Number(cfg.userId), agentAtRequest = Number(cfg.agentId || 0);
    const historyIsCurrent = () => historyAtRequest === historyAuthority && historyParticipant <= 0
      && Number(window.STONEFELLOW_CHAT?.userId) === ownerAtRequest
      && Number(window.STONEFELLOW_CHAT?.agentId || 0) === agentAtRequest
      && !window.VP3ParticipantContinuity?.selectedContext?.();

    if (!sourceMessageId) {
      const sourceParams = new URLSearchParams(location.search);
      const sourceQuery = sourceParams.get('message_id');
      if (Number(sourceParams.get('conversation_id')) === Number(id) && /^[1-9][0-9]{0,15}$/.test(sourceQuery || '')) {
        const sourceCandidate = Number(sourceQuery);
        if (Number.isSafeInteger(sourceCandidate)) sourceMessageId = sourceCandidate;
      }
    }
    let draftSourceMessageId = 0;
    if (!sourceMessageId && historyIsCurrent() && initiativeIdentityMatchesV1()) {
      const draft = recoveryDrafts()[Number(id)];
      if (draft?.initiative_binding === initiativePage.binding && validInitiativeReplyV1(draft.initiative_reply)) {
        draftSourceMessageId = draft.initiative_reply.message_id;
      }
    }
    leaveChat({initialRestore}); const revision = chatRevision;
    const compactHistory = preserveDraft || recentlySlowHistory(Number(id));
    const loadStarted=performance.now();
    window.VP3ChatConnectionDiagnosticsV1?.historyLoad({state:'loading',phase:'request',conversationId:Number(id)});
    restoringConversation++;
    const controller = new AbortController();
    conversationHistoryRead = controller;
    let restoreTimer = 0, slowRestoreTimer = 0;
    try {
    slowRestoreTimer = window.setTimeout(() => {
      if (revision === chatRevision && historyIsCurrent()) {
        try { sessionStorage.setItem(slowHistoryKey, JSON.stringify({id:Number(id), until:Date.now()+3600000})); } catch {}
        recoveryStatus('Still opening this conversation. Your draft is kept.');
        window.VP3ChatConnectionDiagnosticsV1?.historyLoad({state:'loading',conversationId:Number(id),durationMs:Math.round(performance.now()-loadStarted)});
      }
    }, 10000);
    const deadline = new Promise((_, reject) => {
      restoreTimer = window.setTimeout(() => {
        const error=new Error('Conversation loading timed out. Your draft is kept.');reject(error);controller.abort(error);
      }, 30000);
    });
    const load = messageId => readChat({
      action:'load',
      ...(compactHistory ? {compact_history:true} : {}),
      ...(!messageId && initiativeIdentityMatchesV1() ? {defer_briefs:true,defer_findings:true} : {}),
      ...(initialRestore && !messageId && !compactHistory && Number(id)===Number(cfg.mainFeedConversationId)
        ? {start_main_feed:true} : {}),
      conversation_id:Number(id),
      ...(messageId ? {source_message_id:messageId} : {})
    }, controller.signal);
    const loading = load(sourceMessageId || draftSourceMessageId).catch(error => {
      if (draftSourceMessageId && error.message === 'This saved source is unavailable.'
          && revision === chatRevision && historyIsCurrent() && !controller.signal.aborted) {
        return load(0);
      }
      throw error;
    });
    const data = await Promise.race([loading, deadline]);
    if(!Array.isArray(data.messages))throw Object.assign(new Error('Invalid conversation response.'),{code:'invalid_history_response'});

    if(revision!==chatRevision || !historyIsCurrent())return false;
    recoveryStatus(); showChatTurnNotice();
    const disconnectedDraft=preserveDraft||initialRestore?input.value:'';
    if(disconnectedDraft.trim())keepDraft(disconnectedDraft,0,null);
    conversationId = Number(id); contextReady=true; rememberConversation(); restoreDraft();
    if(disconnectedDraft.trim()){
      if(!input.value){input.value=disconnectedDraft;composerDraftOrigin=null;autoSize();keepDraft(input.value,conversationId,null);}
      else if(input.value!==disconnectedDraft)recoveryStatus('Your saved draft is in this Chat. The draft typed while disconnected is kept in New Chat.');
    }
    lastLoadedMessageId = 0;
    document.dispatchEvent(new CustomEvent('stonefellow:task-start',{detail:{title:'Agent Chat · active conversation',key:`chat:${conversationId}`}}));
    thread.querySelectorAll('.message').forEach(el => el.remove());
    if (welcome) welcome.hidden = true;

    setChatCanvasView(
      'chat',
      {
        newChat:false
      }
    );

    historyPaging=historyPage(data);historyFocusUnread=!sourceMessageId;
    // Keep the specialist board proof in its own bounded read. It must not
    // delay a saved brief, a coordination reply or the rest of the thread.
    const cardBatches=new Map();
    for(let index=0;index<data.messages.length;index++){
      if(revision!==chatRevision||!historyIsCurrent())return false;
      controller.signal.throwIfAborted();
      const row=data.messages[index];
      if(row.finding_pending===true&&row.role==='assistant'&&Number.isSafeInteger(row.id)&&row.id>0){
        const type=historyCardTypes[row.brief_pending===true?'brief':row.specialist_pending===true?'specialist':'finding'];
        if(!cardBatches.has(type))cardBatches.set(type,[]);
        cardBatches.get(type).push(historyFindingSlot(row.id,type.label));
      }else renderSavedHistoryMessage(row);
      if((index+1)%8===0&&index+1<data.messages.length){
        window.VP3ChatConnectionDiagnosticsV1?.historyLoad({state:'loading',phase:'rendering',conversationId:Number(id),loaded:index+1,total:data.messages.length,durationMs:Math.round(performance.now()-loadStarted)});
        await new Promise(resolve=>setTimeout(resolve,0));
      }
    }
    renderHistoryPager();
    lastLoadedMessageId=Math.max(lastLoadedMessageId,Number(historyPaging?.latest_message_id)||0);
    for(const pending of (historyPaging?.pending_message_ids||[]).slice(0,40)){
      if(Number.isSafeInteger(pending)&&pending>0&&!pendingAssistantMessages.has(pending))pendingAssistantMessages.set(pending,Date.now());
    }
    const unreadId=historyPaging?.oldest_unread_message_id;
    const unreadLanding=historyFocusUnread&&unreadId>0
      ? thread.querySelector('[data-chat-message-id="'+unreadId+'"],[data-history-finding="'+unreadId+'"]') : null;
    if(unreadLanding)thread.scrollTop+=unreadLanding.getBoundingClientRect().top-thread.getBoundingClientRect().top-64;else thread.scrollTop=thread.scrollHeight;

    document.querySelectorAll('.chat-history-item').forEach(btn => {
      btn.classList.toggle(
        'active',
        Number(btn.dataset.conversationId) === conversationId
      );
    });

    closeNav();
    for(const [type,slots] of cardBatches)checkHistoryFindings(slots,conversationId,historyIsCurrent,type);
    const resumePage=historyPaging;
    if(!sourceMessageId&&!draftSourceMessageId&&resumePage?.has_newer&&Number(cfg.mainFeedConversationId)===conversationId){
      requestAnimationFrame(()=>requestAnimationFrame(()=>{
        if(revision===chatRevision&&historyIsCurrent())void loadMainFeedTail(resumePage,historyIsCurrent);
      }));
    }else if(initialRestore && ['older','newer'].includes(resumePage?.resume_history)){
      const resume=()=>{
        if(revision!==chatRevision||!historyIsCurrent()||historyPaging!==resumePage||!contextReady)return;
        if(resumePage.resume_history==='older')void loadEarlierHistory();
        else void loadNewerHistory();
      };
      // Let the initial rows paint, then use the same cancellable, scoped pager
      // as the manual buttons. A user's navigation or manual paging wins.
      requestAnimationFrame(()=>requestAnimationFrame(()=>{
        if(window.requestIdleCallback)window.requestIdleCallback(resume,{timeout:900});
        else window.setTimeout(resume,0);
      }));
    }
    if (sourceMessageId) thread.querySelector('[data-chat-message-id="'+sourceMessageId+'"]')?.scrollIntoView({block:'center'});
    window.VP3ChatConnectionDiagnosticsV1?.historyLoad({state:'ready',conversationId:Number(id),durationMs:Math.round(performance.now()-loadStarted)});
    return true;
    } catch(error) {
      if(revision===chatRevision&&historyIsCurrent()){
        contextReady=false;
        const status=Number(error.status)||null;
        const reason=/timed out/i.test(error.message)?'timeout':error.name==='AbortError'?'aborted':
          ['history_empty','history_markup','history_json','history_body_read','history_rejected'].includes(error.code)?error.code:
          error.code==='invalid_history_response'?'response':status>=500?'server':
          [401,403,419].includes(status)?'session':error.name==='TypeError'?'network':'unavailable';
        window.VP3ChatConnectionDiagnosticsV1?.historyLoad({state:'failed',conversationId:Number(id),status,reason,durationMs:Math.round(performance.now()-loadStarted)});
      }
      throw error;
    } finally {
      window.clearTimeout(restoreTimer);window.clearTimeout(slowRestoreTimer);restoringConversation--;
      if(conversationHistoryRead===controller)conversationHistoryRead=null;
      if(revision===chatRevision&&!restoringConversation){restoreInitiativeReplyV1();renderParkedInitiativeRepliesV1();}
      if (!initialRestorePending && !restoringConversation) window.dispatchEvent(new Event('vp3:chat-context-ready'));
    }
  }

  function markChatCanvasSync(targetId,revision,state,reason) {
    if(targetId!==conversationId||revision!==chatRevision||!initiativeIdentityMatchesV1())return;
    canvasMessageStatus={revision,conversationId:targetId,state,at:new Date().toISOString(),...(reason?{reason}:{})};
    window.dispatchEvent(new Event('vp3:chat-canvas-status-changed'));
  }

  function chatCanvasStatus(messageIds=[]) {
    const linked=initiativeIdentityMatchesV1()&&contextReady&&!initialRestorePending&&!restoringConversation
      &&conversationId>0&&!historyParticipant&&!window.VP3ParticipantContinuity?.selectedContext?.();
    const ready=Boolean(linked), view=thread.dataset.view==='chat'?'chat':'other';
    const ids=ready&&view==='chat'&&Array.isArray(messageIds)?messageIds.slice(0,8):[];
    const lastSync=ready&&canvasMessageStatus?.revision===chatRevision&&canvasMessageStatus.conversationId===conversationId
      ?{state:canvasMessageStatus.state,at:canvasMessageStatus.at,reason:canvasMessageStatus.reason}:null;
    const known=ready&&canvasActivityStatus?.revision===chatRevision&&canvasActivityStatus.conversationId===conversationId
      ?canvasActivityStatus.knownLatestMessageId:null;
    return {view,ready,busy:Boolean(busy),observedThrough:ready?(historyPaging?.has_newer&&!historyPaging.tailLoaded
        ?Number(historyPaging.after_message_id)||0:lastLoadedMessageId):0,
      ...(known===null?{}:{knownLatestMessageId:known}),lastSync,
      renderedMessageIds:ids.filter(id=>Number.isSafeInteger(id)&&id>0&&thread.querySelector(
        '[data-chat-conversation-id="'+conversationId+'"][data-chat-message-id="'+id+'"][data-chat-message-role="assistant"]')),
    };
  }

  function syncConversationMessagesV101(id, signal, coordinationRefresh=[], gmailRefresh=[]) {
    if (window.VP3PageLeavingV1?.()) return;
    const revision=chatRevision;
    const targetId=Number(id||0);
    const historyAtRequest=historyAuthority;
    const ownerAtRequest=Number(cfg.userId),agentAtRequest=Number(cfg.agentId || 0);
    const bindingAtRequest=cfg.workingAttentionBinding;
    const gmailScopeCurrent=()=>historyAtRequest===historyAuthority&&historyParticipant<=0
      &&!window.VP3ParticipantContinuity?.selectedContext?.()
      &&Number(window.STONEFELLOW_CHAT?.userId)===ownerAtRequest&&Number(window.STONEFELLOW_CHAT?.agentId || 0)===agentAtRequest
      &&window.STONEFELLOW_CHAT?.workingAttentionBinding===bindingAtRequest;
    const current=()=>targetId>0&&targetId===conversationId&&revision===chatRevision&&contextReady
      &&!busy&&!initialRestorePending&&!restoringConversation&&conversationFeedActiveV1()&&!document.hidden&&!signal?.aborted
      &&navigator.onLine!==false&&(!gmailRefresh.length||gmailScopeCurrent());
    if(!current())return;
    const existing=conversationMessageSync;
    if(existing?.conversationId===targetId&&existing.revision===revision&&!existing.controller.signal.aborted){
      const needsProjection=coordinationRefresh.some(id=>!existing.coordinationRefresh.includes(id))
        ||gmailRefresh.some(id=>!existing.gmailRefresh.includes(id));
      return needsProjection ? existing.promise.then(()=>{
        if(current())return syncConversationMessagesV101(targetId,signal,coordinationRefresh,gmailRefresh);
      }) : existing.promise;
    }
    existing?.controller.abort();
    const controller=new AbortController();
    const cancel=()=>controller.abort(signal.reason);
    signal?.addEventListener('abort',cancel,{once:true});
    const timeout=window.setTimeout(()=>controller.abort(),15000);
    const readSignal=controller.signal;
    markChatCanvasSync(targetId,revision,'reading');
    const promise=appendSavedConversationMessagesV101(targetId,revision,readSignal,coordinationRefresh,gmailRefresh,
      ()=>current()&&!readSignal.aborted,gmailScopeCurrent);
    const entry={conversationId:targetId,revision,promise,controller,coordinationRefresh,gmailRefresh};
    conversationMessageSync=entry;
    const finish=error=>{
      window.clearTimeout(timeout);
      signal?.removeEventListener('abort',cancel);
      if(conversationMessageSync!==entry)return;
      conversationMessageSync=null;
      if(targetId===conversationId&&revision===chatRevision&&canvasMessageStatus?.state==='reading'){
        if(error)markChatCanvasSync(targetId,revision,'failed',
          error.name==='AbortError'||readSignal.aborted?'timeout':error.status?'server':'network');
        else {
          canvasMessageStatus=null;
          window.dispatchEvent(new Event('vp3:chat-canvas-status-changed'));
        }
      }
    };
    void promise.then(()=>finish(),finish);
    return promise;
  }

  async function appendSavedConversationMessagesV101(targetId,revision,signal,coordinationRefresh,gmailRefresh,current,gmailScopeCurrent) {
    const refreshing=new Set(coordinationRefresh.slice(0,20));
    const afterId=lastLoadedMessageId;
    const data=await readChat({action:'messages_after',conversation_id:targetId,after_id:afterId,
      pending_message_ids:[...new Set([...gmailRefresh,...refreshing,...pendingAssistantMessageIds()])].slice(0,40),
      agent_context:{user_agent_id:Number(cfg.agentId || 0)}}, signal);
    if(!current())return;
    if(!Array.isArray(data.messages)||(gmailRefresh.length&&Number(data.conversation_id)!==targetId)){
      markChatCanvasSync(targetId,revision,'failed','response');
      return;
    }
    const atEnd = thread.dataset.view === 'chat' && thread.scrollHeight - thread.scrollTop - thread.clientHeight <= 32;
    let liveEmailDraft = null;
    data.messages.forEach(message=>{
      let context={sources:[],media:[],stem_media:[],actions:[],cards:[],playlist_title:''};
      if(message.context_json){try{context=normalizeContext(JSON.parse(message.context_json));}catch(error){}}
      const stored=thread.querySelector('[data-chat-message-id="'+Number(message.id||0)+'"]');
      const refresh=stored&&refreshing.has(Number(message.id))&&(context.coordination_report||context.coordination_reply);
      if(refresh){clearConnectedSitePlayback(stored,false);stored.remove();}
      else if(stored){
        if(typeof message.created_at==='string'&&message.created_at)stored.dataset.chatCreatedAt=message.created_at;
        bindGmailCaptureMessageV1(stored,context);
        if(context.chat_sources_v1||stored._vp3ChatSources){
          if(context.chat_sources_v1?.available===false&&typeof message.message==='string'){
            const body=stored.querySelector('.message-text');if(body)body.textContent=message.message;
          }
          stored._vp3ChatSources=context.chat_sources_v1;window.VP3ChatSources?.bindMessage?.(stored,context.chat_sources_v1);
        }
        if(context.chat_github_watches_v1||stored._vp3ChatGitHubWatches){
          stored._vp3ChatGitHubWatches=context.chat_github_watches_v1;window.VP3ChatGitHubWatches?.bindMessage?.(stored,context.chat_github_watches_v1);
        }
        bindFoodMonsterResultIcon(stored,context.connected_site_provider_v1);
        if(message.role==='assistant'){
          // Reconcile exact rows returned by an existing history read only.
          // Never enqueue another poll, append a duplicate or replay speech.
          if(context.source==='specialist_event_v1'&&gmailScopeCurrent()
             &&Number(stored.dataset.chatConversationId)===targetId&&stored.dataset.chatMessageRole==='assistant'){
            const body=stored.querySelector('.message-text');
            if(body&&typeof message.message==='string'&&body.textContent!==message.message)body.textContent=message.message;
            bindInitiativeWorkV1(stored,context);
          }
          bindAdvertisingBrief(stored,context.advertising_summary);
          bindMorningBrief(stored,context.brief_actions,message.message);
          bindOperatorBrief(stored,context.operator_brief);
          bindAdRecoveryCard(stored,context.ad_recovery_card);
          bindVideoSubmissionV1(stored,context.video_submission_v1);
          window.VP3PhoneMediaReviewOwnerV1?.mount(stored,context.media_review_v1);
          if((context.source==='agent_screen_insights'||stored._vp3ScreenInsightsV1)&&typeof message.message==='string'){
            const body=stored.querySelector('.message-text');
            if(body&&body.textContent!==message.message)body.textContent=message.message;
          }
          bindScreenInsightsV1(stored,context.screen_insights_v1);
          bindGmailResultTime(stored,context,message.created_at);
          if((context.gmail_inbox_review_v1||stored._vp3GmailInboxReviewV1||context.gmail_routine_digest_v1
            ||stored.dataset.gmailRoutinePost==='true')&&gmailScopeCurrent()){
            bindGmailReviewProjectionV1(stored,context);
            if(context.gmail_routine_digest_v1&&typeof message.message==='string'){
              const body=stored.querySelector('.message-text');
              if(body)body.textContent=message.message;
            }
            window.dispatchEvent(new CustomEvent('vp3:chat-gmail-projection-updated',{
              detail:{element:stored,conversationId:targetId,agentId:Number(cfg.agentId || 0)}
            }));
          }
        }
        if(message.role==='assistant'&&stored.querySelector('[data-meeting-action-plan]')
          &&bindMeetingActionV1(stored,context.meeting_action)&&context.meeting_action.status!=='approval_pending'
          &&typeof message.message==='string')stored.querySelector('.message-text').textContent=message.message;
        lastLoadedMessageId=Math.max(lastLoadedMessageId,Number(message.id||0));return;
      }
      if(unconfirmedAssistantMessage(message,context)){
        lastLoadedMessageId=Math.max(lastLoadedMessageId,Number(message.id||0));
        return;
      }
      const renderedMessage=addMessage(message.role==='user'?'user':'assistant',message.message,context.sources,context.media,context.playlist_title,context.stem_media||[],context.actions||[],context.cards||[],context.system_app_action_card||null,context.knowledge_actions_r9||null,context.canvas_media||null,context.youtube_results||null,false);
      if(message.role==='assistant'){
        bindResearchCanvasV1(renderedMessage,context.research_canvas_v1,context.media_research_v1);
        bindAdvertisingBrief(renderedMessage,context.advertising_summary);
        bindMorningBrief(renderedMessage,context.brief_actions,message.message);
        bindOperatorBrief(renderedMessage,context.operator_brief);
        bindAdBudgetCard(renderedMessage,context.ad_budget_card);
        bindAdRecoveryCard(renderedMessage,context.ad_recovery_card);
        bindCodingCanvasCardV1(renderedMessage,context.coding_canvas_card_v1);
        bindGmailReviewProjectionV1(renderedMessage,context);
        if(context.source==='agent_curiosity_activity')renderedMessage.dataset.vp3DiscoveryPost='1';
      }
      bindStoredMessagePa3(renderedMessage,message.id,message.role==='assistant'?context.profile_handoff:null,String(message.role||'unknown'),message.created_at);
      if(message.role==='assistant')bindVideoSubmissionV1(renderedMessage,context.video_submission_v1);
      window.VP3PhoneMediaReviewOwnerV1?.mount(renderedMessage,context.media_review_v1);
      bindGmailCaptureMessageV1(renderedMessage,context);
      renderedMessage._vp3ChatSources=context.chat_sources_v1;window.VP3ChatSources?.bindMessage?.(renderedMessage,context.chat_sources_v1);
      renderedMessage._vp3ChatGitHubWatches=context.chat_github_watches_v1;window.VP3ChatGitHubWatches?.bindMessage?.(renderedMessage,context.chat_github_watches_v1);
      if(message.role==='assistant')bindMediaResearchV1(renderedMessage,context);
      if(message.role==='assistant'&&context.music_chat_v1)void window.VP3_MUSIC_CHAT_V1?.attach(renderedMessage,context.music_chat_v1,{live:false});
      if(message.role==='assistant'&&context.music_history_v1)void window.VP3_MUSIC_HISTORY_V1?.attach(renderedMessage,context.music_history_v1,{live:false});
      if(message.role==='assistant'&&context.music_preferences_v1)void window.VP3_MUSIC_PREFERENCES_V1?.attach(renderedMessage,context.music_preferences_v1,{live:false});
      if(message.role==='assistant'&&context.music_session_v1)void window.VP3_MUSIC_SESSION_V1?.attach(renderedMessage,context.music_session_v1,{live:false});
      if(message.role==='assistant'&&context.music_performance_v1)void window.VP3_MUSIC_PERFORMANCE_V1?.attach(renderedMessage,context.music_performance_v1,{live:false});
      if (message.role==='user') bindPairedPhoneMessage(renderedMessage,context);
      if(message.role==='assistant')bindScreenInsightsV1(renderedMessage,context.screen_insights_v1);
      bindFoodMonsterResultIcon(renderedMessage,context.connected_site_provider_v1);
      if(message.role==='assistant')bindGmailResultTime(renderedMessage,context,message.created_at);
      const next=Array.from(thread.querySelectorAll('[data-chat-message-id]')).find(element=>element!==renderedMessage
        &&Number(element.dataset.chatConversationId)===targetId&&Number(element.dataset.chatMessageId)>Number(message.id));
      if(next)thread.insertBefore(renderedMessage,next);
      if(message.role==='assistant')bindProfileCallPa3c(renderedMessage,context.profile_call);
      if(message.role==='assistant'){bindPhoneWorkspaceV1(renderedMessage,context.phone_v1);bindPhoneTestV1(renderedMessage,context.phone_test_v1);}
      if(message.role==='assistant')bindProfileSpeechPa4a(renderedMessage,context.profile_speech);
      if(message.role==='assistant')bindProfileAttentionPa4b(renderedMessage,context.profile_attention);
      if(message.role==='assistant')bindInitiativeWorkV1(renderedMessage,context);
      if(message.role==='assistant')applyInitiativeFollowthroughV1(context.initiative_followthrough);
      if(message.role==='assistant')bindCoordinationReplyV1(renderedMessage,context);
      if(message.role==='assistant')bindInitiativeActionV1(renderedMessage,context.initiative_action,context.initiative_followthrough);
      if(message.role==='assistant')bindMeetingActionV1(renderedMessage,context.meeting_action);
      if(message.role==='assistant')bindProductLaunchV1(renderedMessage,context.product_launch);
      const messageId=Number(message.id);
      if(!stored&&Number.isSafeInteger(messageId)&&messageId<=afterId&&gmailRefresh.includes(messageId)){
        // Restoring an older post must not reorder the conversation, replay
        // speech or mark intervening posts as read.
        insertHistoryMessage(renderedMessage,messageId);
      }
      if(!stored&&message.role==='assistant'&&Number.isSafeInteger(messageId)&&messageId>afterId){
        queueProactiveVoice(messageId,context,renderedMessage,revision);
        const draft = context.actions?.find(action => action.type === 'email_review' && action.sent !== true
          && action.conversation_id === targetId && /^[a-f0-9]{32}$/.test(String(action.id || '')));
        if (draft) liveEmailDraft = draft;
      }
      lastLoadedMessageId=Math.max(lastLoadedMessageId,Number(message.id||0));
    });
    // A successful incremental poll does not confirm the initial tail.
    if(!historyPaging?.has_newer||historyPaging.tailLoaded)markChatCanvasSync(targetId,revision,'complete');
    if(data.messages.length){
      if (atEnd) thread.scrollTop = thread.scrollHeight;
      window.dispatchEvent(new Event('vp3:chat-history-updated'));
      void refreshHistory();
    }
    if (liveEmailDraft && current() && !document.hidden && !busy && !initialRestorePending && !restoringConversation
        && !historyParticipant && !window.VP3ParticipantContinuity?.selectedContext?.()
        && thread.dataset.view === 'chat' && !input.value.trim() && !initiativeReplyTarget) {
      void window.VP3EmailComposerV1?.openDraft({draft_id:liveEmailDraft.id,agent_id:Number(cfg.agentId || 0),conversation_id:targetId},
        {surface:'canvas',automatic:true});
    }
  }

  history.addEventListener('click', event => {
    const deleteButton = event.target.closest('[data-delete-conversation]');

    if (deleteButton) {
      const id = Number(deleteButton.dataset.deleteConversation || 0);
      if (!id) return;

      const row = deleteButton.closest('.chat-history-row');
      const title = row?.querySelector('.chat-history-item span')?.textContent?.trim() || 'this chat';

      if (!window.confirm(`Delete "${title}"? This cannot be undone.`)) {
        return;
      }

      deleteButton.disabled = true;

      api({action:'delete', conversation_id:id})
        .then(async () => {
          const deletedActive = Number(conversationId) === id;

          keepDraft('',id);
          const parked=privateParkedReplies(id);
          if(parked.length){
            for(const record of parked)parkedReplies.delete(parkedReplyId(id,record.reply.message_id));
            saveParkedReplies();
          }
          row?.remove();
          if (deletedActive) {
            // Return to the existing feed without entering the + flow or retaining a deleted id.
            leaveChat();
            conversationId = 0;
            contextReady = false;
            keepDraft('',id);
            rememberConversation();
            thread.querySelectorAll('.message').forEach(el => el.remove());
            const target = cfg.mainFeedDestination?.conversation_id || Number(history.querySelector('[data-conversation-id]')?.dataset.conversationId);
            if (target) await openHistoryChat(target);
            else { contextReady = true; restoreDraft(); setChatCanvasView('chat'); }
          }
          await refreshHistory();
        })
        .catch(error => {
          deleteButton.disabled = false;
          alert(error.message);
        });

      return;
    }

    const button = event.target.closest('.chat-history-item');
    if (button) openHistoryChat(Number(button.dataset.conversationId)).catch(error => alert(error.message));
  });

  async function openHistoryChat(id) {
    const feed = cfg.mainFeedDestination;
    if (feed && id === feed.conversation_id && Number(cfg.agentId) !== feed.agent_id) {
      const destination = new URL(window.STONEFELLOW_AGENT_IDENTITY_V236.chatBaseUrl, location.href);
      destination.searchParams.set('agent', feed.agent_id || 'system');
      destination.searchParams.set('conversation_id', feed.conversation_id);
      window.location.assign(destination);
      return;
    }
    return loadConversation(id);
  }

  newButton.addEventListener(
    'click',
    event => {
      if (!event.isTrusted || initializingConversationPa3) return;
      beginNewChat();
      const revision = chatRevision;
      void ensureConversationPa3(true).catch(error => {
        if (revision === chatRevision && !conversationId && thread.dataset.view === 'chat') {
          const status = Number(error.status) || 0;
          if ([403,419].includes(status)) {
            window.dispatchEvent(new Event('vp3:chat-access-changed'));
            showChatTurnNotice('Your Chat access changed. Refresh Chat before trying again. Your draft is kept.');
            return;
          }
          const reason = status ? ' (HTTP ' + status + ')' : '';
          showChatTurnNotice('Could not create the chat' + reason + '. Your draft is kept. Use + to try again.');
          window.dispatchEvent(new Event('vp3:canvas-list-updated'));
        }
      });
    }
  );

  function cancelYoutubeLocalTurn() {
    if (!youtubeLocalTurn) return;
    youtubeLocalTurn = null;
    busy = false;
    send.disabled = false;
    input.disabled = false;
  }

  async function runYoutubeLocalTurn(message, action, youtube = window.VP3_CHAT_YOUTUBE_V1) {
    if (!youtube || !action || busy || !contextReady || initialRestorePending || restoringConversation
        || initiativeReplyTarget || window.VP3ParticipantContinuity?.selectedContext()) return null;
    const turn = {};
    youtubeLocalTurn = turn;
    busy = true;
    send.disabled = true;
    input.disabled = true;
    input.value = '';
    autoSize();
    keepDraft('');
    setChatCanvasView('chat', {newChat:conversationId < 1});
    addMessage('user', message.trim());
    try {
      const response = await youtube.runCommand(action);
      if (youtubeLocalTurn !== turn) return null;
      const actions = response.settings && youtube.settingsUrl
        ? [{type:'open_url', url:youtube.settingsUrl, label:'YouTube settings'}] : [];
      const reply = addMessage('assistant', response.answer, [], [], '', [], actions, [], null, null, null, response.results);
      if (action === 'recent') reply.dataset.vp3YoutubePrivate = '1';
      return response.answer;
    } finally {
      if (youtubeLocalTurn === turn) {
        cancelYoutubeLocalTurn();
        input.focus();
      }
    }
  }

  window.addEventListener('vp3:youtube-recent', () => {
    if (!input.value.trim()) void runYoutubeLocalTurn('/youtube history', 'recent');
  });

  function gmailReviewActionLabel(message) {
    if (/^Draft reply to Gmail (?:follow-up [1-9][0-9]{0,14}|search item [a-f0-9]{2,1500}): [^\u0000-\u001f\u007f-\u009f\u2028\u2029]{1,600}$/u.test(message)) {
      return 'Draft reply to selected Gmail message';
    }
    const match = /^(?:(Reply|Draft reply|Auto reply) to Gmail review item [a-f0-9]{64}|(Reply|Draft reply) to Gmail (?:matched item [a-f0-9]{64} [a-zA-Z0-9_-]{1,190} [a-f0-9]{64}|follow-up [1-9][0-9]{0,15}|search item [a-f0-9]{2,1500}))$/.exec(message);
    return match ? (match[1] || match[2]) + ' to selected Gmail message' : '';
  }

  function activeImageConflictV1(data) {
    const conflict=data.canvas_media?.image_conflict,receipt=data.tool_receipt;
    return conflict?.contract==='vp3.image-conflict.v1'
      &&typeof conflict.generation_id==='string'&&/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/.test(conflict.generation_id)
      &&Number.isSafeInteger(conflict.job_id)&&conflict.job_id>0&&['queued','generating','paused'].includes(conflict.status)
      &&['chat','media_library'].includes(conflict.origin)&&Number.isSafeInteger(conflict.agent_id)&&conflict.agent_id>=0
      &&Number.isSafeInteger(conflict.conversation_id)&&conflict.conversation_id>=0
      &&(conflict.user_message_id===null||Number.isSafeInteger(conflict.user_message_id)&&conflict.user_message_id>0)
      &&typeof conflict.provider_started==='boolean'
      &&receipt?.contract==='vp3.tool-receipt.v1'&&receipt.capability==='images.generate'
      &&receipt.operation==='queue'&&receipt.status==='blocked'&&receipt.reason==='active_request'
      &&receipt.record_id===0&&receipt.count===0
      &&Array.isArray(data.canvas_media.generation_ids)&&data.canvas_media.generation_ids.length===0;
  }

  function recoverBlockedImageDraftV1(request,reference) {
    if(request.voiceSubmission||request.parkedReply||!initiativeIdentityMatchesV1()||historyParticipant
      ||request.historyAuthority!==historyAuthority||window.VP3ParticipantContinuity?.selectedContext?.())return;
    if(request.conversationId===0)keepDraft('',0,null);
    // A later edit (including clearing a replacement draft) wins over this
    // response. The attachment is never restored or replaced by response data.
    if(request.composerDraftRevision!==composerDraftRevision||input.value||composerDraftValue()){
      keepDraft(composerDraftValue(),conversationId,null);return;
    }
    let currentReference;
    try{currentReference=window.VP3ImageComposer?.requestContext?.(conversationId)||null;}catch(_){keepDraft('',conversationId,null);return;}
    if(Boolean(reference)!==Boolean(currentReference)||reference&&(reference.selectionId!==currentReference.selectionId
      ||reference.assetId!==currentReference.assetId||reference.conversationId!==currentReference.conversationId
      ||JSON.stringify(reference.assetIds||[])!==JSON.stringify(currentReference.assetIds||[])
      ||JSON.stringify(reference.referenceRevisions||[])!==JSON.stringify(currentReference.referenceRevisions||[]))){
      keepDraft('',conversationId,null);return;
    }
    input.value=request.message;composerDraftOrigin={kind:'restored_draft',text:request.message};autoSize();
    keepDraft(request.message,conversationId,null);
    recoveryStatus('Your image prompt is kept. After the earlier request is resolved, press Send to try again.');
  }

  function cancelEmailInstructionTurnV1() {
    if (!emailInstructionTurn) return;
    emailInstructionTurn = null;
    busy = false;send.disabled = false;input.disabled = false;
  }

  async function sendMessage(message, inputMode = 'text', openGmailDraft = false, routeTrace = null) {
    if (busy || emailInstructionTurn || !contextReady || initialRestorePending || restoringConversation || !message.trim()) return;
    const submittedAt=window.performance?.now?.();
    let gmailCaptureRequest=null;
    try{gmailCaptureRequest=gmailCaptureRequestV1(message);}catch(error){showChatTurnNotice(error.message);return;}
    let sourceRequest=null;
    try{sourceRequest=window.VP3ChatSources?.requestContext?.(conversationId,message)||null;}
    catch(error){showChatTurnNotice(error.message);return;}
    if(sourceRequest&&gmailReviewActionLabel(message)){showChatTurnNotice('Clear the selected sources before applying an email action. Your request is kept.');return;}
    if(sourceRequest&&window.VP3ProjectKnowledgeR6?.value?.()?.attachments?.length){
      showChatTurnNotice('Choose either the selected email/capture sources or your attached Knowledge sources for this request. Both selections and your draft are kept.');return;
    }
    window.VP3AgentEyes?.presentation?.cancel();
    const voiceSubmission=inputMode==='voice'||window.STONEFELLOW_CHAT_CONTINUITY?.pendingVoiceSubmit?.()===true;
    let imageReference=null;
    try{imageReference=window.VP3ImageComposer?.requestContext?.(conversationId)||null;}
    catch(error){
      openTurnTrace(voiceSubmission?'voice':'image',routeTrace)?.event('image.failed',traceFailure(error,'reference'));
      recoveryStatus(error.message);return;
    }
    const findingReply=message.trim().startsWith('Regarding question #');
    if(findingReply&&(!/^Regarding question #[1-9]\d* —\s*\S/u.test(message.trim())||initiativeReplyTarget
        ||imageReference||sourceRequest||gmailCaptureRequest||historyParticipant||window.VP3ParticipantContinuity?.selectedContext?.()
        ||window.VP3ProjectKnowledgeR6?.value?.()?.attachments?.length)){
      showChatTurnNotice('Enter an answer after the question number in private Chat and clear any other replies or attachments. Your draft is kept.');return;
    }
    if((findingReply||initiativePosts.size)&&!initiativeIdentityMatchesV1()){
      clearInitiativeReplyV1(true);recoveryStatus('The account or session changed. Refresh Chat before replying to an Agent update.');return;
    }
    if(!findingReply&&!sourceRequest&&!gmailCaptureRequest&&!imageReference&&!historyParticipant&&!initiativeReplyTarget
        &&!window.VP3ParticipantContinuity?.selectedContext?.()&&!window.VP3ProjectKnowledgeR6?.value?.()?.attachments?.length
        &&typeof window.VP3PhoneFollowupDraftV1==='function'){
      const draft=window.VP3PhoneFollowupDraftV1(message);
      if(!draft&&window.VP3PhoneDelegationV1?.prepare(message)){
        if(input.value===message){input.value='';autoSize();keepDraft('',conversationId);}
        if(voiceSubmission){
          const id='phone-review-'+crypto.randomUUID();
          for(const state of ['started','handled'])window.dispatchEvent(new CustomEvent('vp3:chat-route',{detail:{id,state,voiceTurn:true}}));
        }
        showChatTurnNotice('Phone tasks opened. Review any assignment before sending.');
        return;
      }
      if(draft){
        if(draft==='prepared'&&input.value===message){input.value='';autoSize();keepDraft('',conversationId);}
        showChatTurnNotice(draft==='prepared'?'Review the instructions in the open phone conversation. Nothing has been sent.':'Your drafts are unchanged.');
        return;
      }
    }
    const emailComposer = window.VP3EmailComposerV1;
    const emailScope = {owner_key:String(cfg.userId),agent_id:Number(cfg.agentId || 0),conversation_id:Number(conversationId || 0)};
    const emailInstruction = !findingReply && !sourceRequest && !gmailCaptureRequest && !imageReference && !historyParticipant
      && !window.VP3ParticipantContinuity?.selectedContext?.()
      && typeof emailComposer?.handleChatInstruction === 'function'
      ? emailComposer.matchInstruction?.(message,emailScope) : null;
    if (emailInstruction) {
      if (initiativeReplyTarget) {
        showChatTurnNotice(voiceSubmission
          ? 'An Agent reply is selected. Finish or close that reply, then repeat your instruction for the email draft.'
          : 'An Agent reply is selected. Finish or close that reply before applying an instruction to the email draft. Your text is kept.');
        return;
      }
      const revision = chatRevision, authority = historyAuthority, original = input.value, inputRevision = composerDraftRevision;
      const turn = {revision,authority};
      const currentEmailIdentity = () => emailInstructionTurn === turn && revision === chatRevision && authority === historyAuthority
        && emailScope.owner_key === String(window.STONEFELLOW_CHAT?.userId)
        && emailScope.agent_id === Number(window.STONEFELLOW_CHAT?.agentId || 0)
        && !historyParticipant && !window.VP3ParticipantContinuity?.selectedContext?.();
      const currentEmailTurn = () => currentEmailIdentity() && emailScope.conversation_id === Number(conversationId || 0);
      if (navigator.onLine === false) {
        keepDraft(original,emailScope.conversation_id);
        showChatTurnNotice(voiceSubmission && !original.trim()
          ? 'You are offline. Your email draft is kept; repeat the instruction when you reconnect.'
          : 'You are offline. Your email instruction is kept.');
        return;
      }
      emailInstructionTurn = turn;send.disabled = true;input.disabled = true;
      if (inputMode === 'voice') stopVoiceRecognition();
      try {
        if (['queue','sent'].includes(emailInstruction.kind) && emailScope.conversation_id === 0) {
          // Chat initialization owns its own async lock and requires busy=false.
          // The email turn token prevents a competing submit during that wait.
          const ensured = await ensureConversationPa3();
          if (!currentEmailIdentity()) return;
          if (!Number.isSafeInteger(ensured) || ensured < 1 || ensured !== Number(conversationId || 0)) {
            showChatTurnNotice('The private Chat could not be opened. Your text is kept; try opening the Gmail view again.');
            return;
          }
          emailScope.conversation_id = ensured;
        }
        if (!currentEmailTurn()) return;
        busy = true;
        // The match includes the selected draft revision captured before any
        // await. A changed selection must never fall through to a model turn.
        const result = await emailComposer.handleChatInstruction(message,emailScope,emailInstruction);
        if (!currentEmailTurn()) return;
        const completed = result?.handled === true && result.ok === true;
        if (completed && input.value === original && composerDraftRevision === inputRevision && original.trim() === message.trim()) {
          input.value = '';autoSize();keepDraft('',emailScope.conversation_id);
        } else keepDraft(input.value,emailScope.conversation_id);
        const notice = !completed && voiceSubmission && !input.value.trim()
          ? 'The email instruction was not completed. Your draft is kept; check the editor, then repeat your instruction.'
          : result?.handled === true && typeof result.message === 'string' && result.message
          ? result.message.slice(0,500) : 'The selected email draft changed. Your instruction is kept; reopen the draft and try again.';
        showChatTurnNotice(notice);
        if (inputMode === 'voice' && voiceMode) await speakAgentResponse(notice);
      } catch (error) {
        if (!currentEmailTurn()) return;
        keepDraft(input.value,emailScope.conversation_id);
        showChatTurnNotice(voiceSubmission && !input.value.trim()
          ? 'The email change could not be completed. Your draft is kept; check the editor, then repeat your instruction.'
          : 'The email change could not be completed. Your instruction is kept; check the open draft before trying again.');
      } finally {
        if (emailInstructionTurn === turn) {
          const resumeVoice = currentEmailTurn() && inputMode === 'voice' && voiceMode && !voiceSpeaking;
          cancelEmailInstructionTurnV1();
          if (resumeVoice) window.setTimeout(startVoiceRecognition,220);
        }
      }
      return;
    }
    if(!sourceRequest&&!gmailCaptureRequest&&!imageReference&&!initiativeReplyTarget&&!historyParticipant&&!window.VP3ParticipantContinuity?.selectedContext()
      &&/^(?:please\s+)?(?:call me|test (?:my )?phone(?: number)?|connect my phone|sync my phone|set up my phone)[.!?]*$/i.test(message.trim())
      &&typeof window.VP3PhoneWorkspaceV1?.openOwnerSetup==='function'){
      if(inputMode==='voice')stopVoiceRecognition();
      setChatCanvasView('chat',{newChat:conversationId<1});
      const opened=await window.VP3PhoneWorkspaceV1.openOwnerSetup();
      if(opened){input.value='';autoSize();keepDraft('',conversationId);return;}
    }
    const musicAction = !findingReply && !sourceRequest && !gmailCaptureRequest && !imageReference && !initiativeReplyTarget && !historyParticipant
      && !window.VP3ParticipantContinuity?.selectedContext?.() ? window.VP3_MUSIC_CHAT_V1?.command(message) : null;
    if (musicAction) {
      if (inputMode === 'voice') stopVoiceRecognition();
      const answer = await runYoutubeLocalTurn(message, musicAction, window.VP3_MUSIC_CHAT_V1);
      if (answer && inputMode === 'voice' && voiceMode) {
        await speakAgentResponse(answer);
        if (!voiceSpeaking) window.setTimeout(startVoiceRecognition, 220);
      }
      return;
    }
    const youtubeAction = !findingReply && window.VP3_CHAT_YOUTUBE_V1?.command(message);
    if (!sourceRequest && !gmailCaptureRequest && youtubeAction && !initiativeReplyTarget && !window.VP3ParticipantContinuity?.selectedContext()) {
      if (inputMode === 'voice') stopVoiceRecognition();
      const answer = await runYoutubeLocalTurn(message, youtubeAction);
      if (answer && inputMode === 'voice' && voiceMode) {
        await speakAgentResponse(answer);
        if (!voiceSpeaking) window.setTimeout(startVoiceRecognition, 220);
      }
      return;
    }
    const initiativeReply=gmailCaptureRequest||sourceRequest?null:initiativeReplyForSendV1(message);
    if(initiativeReply===false)return;
    const voiceReplyId=initiativeReply && window.VP3ConversationControls?.ownsProactiveReply?.(initiativeReply.message_id)
      ? initiativeReply.message_id : null;
    const savedReply=initiativeReply&&parkedReplies.get(parkedReplyId(conversationId,initiativeReply.message_id));
    const retryingParked=Boolean(savedReply&&!savedReply.stale&&savedReply.reply.reply_ref===initiativeReply.reply_ref
      &&savedReply.reply.revision===initiativeReply.revision&&savedReply.text===message.trim());
    const gmailAction = gmailReviewActionLabel(message);
    const newestStored = Array.from(thread.querySelectorAll('[data-chat-message-id]')).at(-1);
    const gmailOfferId = !initiativeReply && newestStored?.dataset.gmailConversationOffer === 'true'
      && Number(newestStored.dataset.chatConversationId) === conversationId ? Number(newestStored.dataset.chatMessageId) : 0;
    if (navigator.onLine === false) {
      openTurnTrace(voiceSubmission?'voice':'text',routeTrace)?.event('request.failed',{stage:'prepare',reason:'offline'});
      if(voiceReplyId) window.VP3VoiceDiagnostics?.record('reply','failed','reply_send_failed',voiceReplyId);
      if(voiceReplyId&&parkCurrentProactiveReplyV1()){
        window.dispatchEvent(new CustomEvent('stonefellow:chat-context-changing',{detail:{preserveTranscriptSource:true}}));
        showChatTurnNotice('You are offline. Your reply is saved with the original Agent update.');
        return;
      }
      keepDraft(message);
      recoveryStatus(gmailAction ? 'You are offline. Reopen the Gmail message to try again.' : 'You are offline. Your message is kept.');
      return;
    }
    recoveryStatus();
    showChatTurnNotice();

    const imageHint=sourceRequest||gmailCaptureRequest||initiativeReply?'':imageRequestHint(message,imageReference);
    const trace=openTurnTrace(voiceSubmission?'voice':imageHint?'image':'text',routeTrace);
    const references=imageReference?(imageReference.assetIds?.length||1):0;
    trace?.event('chat.submit',{route:imageHint?'image':initiativeReply?'reply':'chat',references});
    if(imageHint)trace?.event('image.submit',{references});
    const workingContextRef=sourceRequest?null:window.VP3_COGNITIVE_PRESENTATION?.followUpReference?.(conversationId,
      {explicitOnly:Boolean(imageReference||imageHint)});
    const followSend=thread.scrollHeight-thread.scrollTop-thread.clientHeight<96;

    setChatCanvasView(
      'chat',
      {
        newChat:
          conversationId < 1
      }
    );

    busy = true;
    const visualAssociation=initiativeReply?JSON.stringify(initiativeReply):'';
    const visualTurn=initiativeVisualRetry&&initiativeVisualRetry.conversationId===conversationId
      &&initiativeVisualRetry.message===message.trim()&&initiativeVisualRetry.association===visualAssociation?initiativeVisualRetry:
      {conversationId,message:message.trim(),association:visualAssociation,elements:[]};
    initiativeVisualRetry=null;
    const turn=window.VP3ChatConnectionDiagnosticsV1?.startTurn?.(submittedAt,voiceSubmission);
    const request={controller:new AbortController(),revision:++chatRevision,conversationId,message:message.trim(),initiativeReply,visualTurn,
      composerDraftRevision,historyAuthority,voiceSubmission,gmailCaptureRequest,sourceRequest,turn};
    // Bind transport recovery to this draft, Chat and exact photo selection.
    // Success clears the draft, so an intentional repeat gets a fresh key.
    if(!voiceSubmission&&!sourceRequest&&!gmailCaptureRequest&&!initiativeReply){
      const binding=JSON.stringify([imageReference?.assetIds??imageReference?.assetId??null,
        imageReference?.referenceRevisions??null,imageReference?.canvasTarget??null]);
      const draft=recoveryDrafts()[conversationId];
      const previous=draft?.text?.trim()===request.message?draft.submission:null;
      request.submission=previous?.binding===binding&&/^[A-Za-z0-9:_.-]{8,160}$/.test(previous.key)
        ?previous:{binding,key:globalThis.crypto?.randomUUID?.()||('chat:'+Date.now().toString(36)+Math.random().toString(36).slice(2))};
    }
    // A voice failure or reload must never restore a submitted utterance to
    // the active composer. Persist it at the exact post until delivery is confirmed.
    request.parkedReply=voiceReplyId?rememberParkedInitiativeReplyV1(conversationId,initiativeReply,request.message,true)
      :retryingParked?savedReply:null;
    request.parkedReplyInFlight=Boolean(request.parkedReply);
    const automaticVoiceRequestId=request.parkedReply?.automatic_voice_request_id;
    const automaticVoiceReply=typeof automaticVoiceRequestId==='string'&&automaticVoiceRequestId.length>0&&automaticVoiceRequestId.length<=160;
    // Preserve literal Chat 0 through a lost acknowledgement and reload; the
    // server's newly created Chat must not replace the original retry scope.
    rememberConversation();
    pendingSend=request;
    const emitTurn=state=>document.dispatchEvent(new CustomEvent('stonefellow:chat-turn',{detail:{
      state,turn:request.revision,voice:request.voiceSubmission,conversationId:Number(request.conversationId||0)
    }}));
    emitTurn('pending');
    lastParticipantQuestion=gmailAction?null:{message:request.message,conversation_id:request.conversationId,at:Date.now(),submitted:true};
    request.timer=setTimeout(() => {request.stopReason='timeout';request.controller.abort();},120000);showStop();
    if(request.parkedReply){
      keepDraft('',request.conversationId,null);
      renderParkedInitiativeRepliesV1();
    }else keepDraft(request.message,request.conversationId);
    send.disabled = true; input.disabled=true;
    if (inputMode === 'voice') {
      stopVoiceRecognition();
      setVoiceStatus('Thinking…', 'thinking');
    }

    const userMessage=addMessage('user',gmailAction||message.trim(),[],[],'',[],[],[],null,null,null,null,followSend);
    visualTurn.elements.push(userMessage);
    input.value = '';
    autoSize();

    const typing = addTyping(imageHint,followSend); request.typing=typing;
    trace?.event('chat.pending');
    let gmailDraft = null;

    try {
      const browserContextRuntime=window.VP3_BROWSER_CONTEXT_V2130_RUNTIME;
      const browserAgentContext=!sourceRequest&&browserContextRuntime&&typeof browserContextRuntime.agentContext==='function'
        ? browserContextRuntime.agentContext()
        : null;
      const payload={
        action:'send',
        reminder_request_id:globalThis.crypto?.randomUUID?.()||('reminder:'+Date.now().toString(36)+Math.random().toString(36).slice(2)),
        reminder_timezone:Intl.DateTimeFormat().resolvedOptions().timeZone,
        music_request_id:window.VP3_MUSIC_CHAT_V1?.requestId(message,conversationId),
        music_performance_request_id:window.VP3_MUSIC_PERFORMANCE_V1?.requestId(message,conversationId),
        conversation_id:conversationId,
        message:message.trim(),
        input_mode:voiceSubmission ? 'voice' : 'text'
      };
      if(request.submission)payload.idempotency_key=request.submission.key;
      const modelChoice=window.VP3ChatModelV1?.selection();
      if(modelChoice)payload.chat_model_v1=modelChoice;
      if(gmailCaptureRequest)payload.gmail_capture_v1=gmailCaptureRequest;
      if(sourceRequest)payload.chat_sources_v1=sourceRequest;
      if(workingContextRef)payload.working_context_ref=workingContextRef;
      if(imageReference){
        if(Array.isArray(imageReference.assetIds)){payload.image_reference_asset_ids=imageReference.assetIds;payload.image_reference_revisions=imageReference.referenceRevisions;}
        else payload.image_reference_asset_id=imageReference.assetId;
        if(imageReference.canvasTarget)payload.canvas_image_target=imageReference.canvasTarget;
      }
      if(initiativeReply)payload.initiative_reply=initiativeReply;
      if(automaticVoiceReply){
        payload.initiative_reply_auto_voice=true;
        payload.idempotency_key=automaticVoiceRequestId;
      }
      if(Number.isSafeInteger(gmailOfferId)&&gmailOfferId>0)payload.gmail_offer_message_id=gmailOfferId;
      const knowledgeScopeRuntime=window.StonefellowKnowledgeScopeV162;
      if(!sourceRequest&&knowledgeScopeRuntime&&typeof knowledgeScopeRuntime.value==='function'){
        payload.knowledge_scope=knowledgeScopeRuntime.value();
      }
      if(!sourceRequest&&window.VP3ProjectKnowledgeR6)payload.project_knowledge_r6=window.VP3ProjectKnowledgeR6.value();
      const revision=sourceRequest?null:window.VP3KnowledgeRevisionsR11?.value(message);if(revision)payload.knowledge_revision=revision;
      if(browserAgentContext)payload.agent_context=browserAgentContext;
      const transcriptCanvas=window.STONEFELLOW_TRANSCRIPTION_CANVAS;
      const transcriptSource=sourceRequest?null:transcriptCanvas?.sourceContext?.();
      const transcriptSelection=sourceRequest?null:transcriptCanvas?.selection?.();
      const transcriptSessionId=Number(transcriptSource?.session_id??transcriptSelection?.session_id??0);
      if(transcriptSource?.cleared||transcriptSessionId>0){
        payload.agent_context={...(payload.agent_context||{}),transcript_session_id:transcriptSessionId,
          transcript_selected_text:transcriptSelection?.session_id===transcriptSessionId?String(transcriptSelection.selected_text||'').slice(0,6000):'',
          ...(transcriptSource?.cleared?{transcript_source_cleared:true}:transcriptSource?.session_id?{transcript_source_selected:true}:{})};
      }
      const screenShare=window.VP3AgentScreenShare;
      const screenContext=sourceRequest?null:screenShare?.contextForPrompt?.(payload.message);
      if(screenContext){
        const context={...payload.agent_context};
        delete context.screen_observation;
        delete context.screen_observations;
        payload.agent_context={...context,...screenContext};
      }else if(!sourceRequest){
        const screenObservation=screenShare?.context();
        if(screenObservation)payload.agent_context={...(payload.agent_context||{}),screen_observation:screenObservation};
      }
      const data = await new Promise((resolve, reject) => {
        const abort = () => reject(new DOMException('Chat request stopped or timed out.', 'AbortError'));
        request.controller.signal.addEventListener('abort', abort, {once:true});
        api(payload, request.controller.signal,turn,trace).then(resolve, reject)
          .finally(() => request.controller.signal.removeEventListener('abort', abort));
      });
      if(pendingSend!==request||request.revision!==chatRevision||request.controller.signal.aborted)return;
      if(trace){
        trace.stage='validate';
        trace.event('request.done',{replayed:data.replayed===true});
      }
      if (data.phone_tracking_context && !phoneReplyCurrentV1(data)) { request.typing?.remove(); return; }
      const imageConflict=activeImageConflictV1(data);
      if(imageConflict&&(!initiativeIdentityMatchesV1()||request.historyAuthority!==historyAuthority||historyParticipant
        ||window.VP3ParticipantContinuity?.selectedContext?.()||conversationId!==request.conversationId
        ||Number(data.agent_id)!==initiativePage.agent||!Number.isSafeInteger(data.conversation_id)||data.conversation_id<1
        ||request.conversationId>0&&data.conversation_id!==request.conversationId
        ||![data.user_message_id,data.assistant_message_id].every(id=>Number.isSafeInteger(id)&&id>0))){
        request.typing?.remove();return;
      }
      if((initiativeReply||data.initiative_followthrough)&&!initiativeIdentityMatchesV1()){
        clearInitiativeReplyV1();recoveryStatus('The account or session changed. Refresh Chat before continuing.');return;
      }
      const returnedFollowthrough=data.initiative_followthrough;
      const receipt=data.tool_receipt;
      const imageJobs=data.canvas_media?.generation_ids;
      const detachedImageReply=automaticVoiceReply&&!returnedFollowthrough&&data.initiative_reply_detached==='image_request'
        &&Number(data.conversation_id)===request.conversationId&&Number(data.agent_id)===initiativePage.agent
        &&[data.user_message_id,data.assistant_message_id].every(id=>Number.isSafeInteger(id)&&id>0)
        &&receipt?.contract==='vp3.tool-receipt.v1'&&receipt.capability==='images.generate'&&receipt.operation==='queue'
        &&(receipt.status==='completed'
          ? Number.isSafeInteger(receipt.record_id)&&receipt.record_id>0&&Array.isArray(imageJobs)
            && imageJobs.length===1&&/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/.test(imageJobs[0])
          : ['blocked','failed'].includes(receipt.status)&&!imageJobs?.length);
      if(request.parkedReply&&!returnedFollowthrough&&!detachedImageReply){
        throw new Error('Chat could not confirm the reply to this Agent update.');
      }
      if(returnedFollowthrough&&(!validInitiativeReplyV1(returnedFollowthrough)
        ||returnedFollowthrough.owner_user_id!==initiativePage.owner||returnedFollowthrough.agent_id!==initiativePage.agent
        ||returnedFollowthrough.conversation_id!==request.conversationId||Number(data.conversation_id)!==request.conversationId
        ||!Number.isSafeInteger(returnedFollowthrough.run_id)||returnedFollowthrough.run_id<1
        ||!initiativeStates.has(returnedFollowthrough.state)||!Number.isSafeInteger(returnedFollowthrough.reply_message_id)||returnedFollowthrough.reply_message_id<1
        ||returnedFollowthrough.reply_message_id!==Number(data.user_message_id)
        ||!Number.isSafeInteger(Number(data.assistant_message_id))||Number(data.assistant_message_id)<1
        ||!Number.isSafeInteger(returnedFollowthrough.continuation_run_id)||returnedFollowthrough.continuation_run_id<0
        ||initiativeReply&&(returnedFollowthrough.message_id!==initiativeReply.message_id||returnedFollowthrough.reply_ref!==initiativeReply.reply_ref))){
        const invalidReply=new Error('The Agent reply could not be matched to this Chat. Your message is kept.');invalidReply.status=422;throw invalidReply;
      }
      if (!Number(data.conversation_id) || typeof data.answer !== 'string') throw new Error('Invalid chat response.');
      if(sourceRequest&&window.VP3ChatSources?.validateResponse?.(data,sourceRequest,request.conversationId)!==true){
        const invalidSources=new Error('Chat could not confirm the selected source group. Your request is kept.');invalidSources.status=422;throw invalidSources;
      }
      if(gmailCaptureRequest&&(!gmailCaptureScopeV1(data.gmail_capture_card_v1,request.conversationId)
        ||data.conversation_id!==request.conversationId||data.gmail_capture_card_v1.available!==true
        ||data.gmail_capture_card_v1.source_revision!==gmailCaptureRequest.source_revision
        ||![data.user_message_id,data.assistant_message_id,data.gmail_capture_card_v1.chat_message_id].every(id=>Number.isSafeInteger(id)&&id>0)
        ||new Set([data.user_message_id,data.assistant_message_id,data.gmail_capture_card_v1.chat_message_id]).size!==3
        ||data.gmail_capture_card_v1.capture_id!==gmailCaptureRequest.capture_id
        ||!gmailCaptureScopeV1(data.gmail_capture_ref_v1,request.conversationId)
        ||data.gmail_capture_ref_v1.capture_id!==gmailCaptureRequest.capture_id||data.gmail_capture_ref_v1.available!==true
        ||data.gmail_capture_ref_v1.source_revision!==gmailCaptureRequest.source_revision
        ||data.gmail_capture_ref_v1.chat_message_id!==data.gmail_capture_card_v1.chat_message_id)){
        const invalidCapture=new Error('Chat could not confirm the attached email capture. Your request is kept.');invalidCapture.status=422;throw invalidCapture;
      }
      window.VP3_MUSIC_CHAT_V1?.completeRequest(payload.music_request_id);
      window.VP3_MUSIC_PERFORMANCE_V1?.completeRequest(payload.music_performance_request_id);
      if(voiceReplyId)window.VP3VoiceDiagnostics?.record('reply',detachedImageReply?'closed':returnedFollowthrough?'received':'failed',
        detachedImageReply?'reply_cancelled':returnedFollowthrough?'reply_received':'reply_send_failed',voiceReplyId);
      if(initiativeReply)clearInitiativeReplyV1();
      request.submission=null;
      if(!imageConflict||request.voiceSubmission||request.parkedReply)keepDraft('',request.conversationId);
      if(request.parkedReply)removeParkedInitiativeReplyV1(request.parkedReply);
      if(!sourceRequest){window.VP3ProjectKnowledgeR6?.consume(data.project_knowledge_r6);window.VP3KnowledgeRevisionsR11?.consume();}
      window.VP3ImageComposer?.consume?.(data,imageReference);
      window.VP3ChatSources?.consume?.(data,sourceRequest);

      if(browserAgentContext&&browserContextRuntime&&typeof browserContextRuntime.consume==='function'){
        browserContextRuntime.consume();
      }

      window.VP3TaskNotes?.consume(data.sticky_notes || []);
      if(lastParticipantQuestion?.message===request.message){lastParticipantQuestion.conversation_id=Number(data.conversation_id);lastParticipantQuestion.at=Date.now();}
      conversationId = Number(data.conversation_id); rememberConversation();
      if(request.conversationId===0)window.dispatchEvent(new CustomEvent('vp3:chat-conversation-bound',{detail:{previous_conversation_id:0,conversation_id:conversationId}}));
      if(imageConflict)recoverBlockedImageDraftV1(request,imageReference);
      const storedUserId=Number(data.user_message_id),storedAssistantId=Number(data.assistant_message_id);
      if(transcriptSource?.session_id>0&&Number.isSafeInteger(storedAssistantId)&&storedAssistantId>0
        &&(request.conversationId===0||request.conversationId===conversationId)
        &&receipt?.contract==='vp3.tool-receipt.v1'&&receipt.capability==='transcripts.read'
        &&receipt.operation==='detach'&&receipt.status==='read_complete')transcriptCanvas?.clearSourceForTurn?.(transcriptSource);
      const storedRow=(id,role)=>Number.isSafeInteger(id)&&id>0?thread.querySelector('[data-chat-message-id="'+id+'"][data-chat-conversation-id="'+conversationId+'"][data-chat-message-role="'+role+'"]'):null;
      const existingUser=storedRow(storedUserId,'user');
      if(returnedFollowthrough||detachedImageReply||gmailCaptureRequest||sourceRequest){
        // Retire only optimistic rows belonging to this local failed/retry
        // chain. Identical text in unrelated turns is never a dedupe key.
        for(const element of visualTurn.elements){
          if(!element.dataset.chatMessageId&&(element!==userMessage||existingUser))element.remove();
        }
      }
      if(existingUser&&existingUser!==userMessage)userMessage.remove();
      else bindStoredMessagePa3(userMessage,data.user_message_id,null,'user');
      if(gmailCaptureRequest){
        bindGmailCaptureMessageV1(existingUser||userMessage,{gmail_capture_ref_v1:data.gmail_capture_ref_v1});
        refreshGmailCaptureCard(data.gmail_capture_card_v1,request.conversationId,data.gmail_capture_card_v1.chat_message_id);
        if(gmailCaptureDraft?.requestId===gmailCaptureRequest.request_id)clearGmailCaptureDraftV1();
      }
      if(sourceRequest){(existingUser||userMessage)._vp3ChatSources=data.chat_sources_v1;window.VP3ChatSources?.bindMessage?.(existingUser||userMessage,data.chat_sources_v1);}
      const followReply=thread.scrollHeight-thread.scrollTop-thread.clientHeight<96;
      typing.remove();

      if(trace)trace.stage='render';
      const existingReply=storedRow(storedAssistantId,'assistant');
      const reply = existingReply || addMessage(
        'assistant',
        data.answer,
        data.sources || [],
        data.music_chat_v1 || data.music_history_v1 || data.music_preferences_v1 || data.music_session_v1 || data.music_performance_v1 ? [] : data.media || [],
        data.playlist_title || '',
        data.stem_media || [],
        data.actions || [],
        data.cards || data.cognitive_cards || [],
        data.system_app_action_card || null,
        data.knowledge_actions_r9 || null,
        data.canvas_media || null,
        data.music_chat_v1 || data.music_history_v1 || data.music_preferences_v1 || data.music_session_v1 || data.music_performance_v1 ? null : data.youtube_results || null,
        followReply
      );
      if(!existingReply)bindStoredMessagePa3(reply,data.assistant_message_id);
      if(!existingReply&&!request.voiceSubmission&&!data.replayed&&data.ok===true&&
          request.conversationId===conversationId&&!data.phone_tracking_context&&!data.owner_takeover&&
          !data.music_chat_v1&&!data.music_session_v1&&!data.music_history_v1&&!data.music_performance_v1&&
          !data.private_email_read&&!data.pending&&typeof data.answer==='string'&&data.answer.trim()){
        window.VP3AgentEyes?.presentation?.turn({
          conversation_id:conversationId,agent_id:Number(data.agent_id),assistant_message_id:storedAssistantId,
          user_message_id:storedUserId,role:reply.dataset.chatMessageRole
        },reply);
      }
      if(trace){
        trace.event('reply.visible',{replayed:existingReply!=null||data.replayed===true,saved:storedAssistantId>0});
        trace.stage='reply';
        trace.event('reply.done',{saved:storedAssistantId>0});
        // The insertion above is synchronous. A second frame gives the browser
        // a paint opportunity, without claiming a background tab was visible.
        if(!document.hidden&&typeof requestAnimationFrame==='function'){
          requestAnimationFrame(()=>requestAnimationFrame(()=>{
            if(document.hidden||!reply.isConnected||!thread.contains(reply))return;
            const rect=reply.getBoundingClientRect(),box=thread.getBoundingClientRect();
            if(rect.height>0&&rect.bottom>Math.max(0,box.top)&&rect.top<Math.min(innerHeight,box.bottom))
              trace.event('reply.frame');
          }));
        }
        if(receipt?.capability==='images.generate'&&receipt.operation==='queue'){
          if(receipt.status==='completed'&&Array.isArray(imageJobs)&&imageJobs.length===1){
            const host=reply.querySelector('.vp3-canvas-media');
            if(host)host._vp3ConversationTrace=trace.id;
            trace.event('image.queued',{references,replayed:data.replayed===true});
          }else if(['blocked','failed'].includes(receipt.status)){
            trace.event('image.failed',{stage:'queue',reason:imageConflict?'conflict':receipt.status});
          }
        }
      }
      // Only the fresh send may wake the worker immediately. History and
      // idempotent replays always read the current state first.
      if(!existingReply&&data.replayed!==true&&data.canvas_media?.generation_ids?.length===1){
        const mediaHost=reply.querySelector('.vp3-canvas-media');
        if(mediaHost)mediaHost._vp3LiveReceipt=data.tool_receipt;
      }
      turn?.('reply');
      if(gmailCaptureRequest)bindGmailCaptureMessageV1(reply,{gmail_capture_ref_v1:data.gmail_capture_ref_v1});
      if(data.chat_sources_v1){reply._vp3ChatSources=data.chat_sources_v1;window.VP3ChatSources?.bindMessage?.(reply,data.chat_sources_v1);}
      bindResearchCanvasV1(reply,data.research_canvas_v1,data.media_research_v1);
      bindMediaResearchV1(reply,data);
      if(data.music_chat_v1)void window.VP3_MUSIC_CHAT_V1?.attach(reply,data.music_chat_v1,{live:data.replayed!==true});
      if(existingReply&&data.music_chat_v1?.history_operation)void window.VP3_MUSIC_CHAT_V1?.refreshMessage?.(reply);
      if(data.music_history_v1)void window.VP3_MUSIC_HISTORY_V1?.attach(reply,data.music_history_v1,{live:!existingReply&&data.replayed!==true});
      if(data.music_preferences_v1)void window.VP3_MUSIC_PREFERENCES_V1?.attach(reply,data.music_preferences_v1,{live:!existingReply&&data.replayed!==true});
      if(data.music_session_v1)void window.VP3_MUSIC_SESSION_V1?.attach(reply,data.music_session_v1,{live:!existingReply&&data.replayed!==true});
      if(data.music_performance_v1)void window.VP3_MUSIC_PERFORMANCE_V1?.attach(reply,data.music_performance_v1,
        {live:true,music_performance_review_v1:data.music_performance_review_v1});
      if(!existingReply || data.connected_site_provider_v1==='foodmonster')bindFoodMonsterResultIcon(reply,data.connected_site_provider_v1);
      if(!existingReply&&data.replayed!==true&&data.connected_site_provider_v1==='stoneward'){
        bindConnectedSitePlayback(reply,data.connected_site_playback_v1,data.connected_site_queue_v1);
      }
      if(!existingReply)bindGmailResultTime(reply,data);
      if(!existingReply)bindPrivateGmailDisplayV1(reply,data);
      const openComposedEmail = window.VP3EmailComposerV1 && !existingReply && data.replayed !== true
        && Number(data.conversation_id) === conversationId && Number(data.agent_id) === Number(cfg.agentId || 0)
        && Array.isArray(data.actions) && data.actions.some(action => action.type === 'email_review'
          && action.conversation_id === conversationId && action.sent !== true);
      if (openComposedEmail || openGmailDraft && gmailAction && !gmailAction.startsWith('Auto reply ')) {
        gmailDraft = reply.querySelector('[data-chat-email-review]');
      }
      if (data.tool_receipt?.capability === 'email.followups' && data.tool_receipt.status === 'completed'
        && ['watch_sender','stop_sender_watch'].includes(data.tool_receipt.operation)) {
        window.dispatchEvent(new Event('vp3:chat-email-watch-changed'));
      }
      if (data.tool_receipt?.capability === 'email.send' && data.tool_receipt.status === 'completed') {
        window.dispatchEvent(new Event('vp3:chat-email-watch-changed'));
      }
      applyInitiativeFollowthroughV1(data.initiative_followthrough);
      if (data.initiative_followthrough) window.dispatchEvent(new Event('vp3:initiative-reply-updated'));
      if (data.connected_site_context_v1?.provider === 'fourbag' || data.answer?.startsWith?.('Fourbag · ')) {
        window.dispatchEvent(new Event('vp3:fourbag-player-changed'));
      }
      if (data.connected_site_context_v1?.provider === 'fitness' || data.answer?.startsWith?.('Fitness Specialist · ')) {
        window.dispatchEvent(new Event('vp3:fitness-card-changed'));
      }
      bindCoordinationReplyV1(reply,data);
      bindInitiativeActionV1(reply,data.initiative_action,data.initiative_followthrough);
      bindMeetingActionV1(reply,data.meeting_action);
      if (/^\/initiative (?:on|off|screen on|screen off)$/i.test(request.message.trim())) {
        window.dispatchEvent(new Event('vp3:initiative-setting-changed'));
      }
      const autoAction=(data.actions||[]).find(action=>action && action.auto && action.url);
      if(autoAction){window.setTimeout(()=>{window.location.href=withStudioReturn(String(autoAction.url));},450);}
      const autoMediaAction=(data.actions||[]).find(action=>action && action.auto && action.type==='media_capture');
      if(autoMediaAction){window.setTimeout(()=>{window.StonefellowMediaStudio?.open(autoMediaAction.mode||'camera',Number(autoMediaAction.camera_index||0));},260);}
      if (!existingReply && !data.music_chat_v1 && !data.music_history_v1 && !data.music_preferences_v1 && !data.music_session_v1 && !data.music_performance_v1 && data.media_playback) {
        void window.STONEFELLOW_CHAT_CONTINUITY?.applyMediaPlayback?.(data.media_playback,reply);
      }

      void refreshHistory().catch(() => {});
      if (data.phone_tracking_context && !request.voiceSubmission && !existingReply && data.phone_updates) {
        presentPhoneUpdatesV1(data,conversationId,request.revision);
      }
      if(data.operator_voicemail_readout&&!existingReply){
        await window.VP3PhoneWorkspaceV1?.presentVoicemailReadout?.(data);
      }
      if (inputMode === 'voice' && voiceMode && !existingReply && !data.replayed && !data.private_email_read && !data.private_meeting_prep && !data.operator_voicemail_readout) {
        await speakAgentResponse(data.answer);
      }
    } catch (error) {
      if(trace&&trace.stage!=='reply'){
        const cancelled=request.stopReason==='user_stop'||pendingSend!==request||request.revision!==chatRevision||error?.status===499;
        if(cancelled)trace.event('request.cancelled',{stage:trace.stage,reason:request.stopReason||'interrupted'});
        else trace.event('request.failed',traceFailure(error,trace.stage));
        trace.stage='closed';
      }
      if(pendingSend!==request||request.revision!==chatRevision)return;
      if(voiceReplyId) {
        const code = Number(error.status)===409 ? 'reply_post_changed' :
          Number(error.status)===403 ? 'reply_owner_unverified' : 'reply_send_failed';
        window.VP3VoiceDiagnostics?.record('reply','failed',code,voiceReplyId);
      }
      if(error.status>=400&&error.status<500)request.submission=null;
      const parked=showParkedReplyAfterSend(request,[403,409].includes(Number(error.status)));
      if(!parked){
        if(!input.value&&!gmailAction){input.value=message;autoSize();}
        if(gmailCaptureRequest){
          for(const element of visualTurn.elements)if(!element.dataset.chatMessageId)element.remove();
          renderGmailCaptureDraftV1();
          void readGmailCaptureCardV1(gmailCaptureRequest.capture_id,request.conversationId).then(data=>{
            if(request.revision===chatRevision)refreshGmailCaptureCard(data.card,request.conversationId,data.card.chat_message_id);
          }).catch(()=>{});
        }
        if(sourceRequest){
          for(const element of visualTurn.elements)if(!element.dataset.chatMessageId)element.remove();
          window.VP3ChatSources?.failed?.(error,sourceRequest);
        }
        if(initiativeIdentityMatchesV1()&&(request.initiativeReply||/^initiative_reply_(?:stale|forbidden|unavailable)$/.test(String(error.message || ''))||!error.status)){
          initiativeVisualRetry=visualTurn;
        }
        if(request.initiativeReply&&[403,409].includes(Number(error.status))&&initiativeReplyTarget){
          initiativeReplyTarget.stale=true;delete initiativeReplyTarget.retry_message;renderInitiativeReplyV1();
        }else if(request.initiativeReply&&initiativeReplyTarget&&initiativeReplyTarget.message_id===request.initiativeReply.message_id){
          initiativeReplyTarget.retry_message=request.message;renderInitiativeReplyV1();
        }
        keepDraft(input.value, request.conversationId);
      }
      typing.remove();
      const initiativeError=request.initiativeReply||/^initiative_reply_(?:stale|forbidden|unavailable)$/.test(String(error.message || ''));
      const followthroughReasons={
        model_unavailable:'The configured AI model could not process this follow-up.',
        model_response_invalid:'The AI response could not be verified for this follow-up.',
        model_quota_exhausted:'The configured AI account has reached its usage limit.',
        anthropic_credit_balance_low:'The Anthropic API account has insufficient credits.',
        source_unavailable:'The linked report could not be checked right now.'
      };
      const followthroughReason=initiativeError&&Number(error.status)===503&&typeof error.followthroughReason==='string'
        &&Object.hasOwn(followthroughReasons,error.followthroughReason)
        ? followthroughReasons[error.followthroughReason] : '';
      const initiativeFailure=initiativeError&&Number(error.status)===409
        ? request.initiativeReply?'That Agent update changed. Your reply is kept; choose its current Reply action or remove the reply context.'
          :'That Agent update changed. Your message is kept; review its current status before trying again.'
        : initiativeError&&Number(error.status)===403
        ? 'Access to that Agent update could not be confirmed. Your reply is kept; refresh Chat before continuing.'
        : initiativeError&&(Number(error.status)===503||error.message==='initiative_reply_unavailable')
        ? request.initiativeReply?'Follow-through is temporarily unavailable. Your reply and its context are kept.'
          :'Follow-through is temporarily unavailable. Your message is kept. Retry the same message when ready.' : '';
      const reasonMessage=followthroughReason
        ? followthroughReason+(request.initiativeReply?' Your reply and its context are kept. Retry when ready.'
          :' Your message is kept. Retry when ready.') : '';
      const parkedMessage=parked?(followthroughReason?followthroughReason+' ':'')
        +'Your reply is saved with the original Agent update.':'';
      showChatTurnNotice(parkedMessage || reasonMessage || initiativeFailure || (error.name === 'AbortError'
        ? 'The response timed out. You can try again.'
        : error.status ? String(error.message || 'Chat could not complete this request.').slice(0,500)
        : 'Could not connect to Chat. Please try again.'));
      window.dispatchEvent(new CustomEvent('stonefellow:chat-diagnostic',{detail:{state:'failed',
        code:followthroughReason?error.followthroughReason:String(error.status || error.name || 'transport')}}));
    } finally {
      if(trace&&!['reply','closed'].includes(trace.stage)){
        trace.event('request.cancelled',{stage:trace.stage,reason:'context_changed'});
      }
      turn?.(request.controller.signal.aborted?'cancelled':'failed');
      clearTimeout(request.timer);
      if(pendingSend!==request){emitTurn('cancelled');return;}
      pendingSend=null;showStop();
      busy = false;
      send.disabled = false; input.disabled=false;
      emitTurn('ready');
      trace?.event('input.ready');
      if (gmailDraft?.isConnected) gmailDraft.click();
      else input.focus();
      if (inputMode === 'voice' && voiceMode && !voiceSpeaking) {
        window.setTimeout(startVoiceRecognition, 220);
      }
    }
  }

  async function retryVideoExportV1(button) {
    const message=button.closest('[data-chat-message-role="assistant"]');
    const id=button.dataset.videoExportRetry;
    const receipt=Number(button.dataset.videoExportMessage);
    const cid=Number(message?.dataset.chatConversationId);
    const revision=chatRevision;
    const current=()=>button.isConnected && revision===chatRevision && cid===conversationId && initiativeIdentityMatchesV1()
      && !historyParticipant && !window.VP3ParticipantContinuity?.selectedContext?.();
    const apiUrl=codingCanvasLocalUrl(cfg.endpoint);
    if (button.disabled || !apiUrl || !/\/api\/chat(?:-v236)?\.php$/.test(apiUrl.pathname) || !initiativePage.binding
      || !current() || !phoneChatForegroundV1(cid)
      || Number(message.dataset.chatMessageId)!==receipt || !/^[a-f0-9]{32}$/.test(id)) return;
    const status=button.nextElementSibling;
    button.disabled=true;
    if (status) status.textContent='Queuing retry…';
    const controller=new AbortController();
    const timeout=setTimeout(()=>controller.abort(),15000);
    let queued=false;
    try {
      const response=await fetch(new URL('video-export-v1.php',apiUrl),{method:'POST',credentials:'same-origin',signal:controller.signal,
        headers:{'Content-Type':'application/json','X-VP3-Working-Attention':initiativePage.binding},
        body:JSON.stringify({action:'retry',export_id:id,message_id:receipt,csrf_token:initiativePage.csrf})});
      const result=await response.json();
      if (!response.ok || !result.ok || result.export?.id!==id || !['queued','rendering'].includes(result.export.state)) {
        throw new Error(result.error||'The retry could not be confirmed.');
      }
      queued=true;
      if (current() && status) status.textContent='Retry queued. The result will appear here.';
    } catch (error) {
      if (current() && status) status.textContent=error.name==='AbortError'?'Retry status could not be confirmed. Try again.':error.message;
    } finally {
      clearTimeout(timeout);
      if (!queued && button.isConnected) button.disabled=false;
    }
  }

  thread.addEventListener('click', event => {
    const reviewControl=event.target.closest('[data-video-review-command]');
    if(reviewControl){
      const panel=reviewControl.closest('[data-production-video-review]'),message=panel?.closest('[data-chat-message-role="assistant"]');
      const cid=Number(message?.dataset.chatConversationId),revision=chatRevision;
      const current=()=>!!panel?.isConnected&&revision===chatRevision&&phoneChatForegroundV1(cid)&&!historyParticipant&&
        Number(message?.dataset.chatMessageId)===Number(panel.dataset.messageId);
      const api=codingCanvasLocalUrl(cfg.endpoint);
      if(event.isTrusted&&current()&&api&&initiativePage.binding&&initiativePage.csrf)
        window.VP3ProductionReviewInboxV1?.respond({panel,control:reviewControl,endpoint:new URL('production-desk-v1.php',api),binding:initiativePage.binding,csrf:initiativePage.csrf,current});
      return;
    }
    const revisionControl=event.target.closest('[data-video-revision-command]');
    if(revisionControl){
      const panel=revisionControl.closest('[data-production-video-revision]');
      const message=panel?.closest('[data-chat-message-role="assistant"]'),cid=Number(message?.dataset.chatConversationId),revision=chatRevision;
      const current=()=>!!panel?.isConnected&&revision===chatRevision&&phoneChatForegroundV1(cid)
        && !historyParticipant && Number(message?.dataset.chatMessageId)===Number(panel.dataset.messageId);
      const api=codingCanvasLocalUrl(cfg.endpoint);
      if(event.isTrusted&&current()&&api&&initiativePage.binding&&initiativePage.csrf)
        window.VP3ProductionVideoV1?.respond({panel,control:revisionControl,endpoint:new URL('production-desk-v1.php',api),
          binding:initiativePage.binding,csrf:initiativePage.csrf,current});
      return;
    }
    const delivery=event.target.closest('[data-production-video-export]');
    if (delivery) {
      const message=delivery.closest('[data-chat-message-role="assistant"]');
      const cid=Number(message?.dataset.chatConversationId), receipt=Number(delivery.dataset.productionVideoMessage);
      const exportId=delivery.dataset.productionVideoExport, asset=Number(delivery.dataset.productionVideoAsset);
      const revision=chatRevision;
      const current=()=>delivery.isConnected && revision===chatRevision && cid===conversationId && initiativeIdentityMatchesV1()
        && !historyParticipant && !window.VP3ParticipantContinuity?.selectedContext?.();
      const api=codingCanvasLocalUrl(cfg.endpoint);
      if (event.isTrusted && api && current() && Number(message.dataset.chatMessageId)===receipt
        && /^[a-f0-9]{32}$/.test(exportId) && Number.isSafeInteger(asset) && asset>0 && Number.isSafeInteger(receipt) && receipt>0) {
        window.VP3ProductionVideoV1?.open({trigger:delivery,endpoint:new URL('production-desk-v1.php',api),
          binding:initiativePage.binding,csrf:initiativePage.csrf,source:{export_id:exportId,asset_id:asset,message_id:receipt},current});
      }
      return;
    }
    const retryExport=event.target.closest('[data-video-export-retry]');
    if (retryExport) {
      if (event.isTrusted) void retryVideoExportV1(retryExport);
      return;
    }
    const example = event.target.closest('[data-chat-specialist-example]');
    if (example) {
      if (!event.isTrusted || !initiativeIdentityMatchesV1()
        || Number(example.closest('[data-chat-message-role="assistant"]')?.dataset.chatConversationId) !== conversationId) return;
      if (window.VP3AgentActivityHub?.stageExample?.(example.dataset.chatSpecialistExample,conversationId) !== true) {
        recoveryStatus('Finish the current draft or Chat turn, then try the example again.');
      }
      return;
    }
    const promptAction = event.target.closest('[data-chat-prompt-action]');
    if (!promptAction) return;
    event.preventDefault();
    const prompt = String(promptAction.dataset.chatPromptAction || '').trim();
    if (!prompt || busy) return;
    const actionCard=promptAction.closest('[data-system-app-action-card]');
    if(actionCard){
      actionCard.classList.add('executing');
      promptAction.disabled=true;
      promptAction.dataset.originalLabel=promptAction.textContent||'Confirm';
      promptAction.textContent='Executing…';
      const state=actionCard.querySelector('header span');
      if(state)state.textContent='Executing';
    }
    sendMessage(prompt).finally?.(()=>{
      if(actionCard && document.body.contains(actionCard) && !actionCard.classList.contains('superseded')){
        actionCard.classList.remove('executing');
        if(promptAction.dataset.originalLabel)promptAction.textContent=promptAction.dataset.originalLabel;
        promptAction.disabled=false;
        const state=actionCard.querySelector('header span');
        if(state)state.textContent='Confirmation required';
      }
    });
  });

  let openingProductWorkbench = false;
  async function openProductFromComposer(description, {consumeDraft=true} = {}) {
    if (openingProductWorkbench) return;
    const workbench = window.VP3InitiativeWorkbench;
    const priorRevision = chatRevision, priorAuthority = historyAuthority, original = input.value;
    const current = () => initiativeIdentityMatchesV1() && chatRevision === priorRevision && historyAuthority === priorAuthority
      && contextReady && !busy && !initialRestorePending && !restoringConversation && thread.dataset.view === 'chat'
      && !initiativeReplyTarget && historyParticipant <= 0 && !window.VP3ParticipantContinuity?.selectedContext?.();
    if (!current() || typeof workbench?.openProductRequest !== 'function') {
      showChatTurnNotice('Open a private Agent Chat to prepare a product draft.');
      return;
    }
    if (Array.from(description).length > 600 || /[\u0000-\u0008\u000b\u000c\u000e-\u001f\u007f]/.test(description)) {
      showChatTurnNotice('Use up to 600 characters of plain text for the product description.');
      return;
    }
    openingProductWorkbench = true;
    try {
      const conversation = conversationId || await ensureConversationPa3();
      if (!current() || input.value !== original) return;
      if (conversation < 1 || conversation !== conversationId || !workbench.openProductRequest(description,conversation,() => {
        if (!consumeDraft || !current() || conversation !== conversationId || input.value !== original) return;
        input.value = '';
        input.dispatchEvent(new Event('input'));
      })) {
        showChatTurnNotice('Could not open the product draft. Your description is still in Chat.');
        return;
      }
      showChatTurnNotice();
    } catch (_) {
      if (current()) showChatTurnNotice('Could not open the product draft. Your description is still in Chat.');
    } finally {
      openingProductWorkbench = false;
    }
  }

  function mediaCommandContext() {
    const cid=conversationId,revision=chatRevision,authority=historyAuthority;
    const isCurrent=()=>initiativeIdentityMatchesV1()&&conversationId===cid&&chatRevision===revision&&historyAuthority===authority
      &&cid>0&&contextReady&&!busy&&!initialRestorePending&&!restoringConversation&&thread.dataset.view==='chat'
      &&!initiativeReplyTarget&&historyParticipant<=0&&!window.VP3ParticipantContinuity?.selectedContext?.();
    return isCurrent()?{ownerKey:String(cfg.userId),agentId:Number(cfg.agentId||0),conversationId:cid,isCurrent}:null;
  }

  let openingMediaCommand=false;
  async function openMediaCommandFromComposer(kind, {query='',consumeDraft=true} = {}) {
    if(openingMediaCommand)return;
    const original=input.value,revision=chatRevision,authority=historyAuthority;
    const current=()=>initiativeIdentityMatchesV1()&&chatRevision===revision&&historyAuthority===authority
      &&contextReady&&!busy&&!initialRestorePending&&!restoringConversation&&thread.dataset.view==='chat'
      &&!initiativeReplyTarget&&historyParticipant<=0&&!window.VP3ParticipantContinuity?.selectedContext?.();
    if(!current()||typeof window.VP3MediaCommands?.open!=='function'){
      showChatTurnNotice('Open a private Agent Chat to use /images or /marketing.');return;
    }
    openingMediaCommand=true;
    try{
      const cid=conversationId||await ensureConversationPa3();
      if(!current()||input.value!==original||cid!==conversationId)return;
      const bound=mediaCommandContext();
      if(!bound||window.VP3MediaCommands.open(kind,{...bound,query:String(query).slice(0,500)})!==true){
        showChatTurnNotice('Could not open this tool. Your Chat draft is kept.');return;
      }
      if(consumeDraft&&(bound.isCurrent() || (kind === 'marketing' && thread.dataset.view === 'marketing'
          && conversationId === cid && chatRevision === revision && historyAuthority === authority))
        && input.value===original){
        input.value='';input.dispatchEvent(new Event('input'));
      }
      showChatTurnNotice();
    }catch(_){
      if(current())showChatTurnNotice('Could not open this tool. Your Chat draft is kept.');
    }finally{openingMediaCommand=false;}
  }

  let openingSourceCommand=false;
  async function openSourceCommandFromComposer(kind, {query='',consumeDraft=true} = {}) {
    if(openingSourceCommand)return;
    const original=input.value,revision=chatRevision,authority=historyAuthority;
    const current=()=>initiativeIdentityMatchesV1()&&chatRevision===revision&&historyAuthority===authority
      &&contextReady&&!busy&&!initialRestorePending&&!restoringConversation&&thread.dataset.view==='chat'
      &&!initiativeReplyTarget&&historyParticipant<=0&&!window.VP3ParticipantContinuity?.selectedContext?.();
    if(!current()||typeof window.VP3ChatSources?.open!=='function'){
      showChatTurnNotice('Open a private Agent Chat to select sources.');return;
    }
    openingSourceCommand=true;
    try{
      const cid=conversationId||await ensureConversationPa3();
      if(!current()||input.value!==original||cid!==conversationId)return;
      const bound=mediaCommandContext();
      if(!bound||window.VP3ChatSources.open(kind,bound,{query:String(query).slice(0,500)})!==true)return;
      if(consumeDraft&&bound.isCurrent()&&input.value===original){input.value='';input.dispatchEvent(new Event('input'));}
      showChatTurnNotice();
    }catch(_){if(current())showChatTurnNotice('Could not open the source picker. Your Chat draft is kept.');}
    finally{openingSourceCommand=false;}
  }

  window.addEventListener('vp3:chat-command-open',event=>{
    const {kind,query='',consumeDraft=false}=event.detail||{};
    if(!['capture','emails','github','images','marketing','product'].includes(kind)||gmailCaptureDraft)return;
    if(['capture','emails','github'].includes(kind))void openSourceCommandFromComposer(kind,{query,consumeDraft});
    else if(kind==='product')void openProductFromComposer(String(query).slice(0,600),{consumeDraft});
    else void openMediaCommandFromComposer(kind,{query,consumeDraft});
  });

  form.addEventListener('submit', event => {
    event.preventDefault();
    if(gmailCaptureDraft&&/^\s*\/(?:capture|emails|github|images|marketing|product)(?:\s|$)/i.test(input.value)){
      showChatTurnNotice('Finish or remove the attached email capture before opening a Chat command. Your capture and draft are kept.');return;
    }
    const sourceCommand=/^\s*\/(capture|emails|github)(?:\s+([\s\S]*))?$/i.exec(input.value);
    if(sourceCommand&&!gmailCaptureDraft){void openSourceCommandFromComposer(sourceCommand[1].toLowerCase(),{query:sourceCommand[2]?.trim()||''});return;}
    const mediaCommand=/^\s*\/(images|marketing)(?:\s+([\s\S]*))?$/i.exec(input.value);
    if(mediaCommand&&!gmailCaptureDraft){void openMediaCommandFromComposer(mediaCommand[1].toLowerCase(),{query:mediaCommand[2]?.trim()||''});return;}
    const product = /^\s*\/product(?:\s+([\s\S]*))?$/i.exec(input.value);
    if (product&&!gmailCaptureDraft) {
      void openProductFromComposer(product[1]?.trim() || '');
      return;
    }
    // Marketing keeps the normal Chat composer available. Return to the conversation
    // before sending so Longfellow's response is visible instead of landing in a hidden feed.
    if(thread.dataset.view==='marketing')setChatCanvasView('chat');
    const routeTrace=form._vp3RouteTrace;
    if(routeTrace!=null)delete form._vp3RouteTrace;
    sendMessage(input.value,'text',false,routeTrace);
  });

  input.addEventListener('keydown', event => {
    if(event.defaultPrevented)return;
    if (event.key === 'Enter' && !event.shiftKey) {
      event.preventDefault();
      form.requestSubmit();
    }
  });

  document.querySelectorAll('[data-prompt]').forEach(button => {
    button.addEventListener('click', () => {
      if (button.hasAttribute('data-preserve-chat-draft') && (input.disabled || input.value.trim())) {
        if (!input.disabled) input.focus();
        return;
      }
      sendMessage(button.dataset.prompt || '');
    });
  });

  document.addEventListener('visibilitychange', () => {
    if (document.hidden) {
      document.querySelectorAll('.chat-audio-player').forEach(audio => {
        const connected = connectedSiteAudioStates.get(audio);
        if (connected && !audio.paused && !audio.seeking) queueConnectedSitePlayback(audio,connected,'progress');
        audioState.get(audio)?.listening?.flush(true);
      });
    } else {
      document.querySelectorAll('.chat-audio-player').forEach(audio => {
        audioState.get(audio)?.listening?.resetClock();
      });

      pollAgentActivity(true);
    }
  });

  window.addEventListener('vp3:chat-canvas-view-changed', () => {
    if (conversationFeedActiveV1()) void pollAgentActivity();
  });

  window.addEventListener('vp3:personal-phone-activity',event => {
    const update=event.detail;
    if(update?.owner_id!==Number(cfg.userId)||!initiativeIdentityMatchesV1()||historyParticipant
      ||window.VP3ParticipantContinuity?.selectedContext?.())return;
    void refreshHistory();
    if(update.agent_id!==Number(cfg.agentId||0)||update.conversation_id!==conversationId)return;
    // The shared bridge already announced the notice. Read its canonical post
    // without switching tools, copying another thread or speaking it again.
    void syncConversationMessagesV101(conversationId)?.catch(()=>{});
  });

  function cancelChatReads() {
    activityRequest?.abort();
    conversationMessageSync?.controller.abort();
    historyListRequest?.abort();
  }

  window.addEventListener('offline', cancelChatReads);
  window.addEventListener('online', () => { if (!document.hidden) void pollAgentActivity(true); });

  // Retire the public playhead before leaving for the standalone reader.
  // The reader never mounts inside Chat or inherits its queue and telemetry.
  document.addEventListener('click', event => {
    if (event.target.closest?.('a[data-open-vp3]')) pauseOtherAudio(null);
  });
  window.addEventListener('pagehide', () => {
    clearConnectedSitePlayback();
    stopAllTrackedAudio(true);
    activityWakePending = false;
    cancelChatReads();

    if (activityTimer) {
      clearInterval(activityTimer);
      activityTimer = null;
    }
  });

  window.addEventListener('pageshow', () => {
    if (!activityTimer) {
      startAgentActivityPolling();
    } else {
      pollAgentActivity(true);
    }
  });

  document.addEventListener('keydown', event => {
    if (event.key === 'Escape') {
      if (
        createModal &&
        !createModal.hidden
      ) {
        closeCreateModal();
        return;
      }

      closeNav();
      closeTopMenus();
    }
  });

  configureVoiceConversation();

  thread.dataset.view = 'chat';
  attachAudioTracking(thread);
  window.addEventListener('vp3:media-offer-audio-ready',event=>{
    const {audio,action}=event.detail||{};
    if(audioState.get(audio)?.trackId===action?.track_id&&audio?.isConnected
      &&(action?.offer_message_id>0||typeof action?.history_ref==='string'&&action.history_ref.length>0&&action.history_ref.length<=4096)){
      mediaOfferAudioActions.set(audio,action);
    }
  });
  window.addEventListener('vp3:audio-player-removed',event=>{
    const audio=event.detail,state=audioState.get(audio);if(!state)return;
    audio.pause();
    state.listening?.stop(true);
    if (activeAudio === audio) {
      activeAudio = null;
      if (nowPlaying) nowPlaying.hidden = true;
      if (nowPlayingCover) {
        nowPlayingCover.removeAttribute('src');
        nowPlayingCover.hidden = true;
      }
      if (nowPlayingTitle) nowPlayingTitle.textContent = '';
      if (nowPlayingAlbum) nowPlayingAlbum.textContent = '';
    }
  });
  window.addEventListener('vp3:audio-players-added',event=>{
    const scope=event.detail;
    if(scope instanceof Element&&scope.isConnected)attachAudioTracking(scope);
  });

  const allowedInitialViews =
    new Set([
      'chat',
      'player',
      'saved',
      'playlists',
      'shows',
      'photos',
      'merch',
      'about'
    ]);

  const initialView =
    allowedInitialViews.has(
      String(cfg.initialView || '')
    )
      ? String(cfg.initialView)
      : 'chat';

  setChatCanvasView(initialView);

  document.addEventListener('click', event => {
    const link = event.target.closest?.(
      'a[href*="/admin/stems.php"],a[href*="/video-editor.php"]'
    );
    if (!link) return;
    try {
      const target = new URL(link.href, window.location.href);
      if (target.origin !== window.location.origin) return;
      if (voiceMode) target.searchParams.set('voice','1');
      if (conversationId > 0) target.searchParams.set('conversation_id',String(conversationId));
      link.href = target.toString();
    } catch (error) {}
  }, true);

  function requestTopOfMindTurn(message) {
    if (gmailCaptureDraft || window.VP3ChatSources?.hasSelection?.() || input.value.trim() || busy || !contextReady || initialRestorePending || restoringConversation
        || initiativeReplyTarget || window.VP3ParticipantContinuity?.selectedContext()) return false;
    void sendMessage(message);
    return true;
  }

  function stageSpecialistPrompt(prompt, expectedConversationId) {
    if (typeof prompt !== 'string' || !prompt.trim() || prompt.length > 8000
        || !Number.isSafeInteger(expectedConversationId) || expectedConversationId !== conversationId
        || !initiativeIdentityMatchesV1() || !contextReady || initialRestorePending || restoringConversation
        || busy || input.disabled || initiativeReplyTarget || historyParticipant || window.VP3ParticipantContinuity?.selectedContext?.()
        || window.VP3ChatSources?.hasSelection?.()) return false;
    const voice = window.STONEFELLOW_CHAT_CONTINUITY;
    const voiceState = window.VP3ConversationControls?.state?.()?.state;
    if (voice?.isBusy?.() || voice?.hasVoicePreview?.() || (voiceState
        ? ['listening','connecting','reconnecting'].includes(voiceState) : voiceListening || voiceSpeaking)) return false;
    const text = prompt.trim();
    if (input.value.trim() && input.value !== text) return false;
    setChatCanvasView('chat');
    input.value = text;
    composerDraftOrigin = {kind:'typed_draft',text};
    input.dispatchEvent(new Event('input',{bubbles:true}));
    input.focus();
    return true;
  }

  function gmailCaptureScopeV1(card, cid = conversationId) {
    return card && typeof card.capture_id === 'string' && /^[a-f0-9]{32}$/.test(card.capture_id)
      && card.owner_user_id === initiativePage.owner && card.agent_id === initiativePage.agent
      && card.conversation_id === cid && cid === conversationId && cid > 0
      && initiativeIdentityMatchesV1() && contextReady && !historyParticipant && !window.VP3ParticipantContinuity?.selectedContext?.();
  }
  function gmailCaptureDraftKeyV1(cid = conversationId) {
    return 'vp3:gmail-capture-draft:v1:' + initiativePage.owner + ':' + initiativePage.agent + ':' + cid;
  }
  function currentGmailCaptureProjectionV1(card) {
    if(!card||!gmailCaptureDeniedV1.has(card.capture_id))return card;
    return {capture_id:card.capture_id,chat_message_id:card.chat_message_id,owner_user_id:card.owner_user_id,
      agent_id:card.agent_id,conversation_id:card.conversation_id,source_revision:card.source_revision,available:false};
  }
  function saveGmailCaptureDraftV1() {
    if (!gmailCaptureDraft || !gmailCaptureScopeV1(gmailCaptureDraft.card)) return;
    const value = {capture_id:gmailCaptureDraft.card.capture_id,source_revision:gmailCaptureDraft.card.source_revision,route:gmailCaptureDraft.route,request_id:gmailCaptureDraft.requestId,
      request_text:gmailCaptureDraft.requestText,owner_user_id:initiativePage.owner,agent_id:initiativePage.agent,conversation_id:conversationId};
    try { sessionStorage.setItem(gmailCaptureDraftKeyV1(), JSON.stringify(value)); } catch {}
  }
  function clearGmailCaptureDraftV1(removeSaved = true) {
    gmailCaptureRestore++;
    if (removeSaved) { try { sessionStorage.removeItem(gmailCaptureDraftKeyV1()); } catch {} }
    gmailCaptureDraft = null; gmailCaptureDraftHost.hidden = true; gmailCaptureDraftHost.replaceChildren();
  }
  function renderGmailCaptureDraftV1() {
    const draft = gmailCaptureDraft;
    if (!draft || !gmailCaptureScopeV1(draft.card)) { gmailCaptureDraftHost.hidden = true; gmailCaptureDraftHost.replaceChildren(); return; }
    gmailCaptureDraftHost.hidden = false;
    window.VP3GmailCaptureChatV1?.mount(gmailCaptureDraftHost, draft.card, {draft:true,route:draft.route,
      onRemove:() => { if (!busy) { clearGmailCaptureDraftV1(); input.focus(); } },
      onOpen:(id,event) => { if (!busy && gmailCaptureScopeV1(draft.card)) void window.VP3GmailEmailCaptureV1?.openSavedCapture(id,event); }});
  }
  function refreshGmailCaptureDraftV1(card) {
    card=currentGmailCaptureProjectionV1(card);
    const draft=gmailCaptureDraft;
    if(!draft||!gmailCaptureScopeV1(card)||draft.card.capture_id!==card.capture_id||draft.card.needs_review===true)return;
    // A passive action refresh cannot replace the material the owner attached.
    // Preserve the reviewed revision and request identity until explicit restaging.
    const previous=draft.card;
    if(card.available!==true||card.source_revision!==previous.source_revision){
      draft.card={capture_id:previous.capture_id,owner_user_id:previous.owner_user_id,agent_id:previous.agent_id,
        conversation_id:previous.conversation_id,chat_message_id:previous.chat_message_id,source_revision:previous.source_revision,
        available:false,needs_review:card.available===true&&card.source_revision!==previous.source_revision};
    }else draft.card=card;
    renderGmailCaptureDraftV1();
  }
  function stageGmailCapturePrompt(prompt, expectedConversationId, card, route = 'agent') {
    if (!gmailCaptureScopeV1(card, expectedConversationId) || card.available !== true || !/^[a-f0-9]{64}$/.test(card.source_revision || '') || !['agent','research'].includes(route)
      || !window.VP3GmailCaptureChatV1 || (gmailCaptureDraft && (gmailCaptureDraft.card.capture_id !== card.capture_id || gmailCaptureDraft.route !== route))) return false;
    if (!stageSpecialistPrompt(prompt, expectedConversationId)) return false;
    const previous = gmailCaptureDraft?.card.source_revision===card.source_revision?gmailCaptureDraft:null;
    gmailCaptureDraft = {card,route,requestId:previous?.requestId || '',requestText:previous?.requestText || ''};
    saveGmailCaptureDraftV1(); renderGmailCaptureDraftV1(); keepDraft(input.value, conversationId); return true;
  }
  async function readGmailCaptureCardV1(captureId, expectedConversationId) {
    const endpoint = new URL(window.VP3_CHAT_EMAIL_V1?.captureEndpoint || '/api/gmail-email-capture-v1.php', location.href);
    if (endpoint.origin !== location.origin || endpoint.username || endpoint.password) throw new Error('The email capture service is unavailable.');
    const key=expectedConversationId+':'+captureId,read={},revision=chatRevision;
    gmailCaptureReadsV1.set(key,read);
    const controller=new AbortController(),timer=setTimeout(()=>controller.abort(),25000);
    try{
    const response = await fetch(endpoint.href,{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',signal:controller.signal,
      headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'chat_card',capture_id:captureId,conversation_id:expectedConversationId,
        agent_id:initiativePage.agent,owner_key:String(initiativePage.owner),csrf_token:initiativePage.csrf})});
    const data = await response.json();
    if(revision!==chatRevision||gmailCaptureReadsV1.get(key)!==read){
      const error=new DOMException('A newer capture read replaced this response.','AbortError');error.superseded=true;throw error;
    }
    if (!response.ok || data?.ok !== true || !gmailCaptureScopeV1(data.card,expectedConversationId) || data.card.capture_id !== captureId) {
      if([401,403,404,409,419].includes(response.status)&&expectedConversationId===conversationId)redactGmailCaptureV1(captureId);
      const error=new Error(data?.error || 'The email capture could not be refreshed.');error.status=response.status;throw error;
    }
    // Only a current exact read can clear a denial; an older history projection
    // must not restore cached private source text after access was withdrawn.
    if(data.card.available===true)gmailCaptureDeniedV1.delete(captureId);
    else if(data.card.available===false)redactGmailCaptureV1(captureId);
    return data;
    }finally{clearTimeout(timer);if(gmailCaptureReadsV1.get(key)===read)gmailCaptureReadsV1.delete(key);}
  }
  function redactGmailCaptureV1(captureId) {
    gmailCaptureDeniedV1.add(captureId);
    const unavailable=value=>({capture_id:captureId,chat_message_id:value.chat_message_id,owner_user_id:initiativePage.owner,
      agent_id:initiativePage.agent,conversation_id:conversationId,source_revision:value.source_revision,available:false});
    for(const element of thread.querySelectorAll('[data-chat-message-id]')){
      const context=element._vp3GmailCaptureContext,value=context?.gmail_capture_card_v1||context?.gmail_capture_ref_v1;
      if(value?.capture_id!==captureId)continue;
      if(element.dataset.chatMessageRole==='assistant'){
        const replacement=messageElement('assistant','The email source for this response is no longer available.');
        const body=element.querySelector('.message-body'),safeBody=replacement.querySelector('.message-body');if(body&&safeBody)body.replaceWith(safeBody);
      }
      bindGmailCaptureMessageV1(element,context.gmail_capture_card_v1?{gmail_capture_card_v1:unavailable(value)}:{gmail_capture_ref_v1:unavailable(value)});
    }
    for(const [host,entry] of [...gmailCaptureMountedHostsV1])if(entry.options.history===true&&entry.card.capture_id===captureId&&host.isConnected)
      mountGmailCaptureCard(host,unavailable(entry.card),entry.options);
    if(gmailCaptureDraft?.card.capture_id===captureId){gmailCaptureDraft.card=unavailable(gmailCaptureDraft.card);renderGmailCaptureDraftV1();}
  }
  async function restoreGmailCaptureDraftV1() {
    const cid = conversationId;
    if (!contextReady || cid < 1 || gmailCaptureDraft || !initiativeIdentityMatchesV1() || historyParticipant || window.VP3ParticipantContinuity?.selectedContext?.()) return;
    let saved; try { saved = JSON.parse(sessionStorage.getItem(gmailCaptureDraftKeyV1(cid)) || 'null'); } catch { return; }
    if (!saved || !gmailCaptureScopeV1(saved,cid) || !/^[a-f0-9]{64}$/.test(saved.source_revision || '') || !['agent','research'].includes(saved.route)) return;
    const epoch = ++gmailCaptureRestore;
    const restoring={card:{...saved,available:false,loading:true},route:saved.route,
      requestId:typeof saved.request_id==='string'&&/^[a-f0-9]{32}$/.test(saved.request_id)?saved.request_id:'',
      requestText:typeof saved.request_text==='string'?saved.request_text.slice(0,6000):''};
    gmailCaptureDraft=restoring;renderGmailCaptureDraftV1();
    try {
      const data = await readGmailCaptureCardV1(saved.capture_id,cid);
      if (epoch !== gmailCaptureRestore || gmailCaptureDraft!==restoring || cid !== conversationId || busy) return;
      if(data.card.source_revision!==saved.source_revision)throw new Error('The saved email capture changed. Reopen and attach it again.');
      gmailCaptureDraft = {card:data.card,route:saved.route,requestId:typeof saved.request_id==='string'?saved.request_id:'',requestText:typeof saved.request_text==='string'?saved.request_text:''};
      renderGmailCaptureDraftV1();
    } catch (error) {
      if (epoch !== gmailCaptureRestore || cid !== conversationId) return;
      gmailCaptureDraft = {card:{...saved,available:false},route:saved.route,
        requestId:typeof saved.request_id==='string'&&/^[a-f0-9]{32}$/.test(saved.request_id)?saved.request_id:'',
        requestText:typeof saved.request_text==='string'?saved.request_text.slice(0,6000):''};
      renderGmailCaptureDraftV1(); showChatTurnNotice('Your email capture could not be restored. Reopen it or remove it before sending.');
    }
  }
  function gmailCaptureRequestV1(message) {
    if (!gmailCaptureDraft) return null;
    if (!gmailCaptureScopeV1(gmailCaptureDraft.card) || gmailCaptureDraft.card.available === false || initiativeReplyTarget
      || input.value.trim() !== message.trim()) throw new Error('Review or remove the attached email capture before sending this message.');
    if (!gmailCaptureDraft.requestId || gmailCaptureDraft.requestText !== message.trim()) {
      gmailCaptureDraft.requestId = globalThis.crypto?.randomUUID?.().replace(/-/g,'')
        || Array.from({length:32},()=>Math.floor(Math.random()*16).toString(16)).join('');
      gmailCaptureDraft.requestText = message.trim(); saveGmailCaptureDraftV1();
    }
    return {capture_id:gmailCaptureDraft.card.capture_id,source_revision:gmailCaptureDraft.card.source_revision,request_id:gmailCaptureDraft.requestId,route:gmailCaptureDraft.route};
  }
  function showGmailCaptureNoticeV1(host,message) {
    showChatTurnNotice(message);
    if(!host?.isConnected)return;
    const card=host.querySelector('[data-gmail-capture-card]');if(!card)return;
    let notice=card.querySelector('[data-gmail-capture-navigation-notice]');
    if(!notice){notice=document.createElement('p');notice.dataset.gmailCaptureNavigationNotice='';notice.className='vp3-gmail-capture-hint';notice.setAttribute('role','status');
      const controls=card.querySelector('.vp3-gmail-capture-controls');if(controls)controls.after(notice);else card.append(notice);}
    notice.textContent=message;notice.scrollIntoView({block:'nearest'});
  }
  function showGmailCaptureChatV1(host) {
    const access=window.VP3EmailComposerV1?.canShowChat?.();
    if(access?.allowed===false){showGmailCaptureNoticeV1(host,access.reason);return false;}
    setChatCanvasView('chat');window.VP3AgentActivityHub?.close?.(false);return true;
  }
  async function openGmailCaptureCard(ref,isCurrent=()=>true,host=null) {
    if (!gmailCaptureScopeV1(ref) || ref.available === false || !isCurrent()) return false;
    const revision=chatRevision;
    try {
      const data = await readGmailCaptureCardV1(ref.capture_id,conversationId);
      if(revision!==chatRevision||!gmailCaptureScopeV1(ref)||!isCurrent())return false;
      refreshMountedGmailCaptureViewsV1(data.card);
      if(data.card.available!==true)return false;
      if(!Number.isSafeInteger(data.card.chat_message_id)||data.card.chat_message_id<1)
        throw new Error('This saved capture has not been posted to Chat yet.');
      if(!refreshGmailCaptureCard(data.card,ref.conversation_id,data.card.chat_message_id))return false;
      if(!showGmailCaptureChatV1(host))return false;
      thread.querySelector('[data-gmail-capture-card="' + ref.capture_id + '"]')?.scrollIntoView({block:'center',behavior:'smooth'});
      return true;
    } catch (error) { if(!error.superseded&&revision===chatRevision&&gmailCaptureScopeV1(ref)&&isCurrent())showGmailCaptureNoticeV1(host,error.message);return false; }
  }
  const viewGmailCaptureV1=ref=>openGmailCaptureCard(ref);
  async function openGmailCaptureFollowthroughV1(action,card,kind,event,isCurrent=()=>true,host=null) {
    if(!gmailCaptureScopeV1(card)||card.available!==true||!['draft','reply'].includes(kind)
      ||action?.kind!=='reply'||action.followthrough?.available!==true||!isCurrent())return false;
    const revision=chatRevision,expected=action.followthrough.item,key=kind==='draft'?'draft_target':'reply_target',id=kind==='draft'?'draft_id':'message_id',trigger=event?.currentTarget||null;
    try {
      const data=await readGmailCaptureCardV1(card.capture_id,card.conversation_id);
      if(revision!==chatRevision||!gmailCaptureScopeV1(card)||!isCurrent())return false;
      refreshMountedGmailCaptureViewsV1(data.card);
      const current=data.card.available===true&&data.card.source_revision===card.source_revision&&Array.isArray(data.card.actions)
        ?data.card.actions.find(value=>value?.kind==='reply'&&value.id===action.id&&value.draft_id===action.draft_id):null;
      const item=current?.followthrough?.available===true?current.followthrough.item:null,target=item?.[key],previous=expected?.[key];
      if(!item||item.followthrough_ref!==expected?.followthrough_ref||!Number.isSafeInteger(item.revision)||item.revision<expected.revision
        ||!Number.isSafeInteger(item.state_version)||item.state_version<(expected.state_version||0)
        ||!target||!previous||target[id]!==previous[id]||target.agent_id!==card.agent_id||target.conversation_id!==card.conversation_id
        ||(kind==='draft'?typeof target.draft_id!=='string'||!/^[a-f0-9]{32}$/.test(target.draft_id)
          ||item.awaiting_new_deadline===true||item.preparation&&item.preparation.state!=='ready'
          :!Number.isSafeInteger(target.message_id)||target.message_id<1))
        throw new Error('This follow-up changed or is no longer available. Review the refreshed capture before continuing.');
      let opened=false;
      if(kind==='draft'){
        const composer=window.VP3EmailComposerV1,selection={...target,owner_key:String(initiativePage.owner)};
        const access=composer?.canOpenDraft?.(selection);
        if(access?.allowed!==true)throw new Error(access?.reason||'Finish the current email before opening this follow-up.');
        opened=await composer.openDraft(selection,{surface:'canvas'});
      }else{
        opened=window.VP3EmailFollowup?.open?.({...target,owner_key:String(initiativePage.owner)},trigger)===true;
      }
      if(opened&&revision===chatRevision&&gmailCaptureScopeV1(card))window.VP3AgentActivityHub?.close?.(false);
      return Boolean(opened);
    }catch(error){if(!error.superseded&&revision===chatRevision&&gmailCaptureScopeV1(card)&&isCurrent())showGmailCaptureNoticeV1(host,error.message||'The saved follow-up could not be opened.');return false;}
  }
  function mountGmailCaptureCard(host,card,options={}) {
    card=currentGmailCaptureProjectionV1(card);
    if(!(host instanceof Element)||!gmailCaptureScopeV1(card)||!window.VP3GmailCaptureChatV1?.mount)return false;
    if(!gmailCaptureCleanupQueuedV1){
      gmailCaptureCleanupQueuedV1=true;
      queueMicrotask(()=>{
        gmailCaptureCleanupQueuedV1=false;
        for(const [old] of gmailCaptureMountedHostsV1)if(!old.isConnected){window.VP3GmailCaptureChatV1.dispose?.(old);gmailCaptureMountedHostsV1.delete(old);}
      });
    }
    gmailCaptureMountedHostsV1.set(host,{card,options});
    const isCurrent=()=>host.isConnected&&gmailCaptureScopeV1(card)&&gmailCaptureMountedHostsV1.get(host)?.card.capture_id===card.capture_id
      &&gmailCaptureMountedHostsV1.get(host)?.card.source_revision===card.source_revision
      &&gmailCaptureMountedHostsV1.get(host)?.card.available===true&&options.isCurrent?.()!==false;
    return window.VP3GmailCaptureChatV1.mount(host,card,{
        history:options.history===true,
        isCurrent,
        onRead:async id => {
          const revision=chatRevision;
          try{const data=await readGmailCaptureCardV1(id,card.conversation_id);if(data.card.available===false||data.card.source_revision!==card.source_revision)refreshMountedGmailCaptureViewsV1(data.card);return data.card;}
          catch(error){
            if(revision===chatRevision&&gmailCaptureScopeV1(card)&&[401,403,404,409,419].includes(error.status))
              mountGmailCaptureCard(host,{...card,available:false,actions:[]},options);
            throw error;
          }
        },
        onOpen:(id,event) => { if (gmailCaptureScopeV1(card)) void window.VP3GmailEmailCaptureV1?.openSavedCapture(id,event); },
        onOpenChat:value=>openGmailCaptureCard(value,isCurrent,host),
        onFollowthroughDraft:(action,value,event)=>openGmailCaptureFollowthroughV1(action,value,'draft',event,isCurrent,host),
        onFollowthroughReply:(action,value,event)=>openGmailCaptureFollowthroughV1(action,value,'reply',event,isCurrent,host),
        onReply:async (value,event) => {
          if (!gmailCaptureScopeV1(card) || card.available !== true) return;
          const revision=chatRevision;
          try {
            if (typeof window.VP3GmailEmailCaptureV1?.openReply !== 'function') throw new Error('Reload Chat to open the email reply tools.');
            await window.VP3GmailEmailCaptureV1.openReply(card,event);
          } catch(error) { if (revision===chatRevision && gmailCaptureScopeV1(card)) showChatTurnNotice(error.message || 'The capture reply could not be opened.'); }
        },
        onReplyDraft:async (action,value,event) => {
          if (!gmailCaptureScopeV1(card) || card.available !== true) return;
          const revision=chatRevision;
          try {
            if (typeof window.VP3GmailEmailCaptureV1?.openReplyDraft !== 'function') throw new Error('Reload Chat to open the email reply tools.');
            await window.VP3GmailEmailCaptureV1.openReplyDraft(action,card,event);
          } catch(error) { if (revision===chatRevision && gmailCaptureScopeV1(card)) showChatTurnNotice(error.message || 'The saved reply could not be opened.'); }
        },
        onAsk:() => { if (!stageGmailCapturePrompt('Help me with this email capture.',conversationId,card)) showChatTurnNotice('Finish the current Chat turn or save your typed draft, then try again.'); },
        onRefresh:async (_,trigger) => { trigger.disabled=true; try { const revision=chatRevision,data=await readGmailCaptureCardV1(card.capture_id,card.conversation_id);if(revision===chatRevision&&gmailCaptureScopeV1(card))refreshMountedGmailCaptureViewsV1(data.card); } catch(error) { if(!error.superseded&&gmailCaptureScopeV1(card))showChatTurnNotice(error.message); } finally { if(trigger.isConnected)trigger.disabled=false; } },
        onMessage:async id => {
          if (!isCurrent()) return;
          let target=thread.querySelector('[data-chat-message-id="'+id+'"]');
          if (!target) { await syncConversationMessagesV101(conversationId,undefined,[],[id]); target=thread.querySelector('[data-chat-message-id="'+id+'"]'); }
          if (!isCurrent()) return;
          if(target){if(showGmailCaptureChatV1(host))target.scrollIntoView({block:'center',behavior:'smooth'});}else showGmailCaptureNoticeV1(host,'That saved result is no longer available.');
        }});
  }
  function refreshMountedGmailCaptureViewsV1(card) {
    card=currentGmailCaptureProjectionV1(card);
    if(!gmailCaptureScopeV1(card))return false;
    const message=thread.querySelector('[data-chat-message-id="'+card.chat_message_id+'"]');
    if(message?.dataset.chatMessageRole==='user')bindGmailCaptureMessageV1(message,{gmail_capture_card_v1:card});
    for(const [host,entry] of [...gmailCaptureMountedHostsV1]){
      if(!host.isConnected){window.VP3GmailCaptureChatV1?.dispose?.(host);gmailCaptureMountedHostsV1.delete(host);continue;}
      if(entry.options.history===true&&gmailCaptureScopeV1(entry.card)&&entry.card.capture_id===card.capture_id)mountGmailCaptureCard(host,card,entry.options);
    }
    refreshGmailCaptureDraftV1(card);
    return true;
  }
  function bindGmailCaptureMessageV1(element, context) {
    const incoming=context?.gmail_capture_card_v1||context?.gmail_capture_ref_v1;
    if(incoming&&gmailCaptureDeniedV1.has(incoming.capture_id)){
      context={...context,[context.gmail_capture_card_v1?'gmail_capture_card_v1':'gmail_capture_ref_v1']:currentGmailCaptureProjectionV1(incoming)};
      if(element.dataset.chatMessageRole==='assistant'){
        const replacement=messageElement('assistant','The email source for this response is no longer available.');
        const body=element.querySelector('.message-body'),safeBody=replacement.querySelector('.message-body');if(body&&safeBody)body.replaceWith(safeBody);
      }
    }
    const card = context?.gmail_capture_card_v1, ref = context?.gmail_capture_ref_v1;
    const value = card || ref;
    let host = element.querySelector('[data-gmail-capture-message-host]');
    if (!value || !gmailCaptureScopeV1(value)) { if(host){window.VP3GmailCaptureChatV1?.dispose?.(host);gmailCaptureMountedHostsV1.delete(host);host.remove();}const body=element.querySelector('.message-text');if(body)body.hidden=false;delete element._vp3GmailCaptureContext;return; }
    element._vp3GmailCaptureContext = context;
    if (!host) { host = document.createElement('div'); host.className = 'vp3-gmail-capture-host'; host.dataset.gmailCaptureMessageHost = ''; (element.querySelector('.message-body') || element).append(host); }
    if (card) {
      mountGmailCaptureCard(host,card);
      const body=element.querySelector('.message-text'); if(body)body.hidden=true;
    } else {gmailCaptureMountedHostsV1.delete(host);const body=element.querySelector('.message-text');if(body)body.hidden=false;window.VP3GmailCaptureChatV1?.reference(host,ref,{onView:viewGmailCaptureV1});}
  }
  function refreshGmailCaptureCard(card, expectedConversationId, messageId = card?.chat_message_id) {
    card=currentGmailCaptureProjectionV1(card);
    if (!gmailCaptureScopeV1(card,expectedConversationId) || !Number.isSafeInteger(messageId) || messageId < 1 || messageId!==card.chat_message_id) return false;
    let element=thread.querySelector('[data-chat-message-id="'+messageId+'"]');
    if (element && element.dataset.chatMessageRole !== 'user') return false;
    if (!element) {
      element=addMessage('user','Email capture',[],[],'',[],[],[],null,null,null,null,false);
      bindStoredMessagePa3(element,messageId,null,'user',card.created_at);
      const next=Array.from(thread.querySelectorAll('[data-chat-message-id]')).find(row=>row!==element&&Number(row.dataset.chatMessageId)>messageId);
      if(next)thread.insertBefore(element,next);
    }
    bindGmailCaptureMessageV1(element,{gmail_capture_card_v1:card});
    refreshGmailCaptureDraftV1(card);
    return true;
  }
  // Composer events carry identities only. Read the native outcome through the
  // capture projection, without changing the active canvas or either draft.
  const gmailCaptureReplyUpdatesV1 = new Map();
  function queueGmailCaptureReplyRefreshV1(ref) {
    if (!gmailCaptureScopeV1(ref)) return;
    const key = ref.capture_id, previous = gmailCaptureReplyUpdatesV1.get(key);
    if (previous) { previous.again = true; return; }
    if (gmailCaptureReplyUpdatesV1.size >= 16) return;
    const revision = chatRevision, entry = {again:false,timer:null};
    const current = () => gmailCaptureReplyUpdatesV1.get(key) === entry && revision === chatRevision && gmailCaptureScopeV1(ref);
    gmailCaptureReplyUpdatesV1.set(key,entry);
    entry.timer = setTimeout(async () => {
      try {
        if (!current()) return;
        const data = await readGmailCaptureCardV1(key,ref.conversation_id);
        if (current()) refreshMountedGmailCaptureViewsV1(data.card);
      } catch(error) {
        if (!error.superseded&&current()) {
          for(const [host,entry] of gmailCaptureMountedHostsV1){
          const card = host.isConnected&&entry.card.capture_id===key&&entry.card.available===true?host.querySelector('[data-gmail-capture-card]'):null;
          if (card) {
            let notice = card.querySelector('[data-gmail-capture-refresh-notice]');
            if (!notice) { notice = document.createElement('p');notice.dataset.gmailCaptureRefreshNotice='';notice.className='vp3-gmail-capture-hint';notice.setAttribute('role','status');card.append(notice); }
            notice.textContent = 'Capture results could not be refreshed. Choose Refresh results to check them.';
          }}
        }
      } finally {
        const again = current() && entry.again;
        if (gmailCaptureReplyUpdatesV1.get(key) === entry) gmailCaptureReplyUpdatesV1.delete(key);
        if (again) queueGmailCaptureReplyRefreshV1(ref);
      }
    },150);
  }
  window.addEventListener('vp3:chat-email-draft-outcome',event => {
    const detail = event.detail;
    if (!detail || detail.owner_key !== String(initiativePage.owner) || detail.agent_id !== initiativePage.agent
      || detail.conversation_id !== conversationId || typeof detail.draft_id !== 'string' || !/^[a-f0-9]{32}$/.test(detail.draft_id)) return;
    for (const [host,{card}] of gmailCaptureMountedHostsV1) {
      if (!host.isConnected || !gmailCaptureScopeV1(card) || card.available !== true || !Array.isArray(card.actions)
        || !card.actions.some(action => action?.kind === 'reply' && (action.draft_id === detail.draft_id
          || action.followthrough?.available===true && action.followthrough.item?.draft_target?.draft_id===detail.draft_id))) continue;
      queueGmailCaptureReplyRefreshV1({capture_id:card.capture_id,owner_user_id:card.owner_user_id,
        agent_id:card.agent_id,conversation_id:card.conversation_id});
    }
  });
  window.addEventListener('vp3:email-followthrough-changed',event=>{
    const detail=event.detail;
    if(!detail||detail.owner_key!==String(initiativePage.owner)||detail.agent_id!==initiativePage.agent
      ||detail.conversation_id!==conversationId||typeof detail.followthrough_ref!=='string'||!/^[a-f0-9]{32}$/.test(detail.followthrough_ref))return;
    for(const [host,{card}] of gmailCaptureMountedHostsV1){
      if(!host.isConnected||!gmailCaptureScopeV1(card)||card.available!==true||!Array.isArray(card.actions)
        ||!card.actions.some(action=>action?.kind==='reply'&&action.followthrough?.available===true
          &&action.followthrough.item?.followthrough_ref===detail.followthrough_ref))continue;
      queueGmailCaptureReplyRefreshV1(card);
    }
  });
  window.addEventListener('vp3:chat-history-updated',()=>{
    for(const [host,{card}] of gmailCaptureMountedHostsV1){
      if(host.isConnected&&gmailCaptureScopeV1(card)&&card.available===true&&Array.isArray(card.actions)
        &&card.actions.some(action=>action?.kind==='reply'&&action.followthrough?.available===true))queueGmailCaptureReplyRefreshV1(card);
    }
  });
  for (const name of ['stonefellow:chat-context-changing','vp3:participant-selection-changed']) window.addEventListener(name,() => {
    for (const entry of gmailCaptureReplyUpdatesV1.values()) clearTimeout(entry.timer);
    gmailCaptureReplyUpdatesV1.clear();
    gmailCaptureReadsV1.clear();
    gmailCaptureDeniedV1.clear();
    for(const [host] of gmailCaptureMountedHostsV1)window.VP3GmailCaptureChatV1?.dispose?.(host);
    gmailCaptureMountedHostsV1.clear();
  });
  window.addEventListener('stonefellow:chat-context-changing',()=>clearGmailCaptureDraftV1(false));
  window.addEventListener('vp3:participant-selection-changed',()=>clearGmailCaptureDraftV1());
  window.addEventListener('vp3:chat-context-ready',()=>{ void restoreGmailCaptureDraftV1(); });
  window.addEventListener('vp3:gmail-capture-chat-ready',()=>{
    renderGmailCaptureDraftV1();
    for(const element of thread.querySelectorAll('[data-chat-message-id]'))if(element._vp3GmailCaptureContext)bindGmailCaptureMessageV1(element,element._vp3GmailCaptureContext);
  });

  async function refreshGmailUpdatesV1(id,messageIds,signal) {
    if(!Number.isSafeInteger(id)||id<1||id!==conversationId||!Array.isArray(messageIds)
      ||messageIds.length<1||messageIds.length>24)return false;
    const ids=[...new Set(messageIds)].filter(messageId=>Number.isSafeInteger(messageId)&&messageId>0
      &&thread.querySelector(`[data-chat-conversation-id="${id}"][data-chat-message-id="${messageId}"][data-chat-message-role="assistant"]`));
    if(!ids.length)return false;
    const request=syncConversationMessagesV101(id,signal,[],ids);
    if(!request)return false;
    await request;
    return true;
  }

  async function refreshGitHubWatchesV1(id,messageIds,signal) {
    if(!Number.isSafeInteger(id)||id<1||id!==conversationId||!Array.isArray(messageIds)
      ||messageIds.length<1||messageIds.length>24)return false;
    const ids=[...new Set(messageIds)].filter(messageId=>Number.isSafeInteger(messageId)&&messageId>0
      &&thread.querySelector(`[data-chat-conversation-id="${id}"][data-chat-message-id="${messageId}"][data-chat-message-role="assistant"][data-chat-git-hub-watch-group-id]`));
    if(!ids.length)return false;
    // Reuse the bounded private projection lane so old cards reconcile in place.
    const request=syncConversationMessagesV101(id,signal,[],ids);
    if(!request)return false;
    await request;
    return true;
  }
  function invalidateGitHubWatchRefreshV1() {
    // A separate watch response can establish access loss while an older history
    // read is still in flight. Only the read is aborted; saved mutations continue.
    if(conversationMessageSync?.conversationId===conversationId)conversationMessageSync.controller.abort();
  }

  async function renderMusicHistoryResponse(data, {current = () => true, openPlaylist = false} = {}) {
    const payload = data?.music_history_v1 || data?.music_chat_v1;
    const messageId = Number(data?.assistant_message_id);
    const live = window.STONEFELLOW_CHAT || {};
    const scoped = () => current() && contextReady && !initialRestorePending && !restoringConversation
      && !historyParticipant && !window.VP3ParticipantContinuity?.selectedContext?.()
      && payload?.owner_user_id === Number(cfg.userId) && payload.owner_user_id === Number(live.userId)
      && payload.agent_id === Number(cfg.agentId || 0) && payload.agent_id === Number(live.agentId || 0)
      && payload.conversation_id === conversationId && String(live.csrf || '') === String(cfg.csrf || '');
    if (!scoped() || !Number.isSafeInteger(messageId) || messageId < 1
        || payload.source_message_id !== messageId || typeof data.answer !== 'string') return false;
    const existing = thread.querySelector('[data-chat-message-id="' + messageId
      + '"][data-chat-conversation-id="' + conversationId + '"][data-chat-message-role="assistant"]');
    if (existing) {
      if (data.music_history_v1) await window.VP3_MUSIC_HISTORY_V1?.attach(existing, data.music_history_v1, {live:false});
      if (data.music_chat_v1) await window.VP3_MUSIC_CHAT_V1?.refreshMessage?.(existing);
      return scoped(); // A repeated stored response never repeats a player action.
    }
    const reply = addMessage('assistant', data.answer);
    bindStoredMessagePa3(reply, messageId);
    if (!scoped()) return false;
    const record = data.music_history_v1
      ? await window.VP3_MUSIC_HISTORY_V1?.attach(reply, data.music_history_v1, {live:data.replayed !== true})
      : await window.VP3_MUSIC_CHAT_V1?.attach(reply, data.music_chat_v1, {live:data.replayed !== true});
    if (!record || !scoped()) return false;
    if (openPlaylist && data.replayed !== true && data.music_chat_v1) {
      await window.VP3_MUSIC_CHAT_V1?.openPlaylistPicker?.(reply, 0);
    }
    if (!scoped()) return false;
    reply.scrollIntoView({block:'start'});
    void refreshHistory().catch(() => {});
    return true;
  }

  const canonicalChatContinuity = {
    requestMusicHistory:() => requestTopOfMindTurn('Show my listening history'),
    requestMusicSession:() => requestTopOfMindTurn('Show my listening session'),
    renderMusicHistoryResponse,
    runYoutubeLocalTurn: (message, action) => runYoutubeLocalTurn(message, action),
    runMusicLocalTurn: (message, action) => runYoutubeLocalTurn(message, action, window.VP3_MUSIC_CHAT_V1),
    requestYoutubePicks:() => requestTopOfMindTurn('/youtube picks'),
    requestArtistResearch:(artist, delegate = false) => {
      if (typeof artist !== 'string' || !artist.trim() || artist.length > 120 || /[\r\n]/.test(artist)) return false;
      const command = delegate ? 'Have a specialist research artist ' : 'Research artist ';
      return requestTopOfMindTurn(command + artist.trim());
    },
    requestTopicResearch:(topic, delegate = false) => {
      if (typeof topic !== 'string' || !topic.trim() || Array.from(topic).length > 120 || /[\r\n]/.test(topic)) return false;
      const command = delegate ? 'Have a specialist research topic ' : 'Research topic ';
      return requestTopOfMindTurn(command + topic.trim());
    },
    stageSpecialistPrompt,
    stageGmailCapturePrompt,
    refreshGmailCaptureCard,
    mountGmailCaptureCard,
    openGmailCaptureCard,
    mediaCommandContext,
    mediaCommandIntent:()=>initiativeIdentityMatchesV1()?initialMediaCommandIntent:null,
    mediaResearchDestination:()=>!initialMediaResearchCancelled&&initiativeIdentityMatchesV1()?initialMediaResearchDestination:null,
    consumeMediaResearchDestination:consumeMediaResearchDestinationV1,
    profileAnalyticsDestination:()=>!initialProfileAnalyticsCancelled&&initiativeIdentityMatchesV1()?initialProfileAnalyticsDestination:null,
    marketingFollowthroughDestination:()=>!initialMarketingFollowthroughCancelled&&initiativeIdentityMatchesV1()?initialMarketingFollowthroughDestination:null,
    showChatView:() => setChatCanvasView('chat'),
    showCodingCanvasView:() => setChatCanvasView('coding'),
    showEmailCanvasView:() => setChatCanvasView('email'),
    showMarketingCanvasView:() => setChatCanvasView('marketing'),
    showResearchCanvasView:() => setChatCanvasView('research'),
    showPlayerView:() => setChatCanvasView('player'),
    mountAgentGreeting:text => {
      if (thread.dataset.view !== 'chat' || !contextReady || initialRestorePending || restoringConversation) return null;
      const previous = thread.querySelector('[data-agent-voice-greeting]');
      if (previous?.dataset.agentVoiceGreeting === text) return previous;
      previous?.remove();
      const element = messageElement('assistant',text);
      element.dataset.agentVoiceGreeting = text;
      const listening = thread.querySelector(':scope > .chat-listening-continuation');
      thread.insertBefore(element,listening);
      thread.scrollTop = thread.scrollHeight;
      return element;
    },
    pendingParticipantQuestion:()=>{
      if(pendingSend){
        if(gmailReviewActionLabel(pendingSend.message))return null;
        return {message:pendingSend.message,conversation_id:pendingSend.conversationId,submitted:true};
      }
      return lastParticipantQuestion&&Date.now()-lastParticipantQuestion.at<120000
        &&lastParticipantQuestion.conversation_id===Number(conversationId||0)?{...lastParticipantQuestion}:null;
    },
    isVoice:() => Boolean(voiceMode),
    hasInitiativeReply:() => Boolean(initiativeReplyTarget),
    hasGmailCaptureDraft:() => Boolean(gmailCaptureDraft),
    isDirectImageRequest:message=>Boolean(imageRequestHint(message,null)),
    parkFailedProactiveReply:parkCurrentProactiveReplyV1,
    showTurnNotice:showChatTurnNotice,
    phoneReplyCurrent:data => phoneReplyCurrentV1(data),
    phoneCameraScope:() => contextReady && !initialRestorePending && !restoringConversation
      && initiativeIdentityMatchesV1() && conversationId > 0 && thread.dataset.view === 'chat'
      && !historyParticipant && !window.VP3ParticipantContinuity?.selectedContext?.()
      ? {owner:initiativePage.owner, agent:initiativePage.agent, conversation:conversationId} : null,
    conversationId:() => Number(conversationId || 0),
    agentId:() => Number(cfg.agentId || 0),
    ensureConversation:() => ensureConversationPa3(),
    mountProfileHandoff:mountProfileHandoffPa3,
    mountProfileCall:mountProfileCallPa3c,
    mountProfileSpeech:mountProfileSpeechPa4a,
    mountProfileAttention:mountProfileAttentionPa4b,
    isRestoring:() => initialRestorePending || restoringConversation > 0,
    isInitialRestorePending:() => initialRestorePending,
    isReady:() => contextReady && restoringConversation === 0,
    isPrivateOwner:() => initiativeIdentityMatchesV1() && !historyParticipant && !window.VP3ParticipantContinuity?.selectedContext?.(),
    historyLanding:()=>({conversation_id:conversationId,focus_unread:historyFocusUnread}),
    isBusy:() => busy || emailInstructionTurn !== null || initialRestorePending || restoringConversation > 0,
    retireInterruptedVoiceTurn:() => {
      const request=pendingSend;
      if(!request?.voiceSubmission||request.parkedReply||request.revision!==chatRevision||
        request.gmailCaptureRequest||request.sourceRequest)return false;
      clearTimeout(request.timer);
      request.turn?.('cancelled');
      request.typing?.remove();
      pendingSend=null;
      chatRevision++;
      busy=false;
      send.disabled=false;
      input.disabled=false;
      showStop();
      if(request.conversationId===conversationId)keepDraft(input.value,conversationId);
      return true;
    },
    chatCanvasStatus,
    proactiveVoiceStatus,
    composerDraftOrigin:() => composerDraftOrigin?.text===input.value ? composerDraftOrigin.kind : null,
    requestGmailReviewAction: command => {
      if (!gmailReviewActionLabel(command) || window.VP3ChatSources?.hasSelection?.() || !contextReady || busy || initialRestorePending
          || restoringConversation > 0 || initiativeReplyTarget || input.value.trim()) return false;
      void sendMessage(command,'text',true);
      return true;
    },
    openEmailReviewConversation:async target => {
      if (!target || !/^[a-f0-9]{32}$/.test(String(target.draft_id || ''))
          || !Number.isSafeInteger(target.conversation_id) || target.conversation_id < 1
          || !Number.isSafeInteger(target.agent_id) || target.agent_id < 0) return false;
      const owner = String(cfg.userId), agent = Number(cfg.agentId || 0), authority = historyAuthority;
      const current = () => String(target.owner_key) === owner && target.agent_id === agent
        && String(window.STONEFELLOW_CHAT?.userId) === owner && Number(window.STONEFELLOW_CHAT?.agentId || 0) === agent
        && authority === historyAuthority && historyParticipant <= 0
        && !window.VP3ParticipantContinuity?.selectedContext?.();
      if (!current() || busy || emailInstructionTurn || !contextReady || initialRestorePending || restoringConversation || initiativeReplyTarget) return false;
      if (target.conversation_id !== Number(conversationId || 0)) {
        const origin = Number(conversationId || 0), revision = chatRevision;
        try {
          if (await loadConversation(target.conversation_id) !== true) return false;
        } catch (error) {
          if (current() && Number(conversationId || 0) === origin && chatRevision === revision+1
              && !busy && !restoringConversation) {
            setChatCanvasView('chat');
            showChatTurnNotice('The original Chat could not be opened. Your current Chat and typed draft are kept; try opening the email again.');
          }
          return false;
        }
      }
      if (current() && initiativeReplyTarget) {
        showChatTurnNotice('This Chat has an Agent reply in progress. Finish that reply before opening the email draft.');
        return false;
      }
      return current() && contextReady && !busy && !restoringConversation
        && Number(conversationId || 0) === target.conversation_id;
    },
    openConversation:async (id, options = {}) => {
      const target = Number(id);
      const sourceMessageId = options.messageId === undefined ? 0 : options.messageId;
      if (!Number.isSafeInteger(target) || target < 1 || !Number.isSafeInteger(sourceMessageId) || sourceMessageId < 0) return false;
      const loaded = await loadConversation(target, sourceMessageId);
      return loaded === true && Number(conversationId || 0) === target && (!sourceMessageId ||
        Boolean(thread.querySelector('[data-chat-message-id="'+sourceMessageId+'"][data-chat-conversation-id="'+target+'"]')));
    },
    syncConversation:async id => {
      const target = Math.max(0, Number(id || conversationId || 0));
      if (target < 1) return false;
      if (target !== Number(conversationId || 0)) await loadConversation(target);
      else await syncConversationMessagesV101(target);
      return true;
    },
    // A saved source receipt can point behind the incremental cursor. Fetch
    // that exact ID through the existing private projection, preserving gaps.
    recoverSavedPost:async (id,messageId)=>{
      if(!Number.isSafeInteger(id)||id!==conversationId||!Number.isSafeInteger(messageId)||messageId<1
        ||!initiativeIdentityMatchesV1()||historyParticipant||window.VP3ParticipantContinuity?.selectedContext?.())return false;
      const request=syncConversationMessagesV101(id,undefined,[],messageId<=lastLoadedMessageId?[messageId]:[]);
      if(!request)return false;
      await request;
      return id===conversationId&&!!thread.querySelector('[data-chat-conversation-id="'+id+'"][data-chat-message-id="'+messageId+'"]');
    },
    refreshGmailUpdate:(id,messageId)=>refreshGmailUpdatesV1(id,[messageId]),
    refreshGmailUpdates:refreshGmailUpdatesV1,
    refreshGitHubWatches:refreshGitHubWatchesV1,
    invalidateGitHubWatchRefresh:invalidateGitHubWatchRefreshV1
  };
  window.STONEFELLOW_CHAT_CONTINUITY_V87 = canonicalChatContinuity;
  window.STONEFELLOW_CHAT_CONTINUITY = canonicalChatContinuity;
  const syncPhoneWorkspaceContextV1=()=>window.VP3PhoneWorkspaceV1?.contextChanged?.({
    conversation_id:Number(conversationId||0),agent_id:Number(cfg.agentId||0),
    ready:contextReady&&!initialRestorePending&&!restoringConversation&&!historyParticipant
      &&!window.VP3ParticipantContinuity?.selectedContext?.(),
  });
  window.addEventListener('vp3:chat-context-ready',syncPhoneWorkspaceContextV1);
  function handlePhoneWorkspaceEventV1(event){
    const detail=event.detail||{};
    if(!['incoming','outgoing','voicemail','voicemail_deleted'].includes(detail.kind)||!contextReady||initialRestorePending||restoringConversation||historyParticipant
      ||window.VP3ParticipantContinuity?.selectedContext?.()||!Number.isSafeInteger(detail.agent_id)||detail.agent_id<0
      ||detail.agent_id!==Number(cfg.agentId||0)||!Number.isSafeInteger(detail.conversation_id)
      ||detail.conversation_id!==Number(conversationId||0)||detail.conversation_id<1)return;
    if(detail.kind==='voicemail_deleted'){
      const ids=detail.redacted_chat_message_ids;
      if(typeof detail.voicemail_id!=='string'||!/^(?:job|legacy)-[1-9][0-9]{0,14}$/.test(detail.voicemail_id)
        ||!Array.isArray(ids)||ids.length>100||ids.some(id=>!Number.isSafeInteger(id)||id<1))return;
      const redacted=new Set(ids);let changed=false;
      for(const element of thread.querySelectorAll('[data-chat-message-id][data-phone-workspace-marker]')){
        if(element.dataset.chatMessageRole!=='assistant'||Number(element.dataset.chatConversationId)!==detail.conversation_id
          ||!redacted.has(Number(element.dataset.chatMessageId)))continue;
        try{
          const marker=JSON.parse(element.dataset.phoneWorkspaceMarker);
          if(marker?.kind!=='voicemail')continue;
          // A migrated legacy post may use a different voicemail alias. The
          // server-returned message IDs bind every redacted post to this delete.
          if(bindPhoneWorkspaceV1(element,{...marker,status:'deleted'}))changed=true;
        }catch(_){}
      }
      if(changed)window.dispatchEvent(new Event('vp3:chat-history-updated'));
      return;
    }
    void canonicalChatContinuity.syncConversation(Number(conversationId)).catch(()=>{});
  }
  window.addEventListener('vp3:phone-workspace-event',handlePhoneWorkspaceEventV1);
  window.addEventListener('vp3:phone-workspace-ready',()=>{
    syncPhoneWorkspaceContextV1();
    for(const element of thread.querySelectorAll('[data-phone-workspace-marker]')){
      try{bindPhoneWorkspaceV1(element,JSON.parse(element.dataset.phoneWorkspaceMarker));}catch(_){}
    }
  });

  function speakIntroV101(text) {
    if (!('speechSynthesis' in window) || !window.SpeechSynthesisUtterance || !String(text || '').trim()) return;
    const utterance = new SpeechSynthesisUtterance(String(text));
    utterance.rate = 1;
    utterance.pitch = 1;
    try { window.speechSynthesis.cancel(); window.speechSynthesis.speak(utterance); } catch (error) {}
  }

  function presentIntroV101() {
    const intro = cfg.intro && typeof cfg.intro === 'object' ? cfg.intro : null;
    if (!intro || !String(intro.greeting || '').trim()) return;
    const token = String(intro.token || '');
    const storageKey = `stonefellow:agent-intro:${Number(cfg.userId || 0)}`;
    try { if (token && localStorage.getItem(storageKey) === token) return; } catch (error) {}
    const updates = Array.isArray(intro.updates) ? intro.updates : [];
    const detail = updates.map(update => `• ${String(update.title || 'Update')}${update.body ? ` — ${String(update.body)}` : ''}`).join('\n');
    const text = `${String(intro.greeting)}${detail ? `\n\nHere’s what changed:\n${detail}` : ''}`;
    const actions = updates.filter(update => String(update.target_url || '').trim()).slice(0,4).map(update => ({label:`Open ${String(update.title || 'update')}`.slice(0,90),url:String(update.target_url)}));
    const element=addMessage('assistant',text,[],[],'',[],actions);
    if (token) { try { localStorage.setItem(storageKey,token); } catch (error) {} }
    if(window.STONEFELLOW_AGENT_IDENTITY_V236){element.dataset.agentVoiceGreeting=String(intro.greeting).trim();return;}
    window.setTimeout(() => speakIntroV101(String(intro.greeting)),450);
  }

  async function restoreInitialConversationV101({retry=false}={}) {
    const id=initialConversation();
    const missing=error=>error.status===404||(error.status===400&&['Conversation not found.','Conversation not found for this agent.'].includes(error.message));
    const authority=historyAuthority;
    let expectedRevision=chatRevision;
    const current=()=>expectedRevision===chatRevision&&authority===historyAuthority&&initiativeIdentityMatchesV1()
      &&!historyParticipant&&!window.VP3ParticipantContinuity?.selectedContext?.();
    try {
      if (String(cfg.initialView || 'chat') === 'chat' && id > 0) {
        expectedRevision=chatRevision+1;
        await loadConversation(id,0,{initialRestore:true,preserveDraft:retry});
      }
      else { contextReady=true; restoreDraft(); }
    } catch (error) {
      if(!current())return;
      if (error.status === 401) return;
      if (missing(error)) { contextReady=true; conversationId=0; rememberConversation(); restoreDraft(); }
      const status=Number(error.status)||0;
      const sessionChanged=[403,419].includes(status);
      const historyMessages={
        history_empty:'The server returned an empty conversation response.',
        history_markup:'The server returned a page instead of saved messages.',
        history_json:'The saved conversation response was unreadable.',
        history_body_read:'The connection closed while reading saved messages.',
        history_rejected:'The server reported that it could not load the saved messages.'
      };
      const reason=historyMessages[error.code]||(error.code==='invalid_history_response'?'The server returned an incomplete conversation response.':
        sessionChanged?'Your Chat session needs to be refreshed.':status===429?'Chat is busy. Try loading it again shortly.':
        status>=500?'The server could not load this conversation.':error.name==='TypeError'?'Chat could not connect to the server.':
        /timed out/i.test(error.message)?'Loading this conversation timed out.':'This conversation could not be loaded.');
      recoveryStatus(reason+' Your saved chats and drafts are kept.'+(status?' (HTTP '+status+')':''));
      if(!missing(error)){
        const button=document.createElement('button');button.type='button';button.dataset.chatHistoryRetry='';
        button.textContent=sessionChanged?'Refresh Chat':'Retry loading Chat';
        button.addEventListener('click',()=>{
          if(!current()||initialRestorePending||restoringConversation||busy)return;
          if(sessionChanged){window.location.reload();return;}
          initialRestorePending=true;
          recoveryStatus('Loading your saved conversation… Your drafts are kept.');
          void restoreInitialConversationV101({retry:true});
        });
        document.getElementById('chatRecoveryStatus')?.append(' ',button);
      }
    } finally { document.getElementById('chatStartupProgress')?.remove(); initialRestorePending = false; window.dispatchEvent(new Event('vp3:chat-context-ready')); }
    presentIntroV101();
  }
  void restoreInitialConversationV101().then(startAgentActivityPolling);
})();

/* ============================================================
   Stonefellow v76 — fan workspace / Player library
   ============================================================ */
(() => {
  'use strict';

  const cfg =
    window.STONEFELLOW_CHAT || {};
  const library =
    window.STONEFELLOW_PLAYER || {};

  const tracks =
    library.tracks || {};
  const albums =
    library.albums || {};
  const playlists =
    library.playlists || {};
  const merch =
    library.merch || {};

  const playerDrawer =
    document.getElementById(
      'chatPlayerDrawer'
    );
  const playerDrawerKicker =
    document.getElementById(
      'chatPlayerDrawerKicker'
    );
  const playerDrawerTitle =
    document.getElementById(
      'chatPlayerDrawerTitle'
    );
  const playerDrawerBody =
    document.getElementById(
      'chatPlayerDrawerBody'
    );

  const queueDrawer =
    document.getElementById(
      'chatQueueDrawer'
    );
  const queueList =
    document.getElementById(
      'chatQueueList'
    );
  const nowPlayingPrevV76 =
    document.getElementById(
      'chatNowPlayingPrev'
    );
  const nowPlayingNextV76 =
    document.getElementById(
      'chatNowPlayingNext'
    );
  const queueOpen =
    document.getElementById(
      'chatNowPlayingQueue'
    );
  const queueClear =
    document.getElementById(
      'chatQueueClear'
    );

  const actionMenu =
    document.getElementById(
      'chatTrackActionMenu'
    );
  const studioAction =
    document.getElementById(
      'chatTrackStudioAction'
    );

  const playlistEditor =
    document.getElementById(
      'chatPlaylistEditor'
    );
  const playlistEditorForm =
    document.getElementById(
      'chatPlaylistEditorForm'
    );
  const playlistEditorId =
    document.getElementById(
      'chatPlaylistEditorId'
    );
  const playlistEditorName =
    document.getElementById(
      'chatPlaylistEditorName'
    );
  const playlistEditorVisibility =
    document.getElementById(
      'chatPlaylistEditorVisibility'
    );
  const playlistEditorDescription =
    document.getElementById(
      'chatPlaylistEditorDescription'
    );
  const playlistEditorTracks =
    document.getElementById(
      'chatPlaylistEditorTracks'
    );
  const playlistEditorPlay =
    document.getElementById(
      'chatPlaylistEditorPlay'
    );
  const playlistEditorDuplicate =
    document.getElementById(
      'chatPlaylistEditorDuplicate'
    );
  const playlistEditorShare =
    document.getElementById(
      'chatPlaylistEditorShare'
    );
  const playlistEditorDelete =
    document.getElementById(
      'chatPlaylistEditorDelete'
    );

  let actionTrackId = 0;
  let queueActive = false;
  let queueIndex = -1;
  let mediaQueue = null;
  let mediaActionRevision = 0;
  let mediaResumeFallback = null;

  const queueKey =
    `stonefellow:player:queue:v76:${Number(library.userId || 0)}`;

  function escapeHtml(value) {
    return String(value ?? '')
      .replaceAll('&','&amp;')
      .replaceAll('<','&lt;')
      .replaceAll('>','&gt;')
      .replaceAll('"','&quot;')
      .replaceAll("'",'&#039;');
  }

  function syncSavedCollectionsEmpty() {
    const empty =
      document.getElementById(
        'chatSavedCollectionsEmpty'
      );

    if (!empty) {
      return;
    }

    const visible =
      [
        ...document.querySelectorAll(
          '[data-saved-album],' +
          '[data-saved-playlist]'
        )
      ].some(
        card => !card.hidden
      );

    empty.hidden =
      visible;
  }

  function parseQueue() {
    try {
      const parsed = JSON.parse(
        localStorage.getItem(
          queueKey
        ) || '[]'
      );

      if (!Array.isArray(parsed)) {
        return [];
      }

      return parsed
        .map(Number)
        .filter(id =>
          id > 0 &&
          tracks[id]
        );
    } catch (error) {
      return [];
    }
  }

  let queue = parseQueue();
  queueActive =
    queue.length > 0;

  function saveQueue() {
    if(mediaQueue)return;
    localStorage.setItem(
      queueKey,
      JSON.stringify(queue)
    );
  }

  async function libraryApi(
    action,
    payload = {},
    signal
  ) {
    const response = await fetch(
      cfg.libraryEndpoint,
      {
        method:'POST',signal,
        headers:{
          'Content-Type':
            'application/json',
          'Accept':
            'application/json'
        },
        credentials:'same-origin',
        body:JSON.stringify({
          action,
          csrf_token:cfg.csrf,
          ...payload
        })
      }
    );

    const data =
      await response.json().catch(
        () => ({
          ok:false,
          error:
            'Library request failed.'
        })
      );

    if (
      !response.ok ||
      !data.ok
    ) {
      const error=new Error(data.error || 'Library request failed.');error.status=response.status;throw error;
    }

    return data;
  }

  let recentHistoryBusy=false,recentHistoryQueued=false,recentHistoryRevision=0,recentHistoryTimer=0,recentHistoryController=null;
  const activityPlayerOwner=Number(cfg.userId),activityPlayerAgent=Number(cfg.agentId||0);
  let activityPlayerParticipant=0,activityPlayerHistory=[];
  function activityPlayerAllowed(){
    const live=window.STONEFELLOW_CHAT_CONTINUITY_V87||window.STONEFELLOW_CHAT_CONTINUITY;
    return activityPlayerOwner>0&&Number(window.STONEFELLOW_CHAT?.userId)===activityPlayerOwner
      &&Number(window.STONEFELLOW_CHAT?.agentId||0)===activityPlayerAgent
      &&Number(live?.agentId?.())===activityPlayerAgent
      &&activityPlayerParticipant<=0&&!window.VP3ParticipantContinuity?.selectedContext?.();
  }
  const recentHistoryPlaying=grid=>!!grid&&[...grid.querySelectorAll('audio')].some(audio=>!audio.paused&&!audio.ended);
  function listeningHost(replyHost=null){
    const thread = document.getElementById('chatThread');
    if (!thread) return null;
    let host = document.getElementById('chatListeningContinuation');
    if (!host) {
      host = document.createElement('section');
      host.id = 'chatListeningContinuation';
      host.className = 'chat-listening-continuation';
      host.hidden = true;
      host.setAttribute('aria-label', 'Continue listening');
      host.setAttribute('data-player-queue', '');
    }
    const requested=replyHost instanceof HTMLElement && replyHost.isConnected;
    const pinned=host.parentElement?.closest('[data-chat-message-role="assistant"]') && mediaResumeFallback?.audio===host.querySelector('audio') && mediaResumeFallback?.conversationId===window.STONEFELLOW_CHAT_CONTINUITY?.conversationId?.();
    const destination=requested?replyHost:pinned?host.parentElement:document.querySelector('[data-agent-activity-listening]')||thread;
    if(host.parentElement!==destination){
      if(destination.moveBefore&&host.isConnected)destination.moveBefore(host,null);
      else if(requested||!recentHistoryPlaying(host))destination.append(host);
    }
    // The thread locates its direct insertion marker by class. An inline player lives within the reply.
    const inline = !!host.parentElement?.closest('[data-chat-message-role="assistant"]');
    host.classList.toggle('chat-listening-continuation',!inline);
    host.classList.toggle('chat-inline-music-player',inline);
    return host;
  }
  window.addEventListener('vp3:agent-activity-listening-slot',listeningHost);

  function syncListeningRow(host, audio) {
    const playing = !audio.paused && !audio.ended;
    const toggle = host.querySelector('[data-listening-toggle]');
    toggle.textContent = playing ? 'Pause' : 'Resume';
    toggle.setAttribute('aria-label', playing ? 'Pause listening' : 'Resume listening');
    const position = audio.readyState >= 1 ? audio.currentTime : Number(audio.dataset.resumePosition);
    const seconds = Math.floor(position || 0);
    host.querySelector('[data-listening-position]').textContent = Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0');
  }

  function renderListeningContinuation(host,track,restartSession=false){
    if (!host) return;
    const thread = host.parentElement?.id==='chatThread'?host.parentElement:null;
    let audio = host.querySelector('audio');
    const id = Number(track?.id);
    const source = String(track?.audio || '');
    const playable = Number.isSafeInteger(id) && id > 0 && source;
    const atEnd = thread&&thread.scrollHeight - thread.scrollTop - thread.clientHeight < 96;
    if (audio && (restartSession || !playable || Number(audio.dataset.trackId) !== id)) {
      window.dispatchEvent(new CustomEvent('vp3:audio-player-removed', {detail:audio}));
      audio = null;
    }
    if (!playable) {
      host.hidden = true;
      host.replaceChildren();
      return;
    }
    if (!audio) {
      host.innerHTML = `
        <img class="chat-listening-resume-cover" alt="" hidden>
        <strong data-listening-title></strong>
        <span data-listening-position></span>
        <button type="button" data-listening-toggle>Resume</button>
        <audio class="chat-audio-player" preload="none" data-listening-resume-audio></audio>`;
      audio = host.querySelector('audio');
      audio.dataset.trackId = String(id);
      audio.src = source;
      audio.addEventListener('loadedmetadata', () => {
        const position = Number(audio.dataset.resumePosition);
        if (position > 0) {
          try {
            audio.currentTime = Number.isFinite(audio.duration)
              ? Math.min(position, Math.max(0, audio.duration - .25))
              : position;
          } catch (_) {}
        }
      }, {once:true});
      for (const event of ['loadedmetadata', 'play', 'pause', 'timeupdate', 'ended', 'error']) {
        audio.addEventListener(event, () => {
          if (audio.isConnected) syncListeningRow(host, audio);
        });
      }
      host.querySelector('[data-listening-toggle]').addEventListener('click', () => {
        if (audio.paused || audio.ended) audio.play().catch(() => {});
        else audio.pause();
      });
      window.dispatchEvent(new CustomEvent('vp3:audio-players-added', {detail:host}));
    }
    const position = Number(track.last_position_seconds);
    audio.dataset.resumePosition = String(Number.isFinite(position) && position > 0 ? position : 0);
    audio.dataset.playerTitle = String(track.title || 'Untitled track');
    audio.dataset.playerAlbum = String(track.album || '');
    audio.dataset.playerCover = String(track.cover || '');
    audio.dataset.playerDetail = String(track.detail || '');
    const title = host.querySelector('[data-listening-title]');
    title.textContent = title.title = audio.dataset.playerTitle;
    const cover = host.querySelector('img');
    cover.hidden = !audio.dataset.playerCover;
    if (cover.hidden) cover.removeAttribute('src');
    else cover.src = audio.dataset.playerCover;
    syncListeningRow(host, audio);
    host.hidden = false;
    if (atEnd && (!thread.dataset.view || thread.dataset.view === 'chat')) thread.scrollTop = thread.scrollHeight;
  }
  async function refreshRecentPlayerHistory(){
    if (window.VP3PageLeavingV1?.()) return;
    if(!activityPlayerAllowed()){
      activityPlayerHistory=[];
      const privateHost=document.getElementById('chatListeningContinuation');
      if(privateHost)renderListeningContinuation(privateHost,null);
      return;
    }
    const section=document.getElementById('playerRecent'),grid=section?.querySelector('.chat-player-recent-grid'),host=listeningHost();
    if((!grid&&!host)||!cfg.libraryEndpoint||document.hidden)return;
    if(recentHistoryBusy){recentHistoryQueued=true;return;}
    recentHistoryBusy=true;const revision=recentHistoryRevision,controller=new AbortController(),timeout=setTimeout(()=>controller.abort(),10000);recentHistoryController=controller;
    try{
      const data=await libraryApi('recent_history',{},controller.signal);
      if(revision!==recentHistoryRevision||!activityPlayerAllowed())return;
      const sameOwner = Number(data.user_id) === Number(cfg.userId);
      const rows = sameOwner && Array.isArray(data.tracks) ? data.tracks : [];
      activityPlayerHistory=rows;
      rows.forEach(track=>{const id=Number(track.id)||0;if(id>0)tracks[id]={...tracks[id],...track};});
      const playing = host?.querySelector('audio');
      const currentTrack = playing && !playing.paused && !playing.ended
        ? rows.find(track => Number(track.id) === Number(playing.dataset.trackId))
        : null;
      if(!sameOwner){mediaResumeFallback=null;stopMediaQueue();}
      const offeredTrack=mediaResumeFallback?.audio===playing&&activityPlayerAllowed()
        &&mediaResumeFallback.conversationId===window.STONEFELLOW_CHAT_CONTINUITY?.conversationId?.()
        ?mediaResumeFallback.track:null;
      // The explicit action owns the pending seek. A recent-history refresh
      // can finish before loadedmetadata and must not replace Play0 with a
      // different saved position for the same song.
      renderListeningContinuation(host, offeredTrack || currentTrack || rows[0]);
      if(!grid?.isConnected||(sameOwner&&recentHistoryPlaying(grid)))return;
      if (!sameOwner) grid.querySelectorAll('audio').forEach(audio => window.dispatchEvent(new CustomEvent('vp3:audio-player-removed', {detail:audio})));
      grid.innerHTML=rows.map(track=>{
        const id=Number(track.id)||0,resume=Math.max(0,Number(track.last_position_seconds)||0),date=new Date(track.last_played_at);
        const when=Number.isNaN(date.getTime())?'Recently':date.toLocaleString(undefined,{month:'short',day:'numeric',hour:'numeric',minute:'2-digit'});
        return `<article class="chat-player-recent-card" data-player-search-text="${escapeHtml((track.title||'')+' '+(track.album||''))}">
          <img loading="lazy" decoding="async" src="${escapeHtml(track.cover||'')}" alt="">
          <div><span>Last played ${escapeHtml(when)}</span><strong>${escapeHtml(track.title||'')}</strong><small>${escapeHtml(track.album||'')}</small></div>
          <button type="button" data-resume-track="${id}" data-resume-position="${resume}">${resume>5?'Continue':'Play'}</button>
          <audio class="chat-audio-player" preload="none" data-track-id="${id}" data-player-title="${escapeHtml(track.title||'')}" data-player-album="${escapeHtml(track.album||'')}" data-player-cover="${escapeHtml(track.cover||'')}" data-player-detail="${escapeHtml(track.detail||'')}" src="${escapeHtml(track.audio||'')}"></audio>
        </article>`;
      }).join('')||'<div class="chat-canvas-empty compact">Start listening and your recent tracks will appear here.</div>';
      const count=section.querySelector('header>small');if(count)count.textContent=rows.length+' recent';
      window.dispatchEvent(new CustomEvent('vp3:audio-players-added',{detail:grid}));
    }catch(error){
      const accessLost = [401, 403, 419].includes(error.status);
      if(accessLost){activityPlayerHistory=[];mediaResumeFallback=null;stopMediaQueue();}
      if(revision===recentHistoryRevision&&grid?.isConnected&&(accessLost||!recentHistoryPlaying(grid))){
        if (accessLost) grid.querySelectorAll('audio').forEach(audio => window.dispatchEvent(new CustomEvent('vp3:audio-player-removed', {detail:audio})));
        grid.textContent='Playback history could not be loaded. It will retry automatically.';
        const count=section.querySelector('header>small');if(count)count.textContent='Unavailable';
      }
      if (revision === recentHistoryRevision && (accessLost || !recentHistoryPlaying(host))) renderListeningContinuation(host, null);
    }finally{clearTimeout(timeout);if(recentHistoryController===controller)recentHistoryController=null;recentHistoryBusy=false;if(recentHistoryQueued){recentHistoryQueued=false;scheduleRecentPlayerHistory();}}
  }
  function scheduleRecentPlayerHistory(){clearTimeout(recentHistoryTimer);recentHistoryTimer=setTimeout(()=>void refreshRecentPlayerHistory(),350);}
  window.addEventListener('vp3:playback-history-changed',scheduleRecentPlayerHistory);
  function resetActivityPlayer(){
    recentHistoryRevision++;
    mediaActionRevision++;
    if(mediaResumeFallback&&(!activityPlayerAllowed()||mediaResumeFallback.conversationId!==window.STONEFELLOW_CHAT_CONTINUITY?.conversationId?.())){
      const host=document.getElementById('chatListeningContinuation');
      if(host?.contains(mediaResumeFallback.audio))renderListeningContinuation(host,null);
      mediaResumeFallback=null;
    }
    activityPlayerHistory=[];
    recentHistoryQueued=false;
    recentHistoryController?.abort();
    if(mediaQueue&&(!activityPlayerAllowed()||mediaQueue.conversationId!==window.STONEFELLOW_CHAT_CONTINUITY?.conversationId?.())){
      stopMediaQueue();
    }
    const host=document.getElementById('chatListeningContinuation');
    if(host&&!activityPlayerAllowed())renderListeningContinuation(host,null);
    if(activityPlayerAllowed())scheduleRecentPlayerHistory();
  }
  window.addEventListener('vp3:participant-selection-changed',resetActivityPlayer);
  window.addEventListener('vp3:participant-task-context',event=>{
    activityPlayerParticipant=Number(event.detail?.participant_id)||0;
    resetActivityPlayer();
  });
  window.addEventListener('vp3:chat-context-ready',resetActivityPlayer);
  window.addEventListener('vp3:chat-canvas-view-changed',scheduleRecentPlayerHistory);
  window.addEventListener('focus',scheduleRecentPlayerHistory);
  document.addEventListener('visibilitychange',()=>{if(!document.hidden)scheduleRecentPlayerHistory();});
  document.addEventListener('pause',event=>{if(event.target.matches?.('.chat-audio-player'))scheduleRecentPlayerHistory();},true);
  let recentHistoryPoll=setInterval(()=>void refreshRecentPlayerHistory(),30000);
  window.addEventListener('pageshow',()=>{if(!recentHistoryPoll)recentHistoryPoll=setInterval(()=>void refreshRecentPlayerHistory(),30000);scheduleRecentPlayerHistory();});
  window.addEventListener('pagehide',()=>{
    mediaActionRevision++;
    mediaResumeFallback=null;
    stopMediaQueue();
    recentHistoryRevision++;
    activityPlayerHistory=[];
    recentHistoryQueued=false;
    recentHistoryController?.abort();
    clearInterval(recentHistoryPoll);
    recentHistoryPoll=0;
    const host = document.getElementById('chatListeningContinuation');
    if (host) renderListeningContinuation(host, null);
    clearTimeout(recentHistoryTimer);
  });
  scheduleRecentPlayerHistory();

  async function toggleTrackFavorite(
    trackId
  ) {
    const response = await fetch(
      cfg.favoriteEndpoint,
      {
        method:'POST',
        headers:{
          'Content-Type':
            'application/json',
          'Accept':
            'application/json'
        },
        credentials:'same-origin',
        body:JSON.stringify({
          action:'toggle',
          track_id:Number(trackId),
          csrf_token:cfg.csrf
        })
      }
    );

    const data =
      await response.json().catch(
        () => ({
          ok:false,
          error:
            'Favorite request failed.'
        })
      );

    if (
      !response.ok ||
      !data.ok
    ) {
      throw new Error(
        data.error ||
        'Favorite request failed.'
      );
    }

    const track =
      tracks[
        Number(trackId)
      ];

    if (track) {
      track.favorite =
        !!data.favorite;
    }

    document.querySelectorAll(
      `[data-favorite-track="${Number(trackId)}"]`
    ).forEach(button => {
      button.classList.toggle(
        'active',
        !!data.favorite
      );
      button.setAttribute(
        'aria-pressed',
        data.favorite
          ? 'true'
          : 'false'
      );
      button.textContent =
        data.favorite
          ? '♥'
          : '♡';
    });

    document.querySelectorAll(
      `[data-favorite-card-track="${Number(trackId)}"]`
    ).forEach(card => {
      card.hidden =
        !data.favorite;
    });

    const favoriteCards = [
      ...document.querySelectorAll(
        '[data-favorite-card-track]'
      )
    ];
    const visibleCount =
      favoriteCards.filter(
        card => !card.hidden
      ).length;

    const countLabel =
      document.getElementById(
        'chatFavoriteCount'
      );
    const emptyLabel =
      document.getElementById(
        'chatFavoritesEmpty'
      );

    if (countLabel) {
      countLabel.textContent =
        `${visibleCount} saved`;
    }

    if (emptyLabel) {
      emptyLabel.hidden =
        visibleCount > 0;
    }

    syncSavedSongsView(
      trackId,
      !!data.favorite
    );

    return data;
  }

  function audioForTrack(
    trackId
  ) {
    const managed = mediaQueue?.audios.get(Number(trackId));
    if (managed?.isConnected) return managed;
    const candidates = [
      ...document.querySelectorAll(
        `.chat-audio-player[data-track-id="${Number(trackId)}"]`
      )
    ];

    return (
      candidates.find(audio =>
        !audio.closest('[hidden]')
      ) ||
      candidates[0] ||
      null
    );
  }

  function playTrack(
    trackId,
    position = null,
    fromQueue = false,
    preferredAudio = null
  ) {
    const audio =
      preferredAudio || audioForTrack(trackId);

    if (!audio) {
      return;
    }

    if (
      position !== null &&
      Number(position) > 0
    ) {
      const applyPosition = () => {
        try {
          const duration =
            Number(audio.duration || 0);

          audio.currentTime =
            duration > 0
              ? Math.min(
                  Number(position),
                  Math.max(
                    0,
                    duration - .25
                  )
                )
              : Number(position);
        } catch (error) {}
      };

      if (audio.readyState >= 1) {
        applyPosition();
      } else {
        audio.addEventListener(
          'loadedmetadata',
          applyPosition,
          {once:true}
        );
      }
    }

    if (fromQueue) {
      queueActive = true;
      queueIndex =
        queue.indexOf(
          Number(trackId)
        );
    }

    return audio.play().then(() => true,() => false);
  }

  Object.assign(window.STONEFELLOW_CHAT_CONTINUITY||{}, {
    applyMediaPlayback,
    playActivityTrack(trackId){
      const id=Number(trackId);
      if(!activityPlayerAllowed()||!Number.isSafeInteger(id)||id<1)return false;
      const track=activityPlayerHistory.find(row=>Number(row.id)===id);
      if(!track)return false;
      const host=listeningHost();
      renderListeningContinuation(host,track);
      const audio=host?.querySelector('audio');
      if(!audio)return false;
      const position=audio.currentTime>0?null:Number(track.last_position_seconds)||0;
      return playTrack(id,position,false,audio);
    },
    reviewActivityTrack(trackId){
      const id=Number(trackId);
      if(!activityPlayerAllowed()||!Number.isSafeInteger(id)||id<1||!playerDrawer
        ||!activityPlayerHistory.some(row=>Number(row.id)===id))return false;
      openTrackInfo(id);
      return true;
    }
  });

  function stopMediaQueue(){
    if(!mediaQueue)return;
    const previous=mediaQueue;
    mediaQueue=null;
    for(const audio of previous.audios.values()){
      window.dispatchEvent(new CustomEvent('vp3:audio-player-removed',{detail:audio}));
    }
    previous.host.remove();
    queue=previous.queue;
    queueIndex=previous.index;
    queueActive=previous.active;
    renderQueue();
  }

  function mountMediaQueue(rows,cid){
    stopMediaQueue();
    const host=document.createElement('div');
    host.setAttribute('data-player-queue','');
    const audios=new Map();
    for(const track of rows){
      tracks[track.id]={...tracks[track.id],...track};
      const audio=document.createElement('audio');
      audio.className='chat-audio-player';
      audio.preload='none';
      audio.src=track.audio;
      audio.dataset.mediaQueueAudio='';
      audio.dataset.trackId=String(track.id);
      audio.dataset.playerTitle=track.title;
      audio.dataset.playerAlbum=track.album;
      audio.dataset.playerCover=track.cover;
      audio.dataset.playerDetail=track.detail;
      audios.set(track.id,audio);
      host.append(audio);
    }
    document.body.append(host);
    mediaQueue={host,audios,conversationId:cid,queue:[...queue],index:queueIndex,active:queueActive};
    window.dispatchEvent(new CustomEvent('vp3:audio-players-added',{detail:host}));
    setQueue(rows.map(row=>row.id));
  }

  function mediaTrackFromPlayer(row){
    if(!Number.isSafeInteger(row?.id)||row.id<1||typeof row.title!=='string'||!row.title.trim())return null;
    const safe=value=>{
      if(typeof value!=='string'||!value)return '';
      try{
        const url=new URL(value,location.href);
        return /^https?:$/.test(url.protocol)&&url.origin===location.origin&&!url.username&&!url.password?url.href:'';
      }catch{return '';}
    };
    const audio=safe(row.audio);
    return audio?{id:row.id,title:row.title,album:typeof row.album==='string'?row.album:'',
      audio,cover:safe(row.cover),detail:safe(row.detail)}:null;
  }

  async function applyMediaPlayback(action,reply,options={}){
    const validScope=()=>activityPlayerAllowed()&&document.visibilityState==='visible'
      &&Number(window.STONEFELLOW_CHAT_CONTINUITY?.conversationId?.())===action.conversation_id
      &&activityPlayerOwner===action.owner_user_id&&activityPlayerAgent===action.agent_id
      &&(options.musicChat!==true||typeof options.current==='function'&&options.current());
    if(action?.type!=='media_playback'||!validScope()||!Number.isSafeInteger(action.expires_at)
      ||action.expires_at*1000<Date.now()||!/^[a-f0-9]{64}$/.test(action.proof||'')||!cfg.libraryEndpoint)return false;
    const generation=++mediaActionRevision;
    const replyId=Number(reply?.dataset?.chatMessageId);
    const currentReply=()=>reply?.isConnected?reply:Number.isSafeInteger(replyId)&&replyId>0
      ?document.getElementById('chatThread')?.querySelector('[data-chat-message-role="assistant"][data-chat-message-id="'+replyId
        +'"][data-chat-conversation-id="'+action.conversation_id+'"]'):null;
    const current=()=>generation===mediaActionRevision&&validScope()&&currentReply();
    const fallback=message=>{
      if(!current())return;
      const line=document.createElement('p');
      line.setAttribute('role','status');
      line.textContent=message;
      const row=currentReply();
      (row.querySelector('.message-body')||row).append(line);
    };
    try{
      const result=await libraryApi('playback_action',{media_playback:action});
      if(!current()||result.operation!==action.operation||result.owner_user_id!==action.owner_user_id
        ||result.conversation_id!==action.conversation_id||result.agent_id!==action.agent_id)return false;
      if(result.operation==='dj_stop'){
        stopMediaQueue();
        return true;
      }
      const rows=Array.isArray(result.tracks)&&result.tracks.length<=8?result.tracks.map(mediaTrackFromPlayer):[];
      if(!rows.length||rows.some(row=>row===null))return false;
      if(result.operation==='resume'||result.operation==='play'){
        const track=rows[0],position=result.operation==='resume'?result.position_seconds:0;
        if(rows.length!==1||track.id!==action.track_id||typeof position!=='number'||!Number.isFinite(position)
          ||position<0||(result.operation==='resume'&&position!==action.position_seconds))return false;
        stopMediaQueue();
        const activeReply=currentReply();
        const inlineReply=options.musicChat===true && activeReply?.matches('[data-chat-message-role="assistant"]');
        const host=listeningHost(inlineReply?(activeReply.querySelector('.message-body')||activeReply):null);
        const fromOffer=Number.isSafeInteger(action.offer_message_id)&&action.offer_message_id>0;
        renderListeningContinuation(host,{...track,last_position_seconds:position},fromOffer||options.musicChat===true);
        const audio=host?.querySelector('audio');
        if(!audio)return false;
        if(options.musicChat===true&&typeof options.onReady==='function')options.onReady(audio,{
          stop:()=>window.VP3MusicListeningV1?.attach(audio)?.stop()
        });
        if(fromOffer||typeof action.history_ref==='string'&&action.history_ref.length>0)
          window.dispatchEvent(new CustomEvent('vp3:media-offer-audio-ready',{detail:{audio,action}}));
        audio.dataset.mediaSinglePlay='';
        const selected={audio,track:{...track,last_position_seconds:position},conversationId:action.conversation_id};
        mediaResumeFallback=selected;
        audio.addEventListener('ended',()=>{
          if(mediaResumeFallback===selected)mediaResumeFallback=null;
        },{once:true});
        if(position===0&&audio.readyState>=1){
          try{audio.currentTime=0;}catch{}
        }
        const started=await playTrack(track.id,position,false,audio);
        if(!started){
          if(options.musicChat===true)options.onState?.('blocked');
          else fallback('Use the Play control to start this track.');
        }else if(options.musicChat===true&&!audio.paused&&audio.readyState>=3)options.onState?.('playing');
        return true;
      }
      if(!['dj_start','playlist'].includes(result.operation)||!Array.isArray(action.queue)
        ||rows.length!==action.queue.length||rows.some((row,index)=>row.id!==action.queue[index].track_id))return false;
      mediaResumeFallback=null;
      mountMediaQueue(rows,action.conversation_id);
      if(result.operation==='playlist'){
        openQueue();
        return true;
      }
      if(!await playTrack(rows[0].id,null,true)){
        openQueue();
        fallback('Use Play on the first track to start the DJ queue.');
      }
      return true;
    }catch{
      fallback('The Player couldn’t open that selection. Ask the Agent to check again.');
      return false;
    }
  }

  function setQueue(
    ids,
    playFirst = false
  ) {
    queue = [
      ...new Set(
        ids
          .map(Number)
          .filter(id =>
            id > 0 &&
            tracks[id]
          )
      )
    ];
    queueIndex = -1;
    queueActive =
      queue.length > 0;
    saveQueue();
    renderQueue();

    if (
      playFirst &&
      queue.length
    ) {
      queueIndex = 0;
      playTrack(
        queue[0],
        null,
        true
      );
    }
  }

  function addQueue(
    trackId
  ) {
    const id =
      Number(trackId);

    if (
      !id ||
      !tracks[id]
    ) {
      return;
    }

    if (!queue.includes(id)) {
      queue.push(id);
      saveQueue();
    }

    queueActive = true;
    renderQueue();
  }

  function playNext(
    trackId
  ) {
    const id =
      Number(trackId);

    if (
      !id ||
      !tracks[id]
    ) {
      return;
    }

    const active =
      document.querySelector(
        '.chat-audio-player:not([data-queue-ignore])'
      );

    let insertAt =
      queueIndex >= 0
        ? queueIndex + 1
        : 0;

    queue = queue.filter(
      queuedId =>
        queuedId !== id
    );

    queue.splice(
      Math.min(
        insertAt,
        queue.length
      ),
      0,
      id
    );

    queueActive = true;
    saveQueue();
    renderQueue();
  }

  function queueOffset(
    delta
  ) {
    if (
      !queueActive ||
      !queue.length
    ) {
      return false;
    }

    const currentAudio =
      document.querySelector(
        '.chat-audio-player[data-v76-current="1"]'
      );
    if(mediaQueue&&currentAudio&&!mediaQueue.host.contains(currentAudio))return false;

    if (currentAudio) {
      const currentId =
        Number(
          currentAudio.dataset
            .trackId ||
          0
        );

      const found =
        queue.indexOf(
          currentId
        );

      if (found >= 0) {
        queueIndex =
          found;
      }
    }

    const baseIndex =
      queueIndex >= 0
        ? queueIndex
        : (
            delta > 0
              ? -1
              : 0
          );

    const nextIndex =
      Math.max(
        0,
        Math.min(
          queue.length - 1,
          baseIndex + delta
        )
      );

    queueIndex =
      nextIndex;

    playTrack(
      queue[nextIndex],
      null,
      true
    );
    renderQueue();
    return true;
  }

  // The desktop Player owns this queue and its playing track. Phone edits use the same order and storage.
  window.VP3PlayerRemoteQueue = (audio,position) => {
    const current=Number(audio.dataset.trackId);
    if(!tracks[current] || mediaQueue || audio.hasAttribute('data-connected-site-playback') ||
       audio.hasAttribute('data-listening-resume-audio') || window.VP3ParticipantContinuity?.selectedContext?.())return null;
    const listed=queueActive && queue.length>0;
    const fallback=position.queue.slice(position.index+1).map(row=>Number(row.dataset.trackId)).filter(id=>tracks[id]);
    const upcoming=listed?queue.slice(queue.indexOf(current)+1):fallback;
    return {
      titles:upcoming.map(id=>tracks[id].title),
      advance(){if(upcoming.length)return playTrack(upcoming[0],null,Boolean(listed));},
      edit(id,command){
        if(!tracks[id] || !audioForTrack(id))return 'This track is unavailable on the desktop. Refresh its music catalog.';
        if(id===current)return 'That track is already playing.';
        const existing=queueActive&&queue.length?queue:[current,...fallback];
        const index=existing.indexOf(current);
        const played=index>=0?existing.slice(0,index):[];
        const remaining=(index>=0?existing.slice(index+1):existing).filter(track=>track!==id);
        if(command==='queue_next')remaining.unshift(id);else remaining.push(id);
        queue=[...played.filter(track=>track!==id),current,...remaining];
        queueIndex=queue.indexOf(current);queueActive=true;saveQueue();renderQueue();
        return (command==='queue_next'?'Playing next: ':'Added to end: ')+tracks[id].title;
      }
    };
  };

  function queueMove(
    index,
    delta
  ) {
    const target =
      index + delta;

    if (
      index < 0 ||
      target < 0 ||
      index >= queue.length ||
      target >= queue.length
    ) {
      return;
    }

    const [id] =
      queue.splice(index,1);
    queue.splice(
      target,
      0,
      id
    );

    if (queueIndex === index) {
      queueIndex = target;
    } else if (
      queueIndex === target
    ) {
      queueIndex = index;
    }

    saveQueue();
    renderQueue();
  }

  function renderQueue() {
    if (!queueList) {
      return;
    }

    if (!queue.length) {
      queueList.innerHTML =
        '<div class="chat-drawer-empty">Your queue is empty. Use ••• on a track to add music.</div>';
      return;
    }

    queueList.innerHTML =
      queue.map(
        (trackId,index) => {
          const track =
            tracks[trackId];

          if (!track) {
            return '';
          }

          return `
            <article
              class="chat-queue-row ${
                index === queueIndex
                  ? 'active'
                  : ''
              }"
              draggable="true"
              data-queue-index="${index}"
            >
              <img
                src="${escapeHtml(track.cover)}"
                alt=""
              >
              <div>
                <strong>${escapeHtml(track.title)}</strong>
                <span>${escapeHtml(track.album)}</span>
              </div>
              <button
                type="button"
                data-queue-play="${index}"
                aria-label="Play"
              >▶</button>
              <button
                type="button"
                data-queue-up="${index}"
                aria-label="Move up"
              >↑</button>
              <button
                type="button"
                data-queue-down="${index}"
                aria-label="Move down"
              >↓</button>
              <button
                type="button"
                data-queue-remove="${index}"
                aria-label="Remove"
              >×</button>
            </article>
          `;
        }
      ).join('');
  }

  function openQueue() {
    if (!queueDrawer) {
      return;
    }

    renderQueue();
    queueDrawer.hidden = false;
    document.body.classList.add(
      'chat-player-overlay-open'
    );
  }

  function closeQueue() {
    if (!queueDrawer) {
      return;
    }

    queueDrawer.hidden = true;
    document.body.classList.remove(
      'chat-player-overlay-open'
    );
  }

  function openPlayerDrawer(
    kicker,
    title,
    html,
    mode = ''
  ) {
    if (
      !playerDrawer ||
      !playerDrawerBody
    ) {
      return;
    }

    playerDrawerKicker.textContent =
      kicker;
    playerDrawerTitle.textContent =
      title;
    playerDrawer.dataset.mode =
      mode;
    delete playerDrawer.dataset
      .activeLyricIndex;
    playerDrawerBody.innerHTML =
      html;
    playerDrawer.hidden = false;

    document.body.classList.add(
      'chat-player-overlay-open'
    );
  }

  function closePlayerDrawer() {
    if (!playerDrawer) {
      return;
    }

    playerDrawer.hidden = true;
    delete playerDrawer.dataset.mode;
    delete playerDrawer.dataset.trackId;
    delete playerDrawer.dataset
      .activeLyricIndex;
    playerDrawerBody.innerHTML = '';

    document.body.classList.remove(
      'chat-player-overlay-open'
    );
  }

  function merchForTrack(
    trackId
  ) {
    const track =
      tracks[
        Number(trackId)
      ];

    if (!track) {
      return [];
    }

    return Object.values(
      merch
    ).filter(item =>
      Number(item.track_id) ===
        Number(trackId) ||
      (
        Number(item.album_id) > 0 &&
        Number(item.album_id) ===
          Number(track.album_id)
      )
    );
  }

  function merchHtml(
    items
  ) {
    if (!items.length) {
      return '';
    }

    return `
      <section class="chat-drawer-merch">
        <h3>Related Merch</h3>
        <div>
          ${items.map(item => `
            <article>
              ${
                item.image
                  ? `<img src="${escapeHtml(item.image)}" alt="">`
                  : ''
              }
              <div>
                <strong>${escapeHtml(item.title)}</strong>
                <span>$${escapeHtml(item.price)}</span>
                ${
                  item.product_url
                    ? `<a href="${escapeHtml(item.product_url)}" target="_blank" rel="noopener noreferrer">View ↗</a>`
                    : ''
                }
              </div>
            </article>
          `).join('')}
        </div>
      </section>
    `;
  }

  function relatedTracksForTrack(
    trackId,
    limit = 4
  ) {
    const track = tracks[Number(trackId)];

    if (!track) return [];

    return Object.values(tracks)
      .filter(candidate => Number(candidate.id) !== Number(track.id))
      .map(candidate => {
        let score = 0;

        if (
          Number(track.album_id) > 0 &&
          Number(candidate.album_id) === Number(track.album_id)
        ) score += 8;

        if (
          track.genre && candidate.genre &&
          String(track.genre).toLowerCase() === String(candidate.genre).toLowerCase()
        ) score += 4;

        if (
          track.mood && candidate.mood &&
          String(track.mood).toLowerCase() === String(candidate.mood).toLowerCase()
        ) score += 3;

        if (
          track.energy && candidate.energy &&
          String(track.energy) === String(candidate.energy)
        ) score += 1;

        return {track:candidate,score};
      })
      .filter(item => item.score > 0)
      .sort((a,b) => b.score - a.score || Number(b.track.id) - Number(a.track.id))
      .slice(0, limit)
      .map(item => item.track);
  }

  function relatedTracksHtml(trackId) {
    const related = relatedTracksForTrack(trackId, 4);

    if (!related.length) return '';

    return `
      <section class="chat-drawer-track-list chat-related-tracks">
        <h3>Related Tracks</h3>
        ${related.map((track,index) => `
          <article class="chat-drawer-track-row">
            <span>${index + 1}</span>
            <img loading="lazy" decoding="async" src="${escapeHtml(track.cover)}" alt="">
            <div>
              <strong>${escapeHtml(track.title)}</strong>
              <small>${escapeHtml(track.album || 'Stonefellow')}</small>
            </div>
            <button type="button" data-drawer-play="${Number(track.id)}">▶</button>
            <button type="button" data-drawer-track-more="${Number(track.id)}">•••</button>
          </article>
        `).join('')}
      </section>
    `;
  }

  function openTrackInfo(
    trackId
  ) {
    const track =
      tracks[
        Number(trackId)
      ];

    if (!track) {
      return;
    }

    const meta = [
      track.genre,
      track.mood,
      track.energy
        ? `${track.energy} energy`
        : '',
      Number(track.tempo_bpm) > 0
        ? `${track.tempo_bpm} BPM`
        : '',
      track.duration
    ].filter(Boolean);

    const albumButton =
      Number(track.album_id) > 0
        ? `
          <button
            type="button"
            data-album-open="${Number(track.album_id)}"
          >View Album</button>
        `
        : '';

    openPlayerDrawer(
      'Track',
      track.title,
      `
        <article class="chat-track-detail">
          <img
            class="chat-track-detail-cover"
            src="${escapeHtml(track.cover)}"
            alt=""
          >
          <div class="chat-track-detail-copy">
            <span>${escapeHtml(track.album)}</span>
            <h3>${escapeHtml(track.title)}</h3>
            ${
              meta.length
                ? `<p class="chat-track-detail-meta">${escapeHtml(meta.join(' · '))}</p>`
                : ''
            }
            ${
              track.description
                ? `<p>${escapeHtml(track.description)}</p>`
                : ''
            }
            ${
              String(track.credits || '').trim()
                ? `<div class="chat-track-credits"><span>Credits</span><p>${escapeHtml(track.credits).replaceAll('\n','<br>')}</p></div>`
                : ''
            }
            <div class="chat-drawer-actions">
              <button type="button" data-drawer-play="${Number(track.id)}">▶ Play</button>
              <button type="button" data-drawer-playlist="${Number(track.id)}">Add to Playlist</button>
              <button type="button" data-drawer-lyrics="${Number(track.id)}">Lyrics</button>
              ${albumButton}
              ${
                track.studio
                  ? `<a class="desktop-studio-only" href="${escapeHtml(track.studio)}">Stem Studio</a>`
                  : ''
              }
            </div>
          </div>
        </article>
        ${relatedTracksHtml(track.id)}
        ${merchHtml(
          merchForTrack(
            track.id
          )
        )}
      `,
      'track'
    );
  }

  function openLyrics(
    trackId
  ) {
    const track =
      tracks[
        Number(trackId)
      ];

    if (!track) {
      return;
    }

    const rawLines =
      String(
        track.lyrics || ''
      )
        .split(/\r?\n/)
        .map(line => line.trim())
        .filter(Boolean);

    const lines =
      rawLines.map(
        line => {
          const match =
            line.match(
              /^\[(\d{1,2}):(\d{2})(?:\.(\d{1,3}))?\]\s*(.*)$/
            );

          if (!match) {
            return {
              text:line,
              time:null
            };
          }

          const fraction =
            match[3]
              ? Number(
                  `0.${match[3]}`
                )
              : 0;

          return {
            text:
              match[4] ||
              line,
            time:
              Number(match[1]) * 60 +
              Number(match[2]) +
              fraction
          };
        }
      );

    const hasTimedLyrics =
      lines.some(
        line =>
          Number.isFinite(
            line.time
          )
      );

    playerDrawer.dataset.trackId =
      String(track.id);

    openPlayerDrawer(
      'Lyrics',
      track.title,
      lines.length
        ? `
          <div
            class="chat-lyrics"
            data-lyrics-track="${Number(track.id)}"
            data-timed-lyrics="${hasTimedLyrics ? '1' : '0'}"
          >
            ${lines.map(
              (line,index) => `
                <p
                  class="chat-lyrics-line"
                  data-lyric-index="${index}"
                  ${
                    Number.isFinite(
                      line.time
                    )
                      ? `data-lyric-time="${line.time}"`
                      : ''
                  }
                >${escapeHtml(line.text)}</p>
              `
            ).join('')}
          </div>
          <p class="chat-lyrics-note">
            ${
              hasTimedLyrics
                ? 'Timestamped lyrics follow exact playback time.'
                : 'Untimed lyrics follow playback proportionally. Add [mm:ss.xx] timestamps for exact line sync.'
            }
          </p>
        `
        : '<div class="chat-drawer-empty">Lyrics have not been added for this track yet.</div>',
      'lyrics'
    );

    playerDrawer.dataset.trackId =
      String(track.id);
  }

  function updateLyricFollow(
    audio
  ) {
    if (
      !playerDrawer ||
      playerDrawer.hidden ||
      playerDrawer.dataset.mode !==
        'lyrics'
    ) {
      return;
    }

    const trackId =
      Number(
        playerDrawer.dataset.trackId ||
        0
      );

    if (
      trackId < 1 ||
      Number(audio.dataset.trackId) !==
        trackId
    ) {
      return;
    }

    const lines = [
      ...playerDrawer.querySelectorAll(
        '.chat-lyrics-line'
      )
    ];

    if (!lines.length) {
      return;
    }

    const duration =
      Number(audio.duration || 0);
    const current =
      Number(audio.currentTime || 0);

    const timed =
      lines.some(
        line =>
          Number.isFinite(
            Number(
              line.dataset
                .lyricTime
            )
          )
      );

    let index = 0;

    if (timed) {
      for (
        let lineIndex = 0;
        lineIndex < lines.length;
        lineIndex += 1
      ) {
        const lineTime =
          Number(
            lines[lineIndex]
              .dataset
              .lyricTime
          );

        if (
          Number.isFinite(lineTime) &&
          lineTime <= current
        ) {
          index =
            lineIndex;
        }
      }
    } else if (duration > 0) {
      index =
        Math.min(
          lines.length - 1,
          Math.floor(
            current /
            duration *
            lines.length
          )
        );
    }

    const activeLine =
      lines[index];
    const priorIndex =
      Number(
        playerDrawer.dataset
          .activeLyricIndex ??
        -1
      );

    lines.forEach(
      (line,lineIndex) => {
        line.classList.toggle(
          'active',
          lineIndex === index
        );
      }
    );

    if (
      activeLine &&
      priorIndex !== index
    ) {
      playerDrawer.dataset
        .activeLyricIndex =
          String(index);

      activeLine.scrollIntoView({
        block:'center',
        behavior:'smooth'
      });
    }
  }

  function albumMerch(
    albumId
  ) {
    const album =
      albums[
        Number(albumId)
      ];

    if (!album) {
      return [];
    }

    const trackIds =
      new Set(
        (album.track_ids || [])
          .map(Number)
      );

    return Object.values(
      merch
    ).filter(item =>
      Number(item.album_id) ===
        Number(albumId) ||
      trackIds.has(
        Number(item.track_id)
      )
    );
  }

  function openAlbum(
    albumId
  ) {
    const album =
      albums[
        Number(albumId)
      ];

    if (!album) {
      return;
    }

    const trackRows =
      (album.track_ids || [])
        .map(id =>
          tracks[
            Number(id)
          ]
        )
        .filter(Boolean)
        .map(
          (track,index) => `
            <article class="chat-drawer-track-row">
              <span>${index + 1}</span>
              <img loading="lazy" decoding="async" src="${escapeHtml(track.cover)}" alt="">
              <div>
                <strong>${escapeHtml(track.title)}</strong>
                <small>${escapeHtml(track.duration || '')}</small>
              </div>
              <button type="button" data-drawer-play="${Number(track.id)}">▶</button>
              <button type="button" data-drawer-track-more="${Number(track.id)}">•••</button>
            </article>
          `
        ).join('');

    openPlayerDrawer(
      'Album',
      album.title,
      `
        <article class="chat-album-detail">
          ${
            album.cover
              ? `<img class="chat-album-detail-cover" src="${escapeHtml(album.cover)}" alt="">`
              : '<div class="chat-album-detail-cover placeholder">A</div>'
          }
          <div>
            <span>${
              album.release_date
                ? escapeHtml(album.release_date)
                : 'Stonefellow'
            }</span>
            <h3>${escapeHtml(album.title)}</h3>
            ${
              album.description
                ? `<p>${escapeHtml(album.description)}</p>`
                : ''
            }
            <div class="chat-drawer-actions">
              <button type="button" data-play-album="${Number(album.id)}">▶ Play Album</button>
              <button
                type="button"
                data-album-favorite="${Number(album.id)}"
                class="${album.favorite ? 'active' : ''}"
              >${album.favorite ? '♥ Favorite' : '♡ Favorite'}</button>
              <button type="button" data-album-playlist="${Number(album.id)}">Add Album to Playlist</button>
            </div>
          </div>
        </article>
        <section class="chat-drawer-track-list">
          <h3>Tracks</h3>
          ${
            trackRows ||
            '<div class="chat-drawer-empty">No tracks are assigned to this album.</div>'
          }
        </section>
        ${merchHtml(
          albumMerch(
            album.id
          )
        )}
      `,
      'album'
    );
  }

  function ownedPlaylists() {
    return Object.values(
      playlists
    ).filter(
      playlist =>
        !!playlist.owned
    );
  }

  function openPlaylistPicker(
    trackIds
  ) {
    const owned =
      ownedPlaylists();

    openPlayerDrawer(
      'Playlist',
      'Add to Playlist',
      owned.length
        ? `
          <div class="chat-playlist-picker">
            ${owned.map(
              playlist => `
                <button
                  type="button"
                  data-picker-playlist="${Number(playlist.id)}"
                  data-picker-tracks="${escapeHtml(
                    trackIds
                      .map(Number)
                      .join(',')
                  )}"
                >
                  <strong>${escapeHtml(playlist.title)}</strong>
                  <span>${(playlist.track_ids || []).length} tracks</span>
                </button>
              `
            ).join('')}
          </div>
        `
        : `
          <div class="chat-drawer-empty">
            Create a playlist first, then add tracks here.
          </div>
          <button
            type="button"
            data-chat-create-type="playlist"
            class="chat-drawer-create-playlist"
          >+ Create Playlist</button>
        `,
      'playlist-picker'
    );
  }

  function playlistTrackRows(
    playlist
  ) {
    const selected =
      new Set(
        (playlist.track_ids || [])
          .map(Number)
      );

    const selectedTracks =
      (playlist.track_ids || [])
        .map(id =>
          tracks[
            Number(id)
          ]
        )
        .filter(Boolean);

    const available =
      Object.values(
        tracks
      ).filter(
        track =>
          !selected.has(
            Number(track.id)
          )
      );

    return `
      <div class="chat-playlist-selected" data-playlist-selected>
        ${selectedTracks.map(
          (track,index) => `
            <article
              class="chat-playlist-editor-track selected"
              draggable="true"
              data-playlist-track="${Number(track.id)}"
              data-playlist-order="${index}"
            >
              <span class="drag">⋮⋮</span>
              <img loading="lazy" decoding="async" src="${escapeHtml(track.cover)}" alt="">
              <div>
                <strong>${escapeHtml(track.title)}</strong>
                <small>${escapeHtml(track.album)}</small>
              </div>
              <button type="button" data-editor-remove-track="${Number(track.id)}">Remove</button>
            </article>
          `
        ).join('')}
      </div>

      <div class="chat-playlist-available">
        <span>Available Tracks</span>
        ${available.map(
          track => `
            <button
              type="button"
              data-editor-add-track="${Number(track.id)}"
            >
              <img loading="lazy" decoding="async" src="${escapeHtml(track.cover)}" alt="">
              <span>
                <strong>${escapeHtml(track.title)}</strong>
                <small>${escapeHtml(track.album)}</small>
              </span>
              <b>+</b>
            </button>
          `
        ).join('')}
      </div>
    `;
  }

  function openPlaylistEditor(
    playlistId
  ) {
    const playlist =
      playlists[
        Number(playlistId)
      ];

    if (
      !playlist ||
      !playlist.owned ||
      !playlistEditor
    ) {
      return;
    }

    playlistEditorId.value =
      String(playlist.id);
    playlistEditorName.value =
      playlist.title;
    playlistEditorVisibility.value =
      playlist.visibility;
    playlistEditorDescription.value =
      playlist.description;
    playlistEditorTracks.innerHTML =
      playlistTrackRows(
        playlist
      );

    playlistEditor.hidden = false;
    document.body.classList.add(
      'chat-player-overlay-open'
    );
  }

  function closePlaylistEditor() {
    if (!playlistEditor) {
      return;
    }

    playlistEditor.hidden = true;
    document.body.classList.remove(
      'chat-player-overlay-open'
    );
  }

  function editorSelectedIds() {
    return [
      ...playlistEditorTracks
        .querySelectorAll(
          '[data-playlist-track]'
        )
    ].map(
      row =>
        Number(
          row.dataset
            .playlistTrack
        )
    );
  }

  function refreshEditorAvailable() {
    const id =
      Number(
        playlistEditorId.value ||
        0
      );
    const playlist =
      playlists[id];

    if (!playlist) {
      return;
    }

    playlist.track_ids =
      editorSelectedIds();
    playlistEditorTracks.innerHTML =
      playlistTrackRows(
        playlist
      );
  }

  function openActionMenu(
    button,
    trackId
  ) {
    const track =
      tracks[
        Number(trackId)
      ];

    if (
      !track ||
      !actionMenu
    ) {
      return;
    }

    actionTrackId =
      Number(trackId);

    const rect =
      button.getBoundingClientRect();

    actionMenu.style.left =
      `${Math.min(
        window.innerWidth - 190,
        Math.max(
          8,
          rect.right - 180
        )
      )}px`;
    actionMenu.style.top =
      `${Math.min(
        window.innerHeight - 280,
        rect.bottom + 6
      )}px`;

    if (studioAction) {
      studioAction.href =
        track.studio || '#';
      studioAction.hidden =
        !track.studio;
    }

    const albumAction =
      actionMenu.querySelector(
        '[data-track-action="album"]'
      );

    if (albumAction) {
      albumAction.hidden =
        Number(track.album_id) < 1;
    }

    const lyricsAction =
      actionMenu.querySelector(
        '[data-track-action="lyrics"]'
      );

    if (lyricsAction) {
      lyricsAction.disabled =
        !String(track.lyrics || '')
          .trim();
    }

    actionMenu.hidden = false;
  }

  function closeActionMenu() {
    if (actionMenu) {
      actionMenu.hidden = true;
    }

    actionTrackId = 0;
  }

  function decorateTrackActions(
    scope = document
  ) {
    scope.querySelectorAll(
      '.chat-audio-player'
    ).forEach(audio => {
      if (
        audio.dataset.v76Actions === '1'
        || audio.hasAttribute('data-connected-site-playback')
      ) {
        return;
      }

      audio.dataset.v76Actions =
        '1';

      const card =
        audio.closest(
          [
            '.chat-player-feature',
            '.chat-player-new-card',
            '.chat-player-ranked-row',
            '.chat-player-favorite-card',
            '.chat-player-all-row',
            '.chat-player-recent-card',
            '.chat-player-for-you-card',
            '.chat-audio-card'
          ].join(',')
        );

      if (
        card &&
        !card.querySelector(
          ':scope > .chat-track-more'
        )
      ) {
        const button =
          document.createElement(
            'button'
          );

        button.type = 'button';
        button.className =
          'chat-track-more';
        button.dataset.trackMenu =
          String(
            Number(
              audio.dataset.trackId ||
              0
            )
          );
        button.setAttribute(
          'aria-label',
          'Track actions'
        );
        button.textContent = '•••';

        card.appendChild(
          button
        );
      }

      audio.addEventListener(
        'timeupdate',
        () =>
          updateLyricFollow(
            audio
          )
      );
    });
  }

  document.addEventListener(
    'click',
    async event => {
      const menuButton =
        event.target.closest(
          '[data-track-menu]'
        );

      if (menuButton) {
        event.preventDefault();
        event.stopPropagation();
        openActionMenu(
          menuButton,
          menuButton.dataset.trackMenu
        );
        return;
      }

      if (
        actionMenu &&
        !actionMenu.hidden &&
        !actionMenu.contains(
          event.target
        )
      ) {
        closeActionMenu();
      }

      const actionButton =
        event.target.closest(
          '[data-track-action]'
        );

      if (
        actionButton &&
        actionTrackId > 0
      ) {
        event.preventDefault();

        const action =
          actionButton.dataset
            .trackAction;
        const track =
          tracks[actionTrackId];

        closeActionMenu();

        if (!track) {
          return;
        }

        if (action === 'play-next') {
          playNext(track.id);
        } else if (
          action === 'add-queue'
        ) {
          addQueue(track.id);
        } else if (
          action === 'playlist'
        ) {
          openPlaylistPicker([
            track.id
          ]);
        } else if (
          action === 'favorite'
        ) {
          try {
            await toggleTrackFavorite(
              track.id
            );
          } catch (error) {
            window.alert(
              error.message
            );
          }
        } else if (
          action === 'album' &&
          Number(track.album_id) > 0
        ) {
          openAlbum(
            track.album_id
          );
        } else if (
          action === 'info'
        ) {
          openTrackInfo(
            track.id
          );
        } else if (
          action === 'lyrics'
        ) {
          openLyrics(
            track.id
          );
        }
        return;
      }

      const albumOpen =
        event.target.closest(
          '[data-album-open]'
        );

      if (
        albumOpen &&
        !event.target.closest(
          '[data-album-favorite]'
        )
      ) {
        openAlbum(
          albumOpen.dataset.albumOpen
        );
        return;
      }

      const albumFavorite =
        event.target.closest(
          '[data-album-favorite]'
        );

      if (albumFavorite) {
        event.preventDefault();
        event.stopPropagation();

        try {
          const data =
            await libraryApi(
              'favorite_album',
              {
                album_id:Number(
                  albumFavorite.dataset
                    .albumFavorite
                )
              }
            );

          const album =
            albums[
              Number(
                data.album_id
              )
            ];

          if (album) {
            album.favorite =
              !!data.favorite;
          }

          document.querySelectorAll(
            `[data-album-favorite="${Number(data.album_id)}"]`
          ).forEach(button => {
            button.classList.toggle(
              'active',
              !!data.favorite
            );
            button.setAttribute(
              'aria-pressed',
              data.favorite
                ? 'true'
                : 'false'
            );
            button.textContent =
              data.favorite
                ? (
                    button.closest(
                      '.chat-album-detail'
                    )
                      ? '♥ Favorite'
                      : '♥'
                  )
                : (
                    button.closest(
                      '.chat-album-detail'
                    )
                      ? '♡ Favorite'
                      : '♡'
                  );
          });

          document.querySelectorAll(
            `[data-saved-album="${Number(data.album_id)}"]`
          ).forEach(card => {
            card.hidden =
              !data.favorite;
          });

          syncSavedCollectionsEmpty();
        } catch (error) {
          window.alert(
            error.message
          );
        }

        return;
      }

      const playAlbum =
        event.target.closest(
          '[data-play-album]'
        );

      if (playAlbum) {
        const album =
          albums[
            Number(
              playAlbum.dataset
                .playAlbum
            )
          ];

        if (album) {
          setQueue(
            album.track_ids || [],
            true
          );
        }
        return;
      }

      const albumPlaylist =
        event.target.closest(
          '[data-album-playlist]'
        );

      if (albumPlaylist) {
        const album =
          albums[
            Number(
              albumPlaylist.dataset
                .albumPlaylist
            )
          ];

        if (album) {
          openPlaylistPicker(
            album.track_ids || []
          );
        }
        return;
      }

      const drawerPlay =
        event.target.closest(
          '[data-drawer-play]'
        );

      if (drawerPlay) {
        playTrack(
          drawerPlay.dataset
            .drawerPlay
        );
        return;
      }

      const drawerLyrics =
        event.target.closest(
          '[data-drawer-lyrics]'
        );

      if (drawerLyrics) {
        openLyrics(
          drawerLyrics.dataset
            .drawerLyrics
        );
        return;
      }

      const drawerPlaylist =
        event.target.closest(
          '[data-drawer-playlist]'
        );

      if (drawerPlaylist) {
        openPlaylistPicker([
          Number(
            drawerPlaylist.dataset
              .drawerPlaylist
          )
        ]);
        return;
      }

      const drawerTrackMore =
        event.target.closest(
          '[data-drawer-track-more]'
        );

      if (drawerTrackMore) {
        openActionMenu(
          drawerTrackMore,
          drawerTrackMore.dataset
            .drawerTrackMore
        );
        return;
      }

      const picker =
        event.target.closest(
          '[data-picker-playlist]'
        );

      if (picker) {
        const playlistId =
          Number(
            picker.dataset
              .pickerPlaylist
          );
        const ids =
          String(
            picker.dataset
              .pickerTracks ||
            ''
          )
            .split(',')
            .map(Number)
            .filter(Boolean);

        picker.disabled = true;

        try {
          for (
            const trackId
            of ids
          ) {
            await libraryApi(
              'playlist_add_track',
              {
                playlist_id:
                  playlistId,
                track_id:
                  trackId
              }
            );

            const playlist =
              playlists[
                playlistId
              ];

            if (
              playlist &&
              !playlist.track_ids.includes(
                trackId
              )
            ) {
              playlist.track_ids.push(
                trackId
              );
            }
          }

          picker.textContent =
            'Added ✓';
        } catch (error) {
          picker.disabled = false;
          window.alert(
            error.message
          );
        }
        return;
      }

      const playPlaylist =
        event.target.closest(
          '[data-play-playlist]'
        );

      if (playPlaylist) {
        const playlist =
          playlists[
            Number(
              playPlaylist.dataset
                .playPlaylist
            )
          ];

        if (playlist) {
          setQueue(
            playlist.track_ids || [],
            true
          );
        }
        return;
      }

      const playlistFavorite =
        event.target.closest(
          '[data-playlist-favorite]'
        );

      if (playlistFavorite) {
        try {
          const data =
            await libraryApi(
              'favorite_playlist',
              {
                playlist_id:Number(
                  playlistFavorite.dataset
                    .playlistFavorite
                )
              }
            );

          const playlist =
            playlists[
              Number(
                data.playlist_id
              )
            ];

          if (playlist) {
            playlist.favorite =
              !!data.favorite;
          }

          document.querySelectorAll(
            `[data-playlist-favorite="${Number(data.playlist_id)}"]`
          ).forEach(button => {
            button.classList.toggle(
              'active',
              !!data.favorite
            );
            button.setAttribute(
              'aria-pressed',
              data.favorite
                ? 'true'
                : 'false'
            );
            button.textContent =
              data.favorite
                ? '♥'
                : '♡';
          });

          document.querySelectorAll(
            `[data-saved-playlist="${Number(data.playlist_id)}"]`
          ).forEach(card => {
            card.hidden =
              !data.favorite;
          });

          syncSavedCollectionsEmpty();
        } catch (error) {
          window.alert(
            error.message
          );
        }
        return;
      }

      const editPlaylist =
        event.target.closest(
          '[data-edit-playlist]'
        );

      if (editPlaylist) {
        openPlaylistEditor(
          editPlaylist.dataset
            .editPlaylist
        );
        return;
      }

      const duplicatePlaylist =
        event.target.closest(
          '[data-duplicate-playlist]'
        );

      if (duplicatePlaylist) {
        try {
          await libraryApi(
            'playlist_duplicate',
            {
              playlist_id:Number(
                duplicatePlaylist.dataset
                  .duplicatePlaylist
              )
            }
          );
          window.location.reload();
        } catch (error) {
          window.alert(
            error.message
          );
        }
        return;
      }

      const reminder =
        event.target.closest(
          '[data-show-reminder]'
        );

      if (reminder) {
        try {
          const data =
            await libraryApi(
              'show_reminder',
              {
                show_id:Number(
                  reminder.dataset
                    .showReminder
                )
              }
            );

          reminder.classList.toggle(
            'active',
            !!data.enabled
          );
          reminder.setAttribute(
            'aria-pressed',
            data.enabled
              ? 'true'
              : 'false'
          );
          reminder.textContent =
            data.enabled
              ? 'Reminder On'
              : 'Remind Me';
        } catch (error) {
          window.alert(
            error.message
          );
        }
        return;
      }

      const resume =
        event.target.closest(
          '[data-resume-track]'
        );

      if (resume) {
        playTrack(
          resume.dataset
            .resumeTrack,
          Number(
            resume.dataset
              .resumePosition ||
            0
          ),
          false,
          resume.closest('.chat-player-recent-card')?.querySelector('audio') || null
        );
        return;
      }

      if (
        event.target.closest(
          '[data-close-player-drawer]'
        )
      ) {
        closePlayerDrawer();
        return;
      }

      if (
        event.target.closest(
          '[data-close-queue]'
        )
      ) {
        closeQueue();
        return;
      }

      if (
        event.target.closest(
          '[data-close-playlist-editor]'
        )
      ) {
        closePlaylistEditor();
        return;
      }

      const queuePlay =
        event.target.closest(
          '[data-queue-play]'
        );

      if (queuePlay) {
        const index =
          Number(
            queuePlay.dataset
              .queuePlay
          );

        if (
          queue[index]
        ) {
          queueIndex =
            index;
          queueActive =
            true;
          playTrack(
            queue[index],
            null,
            true
          );
          renderQueue();
        }
        return;
      }

      const queueUp =
        event.target.closest(
          '[data-queue-up]'
        );

      if (queueUp) {
        queueMove(
          Number(
            queueUp.dataset
              .queueUp
          ),
          -1
        );
        return;
      }

      const queueDown =
        event.target.closest(
          '[data-queue-down]'
        );

      if (queueDown) {
        queueMove(
          Number(
            queueDown.dataset
              .queueDown
          ),
          1
        );
        return;
      }

      const queueRemove =
        event.target.closest(
          '[data-queue-remove]'
        );

      if (queueRemove) {
        const index =
          Number(
            queueRemove.dataset
              .queueRemove
          );

        queue.splice(
          index,
          1
        );

        if (
          queueIndex >=
          queue.length
        ) {
          queueIndex =
            queue.length - 1;
        }

        saveQueue();
        renderQueue();
      }
    }
  );

  document.addEventListener(
    'click',
    event => {
      if (!queueActive) {
        return;
      }

      if (
        event.target ===
          nowPlayingPrevV76 ||
        event.target.closest?.(
          '#chatNowPlayingPrev,' +
          '[data-player-prev]'
        )
      ) {
        event.preventDefault();
        event.stopImmediatePropagation();
        queueOffset(-1);
        return;
      }

      if (
        event.target ===
          nowPlayingNextV76 ||
        event.target.closest?.(
          '#chatNowPlayingNext,' +
          '[data-player-next]'
        )
      ) {
        event.preventDefault();
        event.stopImmediatePropagation();
        queueOffset(1);
      }
    },
    true
  );

  queueOpen?.addEventListener(
    'click',
    openQueue
  );

  queueClear?.addEventListener(
    'click',
    () => {
      queue = [];
      queueIndex = -1;
      queueActive = false;
      saveQueue();
      renderQueue();
    }
  );

  queueList?.addEventListener(
    'dragstart',
    event => {
      const row =
        event.target.closest(
          '[data-queue-index]'
        );

      if (!row) {
        return;
      }

      event.dataTransfer.setData(
        'text/plain',
        row.dataset.queueIndex
      );
      event.dataTransfer.effectAllowed =
        'move';
    }
  );

  queueList?.addEventListener(
    'dragover',
    event => {
      if (
        event.target.closest(
          '[data-queue-index]'
        )
      ) {
        event.preventDefault();
      }
    }
  );

  queueList?.addEventListener(
    'drop',
    event => {
      const row =
        event.target.closest(
          '[data-queue-index]'
        );

      if (!row) {
        return;
      }

      event.preventDefault();

      const from =
        Number(
          event.dataTransfer.getData(
            'text/plain'
          )
        );
      const to =
        Number(
          row.dataset.queueIndex
        );

      if (
        Number.isInteger(from) &&
        Number.isInteger(to) &&
        from !== to
      ) {
        const [id] =
          queue.splice(from,1);
        queue.splice(
          to,
          0,
          id
        );

        const currentAudio =
          document.querySelector(
            '.chat-audio-player[data-v76-current="1"]'
          );

        if (currentAudio) {
          queueIndex =
            queue.indexOf(
              Number(
                currentAudio.dataset
                  .trackId ||
                0
              )
            );
        }

        saveQueue();
        renderQueue();
      }
    }
  );

  playlistEditorTracks?.addEventListener(
    'click',
    event => {
      const remove =
        event.target.closest(
          '[data-editor-remove-track]'
        );

      if (remove) {
        remove.closest(
          '[data-playlist-track]'
        )?.remove();
        return;
      }

      const add =
        event.target.closest(
          '[data-editor-add-track]'
        );

      if (add) {
        const id =
          Number(
            add.dataset
              .editorAddTrack
          );
        const track =
          tracks[id];

        if (!track) {
          return;
        }

        const selected =
          playlistEditorTracks.querySelector(
            '[data-playlist-selected]'
          );

        const row =
          document.createElement(
            'article'
          );
        row.className =
          'chat-playlist-editor-track selected';
        row.draggable = true;
        row.dataset.playlistTrack =
          String(id);
        row.innerHTML = `
          <span class="drag">⋮⋮</span>
          <img loading="lazy" decoding="async" src="${escapeHtml(track.cover)}" alt="">
          <div>
            <strong>${escapeHtml(track.title)}</strong>
            <small>${escapeHtml(track.album)}</small>
          </div>
          <button type="button" data-editor-remove-track="${id}">Remove</button>
        `;

        selected?.appendChild(
          row
        );
        add.remove();
      }
    }
  );

  let editorDragId = 0;

  playlistEditorTracks?.addEventListener(
    'dragstart',
    event => {
      const row =
        event.target.closest(
          '[data-playlist-track]'
        );

      if (!row) {
        return;
      }

      editorDragId =
        Number(
          row.dataset
            .playlistTrack
        );
      event.dataTransfer.effectAllowed =
        'move';
    }
  );

  playlistEditorTracks?.addEventListener(
    'dragover',
    event => {
      if (
        event.target.closest(
          '[data-playlist-track]'
        )
      ) {
        event.preventDefault();
      }
    }
  );

  playlistEditorTracks?.addEventListener(
    'drop',
    event => {
      const target =
        event.target.closest(
          '[data-playlist-track]'
        );

      const moving =
        playlistEditorTracks.querySelector(
          `[data-playlist-track="${editorDragId}"]`
        );

      if (
        !target ||
        !moving ||
        target === moving
      ) {
        return;
      }

      event.preventDefault();

      target.parentNode.insertBefore(
        moving,
        target
      );
    }
  );

  playlistEditorForm?.addEventListener(
    'submit',
    async event => {
      event.preventDefault();

      const id =
        Number(
          playlistEditorId.value ||
          0
        );

      try {
        await libraryApi(
          'playlist_update',
          {
            playlist_id:id,
            title:
              playlistEditorName.value,
            description:
              playlistEditorDescription.value,
            visibility:
              playlistEditorVisibility.value,
            track_ids:
              editorSelectedIds()
          }
        );

        window.location.href =
          `${window.location.pathname}?view=playlists`;
      } catch (error) {
        window.alert(
          error.message
        );
      }
    }
  );

  playlistEditorPlay?.addEventListener(
    'click',
    () => {
      setQueue(
        editorSelectedIds(),
        true
      );
    }
  );

  playlistEditorDuplicate?.addEventListener(
    'click',
    async () => {
      try {
        await libraryApi(
          'playlist_duplicate',
          {
            playlist_id:Number(
              playlistEditorId.value ||
              0
            )
          }
        );
        window.location.href =
          `${window.location.pathname}?view=playlists`;
      } catch (error) {
        window.alert(
          error.message
        );
      }
    }
  );

  playlistEditorDelete?.addEventListener(
    'click',
    async () => {
      if (
        !window.confirm(
          'Delete this playlist?'
        )
      ) {
        return;
      }

      try {
        await libraryApi(
          'playlist_delete',
          {
            playlist_id:Number(
              playlistEditorId.value ||
              0
            )
          }
        );
        window.location.href =
          `${window.location.pathname}?view=playlists`;
      } catch (error) {
        window.alert(
          error.message
        );
      }
    }
  );

  playlistEditorShare?.addEventListener(
    'click',
    async () => {
      const id =
        Number(
          playlistEditorId.value ||
          0
        );
      const playlist =
        playlists[id];

      if (!playlist) {
        return;
      }

      try {
        if (
          playlistEditorVisibility.value !==
          'public'
        ) {
          const confirmed =
            window.confirm(
              'Sharing requires a public playlist. Make this playlist public and copy its share link?'
            );

          if (!confirmed) {
            return;
          }

          await libraryApi(
            'playlist_update',
            {
              playlist_id:id,
              title:
                playlistEditorName.value,
              description:
                playlistEditorDescription.value,
              visibility:'public',
              track_ids:
                editorSelectedIds()
            }
          );

          playlist.visibility =
            'public';
          playlistEditorVisibility.value =
            'public';
        }

        const link =
          `${window.location.origin}${window.location.pathname}?view=playlists&playlist=${id}`;

        try {
          await navigator.clipboard.writeText(
            link
          );
          playlistEditorShare.textContent =
            'Copied ✓';
        } catch (error) {
          window.prompt(
            'Copy playlist link:',
            link
          );
        }

        setTimeout(
          () => {
            playlistEditorShare.textContent =
              'Share';
          },
          1500
        );
      } catch (error) {
        window.alert(
          error.message ||
          'Could not share playlist.'
        );
      }
    }
  );

  document.addEventListener(
    'play',
    event => {
      const audio =
        event.target;

      if (
        !audio.matches?.(
          '.chat-audio-player'
        )
      ) {
        return;
      }

      const id =
        Number(
          audio.dataset.trackId ||
          0
        );

      document.querySelectorAll(
        '.chat-audio-player[data-v76-current="1"]'
      ).forEach(
        candidate =>
          delete candidate.dataset.v76Current
      );

      audio.dataset.v76Current =
        '1';

      const index =
        queue.indexOf(id);

      if (index >= 0 && (!mediaQueue || mediaQueue.host.contains(audio))) {
        queueIndex =
          index;
        renderQueue();
      }
    },
    true
  );

  document.addEventListener(
    'ended',
    event => {
      const audio =
        event.target;

      if (
        !queueActive ||
        !audio.matches?.(
          '.chat-audio-player'
        ) ||
        !queue.length ||
        audio.hasAttribute('data-media-single-play') ||
        (mediaQueue && !mediaQueue.host.contains(audio))
      ) {
        return;
      }

      event.stopPropagation();

      const id =
        Number(
          audio.dataset.trackId ||
          0
        );
      const index =
        queue.indexOf(id);

      let nextIndex =
        index >= 0
          ? index + 1
          : 0;

      if (
        nextIndex >=
        queue.length
      ) {
        queueActive = false;
        return;
      }

      queueIndex =
        nextIndex;

      const nextTrack=queue[nextIndex];
      const runningMediaQueue=mediaQueue;
      setTimeout(
        () => {
          if(!queueActive||mediaQueue!==runningMediaQueue||queue[nextIndex]!==nextTrack)return;
          playTrack(
            nextTrack,
            null,
            true
          );
          renderQueue();
        },
        80
      );
    },
    true
  );

  document.addEventListener(
    'keydown',
    event => {
      if (event.key !== 'Escape') {
        return;
      }

      closeActionMenu();
      closePlayerDrawer();
      closeQueue();
      closePlaylistEditor();
    }
  );

  const observer =
    new MutationObserver(
      mutations => {
        for (
          const mutation
          of mutations
        ) {
          mutation.addedNodes
            .forEach(node => {
              if (
                node.nodeType ===
                Node.ELEMENT_NODE
              ) {
                decorateTrackActions(
                  node.matches?.(
                    '.chat-audio-player'
                  )
                    ? node.parentElement ||
                      document
                    : node
                );
              }
            });
        }
      }
    );

  observer.observe(
    document.body,
    {
      childList:true,
      subtree:true
    }
  );

  decorateTrackActions(
    document
  );
  renderQueue();

  const requestedPlaylist =
    Number(
      new URLSearchParams(
        window.location.search
      ).get('playlist') || 0
    );

  if (
    requestedPlaylist > 0 &&
    playlists[requestedPlaylist]
  ) {
    setTimeout(
      () => {
        const playlist =
          playlists[
            requestedPlaylist
          ];

        if (playlist.owned) {
          openPlaylistEditor(
            requestedPlaylist
          );
          return;
        }

        const card =
          document.querySelector(
            `[data-playlist-card="${requestedPlaylist}"]`
          );

        card?.scrollIntoView({
          block:'center',
          behavior:'smooth'
        });

        card?.classList.add(
          'shared-focus'
        );
      },
      120
    );
  }

})();
