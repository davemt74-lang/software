(() => {
  'use strict';
  if (window.__VP3_COGNITIVE_PRESENTATION_V510__) return;
  window.__VP3_COGNITIVE_PRESENTATION_V510__ = true;

  const cfg = window.VP3_COGNITIVE_PRESENTATION_V510 || {};
  const pageBinding = String(cfg.workingAttentionBinding || '');
  const pageAgent = Number(cfg.agentId || 0);
  const pageChatOwner = window.STONEFELLOW_CHAT ? Number(window.STONEFELLOW_CHAT.userId || 0) : null;
  const button = document.getElementById('chatAgentBriefButton');
  const popup = document.getElementById('chatAgentBriefPopover');
  const content = popup ? popup.querySelector('[data-agent-brief-content]') : null;
  const statusDot = button ? button.querySelector('[data-agent-status-dot]') : null;
  const badge = button ? button.querySelector('[data-agent-attention-badge]') : null;
  const thread = document.getElementById('chatThread');
  const form = document.getElementById('chatForm');
  const input = document.getElementById('chatInput');
  const liveHost = cfg.liveContext === true ? document.getElementById('chatLiveContext') : null;
  // The orb opens Top of Mind; the optional legacy launcher must not gate its runtime.
  if (!popup || !content || !thread || !form) return;

  let state = null;
  let briefEpoch = 0;
  let participantActor = 0;
  const participantContext = () => participantActor > 0 || Boolean(window.VP3ParticipantContinuity?.selectedContext?.());
  let pageController = new AbortController();
  let readController = null;
  let accountError = null;
  let timer = 0;
  let profileAttentionTimer = 0;
  function specialistFaultDetail(fault){
    if(!fault)return '';
    if(window.VP3TopOfMindFeedV1?.specialistFault)return window.VP3TopOfMindFeedV1.specialistFault(fault);
    return [fault.stage,fault.code,fault.sqlstate,fault.database_code,fault.reference]
      .filter(x=>x&&/^[a-z0-9_]{1,40}$/i.test(String(x))).join(' · ');
  }
  function debugHistory(history){
    if(!history)return [];
    const entries=[['History',history.state],['History failure',specialistFaultDetail(history.failure)]];
    const when=x=>Number.isSafeInteger(x)&&x>0&&x<1e11?initiativeDebugTime(new Date(x*1000).toISOString()):'';
    if(when(history.verified))entries.push(['History verified',when(history.verified)]);
    for(const task of (Array.isArray(history.rows)?history.rows:[]).slice(0,5)){
      if(!/^(workflow|execution):[1-9][0-9]*$/.test(task?.id))continue;
      const detail=window.VP3TopOfMindFeedV1?.taskEvidence?.(task)||task.failure_code;
      entries.push([task.id,[task.state,task.phase,detail,when(task.created_epoch)&&'Created '+when(task.created_epoch),
        when(task.updated_epoch)&&'Updated '+when(task.updated_epoch),when(task.last_engagement_epoch)?'Engaged '+when(task.last_engagement_epoch):'No linked engagement'].filter(Boolean).join(' · ')]);
    }
    return entries.filter(([,value])=>value);
  }
  function reviewDetails(check){
    if(!check)return [];
    const coverage={ready:'Complete',limited:'Partial',unconfigured:'Source inactive',unavailable:'Read failed',
      invalid:'Record unavailable',queue_only:'Work queue only',unobserved:'Awaiting first inspection'};
    const pairs=[['Coverage',Object.hasOwn(coverage,check.coverage)?coverage[check.coverage]:'Unknown']];
    for(const [k,label] of [['attempt','Last attempt'],['attempt_due','Deadline for that attempt'],['checked','Last verified inspection'],['due','Next inspection due'],['retry','Retry']]){
      const value=check[k]&&initiativeDebugTime(check[k]);
      if(value&&value!=='—')pairs.push([label,value]);
    }
    for(const [field,label] of [['eligible_delay_seconds','Wait after becoming eligible'],['attempt_gap_seconds','Time between attempts']]){
      if(Number.isSafeInteger(check[field])&&check[field]>=0)pairs.push([label,check[field]+'s']);
    }
    const stamp=epoch=>Number.isSafeInteger(epoch)&&epoch>0&&epoch<1e11
      ?initiativeDebugTime(new Date(epoch*1000).toISOString()):'';
    const timing=check.discovery;
    if(timing){
      const states={checking:'Checking',queued:'Queued',capacity:'Waiting for capacity',waiting:'Awaiting selection',
        already_handled:'Already handled',no_opportunity:'No new work found',not_ready:'Source not ready',
        blocked:'Blocked by a requirement',failed:'Check failed',held_for_new_brief:'Waiting for a new brief',
        limited:'Partial coverage',unconfigured:'Source inactive'};
      const add=(label,row)=>{
        if(!row||!Object.hasOwn(states,row.state))return;
        const parts=[states[row.state]];
        if(stamp(row.checked_at))parts.push('checked '+stamp(row.checked_at));
        if(stamp(row.due_at))parts.push('eligible again from '+stamp(row.due_at));
        pairs.push([label,parts.join(' · ')]);
      };
      add('Discovery',timing);
      for(const [key,label] of [['task','Tasks'],['task-list','Lists'],['reminder','Reminders']])add(label,timing.office?.[key]);
      for(const [key,label] of [['chat','Chat'],['worker','Server']]){
        const at=stamp(timing[key+'_at']),next=stamp(timing[key+'_due_at']);
        if(at&&next)pairs.push([label+' coordination',at+' · eligible again from '+next]);
        else if(at)pairs.push([label+' coordination',at]);
      }
    }
    const d=check.diagnostics;
    if(d){
      const phase={off:'Paused',inspecting:'Checking sources',retry_scheduled:'Waiting for retry',inspection_interrupted:'Check expired before save',
        due:'Waiting for a worker',first_review:'Waiting for first check',awaiting_ob1:'Awaiting OB1',scheduled:'Next check scheduled'};
      if(Object.hasOwn(phase,d.phase))pairs.push(['Worker',phase[d.phase]]);
      if(d.phase!=='off'&&stamp(d.eligible_epoch))pairs.push(['Inspection eligible from',stamp(d.eligible_epoch)]);
      if(d.phase==='inspecting'&&stamp(d.inspection_until))pairs.push(['Claim expires',stamp(d.inspection_until)]);
      for(const [key,reason] of Object.entries(check.coverage_detail||d.detail||{}))
        if(['native','catalog','inputs','watch','briefs','pages'].includes(key)&&/^[a-z_]{2,32}$/.test(reason))
          pairs.push(['Coverage · '+key,reason.replaceAll('_',' ')]);
      if(Number.isSafeInteger(d.last_partial_change_epoch)&&d.last_partial_change_epoch>0&&d.last_partial_change_epoch<1e11)
        pairs.push(['Partial findings',(d.partial_changed?'Changed':'Last changed')+' · '+initiativeDebugTime(new Date(d.last_partial_change_epoch*1000).toISOString())]);
      if(d.reflection?.label)pairs.push(['Next review',d.reflection.label+' Target interval '+d.reflection.interval+'s.']);
      const nextReview={source_inactive:'Check for an active source. No inspection credit or failure recorded.',
        reader_retry:'Retry the failed source read.',queue_only:'Only the work queue was available.',
        confirm_pages:'Verify the completed traversal against a second scan.',continue_pages:'Continue with the next page.',
        restart_pages:'Restart from the first page. The previous scan could not verify every page.',
        catalog_retry:'Retry the unavailable catalog. Native results remain partial.',
        partial_changed:'Recheck changed findings while full coverage is pending.',
        partial_active:'Check open work again while the source remains partial.',
        partial_unchanged:'Recheck incomplete inputs on the retry schedule.'};
      if(Object.hasOwn(nextReview,d.review_reason))pairs.push(['Review plan',nextReview[d.review_reason]]);
      if(Number.isSafeInteger(d.inactive_since_epoch)&&d.inactive_since_epoch>0&&d.inactive_since_epoch<1e11)
        pairs.push(['Inactive since',initiativeDebugTime(new Date(d.inactive_since_epoch*1000).toISOString())]);
      if(d.workload)pairs.push(['Work at inspection',['running','waiting','expired','paused'].map(k=>k+' '+d.workload[k]).join(' · ')]);
      for(const [field,label] of [['eligible_epoch','Eligible for work'],['inspection_until','Check expires'],['last_work_epoch','Last task activity']]){
        if(Number.isSafeInteger(d[field])&&d[field]>0&&d[field]<8640000000000)pairs.push([label,initiativeDebugTime(new Date(d[field]*1000).toISOString())]);
      }
      for(const [field,label] of [['worker_wait_seconds','Worker delay'],['coverage_wait_seconds','Unverified coverage age'],
        ['failures','Retry counter'],['findings','Findings'],['assessment_run_id','OB1 run']]){
        if(Number.isSafeInteger(d[field])&&d[field]>=0)pairs.push([label,String(d[field])+(field.endsWith('_seconds')?'s':'')]);
      }
      if(['none','queued','admitted','unassigned'].includes(d.assignment))pairs.push(['Assignment',d.assignment]);
      for(const field of ['reader_fault','queue_fault','coordination_fault']){
        const reason=specialistFaultDetail(d[field]);if(reason)pairs.push(['Cause',reason]);
        if(d[field]?.operation==='eyes_consent_join')pairs.push(['Operation','Agent Eyes consent check']);
        if(/^[a-f0-9]{12}$/.test(d[field]?.failure_build))pairs.push(['Failure build',d[field].failure_build]);
      }
      for(const entry of (Array.isArray(d.recent)?d.recent:[]).slice(0,5)){
        if(!Object.hasOwn(coverage,entry?.coverage)||!Number.isSafeInteger(entry.at)||entry.at<=0||entry.at>=8640000000000)continue;
        pairs.push(['Recent check',[initiativeDebugTime(new Date(entry.at*1000).toISOString()),coverage[entry.coverage],
          Number.isSafeInteger(entry.ms)?entry.ms+' ms':'',Number.isSafeInteger(entry.found)?entry.found+' found':'',specialistFaultDetail(entry.failure)].filter(Boolean).join(' · ')]);
      }
    }
    if(check.checking===true)pairs.push(['Inspection','In progress']);
    if(check.awaiting_ob1===true)pairs.push(['Handoff','Waiting for OB1']);
    if(check.pending===true)pairs.push(['Other work','Pending']);
    if(check.brief){
      const brief=check.brief;
      const states={queued:'Queued',approved:'Queued',executing:'In progress',failed:'Failed',completed:'Completed',
        held_for_new_brief:'Waiting for changed evidence',unavailable:'Unavailable'};
      const elapsed=value=>Number.isSafeInteger(value)&&value>=0?value+'s':null;
      if(Object.hasOwn(states,brief.state))pairs.push(['Brainstorm',states[brief.state]]);
      if(elapsed(brief.queued_seconds))pairs.push(['Time in queue',elapsed(brief.queued_seconds)]);
      pairs.push(['Oldest dated source',elapsed(brief.oldest_dated_source_seconds)??'Unknown']);
      if(Number.isSafeInteger(brief.replacement_count)&&brief.replacement_count>=0&&brief.replacement_count<=2)
        pairs.push(['Replacements',String(brief.replacement_count)]);
    }
    return pairs;
  }
  function refreshProfileAttention() {
    if (state && !pageController.signal.aborted && !document.hidden) void window.STONEFELLOW_NOTIFICATION_CENTER?.pollProfileAttention?.();
  }
  let busy = false;
  let workingAttentionView = 0;
  let liveView = 0;
  let liveState = null;
  let explicitlySelectedReference = null;
  let liveAgentName = '';
  let liveMarkup = '';
  let openingKey = '';
  const liveSeen = new Set();
  const liveDismissed = new Set();
  let lastVoiceThrough = 0;
  let activeVoiceThrough = 0;
  let noticeVoiceBusy = false;
  let noticeVoiceEpoch = 0;
  let noticeVoiceEnabled = window.STONEFELLOW_CHAT?.agentVoiceEnabled !== false;
  let creditNoticeIds = '';
  let suppressedVoiceThrough = 0;
  let initiativeController = null;
  let initiativeTimer = 0;
  let initiativeBusy = false;
  let initiativeSettingBusy = false;
  let initiativeLastTick = 0;
  const initiativePickupHints = new Set();
  let pendingInitiativePickup = null;
  let lastWorkerSync = '';
  let initiativePumpHealth = null;
  let initiativeError = '';
  let initiativeHealthError = '';
  let initiativeRetry = null;
  let initiativeDebug = null;
  let previousPoseAttempt = null;
  let initiativeDebugKeys = 0;
  let initiativeDebugKeyAt = 0;
  let initiativeDebugKey = '';
  const initiativeSupersededRevisions = new Set();
  const initiativeSettingsViews = new Set();
  let initiativeSettingsContext = 0;
  const greetingReasons = {
    agent_busy:'Your Agent is working.',
    source_unavailable:'A source couldn’t be checked.',
    recent_interaction:'You were here recently.',
    no_candidate:'No current update stood out.',
    linked_meeting_followup:'An upcoming meeting has an open follow-up.'
  };

  const esc = value => String(value == null ? '' : value).replace(/[&<>"']/g, char => ({
    '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'
  }[char]));

  function endpoint(action) {
    const url = new URL(String(cfg.endpoint || '/api/cognitive-presentation-v510.php'), window.location.origin);
    url.searchParams.set('action', action);
    url.searchParams.set('agent_id', String(Number(cfg.agentId || 0)));
    return url;
  }

  function configurationMatches() {
    const current = window.VP3_COGNITIVE_PRESENTATION_V510 || {};
    const chat = window.STONEFELLOW_CHAT;
    return Boolean(pageBinding) && String(current.workingAttentionBinding || '') === pageBinding
      && Number(current.agentId || 0) === pageAgent
      && ((pageChatOwner === null && !chat) || (chat && String(chat.workingAttentionBinding || '') === pageBinding
        && Number(chat.agentId || 0) === pageAgent
        && (pageChatOwner === null || Number(chat.userId || 0) === pageChatOwner)));
  }

  function requireCurrentConfiguration() {
    if (configurationMatches()) return true;
    invalidateAccount(new Error('account_changed'));
    return false;
  }

  async function readUntilCancelled(signal, operation) {
    signal.throwIfAborted();
    let abort;
    const cancelled = new Promise((_, reject) => {
      abort = () => reject(signal.reason);
      signal.addEventListener('abort',abort,{once:true});
    });
    try {
      const result = await Promise.race([operation(),cancelled]);
      signal.throwIfAborted();
      return result;
    } finally {
      signal.removeEventListener('abort',abort);
    }
  }

  async function presentationResponse(response, signal, allowTickOutcome = false) {
    signal.throwIfAborted();
    const data = await response.json().catch(() => ({}));
    signal.throwIfAborted();
    if (!requireCurrentConfiguration()) throw new Error('account_changed');
    const error = new Error(data.error || 'Cognitive presentation is unavailable.');
    if (response.status === 401 || response.status === 403 || error.message === 'account_changed') invalidateAccount(error);
    const tickOutcome = allowTickOutcome && data.ok === false && typeof data.reason === 'string' && data.health;
    if (!response.ok || (!data.ok && !tickOutcome)) throw error;
    return data;
  }

  async function getState(includeWorkingAttention, conversationId) {
    const controller = new AbortController();
    readController = controller;
    const timeout = window.setTimeout(() => controller.abort(new DOMException('Agent status request timed out.', 'TimeoutError')), 10000);
    const url = endpoint('state');
    url.searchParams.set('include_working_attention', includeWorkingAttention ? '1' : '0');
    // Top of Mind owns briefs; conversation reads do not create legacy away cards.
    url.searchParams.set('include_return_digest','0');
    if (includeWorkingAttention && cfg.greetingPreview === true) url.searchParams.set('greeting_preview','1');
    if (conversationId !== null) {
      url.searchParams.set('include_live_context','1');
      url.searchParams.set('conversation_id',String(conversationId));
      if (cfg.initiativeRuntime === true) url.searchParams.set('include_initiative_runtime','1');
    }
    try {
      const data = await readUntilCancelled(controller.signal,async () => {
        const response = await fetch(url.toString(), {
          credentials:'same-origin',
          cache:'no-store',
          headers:{Accept:'application/json','X-VP3-Working-Attention':pageBinding},
          signal:controller.signal
        });
        return presentationResponse(response,controller.signal);
      });
      return data.state || {};
    } finally {
      window.clearTimeout(timeout);
      if (readController === controller) readController = null;
    }
  }

  async function post(action, payload, signal = pageController.signal) {
    // WebKit can reject same-origin fetches while it replaces the document.
    // Keep explicit settings and receipt writes separate from timer work.
    if (window.VP3PageLeavingV1?.() && ['initiative_tick','interaction'].includes(action)) return;
    if (signal.aborted || !requireCurrentConfiguration()) return;
    const response = await fetch(String(cfg.endpoint || '/api/cognitive-presentation-v510.php'), {
      method:'POST',
      credentials:'same-origin',
      cache:'no-store',
      ...(action === 'initiative_tick' && payload?.pickup === true ? {priority:'high'} : {}),
      headers:{'Content-Type':'application/json','Accept':'application/json','X-VP3-Working-Attention':pageBinding},
      signal,
      body:JSON.stringify(Object.assign({
        action:action,
        agent_id:Number(cfg.agentId || 0),
        csrf_token:String(cfg.csrf || '')
      }, payload || {}))
    });
    return presentationResponse(response, signal, action === 'initiative_tick');
  }

  function clearWorkingAttention() {
    workingAttentionView += 1;
    if (state?.brief) {
      delete state.brief.working_attention;
      delete state.brief.greeting_preview;
    }
    content.querySelectorAll('[data-agent-brief-working-attention],[data-agent-greeting-preview]').forEach(node => node.remove());
  }


  function liveConversation(includeInactive = false) {
    if (participantContext() || !liveHost || (!includeInactive && document.hidden) || thread.dataset.view !== 'chat'
      || !requireCurrentConfiguration()) return null;
    const chat = window.STONEFELLOW_CHAT_CONTINUITY_V87 || window.STONEFELLOW_CHAT_CONTINUITY;
    if (!chat?.isReady?.() || chat.isRestoring?.()) return null;
    const agent = Number(chat.agentId?.() ?? cfg.agentId ?? 0);
    const id = Number(chat.conversationId?.());
    return agent === Number(cfg.agentId || 0) && Number.isSafeInteger(id) && id > 0 ? id : null;
  }

  function initiativeNewChat(includeInactive = false) {
    if (participantContext() || cfg.initiativeRuntime !== true || !liveHost || (!includeInactive && document.hidden) || thread.dataset.view !== 'chat'
      || !requireCurrentConfiguration()) return false;
    const chat = window.STONEFELLOW_CHAT_CONTINUITY_V87 || window.STONEFELLOW_CHAT_CONTINUITY;
    return chat?.isReady?.() === true && !chat.isRestoring?.() && Number(chat.conversationId?.()) === 0
      && Number(chat.agentId?.() ?? pageAgent) === pageAgent;
  }

  function showAwaitingInitiativeHealth() {
    if (cfg.initiativeRuntime === true && !liveState && liveConversation() !== null) {
      renderLiveContext({state:'awaiting_runtime'});
    }
  }

  function clearLiveContext({ keepInitiative = false } = {}) {
    if (!keepInitiative) {
      initiativeController?.abort();
      initiativePumpHealth = null;
      pendingInitiativePickup = null;
    }
    initiativeError = '';
    initiativeHealthError = '';
    initiativeRetry = null;
    liveView++;
    liveState = null;
    openingKey = '';
    updateOrbInitiativeStatus();
    content.querySelector('[data-agent-live-status]')?.remove();
    if (!liveHost) return;
    liveMarkup = '';
    liveHost.hidden = true;
    liveHost.replaceChildren();
  }

  const liveMemoryPrefix = 'vp3:live-context:v1:';

  function liveMemory(bucket, seen, key, add = false) {
    if (add) seen.add(key);
    if (seen.has(key) && !add) return true;
    const name = liveMemoryPrefix + bucket;
    try {
      const stored = JSON.parse(localStorage.getItem(name) || '[]');
      const entries = Array.isArray(stored) ? stored.slice(0,32) : [];
      if (add) localStorage.setItem(name, JSON.stringify([key,...entries.filter(value => value !== key)].slice(0,32)));
      return add || entries.includes(key);
    } catch (_error) {
      return seen.has(key);
    }
  }

  function initiativeLabel(initiative) {
    switch (initiative?.state) {
      case 'off': return 'Initiative is off.';
      case 'linked_elsewhere': return 'Initiative is linked to another Chat.';
      case 'waiting_for_review': return 'Initiative is on · waiting for a review.';
      case 'reviewing': return 'Initiative is reviewing its sources.';
      case 'checked': return 'Initiative checked its sources.';
      case 'failed': return 'Initiative could not verify its last review.';
      case 'ready': return 'Initiative has a private draft ready.';
      case 'unavailable': return 'Initiative status is unavailable.';
      default: return '';
    }
  }

  function initiativeScopeLabel(scope) {
    if (scope?.mode === 'all') return 'all personal Knowledge';
    if (scope?.mode === 'folder' && Number.isSafeInteger(Number(scope.folder_id)) && Number(scope.folder_id) > 0) {
      return 'the selected Knowledge folder';
    }
    return 'no personal Knowledge';
  }

  function initiativeHealth(health, conversationId = liveConversation()) {
    if (arguments.length === 0) health = liveState?.initiative?.runtime;
    return health && Number(health.agent_id) === pageAgent && Number(health.conversation_id) === conversationId
      && typeof health.enabled === 'boolean' && typeof health.state === 'string' && typeof health.reason === 'string'
      && typeof health.policy_revision === 'string'
      && (!(health.enabled || health.paused === true || health.state === 'paused') || /^[a-f0-9]{32}$/.test(health.policy_revision))
      ? health : null;
  }

  // A read-only status request deliberately skips the route preflight. An
  // approved job can ask the CLI to perform that check, never bypass it.
  function canRequestPickup(health) {
    return health?.enabled === true && health.pump_available !== false
      && (health.execution_ready === true || (health.pump_available === true && health.reason === 'route_check_required'))
      && !health.active_jobs?.length;
  }

  function rememberInitiativeRevision(previous, next) {
    previous ??= initiativePumpHealth;
    const prior = String(previous?.policy_revision || ''), current = String(next?.policy_revision || '');
    if (initiativeSupersededRevisions.has(current)) return;
    initiativePumpHealth = next;
    // A concurrent activity/Brief read can return an older queue snapshot.
    // Preserve only the early check, never a permission or the previous health.
    const scope = [next.agent_id,next.conversation_id,current].join('/');
    if (!canRequestPickup(next)) {
      pendingInitiativePickup = null;
    } else {
      if (pendingInitiativePickup?.scope !== scope) pendingInitiativePickup = null;
      if (Number.isSafeInteger(next.pickup_run_id) && next.pickup_run_id > 0) {
        const key = scope+'/'+next.pickup_run_id;
        if (!initiativePickupHints.has(key) && pendingInitiativePickup?.key !== key) {
          pendingInitiativePickup = {scope,key,expires:Date.now()+initiativeCheckMs};
        }
      }
    }
    if (/^[a-f0-9]{32}$/.test(prior) && /^[a-f0-9]{32}$/.test(current) && prior !== current) {
      initiativeSupersededRevisions.add(prior);
      if (initiativeSupersededRevisions.size > 64) initiativeSupersededRevisions.delete(initiativeSupersededRevisions.values().next().value);
    }
  }

  function initiativeRuntimeLabel(health) {
    if (initiativeError) return initiativeError;
    if ((!health || health.state === 'starting') && initiativeHealthError) return initiativeHealthError;
    if (!health) return 'Waiting for the Agent’s first status check.';
    if (initiativeSettingBusy) return 'Saving the background preparation setting.';
    if (initiativeBusy) {
      if (health?.execution_ready !== true) return 'Checking for prepared updates.';
      return health.state === 'running' ? 'The Agent is advancing background work.' : 'Checking for permitted background work.';
    }
    switch (health?.policy_reason) {
      case 'service_disabled': return 'Initiative is disabled in AI service settings.';
      case 'background_disabled': return 'Background Initiative is disabled in AI service settings.';
      case 'service_budget_exhausted': return 'The Initiative service token limit blocks background work.';
      case 'service_model_forbidden': return 'The Initiative service has no permitted model.';
      case 'service_policy_unavailable': return 'Initiative could not read its AI service settings.';
    }
    if (health.state === 'blocked' && typeof health.execution_diagnostic?.detail === 'string') return health.execution_diagnostic.detail;
    switch (health?.reason) {
      case 'automatic_startup': return 'The Agent is connecting this Chat.';
      case 'initiative_paused': return 'Agent background work is paused.';
      case 'initiative_off': return /^[a-f0-9]{32}$/.test(String(health?.policy_revision || ''))
        ? 'Agent background work is paused.' : 'The Agent is connecting this Chat.';
      case 'linked_elsewhere': return 'The Agent is following your active Chat.';
      case 'context_unavailable': return 'The Agent could not confirm access to this saved Chat.';
      case 'runtime_unavailable': return 'The Agent’s background runtime could not be checked.';
      case 'storage_unavailable': return 'Background preparation needs the current database upgrade.';
      case 'quota_exhausted': return 'Background preparation is paused because the AI allowance is exhausted.';
      case 'model_unavailable': return 'The configured AI model is unavailable for background preparation.';
      case 'route_unavailable': return 'The configured AI route cannot run background preparation.';
      case 'route_check_required': return 'The next background run will verify the execution route.';
      case 'worker_missing': return 'No background worker has been observed. This open Chat can advance permitted work.';
      case 'foreground_active': return 'Open Chat is advancing permitted work.';
      case 'worker_stale': return 'The background worker has not checked in recently. This open Chat can advance permitted work.';
      case 'worker_failed': return 'The last background worker sweep failed. This open Chat can retry permitted work.';
      case 'worker_observation_unavailable': return 'Background worker status could not be read. This open Chat can advance permitted work.';
      case 'assessment_sources_changed': return 'Sources changed during the assessment. The Agent will check again in its next review.';
      case 'assessment_unverified': return 'The last assessment did not produce a verified plan.';
      case 'public_search_unavailable': return 'The public search service could not be reached for the last research step.';
      case 'source_unavailable': return 'A source record could not be verified for the last step.';
      case 'review_failed': return 'The last background action could not be verified.';
      case 'worker_interrupted': return 'Background work was interrupted and is waiting for recovery.';
      case 'retry_scheduled': return 'The AI service was interrupted. A bounded retry is scheduled.';
      case 'reviewing': return 'The Agent is reviewing current sources.';
      case 'checked': return 'The Agent checked the current sources.';
      default:
        if (health?.state === 'off') return /^[a-f0-9]{32}$/.test(String(health?.policy_revision || ''))
          ? 'Agent background work is paused.' : 'The Agent is connecting this Chat.';
        if (health?.state === 'starting') return 'The Agent is connecting this Chat.';
        if (health?.state === 'paused') return 'Agent background work is paused.';
        if (health?.state === 'running') return 'The Agent is reviewing current sources.';
        if (health?.state === 'checked') return 'The Agent checked the current sources.';
        if (health?.state === 'waiting') return 'Background preparation is waiting for its next review.';
        return 'The Agent’s status could not be verified for this Chat.';
    }
  }

  function initiativeRuntimeStatus() {
    if (cfg.initiativeRuntime !== true || !liveState) return null;
    if (liveState.state === 'new_chat') {
      return {label:'The Agent can continue useful work after your first message saves this Chat.'};
    }
    const health = initiativeHealth();
    const failure = health?.failure_detail;
    const retrying = health?.reason === 'retry_scheduled';
    const currentFailure = (health?.state === 'failed' || retrying) && failure?.is_latest_run === true;
    const label = currentFailure
      && typeof failure.stage === 'string' && failure.stage && typeof failure.reason === 'string' && failure.reason
      ? failure.stage + '. ' + failure.reason : initiativeRuntimeLabel(health);
    const enabled = health?.enabled === true;
    const linked = health?.reason === 'linked_elsewhere' || health?.state === 'linked_elsewhere';
    const paused = (health?.paused === true || ['off','paused'].includes(health?.state))
      && /^[a-f0-9]{32}$/.test(String(health.policy_revision || ''));
    const canChange = health && (enabled && !linked || paused) && health.configuration_ready !== false
      && health.reason !== 'storage_unavailable';
    const selected = health?.knowledge_scope;
    const knowledge = !health || !enabled && !paused ? '' : (enabled && !linked ? 'Uses ' : 'When resumed, uses ')
      + initiativeScopeLabel(selected) + ' for permitted private work.';
    const verifiedAt = Date.parse(health?.last_execution_at || health?.last_checked_at || '');
    const verified = Number.isFinite(verifiedAt) ? (health?.last_execution_at ? ' Latest completed step: ' : ' Sources last checked: ')
      + new Date(verifiedAt).toLocaleString() + '.' : '';
    const assessment = health?.last_assessment;
    const decision = assessment?.outcome === 'idle' ? ' The last assessment selected no new work.'
      : assessment?.outcome === 'existing_assignments' ? ' The last assessment found work already assigned.'
      : assessment?.outcome === 'assignments_queued' && Number.isSafeInteger(assessment.queued) && assessment.queued > 0
        ? ' The last assessment queued ' + assessment.queued + (assessment.queued === 1 ? ' item.' : ' items.') : '';
    const worker = enabled && !currentFailure && health?.runner_state === 'never_seen' && !['worker_missing','foreground_active'].includes(health?.reason)
      ? ' No server worker check-in is recorded.' : '';
    const retryAt = Date.parse(failure?.retry_at || health?.retry_due_at || '');
    const failedAt = Date.parse(failure?.at || '');
    const retryStatus = retrying ? Number.isFinite(retryAt)
      ? ' Next attempt is eligible at ' + new Date(retryAt).toLocaleString() + '.'
      : ' A retry is scheduled.'
      : currentFailure && failure.status === 'failed'
        ? (Number.isFinite(failedAt) ? ' Attempt ended ' + new Date(failedAt).toLocaleString() + '.' : ' This run ended.') : '';
    const source = currentFailure ? initiativeFailureSource(failure) : null;
    const sourceStatus = source ? ` Source check: ${source.label} (${source.coverage}).` : '';
    const connectionWarning = health && health.state !== 'starting' && initiativeHealthError ? ' ' + initiativeHealthError : '';
    return {
      label, detail:(sourceStatus + retryStatus + knowledge + verified + decision + worker + connectionWarning).trim(),
      setting:canChange ? (enabled && !linked ? 'off' : 'on') : '',
      settingBusy:initiativeSettingBusy,
      retry:Boolean(initiativeHealthError) || health?.state === 'unavailable',
      retryBusy:Boolean(initiativeRetry),
      diagnostics:liveConversation() !== null
    };
  }

  const initiativeSourceLabels = {
    calendar:'Calendar',reminders:'Reminders',tasks:'Tasks',missions:'Missions',profile_calls:'Profile calls',
    meeting_prep:'Meeting preparation',orders:'Orders',campaigns:'Campaigns',rewards:'Rewards',
    transcripts:'Transcripts',screen_followup:'Shared-screen follow-ups',account_readiness:'Account setup',
    business_readiness:'Business setup',product_readiness:'Product setup',scheduling_readiness:'Scheduling setup',
    calendar_readiness:'Calendar setup',workbench_product:'Product workbench',workbench_marketing:'Marketing workbench',
    workbench_screen:'Screen workbench',workbench_mission:'Mission workbench',open_tasks:'Open tasks',
    activity_situations:'Recent activity',chat_history:'Chat history',canvas_work:'Canvas work',song_history:'Listening history',
    mission_evidence:'Mission evidence',product_context:'Product context',task_lists:'Task lists',live_context:'Live context',
    artist_research:'Artist research',topic_research:'Topic research',native_artist_research:'VP3 artist research',
    task_research:'Task research',transcript_research:'Transcript research',email_canvas:'Email Canvas',canvas:'Canvas Apps',
    office_tasks:'Office tasks',office_reminders:'Office reminders',office_calendar:'Office calendar',
    activity_context:'Activity context',gmail:'Gmail',planning:'Planning',media:'Media & Entertainment',curiosity:'Curiosity',
    casual:'Casual check-ins','connected-sites':'Connected Sites',marketing:'Marketing',media_images:'Media image source',profile:'Profile'
  };

  function initiativeFailureSource(failure) {
    if (failure?.reason_code !== 'source_unavailable' || !Object.hasOwn(initiativeSourceLabels,failure.source_family)
      || !['unavailable','limited'].includes(failure.source_coverage)) return null;
    return {label:initiativeSourceLabels[failure.source_family],coverage:failure.source_coverage};
  }

  const initiativeDebugValues = {
    state: ['unavailable','starting','off','paused','linked_elsewhere','blocked','waiting','checked','running','failed'],
    reason: ['automatic_startup','initiative_paused','initiative_off','linked_elsewhere','context_unavailable',
      'runtime_unavailable','storage_unavailable','quota_exhausted','model_unavailable','route_unavailable','route_check_required','worker_missing',
      'worker_stale','worker_failed','worker_observation_unavailable','foreground_active','assessment_sources_changed','assessment_unverified',
      'review_failed','worker_interrupted','retry_scheduled','reviewing','checked','waiting_for_review','public_search_unavailable','source_unavailable'],
    policy_reason: ['service_disabled','background_disabled','service_budget_exhausted','service_model_forbidden','service_policy_unavailable'],
    route: ['none','vp3_cloud','homeserver'],
    runner_state: ['never_seen','fresh','stale','failed','unknown'],
    outcome: ['idle','existing_assignments','assignments_queued'],
    rejection: ['output_too_large','invalid_json','invalid_envelope','invalid_job','invalid_job_sources','invalid_opportunities']
  };

  const initiativeEngagementLabels = {
    presence: {
      quiet:'Ready for an update',busy:'The browser reported Chat was busy',playing_media:'Media is playing',
      not_focused:'Chat is open without focus',not_visible:'Chat is hidden',
      other_chat:'Activity belongs to another Chat',stale:'The last activity check expired',
      no_heartbeat:'No activity check recorded',unavailable:'Activity could not be verified'
    },
    busy_reason: {
      restore:'Restoring the saved Chat',draft:'Composer contains a draft',chat_request:'A Chat request is active',
      voice_turn:'Waiting for a voice turn',voice_playback:'Agent voice is playing',
      voice_preview:'The composer shows a speech preview',restored_draft:'A saved draft was restored into the composer',
      typed_draft:'The composer contains a typed draft'
    },
    gate: {
      ready:'Chat can receive a verified result',quiet_chat_required:'Waiting for quiet, focused Chat',
      owner_turn_pending:'Waiting for the current Chat turn to finish',
      recent_proactive_post:'Waiting after a recent proactive update',
      paused:'Initiative is paused',linked_elsewhere:'Initiative is linked to another Chat',
      unavailable:'Initiative could not confirm Chat delivery'
    },
    tick: {
      completed:'Completed a step',no_work:'No eligible work on this check',blocked:'Execution is blocked',
      at_capacity:'All open-Chat worker slots are occupied',already_running:'Work is already running',
      retry_scheduled:'A retry is scheduled',schedule_unavailable:'Scheduling could not be verified',
      off:'Initiative is off',execution_no_longer_active:'The assigned step lost its claim',
      assessment_sources_changed:'Sources changed during assessment',
      assessment_unverified:'The assessment did not verify a plan',review_failed:'The assigned step failed',
      model_unavailable:'The AI request failed',quota_exhausted:'The AI allowance is exhausted',
      route_unavailable:'The required execution route is unavailable',
      public_search_unavailable:'The public search service could not be reached',
      source_unavailable:'A source record could not be verified',
      unverified:'The check ended without a verified outcome'
    },
    tick_step: {
      assessment:'Assessment',preparation:'Assigned preparation',saved_delivery:'Delivered a saved result'
    },
    coordination: {
      sources_checked:'Checked specialist sources',
      queued_work:'An existing specialist assignment is in the queue',
      queued_chat_handoff:'Queued a specialist finding for Chat',queued_private_work:'Queued private specialist work',
      queued_checkin:'Queued a casual check-in',queued_media_offer:'Queued a media suggestion',
      morning_brief_posted:'Delivered the morning brief',morning_brief_waiting:'Morning brief waiting after a recent update',
      reminder_posted:'Delivered an open-question reminder',no_candidate:'No eligible specialist action',
      handoff_already_handled:'An eligible finding was already handled',
      handoff_failed:'An eligible finding has a stopped assignment',
      handoff_cancelled:'An eligible finding has a cancelled assignment',
      handoff_paused:'An eligible finding has a paused assignment',failed:'The specialist scan failed'
    },
    scan_phase: {
      scan_setup:'Reading the scan schedule',owner_lock:'Locking the owner record',chat_access:'Verifying Chat access',
      specialist_scan:'Scanning specialist reports',queue_check:'Checking the shared queue',
      candidate_selection:'Selecting a specialist finding',checkpoint:'Saving the scan checkpoint',commit:'Committing the scan'
    },
    opportunity_check: {
      checking:'Checking sources',queued:'Queued preparation',already_handled:'No new assignment admitted',capacity:'Pending work limit reached for this category',
      no_opportunity:'No eligible opportunity in the current sources',not_ready:'Waiting for a required capability',
      blocked:'Required access is unavailable',failed:'The opportunity check failed'
    },
    opportunity_stage: {
      proposal_ready:'Canvas proposal prepared for review',draft_queued:'Handed to the Coding Agent for a private draft',
      approval_pending:'Mission proposal awaiting approval'
    },
    step: {
      'coordination.review':'Review specialist findings','chat.check_in':'Chat check-in',
      'work.prepare_private':'Prepare a private next step','calendar.read':'Calendar review',
      'tasks.read':'Task review','tasks.lists.read':'Task list review','reminders.read':'Reminder review',
      'transcripts.read':'Transcript review','topic.research':'Topic research','artist.research':'Artist research',
      'canvas.prepare':'Canvas preparation','image.prepare':'Image concept','missions.prepare':'Mission preparation',
      'missions.evidence.read':'Mission review','knowledge.search':'Knowledge search','brain.read':'Agent memory review',
      'youtube.playback_offer':'YouTube playback offer','live.context.read':'Live context review','connected-sites.scan':'Connected Sites POS scan'
    },
    specialist: {
      gmail:'Gmail',planning:'Planning',tasks:'Tasks & Lists',media:'Media & Entertainment',canvas:'Canvas Apps',curiosity:'Curiosity',casual:'Casual check-ins',
      research:'Research',eyes:'Agent Eyes','connected-sites':'Connected Sites',transcripts:'Transcriptions',
      coding:'Coding','image-generator':'Image Generator',mission:'Missions',marketing:'Marketing',commerce:'Commerce',profile:'Profile'
    },
    rule_action: {ask:'Ask in Chat',report:'Report in Chat',watch:'Keep in Top of Mind'},
    rule_trigger: {
      needs_attention:'Needs your input',opportunity:'Opportunity to advance',important:'Important change',
      waiting_owner:'Waiting on you',overdue:'Overdue',blocked:'Blocked',due_soon:'Due soon',
      completed:'Completed with a result',pending_confirmation:'Pending confirmation',conflict:'Schedule conflict',
      changed:'Schedule changed',followup:'Meeting follow-up',start_plan:'Start a plan',
      resume:'Continue listening',catalog_pick:'VP3 Music discovery',recent_search:'Relevant YouTube pick',
      watched_finding:'Finding from a watched video',listened_finding:'Finding from a played track',image_concept:'Media image concept',
      stoneward_repeat:'A track you return to on Stonefellow',idle_invitation:'Media check-ins',high_priority:'High priority',
      open_question:'Question to get to know you',open_followup:'Saved transcription follow-up',pos_attention:'A POS ticket needs attention',
      daily_sales:'Daily sales totals are available',optimization_ready:'A campaign recommendation is ready',
      setup_blocker:'Campaign setup needs attention',campaign_outcome:'Verified campaign outcome available',
      needs_owner:'Visitor needs your reply',open_conversation:'Open Profile conversation',missed_call:'Missed Profile call',
      reviewed_followup:'Reviewed Profile follow-up',activity:'Profile activity'
    },
    scan_disposition: {
      native_presentation:'The existing visitor, call, task, or morning briefing presentation owns this update',
      shared_question:'Grouped with the same question from another specialist',
      queued:'Queued for Chat',existing_handoff:'Already queued for Chat',handoff_pending:'Held behind an assignment for this specialist',
      already_handled:'Skipped because the finding was already handled',
      dedupe_conflicts:'Skipped because a matching assignment was already recorded',
      handoff_failed:'Held because the matching assignment failed',
      handoff_cancelled:'Skipped because the matching assignment was cancelled',
      handoff_paused:'Held because the matching assignment is paused',
      quiet_chat_required:'Held until Chat is quiet',owner_turn_pending:'Held until the current Chat turn finishes',
      recent_proactive_post:'Held after a recent proactive update',playing:'Held while Media is playing',
      cooldown:'Held after a recent Media suggestion',new_activity_required:'Held until there is fresh activity',
      already_offered:'Skipped because the offer already appeared',
      route_unavailable:'Held because the required execution route is unavailable',
      observe_only:'Observed on a source-check pass',next_scan:'No assignment selected for this finding on this pass',
      transcript_history:'Kept in Transcriptions because the saved analysis is older',
      question_spacing:'Held for an active Chat turn, quiet settings or a recent question on this subject',
      transcript_pacing:'Waiting after a recent Transcriptions post'
    },
    post_source: {initiative:'Top of Mind',gmail:'Gmail',coding:'Coding'},
    post_result: {
      question:'Question',report:'Report',draft:'Draft',research:'Research result',check_in:'Check-in',
      playback_offer:'Playback offer',inbox_update:'Inbox update',followthrough:'Follow-up',
      morning_brief:'Morning brief',reminder:'Open-question reminder',
      canvas_draft:'Canvas draft',canvas_proposal:'Canvas proposal',image_concept:'Image concept'
    },
    status: {
      queued:'Queued',approved:'Queued',executing:'Working',completed:'Completed',failed:'Failed',
      paused:'Paused',cancelled:'Cancelled',interrupted:'Claim expired'
    },
    delivery: {
      pending:'Waiting to post in Chat',private:'Saved privately',withheld:'Withheld during verification',
      delivered:'Posted in Chat'
    },
    delivery_reason: {
      private:'This assignment was for private work',specialist_report:'Saved in the specialist report',
      native_presentation:'The existing visitor, call, task, or morning briefing presentation owns this update',
      source_changed:'Source records changed before delivery',
      policy_changed:'Initiative settings changed',rule_changed:'The current Top of Mind rule changed',
      duplicate:'The update was already reported',meeting_changed:'The meeting changed before delivery',
      result_unavailable:'The saved result could not be verified',speech_only:'Reserved for spoken delivery',
      delivery_held:'Waiting to retry delivery',
      public_topic_unavailable:'The topic could not be turned into a public research query',
      transcript_history:'Kept in Transcriptions because the saved analysis is older',
      question_spacing:'Held for an active Chat turn, quiet settings or a recent question on this subject',
      transcript_pacing:'Waiting after a recent Transcriptions post'
    }
  };

  // Use one redacted projection for the specialist inspector and Copy report.
  function findingDecisionRows(summary,time,role='') {
    if(summary==null)return role?[]:[['Chat decisions','Could not verify the decision history']];
    const valid=n=>Number.isSafeInteger(n)&&n>=0&&n<=256;
    const {reviewed,posted,held}=summary;
    if(![reviewed,posted,held,summary.private].every(valid)||posted+held+summary.private!==reviewed||
      !Array.isArray(summary.rows))return [];
    const states={posted:'Posted',held:'Held',private:'Private',pending:'Queued',withdrawn:'Withdrawn',superseded:'Replaced'};
    const why={
      posted:'Saved to Chat',owner_choice:'Your preference or earlier decision applies',
      composing:'Waiting for you to finish writing',quiet:'Waiting for quiet hours to end',
      question_spacing:'Waiting after a recent Chat post about this subject or a burst of questions',source_changed:'Source or access changed',
      awaiting_evidence:'Waiting for current source evidence',delivery_unavailable:'Chat delivery unavailable',
      unchanged:'Already offered for this finding',capture_deadline:'A capture deadline needs a decision',
      review_finding:'Verified finding awaits a final source check',expired:'Review window ended',
      destination_changed:'Chat or agent settings changed',private_review:'No matching Chat rule for this review',
      low_priority:'Below the Chat priority threshold',informational:'Informational review only',
      monitoring:'Monitoring for a change',elapsed:'The deadline passed',unverified:'Delivery could not be verified'
    };
    const names=new Map(debugSpecialists);
    const rows=role?[]:[['Chat decisions',reviewed+' reviewed · '+posted+' posted · '+held+' waiting · '+summary.private+' kept out of Chat']];
    let reported=0;
    for(const row of summary.rows.slice(0,40)){
      if(!names.has(row?.role)||(role&&role!==row.role)||!Object.hasOwn(states,row.status)||!Object.hasOwn(why,row.reason)||
        (row.status==='posted')!==(row.reason==='posted')||!Number.isSafeInteger(row.run_id)||row.run_id<1||
        !Number.isSafeInteger(row.at)||row.at<1||row.at>=1e11)continue;
      const when=time(new Date(row.at*1000).toISOString());
      const timing=[];
      if(['held','pending'].includes(row.status)){
        const epoch=n=>Number.isSafeInteger(n)&&n>0&&n<1e11;
        if(Number.isSafeInteger(row.review_age_seconds)&&row.review_age_seconds>=0)
          timing.push('Last checked '+row.review_age_seconds+'s ago');
        if(epoch(row.next_eligible_at)&&row.pause!=='composing')
          timing.push('Eligible after '+time(new Date(row.next_eligible_at*1000).toISOString()));
        if(epoch(row.next_check_at))timing.push('Worker recheck '+time(new Date(row.next_check_at*1000).toISOString()));
      }
      rows.push([role?'Chat decision':names.get(row.role)+' · Run '+row.run_id,
        [states[row.status],why[row.reason],role?'Run '+row.run_id:'',when,...timing].filter(Boolean).join(' · ')]);
      if(++reported>=(role?3:reviewed))break;
    }
    if(!role&&reported<reviewed)rows.push(['Decision history',reported+' recent decisions shown out of '+reviewed+' reviewed']);
    return rows;
  }

  function providerProofRows(proof,time,accountOnly=false){
    const status={verified:'Recent background response verified',unverified:'No matching background receipt',
      blocked:'Cloud verification blocked',fallback:'Fallback responded · Primary still unverified',
      failure:'Latest provider evidence shows a failure',stale:'No recent background receipt'};
    const routes={vp3_cloud:'VP3 Cloud',homeserver:'HomeServer',unavailable:'Route unavailable',pending:'Route check pending'};
    const delivery={assessment:'Assessment saved',posted:'Private Chat post verified',private:'Private work',pending:'Delivery pending',
      withheld:'Delivery withheld',unverified:'No linked Chat post verified'};
    if(!proof||!Object.hasOwn(status,proof.status)||!Object.hasOwn(routes,proof.selected_route)||proof.window_seconds!==2700)
      return accountOnly?[]:[['Background provider','Proof unavailable']];
    const ref=v=>typeof v==='string'&&/^[a-f0-9]{24}$/.test(v);
    const stamp=v=>Number.isSafeInteger(v)&&v>0&&v<1e11?time(new Date(v*1000).toISOString()):'';
    const saved=proof.saved===true&&ref(proof.operation_ref)&&stamp(proof.last_success_epoch)&&
      ['openai','anthropic'].includes(proof.provider)&&proof.selected_route==='vp3_cloud';
    const state=['verified','fallback'].includes(proof.status)&&!saved?'unverified':proof.status;
    const provider=value=>value==='openai'?'OpenAI':value==='anthropic'?'Anthropic':'';
    const route=proof.selected_route;
    const rows=accountOnly?[]:[['Background provider',routes[route]+' · '+(route==='pending'?'The next background run checks availability':
      route==='homeserver'?'Cloud verification skipped':status[state])]];
    const policy=proof.cloud_policy;
    const slots=['primary','fallback'].filter(slot=>provider(policy?.[slot])).map(slot=>slot+' '+provider(policy[slot]));
    const mode=policy?.mode==='inherit'?'Inherits the default route':policy?.mode==='unavailable'?'Unavailable':
      policy?.mode==='configured'?slots.join(' · '):'';
    if(mode)rows.push(['Initiative cloud policy',mode]);
    // Account-level events cannot identify the credential used for this Chat,
    // prove a specific job recovered or establish current key health.
    const results={success:'response received',auth:'credential rejected',rate:'rate limited',credit:'credit exhausted',unavailable:'unavailable'};
    for(const [service,label] of [['conversation','Chat'],['initiative','Initiative']]){
      const event=proof.account_cloud_history?.[service];
      if(!provider(event?.provider)||!stamp(event.at)||!Object.hasOwn(results,event.result))continue;
      rows.push(['Last automatic '+label+' cloud attempt on this account',[provider(event.provider),results[event.result],
        stamp(event.at),event.switched===true?'provider switched':'',stamp(event.until)?'recorded cooldown until '+stamp(event.until):'']
        .filter(Boolean).join(' · ')]);
    }
    if(accountOnly)return rows;
    const prior=proof.prior_cloud_response;
    if(route==='pending'&&provider(prior?.provider)&&stamp(prior.at)&&ref(prior.operation_ref))
      rows.push(['Previous background response in this Chat',[provider(prior.provider),stamp(prior.at),prior.operation_ref].join(' · ')]);
    if(saved&&Object.hasOwn(delivery,proof.delivery))rows.push(['Last confirmed response',
      [provider(proof.provider),stamp(proof.last_success_epoch),delivery[proof.delivery],proof.operation_ref].join(' · ')]);
    if(ref(proof.failure_operation_ref)&&stamp(proof.last_failure_epoch))rows.push(['Last failed attempt',
      [provider(proof.failure_provider),stamp(proof.last_failure_epoch),proof.failure_operation_ref].filter(Boolean).join(' · ')]);
    const categories=['credential','billing','access','model','quota','rate_limit','configuration','other'];
    const n=value=>Number.isSafeInteger(value)&&value>=0&&value<=100;
    if(n(proof.receipt_count)&&categories.every(code=>n(proof.failures?.[code])))
      rows.push(['Provider history · 45 min',proof.receipt_count+' receipts sampled · failures by cause · '+
        categories.map(code=>code.replaceAll('_',' ')+' '+proof.failures[code]).join(' · ')]);
    return rows;
  }

  function initiativeEngagementRows(engagement,time) {
    const label = (group,value) => typeof value === 'string' && Object.hasOwn(initiativeEngagementLabels[group],value)
      ? initiativeEngagementLabels[group][value] : '';
    const id = value => Number.isSafeInteger(value) && value > 0;
    const rows = [
      ['Chat presence',label('presence',engagement.presence) || 'Unavailable'],
      ['Chat delivery',label('gate',engagement.gate) || 'Unavailable']
    ];
    if(Object.hasOwn(engagement,'provider_proof'))rows.push(...providerProofRows(engagement.provider_proof,time));
    if (label('busy_reason',engagement.busy_reason)) rows.push(['Reported busy reason',label('busy_reason',engagement.busy_reason)]);
    if (engagement.specialist_gate === 'ready') rows.push(['Specialist delivery','Chat can receive a verified specialist handoff']);
    if (Number.isSafeInteger(engagement.presence_age_seconds) && engagement.presence_age_seconds >= 0
      && engagement.presence_age_seconds <= 3600) rows.push(['Chat activity recorded',engagement.presence_age_seconds + ' seconds ago']);
    const tick = engagement.latest_tick;
    const tickAt = time(tick?.at);
    const tickUnavailable = engagement.tick_checked === false || (engagement.tick_checked !== true
      && engagement.presence === 'unavailable' && engagement.gate === 'unavailable');
    rows.push(['Last open-Chat check',tickAt !== '—' ? tickAt : tickUnavailable ? 'Could not verify' : 'None recorded']);
    if (label('tick',tick?.reason)) rows.push(['Open-Chat check result',label('tick',tick.reason)]);
    if (label('tick_step',tick?.step)) rows.push(['Open-Chat step',label('tick_step',tick.step)]);
    if (id(tick?.run_id)) rows.push(['Open-Chat step run',tick.run_id]);
    if (label('coordination',tick?.coordination?.outcome)) {
      rows.push(['Specialist scheduling',label('coordination',tick.coordination.outcome)]);
      if (time(tick.coordination.at) !== '—') rows.push(['Last specialist scheduling check',time(tick.coordination.at)]);
      const failure = tick.coordination.failure;
      if (label('scan_phase',failure?.phase)) rows.push(['Specialist scan failed while',label('scan_phase',failure.phase)]);
      if (/^[a-z][a-z0-9_]{0,40}$/.test(failure?.code || '')) rows.push(['Specialist scan code',failure.code]);
      if (/^[A-Z0-9]{5}$/.test(failure?.sqlstate || '')) {
        rows.push(['Database error code',failure.sqlstate + (id(failure.database_code) && failure.database_code <= 65535 ? ' / ' + failure.database_code : '')]);
      }
      if (/^[a-z0-9-]{1,96}\.php$/.test(failure?.file || '') && id(failure.line)) {
        rows.push(['Specialist scan location',failure.file + ':' + failure.line]);
      }
    }

    if(Object.hasOwn(engagement,'chat_decisions'))rows.push(...findingDecisionRows(engagement.chat_decisions,time));
    const reviews=engagement.role_reviews;
    if(reviews?.roles){
      const count=value=>Number.isSafeInteger(value)&&value>=0?String(value):'—';
      const eligible=debugSpecialists.filter(([id])=>['eligible','coordinator'].includes(reviews.authority?.[id]?.review));
      if(eligible.length&&reviews.decisions!==null){
        const records=eligible.map(([id])=>reviews.decisions?.[id]);
        const validated=records.filter(r=>r?.decision_validated===true).length;
        const missing=records.filter(r=>!r).length;
        rows.push(['Latest OB1 decisions',validated+' validated · '+(records.length-validated-missing)+' unvalidated · '+missing+' without a receipt']);
      }
      if(Number.isSafeInteger(reviews.worker_overdue)){
        rows.push(['Worker queue',count(reviews.worker_overdue)+' eligible now · '+count(reviews.oldest_worker_wait_seconds)+'s longest delay · '+
          count(reviews.inspecting)+' checking · '+count(reviews.retrying)+' scheduled retries']);
      }
      rows.push(['Specialist reviews',count(reviews.overdue)+' awaiting full coverage · '+count(reviews.oldest_wait_seconds)+'s oldest wait for full coverage · '+
        count(reviews.awaiting_ob1)+' awaiting OB1 · '+count(reviews.invalid)+' damaged records']);
      if(Number.isSafeInteger(reviews.inactive))rows.push(['Last inspection results',count(reviews.complete)+' complete · '+
        count(reviews.partial)+' partial · '+count(reviews.inactive)+' inactive sources · '+count(reviews.failed)+' read failures'+
        (reviews.queue_only?' · '+count(reviews.queue_only)+' queue only':'')+(reviews.unobserved?' · '+count(reviews.unobserved)+' unobserved':'')]);
      if(Number.isSafeInteger(reviews.active_overdue))rows.push(['Excluding inactive sources',
        count(reviews.active_overdue)+' past due for full coverage · '+count(reviews.oldest_active_wait_seconds)+'s oldest wait']);
      for(const [family] of debugSpecialists){
        const decision=reviews.decisions?.[family];
        const lines=reviewDecisionLines(reviews,family);
        const triggers=lines.filter(line=>line.startsWith('Rule · '));
        if(triggers.length)rows.push([label('specialist',family)+' trigger rules',triggers.map(line=>line.slice(7)).join(' · ')]);
        if(decision?.decision_status)rows.push([label('specialist',family)+' decision',
          lines.filter(line=>/^(Decision status|Subject |Assignments |Engagement )/.test(line)).join(' · ')]);
        const check=reviews.roles[family];
        if(!check)continue;
        const details=reviewDetails(check);
        if(details.length)rows.push([label('specialist',family)+' review',details.map(([k,v])=>k+' '+v).join(' · ')]);
      }
    }else if(reviews===null)rows.push(['Specialist reviews','Review records unavailable']);
    if(engagement.owner_review?.failure)rows.push(['Task history',specialistFaultDetail(engagement.owner_review.failure)]);
    for(const [id,name] of debugSpecialists){
      const owner=engagement.owner_review?.roles?.[id],intro=reviews?.onboarding?.[id];
      const details=debugHistory(owner?.history);
      const info=[owner?.state,intro?.label,specialistFaultDetail(intro?.failure),...details.map(([k,v])=>k+' '+v)].filter(Boolean);
      if(info.length)rows.push([name+' activity',info.join(' · ')]);
    }
    for(const item of (Array.isArray(engagement.card_history)?engagement.card_history:[])){
      if(!debugDashboardId(item.message_id)||!debugSpecialists.some(([id])=>item.specialist===id))continue;
      rows.push(['Saved card '+item.message_id,[item.specialist,item.kind,item.display,item.copy]
        .filter(v=>/^[a-z][a-z0-9_-]{0,40}$/.test(v||'')).concat(initiativeDebugTime(item.at)).join(' · ')]);
    }
    if(engagement.review_fault)rows.push(['Review failure',specialistFaultDetail(engagement.review_fault)]);
    const reminders=engagement.reminder_checks;
    if(reminders?.failure)rows.push(['Reminder check',specialistFaultDetail(reminders.failure)]);
    if(Array.isArray(reminders?.items))for(const item of reminders.items.slice(0,12)){
      if(!Number.isSafeInteger(item.series)||!Number.isSafeInteger(item.occurrence))continue;
      const schedule=[item.repeat_label,item.schedule_zone].filter(Boolean).join(' · ');
      const fields=[item.state,schedule?'Schedule '+schedule:'',item.message?'Chat #'+item.message:'No linked post',
        Number.isSafeInteger(item.deliveries)?item.deliveries+' delivery events':''];
      for(const [field,label] of [['scheduled_at','Scheduled'],['wake_at','Wake'],['notified_at','Notified'],['presented_at','Presented'],['next_at','Next repeat']]){
        if(item[field])fields.push(label+' '+initiativeDebugTime(item[field]));
      }
      rows.push(['Reminder #'+item.series+' · Occurrence #'+item.occurrence,fields.filter(Boolean).join(' · ')]);
    }
    const scan = engagement.specialist_scan;
    if (time(scan?.at) !== '—') {
      rows.push(['Specialist counts','Findings and rule matches are from the saved scan below.']);
      rows.push(['Last completed specialist scan',time(scan.at)]);
      const coverageLabels = {ready:'Checked',limited:'Partially checked',unavailable:'Could not check',unconfigured:'Source inactive for this Chat'};
      const mediaNotes = {quiet_chat_required:'Waiting for quiet Chat',playing:'Media is playing',cooldown:'Waiting after a recent suggestion',
        report_only:'Available in the specialist report',new_activity_required:'Waiting for a new Chat turn',already_offered:'Current suggestions were already offered',
        no_playable_sources:'No playable track, resume, or saved YouTube suggestion found',
        ready:'Offer eligible for Chat',disabled:'Media check-ins are off',idle_spacing:'Waiting for the quiet period',
        owner_turn_pending:'Waiting for the current Chat turn',recent_proactive_post:'Waiting after a recent Agent post',
        verification_unavailable:'Activity could not be verified',handoff_pending:'A Media offer is already queued',
        handoff_stopped:'The last Media offer stopped before delivery'};
      const curiosityNotes = {candidate:'Question found and waiting for selection',ready:'A question can be posted',
        handoff_pending:'A Curiosity question is already queued',quiet_chat_required:'Waiting for quiet Chat',playing:'Media is playing',
        owner_turn_pending:'Waiting for the current Chat turn',recent_proactive_post:'Waiting after a recent proactive update',
        awaiting_reply:'Earlier question still open. Continuing to explore other topics.',no_question:'No current question',higher_priority:'Higher-priority work is queued',
        report_only:'The last scan kept questions in the Curiosity report',already_offered:'This question already appeared in Chat'};
      for (const [family] of debugSpecialists) {
        const result = scan.specialists?.[family];
        if (!Object.hasOwn(coverageLabels,result?.coverage)) continue;
        const details = [coverageLabels[result.coverage]];
        if (Number.isSafeInteger(result.found) && result.found >= 0 && result.found <= 100 && ['ready','limited'].includes(result.coverage)) {
          details.push(`${result.found} current ${result.found === 1 ? 'finding' : 'findings'}`);
        }
        for (const [key,suffix] of [['chat_matches','matched Chat rules'],['queued','queued']]) {
          if (Number.isSafeInteger(result[key]) && result[key] > 0 && result[key] <= 100) details.push(`${result[key]} ${suffix}`);
        }
        if (['storage_error','invalid_internal_type','invalid_data','access_changed','code_error','verification_unavailable',
          'storage_unavailable','provider_unavailable'].includes(result.failure)) details.push(result.failure);
        const mediaGate=result.handoff_gate || result.offer_gate;
        if (family === 'media' && Object.hasOwn(mediaNotes,mediaGate)) details.push(mediaNotes[mediaGate]);
        if (family === 'curiosity' && Object.hasOwn(curiosityNotes,result.offer_gate)) {
          const conflicting = result.offer_gate === 'report_only' && Number.isSafeInteger(result.chat_matches) && result.chat_matches > 0;
          details.push(conflicting ? 'Saved scan reported conflicting routing information' : curiosityNotes[result.offer_gate]);
        }
        const specialist = label('specialist',family);
        rows.push([specialist,details.join(' · ')]);
        if (Array.isArray(result.dispositions)) {
          let count = 0;
          for (const match of result.dispositions.slice(0,120)) {
            const rule = family === 'transcripts' && match?.trigger === 'open_question'
              ? 'Unanswered transcription question' : label('rule_trigger',match?.trigger);
            const action = label('rule_action',match?.action);
            const reason = label('scan_disposition',match?.reason);
            if (rule && ['ask','report'].includes(match.action) && action && reason) {
              rows.push([`${specialist} match ${++count}`,[rule,action,reason].join(' · ')]);
            }
          }
        }
      }
    }
    if (['ask','watch'].includes(engagement.curiosity_rule)) {
      rows.push(['Current Curiosity Chat rule',label('rule_action',engagement.curiosity_rule)]);
    }

    for (const [lane,name] of [['app_suggestions','App Suggestions'],['research','Research'],['missions','Missions'],['media_images','Media image concepts'],
      ['curiosity_analysis','Curiosity'],['brainstorm','Brainstorm']]) {
      const check = engagement.opportunity_checks?.[lane];
      if (!label('opportunity_check',check?.state)) continue;
      const checkedAt = time(check.at);
      const details = [label('opportunity_check',check.state)];
      if (checkedAt !== '—') details.push('Attempt ' + checkedAt);
      if (check.verified_at && time(check.verified_at) !== '—') details.push('Last completed check ' + time(check.verified_at));
      rows.push([name + ' opportunity check',details.join(' · ')]);
      if (['source_check','opportunity_check'].includes(check.failure?.phase)) {
        rows.push([name + ' failed while',check.failure.phase === 'source_check' ? 'Checking current sources' : 'Evaluating opportunities']);
        rows.push(...initiativeDebugCheckRows(check.failure,name + ' check code',name + ' database code'));
      }
      const assignment = check.assignment;
      if (id(assignment?.run_id)) {
        const outcome = [label('status',assignment.status),label('opportunity_stage',assignment.opportunity_stage),
          label('delivery',assignment.delivery)].filter(Boolean);
        rows.push([name + ' latest assignment',[`Run ${assignment.run_id}`,...outcome].join(' · ')]);
      }
    }

    const work = engagement.latest_preparation;
    if (id(work?.run_id)) {
      const step = label('step',work.step) || 'Private preparation';
      const specialist = label('specialist',work.specialist);
      rows.push(['Latest assignment',specialist ? specialist + ' · ' + step : step]);
      rows.push(['Assignment run',work.run_id]);
      if (id(work.action_id)) rows.push(['Assignment action',work.action_id]);
      if (label('status',work.status)) rows.push(['Assignment status',label('status',work.status)]);
      if (id(work.attempt)) rows.push(['Assignment attempt',work.attempt]);
      if (time(work.at) !== '—') rows.push(['Assignment updated',time(work.at)]);
      if (time(work.heartbeat_at) !== '—') rows.push(['Assignment heartbeat',time(work.heartbeat_at)]);
      if (time(work.lease_expires_at) !== '—') rows.push(['Assignment claim expires',time(work.lease_expires_at)]);
      if (time(work.eligible_at) !== '—') rows.push(['Next eligible attempt',time(work.eligible_at)]);
      if (label('delivery',work.delivery)) rows.push(['Assignment delivery',label('delivery',work.delivery)]);
      if (label('delivery_reason',work.delivery_reason)) rows.push(['Delivery reason',label('delivery_reason',work.delivery_reason)]);
      if (id(work.message_id)) rows.push(['Assignment Chat message',work.message_id]);
    } else rows.push(['Latest assignment',engagement.preparation_checked === false
      ? 'Could not verify' : 'None recorded for this Chat and settings']);

    const handoffStates = {queued:'Queued for Chat',working:'Preparing the Chat handoff',waiting:'Waiting to post in Chat',
      posted:'Posted in Chat',blocked:'Blocked',skipped:'Skipped',unverified:'Could not verify'};
    const handoffReasons = {
      assignment_queued:'Waiting for a worker to claim the assignment',
      assignment_running:'The shared Top of Mind worker has an active claim',
      claim_expired:'The worker claim expired',assignment_paused:'The assignment is paused',
      assignment_cancelled:'The assignment was cancelled',assignment_failed:'The assignment failed before delivery',
      ready:'Prepared and eligible for delivery',saved_message:'Verified against the saved Chat message',playing:'Media is playing'
    };
    const replyStates = {open:'Awaiting your reply',discussed:'Reply recorded',deferred:'Follow-up deferred',
        queued:'Follow-up queued',stale:'Finding changed',declined:'Declined',owner_resolved:'Marked resolved by owner',completed:'Follow-up completed'};
    for (const [family] of debugSpecialists) {
      const handoff = engagement.specialist_handoffs?.[family];
      if (!id(handoff?.run_id) || !Object.hasOwn(handoffStates,handoff.state)) continue;
      const details = [handoffStates[handoff.state]];
      const reason = Object.hasOwn(handoffReasons,handoff.reason) ? handoffReasons[handoff.reason] :
        label('delivery_reason',handoff.reason) || label('gate',handoff.reason);
      if (reason) details.push(reason);
      details.push('Run ' + handoff.run_id);
      if (id(handoff.message_id)) details.push('Message ' + handoff.message_id);
      if (Object.hasOwn(replyStates,handoff.reply_state)) details.push(replyStates[handoff.reply_state]);
      rows.push([label('specialist',family) + ' Chat handoff',details.join(' · ')]);
    }

    const post = debugVerifiedPosts(engagement)[0];
    if (id(post?.message_id) && time(post.at) !== '—') {
      rows.push(['Last proactive Chat post',time(post.at) + ' · Message ' + post.message_id]);
      if (id(post.run_id)) rows.push(['Last proactive post run',post.run_id]);
      const source = label('specialist',post.specialist) || label('post_source',post.source);
      if (source) rows.push(['Last proactive post source',source]);
      if (label('post_result',post.result)) rows.push(['Last proactive post type',label('post_result',post.result)]);
      if (post.result === 'reminder' && id(post.original_message_id)) {
        const priority = {high:'High',normal:'Normal',low:'Low'};
        rows.push(['Original question','Message ' + post.original_message_id]);
        if (Object.hasOwn(priority,post.priority)) rows.push(['Reminder priority',priority[post.priority]]);
      }
      if (post.includes_gmail === true && post.specialist !== 'gmail') rows.push(['Last proactive post also used','Gmail']);
    } else rows.push(['Last proactive Chat post',engagement.post_checked === false || engagement.last_post
      ? 'Could not verify' : 'None recorded in this Chat']);
    return rows;
  }

  function initiativeLearningRows(history) {
    if (!history || history.state === 'unlinked') return [];
    const epoch = value => Number.isSafeInteger(value) && value > 0 && value < 1e11
      ? initiativeDebugTime(new Date(value * 1000).toISOString()) : '—';
    const rows = [['Invitations',history.outcome || 'Review unavailable']];
    if (history.next_at > Date.now()/1000) rows.push(['Next eligible time',epoch(history.next_at)]);
    for (const review of (Array.isArray(history.reviews) ? history.reviews.slice(0,6) : [])) {
      const origin = Array.isArray(review.considered) ? review.considered : [];
      const chosen = Array.isArray(review.selected) ? review.selected : [];
      rows.push(['Run '+review.run, [review.outcome,epoch(review.at)].join(' · ')]);
      rows.push(['Considered',origin.join(', ') || 'No eligible activity']);
      const coverage = Object.entries(review.coverage || {}).map(([id,state]) => id+' '+state);
      if (coverage.length) rows.push(['Source checks',coverage.join(' · ')]);
      if (review.connected) rows.push(['Possible connections',review.connected]);
      if (chosen.length) rows.push(['Selected',chosen.join(' + ')]);
      if (review.message_id) rows.push(['Posted',['Message '+review.message_id,review.format,review.presentation].filter(Boolean).join(' · ')]);
    }
    return rows;
  }

  function initiativeDebugCheckRows(diagnostic, checkLabel, databaseLabel) {
    const rows = [];
    if (['storage_error','storage_schema','storage_contention','storage_duplicate','storage_collation','invalid_internal_type','invalid_data',
      'access_changed','state_changed','verification_unavailable','code_error','unconfirmed'].includes(diagnostic?.code)) {
      rows.push([checkLabel,diagnostic.code]);
      if(diagnostic.code==='storage_schema')rows.push(['Database setup','A required table or column is missing. Check the VP3 database upgrade.']);
    }
    if (/^[A-Z0-9]{5}$/.test(diagnostic?.sqlstate || '')) {
      const code = Number.isSafeInteger(diagnostic.database_code) && diagnostic.database_code >= 1 && diagnostic.database_code <= 65535
        ? ' / ' + diagnostic.database_code : '';
      rows.push([databaseLabel,diagnostic.sqlstate + code]);
    }
    return rows;
  }

  function initiativeDebugTime(value) {
    if (typeof value !== 'string' || !/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d{3})?(?:Z|[+-]\d\d:\d\d)$/.test(value)) return '—';
    const date = new Date(value);
    return Number.isFinite(date.getTime()) ? date.toLocaleString(undefined,{dateStyle:'medium',timeStyle:'long'}) : '—';
  }

  function browserVoiceDebugSnapshot() {
    try {
      const snapshot = window.VP3VoiceDiagnostics?.snapshot?.();
      const chat = window.STONEFELLOW_CHAT_CONTINUITY_V87 || window.STONEFELLOW_CHAT_CONTINUITY;
      const queue = chat?.proactiveVoiceStatus?.();
      return snapshot || queue ? {...snapshot,queue} : null;
    } catch (_error) {
      return null;
    }
  }

  function browserVoiceTraceLine(record, includeMessage = true) {
    const state = record?.state;
    if (typeof state !== 'string' || !/^[a-z][a-z0-9_]{0,47}$/.test(state)) return '';
    const label = record.code === 'post_expired' ? 'Expired' : state[0].toUpperCase() + state.slice(1).replaceAll('_',' ');
    const detail = typeof record.detail === 'string' ? record.detail.replace(/[\x00-\x1f\x7f]/g,' ').trim().slice(0,240) : '';
    const message = includeMessage && Number.isSafeInteger(record.messageId) && record.messageId > 0 ? `Message ${record.messageId}` : '';
    const at = initiativeDebugTime(record.at);
    return [label,detail,message,at === '—' ? '' : at].filter(Boolean).join(' · ');
  }

  function browserVoicePending(snapshot) {
    const pending = snapshot?.queue?.pending;
    return Array.isArray(pending) ? pending.slice(0,8).filter(row =>
      Number.isSafeInteger(row?.messageId) && row.messageId > 0 && ['queued','waiting','retrying'].includes(row.state)
    ) : [];
  }

  function browserVoiceQueueLine(row) {
    const attempts = Number.isSafeInteger(row.attempts) && row.attempts > 0 ? row.attempts : 0;
    const reason = typeof row.reason === 'string' ? window.VP3VoiceDiagnostics?.describe?.(row.reason) : '';
    const state = attempts || row.state === 'retrying' ? 'Retry pending' : row.state === 'waiting' ? 'Held' : 'Queued';
    const expires = Number.isSafeInteger(row.expiresAt) && row.expiresAt > 0 && row.expiresAt < Date.now() + 300000
      ? new Date(row.expiresAt).toLocaleTimeString() : '';
    return [state,reason,attempts ? `Retries ${attempts}` : '',expires ? `Expires ${expires}` : ''].filter(Boolean).join(' · ');
  }

  function browserVoiceForMessage(snapshot,messageId) {
    if (!Number.isSafeInteger(messageId) || messageId < 1) return '';
    const pending = browserVoicePending(snapshot).find(row => row.messageId === messageId);
    if (pending) return browserVoiceQueueLine(pending);
    const post = Array.isArray(snapshot?.posts) ? snapshot.posts.find(row => row?.messageId === messageId) : null;
    const trace = post?.announcement?.at(-1) || (Array.isArray(snapshot?.timeline?.announcement)
      ? snapshot.timeline.announcement.filter(record => record?.messageId === messageId).at(-1) : null);
    if (snapshot?.queue?.activeMessageId === messageId && !['starting','speaking','completed'].includes(trace?.state)) return 'Voice turn in progress';
    const label = browserVoiceTraceLine(trace,false);
    return label && ['queued','waiting','retrying'].includes(trace?.state) ? 'Last observed · ' + label : label;
  }

  function browserVoiceDebugLines(snapshot) {
    const timeline = snapshot?.timeline;
    const replies = Array.isArray(timeline?.reply) ? timeline.reply.slice(-6) : [];
    const messageId = snapshot?.announcement?.messageId;
    const proactiveReplies = replies.filter(entry => messageId > 0 && entry?.messageId === messageId);
    const greetingReplies = replies.filter(entry => entry && !entry.messageId);
    const channels = [
      ['Page Auto Greet',snapshot?.greeting,timeline?.greeting],
      ['Proactive announcement',snapshot?.announcement,timeline?.announcement],
      ['Voice reply window',proactiveReplies.at(-1),proactiveReplies]
    ];
    if (greetingReplies.length) channels.splice(1,0,['Page greeting reply window',greetingReplies.at(-1),greetingReplies]);
    const lines = ['Voice in this browser'];
    if(snapshot?.microphone)lines.push('Last Listen failure: '+browserVoiceTraceLine(snapshot.microphone,false));
    for (const [label,record,events] of channels) {
      const latest = browserVoiceTraceLine(record);
      const unavailable = snapshot ? 'No attempt recorded.' : 'Browser trace unavailable.';
      lines.push(`${label}: ${latest || unavailable}`);
      if (!Array.isArray(events)) continue;
      const previous = events.slice(-6).map(record => browserVoiceTraceLine(record)).filter(entry => entry && entry !== latest);
      for (const entry of previous.slice(-3)) lines.push(`  Earlier: ${entry}`);
    }
    const pending = browserVoicePending(snapshot);
    const active = snapshot?.queue?.activeMessageId;
    const activeMessage = Number.isSafeInteger(active) && active > 0 ? active : null;
    if (snapshot?.queue) {
      lines.push(`Announcement queue: ${pending.length} waiting${activeMessage ? ` · Active message ${activeMessage}` : ''}`);
      for (const row of pending) lines.push(`  Message ${row.messageId}: ${browserVoiceQueueLine(row)}`);
    }
    const posts = Array.isArray(snapshot?.posts) ? snapshot.posts.slice(-4).reverse() : [];
    if (posts.length) {
      lines.push('Recent browser voice traces by Chat message');
      for (const post of posts) {
        if (!Number.isSafeInteger(post?.messageId) || post.messageId < 1) continue;
        const announcement = browserVoiceTraceLine(post.announcement?.at(-1),false);
        const reply = browserVoiceTraceLine(post.reply?.at(-1),false);
        if (announcement) lines.push(`  Message ${post.messageId}: ${announcement}`);
        if (reply) lines.push(`  Message ${post.messageId} reply: ${reply}`);
        const earlier = browserVoiceTraceLine(post.announcement?.at(-2),false);
        if (earlier) lines.push(`    Earlier: ${earlier}`);
      }
    }
    return lines;
  }

  function debugPostIdentity(post) {
    if (!Number.isSafeInteger(post?.message_id) || post.message_id < 1 || initiativeDebugTime(post.at) === '—') return '';
    const source = initiativeEngagementLabels.specialist[post.specialist] || initiativeEngagementLabels.post_source[post.source];
    const run = Number.isSafeInteger(post.run_id) && post.run_id > 0 ? `Run ${post.run_id}` : '';
    const type = initiativeEngagementLabels.post_result[post.result];
    return [typeof source === 'string' ? source : '',typeof type === 'string' ? type : '',run,
      `Message ${post.message_id}`,initiativeDebugTime(post.at)].filter(Boolean).join(' · ');
  }

  // last_post can identify a row even when the server could not verify its
  // delivery. Use the same confirmed records for the report, canvas and DDD.
  function debugVerifiedPosts(engagement) {
    const rows = Array.isArray(engagement?.recent_posts) ? engagement.recent_posts.slice(0,5) : [engagement?.last_post];
    return rows.filter(row => row?.delivery === 'posted' && debugPostIdentity(row));
  }

  function browserChatCanvasSnapshot(engagement) {
    try {
      const ids = debugVerifiedPosts(engagement).map(row => row.message_id);
      const chat = window.STONEFELLOW_CHAT_CONTINUITY_V87 || window.STONEFELLOW_CHAT_CONTINUITY;
      const status = chat?.chatCanvasStatus?.(Array.from(new Set(ids)).slice(0,5));
      return status?.view === 'chat' || status?.view === 'other' ? status : null;
    } catch (_error) {
      return null;
    }
  }

  function browserChatCanvasPost(canvas,messageId) {
    if (!canvas) return '';
    if (canvas.view !== 'chat') return 'Canvas not checked while another view is open';
    if (canvas.ready !== true) return 'Canvas is still loading this Chat';
    if (!Array.isArray(canvas.renderedMessageIds)) return 'Canvas render could not be checked';
    return canvas.renderedMessageIds.includes(messageId) ? 'Rendered in this browser' : 'Absent from this browser’s loaded Chat';
  }

  function browserGmailDigestStatus(canvas,post) {
    const id = post?.message_id;
    if (post?.silent_digest !== true || canvas?.view !== 'chat' || canvas.ready !== true
        || !Number.isSafeInteger(id) || id < 1 || !canvas.renderedMessageIds?.includes?.(id)) return '';
    const conversation = liveConversation();
    if (!Number.isSafeInteger(conversation) || conversation < 1) return '';
    const thread = document.getElementById('chatThread');
    const row = thread?.querySelector(`[data-chat-conversation-id="${conversation}"][data-chat-message-id="${id}"][data-chat-message-role="assistant"]`);
    if (!row) return '';
    const saved = [...row.querySelectorAll('[data-gmail-routine-digest="true"] .gmail-review-items > li')];
    if (!saved.length) return 'Gmail digest rows missing from this browser';
    const items = saved.filter(item => !item.hidden && item.getClientRects().length > 0);
    if (!items.length) return 'Gmail digest rows are present but currently hidden';
    const previews = items.filter(item => item.querySelector('.gmail-review-item-preview')?.getClientRects().length).length;
    const replies = items.filter(item => item.querySelector('[data-gmail-review-action="reply"]')?.getClientRects().length).length;
    return `Gmail digest shows ${items.length} ${items.length === 1 ? 'email' : 'emails'}, ${previews} ${previews === 1 ? 'preview' : 'previews'}, ${replies} Reply ${replies === 1 ? 'button' : 'buttons'}`;
  }

  function browserChatCanvasLines(canvas,post) {
    if (!canvas) return [];
    const lines = [];
    const view = canvas.view === 'other' ? 'Another view is open' : canvas.ready === true ? 'Ready' : 'Loading this Chat';
    const rendered = post ? browserChatCanvasPost(canvas,post.message_id) : '';
    lines.push('Chat Canvas: ' + [view,canvas.busy === true ? 'Busy' : '',
      rendered && canvas.view === 'chat' && canvas.ready === true ? `Message ${post.message_id} · ${rendered}` : ''].filter(Boolean).join(' · '));
    const ids = [canvas.knownLatestMessageId,post?.message_id].filter(id => Number.isSafeInteger(id) && id > 0);
    const server = ids.length ? `Server reported Message ${Math.max(...ids)}` : 'Server cursor not observed';
    const browser = Number.isSafeInteger(canvas.observedThrough) && canvas.observedThrough > 0
      ? `Browser read through Message ${canvas.observedThrough}` : 'Browser cursor not observed';
    lines.push(`Chat Canvas cursor: ${server} · ${browser}`);
    const sync = canvas.lastSync;
    const states = {reading:'Reading',complete:'Read completed',failed:'Read failed'};
    const reasons = {network:'Network error',timeout:'Timed out',response:'Invalid response',server:'Server error'};
    if (Object.hasOwn(states,sync?.state)) {
      const at = initiativeDebugTime(sync.at);
      const reason = sync.state === 'failed' && Object.hasOwn(reasons,sync.reason) ? reasons[sync.reason] : '';
      lines.push('Latest Canvas sync: ' + [states[sync.state],reason,at === '—' ? '' : at].filter(Boolean).join(' · '));
    } else lines.push('Latest Canvas sync: No read recorded in this browser');
    return lines;
  }

  function browserConnectionSnapshot() {
    if(!configurationMatches()||participantContext())return null;
    try{return window.VP3ChatConnectionDiagnosticsV1?.snapshot?.({includeFeatures:true})||null;}catch{return null;}
  }
  // The idle Phone read can be minutes older than a bound DDD observation.
  // Share only fresh, scoped worker evidence and leave all call state alone.
  function debugWorkerObservation(current) {
    const clock=debugActivityClock(current), status=current.snapshot?.initiative?.minute_schedule;
    if(!clock||!status||current.readFailed||clock.age>=debugSnapshotMaxAge
      ||current.snapshot.agent_id!==pageAgent||current.snapshot.conversation_id!==current.conversationId)return null;
    return {agent:pageAgent,conversation:current.conversationId,at:Date.now()-clock.age,minute:status};
  }

  function processDiagnostics(snapshot,connection,current){
    const opening=cfg.cloudProcesses;
    const validTrace=v=>typeof v==='string'&&/^[a-f0-9]{16}$/.test(v);
    const trace=connection?.navigation?.server?.trace||opening?.trace;
    const ms=v=>Number.isSafeInteger(v)&&v>=0&&v<=86400000?v+' ms':'unknown';
    const time=at=>Number.isSafeInteger(at)&&at>0&&at<=Date.now()+86400000?new Date(at).toISOString().slice(0,19).replace('T',' ')+' UTC':'';
    const route=row=>/^(?:(?:api|admin)\/)?[a-zA-Z0-9_-]{1,92}\.php$/.test(row?.route||'')&&validTrace(row?.trace);
    const operation=row=>[row.method==='POST'?'POST':row.method==='GET'?'GET':'',row.route,
      /^[a-z_0-9-]{1,64}$/.test(row.action||'')?row.action:''].filter(Boolean).join(' ');
    const held=row=>(row.minimum?'at least ':'')+ms(row.held);
    const marks=row=>Object.entries(row?.marks||{}).filter(([k,v])=>
      /^(opening|identity|features|account|gates|runtime|maintenance_begin|runtime_jobs|commerce|referrals|cognition|outcomes|radar|controller|signal_scan|owner_lock|owner_locked|account_read|session_rechecked|activity_saved|eyes_write|eyes_saved|eyes_memory|adoption|notices|diagnostic_core|specialist_read|speech_lookup|speech_access|speech_lock|speech_locked|speech_append|speech_project|speech_verify|speech_complete)$/.test(k)&&ms(v)!=='unknown')
      .map(([k,v])=>k+' +'+v).join(' · ');
    const lines=[],phone=['Phone Operator'];
    const observed=new Map();
    if(validTrace(opening?.trace)){
      for(const rows of [opening.rows,current.checkpoint?.processes?.rows,snapshot?.processes?.rows]){
        if(Array.isArray(rows))for(const row of rows.slice(0,32))if(route(row))observed.set(row.trace,row);
      }
      lines.push('Cloud processes · this browser session'+(current.readFailed?' · last available snapshot':''));
      if(validTrace(trace)&&!observed.has(trace))lines.push('Chat trace '+trace+' · completed process record unavailable');
    }
    const processPhone=[];
    for(const row of [...observed.values()].sort((a,b)=>Number(b.trace===trace)-Number(a.trace===trace)||b.at-a.at)){
      const workspace=row.route==='api/phone-workspace-v1.php';
      const out=workspace?processPhone:lines;
      out.push([row.trace===trace?'This page':'',operation(row),time(row.at*1000),/^[a-f0-9]{12}$/.test(row.build||'')?'build '+row.build:'',
        Number.isInteger(row.status)?'HTTP '+row.status:'','session wait '+ms(row.session),'held '+held(row),'startup '+ms(row.setup),
        row.ms===null?'in progress':'total '+ms(row.ms),row.trace].filter(Boolean).join(' · '));
      const decisions=Object.entries(row.decisions||{}).filter(([k,v])=>
        (/^(auth|job)\.[a-z_]{2,22}$/.test(k)
          ||/^(owner|overlap)\.(heartbeat|adoption|cleanup|coordination|office|receipt|assessment|review|recovery|job)$/.test(k))
        &&Number.isSafeInteger(v)&&v>0&&v<=1000000);
      if(decisions.length)out.push('  Decisions · '+decisions.map(([k,v])=>k+' × '+v).join(' · '));
      const timing=[['owner_wait_ms','cumulative wait'],['owner_hold_ms','cumulative hold']]
        .filter(([key])=>ms(row[key])!=='unknown').map(([key,label])=>label+' '+ms(row[key]));
      if(timing.length)out.push('  Owner row lock · '+timing.join(' · '));
      const prior=row.overlap;
      if(route(prior)&&prior.ms>0&&prior.ms<=row.session){
        out.push('  Session overlap · '+operation(prior)+' · '+ms(prior.ms)+' of '+ms(row.session)+' · held '+held(prior)+
          ' · startup '+ms(prior.setup)+' · total '+ms(prior.total)+' · '+prior.trace);
        if(marks(prior))out.push('  Holder milestones in ms · '+marks(prior));
        if(row.session-prior.ms>=250)out.push('  Session wait outside this overlap · '+ms(row.session-prior.ms)+' · cause unverified');
      }else if(row.session>=250){
        out.push('  Overlap unverified'+(validTrace(row.prior)?' · previous trace '+row.prior:''));
      }
      if((workspace||row.ms>=2000||row.trace===trace||['api/agent-eyes.php','api/agent-activity-v94.php'].includes(row.route))&&marks(row))out.push('  Milestones in ms · '+marks(row));
    }
    let health=null;
    try{health=window.VP3PhoneWorkspaceV1?.operatorHealth?.(current.conversationId,pageAgent,debugWorkerObservation(current));}catch(_){}
    if(health&&Array.isArray(health.groups)&&Array.isArray(health.reads)){
      for(const group of health.groups){
        phone.push(group.title);
        for(const row of group.rows)phone.push('  '+[row.name,row.value,row.detail].filter(Boolean).join(' · '));
      }
      phone.push('Phone requests in this Chat · newest first');
      if(!health.reads.length)phone.push('  No requests observed yet');
      for(const r of health.reads){
        phone.push('  '+[time(r.at),r.method,r.op,r.status?'HTTP '+r.status:'',r.outcome,r.fault,'round trip '+ms(r.ms),
          ...[['total','server'],['init','startup'],['session','session wait'],['held','held']].filter(([key])=>r[key]!==undefined)
            .map(([key,label])=>label+' '+ms(r[key])),validTrace(r.trace)?r.trace:''].filter(Boolean).join(' · '));
      }
    }else phone.push('No local reading for this private Chat.');
    if(processPhone.length)phone.push('Server observations · Phone workspace in this browser session',...processPhone);
    return {lines,phone};
  }
  function addProcessLink(panel){
    try{
      const info=cfg.cloudProcesses;
      if(!info?.url||!/^[a-f0-9]{16}$/.test(info.trace))return;
      const url=new URL(info.url,location.href);
      if(url.origin!==location.origin||url.username||url.password||!url.pathname.endsWith('/admin/process-debug-v1.php'))return;
      url.search='';url.hash='';url.searchParams.set('trace',info.trace);
      const link=document.createElement('a');link.href=url.href;link.target='_blank';link.rel='noopener noreferrer';
      link.textContent='Cloud processes · Open this page trace';
      const annotated=document.createElement('a');
      url.search='?annotated=1';url.hash='annotation-health';
      annotated.href=url.href;annotated.target='_blank';annotated.rel='noopener noreferrer';
      annotated.textContent='Check annotation health';
      panel.querySelector('[data-initiative-debug-connection]').before(link,document.createElement('br'),annotated);
    }catch(_){}
  }
  function browserConnectionLines(connection) {
    if(!connection)return ['Chat connection: Browser diagnostics are unavailable in this page.'];
    const labels={runtime_missing:'Chat script has not initialized',loading:'Loading the conversation',ready:'Ready',unavailable:'Not connected'};
    const reasons={server:'Server error',session:'Session or access changed',network:'Network error',timeout:'Timed out',
      history_empty:'Empty response body',history_markup:'Received markup instead of conversation data',
      history_json:'Invalid or incomplete JSON',history_body_read:'Response body could not be read',history_rejected:'Server reported a history error',
      aborted:'Cancelled',response:'Incomplete response',unavailable:'History unavailable'};
    const lines=['Chat connection: '+(labels[connection.state]||'Unavailable'),
      'Browser network: '+(connection.online?'Online':'Offline'),
      'Voice and Canvas: '+(connection.ready?'Chat ready':'Waiting for Chat')];
    const turn=connection.turn;
    if(turn){
      const stages={preparing:'Preparing',request:'Waiting for response',response:'Reading response',
        decoded:'Building reply',reply:'Reply added to Chat',failed:'No reply returned',cancelled:'Stopped or timed out'};
      const parts=[turn.mode+' message',stages[turn.state],(turn.total??turn.wait)+' ms since Send'];
      for(const [name,end,start] of [['Preparation',turn.request,0],['Request to response',turn.response,turn.request],
          ['Read response',turn.decoded,turn.response],['Add reply',turn.state==='reply'?turn.total:null,turn.decoded],
          ['Send to next frame with reply',turn.frame,0]]){
        if(Number.isFinite(end)&&Number.isFinite(start))parts.push(name+' '+Math.max(0,end-start)+' ms');
      }
      lines.push(parts.join(' · '));
    }
    const nav=connection.navigation;
    for (const [key,label] of [['requestDelay','Before document request'],['dns','DNS lookup'],['connect','Connection setup'],
      ['worker','Service worker start to request'],['downloadEnd','HTML received after navigation'],
      ['afterDownload','HTML received to parsing complete'],['preBusy','Long tasks between HTML receipt and parsing complete']]){
      if(Number.isFinite(nav?.[key]))lines.push(label+': '+nav[key]+' ms');
    }
    if(nav?.resources?.length){
      lines.push('Opening scripts and styles · '+nav.resourceCount+' observed · longest downloads');
      for(const r of nav.resources)lines.push([r.file,r.kind,'start +'+r.at+' ms','end +'+r.end+' ms',
        r.ms+' ms elapsed',Number.isFinite(r.queue)?r.queue+' ms before request':''].filter(Boolean).join(' · '));
      for(const [name,count] of nav.duplicates)lines.push('Repeated resource · '+name+' · '+count+' fetches');
    }
    if(Number.isFinite(nav?.afterDom)){
      lines.push((nav.loadPending?'Time since DOM ready, still loading':'DOM ready to load event')+': '+nav.afterDom+' ms · '+nav.lateTotal+' resources · '+nav.lateCalls+' API or network reads');
      for(const r of [...nav.late,...nav.latePolls]){
        lines.push(['Finished after DOM ready',r.kind,r.file,'start +'+r.at+' ms','end +'+r.end+' ms',r.duration+' ms elapsed',
          Number.isFinite(r.queue)?r.queue+' ms before request':''].filter(Boolean).join(' · '));
      }
      if(nav.afterDom>1500&&!nav.lateTotal)lines.push('No late page asset identified in the browser timings.');
    }
    const startup=connection.startup;
    if(startup)lines.push('Background reads on this page: '+startup.scheduled+' scheduled · '+startup.peak+' peak concurrent · '+startup.queued+' waiting');
    if(Number.isSafeInteger(startup?.passiveExpired)&&startup.passiveExpired>0)lines.push('Passive polls dropped before network dispatch: '+startup.passiveExpired);
    if(startup?.cooling)lines.push('Repeated slow polls deferred: '+startup.cooling);
    if(Number.isInteger(startup?.overflow))lines.push('Background reads skipped at capacity: '+startup.overflow);
    if(Number.isInteger(startup?.joined))lines.push('Background reads since opening: '+startup.joined+' duplicates shared · '+startup.cancelled+' cancelled in queue · '+startup.timedOut+' timed out · '+startup.waitMax+' ms longest queue wait');
    for(const [label,name] of [['Longest queue wait',startup?.longestSource],['Last timed-out read',startup?.lastTimeout]])
      if(typeof name==='string'&&/^[a-z0-9-]{1,60}\.php$/.test(name))lines.push(label+' · '+name);
    const failure=connection.workFailure;
    if(failure)lines.push('Last Top of Mind work error: HTTP 503 · '+(failure.stage||'No VP3 stage reported')+
      (failure.code?' · '+failure.code:'')+' · '+initiativeDebugTime(failure.at)+(failure.recovered?' · Recovered on a later read':''));
    if(nav)for(const [key,name] of [['firstByte','Document request to first byte'],['html','HTML download'],['interactive','Navigation to HTML parsed'],['deferred','HTML parsed to DOM ready'],['chatReady','Navigation to first Chat ready'],['dom','Navigation to DOM ready'],['load','Navigation to browser load complete']]){
      if(Number.isFinite(nav[key]))lines.push(name+': '+nav[key]+' ms');
    }
    if(nav?.loadPending)lines.push('Browser load event still pending at capture');
    if(Number.isFinite(nav?.beforeListeners))lines.push('HTML parsed to DOMContentLoaded start: '+nav.beforeListeners+' ms');
    if(Number.isFinite(nav?.listeners))lines.push('DOMContentLoaded handlers: '+nav.listeners+' ms');
    if(nav?.lastScript)lines.push('Last deferred script download after parsing: '+nav.lastScript.file+
      ' · '+nav.lastScript.ms+' ms · finished '+nav.lastScript.end+' ms after navigation');
    if(Number.isFinite(nav?.busy))lines.push('Long browser tasks during DOM wait: '+nav.busy+' ms · longest '+nav.longest+' ms');
    if(/^[0-9a-f]{16}$/.test(nav?.server?.trace||''))lines.push('Chat page trace · '+nav.server.trace);
    for(const [key,label] of [['unattributed','Outside measured processing, including transit'],['afterFirstByte','First byte to usable Chat'],['firstChatApi','First Chat API response after navigation']]){
      if(Number.isFinite(nav?.[key]))lines.push(label+' · '+nav[key]+' ms');
    }
    if(nav&&!Number.isFinite(nav.server?.vp3_queue))lines.push('Server acceptance to PHP request · unknown');
    for(const [key,name] of [['vp3_queue','Server acceptance to PHP request'],['vp3_entry','PHP request to Chat entry'],
      ['vp3_total','Measured server time'],['vp3_init','Initialization'],['vp3_open','Session open'],
      ['vp3_restore','Persistent sign-in restoration'],['vp3_account','Account query'],['vp3_recheck','Account recheck'],
      ['vp3_device','Device write'],['vp3_owner','Owner lock wait'],['vp3_session','Server opening PHP session'],['vp3_held','Server holding PHP session'],['chat_shell','Server Chat shell'],['chat_assembly','Server page assembly']]){
      if(Number.isFinite(nav?.server?.[key]))lines.push(name+': '+nav.server[key]+' ms');
    }
    const last=connection.history;
    if(last){
      const state={loading:'Loading',ready:'Loaded',failed:'Failed',cancelled:'Cancelled'}[last.state]||'Unknown';
      lines.push('Latest history load: '+[state,'Conversation '+last.conversationId,last.status?'HTTP '+last.status:'No HTTP status recorded',
        reasons[last.reason],last.durationMs===null?'':last.durationMs+' ms',initiativeDebugTime(last.at)].filter(Boolean).join(' · '));
    }else lines.push('Latest history load: No load recorded in this page');
    if(connection.history){
      const stages={request:'Waiting for saved messages',response:'Reading server response',rendering:'Showing saved messages'};
      if(stages[connection.history.phase])lines.push('History stage: '+stages[connection.history.phase]);
    }
    if(connection.historyRequest){
      const request=connection.historyRequest;
      const serverStages={rows:'Reading saved messages',cards:'Preparing message cards',encoding:'Encoding history response',ready:'History response prepared'};
      if(serverStages[request.serverStage])lines.push('Last server history stage: '+serverStages[request.serverStage]);
      if(Number.isFinite(request.history_setup))lines.push('PHP startup and access checks: '+request.history_setup+' ms');
      if(Number.isFinite(request.history_rows)&&!Number.isFinite(request.history_cards))lines.push('History on server: '+request.history_rows+' ms reading rows');
      if(Number.isFinite(request.history_rows)&&Number.isFinite(request.history_cards))
        lines.push('History on server: '+request.history_rows+' ms reading rows · '+request.history_cards+' ms preparing message cards');
      if (request.cardTimes) {
        const times = Object.entries(request.cardTimes).sort((a,b)=>b[1]-a[1]);
        lines.push('Card preparation by type (slowest first)');
        for (const [label,ms] of times) lines.push('  '+label+' · '+ms+' ms');
      }
      lines.push('Latest history request: '+[request.reason==='pending'?'Pending':request.reason==='complete'?'Completed':request.reason==='aborted'?'Cancelled':'Failed',request.status?'HTTP '+request.status:'No HTTP response',request.durationMs===null?'':request.durationMs+' ms'].filter(Boolean).join(' · '));
    }
    const proof=connection.findingRequest;
    if(proof){
      const checked=proof.cardTimes?.['Top of Mind'];
      lines.push('Top of Mind history check: '+[proof.reason==='pending'?'Pending':proof.reason==='complete'?'Completed':'Unavailable',
        proof.status?'HTTP '+proof.status:'',(proof.durationMs??proof.waitMs)+' ms',
        Number.isFinite(checked)?checked+' ms verifying cards on server':''].filter(Boolean).join(' · '));
    }
    const specialist=connection.specialistRequest;
    if(specialist){
      lines.push('Specialist history check after first paint: '+[
        specialist.reason==='pending'?'Pending':specialist.reason==='complete'?'Completed':'Unavailable',
        specialist.status?'HTTP '+specialist.status:'',(specialist.durationMs??specialist.waitMs)+' ms',
        initiativeDebugTime(specialist.at)].filter(Boolean).join(' · '));
      for(const label of ['Specialist access','Opportunity board','Saved specialist copy','Specialist event']){
        const ms=specialist.cardTimes?.[label];
        if(Number.isFinite(ms))lines.push('  '+label+' · '+ms+' ms');
      }
    }
    const phone=connection.phone;
    if(phone){
      lines.push('Phone activity polling: '+(phone.stopped?'Stopped':phone.delegated?'Shared with parent page':!phone.enabled?'Disabled':phone.checking?'Checking':phone.deferred?'Deferred in Chat queue':phone.failures?'Backing off':'Active'));
      if(phone.failures)lines.push('Phone consecutive failures: '+phone.failures+(phone.retryAt?' · Next attempt '+initiativeDebugTime(phone.retryAt):''));
    }
    const transport={pending:'Pending',complete:'Completed',http_error:'HTTP error',aborted:'Cancelled',network_or_blocked:'Network failure or blocked request'};
    const workspace=connection.phoneWorkspace;
    if(workspace){
      lines.push('Phone workspace: '+[transport[workspace.reason]||'Unknown',workspace.status?'HTTP '+workspace.status:workspace.reason==='pending'?'No response yet':'No HTTP response',
        workspace.durationMs===null?'':workspace.durationMs+' ms',initiativeDebugTime(workspace.at)].filter(Boolean).join(' · '));
      const fault=workspace.diagnostic;
      if(fault)lines.push('Phone failure: '+[fault.component,fault.failure,fault.source,fault.line?'Line '+fault.line:''].filter(Boolean).join(' · '));
    }else lines.push('Phone workspace: No state request recorded in this page');
    for(const row of (connection.requests||[]).slice(-12)){
      lines.push('Request: '+[row.method,row.endpoint,row.action,transport[row.reason]||'Unknown',
        row.status?'HTTP '+row.status:row.reason==='pending'?'No response yet':'No HTTP response',
        row.durationMs===null?(Number.isFinite(row.waitMs)?row.waitMs+' ms waiting':''):row.durationMs+' ms',initiativeDebugTime(row.at)].filter(Boolean).join(' · '));
    }
    for(const line of connection.processLines||[])lines.push(line);
    for(const row of connection.assets||[])lines.push('Script / asset: '+[row.file,row.kind,row.line?'Line '+row.line:'',initiativeDebugTime(row.at)].filter(Boolean).join(' · '));
    return lines;
  }

  function savedPostVoiceLabel(post) {
    const labels = {claimed:'Claim saved. Waiting for playback confirmation.',spoken:'Playback reported',suppressed:'Suppressed'};
    if (!Object.hasOwn(labels,post.voice_status)) return '';
    if (post.voice_status !== 'suppressed') return labels[post.voice_status];
    const reason = window.VP3VoiceDiagnostics?.describe?.(post.voice_suppression_reason);
    return 'Suppressed — ' + (reason || 'No reason was saved.');
  }

  function verifiedChatPostLines(engagement,browserCanvas) {
    if (!Array.isArray(engagement?.recent_posts)) return [];
    const sections = [];
    const replies = {open:'Awaiting your reply',discussed:'Reply recorded',deferred:'Follow-up deferred',
      queued:'Follow-up queued',stale:'Finding changed',declined:'Declined',owner_resolved:'Marked resolved by owner',completed:'Follow-up completed'};
    for (const post of debugVerifiedPosts(engagement)) {
      const identity = debugPostIdentity(post);
      const proof = post.proof === 'receipt' ? 'Receipt verified' : post.proof === 'saved_message' ? 'Saved message verified' : '';
      const receipt = savedPostVoiceLabel(post);
      const voice = receipt ? 'Voice receipt — ' + receipt
        : post.silent_digest === true ? 'Routine Gmail digest is silent'
        : post.voice_eligible === false ? 'Automatic voice unavailable for this post' : 'Voice receipt — No voice receipt recorded';
      const voiceAt = initiativeDebugTime(post.voice_at);
      const reply = Object.hasOwn(replies,post.reply_state) ? replies[post.reply_state] : '';
      sections.push([identity,proof,browserChatCanvasPost(browserCanvas,post.message_id),browserGmailDigestStatus(browserCanvas,post),voice,
        voiceAt === '—' ? '' : voiceAt,reply].filter(Boolean).join(' · '));
    }
    return ['Recent verified Chat posts',...(sections.length ? sections : ['No recent delivery was verified in this Chat.'])];
  }

  function initiativeDeliverySummary(assessmentRows,engagement,browserVoice,browserCanvas) {
    const lines = ['Initiative at a glance'];
    const assessment = assessmentRows.find(([key]) => key === 'Latest assessment')?.[1];
    const run = assessmentRows.find(([key]) => key === 'Assessment run')?.[1];
    if (assessment) lines.push('Initiative assessment: ' + [assessment,run ? `Run ${run}` : ''].filter(Boolean).join(' · '));
    const post = debugVerifiedPosts(engagement)[0];
    const identity = debugPostIdentity(post);
    if (identity) {
      lines.push('Latest verified Chat text: ' + identity);
      const trace = browserVoiceForMessage(browserVoice,post.message_id);
      const receipt = savedPostVoiceLabel(post);
      if (receipt) lines.push(`Saved voice receipt for Message ${post.message_id}: ${receipt}`);
      if (trace || !receipt) lines.push(`Browser voice for Message ${post.message_id}: ${trace
        || (browserVoice ? 'No voice attempt recorded for this message in this browser.' : 'Browser voice trace unavailable.')}`);
    } else {
      lines.push('Latest verified Chat text: ' + (engagement?.post_checked === true ? 'None verified in this snapshot' : 'Could not verify'));
    }
    lines.push(...browserChatCanvasLines(browserCanvas,identity ? post : null));
    const browser = browserVoice?.queue?.browser;
    if (typeof browser?.focused === 'boolean') {
      const draft = {restored:'Restored draft in composer',present:'Draft in composer',empty:'Composer empty'};
      const reason = typeof browser.waitReason === 'string' ? window.VP3VoiceDiagnostics?.describe?.(browser.waitReason) : '';
      const view = [browser.focused ? 'Agent Chat focused' : 'Agent Chat lacks focus',
        Object.hasOwn(draft,browser.draft) ? draft[browser.draft] : '',
        browser.manualListening === true ? 'Listening active' : '',reason].filter(Boolean);
      lines.push('Browser now: ' + view.join(' · '));
    }
    if (engagement?.gate === 'ready' && (browserVoicePending(browserVoice).length
      || ['chat_not_focused','draft_in_composer','chat_busy','another_announcement','reply_selected'].includes(browser?.waitReason))) {
      lines.push('Chat text delivery can proceed while the browser holds voice.');
    }
    return lines;
  }

  function browserEyesDebugSnapshot(conversationId) {
    try {
      const capture = window.VP3AgentEyes?.diagnostics?.();
      return capture?.owner_user_id === pageChatOwner && capture.agent_id === pageAgent
        && (!capture.conversation_id || capture.conversation_id === conversationId)
        ? {...capture,motion:window.VP3AgentMotion?.diagnostics?.()||null} : null;
    } catch (_error) {
      return null;
    }
  }

  function eyesStartupDebugLines(startup) {
    if(!startup||startup.version!=='eyes-startup-v1')return [];
    const states={idle:'Off',loading:'Loading',ready:'Ready',failed:'Failed',cancelled:'Stopped'};
    const stages={off:'Off',runtime:'Camera software',backend:'Processing backend',participant_models:'Participant models',
      camera:'Camera permission',video:'Camera preview',inference:'First camera check',hand_models:'Hand models',ready:'Ready'};
    const reasons={runtime_unavailable:'Camera software unavailable',runtime_version_mismatch:'Unexpected camera software version',
      backend_unavailable:'Processing backend unavailable',model_unavailable:'Model could not load',stage_timeout:'Stage timed out',
      camera_denied:'Camera permission denied',camera_not_found:'No camera found',camera_busy:'Camera busy',
      camera_unavailable:'Camera unavailable',inference_failed:'Camera processing failed',cancelled:'Stopped'};
    const models={unavailable:'Unavailable',unloaded:'Not loaded',loading:'Loading',ready:'Ready',failed:'Failed'};
    const lines=['Camera readiness: '+(states[startup.state]||'Unavailable')+' · '+(stages[startup.stage]||'Unavailable'),
      'Camera runtime: Human '+(startup.runtime_version==='3.3.6'?'3.3.6':'unavailable')+' · eyes-startup-v1',
      'Camera startup attempt: '+(Number.isSafeInteger(startup.attempt)&&startup.attempt>=0?startup.attempt:0)+(startup.attempt>1?' · manual retry':''),
      'Camera models: participants '+(models[startup.participant_models]||'Unavailable')+' · hands '+(models[startup.hand_models]||'Unavailable'),
      'Camera model cache: '+(startup.cache_mode==='fresh_network'?'Fresh network recovery':'Browser cache')];
    const recovery={not_attempted:'No retry attempted',retrying:'Retry in progress',recovered:'Recovered',failed:'Retry failed',cancelled:'Retry stopped'};
    if(Number.isSafeInteger(startup.elapsed_ms)&&startup.elapsed_ms>=0&&startup.elapsed_ms<86400000)
      lines.push('Camera startup duration: '+startup.elapsed_ms+' ms');
    const origin={ddd:'DDD controls',eyes:'Agent Eyes controls',enrollment:'Enrollment',integration:'App integration'};
    if(Object.hasOwn(origin,startup.origin))lines.push('Camera start requested by: '+origin[startup.origin]);
    const times=[];
    for(const [key,name] of Object.entries({runtime:'runtime',backend:'WebGL',participant_models:'participant models',camera:'permission and device',video:'preview',inference:'first detection'})){
      const ms=startup.timings?.[key];
      if(Number.isSafeInteger(ms)&&ms>=0&&ms<86400000)times.push(name+' '+ms+' ms');
    }
    if(times.length)lines.push('Camera startup steps: '+times.join(' · '));
    if(Object.hasOwn(recovery,startup.recovery_result))lines.push('Camera recovery: '+recovery[startup.recovery_result]);
    if(startup.failure||startup.last_failure){
      const failure=startup.failure||startup.last_failure,detail=[reasons[failure.code]||'Unavailable'];
      if(Object.hasOwn(stages,failure.stage))detail.push(stages[failure.stage]);
      if(typeof failure.asset==='string'&&(failure.asset==='human.esm.js'||/^(?:blazeface|facemesh|faceres|handtrack|handlandmark-lite)(?:\.json|(?:-part[1-9][0-9]?of[1-9][0-9]?)?\.bin)$/.test(failure.asset)))detail.push(failure.asset);
      if(Number.isInteger(failure.status)&&failure.status>=400&&failure.status<=599)detail.push('HTTP '+failure.status);
      lines.push('Camera last failure: '+detail.join(' · '));
    }
    return lines;
  }

  function notificationDebugLines(){
    const lines=['Notifications · Main Feed and connected phones'];
    const view=window.VP3MainPushDiagnosticsV1?.();
    if(!view)lines.push('Notification diagnostics unavailable for this session.');
    else{
      if(view.warning)lines.push(view.warning);
      lines.push(...view.summary,...view.routes);
      lines.push('Notification history · Recent activity and tests, newest first');
      for(const e of view.entries)lines.push([e.label,e.title,e.state,e.detail].filter(Boolean).join(' · '));
      if(!view.entries.length)lines.push('No delivery history returned for the current destinations.');
      lines.push('Notification requests · This session');
    }
    const push=window.VP3MainPushHealthV1?.();
    if(['network','session','response','server','browser','timeout','offline','cancelled','queue','redirect'].includes(push?.problem))
      lines.push('Main Feed route check failed · '+push.problem);
    for(const row of window.VP3MainPushTransportV1?.()||[]){
      if(!['status','test','enable','restore','disable','preview','phone_enable','phone_disable','phone_test'].includes(row?.action)
        ||!['network','session','response','server','timeout','offline','cancelled','queue','redirect','confirmed','verified'].includes(row.state)
        ||!Number.isSafeInteger(row.ms)||!Number.isSafeInteger(row.status))continue;
      lines.push('Main Feed request · '+initiativeDebugTime(row.at)+' · '+row.action+' · '+
        (row.state==='verified'?'confirmed by status check':row.state+(row.status?' · HTTP '+row.status:' · no HTTP response'))+' · '+row.ms+' ms'+
        (['lock_timeout','deadlock','row_busy','busy','rate_limited','version_changed','main_feed_required'].includes(row.reason)?' · '+row.reason:''));
    }
    if(push?.checked){
      const r=push.routes;
      if(r){
        lines.push('Main Feed browsers · '+r.browsers+' subscriptions');
        lines.push('Connected Inbox routes · '+r.authorized+' of '+r.phones+' authorized · '+r.registered+' subscriptions · '+r.wrong_agent+' other agent · '+r.renew+' approval expired · '+r.off+' off · '+r.deferred+' routed to briefing or Chat');
        if(r.last)lines.push('Last non-test push on this browser · '+r.last);
      }
      const states={queued:'Queued',accepted:'Accepted by push service',shown:'Browser accepted, opening unconfirmed',
        expired_before_pickup:'Expired before pickup · 0 attempts',retry_expired:'Retry window expired',
        opened:'Opened on this device',not_displayed:'Display failed',failed:'Delivery failed',expired:'Expired',
        retry:'Retry pending',unconfirmed:'Opening unconfirmed'};
      lines.push('Main Feed push on this browser · '+(push.subscribed?'Subscribed':'Not subscribed'));
      const steps={blocked:'Allow VP3 notifications in this browser, then open Activity Center.',
        permission:'In Activity Center, turn on Main Feed notifications and allow browser permission.',
        reconnect:'Reconnect Main Feed notifications in Activity Center.',off:'Turn on Main Feed notifications in Activity Center.'};
      if(!push.subscribed&&Object.hasOwn(steps,push.reason))lines.push('Gmail device alerts · '+steps[push.reason]);
      if(push.subscribed&&Object.hasOwn(states,push.stage)&&Number.isSafeInteger(push.seconds)&&push.seconds>=0&&push.seconds<=86400)
        lines.push('Main Feed test · '+states[push.stage]+' · '+push.seconds+' seconds since test');
    }
    return lines;
  }

  function eyesDebugLines(capture, status, voice) {
    if (!capture && !status) return [];
    const captureLabels = {
      off:'Camera off',starting:'Starting camera',no_samples:'No recognition samples on this browser',
      uncertain:'Looking for a stable participant match',local_match:'Provisional local match',
      arrival_detected:'Arrival detected',history_saved:'Scoped arrival saved'
    };
    const visitLabels = {first:'First observed visit',continuing:'Continued presence',return:'Returning visit'};
    const decisionLabels = {no_visit:'No verified current visit',unavailable:'Visit decision could not be verified',
      greetings_off:'Eyes arrival greetings are off',pending:'Waiting for Top of Mind assessment',
      held:'Holding this visit update',quiet:'No Chat update selected',queued:'Queued for Chat',
      working:'Preparing a Chat update',posted:'Verified post in Chat',withheld:'Withheld during verification'};
    const voiceLabels = {pending:'Waiting for voice',played:'Playback confirmed',skipped:'Voice skipped',
      failed:'Playback failed',unavailable:'No verified voice delivery'};
    const id = value => Number.isSafeInteger(value) && value > 0;
    const lines = ['Agent Eyes in this Chat'];
    if (Object.hasOwn(captureLabels,capture?.state)) {
      lines.push(`Camera: ${captureLabels[capture.state]}`);
      if (capture.state !== 'off') lines.push(`Camera to Chat: ${capture.chat_linked === true && id(capture.conversation_id)
        ? 'Linked to this Chat' : capture.waiting_for_chat === true ? 'Waiting for saved Chat' : 'Local to this browser'}`);
    }
    lines.push(...eyesStartupDebugLines(capture?.startup));
    const h=capture?.history;
    if(h&&[h.waiting,h.busy,h.delayed,h.recovered,h.discarded].every(n=>Number.isSafeInteger(n)&&n>=0&&n<10000000)){
      lines.push('Camera event history: '+h.waiting+' waiting · '+h.busy+' lock conflicts · '+h.delayed+' retries scheduled · '+h.recovered+' recovered · '+h.discarded+' discarded');
    }
    const controls=initiativeDebug?.panel.querySelector('.ddd-motion[data-pose-stage]');
    const poseBar=controls?.dataset;
    const sources={pinch:'Pinch',local:'Cloud assets',public:'Public download'};
    if(poseBar){
      const stages={off:'Off',camera:'Waiting for the authorized camera',runtime:'Loading runtime',wasm:'Resolving WebAssembly',model:'Opening model and WebAssembly',ready:'Ready, waiting for one person',multiple:'Multiple people',tracking:'Tracking one person',failed:'Load failed',timeout:'Load timed out',frame_error:'Frame processing failed'};
      if(Object.hasOwn(stages,poseBar.poseStage)){
        lines.push('MediaPipe body tracking: '+stages[poseBar.poseStage]+(Object.hasOwn(sources,poseBar.poseSource)?' · '+sources[poseBar.poseSource]:''));
        const failure=/^(pinch|local|public) (runtime|wasm|model)$/.exec(poseBar.poseFailure);
        for(const [source,summary] of [['Pinch',poseBar.pinchHeaders],['Cloud',poseBar.cloudHeaders]]){
          if(/^[0-6]\/6 file headers OK$/.test(summary))
            lines.push('MediaPipe '+source+' · '+summary+(source==='Pinch'&&poseBar.pinchTypeMissing==='true'?' · model returned without a content type':''));
        }
        if(failure)lines.push('MediaPipe load issue: '+sources[failure[1]]+' · '+stages[failure[2]]);
      }
    }else if(initiativeDebug)lines.push('MediaPipe body tracking: Controls not ready in this dashboard');
    // Read on demand. Frame counts do not need a dashboard redraw per frame.
    const currentPose=capture&&controls?.poseMetrics?.();
    const pose=currentPose||(capture&&previousPoseAttempt?.conversationId===initiativeDebug?.conversationId?previousPoseAttempt?.metrics:null);
    if(pose){
      const reason={loading:'Loading',first_frame:'Waiting for the first frame',no_pose:'No person detected',
        framing:'Shoulders or hips unclear',multiple:'Multiple people',stalled:'No fresh frames',
        queued:'Waiting for camera processing',tracking:'Tracking one person'};
      const stopped={stopped:'Switched off',camera_stopped:'Camera stopped',hidden:'Page hidden',released:'Dashboard closed',
        blur:'Window lost focus',source_lost:'Camera feed unavailable',failed:'Loading failed',timeout:'Loading timed out',frame_error:'Frame processing failed'};
      const count=n=>Number.isSafeInteger(n)&&n>=0&&n<100000000;
      const source=Object.hasOwn(sources,pose.source)?sources[pose.source]:'Unknown source';
      const state=Object.hasOwn(reason,pose.reason)?reason[pose.reason]:'Unknown state';
      const end=Object.hasOwn(stopped,pose.ended)?' · '+stopped[pose.ended]:'';
      lines.push((currentPose?'MediaPipe attempt: ':'Previous MediaPipe attempt in this Chat: ')+source+' · '+state+end);
      if(count(pose.loadMs))lines.push('MediaPipe model ready: '+pose.loadMs+' ms after start');
      if(count(pose.frames)&&count(pose.mapped)&&count(pose.anchors)&&pose.anchors<=12)
        lines.push('MediaPipe body frames: '+pose.frames+' processed · '+pose.mapped+' mapped · '+pose.anchors+' of 12 anchors on last match');
      if(count(pose.width)&&count(pose.height)&&count(pose.empty)&&count(pose.partial)&&count(pose.upper)&&count(pose.multiple)){
        if(count(pose.frames)&&count(pose.samplingMs)&&pose.samplingMs>500)
          lines.push('MediaPipe body inference: '+(pose.frames*1000/pose.samplingMs).toFixed(1)+' FPS · separate from Pinch hand gestures');
        if(pose.samplingMs>500&&[pose.mapped,pose.samplingMs,pose.display,pose.distinctDisplays,pose.frameP95,pose.dropped,pose.stale].every(count)){
          const fps=n=>(n*1000/pose.samplingMs).toFixed(1);
          lines.push('Fresh mapped poses: '+fps(pose.mapped)+' FPS · '+fps(pose.display)+' FPS drawn ('+(pose.cpu?'CPU':'GPU')+
            ') · '+pose.distinctDisplays+' distinct filtered poses · '+pose.frameP95+' ms p95 queue to draw',
            'Estimated skipped camera frames: '+pose.dropped+' · stale solves discarded: '+pose.stale);
        }
        const light=['dark','normal','bright'].includes(pose.light)?' · lighting '+pose.light:'';
        lines.push('MediaPipe input: '+pose.width+'×'+pose.height+(pose.recovery?' · recovery enabled':' · standard')+light,
          'MediaPipe results: '+pose.empty+' no landmarks · '+pose.partial+' unclear · '+pose.multiple+' multiple · '+pose.upper+' upper body');
      }
      if(count(pose.frames)&&pose.frames&&[pose.sparse,pose.peak,pose.queueMs,pose.computeMs,pose.scaled].every(count)){
        lines.push('MediaPipe coverage: '+pose.peak+' of 12 best · '+pose.sparse+' shoulder-only frames · '+pose.scaled+' reduced inputs',
          'MediaPipe average per frame: '+Math.round(pose.queueMs/pose.frames)+' ms waiting · '+Math.round(pose.computeMs/pose.frames)+' ms processing');
      }
      if(count(pose.firstMs))lines.push('MediaPipe first pose: '+pose.firstMs+' ms after start');
    }
    const motion=capture?.motion;
    if(motion){
      const tracking={off:'Off',loading:'Loading',tracking:'Tracking one hand',no_hand:'No clear hand',multiple_participants:'Multiple participants',waiting_frame:'Waiting for fresh frames'};
      const pauses={off:'Not enabled',user_disabled:'Disabled by user',camera_not_ready:'Camera or saved Chat not ready',
        camera_stopped:'Camera stopped',context_changed:'Camera or Chat changed',tracking_unavailable:'Detector unavailable',
        slow_inference:'Detection exceeded 600 ms',camera_stalled:'No fresh camera frame for 600 ms',
        model_load_failed:'Hand model failed to load',module_load_failed:'Pinch module failed to load',tracking_failed:'Tracking failed',
        window_unfocused:'Window lost focus',page_hidden:'Page hidden',page_closed:'Page closed',gesture_paused:'Paused by gesture'};
      const version=value=>typeof value==='string'&&/^[a-zA-Z0-9._-]{1,40}$/.test(value)?value:'unavailable';
      const number=value=>Number.isFinite(value)&&value>=0&&value<=1000000000?Math.round(value*10)/10:null;
      const ms=value=>number(value)===null?'not measured':number(value)+' ms';
      const metrics=motion.metrics||{},fps=number(metrics.effective_fps),target=number(motion.target_fps);
      lines.push('Pinch: '+(motion.enabled===true?'Enabled':'Off')+' · '+(tracking[motion.tracking]||'Unavailable'));
      lines.push('Motion versions: '+version(motion.runtime_version)+' · Pinch '+version(motion.pinch_version)+' · '+version(motion.extractor));
      lines.push('Motion frame rate: '+(fps===null?'not measured':fps+' FPS')+' · target '+(target===null?'not measured':target+' FPS'));
      lines.push('Motion p95: inference '+ms(metrics.inference_p95_ms)+' · queue '+ms(metrics.queue_p95_ms)+' · model load '+ms(metrics.model_load_ms));
      lines.push('Motion frames: '+(number(metrics.inferred)??0)+' inferred · '+(number(metrics.repeated)??0)+' repeated · '+(number(metrics.stale)??0)+' stale');
      const model={unloaded:'Not loaded',loading:'Loading',ready:'Ready',failed:'Load failed'};
      lines.push('Motion hand model: '+(model[capture.motion_model]||'Unavailable'));
      if(Object.hasOwn(pauses,motion.pause_reason))lines.push('Motion pause reason: '+pauses[motion.pause_reason]);
      const actions=motion.gesture_actions;
      if(actions?.version==='gesture-actions-v1'){
        const modes={off:'Off',preview:'Preview only',active:'Active controls'},names={focus_chat:'Focus Chat',open_examples:'Open motion examples',stop_agent:'Stop Agent',pause_pinch:'Pause Pinch',stop_camera:'Stop camera'};
        const gestures={button:'Button',pinchclick:'Point and select',doublepinch:'Double pinch',hold:'Hold',swipe_left:'Swipe left',swipe_right:'Swipe right',swipe_up:'Swipe up',swipe_down:'Swipe down'},results={preview:'Preview only',executed:'Activated',unavailable:'Control unavailable'};
        lines.push('Gesture actions: '+(modes[actions.mode]||'Unavailable'));
        const last=actions.last;
        if(last&&Object.hasOwn(gestures,last.gesture)&&Object.hasOwn(names,last.action)&&Object.hasOwn(results,last.result))lines.push('Last gesture action: '+gestures[last.gesture]+' → '+names[last.action]+' · '+results[last.result]);
      }
    }
    if (Object.hasOwn(visitLabels,status?.visit_state)) {
      lines.push(`Current visit: ${visitLabels[status.visit_state]}`);
      const at = initiativeDebugTime(status.observed_at);
      if (at !== '—') lines.push(`Visit observed: ${at}`);
    }
    if (Object.hasOwn(decisionLabels,status?.decision)) {
      const posted = status.decision === 'posted' && id(status.message_id);
      const decision = status.decision === 'posted' && !posted ? 'unavailable' : status.decision;
      const delivery = [decisionLabels[decision]];
      if (id(status.run_id)) delivery.push(`Run ${status.run_id}`);
      if (posted) delivery.push(`Message ${status.message_id}`);
      lines.push(`Top of Mind: ${delivery.join(' · ')}`);
      if (posted) {
        const timeline = Array.isArray(voice?.timeline?.announcement) ? voice.timeline.announcement : [];
        const recorded = timeline.filter(entry => entry?.messageId === status.message_id).at(-1);
        const localOutcome = recorded?.state === 'completed' && recorded.detail === 'The Chat alert finished. The full post is in Chat.'
          ? 'Chat alert played. The full post is in Chat.'
          : recorded?.state === 'completed' && recorded.detail === 'Playback finished.' ? 'Playback finished in this browser.' : '';
        const outcome = localOutcome || (Object.hasOwn(voiceLabels,status.voice) ? voiceLabels[status.voice] : voiceLabels.unavailable);
        lines.push(`Visit voice: ${outcome} · Message ${status.message_id}`);
      }
    }
    return lines;
  }

  const debugFailureText = value => typeof value === 'string' ? value.replace(/[\x00-\x1f\x7f]/g,' ').trim().slice(0,240) : '';

  const changeLabels = {...initiativeSourceLabels,
    creative_feedback:'Creative feedback',education:'Education preferences',brainstorm:'Brainstorm',
    curiosity_analysis:'Curiosity analysis',research:'Research',specialist_reports:'Specialist reports',
    specialist_results:'Specialist results',review_inputs:'Review inputs',specialist_history:'Specialist history',
    curiosity_drafts:'Curiosity drafts',canvas_feedback:'Canvas feedback',library_lyrics:'Music lyrics',eyes_visit:'Agent Eyes',
    operator:'Operator','image-generator':'Agent Images','app-suggestions':'App suggestions',coding:'Coding',
    transcriptions:'Transcriptions',communication:'Communication',github:'GitHub',annotation:'Annotation'};
  const changeKinds={revised:'Updated',removed:'No longer present',access:'Access changed',superseded:'Replaced',all_stale:'No current items'};
  const changeSteps={collecting:'Collecting sources',before_request:'Before the AI request',before_save:'Before saving',recheck:'Rechecking inputs'};
  const keySources={account:'My API keys',installation:'VP3 installation'};

  const changeDetails={revision:'Saved version changed',title:'Title changed',detail:'Details changed',state:'Status changed',
    context:'Related activity changed',outside_window:'Moved out of recent activity',missing:'No longer present',
    report:'Specialist report replaced',permissions:'Access changed'};
  // Only scoped, opaque codes and public labels leave the diagnostic snapshot.
  const activityChannels={notifications:'Notifications',brain:'Agent Brain',history:'Chat history',eyes:'Agent Eyes',combined:'Multiple sources'};
  function assessmentChanges(record) {
    const facts=[];
    for(const item of Array.isArray(record?.input_changes)?record.input_changes.slice(0,6):[]){
      if(!item||typeof item.input_code!=='string'||!(/^[a-f0-9]{10}$/).test(item.input_code)
        ||!Object.hasOwn(changeLabels,item.changed_source)||!Object.hasOwn(changeKinds,item.change_kind)
        ||!Object.hasOwn(changeSteps,item.change_checkpoint)||!Object.hasOwn(changeDetails,item.detail))continue;
      const channel=item.changed_source==='activity_situations'&&Object.hasOwn(activityChannels,item.channel)?activityChannels[item.channel]:'';
      facts.push([[changeLabels[item.changed_source],channel,item.input_code].filter(Boolean).join(' · '),
        changeDetails[item.detail]+' · '+changeSteps[item.change_checkpoint]]);
    }
    for(const [kind,label] of Object.entries({changed:'Changed',withdrawn:'Removed',revoked:'Permission withdrawn',
      unavailable:'Unavailable',invalid:'Invalid record'})){
      const n=record?.['ob1_mission_'+kind];
      if(Number.isSafeInteger(n)&&n>0&&n<=20)facts.push(['Missions skipped · '+label,String(n)]);
    }
    if([1,2].includes(record?.ob1_save_retries))facts.push(['Database recovery',
      'Saved on attempt '+(1+record.ob1_save_retries)+' using the same model response']);
    if(!facts.length)return [];
    facts.push(['Review logic',[2,3].includes(record.ob1_review_version)?'Activity check v'+record.ob1_review_version:'Version not recorded']);
    const count=record.ob1_change_count;
    if(Number.isInteger(count)&&count>facts.length&&count<=1024)facts.push(['Additional changed inputs',count-facts.length]);
    if(record.ob1_rebuilt===1)facts.push(['Recent activity','Rebuilt once before contacting the model']);
    const deferred=record.ob1_activity_deferred;
    if(record.ob1_rebuilt===1&&record.ob1_review_version===3&&Number.isInteger(deferred)&&deferred>0&&deferred<=8)
      facts.push(['Repeated activity changes',deferred+' changing '+(deferred===1?'item was':'items were')+' left out of this assessment for a later review.']);
    for(const [key,label] of [['ob1_jobs_held','Jobs withheld'],['ob1_ideas_held','Ideas withheld'],['ob1_finding_held','Combined finding withheld']]){
      if(Number.isInteger(record[key])&&record[key]>0&&record[key]<=(key==='ob1_finding_held'?1:8))facts.push([label,record[key]]);
    }
    return facts;
  }

  // Project the same closed evidence into the report and the visual inspector.
  // Never infer a key from current settings or carry an untrusted URL into DDD.
  function recoveryEvidence(failure, health) {
    const facts=[], run=failure.run_id, stamp=debugActivityDate(failure.at);
    const auth=failure.model_diagnostic==='provider_authentication';
    const changed=failure.reason_code==='assessment_sources_changed';
    const provider=['openai','anthropic'].includes(failure.model_provider)?failure.model_provider:'';
    const key=auth && provider && Object.hasOwn(keySources,failure.key_source)?failure.key_source:'';
    if (key) facts.push(['Key source',keySources[key]]);
    for(const [k,label] of [['failure_build','Failure build'],['source_revision','Source revision']])
      if(/^[a-f0-9]{12}$/.test(failure[k]||''))facts.push([label,failure[k]]);
    if ((changed||failure.reason_code==='source_changed'||failure.changed_source) && Object.hasOwn(changeLabels,failure.changed_source)) {
      facts.push(['Changed source',changeLabels[failure.changed_source]]);
      if (Object.hasOwn(changeKinds,failure.change_kind)) facts.push(['Change',changeKinds[failure.change_kind]]);
      if (Object.hasOwn(changeSteps,failure.change_checkpoint)) facts.push(['Detected',changeSteps[failure.change_checkpoint]]);
    }
    if(changed)facts.push(...assessmentChanges(failure));
    const latest=health?.latest_assessment_run, plan=latest?.recovery;
    if (changed && latest?.status==='failed' && latest.run_id===run && plan?.run_id===run &&
        ['fresh_review','normal'].includes(plan.mode) && initiativeDebugTime(plan.eligible_at)!=='—') {
      facts.push([plan.mode==='normal'?'Normal review eligible':'Fresh review eligible',initiativeDebugTime(plan.eligible_at)]);
      if (plan.mode==='normal') facts.push(['Review limit','Two accelerated checks used. Normal scheduling resumes.']);
    }
    const later=proof=>debugDashboardId(proof?.run_id) && proof.run_id!==run && Number.isFinite(stamp) &&
      (debugActivityDate(proof.at)>stamp || (debugActivityDate(proof.at)===stamp && proof.run_id>run));
    const verified=Array.isArray(health?.verified_work)?health.verified_work.slice(0,25):[];
    const match=proof=>later(proof)&&proof.specialist===failure.specialist&&proof.step===failure.step;
    // An operational provider, a newer review and a fulfilled assignment are independent proofs.
    const recovered=verified.find(proof=>match(proof)&&proof.replaces_run_id===run);
    const credential=auth&&key&&verified.find(proof=>later(proof)&&proof.model_provider===provider&&proof.key_source===key);
    const assessment=(changed||auth)&&failure.specialist==='ob1'&&failure.stage==='Assessment'&&later(health?.last_assessment)
      ?health.last_assessment:null;
    const activity=verified.find(match);
    const proofText=row=>'Run '+row.run_id+' · '+initiativeDebugTime(row.at);
    if(credential)facts.push(['Later response · same provider and key source',proofText(credential)]);
    if(recovered)facts.push(['Recovery verified',proofText(recovered)]);
    else if(assessment)facts.push(['New assessment',proofText(assessment)+' · earlier plan superseded']);
    else if(activity)facts.push(['Later activity',proofText(activity)+' · no confirmed link to this assignment']);
    if(failure.search_retry_after&&initiativeDebugTime(failure.search_retry_after)!=='—')
      facts.push(['Search route eligible',initiativeDebugTime(failure.search_retry_after)]);
    for(const field of ['report_schema','report_field'])if(/^[a-z][a-z0-9_.-]{0,60}$/.test(failure[field]||''))
      facts.push([field==='report_schema'?'Report schema':'Rejected field',failure[field]]);
    return {facts,key,credentialRun:credential?.run_id,recovered:recovered?.run_id||assessment?.run_id||null,superseded:!!assessment&&!recovered};
  }

  function debugWorkflowFailureRows(failure,health) {
    const rows = [['Run',failure.run_id]];
    if (debugDashboardId(failure.action_id)) rows.push(['Action',failure.action_id]);
    const step = debugDashboardLabel('step',failure.step);
    if (step && step !== failure.stage) rows.push(['Assigned step',step]);
    for (const [label,key] of [['Failed step','stage'],['Execution phase','phase'],['Recorded reason','reason']]) {
      const value = debugFailureText(failure[key]);
      if (value) rows.push([label,value]);
    }
    const source = initiativeFailureSource(failure);
    if (source) rows.push(['Source family',source.label],['Source coverage',source.coverage]);
    for (const [label,key] of [['Code','reason_code'],['Run status','status'],['Action status','action_status'],['Executor','executor'],
      ['Evidence','evidence'],['AI diagnostic','model_diagnostic']]) {
      if (/^[a-z][a-z0-9_-]{0,63}$/.test(failure[key] || '')) rows.push([label,failure[key]]);
    }
    const storage=specialistFaultDetail(failure.storage_diagnostic);
    if(storage)rows.push(['Database diagnostic',storage]);
    const searchReasons={missing_extension:'PHP cURL or DOM extension unavailable',timeout:'Search request timed out',transport:'Connection failed',
      rate_limit:'Provider rate limit',provider_refused:'Provider declined automated search',http_error:'Provider returned an HTTP error',unverified_page:'Search results could not be verified'};
    if(Object.hasOwn(searchReasons,failure.search_failure))rows.push(['Public search',searchReasons[failure.search_failure]]);
    if (['invalid_json','object_required','unexpected_fields','invalid_disposition','missing_draft','invalid_draft','output_too_large','response_empty'].includes(failure.office_report_error)) {
      rows.push(['Office report rejection',failure.office_report_error]);
    }
    if (['output_too_large','invalid_json','invalid_envelope','invalid_job','invalid_job_sources','invalid_opportunities'].includes(failure.assessment_error)) {
      rows.push(['Assessment rejection',failure.assessment_error]);
    }
    if (['openai','anthropic'].includes(failure.model_provider)) {
      rows.push(['Recorded AI provider',failure.model_provider === 'openai' ? 'OpenAI' : 'Anthropic']);
    }
    if (['unconfirmed','rejected','response_recorded','recorded'].includes(failure.model_usage_state)) {
      rows.push(['Provider attempt evidence',failure.model_usage_state]);
    }
    if (Number.isSafeInteger(failure.model_http_status) && failure.model_http_status >= 100 && failure.model_http_status <= 599) {
      rows.push(['Provider HTTP status',failure.model_http_status]);
    }
    if (Number.isSafeInteger(failure.attempt) && Number.isSafeInteger(failure.max_attempts)) {
      rows.push(['Attempt',`${failure.attempt} of ${failure.max_attempts}`]);
    }
    const recovery=recoveryEvidence(failure,health);
    rows.push(...recovery.facts);
    const at = initiativeDebugTime(failure.at), retry = initiativeDebugTime(failure.retry_at);
    if (at !== '—') rows.push(['Recorded at',at]);
    if (failure.status === 'failed') rows.push(['Retry status',recovery.superseded?'A newer assessment superseded this plan.':recovery.recovered?'A later run succeeded. This run is closed.':
      recovery.facts.some(([label])=>['Fresh review eligible','Normal review eligible'].includes(label))?
        'Stopped before using stale inputs. A separate review can start at the time above.':'Run ended. No retry scheduled.']);
    if (failure.status === 'approved' && retry !== '—') rows.push(['Retry scheduled for',retry]);
    return rows;
  }

  // The planner describes a decision. Only the saved delivery record can prove a Chat post.
  function reviewDecisionLines(reviews,id) {
    const access=reviews?.authority?.[id];
    if(!access)return [];
    const words=code=>typeof code==='string'&&/^[a-z_]{1,48}$/.test(code)?code.replaceAll('_',' '):'unavailable';
    const lines=['Background review · '+words(access.review)];
    const route=reviews.engagement_routes?.[id];
    const paths={owner_rules:'Your saved Chat rules apply',prepare_privately:'Prepare privately',watch_only:'Watch only',
      verified_finding:'Ask only about a verified decision',specialist_workflow:'Use this specialist’s existing workflow',
      native_controls:'Use the feature’s own controls',rules_unavailable:'Waiting for saved rules',coordinate:'Review specialist reports',
      inactive:'Background review unavailable'};
    if(Object.hasOwn(paths,route))lines.push('Engagement · '+paths[route]);
    if(access.review==='eligible'){
      const actions={ask:'Ask if eligible',report:'Report if eligible',watch:'Watch privately',prepare:'Prepare privately',unavailable:'Rule unavailable'};
      for(const [trigger,detail] of Object.entries(reviews.trigger_routes?.[id]||{})){
        if(!/^[a-z_]{1,48}$/.test(trigger)||!Object.hasOwn(actions,detail?.action)||!Object.hasOwn(access.routes||{},trigger))continue;
        const until=detail.next_eligible_at;
        const cooldown=detail.pause==='offer_cooldown'&&Number.isSafeInteger(until)&&until>0&&until<1e11?
          ' · Offer cooldown until '+initiativeDebugTime(new Date(until*1000).toISOString()):'';
        lines.push('Rule · '+words(trigger)+' · '+actions[detail.action]+cooldown);
      }
      const routes=Object.values(access.routes||{});
      const counts=['ask','report','prepare','watch'].map(action=>[action,routes.filter(value=>value===action).length]);
      lines.push('Shared rules · '+(routes.length?counts.filter(([,n])=>n).map(([key,n])=>key+' '+n).join(' · '):words(access.shared_rules)));
    }
    const record=reviews.decisions?.[id];
    if(!record){
      if(access.review==='eligible'||id==='ob1')lines.push(reviews.decisions===null?
        'Decision receipt unavailable':'No current decision receipt');
      return lines;
    }
    const count=value=>Number.isSafeInteger(value)&&value>=0?String(value):'unknown';
    if(record.decision_status){
      lines.push('Decision status · '+words(record.decision_status)+' · '+words(record.contract_mode)+' contract'+
        (record.repair_attempted===true?' · repair attempted':'')+
        (record.preserved_holds>0?' · preserved holds '+count(record.preserved_holds):'')+
        (record.learned_style===true?' · learned preference supplied':'')+
        (record.open_overflow===true?' · more active work outside the sample':''));
    }
    if(Array.isArray(record.assignment_runs)&&record.assignment_runs.length)
      lines.push('Assignments · '+record.assignment_runs.slice(0,12).map(run=>'Run '+count(run)).join(', '));
    if(Array.isArray(record.subject_outcomes))for(const subject of record.subject_outcomes.slice(0,12)){
      if(!Number.isSafeInteger(subject?.subject)||subject.subject<1)continue;
      lines.push('Subject '+subject.subject+' in this plan · '+words(subject.state)+
        (subject.state==='queued'?' · Run '+count(subject.run_id):''));
    }
    if(record.inspections_received>0){
      const at=epoch=>Number.isSafeInteger(epoch)&&epoch>0&&epoch<1e11?new Date(epoch*1000).toLocaleString():'unknown';
      lines.push('Inspected '+at(record.inspected_epoch)+' · OB1 received '+count(record.inspections_received)+
        (record.inspections_received===1?' inspection at ':' inspections at ')+at(record.received_epoch));
    }
    lines.push('Last assessment · '+count(record.evidence_count)+' sources · '+count(record.report_count)+
      ' reports · '+count(record.assigned_count)+' prior assignments · '+count(record.tools_ready)+' ready tools');
    if(record.depth){
      lines.push((record.decision_validated===true?'Decision validated':'Planner reported')+' · '+words(record.depth)+' · '+words(record.basis)+' · preference '+words(record.preference)+
        ' · alternative '+words(record.alternative)+' · next '+words(record.next));
      const inspection=record.inspection;
      if(inspection){
        const seconds=inspection.recheck-inspection.reviewed;
        const gap=inspection.gap==='none'?'no gap reported':words(inspection.gap);
        const due=Number.isSafeInteger(seconds)&&seconds>0&&seconds<=300?' · review after '+seconds+'s':'';
        lines.push('Evidence · '+words(inspection.fact)+' · '+count(inspection.observations)+' checked · '+gap+due);
      }
      const comparison=record.comparison;
      if(comparison&&comparison.outcome!=='solo'){
        const advisor=typeof comparison.advisor==='string'&&/^[a-z0-9-]{1,48}$/.test(comparison.advisor)?
          comparison.advisor.replaceAll('-',' '):'';
        const label=advisor?(advisor==='ob1'?'OB1':advisor):'Peer review';
        const effect=comparison.effect?' · '+words(comparison.effect):'';
        lines.push(label+' · '+words(comparison.outcome)+effect+' · solo '+words(comparison.solo)+' · next '+words(record.next));
      }else if(!inspection&&(record.source_bound||record.peer_input)){
        lines.push([record.source_bound?'Source matched':'',record.peer_input?'Peer input cited':''].filter(Boolean).join(' · '));
      }
    }else lines.push('Instruction use unverified');
    const why={no_validated_decision:'No valid role decision was returned',hold:'Held for review',verify:'Verification needed',
      idle:'No further action recommended',existing_work:'Continuing an existing assignment',
      no_new_assignment:'No new job was admitted. No further reason was recorded.'};
    lines.push(record.outcome==='queued'?'Assignment queued':'No new assignment for this role'+
      (Object.hasOwn(why,record.no_assignment_reason)?' · '+why[record.no_assignment_reason]:''));
    return lines;
  }

  function debugWorkflowFailures(snapshot) {
    const failures = snapshot?.engagement?.workflow_failures;
    if (!Array.isArray(failures)) return [];
    const titles = new Map(debugSpecialists);
    return failures.slice(0,16).filter(failure => debugDashboardId(failure?.run_id) && titles.has(failure.specialist)).map(failure => ({
      specialist:failure.specialist,title:`${titles.get(failure.specialist)} · Run ${failure.run_id}`,
      retrying:failure.status==='approved'&&failure.reason_code==='lease_expired',
      recovered:recoveryEvidence(failure,snapshot.initiative).recovered,pairs:debugWorkflowFailureRows(failure,snapshot.initiative)
    }));
  }

  // Display evidence supplied by the scoped status read. Never interpolate raw
  // goals, exception text, route data, or unrecognized timeline strings.
  function dispatchRows(health) {
    const q=health?.queue_review;
    if(q===null)return [['Dispatch queue','Could not verify queue eligibility']];
    if(!Array.isArray(q?.rows))return [];
    const names=new Map(debugSpecialists);
    const seconds=n=>Number.isSafeInteger(n)&&n>=0?n+'s':'unknown';
    const rows=[['Dispatch queue',q.rows.length+' jobs shown'+(q.more?' · more pending':'')+
      ' · oldest past due '+seconds(q.oldest_due_seconds)+' · due time excludes recorded holds only']];
    for(const item of q.rows.slice(0,29)){
      if(!debugDashboardId(item?.run_id))continue;
      const reasons={due:'due for pickup',backoff:'retry scheduled',action_backoff:'action retry scheduled',
        pause:'paused',leased:'lease active',lease_expired:'lease recovery due',active:'executing',
        action_unavailable:'action unavailable',dependency:'waiting on dependency',budget:'budget hold',
        portfolio:'portfolio hold',capacity:'worker at capacity',unverified:'eligibility unverified'};
      rows.push(['Dispatch run '+item.run_id,[
        names.get(item.specialist)||(item.kind==='assessment'?'OB1':'Preparation'),
        Object.hasOwn(reasons,item.reason)?reasons[item.reason]:'eligibility unverified',
        'age '+seconds(item.age_seconds),'past due '+seconds(item.due_seconds),
        item.due_at?'due '+initiativeDebugTime(item.due_at):'',
        item.deadline_at?'source deadline '+initiativeDebugTime(item.deadline_at):'',
        Number.isSafeInteger(item.attempts)?'attempts '+item.attempts:''
      ].filter(Boolean).join(' · ')]);
    }
    return rows;
  }

  function executionTimelineRows(health) {
    if (health.execution_timeline === null) return [['Run timeline','Temporarily unavailable']];
    if (!Array.isArray(health.execution_timeline)) return [];
    const names = new Map(debugSpecialists), rows = [];
    const seconds = n => Number.isSafeInteger(n) && n >= 0;
    for (const run of health.execution_timeline.slice(0,debugSpecialists.length)) {
      if (!debugDashboardId(run?.run_id) || !['approved','executing','completed','failed','paused',
          'cancelled','approval_pending','queued'].includes(run.state)) continue;
      const parts = [names.get(run.specialist) || (run.kind === 'assessment' ? 'Assessment' : 'Preparation'),
        run.state.replaceAll('_',' ')];
      const when = (name, at) => {
        const text = initiativeDebugTime(at);
        if (text !== '—') parts.push(name+' '+text);
      };
      when('queued',run.queued_at);
      when('first claim',run.started_at);
      if (seconds(run.pickup_seconds)) parts.push('pickup '+run.pickup_seconds+'s');
      if (seconds(run.waiting_seconds)) parts.push('waiting '+run.waiting_seconds+'s');
      if (seconds(run.attempts)) parts.push('attempts '+run.attempts);
      if(run.state==='approved'&&run.retry==='lease_expired')
        parts.push(run.due_at?'lease expired, retry scheduled':'lease expired, awaiting eligible pickup');
      when('due',run.due_at);
      if (run.receipt === true && ['completed','failed'].includes(run.state)) {
        when('finished',run.finished_at);
        if (seconds(run.elapsed_seconds)) parts.push('elapsed '+run.elapsed_seconds+'s');
        if (run.state === 'failed' && ['source_changed','specialist_unavailable','assessment_sources_changed',
          'quota_exhausted','review_failed','model_unavailable','route_unavailable','assessment_unverified',
          'source_unavailable','public_search_unavailable'].includes(run.reason)) parts.push(run.reason.replaceAll('_',' '));
        if (run.state === 'completed' && run.kind === 'preparation') {
          if (run.delivery === 'posted' && debugDashboardId(run.message_id) && initiativeDebugTime(run.posted_at) !== '—')
            when('Chat message '+run.message_id+' posted',run.posted_at);
          else parts.push(['private','pending','withheld'].includes(run.delivery)?'delivery '+run.delivery:'delivery unverified');
          const why={native_presentation:'delivered by the source app if eligible',duplicate:'already covered',
            specialist_report:'sent to OB1 for review',question_spacing:'question spacing',transcript_history:'historical transcript',
            transcript_pacing:'transcript schedule',source_changed:'source changed',meeting_changed:'meeting changed',
            delivery_held:'waiting for delivery check',result_unavailable:'result unavailable',policy_changed:'permissions changed'};
          if(Object.hasOwn(why,run.delivery_reason))parts.push(why[run.delivery_reason]);
        }
      } else if (['completed','failed'].includes(run.state)) parts.push('receipt unverified');
      rows.push(['Run '+run.run_id,parts.join(' · ')]);
    }
    return rows;
  }

  function initiativeDebugReport(health, snapshot, readStatus, browserVoice, browserEyes, browserCanvas, signals = null) {
    const voiceLines = browserVoiceDebugLines(browserVoice);
    const eyesLines = eyesDebugLines(browserEyes,snapshot?.eyes,browserVoice);
    if (!health && !readStatus) return {current:['Waiting for verified status for this Chat.','',...browserChatCanvasLines(browserCanvas,null),
      '',...eyesLines,'',...voiceLines].join('\n'),history:''};
    health = health || {};
    const known = (field, value) => initiativeDebugValues[field].includes(value) ? value : '—';
    const time = initiativeDebugTime;
    const runtimeUnavailable = health.state === 'unavailable' || !initiativeDebugValues.state.includes(health.state);
    const policyLabels = {paused:'Off',off:'Off',starting:'Starting',linked_elsewhere:'Linked to another Chat'};
    const policyLabel = Object.hasOwn(policyLabels,health.state) ? policyLabels[health.state]
      : health.enabled === true ? 'On' : 'Could not verify';
    const routePending = !runtimeUnavailable && health.reason === 'route_check_required';
    const saved = debugVerifiedPosts(snapshot?.engagement)[0];
    const workerState = known('runner_state',health.runner_state);
    const rows = [
      ['State',known('state',health.state)],
      ['Reason',known('reason',health.reason)],
      ['Initiative',policyLabel],
      ['Route',routePending ? 'Pending check' : known('route',health.route)],
      ['Execution ready',routePending ? 'Pending check' : health.execution_ready === true ? 'Yes' : runtimeUnavailable ? 'Could not verify' : 'No'],
      ['Server worker',workerState === 'unknown' || (runtimeUnavailable && ['never_seen','—'].includes(workerState))
        ? 'Could not verify' : workerState],
      ['Last server sweep attempt',time(health.runner_last_attempt_at)],
      ['Last successful server sweep',time(health.runner_last_success_at)],
      ...(health.runner_service_result==='partial'?[['Scheduled work','Some checks failed during the last sweep']]:[]),
      ['Last open-Chat tick',time(health.foreground_last_tick_at)],
      ['Last saved proactive post',saved?.delivery === 'posted' && debugPostIdentity(saved)
        ? time(saved.at) + ' · Message ' + saved.message_id : 'Could not verify'],
      ['Sources last checked',time(health.last_checked_at)],
      ...(health.change_check_at?[['OB1 can recheck changes from',time(health.change_check_at)]]:[]),
      ...(health.routine_check_at?[['OB1 routine check due',time(health.routine_check_at)]]:[]),
      ['Last execution',time(health.last_execution_at)]
    ];
    const minute=health.minute_schedule;
    const pass=health.background_check;
    if(/^[a-z_]{2,40}$/.test(pass?.state||'')){
      rows.push(['Background check',[pass.state.replaceAll('_',' '),time(pass.at)].join(' · ')]);
      if(Number.isSafeInteger(pass.dispatch_seconds)&&pass.dispatch_seconds>=0){
        const timing=['dispatch '+pass.dispatch_seconds+'s'];
        if(Number.isSafeInteger(pass.work_seconds)&&pass.work_seconds>=0)timing.push('work '+pass.work_seconds+'s');
        if(debugDashboardId(pass.run))timing.push('run '+pass.run);
        if(debugDashboardId(pass.child))timing.push('assignment '+pass.child);
        if(debugDashboardId(pass.replacement))timing.push('fresh inputs for run '+pass.replacement);
        if(pass.continuation==='deferred')timing.push('assignment deferred');
        rows.push(['Last worker pickup',timing.join(' · ')]);
      }
      if(['delayed','overdue'].includes(pass.state))rows.push(['Worker pickup','Check Background delivery and Cloud processes in Admin.']);
    }
    rows.push(...dispatchRows(health),...executionTimelineRows(health));
    if(['completed','never_seen','limited','failed','overdue','busy','unknown'].includes(minute?.state)){
      if(Number.isSafeInteger(health.pickup_run_id)&&health.pickup_run_id>0)rows.push(['Queue pickup','Approved run '+health.pickup_run_id+' · worker rechecks eligibility']);
      const configured=[60,300,900].includes(minute.configured_seconds)?minute.configured_seconds:0;
      const period=minute.setting_applied&&configured?configured:minute.launch?.source==='quarter_hour'?900:minute.launch?.source==='five_minutes'?300:
        minute.launch?.source==='arguments'?60:minute.expected_seconds;
      const shared=[300,900].includes(period);
      const clock=minute.timer;
      const primary=!!clock&&clock.state!=='disabled';
      if(minute.interval_error)rows.push(['Admin interval','Unreadable. Check the saved worker setting.']);
      if(configured){
        const verified=primary?minute.timer_verified:minute.cadence_verified;
        rows.push(['Admin interval',configured/60+' min · '+(minute.setting_applied?
          (verified?'verified':'awaiting two successful passes'):'awaiting a worker report')]);
        const signals={running:'Running',disabled:'Cron only',starting:'Starting',stopped:'Stopped',
          unavailable:'Unavailable',limited:'Busy',stalled:'Signal overdue',failed:'Worker failed'};
        if(clock&&Object.hasOwn(signals,clock.state)){
          const age=Number.isSafeInteger(clock.age)&&clock.age>=0?' · signal '+clock.age+' seconds ago':'';
          rows.push(['Cloud timer',signals[clock.state]+age]);
          if(primary&&!['running','starting'].includes(clock.state))
            rows.push(['Timer check','Check Background delivery in Admin. Cron covers due work at its own interval.']);
        }
        if(['timer','cron'].includes(minute.pass_source))
          rows.push(['Last short pass source',minute.pass_source==='timer'?'Cloud timer':primary?'Cron backup':'Cron']);
        if(Number.isSafeInteger(minute.host_age)&&minute.host_age>=0){
          const gap=Number.isSafeInteger(minute.host_interval)&&minute.host_interval>0?minute.host_interval:0;
          rows.push([primary?'Last cron backup check':'Last host check',minute.host_age+' seconds ago'+(gap?' · '+gap+' seconds between checks':'')]);
        }
        if(!primary&&minute.host_overdue===true)
          rows.push(['Host schedule','The host is checking less often than requested. Check the cron interval.']);
      }
      if(['running','completed','limited','failed'].includes(minute.background))
        rows.push(['After the short sweep','Notifications, inbox and dispatch · '+minute.background]);
      if(minute.initiative_deferred===true)rows.push(['Initiative review','Deferred because the previous review was still running']);
      if(minute.dispatch_deferred===true)rows.push(['General queue','Another worker held the dispatch lock during the short sweep']);
      rows.push([shared?(period/60)+'-minute worker':minute.state==='never_seen'?'Scheduled short worker':'One-minute worker',minute.state.replaceAll('_',' ')],
        ['Last complete short pass',time(minute.last_success)]);
      if(Number.isSafeInteger(minute.interval_seconds)&&minute.interval_seconds>0)
        rows.push(['Last two completed short passes',minute.interval_seconds+' seconds apart'+(minute.cadence_verified?' · recent':'')]);
      const runner=minute.runner;
      if(['writable','read_only','unreadable','missing'].includes(runner?.storage)){
        rows.push(['Worker folder as seen by the website',runner.storage.replaceAll('_',' ')]);
        const modes={minute:'minute',cloud:'cloud',profile:'profile',all:'all',homeserver:'homeserver',invalid_executor:'invalid executor',
          missing_arguments:'CLI arguments unavailable',unreadable:'startup record unreadable',unrecorded:'no launch recorded in this installation'};
        if(Object.hasOwn(modes,runner.entry)){
          rows.push(['Last agent worker invocation',modes[runner.entry]+(runner.at?' · '+time(runner.at):'')]);
          if(/^\d{1,2}\.\d{1,2}$/.test(runner.php))rows.push(['Worker PHP',runner.php+' · MySQL '+(runner.mysql?'available':'missing')+' · mbstring '+(runner.mb?'available':'missing')]);
          if(minute.state==='never_seen'&&['cloud','all','profile','homeserver'].includes(runner.entry))
            rows.push(['Worker command check','The full and profile workers are separate. No short pass has finished on this installation.']);
        }
      }
      const launch=minute.launch;
      if(['arguments','five_minutes','quarter_hour'].includes(launch?.source))
        rows.push(['Scheduled startup method',minute.setting_applied?'Admin interval · '+period/60+' min':
          shared?'Short pass · every '+(period/60)+' minutes':'Worker with --executor=minute']);
      const stages={bootstrap:'Starting Cloud',database:'Connecting to database',delivery:'Checking alerts',lock:'Acquiring worker lock',sweep:'Running scheduled work',result:'Recording result',invalid_loop:'Invalid --loop option',unreadable:'Unreadable checkpoint',unrecorded:'No startup recorded'};
      if(Object.hasOwn(stages,launch?.stage)){
        rows.push(['Short worker started',time(launch.at)],['Last scheduled checkpoint',stages[launch.stage]]);
      }
      if(Number.isSafeInteger(minute.pending_seconds)&&minute.pending_seconds>=0)
        rows.push(['Latest scheduled command',minute.pending_seconds+' seconds without a result'+(minute.completion_overdue===true?' · check cron output at the last checkpoint':'')]);
      if(['overdue','never_seen','failed'].includes(minute.state))rows.push(['Schedule check',
        launch?.stage==='invalid_loop'?'Remove --loop from the scheduled job.':
        primary?'Check the Cloud timer and the last short worker checkpoint in Admin → Connections → Background delivery.':
        Number.isInteger(launch?.age)&&launch.age<=150?'Worker started. Check the last checkpoint and cron output for completion.':
        configured?'Check the short worker command and host interval in Admin → Connections → Background delivery.':
        shared?'Verify the agent-scheduled-worker-v1.php job every '+(period/60)+' minutes, PHP path and cron output.':
        'Check Background delivery in Admin. The default agent-scheduled-worker-v1.php command expects a five-minute schedule. Only schedule one short worker.']);
    }
    rows.push(...initiativeDebugCheckRows(health.runtime_diagnostic,'Runtime status check','Runtime database code'));
    if (initiativeDebugValues.policy_reason.includes(health.policy_reason)) rows.push(['AI service policy',health.policy_reason]);
    if (/^[a-z][a-z0-9_-]{0,63}$/.test(health.execution_diagnostic?.code || '')) {
      rows.push(['Current AI route check',health.execution_diagnostic.code]);
    }
    const retryAt = time(health.retry_due_at);
    if (retryAt !== '—') rows.push(['Retry due',retryAt]);
    const currentRows = [];
    const historyRows = [];
    const assessment = health.last_assessment;
    const latestAssessment = health.latest_assessment_run;
    const assessmentUnavailable = runtimeUnavailable || health.assessment_read === 'unavailable';
    const verified = initiativeDebugValues.outcome.includes(assessment?.outcome) && time(assessment.at) !== '—';
    const latest = verified && assessment.run_id === latestAssessment?.run_id && latestAssessment?.status === 'completed';
    const runId = value => Number.isSafeInteger(value) && value > 0;
    const statuses = {
      failed:'Failed',retry_scheduled:'Retry scheduled',running:'Working',queued:'Queued',
      interrupted:'Claim expired',paused:'Paused',cancelled:'Cancelled',unverified:'Completion could not be verified',
      sources_changed:'Sources changed. Waiting for a fresh assessment.'
    };
    if (assessmentUnavailable) {
      currentRows.push(['Latest assessment','Could not verify']);
      currentRows.push(...initiativeDebugCheckRows(health.assessment_diagnostic,'Assessment status check','Assessment database code'));
    } else if (verified && (latest || !latestAssessment)) {
      currentRows.push(['Latest assessment','Succeeded']);
      if (runId(assessment.run_id)) currentRows.push(['Assessment run',assessment.run_id]);
    } else if (runId(latestAssessment?.run_id) && Object.hasOwn(statuses,latestAssessment.status)) {
      const status = latestAssessment.status === 'failed' && latestAssessment.reason_code === 'assessment_sources_changed'
        ? 'sources_changed' : latestAssessment.status;
      currentRows.push(['Latest assessment',statuses[status]],['Assessment run',latestAssessment.run_id]);
      if (time(latestAssessment.at) !== '—') currentRows.push(['Assessment updated',time(latestAssessment.at)]);
      if (time(latestAssessment.retry_at) !== '—') currentRows.push(['Assessment retry due',time(latestAssessment.retry_at)]);
      if (/^[a-z][a-z0-9_-]{0,63}$/.test(latestAssessment.reason_code || '')
        && health.failure_detail?.run_id !== latestAssessment.run_id) currentRows.push(['Assessment code',latestAssessment.reason_code]);
    } else {
      currentRows.push(['Latest assessment',health.enabled ? 'No verified assessment recorded' : policyLabel === 'Off' ? 'Paused' : policyLabel]);
    }
    if (verified) {
      if (assessmentUnavailable || (!latest && latestAssessment)) {
        currentRows.push(['Last successful assessment',runId(assessment.run_id) ? `Run ${assessment.run_id}` : 'Succeeded']);
      }
      currentRows.push(['Plan verified at',time(assessment.at)]);
      if (Number.isSafeInteger(assessment.queued) && assessment.queued >= 0 && assessment.queued <= 8) {
        currentRows.push([latestAssessment&&!latest?'Jobs queued by last successful assessment':'Jobs queued by this assessment',assessment.queued]);
      }
      const changes=assessmentChanges(assessment);
      if(changes.length)currentRows.push(['Input review','Verified inputs · Run '+assessment.run_id],...changes);
      if (assessment.outcome === 'idle') currentRows.push(['Assessment result','No new jobs assigned']);
      if (assessment.outcome === 'existing_assignments') currentRows.push(['Assessment result','Work was already assigned']);
      if (Number.isSafeInteger(assessment.opportunities_discarded) && assessment.opportunities_discarded > 0
        && assessment.opportunities_discarded <= 8) {
        currentRows.push(['Invalid optional ideas discarded',assessment.opportunities_discarded]);
      }
      if (Number.isSafeInteger(assessment.activity_sources_omitted) && assessment.activity_sources_omitted > 0
        && assessment.activity_sources_omitted <= 8) {
        currentRows.push([changes.length?'Outdated inputs skipped before planning':'Outdated Recent activity items skipped',assessment.activity_sources_omitted]);
      }
    }
    const rejection = health.assessment_error;
    if (initiativeDebugValues.rejection.includes(rejection?.code)) {
      const historical = rejection.is_historical === true || latestAssessment && rejection.run_id !== latestAssessment.run_id;
      const target = historical ? historyRows : currentRows;
      target.push([historical ? 'Earlier assessment rejection' : 'Assessment rejection',rejection.code],
        ['Plan rejected at',time(rejection.at)]);
      const problems={unknown_reference:'Unknown source',repeated_reference:'Repeated source',primary_missing:'Primary source missing',
        duplicate_assignment:'Duplicate assignment',source_policy:'Tool and source policy mismatch'};
      if(rejection.code==='invalid_job_sources'&&Object.hasOwn(problems,rejection.source_issue))target.push(['Source validation',problems[rejection.source_issue]]);
      const pair=rejection.conflict;
      if(rejection.source_issue==='source_policy'&&/^[a-z_]{2,24}\.[a-z_]{2,24}$/.test(pair?.tool)&&/^[a-z_]{2,36}$/.test(pair?.kind))
        target.push(['Rejected tool and primary category',pair.tool+' · '+pair.kind.replaceAll('_',' ')]);
      if (Number.isSafeInteger(rejection.output_bytes) && rejection.output_bytes >= 0 && rejection.output_bytes <= 65536) {
        target.push(['Planner response bytes',rejection.output_bytes]);
      }
    }
    const failure = health.failure_detail;
    const failureRows = [];
    const supersededAssessment = failure?.stage === 'Assessment' && failure.reason_code === 'assessment_sources_changed';
    const assessmentFailure = failure?.run_id === latestAssessment?.run_id
      && ['failed','retry_scheduled'].includes(latestAssessment?.status)
      && latestAssessment.reason_code !== 'assessment_sources_changed';
    const currentFailure = !supersededAssessment && runId(failure?.run_id) && (assessmentFailure
      || failure.is_latest_run === true && (failure.stage !== 'Assessment' || !latestAssessment));
    if (runId(failure?.run_id)) {
      failureRows.push(supersededAssessment ? ['Recorded assessment','Superseded']
        : ['Recorded failure',currentFailure ? 'Latest run' : 'Earlier run']);
      failureRows.push(...debugWorkflowFailureRows(failure,health));
    }
    const format = ([label,value]) => `${label}: ${value}`;
    const lines = [];
    if (snapshot) {
      const release = /^[a-f0-9]{12}$/.test(snapshot.release || '') ? snapshot.release : 'No release manifest';
      lines.push(`Deployed build: ${release}`,`Snapshot taken: ${time(snapshot.observed_at)}`,'');
    }
    lines.push(...initiativeDeliverySummary(currentRows,snapshot?.engagement,browserVoice,browserCanvas));
    lines.push('','Current Initiative',...currentRows.map(format));
    if (currentFailure) lines.push('',failure.model_diagnostic==='provider_authentication'?
      'Last failed run · recorded credential rejection':'Current failure',...failureRows.map(format));
    if (snapshot) {
      const currentWork = debugSpecialists.map(([id,name]) => ({name,signal:signals?.get(id)}))
        .filter(({signal}) => signal?.details?.length);
      if (currentWork.length) {
        lines.push('','Specialist work');
        for (const {name,signal} of currentWork) lines.push('',`${name} · ${signal.label}`,...signal.details.map(format));
      }
      if (snapshot.engagement && typeof snapshot.engagement === 'object') {
        lines.push('','Current Chat engagement',...initiativeEngagementRows(snapshot.engagement,time).map(format));
        const assignments = snapshot.engagement.specialist_assignments;
        if (assignments && typeof assignments === 'object') {
          const statusRows = [];
          for (const [id,name] of debugSpecialists) {
            const assignment = assignments[id];
            const status = debugDashboardLabel('status',assignment?.status)
              || (assignment?.status === 'unavailable' ? 'Could not verify' : '');
            if (!status || !debugDashboardId(assignment?.run_id)) continue;
            const step = debugDashboardLabel('step',assignment.step);
            statusRows.push([name,[status,`Run ${assignment.run_id}`,step].filter(Boolean).join(' · ')]);
          }
          if (statusRows.length) lines.push('','Verified specialist assignments',...statusRows.map(format));
        }
        const recentPosts = verifiedChatPostLines(snapshot.engagement,browserCanvas);
        if (recentPosts.length) lines.push('',...recentPosts);
      }
      const learning = initiativeLearningRows(snapshot.learning);
      if (learning.length) lines.push('','Learning reviews',...learning.map(format));
      const marketing = marketingDebugDetails(snapshot.marketing);
      if (marketing) {
        lines.push('','Marketing campaign reports',...marketing.pairs.map(format));
        for (const group of marketing.groups) lines.push('',group.title,...group.pairs.map(format));
      }
      const failures = debugWorkflowFailures(snapshot);
      for(const [title,groups] of [['Recent workflow failures · Needs review',failures.filter(f=>!f.recovered)],
        ['Recovery history · Verified later',failures.filter(f=>f.recovered)]]){
        if(groups.length)lines.push('',title);
        for(const group of groups)lines.push('',group.title,...group.pairs.map(format));
      }
    }
    if (eyesLines.length) lines.push('',...eyesLines);
    lines.push('',...voiceLines);
    if (snapshot) {
      lines.push('','Gmail pipeline');
      const stages = Array.isArray(snapshot.gmail?.stages) ? snapshot.gmail.stages.slice(0,5) : [];
      for (const stage of stages) {
        const label = debugFailureText(stage?.label), detail = debugFailureText(stage?.detail);
        if (label && detail) lines.push(`${label} [${debugFailureText(stage.state) || 'unknown'}]: ${detail}`);
        if (/^[a-z][a-z0-9_]{0,63}$/.test(stage?.code || '')) lines.push(`  Code: ${stage.code}`);
      }
      if (!stages.length) lines.push('Gmail status unavailable.');
      if (debugFailureText(snapshot.gmail?.next_step)) lines.push(`Next step: ${debugFailureText(snapshot.gmail.next_step)}`);
    }
    lines.push('','Runtime details',...rows.map(format));
    if (readStatus) lines.unshift(readStatus,'');
    const history = [currentFailure ? '' : failureRows.map(format).join('\n'),historyRows.map(format).join('\n')]
      .filter(Boolean).join('\n\n');
    return {current:lines.join('\n'),history};
  }

  const legacyDebugSpecialists = [
    ['gmail','Gmail'],['planning','Planning & Scheduling'],['tasks','Tasks & Lists'],
    ['transcripts','Transcriptions'],['media','Media & Entertainment'],['profile','Profile'],['curiosity','Curiosity'],
    ['connected-sites','Connected Sites'],['canvas','Canvas Apps'],['research','Research'],
    ['coding','Coding'],['image-generator','Image Generator'],['mission','Missions'],
    ['marketing','Marketing'],['commerce','Commerce'],['development','Agent Development'],['app-suggestions','App Suggestions'],
    ['eyes','Agent Eyes'],['operator','Operator'],['ob1','OB1'],['brainstorm','Brainstorming']
  ];
  // Older Chat shells supply no catalog. OB1 is a runtime coordinator.
  const debugSpecialists = cfg.specialistLabels && typeof cfg.specialistLabels === 'object'
    ? [...Object.entries(cfg.specialistLabels).filter(([id,name]) =>
        /^[a-z][a-z0-9-]{0,47}$/.test(id) && typeof name === 'string' && name.trim()), ['ob1','OB1']]
    : legacyDebugSpecialists;
  for(const [id,name] of debugSpecialists){
    if(!Object.hasOwn(initiativeEngagementLabels.specialist,id))initiativeEngagementLabels.specialist[id]=name;
  }
  const debugOpportunityLanes = {research:'research',mission:'missions','app-suggestions':'app_suggestions','image-generator':'media_images',brainstorm:'brainstorm'};
  const debugCoverage = {ready:'Checked',limited:'Partially checked',unconfigured:'Source inactive',unavailable:'Could not check'};
  const debugHandoff = {working:'Preparing for Chat',queued:'Queued for Chat',waiting:'Ready for delivery',
    posted:'Posted in Chat',skipped:'Already handled',blocked:'Needs attention',unverified:'Delivery unverified'};
  const debugWorkTone = {executing:'working',queued:'working',approved:'working',failed:'warning',interrupted:'warning',
    unavailable:'warning',paused:'muted',cancelled:'muted',completed:'ready'};
  const debugActivityColors = {
    gmail:'#bf3b36',planning:'#82501b',tasks:'#2459a4',transcripts:'#7441aa',media:'#197254',profile:'#35647e',curiosity:'#a13e75',
    'connected-sites':'#11747e',canvas:'#5148a2',research:'#2c6c81',coding:'#38632c','image-generator':'#b04724',
    mission:'#59486c',marketing:'#ae4c5a',commerce:'#775919',development:'#46556d','app-suggestions':'#675cc1',eyes:'#256d56',operator:'#316a82',ob1:'#176984',brainstorm:'#176984',
  };
  const debugActivityLine = {
    flat:'M0 13 H96',waiting:'M0 13 H36 L40 11 L44 15 L48 13 H96',
    working:'M0 13 H12 L17 11 L20 15 L25 4 L30 22 L34 10 L40 13 H55 L59 11 L62 16 L67 5 L72 21 L76 10 L81 13 H96',
  };
  const debugRefreshInterval = 12000;
  const debugSnapshotMaxAge = 40000;
  const debugJobPhases = {analyzing:'Analyzing',researching:'Researching',brainstorming:'Brainstorming',coordinating:'Coordinating',
    presenting:'Presenting',reviewing:'Reviewing',preparing:'Preparing',monitoring:'Monitoring'};
  const debugJobDestinations = {chat:'Agent Chat',top_of_mind:'Top of Mind',private_preparation:'Private preparation',
    canvas_draft:'Canvas draft',canvas_proposal:'Canvas proposal',image_proposal:'Image proposal'};
  const debugJobTone = {working:'working',waiting:'muted',checked:'ready',stale:'warning',error:'warning',inactive:'muted'};
  const debugActivityDate = value => typeof value === 'string'
    && /^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d{3})?(?:Z|[+-]\d\d:\d\d)$/.test(value) ? Date.parse(value) : NaN;
  const debugReviewNotes = {candidate:'Question found and waiting for selection', ready:'Ready for Chat selection',
    higher_priority:'Higher-priority work is queued',report_only:'Available in the specialist report',
    awaiting_reply:'An earlier question is open',no_question:'No question was ready',
    handoff_pending:'A Chat handoff is already queued',no_playable_sources:'No playable item was found',
    verification_unavailable:'Delivery conditions could not be verified'};
  const debugDashboardLabel = (group,value) => Object.hasOwn(initiativeEngagementLabels[group],value) ? initiativeEngagementLabels[group][value] : '';
  const debugDashboardId = value => Number.isSafeInteger(value) && value > 0;

  function debugActivityClock(current) {
    const observed = current.activityObservation;
    if (!observed) return null;
    const age = Math.max(0,performance.now() - observed.started);
    return {now:observed.serverAt+age,age};
  }

  function debugActivitySignals(current) {
    const clock = debugActivityClock(current);
    return new Map(debugSpecialists.map(([id]) => [id,debugSpecialistActivity(current,id,clock)]));
  }

  function debugProjectedJob(job,clock) {
    if (!job || !Object.hasOwn(debugJobPhases,job.phase)) return null;
    const phase = debugJobPhases[job.phase];
    const work = debugFailureText(job.action).slice(0,120);
    const at = debugActivityDate(job.at);
    const expiry = debugActivityDate(job.expires_at);
    if (!work || (Number.isFinite(at) && at > clock.now + 1000)) return null;
    const message = debugDashboardId(job.message_id) ? `Message ${job.message_id}` : '';
    const destination = Object.hasOwn(debugJobDestinations,job.destination) && !(job.state === 'completed' && job.destination === 'chat' && !message)
      ? debugJobDestinations[job.destination] : '';
    const run = debugDashboardId(job.run_id) ? `Run ${job.run_id}` : '';
    const involved = Array.isArray(job.inputs) ? debugSpecialists.filter(([id]) => job.inputs.includes(id)).map(([,name]) => name) : [];
    const details = [['Current job',work],['Work phase',phase],['Work run',run],['Work destination',destination],['Work message',message],
      ['Waiting for', ['queued','waiting'].includes(job.state) ? debugActivityDate(job.next_at) > clock.now
        ? 'Next eligible time' : job.phase === 'presenting' ? 'Chat delivery' : 'Worker pickup' : ''],
      ['Next attempt',debugActivityDate(job.next_at) > clock.now ? initiativeDebugTime(job.next_at) : ''],
      ['Checkpoint observed',Number.isFinite(at) ? initiativeDebugTime(job.at) : ''],['Specialist inputs',involved.join(', ')]]
      .filter(([,value]) => value);
    const view = (state,label,expires = null) => ({state,label,expires,intensity:0,work,details});
    switch (job.state) {
      case 'working': return Number.isFinite(expiry)
        ? expiry > clock.now ? view('working',phase,expiry) : view('stale','Claim expired') : view('stale','Claim unverified');
      case 'queued':
        if (Number.isFinite(at) && clock.now-at>=3600000 && !(debugActivityDate(job.next_at)>clock.now))
          return view('stale','Queued · no new checkpoint for '+Math.floor((clock.now-at)/60000)+' min');
        return view('waiting',job.phase === 'presenting' ? 'Delivery queued' : 'Queued');
      case 'waiting': return view('waiting',job.phase === 'presenting' ? 'Waiting to post' : 'Waiting for next step');
      case 'completed':
        if (job.destination === 'chat' && message) return view('checked','Posted in Chat');
        if (job.destination === 'top_of_mind') return view('checked','Saved to Top of Mind');
        if (job.destination === 'canvas_draft') return view('checked','Canvas draft saved');
        if (job.destination === 'canvas_proposal') return view('checked','Canvas proposal saved');
        if (job.destination === 'image_proposal') return view('checked','Image proposal saved');
        return view('checked','Completed');
      case 'monitoring': return Number.isFinite(at) && job.phase === 'monitoring' ? view('checked','Monitoring') : null;
      case 'failed': return view('error','Job failed');
      case 'interrupted': return view('stale','Claim expired');
      case 'paused': return view('inactive','Paused');
      default: return null;
    }
  }

  // The short check is independent of the full dashboard. Do not borrow its
  // observation time for an older snapshot or show a previous policy's data.
  function workCheckpoint(current,id) {
    const check=current.checkpoint;
    if(!check||initiativeSupersededRevisions.has(check.revision)||performance.now()-check.started>=debugSnapshotMaxAge
      ||!Object.hasOwn(check.roles||{},id))return null;
    const item=check.roles[id];
    const names={inspecting:'Inspecting sources',retry_scheduled:'Retry scheduled',inspection_interrupted:'Review interrupted',
      due:'Review due',first_review:'First review scheduled',awaiting_ob1:'Awaiting OB1 review',scheduled:'Review scheduled',
      on_request:'On request',paused:'Paused',invalid:'Review unavailable',off:'Off',unobserved:'No verified review yet',
      coordinating:'Coordinating',reviewed:'Assessment verified',queued:'Queued',failed:'Assessment failed',unverified:'Receipt missing'};
    if(!Object.hasOwn(names,item?.phase))return null;
    const pairs=[['Worker check',initiativeDebugTime(check.at)]];
    if(['ready','limited','unavailable','unconfigured','queue_only','unobserved'].includes(item.coverage))
      pairs.push(['Source coverage',item.coverage.replaceAll('_',' ')]);
    if(Number.isSafeInteger(item.findings)&&item.findings>=0)pairs.push(['Findings',String(item.findings)]);
    for(const [key,label] of [['attempt_epoch','Last attempt'],['checked_epoch','Last verified review'],['eligible_epoch','Next eligible review']])
      if(Number.isSafeInteger(item[key])&&item[key]>0&&item[key]<1e11)pairs.push([label,initiativeDebugTime(new Date(item[key]*1000).toISOString())]);
    if(debugDashboardId(item.run_id))pairs.push(['Run',String(item.run_id)]);
    if(Number.isSafeInteger(item.waiting_seconds)&&item.waiting_seconds>0)pairs.push(['Waiting for pickup',item.waiting_seconds+'s']);
    if(item.retry_at&&initiativeDebugTime(item.retry_at)!=='—')pairs.push(['Retry',initiativeDebugTime(item.retry_at)]);
    for(const fault of [item.reader_fault,item.queue_fault,item.coordination_fault])
      if(fault)pairs.push(['Blocker',specialistFaultDetail(fault)]);
    return {label:names[item.phase],pairs};
  }

  function debugSpecialistActivity(current,id,clock) {
    const view = (state,label,expires = null,intensity = 0) => ({state,label,expires,intensity});
    if(id==='operator'){
      const phone=window.VP3PhoneWorkspaceV1?.operatorDiagnostics?.(current.conversationId,pageAgent,debugWorkerObservation(current));
      if(!phone)return view('inactive','Phone status unavailable');
      return {...view(phone.working?'working':phone.registered?'checked':'waiting',phone.working?'Call in progress':phone.registered?'Browser registered':'Browser offline'),details:phone.pairs};
    }
    const {snapshot} = current;
    if (current.conversationId === 0) return view('inactive',current.connectionState&&current.connectionState!=='ready'?'Waiting for Chat':'Save this Chat');
    if(!snapshot||!clock||current.readFailed){
      const proof=workCheckpoint(current,id);
      if(proof)return view('waiting',proof.label);
    }
    if (!snapshot || !clock) return current.readFailed ? view('stale','Latest read unavailable') : view('inactive','Waiting for a snapshot');
    if (current.readFailed || clock.age >= debugSnapshotMaxAge) {
      const scan = snapshot.engagement?.specialist_scan;
      const coverage = scan?.specialists?.[id]?.coverage;
      const labels = {ready:'checked',limited:'partially checked',unavailable:'could not check',unconfigured:'source inactive'};
      if (Object.hasOwn(labels,coverage) && Number.isFinite(debugActivityDate(scan.at))) {
        return view('stale','Last scan: ' + labels[coverage] + ' · ' + initiativeDebugTime(scan.at));
      }
      return view('stale',current.readFailed ? 'Latest read unavailable' : 'Snapshot out of date');
    }
    if (snapshot.initiative?.state === 'paused') return view('inactive','Paused');
    if (snapshot.initiative?.state === 'off') return view('inactive','Initiative off');
    if (snapshot.initiative?.state === 'linked_elsewhere') return view('inactive','Linked to another Chat');
    if (snapshot.initiative?.state === 'unavailable') return view('error','Runtime unavailable');
    const engagement = snapshot.engagement || {};
    const projectedJob = engagement.specialist_jobs?.[id];
    const projected = debugProjectedJob(projectedJob,clock);
    const direct = engagement.specialist_activity?.[id];
    const directExpiry = debugActivityDate(direct?.expires_at);
    const opportunity = engagement.opportunity_checks?.[debugOpportunityLanes[id]];
    const assignment = engagement.specialist_assignments?.[id] || opportunity?.assignment;
    const assignmentExpiry = debugActivityDate(assignment?.lease_expires_at);
    const jobs = Array.isArray(snapshot.initiative?.active_jobs) ? snapshot.initiative.active_jobs.filter(job =>
      (job?.specialist || (job?.kind === 'assessment' ? 'ob1' : null)) === id && Number.isSafeInteger(job.expiresAt)) : [];
    const liveJobs = jobs.filter(job => job.expiresAt > clock.now);
    const job = liveJobs[0];
    const handoff = engagement.specialist_handoffs?.[id];
    const scan = engagement.specialist_scan?.specialists?.[id];
    const directActive = ['scanning','working'].includes(direct?.state) && directExpiry > clock.now;
    const assignmentActive = assignment?.status === 'executing' && assignmentExpiry > clock.now;
    if (projected?.state === 'working' || directActive || assignmentActive || job) {
      const phases = {analyzing:'Analyzing',brainstorming:'Brainstorming',planning:'Planning'};
      const phase = Object.hasOwn(phases,job?.coordination_phase) ? phases[job.coordination_phase] : '';
      const label = directActive ? (direct.state === 'scanning' ? 'Scanning' : 'Analyzing')
        : phase || (job?.kind === 'assessment' ? 'Assessing' : 'Working');
      const ids = new Set(liveJobs.map(item => item.id).filter(id => typeof id === 'string' && /^workflow:[1-9]\d{0,17}$/.test(id)));
      if (assignmentActive && debugDashboardId(assignment.run_id)) ids.add(`workflow:${assignment.run_id}`);
      if (projected?.state === 'working' && debugDashboardId(projectedJob.run_id)) ids.add(`workflow:${projectedJob.run_id}`);
      const expiry = Math.min(directActive ? directExpiry : Infinity,assignmentActive ? assignmentExpiry : Infinity,
        projected?.state === 'working' ? projected.expires : Infinity,...liveJobs.map(item => item.expiresAt));
      const status = projected?.state === 'working' ? projected.label : label;
      const signal = view('working',ids.size > 1 ? `${status} · ${ids.size} active jobs` : status,expiry,Math.min(3,Math.max(1,ids.size)));
      const currentWork = projected?.state === 'working' ? {...projected,...signal} : signal;
      // Keep the report and meter on the same verified lease. A direct scan
      // or another job on the same specialist cannot supply its progress.
      const selected = projected?.state === 'working' ? projectedJob.run_id :
        directActive ? null : assignmentActive ? assignment.run_id : undefined;
      const checkpoint = debugDashboardId(selected) ? liveJobs.find(row=>row.id==='workflow:'+selected) :
        selected===undefined && projected?.state!=='working' && liveJobs.length===1 ? job : null;
      if (checkpoint && ids.has(checkpoint.id)) {
        currentWork.workflow = checkpoint.id;
        const amount = checkpoint.progress_percent;
        if (Number.isInteger(amount) && amount>=0 && amount<100) {
          currentWork.progress = amount;
          currentWork.details = [...(currentWork.details || []),['Stage progress',amount+'%']];
        }
      }
      return currentWork;
    }
    if (projected) return projected;
    if (id === 'ob1') {
      const assessment = snapshot.initiative?.latest_assessment_run;
      if (assessment?.status === 'queued') return view('waiting','Assessment queued');
      if (assessment?.status === 'retry_scheduled') return view('waiting','Assessment retry scheduled');
      if (assessment?.status === 'interrupted') return view('stale','Assessment claim expired');
      if (assessment?.status === 'failed') return assessment.reason_code === 'assessment_sources_changed'
        ? view('waiting','Sources changed') : view('error','Assessment failed');
      if (assessment?.status === 'unverified') return view('error','Assessment unverified');
      if (assessment?.status === 'paused') return view('inactive','Assessment paused');
    }
    if (assignment?.status === 'interrupted' || (assignment?.status === 'executing' && Number.isFinite(assignmentExpiry))
      || Number.isFinite(directExpiry) || jobs.length) {
      return view('stale','Claim expired');
    }
    if (assignment?.status === 'executing' || handoff?.state === 'working') return view('stale','Claim unverified');
    if (assignment?.status === 'paused') return view('inactive','Paused');
    if (['approved','queued'].includes(assignment?.status) || handoff?.state === 'queued') return view('waiting','Queued');
    if (handoff?.state === 'waiting') return view('waiting','Awaiting Chat delivery');
    if (assignment?.status === 'failed' || opportunity?.state === 'failed') return view('error','Last work failed');
    if (assignment?.status === 'unavailable' || scan?.coverage === 'unavailable') return view('error','Could not verify');
    if (id === 'gmail' && Array.isArray(snapshot.gmail?.stages) && snapshot.gmail.stages.some(stage =>
      ['blocked','overdue','failed'].includes(stage?.state))) return view('error','Needs attention');
    if (id === 'gmail' && Array.isArray(snapshot.gmail?.stages)) {
      const stages = snapshot.gmail.stages;
      if (stages.some(stage => stage?.state === 'retrying')) return view('waiting','Inbox retry scheduled');
      if (stages.some(stage => stage?.label === 'Content analysis' && stage.state === 'partial')) return view('checked','Partial inbox analysis');
      if (stages.some(stage => stage?.label === 'Classification' && stage.state === 'complete')) return view('checked','Inbox classification complete');
    }
    if (scan?.offer_gate === 'handoff_pending') return view('waiting','Awaiting Chat delivery');
    const waitingGate = scan?.handoff_gate || scan?.offer_gate;
    if (['cooldown','idle_spacing','owner_turn_pending','quiet_chat_required','recent_proactive_post','playing','higher_priority'].includes(waitingGate)) {
      return view('waiting','Waiting for next step');
    }
    if (id === 'ob1' && snapshot.initiative?.last_assessment) return view('checked','Assessment saved');
    if (id === 'marketing' && snapshot.marketing?.coverage === 'unavailable') return view('error','Could not verify');
    if (id === 'marketing' && ['ready','limited'].includes(snapshot.marketing?.coverage)) return view('checked','Campaigns checked');
    if (scan?.coverage === 'unconfigured' || (id === 'marketing' && snapshot.marketing?.coverage === 'unconfigured')) {
      return view('inactive','Source inactive');
    }
    if (['ready','limited'].includes(scan?.coverage) && !engagement.role_reviews?.roles?.[id]) {
      const at = debugActivityDate(engagement.specialist_scan?.at);
      if (Number.isFinite(at) && at <= clock.now) {
        return {...view('checked','Monitoring'),work:'Last specialist check',details:[['Checkpoint observed',initiativeDebugTime(engagement.specialist_scan.at)]]};
      }
      return view('inactive','No current work verified');
    }
    const review=engagement.owner_review?.roles?.[id];
    if(review&&Object.hasOwn(ownerReviewLabels,review.state)){
      const [tone,label]=ownerReviewLabels[review.state];
      const details=[['Last completed',review.checked],['Attempt',review.attempt],['Next review',review.next],
        ['Reviewed by OB1',review.reviewed_by_ob1]].filter(([,at])=>Number.isSafeInteger(at)&&at>0&&at<1e11)
        .map(([name,at])=>[name,initiativeDebugTime(new Date(at*1000).toISOString())]);
      return {...view(tone,label),details};
    }
    if (scan?.coverage === 'ready') return view('checked','Last scan complete');
    if (scan?.coverage === 'limited') return view('checked','Partially checked');
    if (assignment?.status === 'completed') return view('checked','Last work completed');
    return view('inactive','No activity verified');
  }

  const ownerReviewLabels={
    retrying:['error','Review retry scheduled'],unavailable:['error','Review unavailable'],
    limited:['waiting','Partial review'],reviewing:['waiting','Review in progress'],
    awaiting_ob1:['waiting','Waiting for OB1'],due:['waiting','Review due'],quiet:['checked','Checked · Quiet'],
    reviewed:['checked','Finding reviewed'],assessed:['checked','Assessment saved'],
    awaiting_review:['inactive','No completed review'],awaiting_assessment:['inactive','Awaiting assessment'],
    unconfigured:['inactive','Source not configured'],queue_only:['waiting','Only the queue was checked'],
    on_request:['inactive','On request'],paused:['inactive','Paused']
  };
  function ownerReviewLines(view){
    if(!view)return [];
    const status=['ready','partial','upgrade_required','unavailable','inactive'].includes(view.state)?view.state:'unavailable';
    const lines=['','OB1 review · '+status.replaceAll('_',' ')+(view.quiet===true?' · Quiet hours':'')];
    if(!Array.isArray(view.items))return lines;
    const valid=value=>/^[a-z_]{2,25}$/.test(value||'')?value.replaceAll('_',' '):'unknown';
    const devices=(items,reason)=>Array.isArray(items)&&items.length?items.map(valid).join(', '):valid(reason||'no_receipt');
    const bell=c=>valid(c?.bell==='unconfirmed'?c.bell_reason||c.bell:c?.bell);
    if(view.companion){
      const receipt=view.companion;
      lines.push('Phone dispatch · '+valid(receipt.reason)+(Number.isSafeInteger(receipt.oldest_unsent)?
        ' · oldest pending '+receipt.oldest_unsent+'s':'')+(receipt.limited?' · partial history':''));
      for(const e of (receipt.events||[]).slice(0,12)){
        lines.push(valid(e.kind)+' · '+valid(e.state)+' · revision '+Number(e.revision)+' · attempts '+Number(e.attempts)
          +['dispatch_started','provider_replied','accepted'].filter(k=>e[k]===true&&e.state!==k).map(k=>' · '+valid(k)).join('')
          +' · display '+valid(e.display)+(e.opened&&e.state!=='opened'?' · opened':''));
      }
    }
    for(const phone of (Array.isArray(view.phone)?view.phone:[]).slice(0,8)){
      if(Number.isSafeInteger(phone?.message)&&phone.message>0)lines.push('Message '+phone.message+' · Main push '+
        devices(phone.channels?.main_push,phone.channels?.main_reason)+' · Paired phone '+
        devices(phone.channels?.phone_push,phone.channels?.phone_reason)+' · Bell '+bell(phone.channels));
    }
    for(const item of view.items.slice(0,64)){
      if(!/^[a-f0-9]{12}$/.test(item?.id)||!debugSpecialists.some(([id])=>id===item.role))continue;
      const c=item.channels;
      lines.push([item.id,item.role,valid(item.priority),valid(item.route),valid(item.stage),valid(item.response),valid(item.outcome),
        ...(item.execution?['Preparation '+valid(item.execution),item.verified?'Result verified':'Result unconfirmed']:[]),
        ...(c?['Bell '+bell(c),'Voice '+valid(c.voice)+(c.voice_reason?' ('+valid(c.voice_reason)+')':''),'Main push '+devices(c.main_push,c.main_reason),'Phone '+devices(c.phone_push,c.phone_reason)]:[])].join(' · '));
    }
    return lines;
  }

  function createDebugActivity(current,container) {
    const ordered = [...debugSpecialists].sort(([a],[b]) => Number(b==='brainstorm')-Number(a==='brainstorm'));
    for (const [id,title] of ordered) {
      const lane = document.createElement('li');
      lane.style.setProperty('--initiative-debug-signal',debugActivityColors[id] || '#426577');
      const name = document.createElement('span');
      name.className = 'initiative-debug-signal-name';
      name.textContent = title;
      const svg = document.createElementNS('http://www.w3.org/2000/svg','svg');
      svg.setAttribute('viewBox','0 0 96 26');
      svg.setAttribute('preserveAspectRatio','none');
      svg.setAttribute('aria-hidden','true');
      svg.setAttribute('focusable','false');
      const base = document.createElementNS(svg.namespaceURI,'path');
      const pulse = document.createElementNS(svg.namespaceURI,'path');
      pulse.setAttribute('class','initiative-debug-signal-pulse');
      svg.append(base,pulse);
      const status = document.createElement('span');
      status.className = 'initiative-debug-signal-status';
      const work = document.createElement('span');
      work.className = 'initiative-debug-signal-work';
      lane.append(name,svg,status,work);
      container.append(lane);
      current.activityLanes.set(id,{lane,status,work,base,pulse});
    }
  }

  function renderDebugActivity(current,signals = debugActivitySignals(current)) {
    const observed = current.activityObservation;
    const clock = debugActivityClock(current);
    let changeAt = clock && !current.readFailed && clock.age < debugSnapshotMaxAge
      ? observed.started + debugSnapshotMaxAge : Infinity;
    for (const [id,line] of current.activityLanes) {
      const signal = signals.get(id);
      if (line.lane.dataset.signal !== signal.state) {
        line.lane.dataset.signal = signal.state;
        const path = debugActivityLine[signal.state] || debugActivityLine.flat;
        line.base.setAttribute('d',path);
        line.pulse.setAttribute('d',path);
      }
      if (line.lane.dataset.intensity !== String(signal.intensity)) line.lane.dataset.intensity = String(signal.intensity);
      if (line.status.textContent !== signal.label) line.status.textContent = signal.label;
      if (line.work.textContent !== (signal.work || '')) line.work.textContent = signal.work || '';
      if (signal.expires !== null) changeAt = Math.min(changeAt,observed.started+signal.expires-observed.serverAt);
    }
    if (changeAt === current.activityChangeAt) return;
    window.clearTimeout(current.activityTimer);
    current.activityChangeAt = changeAt;
    if (Number.isFinite(changeAt)) current.activityTimer = window.setTimeout(() => {
      current.activityChangeAt = null;
      if (initiativeDebug === current && current.panel.open) updateInitiativeDebug();
    },Math.max(50,changeAt - performance.now()));
  }

  const marketingDebugLabels = {
    coverage:{ready:'Campaign sources checked',limited:'Campaign coverage is partial',unconfigured:'Campaign sources inactive',unavailable:'Campaign sources unavailable'},
    campaign:{draft:'Draft',scheduled:'Scheduled',active:'Active',paused:'Paused',completed:'Completed',archived:'Archived'},
    mode:{in_person:'In person',online:'Online',unverified:'Campaign mode unverified'},
    readiness:{ready:'Ready',needs_setup:'Needs setup',limited:'Review coverage limited'},
    check:{ready:'Ready',missing:'Missing',limited:'Could not fully verify',not_applicable:'Not applicable'},
    checkName:{location:'Business location',claim_code:'Claim or QR code',reward:'Reward',audience:'Audience'},
    window:{not_open:'Not open',upcoming:'Upcoming',open:'Open',closed:'Closed'},
    observation:{observed:'Observed',unobserved:'No saved observation',unavailable:'Reporting unavailable'},
    decisionType:{'offer-eligibility':'Offer eligibility',fatigue:'Audience fatigue','low-observed-conversion':'Low observed conversion','conflict-volume':'Campaign conflicts'},
    decisionStatus:{proposed:'Proposed',accepted:'Accepted',dismissed:'Dismissed'},
    artifactState:{saved:'Saved',reviewed:'Reviewed',published:'Published',linked:'Linked',unavailable:'Unavailable'},
  };
  const marketingDebugObservations = {
    claims:{title:'Recorded reward claims',metrics:{reward_redemptions:'Redemptions'}},
    redemptions:{title:'Campaign reward outcomes',metrics:{reward_redemptions:'Redemptions',decisions_sampled:'Decisions sampled'}},
    promotion:{title:'Tracked promotion outcomes',metrics:{clicks:'Clicks',checkout_starts:'Checkout starts',paid_orders:'Paid orders',refunded_orders:'Refunded orders'}},
  };
  const marketingLabel = (group,value) => Object.hasOwn(marketingDebugLabels[group],value) ? marketingDebugLabels[group][value] : '';
  const marketingText = (value,limit = 160) => typeof value === 'string' ? value.replace(/[\x00-\x1f\x7f]/g,' ').trim().slice(0,limit) : '';
  const marketingDate = value => {
    const formatted = initiativeDebugTime(value);
    return formatted === '—' ? '' : formatted;
  };

  function marketingDebugDetails(marketing) {
    const coverage = marketingLabel('coverage',marketing?.coverage);
    if (!coverage) return null;
    const groups = [];
    let needsSetup = 0;
    for (const campaign of Array.isArray(marketing.campaigns) ? marketing.campaigns.slice(0,5) : []) {
      const title = marketingText(campaign?.name);
      if (!title) continue;
      const pairs = [];
      const add = (label,values) => {
        const value = values.filter(Boolean).join(' · ');
        if (value) pairs.push([label,value]);
      };
      add('Business',[marketingText(campaign.business)]);
      add('Location',[marketingText(campaign.location)]);
      add('Campaign status',[marketingLabel('campaign',campaign.status),debugDashboardId(campaign.version) ? `Version ${campaign.version}` : '']);
      const campaignStart = marketingDate(campaign.starts_at), campaignEnd = marketingDate(campaign.ends_at);
      add('Campaign window',[marketingLabel('window',campaign.window_state),
        campaignStart && `Starts ${campaignStart}`,campaignEnd && `Ends ${campaignEnd}`]);
      const readiness = campaign.readiness;
      if (readiness?.state === 'needs_setup') needsSetup += 1;
      add('Readiness',[marketingLabel('readiness',readiness?.state),marketingLabel('mode',readiness?.mode)]);
      for (const [key,name] of Object.entries(marketingDebugLabels.checkName)) {
        const check = readiness?.checks?.[key];
        const checkStatus = marketingLabel('check',check?.state);
        if (!checkStatus) continue;
        const next = marketingText(check.next_step,240);
        add(name,[checkStatus,marketingText(check.detail,240),next && `Next: ${next}`]);
      }
      for (const [key,description] of Object.entries(marketingDebugObservations)) {
        const observation = campaign.outcomes?.observations?.[key];
        const observed = marketingLabel('observation',observation?.state);
        if (!observed) continue;
        const start = marketingDate(observation.window_start), end = marketingDate(observation.window_end);
        const period = start && end ? `${start} to ${end}` : start ? `From ${start}` : end ? `Through ${end}` : '';
        const totals = [];
        if (observation.state === 'observed') {
          for (const [metric,label] of Object.entries(description.metrics)) {
            const value = observation.metrics?.[metric];
            if (Number.isSafeInteger(value) && value >= 0) totals.push(`${label} ${value}`);
          }
        }
        add(description.title,[observed,period,...totals]);
      }
      for (const decision of Array.isArray(campaign.outcomes?.decisions) ? campaign.outcomes.decisions.slice(0,5) : []) {
        const type = marketingLabel('decisionType',decision?.type);
        const state = marketingLabel('decisionStatus',decision?.status);
        if (type && state) add('Saved decision',[type,state,marketingDate(decision.at)]);
      }
      for (const artifact of Array.isArray(campaign.artifacts) ? campaign.artifacts.slice(0,4) : []) {
        const label = marketingText(artifact?.label,80);
        const state = marketingLabel('artifactState',artifact?.state);
        if (label && state) add(label,[state,marketingDate(artifact.at)]);
      }
      groups.push({title,pairs});
    }
    const pairs = [['Campaign evidence',coverage]];
    if (Array.isArray(marketing.campaigns)) pairs.push(['Campaigns shown',String(groups.length)]);
    if (needsSetup) pairs.push(['Campaigns needing setup',String(needsSetup)]);
    return {coverage,groups,pairs,
      needsSetup,summary:groups.length ? [
        `${groups.length} ${groups.length === 1 ? 'campaign' : 'campaigns'} shown`,
        needsSetup && `${needsSetup} ${needsSetup === 1 ? 'needs' : 'need'} setup`
      ].filter(Boolean).join(' · ') : ''};
  }

  function debugSpecialistStatus(current,id,failures = [],signal = null) {
    const {snapshot,conversationId} = current;
    if (conversationId === 0) return {status:current.connectionState&&current.connectionState!=='ready'?'Waiting for Chat':'Save this Chat',tone:'muted',summary:''};
    if(id==='operator')return {status:signal?.label||'Phone status unavailable',tone:debugJobTone[signal?.state]||'muted',summary:'Incoming routing and voicemail',pairs:signal?.details||[],groups:[]};
    const mailboxPairs = workCheckpoint(current,id)?.pairs||[];
    if (id === 'gmail') {
      const local=window.VP3GmailInboxInitialV1?.scanDiagnostics?.(conversationId);
      const m = snapshot?.gmail?.monitor || local;
      if(Number.isSafeInteger(local?.lastArrivalCount)&&local.lastArrivalCount>0)
        mailboxPairs.push(['Last nonempty inbox review',initiativeDebugTime(local.lastArrivalAt)+' · '+local.lastArrivalCount+' messages']);
      if(local?.pending===true)mailboxPairs.push(['Gmail delivery','Waiting for a private Chat post']);
      if(debugDashboardId(local?.messageId)&&debugDashboardId(local?.chatId)){
        const place=local.chatId!==conversationId?'in another private Chat':local.rendered?'card loaded in this Chat':'missing from this view';
        mailboxPairs.push(['Last saved Gmail post','Chat '+local.chatId+' · Message '+local.messageId+' · '+place]);
      }
      if (m) {
        for (const [label,result] of [['Scheduled Gmail worker',m.scheduled_scan],['Latest Gmail scan',m.scan_result]]) {
          if (result?.summary) mailboxPairs.push([label,initiativeDebugTime(result.at)+' · '+result.summary]);
        }
        for (const [label,value] of [['Inbox status',m.state],['Google watch',m.push_state],['Last scan trigger',m.last_trigger],
          ['Last scan attempt',initiativeDebugTime(m.last_attempt_at)],['Last Google signal',initiativeDebugTime(m.last_push_at)],
          ['Google watch renewal or retry',initiativeDebugTime(m.watch_renew_at)],['Google watch expires',initiativeDebugTime(m.watch_expires_at)],
          ['Last successful inbox scan',initiativeDebugTime(m.last_checked_at)],['Next backup scan',initiativeDebugTime(m.next_check_at)],
          ['Last scan failure',m.scan_failure],['Mailbox status observed',initiativeDebugTime(m.observed_at || snapshot?.observed_at)]]) {
          if (value && value !== '—') mailboxPairs.push([label,value]);
        }
      }
    }
    if (!snapshot) return {status:current.request ? 'Checking…' : 'Status unavailable',tone:'muted',summary:'',pairs:mailboxPairs};
    const engagement = snapshot.engagement || {};
    const marketing = id === 'marketing' ? marketingDebugDetails(snapshot.marketing) : null;
    const scan = engagement.specialist_scan?.specialists?.[id];
    const check = engagement.opportunity_checks?.[debugOpportunityLanes[id]];
    const assignment = engagement.specialist_assignments?.[id] || check?.assignment;
    const handoff = engagement.specialist_handoffs?.[id];
    const match = scan?.dispositions?.find?.(item => ['transcript_pacing','transcript_history'].includes(item.reason));
    const findings = Number.isSafeInteger(scan?.found) && scan.found >= 0
      ? `${scan.found} verified ${scan.found === 1 ? 'finding' : 'findings'}` : '';
    const step = debugDashboardLabel('step',assignment?.step);
    const linked = Object.hasOwn(debugHandoff,handoff?.state) ? debugHandoff[handoff.state] : '';
    const work = debugDashboardLabel('status',assignment?.status) || (assignment?.status === 'unavailable' ? 'Assignment unverified' : '');
    const replyOpen = (handoff?.state === 'posted' && handoff.reply_state === 'open')
      || (id === 'curiosity' && scan?.offer_gate === 'awaiting_reply');
    const reviewGate = scan?.handoff_gate || scan?.offer_gate;
    const reviewNote = debugDashboardLabel('scan_disposition',reviewGate)
      || (Object.hasOwn(debugReviewNotes,reviewGate) ? debugReviewNotes[reviewGate] : '');
    const matches = Number.isSafeInteger(scan?.chat_matches) && scan.chat_matches >= 0 ? String(scan.chat_matches) : '';
    const pairs = [
      ...mailboxPairs,
      ...findingDecisionRows(engagement.chat_decisions,initiativeDebugTime,id),
      ...reviewDetails(engagement.role_reviews?.roles?.[id]),
      ['Introduction',engagement.role_reviews?.onboarding?.[id]?.label],
      ...debugHistory(engagement.owner_review?.roles?.[id]?.history),
      ...(signal?.details || []),
      ['Source coverage',debugCoverage[scan?.coverage]],['Source findings',findings],
      ['Last source scan',scan && initiativeDebugTime(engagement.specialist_scan?.at)],
      ['Findings matching Chat rules',matches],['Last routing decision',reviewNote],
      ['Latest assignment',debugDashboardId(assignment?.run_id) && [`Run ${assignment.run_id}`,step,work].filter(Boolean).join(' · ')],
      ['Assignment updated',initiativeDebugTime(assignment?.at)],
      ['Chat handoff',linked && [linked,debugDashboardId(handoff.message_id) ? `Message ${handoff.message_id}` : '',
        replyOpen ? 'Awaiting your reply' : ''].filter(Boolean).join(' · ')],
      ['Earlier question',id === 'curiosity' && scan?.offer_gate === 'awaiting_reply'
        ? 'Open. Curiosity can still review new activity.' : ''],
      ['Delivery reason',debugDashboardLabel('delivery_reason',handoff?.reason) || debugDashboardLabel('delivery_reason',assignment?.delivery_reason)],
      ['Opportunity check',debugDashboardLabel('opportunity_check',check?.state)],
      ['Last opportunity check',initiativeDebugTime(check?.at)],
      ['Transcriptions routing',debugDashboardLabel('scan_disposition',match?.reason)],
      ...(marketing?.pairs || [])
    ].filter(([,value]) => value && value !== '—');
    const stages = id === 'gmail' && Array.isArray(snapshot.gmail?.stages) ? snapshot.gmail.stages.slice(0,5) : [];
    for (const stage of stages) {
      if (typeof stage?.label === 'string' && typeof stage?.detail === 'string') pairs.push([stage.label.slice(0,80),stage.detail.slice(0,320)]);
    }
    const blockedStage = stages.find(stage => ['blocked','overdue','failed'].includes(stage?.state) && typeof stage.label === 'string');
    const item = (status,tone,summary='') => ({status,tone,summary,pairs,groups:[...(marketing?.groups || []),...failures]});
    if (signal?.details?.length) return item(signal.label,debugJobTone[signal.state],signal.work);
    if (['executing','queued','approved','interrupted'].includes(assignment?.status)) return item(work,debugWorkTone[assignment.status],step);
    if (['working','queued','waiting'].includes(handoff?.state)) return item(linked,'working',findings);
    if (snapshot.initiative?.state === 'paused') return item('Initiative paused','muted',findings);
    if (snapshot.initiative?.state === 'linked_elsewhere') return item('Linked to another Chat','muted');
    if (match) return item(match.reason === 'transcript_history' ? 'In Transcriptions' : 'Waiting to post','muted',findings);
    if (['failed','unavailable','paused'].includes(assignment?.status)) return item(work,debugWorkTone[assignment.status],step);
    if (blockedStage) return item('Needs attention','warning',blockedStage.label.slice(0,80));
    if (id === 'ob1') {
      const active = snapshot.initiative?.active_jobs?.some?.(job => job.kind === 'assessment'
        && (!job.specialist || job.specialist === 'ob1'));
      return item(active ? 'Assessing' : snapshot.initiative?.last_assessment ? 'Assessed' : 'No assessment verified',
        active ? 'working' : 'muted');
    }
    if (marketing) return item(marketing.coverage,(snapshot.marketing.coverage === 'unavailable' || marketing.needsSetup) ? 'warning'
      : snapshot.marketing.coverage === 'unconfigured' ? 'muted' : 'ready', marketing.summary);
    if (Object.hasOwn(debugCoverage,scan?.coverage)) return item(debugCoverage[scan.coverage],
      scan.coverage === 'unavailable' ? 'warning' : scan.coverage === 'unconfigured' ? 'muted' : 'ready',
      [findings,replyOpen ? 'Earlier reply open' : ''].filter(Boolean).join(' · '));
    if (work) return item(work,debugWorkTone[assignment.status] || 'muted',step);
    const opportunity = debugDashboardLabel('opportunity_check',check?.state);
    return item(opportunity || (handoff?.state === 'posted' ? linked : 'No activity verified'),
      ['blocked','failed'].includes(check?.state) ? 'warning' : 'muted');
  }

  function renderDebugDashboard(current,browserCanvas,browserVoice,signals = debugActivitySignals(current)) {
    const {snapshot,tiles,detail,summary} = current;
    const release = /^[a-f0-9]{12}$/.test(snapshot?.release || '') ? `Build ${snapshot.release}` : '';
    const taken = initiativeDebugTime(snapshot?.observed_at);
    current.meta.textContent = [release,taken === '—' ? '' : taken,debugAgeNotice(current)].filter(Boolean).join(' · ');
    current.readNotice.textContent = debugReadNotice(current);
    if (current.activityLanes) renderDebugActivity(current,signals);
    const post = debugVerifiedPosts(snapshot?.engagement)[0];
    const id = post?.message_id;
    const assessment = snapshot?.initiative?.latest_assessment_run?.status;
    const verified = snapshot?.initiative?.last_assessment?.run_id;
    const delivery = debugDashboardLabel('gate',snapshot?.engagement?.gate);
    const rendered = browserCanvas?.renderedMessageIds?.includes?.(id);
    const voice = debugDashboardId(id) ? (savedPostVoiceLabel(post) || browserVoiceForMessage(browserVoice,id)) : '';
    const digest = browserGmailDigestStatus(browserCanvas,post);
    [assessment === 'completed' && verified ? `Succeeded · Run ${verified}` : debugDashboardLabel('status',assessment) || 'No assessment verified',
      delivery || 'Delivery unverified',digest || (rendered ? `Message ${id} rendered` : browserCanvas?.view === 'other' ? 'Another view is open' : 'No post verified on this canvas'),
      voice || 'No playback verified'].forEach((value,index) => {summary[index].textContent = value;});
    const selected = current.selected;
    const failures = debugWorkflowFailures(snapshot);
    for (const [key,tile] of tiles) {
      const view = debugSpecialistStatus(current,key,failures.filter(group => group.specialist === key),signals.get(key));
      tile.button.dataset.tone = view.tone;
      tile.button.setAttribute('aria-pressed',String(key === selected));
      tile.status.textContent = view.status;
      tile.summary.textContent = view.summary;
      if (key === selected) {
        detail.title.textContent = tile.title;
        detail.status.textContent = view.status;
        const pairs = view.pairs || [], groups = view.groups || [];
        const signature = JSON.stringify([pairs,groups]);
        if (detail.signature === signature) continue;
        detail.signature = signature;
        renderDebugDetails(detail.list,pairs);
        detail.groups.replaceChildren(...groups.map(group => {
          const section = document.createElement('section');
          const heading = document.createElement('h5');
          heading.textContent = group.title;
          const list = document.createElement('dl');
          renderDebugDetails(list,group.pairs);
          section.append(heading,list);
          return section;
        }));
        detail.empty.hidden = pairs.length > 0 || groups.length > 0;
      }
    }
  }

  function renderDebugDetails(list,pairs) {
    list.replaceChildren(...pairs.flatMap(([label,value]) => {
      const term = document.createElement('dt');
      const definition = document.createElement('dd');
      term.textContent = label;
      definition.textContent = value;
      return [term,definition];
    }));
  }

  function closeInitiativeDebug(restoreFocus = false) {
    initiativeDebugKeys = 0;
    const current = initiativeDebug;
    const metrics=current?.panel.querySelector('.ddd-motion')?.poseMetrics?.();
    if(metrics)previousPoseAttempt={conversationId:current.conversationId,metrics:{...metrics,ended:metrics.ended||'released'}};
    initiativeDebug = null;
    current?.tests?.dispose();
    current?.visual?.destroy();
    current?.request?.abort();
    current?.checkpointRequest?.abort();
    window.clearTimeout(current?.refreshTimer);
    window.clearTimeout(current?.activityTimer);
    window.clearTimeout(current?.noticeTimer);
    window.clearTimeout(current?.canvasTimer);
    window.clearInterval(current?.notificationTimer);
    if (current?.panel.open) current.panel.close();
    current?.panel.remove();
    if (restoreFocus && current?.returnFocus?.isConnected) current.returnFocus.focus({preventScroll:true});
  }

  function updateInitiativeDebug() {
    const current = initiativeDebug;
    if (!current) return false;
    // Connection diagnostics may broadcast readiness before our own context-ready listener.
    if (!reconcileInitiativeDebug(false)) return false;
    const browserVoice = browserVoiceDebugSnapshot();
    const browserEyes = browserEyesDebugSnapshot(current.conversationId);
    const browserCanvas = browserChatCanvasSnapshot(current.snapshot?.engagement);
    const connection=browserConnectionSnapshot();
    current.connectionState=connection?.state||null;
    if(current.compact && !current.visual){
      const reads=connection?.requests||[];
      const waiting=reads.filter(row=>row.reason==='pending').length;
      const compact=current.compact;
      compact.querySelector('[data-chat]').textContent=connection?.state==='ready'?'Ready':'Waiting';
      compact.querySelector('[data-snapshot]').textContent=current.readFailed?
        (current.snapshot?'Stale':'Retrying'):current.snapshot?'Received':'Waiting';
      compact.querySelector('[data-waiting]').textContent=String(waiting);
      const bar=compact.querySelector('meter');
      bar.max=Math.max(1,reads.length);bar.value=waiting;
    }
    const processes=processDiagnostics(current.snapshot,connection,current);
    const connectionLines=[debugAgeNotice(current),...browserConnectionLines(connection),...processes.lines].filter(Boolean);
    current.connection.textContent=connectionLines.join('\n');
    current.phoneReport.textContent=processes.phone.slice(1).join('\n');
    const startupLines=eyesStartupDebugLines(browserEyes?.startup);
    current.eyesStartup.hidden=!startupLines.length;
    current.eyesStartupReport.textContent=startupLines.join('\n');
    const motionLines=eyesDebugLines(browserEyes,null,null).filter(line=>/^(?:Pinch:|Motion |Gesture actions:|Last gesture action:)/.test(line));
    current.motionRuntime.hidden=!motionLines.length;
    current.motionReport.textContent=motionLines.join('\n');
    const signals = debugActivitySignals(current);
    renderDebugDashboard(current,browserCanvas,browserVoice,signals);
    if (current.visual) {
      const clock = debugActivityClock(current);
      try {
        current.visual.update({
          signals, connection, browserCanvas, browserVoice, motion: browserEyes?.motion,
          verifiedPosts: debugVerifiedPosts(current.snapshot?.engagement),
          brief: state?.brief, snapshot: current.snapshot, clock,
          checkpoint: current.checkpoint&&!initiativeSupersededRevisions.has(current.checkpoint.revision)
            &&performance.now()-current.checkpoint.started<debugSnapshotMaxAge?current.checkpoint:null,
          revoked: initiativeSupersededRevisions.has(current.snapshot?.initiative?.policy_revision),
          health: current.snapshot?.initiative ?? initiativeHealth(),
          readFailed: !!current.readFailed, stale: !!clock && clock.age >= debugSnapshotMaxAge,
          summary: Array.from(current.summary, node => node.textContent)
        });
      } catch {
        // A rendering problem must never stop report generation or refresh.
        fallBackToDebugReport(current);
      }
    }
    const unsaved = current.starting || (connection&&connection.state!=='ready')
      ? 'Chat has not connected. These are browser observations; specialist status requires a loaded conversation.'
      : 'Send a message to save this Chat and start background work.';
    const report = current.conversationId === 0 ? {current:[unsaved,
      eyesDebugLines(browserEyes,null,browserVoice).join('\n'),
      browserVoice ? browserVoiceDebugLines(browserVoice).join('\n') : ''].filter(Boolean).join('\n\n'),history:''}
      : initiativeDebugReport(current.snapshot?.initiative ?? initiativeHealth(),current.snapshot,debugReadNotice(current),browserVoice,browserEyes,browserCanvas,signals);
    const reportReads=new Map((connection?.reports||[]).map(row=>[row.id,row]));
    const readLabel=row=>row ? [row.state,row.http?'HTTP '+row.http:'',Number.isInteger(row.records)?row.records+' returned rows':'',
      Number.isFinite(row.ms)?row.ms+' ms':'',initiativeDebugTime(row.at)].filter(Boolean).join(' · ') : 'No panel read recorded in this Chat';
    const failuresBySpecialist=debugWorkflowFailures(current.snapshot);
    const waitingSpecialists=[];
    const roster = debugSpecialists.map(([id,name]) => {
      const signal=signals.get(id),job=current.snapshot?.engagement?.specialist_jobs?.[id];
      const read=reportReads.get(id)??reportReads.get('task-history')??reportReads.get('overview');
      const role=current.snapshot?.engagement?.owner_review?.roles?.[id];
      const parts=[name+': '+(signal?.label||'No activity verified'),'Panel: '+readLabel(read)];
      parts.push(...reviewDecisionLines(current.snapshot?.engagement?.role_reviews,id));
      const intro=current.snapshot?.engagement?.role_reviews?.onboarding?.[id];
      if(intro?.label)parts.push('Introduction · '+intro.label);
      if(intro?.failure)parts.push(specialistFaultDetail(intro.failure));
      if(role?.history){
        if(role.history.failure)parts.push('Task history · '+specialistFaultDetail(role.history.failure));
        const h=role.history;
        if(['ready','empty','partial','unavailable'].includes(h.state)){
          const entries=(Array.isArray(h.rows)?h.rows:[]).slice(0,5).filter(t=>
            /^(workflow|execution):[1-9][0-9]*$/.test(t?.id)&&/^[a-z_]{2,32}$/.test(t?.state));
          parts.push('Recent tasks · '+h.state+(entries.length?' · '+entries.map(t=>t.id+' '+t.state.replaceAll('_',' ')).join(' · '):'')
            +(/^[a-f0-9]{12}$/.test(h.trace)?' · reference '+h.trace:''));
          const started=entries.filter(t=>Number.isSafeInteger(t.attempt)&&t.attempt>0);
          if(started.length)parts.push('Work started · '+started.map(t=>t.id+' attempt '+t.attempt).join(' · '));
        }
      }
      const posted=debugVerifiedPosts(current.snapshot?.engagement).find(post=>post.specialist===id);
      if(posted)parts.push('Posted in Chat · '+debugPostIdentity(posted));
      if(role&&Object.hasOwn(ownerReviewLabels,role.state)){
        parts.push(ownerReviewLabels[role.state][1]);
        for(const [field,title] of [['attempt','Attempt'],['checked','Completed'],['next','Next review'],['reviewed_by_ob1','OB1 read']]){
          if(Number.isSafeInteger(role[field])&&role[field]>0&&role[field]<1e11)
            parts.push(title+' '+initiativeDebugTime(new Date(role[field]*1000).toISOString()));
        }
      }
      if (id==='image-generator'&&reportReads.has('image-history'))parts.push('Image history: '+readLabel(reportReads.get('image-history')));
      if (id==='tasks'&&reportReads.has('tasks-inventory'))parts.push('Task inventory: '+readLabel(reportReads.get('tasks-inventory')));
      if(debugDashboardId(job?.run_id))parts.push('Run '+job.run_id);
      const failures=failuresBySpecialist.filter(failure=>failure.specialist===id);
      const detail=debugSpecialistStatus(current,id,failures,signal);
      const rows=(detail.pairs||[]).map(([key,value])=>'  '+key+': '+value);
      for(const failure of failures)rows.push((failure.recovered?'  Recovered: ':failure.retrying?'  Retry pending · ':'  Recorded failure: ')+failure.title);
      if(!rows.length&&!read&&parts.length===2&&signal?.label==='Waiting for a snapshot'){
        waitingSpecialists.push(name);
        return '';
      }
      return [parts.join(' · '),...rows].join('\n');
    }).filter(Boolean);
    if(waitingSpecialists.length)roster.push('Waiting for a snapshot ('+waitingSpecialists.length+') · '+waitingSpecialists.join(', '));
    for(const id of ['overview','top-of-mind'])if(reportReads.has(id))roster.push(id+': '+readLabel(reportReads.get(id)));
    const features=(connection?.features||[]).map(({name,latest})=>{
      const evidence=latest ? [latest.endpoint,latest.action,latest.status?'HTTP '+latest.status:latest.reason,
        initiativeDebugTime(latest.at)].filter(Boolean).join(' · ') : 'No recent request observed in this Chat tab';
      return name+': '+evidence;
    });
    if(connection?.ready && current.conversationId>0){
      for(const [name,selector] of [
        ['Shopping trip recaps and Shop again','[data-shopping-recap]'],
        ['Shopping replacement decisions','[data-shopping-replacement]'],
        ['Operator briefing and callback reminders','[data-operator-brief]'],
        ['Advertising recovery and delivery details','[data-ad-recovery]'],
        ['Production review and video delivery','[data-production-video-review],[data-production-video-revision],[data-production-video-export]']
      ]){
        const count=thread.querySelectorAll(selector).length;
        if(count)features.push(name+': '+count+' rendered in this conversation');
      }
    }
    current.features.textContent=features.join('\n');
    const captured=current.receivedAt ? initiativeDebugTime(current.receivedAt) : 'No snapshot received';
    const opened=Number.isFinite(performance.timeOrigin)?initiativeDebugTime(new Date(performance.timeOrigin).toISOString()):'Unavailable';
    const turns=window.VP3ConversationTrace?.report?.(current.conversationId);
    report.current=['Browser observed · '+initiativeDebugTime(new Date().toISOString()),'Report updated · '+captured,'Page navigation started · '+opened,
      'DDD display · '+(current.visual?'Dashboard':current.canvasLoading?'Opening':'Compact')+
        (current.assetIssues?.size?' · '+[...current.assetIssues].join(', ')+' unavailable':''),...connectionLines,'',...(turns?[turns,'']:[]),...processes.phone,'','Specialists in this build',...roster,...ownerReviewLines(current.snapshot?.engagement?.owner_review),
      '',...notificationDebugLines(),...(features.length?['','Recent feature requests',...features]:[]),'',report.current].join('\n');
    if(current.visual?.loopReport)report.current+='\n\n'+current.visual.loopReport();
    if(current.visual?.connectionReport)report.current+='\n\n'+current.visual.connectionReport();
    if(current.gmailTrace)report.current+='\n\n'+current.gmailTrace;
    const testsReport=current.tests?.report();
    if(testsReport)report.current=testsReport+'\n\n'+report.current;
    if (current.report.textContent !== report.current) current.report.textContent = report.current;
    if (current.historyReport.textContent !== report.history) current.historyReport.textContent = report.history;
    current.history.hidden = !report.history;
    if (!report.history) current.history.open = false;
    return true;
  }

  function initiativeDebugConversation() {
    if (cfg.initiativeRuntime !== true || !pageChatOwner || pageController.signal.aborted) return null;
    if(!configurationMatches()||participantContext())return null;
    const runtime=window.STONEFELLOW_CHAT_CONTINUITY_V87 || window.STONEFELLOW_CHAT_CONTINUITY;
    if (!liveHost || thread.dataset.view !== 'chat' || Number(runtime?.agentId?.() ?? pageAgent)!==pageAgent) return null;
    if (!runtime || runtime.isRestoring?.()===true || runtime.isReady?.()===false) {
      // Hold the existing view only while the runtime still identifies that same conversation.
      const id=Number(runtime?.conversationId?.());
      return id>0 && id===initiativeDebug?.conversationId ? id : 0;
    }
    return liveConversation(true) ?? (initiativeNewChat(true) ? 0 : null);
  }

  function canRefreshInitiativeDebug(current) {
    return initiativeDebug === current && current.panel.open && !pageController.signal.aborted
      && current.conversationId > 0 && liveConversation(true) === current.conversationId;
  }

  function reconcileInitiativeDebug(resume=true) {
    const current=initiativeDebug;
    if (!current) return;
    const id=initiativeDebugConversation();
    // A local panel opened during initial history restoration has no private snapshot yet.
    if (current.starting && current.conversationId===0 && id>0) {
      current.starting=false;
      current.conversationId=id;
      current.refresh.disabled=false;
      mountDebugTrace(current);
    }
    if (id!==current.conversationId) return closeInitiativeDebug();
    if (resume && canRefreshInitiativeDebug(current) && !current.refreshTimer && !current.request) {
      void refreshInitiativeDebug(current,true);
    }
    return initiativeDebug===current;
  }

  // Keep independent server section timestamps. A fallback checkpoint cannot
  // refresh an older assessment, and age uses no browser/server clock offset.
  function debugAgeNotice(current) {
    const clock=debugActivityClock(current);
    if(!clock)return 'No snapshot received';
    const age=ms=>Math.max(0,Math.floor(ms/1000))+'s';
    const detail=current.snapshot;
    if(!detail)return 'No snapshot received';
    const parts=[(current.refreshSlow||current.readFailed||clock.age>=debugSnapshotMaxAge?'Stale overview':'Overview')+' · '+age(clock.age)+' old'];
    if(current.refreshSlow)parts.push('Read exceeded 5s');
    if(current.completeAt)parts.push('Last complete '+initiativeDebugTime(current.completeAt));
    if(current.refreshMetrics)parts.push(current.refreshMetrics);
    if(detail.remaining==='extras')parts.push('Optional reports incomplete');
    else if(Number.isFinite(debugActivityDate(detail.optional_observed_at)))
      parts.push('Optional reports · '+age(clock.now-debugActivityDate(detail.optional_observed_at))+' old');
    if(current.checkpoint)parts.push('OB1 checkpoint · '+age(performance.now()-current.checkpoint.started)+' old');
    if(current.readFailed&&current.refreshDue>performance.now())parts.push('Retry in '+age(current.refreshDue-performance.now()));
    return parts.join(' · ');
  }

  function debugReadNotice(current) {
    const check=current.checkpoint;
    if(!check||initiativeSupersededRevisions.has(check.revision))return current.readStatus||'';
    return [current.readStatus,check.text].filter(Boolean).join(' ');
  }

  async function readAssessmentCheckpoint(current,full) {
    if (window.VP3PageLeavingV1?.()||!canRefreshInitiativeDebug(current)||current.request!==full) return;
    const controller=new AbortController();
    current.checkpointRequest=controller;
    const started=performance.now();
    const timeout=window.setTimeout(()=>controller.abort(),4000);
    try{
      const url=endpoint('initiative_diagnostics');
      url.searchParams.set('scope','assessment');
      url.searchParams.set('conversation_id',String(current.conversationId));
      const data=await readUntilCancelled(controller.signal,async()=>{
        const response=await fetch(url,{credentials:'same-origin',cache:'no-store',priority:'high',signal:controller.signal,
          headers:{Accept:'application/json','X-VP3-Working-Attention':pageBinding}});
        if([401,403,404].includes(response.status)){
          if(initiativeDebug===current&&current.request===full&&!controller.signal.aborted)closeInitiativeDebug();
          return null;
        }
        return presentationResponse(response,controller.signal);
      });
      const check=data?.checkpoint;
      const hasRun=Number.isSafeInteger(check?.run_id)&&check.run_id>0;
      const unavailable=!hasRun&&check?.state==='unavailable'&&check.assessment_diagnostic;
      if(controller.signal.aborted||current.request!==full||!canRefreshInitiativeDebug(current))return;
      if(!check)return;
      if(check.agent_id!==pageAgent||check.conversation_id!==current.conversationId
          ||initiativeSupersededRevisions.has(check.revision)
          ||(current.snapshot?.initiative?.policy_revision&&check.revision!==current.snapshot.initiative.policy_revision)){
        current.checkpoint=null;
        current.snapshot=null;
        closeInitiativeDebug();
        return;
      }
      if((!hasRun&&!unavailable&&check.state!=='waiting')||!/^[a-z_]{2,32}$/.test(check.state||'')||!/^[a-f0-9]{32}$/.test(check.revision||'')
          ||!Number.isFinite(Date.parse(check.observed_at)))return;
      // A fresh checkpoint must never re-date old specialist or delivery evidence.
      const state=check.state==='completed'&&check.verified_run_id!==check.run_id?'unverified':check.state;
      const facts=unavailable?['OB1 assessment could not be verified',
        ...initiativeDebugCheckRows(check.assessment_diagnostic,'Assessment read','Database code').map(pair=>pair.join(' '))]
        :['OB1 check',hasRun?'Run '+check.run_id:'No run recorded',state.replaceAll('_',' ')];
      if(hasRun&&Number.isFinite(Date.parse(check.run_at)))facts.push('Run time '+initiativeDebugTime(check.run_at));
      for(const [label,key] of [['Chat wake','wake'],['Server worker','worker'],[[300,900].includes(check.schedule_seconds)?(check.schedule_seconds/60)+'-minute worker':'Minute worker','minute']]){
        if(typeof check[key]==='string'&&/^[a-z_]{2,32}$/.test(check[key]))facts.push(label+' '+check[key].replaceAll('_',' '));
      }
      if(Number.isFinite(Date.parse(check.last_sweep)))facts.push('Last sweep '+initiativeDebugTime(check.last_sweep));
      facts.push('Checked '+initiativeDebugTime(check.observed_at));
      // These observations never turn a stale dashboard into a live one.
      const jobs=[...dispatchRows(check),...executionTimelineRows(check)];
      const details=jobs.length?'\nRecent specialist runs at '+initiativeDebugTime(check.observed_at)+'\n'
        +jobs.map(([key,value])=>key+' · '+value).join('\n'):'';
      current.checkpoint={text:facts.join(' · ')+'.'+details,revision:check.revision,processes:check.processes,
        roles:check.work_protocol,loop:check.loop,queue:check.queue_review,at:check.observed_at,started};
      updateInitiativeDebug();
    }catch{/* Keep the last good snapshot and its actual observation time. */}
    finally{
      window.clearTimeout(timeout);
      if(current.checkpointRequest===controller)current.checkpointRequest=null;
    }
  }

  // Only secondary diagnostic panels use this short-lived page-local sample.
  // Worker, queue, role status and active work always come from the new read.
  function debugOptionalRead(current,automatic,now) {
    const prior=current.snapshot;
    if (!automatic || current.readFailed || current.inspectOptional || !prior?.initiative?.enabled ||
        !/^[a-f0-9]{24}$/.test(prior.report_scope || '') || !prior.release ||
        !prior.initiative.policy_revision || !prior.gmail || !prior.learning || !prior.marketing ||
        !Number.isFinite(current.optionalStarted) || now<current.optionalStarted ||
        now-current.optionalStarted>=30000) return null;
    return prior;
  }

  function debugReuseOptional(previous,next,started,now) {
    if (!previous || next.remaining!=='extras' || now<started || !(now-started<30000) ||
        !next.initiative?.enabled || previous.agent_id!==next.agent_id ||
        previous.conversation_id!==next.conversation_id || previous.release!==next.release ||
        previous.report_scope!==next.report_scope ||
        previous.initiative.policy_revision!==next.initiative.policy_revision) return false;
    const at=previous.optional_observed_at || previous.observed_at;
    const age=Date.parse(next.observed_at)-Date.parse(at);
    if (!Number.isFinite(age) || age<0 || age>=30000) return false;
    // Never transplant the old activity or lease, or advance the section clock.
    Object.assign(next,{marketing:previous.marketing,gmail:previous.gmail,learning:previous.learning,optional_observed_at:at});
    delete next.remaining;
    return true;
  }

  async function refreshInitiativeDebug(current, automatic = false) {
    if (window.VP3PageLeavingV1?.()) return;
    if (!canRefreshInitiativeDebug(current) || current.request || !requireCurrentConfiguration()) return;
    const requestedAt = performance.now();
    if (automatic && current.refreshDue && requestedAt < current.refreshDue) return;
    if(current.selected==='operator')void window.VP3PhoneWorkspaceV1?.refresh?.();
    const previous=debugOptionalRead(current,automatic,requestedAt);
    window.clearTimeout(current.refreshTimer);
    const controller = new AbortController();
    const timeout = window.setTimeout(() => controller.abort(),12000);
    current.request = controller;
    let responseAt=null;
    const inputDelay=automatic?null:current.inputDelay;
    current.inputDelay=null;
    const slowRead=window.setTimeout(()=>{
      if(initiativeDebug!==current||current.request!==controller)return;
      current.refreshSlow=true;
      if(current.snapshot)current.meta.textContent=debugAgeNotice(current);
      else current.meta.textContent='Reading diagnostics · over 5s';
    },5000);
    if(current.checkpoint&&(initiativeSupersededRevisions.has(current.checkpoint.revision)
      ||performance.now()-current.checkpoint.started>=debugSnapshotMaxAge))current.checkpoint=null;
    current.refresh.disabled = true;
    // Only issue the smaller checkpoint after the full read has ended.
    // Racing these against each other adds pressure when the host is busy.
    if (!automatic || !current.snapshot) {
      current.readStatus = 'Reading a fresh diagnostic snapshot…';
      updateInitiativeDebug();
    }
    let received = false, scopeMismatch = false;
    try {
      const url = endpoint('initiative_diagnostics');
      if(!current.snapshot||current.readFailed||previous)url.searchParams.set('parts','overview');
      url.searchParams.set('conversation_id',String(current.conversationId));
      const {status,data} = await readUntilCancelled(controller.signal,async () => {
        const response = await fetch(url,{credentials:'same-origin',cache:'no-store',priority:automatic?'low':'high',signal:controller.signal,
          headers:{Accept:'application/json','X-VP3-Working-Attention':pageBinding}});
        return {status:response.status,data:response.ok ? await presentationResponse(response,controller.signal) : null};
      });
      responseAt=performance.now();
      if (initiativeDebug!==current) return;
      if ([401,403,404].includes(status)) {
        current.snapshot = null;
        closeInitiativeDebug();
        return;
      }
      if (!canRefreshInitiativeDebug(current)) return;
      if (!data) {
        current.readStatus = `Diagnostic snapshot unavailable (HTTP ${status}). Retrying automatically.`;
        return;
      }
      const snapshot = data.diagnostics;
      const serverAt = debugActivityDate(snapshot?.observed_at);
      scopeMismatch=!!snapshot && (snapshot.agent_id!==pageAgent||snapshot.conversation_id!==current.conversationId);
      if(scopeMismatch){
        // Another scope is not a transient network error. Withdraw even a
        // formerly valid receipt and cancel in-flight recovery for this read.
        current.checkpointRequest?.abort();
        current.checkpoint=null;
        current.snapshot=null;
      }
      if (!snapshot || scopeMismatch || !Number.isFinite(serverAt) || !initiativeHealth(snapshot.initiative,current.conversationId)) {
        current.readStatus = 'The server did not return a diagnostic snapshot for this Chat.';
        return;
      }
      current.snapshot = snapshot;
      current.checkpointRequest?.abort();
      current.checkpoint=null;
      // Redrawing or exporting the view must not make old evidence look fresh.
      current.receivedAt = new Date().toISOString();
      // Count request time against the observation window to avoid overstating a lease.
      current.activityObservation = {serverAt,started:requestedAt};
      current.readStatus = '';
      received = true;
      if(!current.inspectOptional && debugReuseOptional(previous,snapshot,current.optionalStarted,performance.now())){
        current.readStatus='Gmail, learning and marketing last sampled '+initiativeDebugTime(snapshot.optional_observed_at)+'. Refresh to sample now.';
        return;
      }
      current.optionalStarted=null;
      if(snapshot.remaining==='extras'){
        current.readFailed=false;
        current.readStatus='Overview ready. Reading Gmail, learning and marketing…';
        updateInitiativeDebug();
        url.searchParams.set('parts','extras');
        const extra=await readUntilCancelled(controller.signal,async()=>{
          const r=await fetch(url,{credentials:'same-origin',cache:'no-store',priority:'low',signal:controller.signal,
            headers:{Accept:'application/json','X-VP3-Working-Attention':pageBinding}});
          if([401,403,404].includes(r.status)&&initiativeDebug===current){closeInitiativeDebug();return null}
          return r.ok?(await presentationResponse(r,controller.signal))?.diagnostics:null;
        });
        if(!canRefreshInitiativeDebug(current)||current.request!==controller||current.snapshot!==snapshot)return;
        if(extra?.agent_id!==pageAgent||extra.conversation_id!==current.conversationId||
            extra.revision!==snapshot.initiative.policy_revision||initiativeSupersededRevisions.has(extra.revision)||
            extra.release!==snapshot.release||!Number.isFinite(debugActivityDate(extra.observed_at))){
          current.readStatus='Overview ready. Optional reports unavailable for this snapshot.';
          return;
        }
        const gmail=extra.engagement?.specialist_activity?.gmail;
        if(gmail&&snapshot.engagement)(snapshot.engagement.specialist_activity??={}).gmail=gmail;
        Object.assign(snapshot,{marketing:extra.marketing,learning:extra.learning,gmail:extra.gmail});
        delete snapshot.remaining;
        snapshot.optional_observed_at=extra.observed_at;
        current.readStatus='';
      }
      current.optionalStarted=requestedAt;
    } catch (error) {
      if(received&&canRefreshInitiativeDebug(current))current.readStatus='Overview ready. Optional reports delayed. Retrying automatically.';
      else if (canRefreshInitiativeDebug(current)) current.readStatus = controller.signal.aborted
        ? 'The diagnostic request timed out. Retrying automatically.' : 'The diagnostic request failed. Retrying automatically.';
    } finally {
      window.clearTimeout(timeout);
      window.clearTimeout(slowRead);
      current.refreshSlow=false;
      if(!received&&canRefreshInitiativeDebug(current)&&requireCurrentConfiguration()){
        current.readStatus+=' Last full snapshot · '+initiativeDebugTime(current.snapshot?.observed_at)+'.';
        current.readFailed=true;
        updateInitiativeDebug();
        if(!scopeMismatch&&navigator.onLine!==false&&(!automatic||!current.refreshFailures)){
          // A timeout of the overview does not invalidate a separately scoped
          // checkpoint. Give it one chance after congestion clears.
          if((!current.checkpoint||current.checkpoint.started<requestedAt)&&canRefreshInitiativeDebug(current))await readAssessmentCheckpoint(current,controller);
        }
      }
      if (initiativeDebug === current) {
        current.request = null;
        current.refresh.disabled = false;
        current.readFailed = !received;
        if(received&&current.snapshot?.remaining!=='extras')current.completeAt=current.snapshot?.observed_at;
        if(received&&responseAt!==null){
          const stamp=current.requestedRefresh=requestedAt;
          requestAnimationFrame(()=>{
            if(initiativeDebug!==current||current.requestedRefresh!==stamp||!current.snapshot)return;
            current.refreshMetrics=(inputDelay==null?'':'Input '+inputDelay+' ms · ')+
              'Read '+Math.round(responseAt-requestedAt)+' ms · Response to view '+Math.round(performance.now()-responseAt)+' ms';
            current.meta.textContent=debugAgeNotice(current);
          });
        }
        current.refreshFailures = received&&current.snapshot?.remaining!=='extras' ? 0 : Math.min(4,(current.refreshFailures || 0)+1);
        updateInitiativeDebug();
        if (canRefreshInitiativeDebug(current)) {
          const delay = Math.min(60000,debugRefreshInterval*2**Math.max(0,current.refreshFailures-1));
          current.refreshDue = performance.now() + delay;
          current.refreshTimer = window.setTimeout(() => {
            current.refreshTimer = null;
            current.refreshDue = null;
            void refreshInitiativeDebug(current,true);
          },delay);
        }
      }
    }
  }

  // The compact dashboard ships with Chat. It works while the scene loads,
  // without a snapshot, and even when a deploy is missing the entire module.
  function showCompactDashboard(current) {
    const compact=document.createElement('section');
    compact.className='vp3-ddd-compact';
    compact.setAttribute('aria-label','DDD connection overview');
    compact.innerHTML='<div><strong>DDD</strong><span data-display></span><button type="button" hidden>Retry display</button></div>'+
      '<div><div>Chat<strong data-chat></strong></div><div>Snapshot<strong data-snapshot></strong></div>'+
      '<div>Recent requests waiting<strong data-waiting></strong></div></div>'+
      '<meter aria-label="Waiting among recent requests" min="0" max="1" value="0"></meter>';
    current.panel.querySelector('.initiative-debug-content').prepend(compact);
    current.compact=compact;
    current.assetIssues=new Set();
    compact.querySelector('button').addEventListener('click',()=>void attachDebugCanvas(current));
  }

  function fallBackToDebugReport(current, cause='rendering') {
    if (initiativeDebug !== current) return;
    if (cause!=='display timeout') current.canvasAttempt++;
    window.clearTimeout(current.canvasTimer);
    current.canvasLoading=false;
    current.visual?.destroy();
    current.visual = null;
    current.assetIssues.add(cause);
    current.compact.hidden=false;
    current.compact.querySelector('[data-display]').textContent='Compact dashboard';
    current.compact.querySelector('button').hidden=false;
    current.panel.querySelector('[data-initiative-debug-copy-status]').textContent =
      'Full dashboard unavailable. You can retry without closing DDD.';
  }

  async function attachDebugCanvas(current) {
    if(current.visual||current.canvasLoading||initiativeDebug!==current)return;
    const attempt=current.canvasAttempt=(current.canvasAttempt||0)+1;
    current.canvasLoading=true;
    current.compact.querySelector('[data-display]').textContent='Opening dashboard…';
    current.compact.querySelector('button').hidden=true;
    const live = () => initiativeDebug === current && current.panel.open && current.canvasAttempt===attempt
      && initiativeDebugConversation() === current.conversationId;
    try {
      if(!cfg.debugCanvas)throw new Error();
      const asset = new URL(cfg.debugCanvas, location.href);
      if (asset.origin !== location.origin) throw new Error();
      if(attempt>1)asset.searchParams.set('retry',String(Date.now()));
      // Keep a delayed import usable until a new attempt supersedes it.
      current.canvasTimer=window.setTimeout(()=>{
        if(live()&&!current.visual){fallBackToDebugReport(current,'display timeout');updateInitiativeDebug();}
      },12000);
      const {mount} = window.VP3BundledDDD || await import(asset.href);
      if (!live()) return;
      current.assetIssues.clear();
      current.panel.querySelector('[data-initiative-debug-copy-status]').textContent='';
      current.visual = mount(current.panel, {
        get conversationId() { return current.conversationId; }, agentId: pageAgent,
        specialists: debugSpecialists, live, recoveryEvidence, failureRows:debugWorkflowFailureRows, assessmentChanges, keySettings:cfg.debugKeySettings,
        cloudHistory:proof=>providerProofRows(proof,initiativeDebugTime,true),
        openArcSimulator, connections:cfg.connections,csrf:cfg.csrf,connectionChanged:()=>{if(live())updateInitiativeDebug();},
        assetIssue(name) {
          if(!live()||!['portrait','icons'].includes(name))return;
          current.assetIssues.add(name);
          if(current.visual)updateInitiativeDebug();
        },
        refreshLoop(){if(live())void refreshInitiativeDebug(current);},
        reportDetails(id,signal) {
          const info=debugSpecialistStatus(current,id,[],signal);
          return (info.pairs||[]).filter(([k,v])=>v&&!/^(workflow|execution):/.test(k));
        },
        async productivity(hours,signal) {
          if(!live()||participantContext()||!canRefreshInitiativeDebug(current))throw new Error('stale');
          const chat=current.conversationId,url=endpoint('initiative_diagnostics');
          url.searchParams.set('scope','productivity');
          url.searchParams.set('conversation_id',String(chat));
          url.searchParams.set('hours',String(hours));
          const res=await fetch(url,{cache:'no-store',credentials:'same-origin',signal,priority:'low',
            headers:{Accept:'application/json','X-VP3-Working-Attention':pageBinding}});
          if(!live()||signal.aborted||participantContext()||current.conversationId!==chat)throw new Error('stale');
          if([401,403,404].includes(res.status)){closeInitiativeDebug();throw new Error('access');}
          if(!res.ok)throw new Error(res.status===409?'changed':'failed');
          const data=await res.json(),result=data?.productivity;
          if(!live()||participantContext()||signal.aborted||!canRefreshInitiativeDebug(current)||current.conversationId!==chat||
            !data?.ok||result?.agent_id!==pageAgent||result.conversation_id!==chat||result.hours!==hours||
            !/^[a-f0-9]{24,64}$/.test(result.stamp)||!result.coverage||!Number.isSafeInteger(result.now)||
            !result.team||!result.ob1||!result.roles||!result.growth||!Array.isArray(result.warnings)||
            !Array.isArray(result.events)||!Array.isArray(result.brief)||!Array.isArray(result.journeys))
              throw new Error('unavailable');
          return result;
        },
        async reportPage(role,cursor,signal) {
          if(!live()||participantContext()||!canRefreshInitiativeDebug(current))throw new Error('stale');
          const chat=current.conversationId, url=endpoint('initiative_diagnostics');
          url.searchParams.set('scope','role_report');
          url.searchParams.set('conversation_id',String(chat));
          url.searchParams.set('role',role);
          for(const key of ['stamp','runs','steps','journal'])if(cursor&&Object.hasOwn(cursor,key))url.searchParams.set(key,String(cursor[key]));
          const res=await fetch(url,{cache:'no-store',credentials:'same-origin',signal,
            headers:{Accept:'application/json','X-VP3-Working-Attention':pageBinding}});
          if([401,403,404].includes(res.status)&&live()){closeInitiativeDebug();throw new Error('access');}
          if(!res.ok)throw new Error(res.status===409?'changed':'failed');
          const data=await res.json(), page=data?.report;
          if(!live()||participantContext()||!canRefreshInitiativeDebug(current)||current.conversationId!==chat||
            !data?.ok||page?.agent_id!==pageAgent||page.conversation_id!==chat||page.role!==role||
            !/^[a-f0-9]{24}$/.test(page.scope)||!Array.isArray(page.rows)||!Array.isArray(page.records))throw new Error('failed');
          return page;
        },
        inspect(id) { if (live()) current.tiles.get(id)?.button.click(); }
      });
      current.compact.hidden=true;
    } catch(error) {
      if (live())fallBackToDebugReport(current,error?.message==='ddd_styles'?'stylesheet':'display module');
    } finally {
      if(initiativeDebug===current && (current.canvasAttempt===attempt||!current.canvasLoading)){
        window.clearTimeout(current.canvasTimer);
        current.canvasLoading=false;
        updateInitiativeDebug();
      }
    }
  }

  function mountDebugTests(current) {
    if(!cfg.tests||!pageChatOwner||!pageBinding||participantContext())return;
    const {panel,conversationId:chat}=current;
    const button=document.createElement('button');
    button.type='button';button.dataset.dddTests='';
    button.setAttribute('aria-label','Engagement tests');
    button.title='Engagement tests';
    button.innerHTML='<svg aria-hidden="true" class="ddd-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="14" r="8"/><path d="M9 2h6m-3 8v5l3 1m3-8 2-2"/></svg>Tests';
    current.refresh.before(button);
    const live=()=>canRefreshInitiativeDebug(current)&&!participantContext()&&current.conversationId===chat;
    const load=async show=>{
      if(!live()||button.disabled)return;
      button.disabled=true;
      try{
        if(!current.tests){
          const [url,module,style]=['url','module','style'].map(k=>new URL(cfg.tests[k],location.href));
          if([url,module,style].some(u=>u.origin!==location.origin))throw Error();
          if(!document.querySelector('link[data-ddd-tests]')){
            const sheet=document.createElement('link');sheet.rel='stylesheet';sheet.href=style.href;sheet.dataset.dddTests='';
            sheet.onerror=()=>sheet.remove();document.head.append(sheet);
          }
          const {mountTests}=await import(module.href);
          if(!live())return;
          current.tests=mountTests({panel,url:url.href,owner:pageChatOwner,agent:pageAgent,chat,
            binding:pageBinding,csrf:cfg.csrf,live,saved:cfg.tests.saved,changed:()=>{
              if(!live())return;
              cfg.tests.saved=true;
              updateInitiativeDebug();
            }});
        }
        if(show)current.tests.open();
      }catch{
        if(live())panel.querySelector('[data-initiative-debug-copy-status]').textContent='Could not load engagement tests. Retry Tests.';
      }finally{button.disabled=false;}
    };
    button.addEventListener('click',()=>void load(true));
    if(cfg.tests.saved)queueMicrotask(()=>void load(false));
  }

  function mountDebugTrace(current) {
    mountDebugTests(current);
    const {panel,conversationId}=current;
    const report=document.createElement('a');
    const url=new URL('specialist-engagements.php',location.href);
    url.searchParams.set('agent_id',String(pageAgent));
    url.searchParams.set('conversation_id',String(conversationId));
    report.href=url.href;report.textContent='Trace findings and test specialist delivery';
    const trace=document.createElement('button');trace.type='button';trace.textContent='Include Gmail timeline in DDD';
    trace.addEventListener('click',async()=>{
      if(!canRefreshInitiativeDebug(current)||trace.disabled)return;
      trace.disabled=true;current.gmailTrace='';updateInitiativeDebug();
      try{
        const endpoint=new URL('agent-finding-report.php',location.href);
        endpoint.searchParams.set('agent_id',String(pageAgent));
        endpoint.searchParams.set('conversation_id',String(conversationId));
        endpoint.searchParams.set('specialist','gmail');endpoint.searchParams.set('format','trace');
        const response=await fetch(endpoint,{credentials:'same-origin',cache:'no-store',redirect:'error'});
        if(!response.ok||!response.headers.get('Content-Type')?.startsWith('text/plain'))throw Error();
        const text=await response.text();
        if(!canRefreshInitiativeDebug(current))return;
        current.gmailTrace=text.slice(0,24000);updateInitiativeDebug();trace.textContent='Refresh Gmail timeline in DDD';
      }catch{if(canRefreshInitiativeDebug(current))trace.textContent='Timeline unavailable · Retry';}
      finally{trace.disabled=false;}
    });
    panel.querySelector('#initiativeDebugSpecialists').after(report,trace);
  }

  function openInitiativeDebug(conversationId) {
    const panel = document.createElement('dialog');
    panel.className = 'chat-initiative-debug';
    panel.setAttribute('aria-labelledby','chatInitiativeDebugTitle');
    panel.innerHTML = '<header><div class="initiative-debug-header"><div><h2 id="chatInitiativeDebugTitle">Initiative Debug</h2>' +
      '<p data-initiative-debug-meta></p></div><div class="initiative-debug-actions">' +
      '<button type="button" data-initiative-debug-refresh>Refresh</button>' +
      '<button type="button" data-initiative-debug-copy>Copy report</button>' +
      '<button type="button" data-initiative-debug-download>Download report</button>' +
      '<button type="button" data-initiative-debug-close autofocus>Close</button>' +
      '<p role="status" data-initiative-debug-copy-status></p></div></div></header>' +
      '<div class="initiative-debug-content"><p role="status" data-initiative-debug-read></p>' +
      '<section aria-label="Chat connection diagnostics"><h3>Chat connection</h3><pre data-initiative-debug-connection></pre></section>' +
      '<details><summary>Phone Operator diagnostics</summary><pre data-initiative-debug-phone></pre></details>' +
      '<section data-initiative-debug-eyes-startup hidden aria-label="Camera readiness diagnostics"><h3>Camera readiness</h3><pre data-initiative-debug-eyes-startup-report></pre></section>' +
      '<section data-initiative-debug-motion-runtime hidden aria-label="Motion runtime diagnostics"><h3>Motion runtime</h3><pre data-initiative-debug-motion-report></pre></section>' +
      '<section class="initiative-debug-activity" aria-labelledby="initiativeDebugActivityTitle">' +
      '<div class="initiative-debug-activity-heading"><h3 id="initiativeDebugActivityTitle">Specialist activity</h3>' +
      '<button type="button" data-initiative-debug-motion aria-pressed="true">Animate waveforms</button></div>' +
      '<div class="initiative-debug-activity-scroll" role="group" aria-label="Specialist activity signals" tabindex="0"><ul></ul></div></section>' +
      '<section class="initiative-debug-summary" aria-label="Initiative at a glance">' +
      '<div><h3>Assessment</h3><p></p></div><div><h3>Chat delivery</h3><p></p></div>' +
      '<div><h3>Chat Canvas</h3><p></p></div><div><h3>Latest voice receipt</h3><p></p></div></section>' +
      '<section aria-labelledby="initiativeDebugSpecialists"><h3 id="initiativeDebugSpecialists">Specialists</h3>' +
      '<div class="initiative-debug-specialists"><div class="initiative-debug-grid"></div>' +
      '<aside id="initiativeDebugDetail" class="initiative-debug-detail" aria-labelledby="initiativeDebugDetailTitle" tabindex="0">' +
      '<h4 id="initiativeDebugDetailTitle"></h4><p data-initiative-debug-detail-status></p>' +
      '<p data-initiative-debug-detail-empty>No further details are available for this specialist.</p><dl></dl><div data-initiative-debug-groups></div></aside></div></section>' +
      '<details><summary>Feature activity in this Chat tab</summary><pre data-initiative-debug-features></pre></details>' +
      '<details data-initiative-debug-technical><summary>Full diagnostic report</summary><pre data-initiative-debug-report></pre></details>' +
      '<details data-initiative-debug-history hidden><summary>History</summary><pre data-initiative-debug-history-report></pre></details></div>';
    addProcessLink(panel);
    const copy = panel.querySelector('[data-initiative-debug-copy]');
    const status = panel.querySelector('[data-initiative-debug-copy-status]');
    const confirmExport = message => {
      window.clearTimeout(current.noticeTimer);
      status.textContent=message;
      current.noticeTimer=window.setTimeout(()=>{
        if (initiativeDebug===current && status.textContent===message) status.textContent='';
      },2200);
    };
    const refresh = panel.querySelector('[data-initiative-debug-refresh]');
    refresh.disabled = conversationId === 0;
    const current = {panel,conversationId,refresh,starting:conversationId===0 && !initiativeNewChat(true),report:panel.querySelector('[data-initiative-debug-report]'),features:panel.querySelector('[data-initiative-debug-features]'),connection:panel.querySelector('[data-initiative-debug-connection]'),
      phoneReport:panel.querySelector('[data-initiative-debug-phone]'),
      motionRuntime:panel.querySelector('[data-initiative-debug-motion-runtime]'),motionReport:panel.querySelector('[data-initiative-debug-motion-report]'),
      eyesStartup:panel.querySelector('[data-initiative-debug-eyes-startup]'),eyesStartupReport:panel.querySelector('[data-initiative-debug-eyes-startup-report]'),
      history:panel.querySelector('[data-initiative-debug-history]'),historyReport:panel.querySelector('[data-initiative-debug-history-report]'),
      returnFocus:document.activeElement,meta:panel.querySelector('[data-initiative-debug-meta]'),
      readNotice:panel.querySelector('[data-initiative-debug-read]'),
      summary:panel.querySelectorAll('.initiative-debug-summary p'),tiles:new Map(),activityLanes:new Map(),selected:'gmail',
      detail:{title:panel.querySelector('#initiativeDebugDetailTitle'),status:panel.querySelector('[data-initiative-debug-detail-status]'),
        empty:panel.querySelector('[data-initiative-debug-detail-empty]'),list:panel.querySelector('.initiative-debug-detail dl'),
        groups:panel.querySelector('[data-initiative-debug-groups]')}};
    if (conversationId>0) mountDebugTrace(current);
    const activity = panel.querySelector('.initiative-debug-activity');
    createDebugActivity(current,activity.querySelector('ul'));
    const motion = activity.querySelector('[data-initiative-debug-motion]');
    motion.addEventListener('click',() => {
      const enabled = motion.getAttribute('aria-pressed') !== 'true';
      motion.setAttribute('aria-pressed',String(enabled));
      activity.dataset.motion = enabled ? 'running' : 'paused';
    });
    const grid = panel.querySelector('.initiative-debug-grid');
    for (const [id,title] of debugSpecialists) {
      const tile = document.createElement('button');
      tile.type = 'button';
      tile.dataset.initiativeDebugSpecialist = id;
      tile.setAttribute('aria-controls','initiativeDebugDetail');
      const name = document.createElement('strong');
      name.textContent = title;
      const state = document.createElement('span');
      state.className = 'initiative-debug-state';
      const description = document.createElement('span');
      description.className = 'initiative-debug-tile-summary';
      tile.append(name,state,description);
      tile.addEventListener('click',() => {
        current.selected = id;
        // Explicit inspection opts into full refreshes while this detail is selected.
        current.inspectOptional=['gmail','marketing','education','curiosity','research'].includes(id);
        if(current.inspectOptional && current.snapshot?.optional_observed_at)void refreshInitiativeDebug(current);
        if(id==='operator')void window.VP3PhoneWorkspaceV1?.refresh?.().then(()=>{if(initiativeDebug===current)updateInitiativeDebug();});
        updateInitiativeDebug();
        if (window.matchMedia('(max-width: 58rem)').matches) {
          current.detail.title.scrollIntoView({block:'start'});
          current.detail.title.focus({preventScroll:true});
        }
      });
      current.tiles.set(id,{button:tile,title,status:state,summary:description});
      grid.append(tile);
    }
    current.detail.title.tabIndex = -1;
    const readNotifications=async()=>{
      if(initiativeDebug!==current||!current.panel.open)return;
      await window.VP3MainPushRefreshV1?.();
      if(initiativeDebug===current&&current.panel.open)updateInitiativeDebug();
    };
    refresh.addEventListener('click',event=>{
      current.inputDelay=Math.max(0,Math.round(performance.now()-event.timeStamp));
    },{capture:true});
    refresh.addEventListener('click',() => {void current.tests?.refresh();void readNotifications();void refreshInitiativeDebug(current);});
    initiativeDebug = current;
    if (!updateInitiativeDebug()) return;
    panel.querySelector('[data-initiative-debug-download]').addEventListener('click',()=>{
      if(!updateInitiativeDebug())return;
      const history=current.history.hidden?'':'\n\nHistory\n'+current.historyReport.textContent;
      const blob=new Blob(['Initiative Debug\n'+current.report.textContent+history],{type:'text/plain;charset=utf-8'});
      const href=URL.createObjectURL(blob),link=document.createElement('a');
      link.href=href;link.download='VP3-Chat-Diagnostics-'+new Date().toISOString().replace(/[:.]/g,'-')+'.txt';
      link.click();window.setTimeout(()=>URL.revokeObjectURL(href),0);
      confirmExport('Report downloaded.');
    });
    copy.addEventListener('click', async () => {
      if (!updateInitiativeDebug()) return;
      try {
        const history = current.history.hidden ? '' : `\n\nHistory\n${current.historyReport.textContent}`;
        await navigator.clipboard.writeText(`Initiative Debug\n${current.report.textContent}${history}`);
        if (initiativeDebug === current) confirmExport('Copied.');
      } catch (_error) {
        if (initiativeDebug !== current) return;
        const selection = window.getSelection();
        if (selection) {
          const range = document.createRange();
          current.visual?.diagnostics();
          panel.querySelector('[data-initiative-debug-technical]').open = true;
          if (!current.history.hidden) current.history.open = true;
          range.setStartBefore(current.report);
          range.setEndAfter(current.history.hidden ? current.report : current.history);
          selection.removeAllRanges();
          selection.addRange(range);
        }
        status.textContent = 'Copy the selected report.';
      }
    });
    panel.querySelector('[data-initiative-debug-close]').addEventListener('click', () => closeInitiativeDebug(true));
    panel.addEventListener('cancel',event => {event.preventDefault();closeInitiativeDebug(true);});
    document.body.append(panel);
    panel.showModal();
    showCompactDashboard(current);
    void readNotifications();
    current.notificationTimer=window.setInterval(readNotifications,30000);
    void attachDebugCanvas(current);
    void refreshInitiativeDebug(current);
  }

  // Both entry points use a single on-demand, same-origin document. Its private
  // installation is independent of the store catalog and the Chat asset bundle.
  let arcDialog = null;
  function openArcSimulator() {
    if (arcDialog || initiativeDebugConversation() === null || !cfg.debugCanvas) return;
    const url = new URL('vp3-arc.php', new URL(cfg.debugCanvas, location.href));
    if (url.origin !== location.origin) return;
    url.searchParams.set('owner', String(pageChatOwner));
    const modal = document.createElement('dialog');
    modal.className = 'vp3-arc-window';
    modal.setAttribute('aria-label', 'VP3 ARC simulator');
    const wait = document.createElement('div');
    wait.className = 'vp3-arc-wait';
    const status = document.createElement('p');
    status.setAttribute('role', 'status');
    status.textContent = 'Opening VP3 ARC…';
    const back = document.createElement('button');
    back.type = 'button';
    back.textContent = 'Close';
    const frame = document.createElement('iframe');
    frame.title = 'VP3 ARC simulator';
    frame.allow = "camera 'none'; microphone 'none'; geolocation 'none'";
    frame.src = url.href;
    wait.append(status, back);
    modal.append(wait, frame);
    const close = () => {
      if (arcDialog !== modal) return;
      arcDialog = null;
      modal.close();
      modal.remove();
    };
    back.addEventListener('click', close);
    modal.addEventListener('cancel', event => {event.preventDefault(); close();});
    modal.addEventListener('keydown', event => event.stopPropagation());
    frame.addEventListener('load', () => {
      if (arcDialog !== modal) return;
      const doc = frame.contentDocument;
      const exit = doc?.querySelector('html[data-arc-ready] #arc-exit');
      if (!exit) {
        wait.hidden = false;
        status.textContent = 'VP3 ARC is unavailable. Check your sign-in and the simulator installation.';
        back.focus();
        return;
      }
      // Loading a saved setup replaces the iframe document.
      exit.addEventListener('click', close);
      doc.addEventListener('keydown', event => {
        if (event.key !== 'Escape' || event.defaultPrevented || doc.querySelector('dialog[open]')) return;
        event.preventDefault();
        close();
      });
      wait.hidden = true;
      if (!doc.querySelector('dialog[open]')) exit.focus({preventScroll:true});
    });
    arcDialog = modal;
    modal.addEventListener('close', close, {once:true});
    document.body.append(modal);
    modal.showModal();
  }

  function initiativeDebugShortcut(event) {
    if (cfg.initiativeRuntime !== true || !pageChatOwner || pageController.signal.aborted) return;
    if (!['z','d','x'].includes(event.key) || event.defaultPrevented || event.repeat || event.isComposing || event.ctrlKey || event.metaKey ||
        event.altKey || event.shiftKey || event.composedPath().some(node => node instanceof Element &&
        (node.isContentEditable || node.matches('input, textarea, select, [role="textbox"]')))) {
      initiativeDebugKeys = 0;
      return;
    }
    const conversationId = initiativeDebugConversation();
    if (conversationId === null) {
      initiativeDebugKeys = 0;
      return;
    }
    const now = performance.now();
    initiativeDebugKeys = event.key===initiativeDebugKey&&now - initiativeDebugKeyAt <= 750 ? initiativeDebugKeys + 1 : 1;
    initiativeDebugKey=event.key;
    initiativeDebugKeyAt = now;
    if (initiativeDebugKeys < 3) return;
    event.preventDefault();
    initiativeDebugKeys = 0;
    if (event.key === 'x') openArcSimulator();
    else if (initiativeDebug) closeInitiativeDebug(true);
    else openInitiativeDebug(conversationId);
  }

  function openDiagnostics() {
    const conversationId = initiativeDebugConversation();
    if (conversationId === null || participantContext() || !requireCurrentConfiguration()) return false;
    if (!initiativeDebug) openInitiativeDebug(conversationId);
    return initiativeDebug !== null;
  }

  function useOrbInitiativeAction(action) {
    if (liveConversation() === null || !liveState) return;
    const view = initiativeRuntimeStatus();
    if (action === 'diagnostics' && view?.diagnostics) {
      openDiagnostics();
    } else if (action === 'retry' && view?.retry) void retryInitiativeHealth();
    else if (['on','off'].includes(action) && view?.setting === action) void changeInitiative(action === 'on');
  }

  function mountInitiativeSettings(container) {
    if (!container || cfg.initiativeRuntime !== true || !pageChatOwner || participantContext()
      || pageController.signal.aborted || !configurationMatches()) return null;
    const signal = pageController.signal;
    const conversation = liveConversation();
    const context = initiativeSettingsContext;
    const current = () => context === initiativeSettingsContext && !signal.aborted && !participantContext() && configurationMatches()
      && conversation === liveConversation();
    const section = document.createElement('section');
    const heading = document.createElement('h4');
    heading.textContent = 'OB1 coordination';
    const status = document.createElement('p');
    status.setAttribute('role','status');
    const detail = document.createElement('p');
    const setting = document.createElement('button');
    setting.type = 'button';
    const retry = document.createElement('button');
    retry.type = 'button';
    retry.textContent = 'Retry status check';
    section.append(heading,status,detail,setting,retry);
    container.appendChild(section);

    function render() {
      const allowed = current();
      const view = allowed ? initiativeRuntimeStatus() : null;
      const label = view?.label || (allowed && conversation === null
        ? 'OB1 coordination becomes available after this Chat is saved.'
        : 'OB1 coordination status is unavailable.');
      if (status.textContent !== label) status.textContent = label;
      const explanation = view?.detail || '';
      if (detail.textContent !== explanation) detail.textContent = explanation;
      detail.hidden = !explanation;
      setting.hidden = !view?.setting;
      setting.disabled = !view?.setting || view.settingBusy === true;
      setting.textContent = view?.setting === 'on' ? 'Resume Initiative' : 'Pause Initiative';
      retry.hidden = !view?.retry;
      retry.disabled = !view?.retry || view.retryBusy === true;
    }
    setting.addEventListener('click', () => {
      if (section.isConnected && current()) useOrbInitiativeAction(initiativeRuntimeStatus()?.setting);
    });
    retry.addEventListener('click', () => {
      if (section.isConnected && current()) useOrbInitiativeAction('retry');
    });
    initiativeSettingsViews.add(render);
    render();
    return () => {
      initiativeSettingsViews.delete(render);
      section.remove();
    };
  }

  function updateOrbInitiativeStatus() {
    updateInitiativeDebug();
    initiativeSettingsViews.forEach(render => render());
    const orb = window.VP3AgentOrb;
    orb?.setInitiativeStatus?.(initiativeRuntimeStatus(), useOrbInitiativeAction);
    if (!orb?.setJobs) return;
    const health = cfg.initiativeRuntime === true && liveState && !initiativeHealthError && !initiativeSettingBusy
      && !window.VP3ParticipantContinuity?.selectedContext?.()
      ? initiativeHealth() : null;
    const now = Date.now();
    const jobs = health?.enabled === true && Array.isArray(health.active_jobs) ? health.active_jobs.slice(0,25)
      .filter(job => typeof job?.id === 'string' && /^workflow:[1-9]\d{0,19}$/.test(job.id)
        && Number.isSafeInteger(job.expiresAt) && job.expiresAt > now)
      .map(({id,expiresAt,kind,step}) => ({id,expiresAt,
        ...(['assessment','preparation'].includes(kind) ? {kind} : {}),
        ...(typeof step === 'string' ? {step:step.slice(0,120)} : {})})) : [];
    orb.setJobs('initiative', jobs);
  }

  function liveSourceLink(item) {
    const href = String(item?.href || '');
    if (!href.startsWith('/') || href.startsWith('//') || href.includes('\\') || !item.action_label) return '';
    try {
      const url = new URL(href, location.origin);
      return url.origin === location.origin && !url.username && !url.password
        ? '<a href="' + esc(url.pathname + url.search + url.hash) + '">' + esc(item.action_label) + '</a>' : '';
    } catch (_error) {
      return '';
    }
  }

  function liveStatusMarkup() {
    if (!liveState) return '';
    const initiative = initiativeLabel(liveState.initiative);
    const message = liveState.state === 'quiet' ? 'Nothing pressing in the sources checked.' :
      liveState.state === 'unavailable' ? 'Current sources could not be checked.' : '';
    if (!initiative && !message) return '';
    const checkedAt = Date.parse(liveState.initiative?.last_checked_at || '');
    const checked = Number.isFinite(checkedAt) ? ' Sources last checked ' + new Date(checkedAt).toLocaleString() + '.' : '';
    return '<div class="chat-agent-brief-card" data-agent-live-status><small>Top of mind</small>' +
      (message ? '<p>' + esc(message) + '</p>' : '') +
      (initiative ? '<p data-agent-live-initiative>' + esc(initiative + checked) + '</p>' : '') + '</div>';
  }

  function bindLiveTask() {
    const host = liveHost?.querySelector('[data-live-task-controls]');
    const cid = liveConversation(), key = liveState?.attention?.key;
    if (!host || !cid || !key || !pageChatOwner) return;
    const current = () => liveConversation() === cid && liveState?.attention?.key === key;
    window.VP3TaskChatActionsV1?.bindAttention(host,{
      scope:{owner:pageChatOwner,agent:pageAgent,cid},key,current,
      saved:() => {
        if (!current()) return;
        const chat = window.STONEFELLOW_CHAT_CONTINUITY_V87 || window.STONEFELLOW_CHAT_CONTINUITY;
        void Promise.resolve(chat?.syncConversation?.(cid)).catch(() => {});
      }
    });
  }
  window.addEventListener('vp3:task-actions-ready',bindLiveTask);
  window.addEventListener('vp3:task-record-changed',() => {
    if (liveState?.attention?.control_kind && liveConversation()) void refresh(true);
  });

  function renderLiveContext(context, agentName = liveAgentName) {
    if (!liveHost) return;
    const sameSource = !liveHost.hidden && liveState?.attention?.key === context?.attention?.key;
    liveState = context || null;
    liveAgentName = String(agentName || 'Agent');
    updateOrbInitiativeStatus();
    let markup = '';
    const item = liveState?.attention;
    const key = String(item?.key || '');
    const isBusy = window.STONEFELLOW_CHAT_CONTINUITY?.isBusy?.() ||
      ['processing','speaking'].includes(runtimeState());
    if (item?.title && /^[a-f0-9]{64}$/.test(key) && !liveMemory('dismissed',liveDismissed,key) && !isBusy) {
      const canOpen = liveState.opening === true && runtimeState() !== 'listening' && !input?.value.trim();
      if (canOpen && openingKey !== key && !liveMemory('seen',liveSeen,key)) {
        openingKey = key;
        liveMemory('seen',liveSeen,key,true);
      } else if (!canOpen || openingKey !== key) {
        openingKey = '';
      }
      const heading = openingKey === key ? 'Agent check-in' : 'Top of mind';
      markup = '<article class="message assistant chat-live-context" data-agent-live-attention>' +
        '<div class="message-avatar" aria-hidden="true">' + esc(liveAgentName.slice(0,1)) + '</div>' +
        '<div class="message-body"><div class="message-role">' + esc(liveAgentName) + '</div>' +
        '<div class="message-text chat-live-context-copy"><small data-agent-live-heading>' + heading + '</small>' +
        '<strong>' + esc(item.title) + '</strong>' + (item.summary ? '<span>' + esc(item.summary) + '</span>' : '') +
        '</div><div class="chat-live-context-actions">' +
        (['task','reminder'].includes(item.control_kind) ? '<div data-live-task-controls="' + key + '"></div>' : '') + liveSourceLink(item) +
        '<button type="button" data-agent-live-ask>Ask Agent</button>' +
        '<button type="button" data-agent-live-dismiss aria-label="Dismiss this update">×</button></div></div></article>';
    } else if (!item) {
      openingKey = '';
    }
    if (markup !== liveMarkup) {
      const nearBottom = thread.scrollHeight - thread.scrollTop - thread.clientHeight < 64;
      liveMarkup = markup;
      liveHost.innerHTML = markup;
      liveHost.hidden = !markup;
      if (markup) {
        // Insert at the same boundary as saved Chat turns. Updating the same
        // card in place keeps a newer cross-tab reply ahead for follow-ups.
        if (!sameSource || liveHost.parentNode !== thread) {
          thread.insertBefore(liveHost,thread.querySelector(':scope > .chat-listening-continuation'));
        }
        if (item?.control_kind) bindLiveTask();
        if (nearBottom && !input?.value.trim()) thread.scrollTop = thread.scrollHeight;
      }
    }
  }

  function dismissLiveContext() {
    const key = String(liveState?.attention?.key || '');
    if (/^[a-f0-9]{64}$/.test(key)) liveMemory('dismissed',liveDismissed,key,true);
    renderLiveContext(liveState);
  }

  liveHost?.addEventListener('click', event => {
    if (liveConversation() === null || !liveState) return;
    if (event.target.closest('[data-agent-live-dismiss]')) {
      dismissLiveContext();
    }
    if (event.target.closest('[data-agent-live-ask]') && input && !input.disabled) {
      if (!input.value.trim()) {
        input.value = 'Help me with that';
        input.dispatchEvent(new Event('input',{bubbles:true}));
        explicitlySelectedReference = liveState.attention?.key;
        try { form.requestSubmit(); } finally { explicitlySelectedReference = null; }
      } else {
        input.focus();
      }
    }
  });

  function initiativeMayAdvance(conversationId = liveConversation()) {
    // Private queue work may continue during an owner turn. The canonical
    // worker separately verifies whether a result can be delivered to Chat.
    return cfg.initiativeRuntime === true && conversationId !== null && conversationId === liveConversation()
      && !pageController.signal.aborted && requireCurrentConfiguration() && !document.hidden && document.hasFocus();
  }

  function advanceInitiativeVoice() {
    if (window.VP3PageLeavingV1?.()) return;
    const cid=liveConversation(),voice=window.VP3InitiativeVoice;
    if(!voice?.advance||cid===null||!initiativeMayAdvance(cid)||!Number.isSafeInteger(pageChatOwner)||pageChatOwner<1)return;
    void Promise.resolve(voice.advance({endpoint:cfg.endpoint,csrf:cfg.csrf,userId:pageChatOwner,
      agentId:pageAgent,conversationId:cid,workingAttentionBinding:pageBinding,
      activityTab:window.StonefellowAgentActivity?.activityTab?.()||''})).catch(()=>{});
  }

  async function retryInitiativeHealth() {
    const cid = liveConversation();
    if (initiativeRetry || cid === null || pageController.signal.aborted || !requireCurrentConfiguration()) return;
    const request = {conversationId:cid};
    initiativeRetry = request;
    renderLiveContext(liveState);
    try {
      await Promise.allSettled([
        Promise.resolve(window.StonefellowAgentActivity?.refreshCoreContext?.()),
        refresh(true)
      ]);
    } finally {
      if (initiativeRetry === request) {
        initiativeRetry = null;
        if (cid === liveConversation() && requireCurrentConfiguration()) renderLiveContext(liveState);
      }
    }
  }

  function initiativeMaySync(conversationId = liveConversation()) {
    const canonical = window.STONEFELLOW_CHAT_CONTINUITY_V87 || window.STONEFELLOW_CHAT_CONTINUITY;
    return conversationId !== null && conversationId === liveConversation() && !pageController.signal.aborted
      && !canonical?.isBusy?.();
  }

  async function initiativeRequest(action, payload) {
    const controller = new AbortController();
    initiativeController = controller;
    const signal = pageController.signal;
    const cancel = () => controller.abort(signal.reason);
    signal.addEventListener('abort',cancel,{once:true});
    const timeout = window.setTimeout(() => controller.abort(new DOMException('Background request timed out.', 'TimeoutError')),
      action === 'initiative_tick' ? 8000 : 15000);
    try {
      signal.throwIfAborted();
      return await readUntilCancelled(controller.signal,() => post(action,payload,controller.signal));
    }
    finally {
      window.clearTimeout(timeout);
      signal.removeEventListener('abort',cancel);
      if (initiativeController === controller) initiativeController = null;
    }
  }

  async function changeInitiative(enabled) {
    const cid = liveConversation();
    if (initiativeSettingBusy || cid === null || pageController.signal.aborted || !requireCurrentConfiguration()) return;
    const view = ++liveView;
    // Pausing must stay available while a tick is in inference. The server
    // rotates the policy revision before that old job can commit its result.
    initiativeController?.abort();
    initiativeSettingBusy = true;
    initiativeError = '';
    renderLiveContext(liveState);
    try {
      const result = await initiativeRequest('initiative_setting',{
        conversation_id:cid,enabled,
        policy_revision:String(initiativeHealth()?.policy_revision || '')
      });
      if (cid !== liveConversation() || view !== liveView || !requireCurrentConfiguration()) return;
      if (initiativeHealth(result?.health,cid) && liveState) {
        rememberInitiativeRevision(initiativeHealth(),result.health);
        liveState.initiative = {...liveState.initiative,runtime:result.health};
        if (initiativeDebug?.conversationId === cid) void refreshInitiativeDebug(initiativeDebug,true);
      }
      initiativeLastTick = 0;
      window.dispatchEvent(new CustomEvent('vp3:initiative-setting-changed',{detail:{agent_id:pageAgent,conversation_id:cid}}));
    } catch (error) {
      if (cid === liveConversation() && view === liveView && error?.name !== 'AbortError') {
        initiativeError = error?.message === 'initiative_settings_changed'
          ? 'Background settings changed in another tab. Review the current setting and try again.'
          : 'The background setting could not be confirmed. Refresh and try again.';
      }
    } finally {
      initiativeSettingBusy = false;
      if (cid === liveConversation() && view === liveView) renderLiveContext(liveState);
    }
    if (cid === liveConversation() && view === liveView) void refresh();
  }

  const initiativeCheckMs = 15000;
  function scheduleInitiativeCheck(delay = initiativeCheckMs) {
    window.clearTimeout(initiativeTimer);
    if (cfg.initiativeRuntime !== true || pageController.signal.aborted) return;
    initiativeTimer = window.setTimeout(() => {
      // Keep the next opportunity even when this pass is busy or offline.
      scheduleInitiativeCheck();
      void advanceInitiative();
    },delay);
  }

  async function advanceInitiative() {
    if (window.VP3PageLeavingV1?.()) return;
    if (navigator.onLine === false) return;
    advanceInitiativeVoice();
    const cid = liveConversation(true), health = initiativeHealth(initiativePumpHealth,cid);
    const revision = String(health?.policy_revision || '');
    const executionReady = health?.execution_ready === true;
    const pumpAvailable = health?.pump_available === true || (health?.pump_available === undefined && executionReady);
    // A new approval advances one check in its own Chat and policy revision.
    // Keep the usual intervals for other work and for delivery-only checks.
    const pickup = pendingInitiativePickup;
    const expedite = canRequestPickup(health)
      && pickup?.scope === [pageAgent,cid,revision].join('/') && pickup.expires > Date.now();
    const interval = expedite ? 5000 : executionReady ? initiativeCheckMs : initiativeCheckMs * 2;
    if (cfg.initiativeRuntime !== true || cid === null || pageController.signal.aborted || initiativeBusy
      || initiativeSettingBusy || health?.enabled !== true || !pumpAvailable
      || !/^[a-f0-9]{32}$/.test(revision)) return;
    // The initial activity response can arrive just after the page timer
    // starts. An early wake-up must wait only the unelapsed part of the period.
    const now = Date.now();
    const remaining = initiativeLastTick + interval - now;
    if (remaining > 0) {
      if (remaining < initiativeCheckMs) scheduleInitiativeCheck(remaining);
      return;
    }
    initiativeBusy = true;
    initiativeLastTick = now;
    pendingInitiativePickup = null;
    if (expedite) {
      initiativePickupHints.add(pickup.key);
      if (initiativePickupHints.size > 64) initiativePickupHints.delete(initiativePickupHints.values().next().value);
    }
    scheduleInitiativeCheck();
    initiativeError = '';
    if (!document.hidden) renderLiveContext(liveState);
    const lifecycle = pageController.signal;
    const currentTick = () => !lifecycle.aborted && cid === liveConversation(true) && initiativePumpHealth?.policy_revision === revision;
    try {
      const result = await initiativeRequest('initiative_tick',{conversation_id:cid,policy_revision:revision,
        ...(expedite ? {pickup:true} : {})});
      if (!currentTick() || !requireCurrentConfiguration()) return;
      const health = initiativeHealth(result?.health,cid);
      if (health) {
        rememberInitiativeRevision(initiativePumpHealth,health);
        if (liveState) liveState.initiative = {...liveState.initiative,runtime:health};
      }
      if (result?.ok === false && !['off','blocked','already_running','at_capacity','assessment_sources_changed'].includes(result.reason)
        && health?.reason !== result.reason && health?.reason !== 'retry_scheduled') {
        initiativeError = 'The last background action could not be verified.';
      }
      const specialistScanUpdated = Boolean(result?.coordination && result.coordination !== 'not_due');
      if (initiativeDebug?.conversationId === cid
        && (specialistScanUpdated || !['queued','no_work','off','blocked','already_running','at_capacity'].includes(result?.reason))) {
        void refreshInitiativeDebug(initiativeDebug,true);
      }
      // Saved assistant messages use canonical Chat rendering, unread tags and
      // delivery cursors. This UI never manufactures a message or speaks it.
      const marker=Number.isSafeInteger(result?.sync_at)?[cid,revision,result.sync_at].join('/'):'';
      if (result?.ok === true && (['preparation','saved_delivery'].includes(result.step)||(marker&&marker!==lastWorkerSync)) && initiativeMaySync(cid)) {
        if(marker)lastWorkerSync=marker;
        const canonical = window.STONEFELLOW_CHAT_CONTINUITY_V87 || window.STONEFELLOW_CHAT_CONTINUITY;
        void Promise.resolve(canonical?.syncConversation?.(cid)).catch(() => {});
      }
    } catch (error) {
      if (currentTick() && error?.name !== 'AbortError') {
        // A missing acknowledgement may still have reached the worker.
        // Wait a full interval before issuing another wake after a timeout.
        if (error?.name === 'TimeoutError') {
          initiativeLastTick = Date.now();
          pendingInitiativePickup = null;
        }
        initiativeError = 'The background connection was interrupted. The next check will retry.';
        if (error.message === 'initiative_settings_changed' || error.message === 'initiative_context_changed') {
          initiativePumpHealth = null;
          pendingInitiativePickup = null;
          if (!document.hidden) void refresh();
        }
      }
    } finally {
      initiativeBusy = false;
      advanceInitiativeVoice();
      if (currentTick() && !document.hidden) renderLiveContext(liveState);
      if (!pageController.signal.aborted && (pendingInitiativePickup || !currentTick() || initiativeLastTick === 0)) void advanceInitiative();
    }
  }

  function acceptCoreContext(event) {
    const detail = event.detail, cid = liveConversation();
    if (cfg.initiativeRuntime !== true || cid === null || initiativeSettingBusy || pageController.signal.aborted || !requireCurrentConfiguration()
      || !detail || detail.owner_user_id !== pageChatOwner || detail.agent_id !== pageAgent
      || detail.conversation_id !== cid || detail.working_attention_binding !== pageBinding) return;
    const health = initiativeHealth(detail.health,cid);
    if (!health || initiativeSupersededRevisions.has(health.policy_revision)) return;
    const previous = initiativeHealth(initiativePumpHealth,cid);
    initiativeHealthError = '';
    // This accepted foreground activity supersedes any older presentation read.
    // Activity owns automatic attachment; GET polling never enables or rebinds it.
    liveView++;
    rememberInitiativeRevision(previous,health);
    if (!previous || previous.policy_revision !== health.policy_revision) {
      initiativeController?.abort();
      initiativeLastTick = 0;
    }
    if (!previous || previous.policy_revision !== health.policy_revision || previous.reason !== health.reason) initiativeError = '';
    renderLiveContext({...liveState,state:liveState?.state || 'quiet',
      initiative:{...liveState?.initiative,runtime:health}});
    void advanceInitiative();
  }

  function acceptCoreContextError(event) {
    const detail = event.detail, cid = liveConversation();
    if (cfg.initiativeRuntime !== true || cid === null || pageController.signal.aborted || !requireCurrentConfiguration()
      || !detail || detail.owner_user_id !== pageChatOwner || detail.agent_id !== pageAgent
      || detail.conversation_id !== cid || detail.working_attention_binding !== pageBinding) return;
    initiativeHealthError = detail.reason === 'timeout'
      ? 'The Agent’s connection timed out before its status could be confirmed.'
      : 'The Agent’s connection could not be confirmed. Retry its status check.';
    renderLiveContext(liveState || {state:'awaiting_runtime'});
  }

  function closePopup() {
    if (!popup.hidden) clearWorkingAttention();
    popup.hidden = true;
    button?.setAttribute('aria-expanded','false');
  }

  function openPopup() {
    if (participantContext() || !requireCurrentConfiguration()) return false;
    if (popup.hidden) workingAttentionView += 1;
    popup.hidden = false;
    button?.setAttribute('aria-expanded','true');
    void refresh(true);
    return true;
  }

  function openBrief() {
    if (window.VP3AgentActivityHub?.open) { closePopup(); return window.VP3AgentActivityHub.open(); }
    return openPopup();
  }

  function openBrain() {
    const center = window.STONEFELLOW_NOTIFICATION_CENTER;
    if (center && typeof center.openBrain === 'function') center.openBrain();
    else {
      if (center && typeof center.open === 'function') center.open();
      window.setTimeout(() => {
        const tab = document.querySelector('[data-notification-tab="brain"]');
        if (tab) tab.click();
      }, 20);
    }
    closePopup();
  }

  function openHistory() {
    const center = window.STONEFELLOW_NOTIFICATION_CENTER;
    if (center && typeof center.openHistory === 'function') center.openHistory();
    else {
      if (center && typeof center.open === 'function') center.open();
      window.setTimeout(() => {
        const tab = document.querySelector('[data-notification-tab="history"]');
        if (tab) tab.click();
      }, 20);
    }
    closePopup();
  }

  function openNotifications() {
    const center = window.STONEFELLOW_NOTIFICATION_CENTER;
    if (center && typeof center.open === 'function') center.open();
    closePopup();
  }

  function runPrompt(prompt) {
    const text = String(prompt || '').trim();
    if (!text || !input) return;
    input.value = text;
    input.dispatchEvent(new Event('input',{bubbles:true}));
    form.requestSubmit();
    closePopup();
  }

  function runtimeState() {
    return String(document.body.dataset.stonefellowAgentState || 'idle');
  }

  function updateHubLauncher() {
    if (!button || typeof window.VP3AgentActivityHub?.open !== 'function') return;
    button.setAttribute('aria-label','Top of Mind');
    if (badge) { badge.hidden = true; badge.textContent = ''; }
  }

  function renderStatus(brief) {
    const active = brief && brief.active !== false;
    if (statusDot) statusDot.classList.toggle('active', active);
    if (button) {
      button.dataset.active = active ? '1' : '0';
      button.dataset.runtimeState = runtimeState();
      button.setAttribute('aria-label',
        String((brief && brief.agent_name) || 'Agent') + ' · ' +
        String((brief && brief.status_label) || (active ? 'Active' : 'Inactive'))
      );
    }
    const count = Math.max(0, Number((brief && brief.attention_count) || 0));
    if (badge) {
      badge.hidden = count < 1;
      badge.textContent = count > 99 ? '99+' : String(count);
    }
    updateHubLauncher();
  }

  function actionButton(label, attrs, primary) {
    return '<button type="button"' +
      (primary ? ' class="primary"' : '') +
      attrs + '>' + esc(label) + '</button>';
  }

  function workingAttentionMarkup(item) {
    let link = '';
    if (item.href && item.action_label) {
      try {
        const url = new URL(item.href, window.location.origin);
        if (url.origin === window.location.origin && item.href.startsWith('/')) {
          link = '<a href="' + esc(item.href) + '">' + esc(item.action_label) + '</a>';
        }
      } catch (_error) {}
    }
    return '<article class="chat-agent-brief-card" data-agent-brief-working-attention>' +
      '<small>What needs attention</small><strong>' + esc(item.title) + '</strong>' +
      (item.summary ? '<p>' + esc(item.summary) + '</p>' : '') +
      (link ? '<div class="chat-agent-brief-actions">' + link + '</div>' : '') + '</article>';
  }

  function briefMarkup(brief) {
    brief = brief || {};
    const suggestion = brief.top_suggestion || null;
    const work = brief.current_work || null;
    const calendar = brief.next_calendar || null;
    const followthrough = brief.followthrough || null;
    const awayFollowthrough = brief.away_followthrough || {};
    const supervision = brief.supervision_focus || null;
    const supervisionCounts = brief.supervision_counts || {};
    const autonomy = brief.autonomy_focus || null;
    const autonomyCounts = brief.autonomy_counts || {};
    const portfolio = brief.portfolio_focus || null;
    const portfolioCounts = brief.portfolio_counts || {};
    const portfolioCapacity = brief.portfolio_capacity || {};
    const forecast = brief.forecast_focus || null;
    const forecastCounts = brief.forecast_counts || {};
    const optimization = brief.optimization_focus || null;
    const optimizationStrategy = String(brief.optimization_strategy || '');
    const optimizationCounts = brief.optimization_counts || {};
    const resourceBudget = brief.resource_budget_focus || null;
    const resourceBudgetCounts = brief.resource_budget_counts || {};
    const resourceBudgetExecutors = brief.resource_budget_executors || {};
    const replanning = brief.replanning_focus || null;
    const replanningHealth = String(brief.replanning_health || 'unavailable');
    const replanningCounts = brief.replanning_counts || {};
    const commitment = brief.commitment_focus || null;
    const commitmentCounts = brief.commitment_counts || {};
    const economics = brief.economics_focus || null;
    const economicsCounts = brief.economics_counts || {};
    const economicsUsage = brief.economics_usage || {};
    const economicsQuota = brief.economics_quota || {};
    const budgetGovernance = brief.budget_focus || null;
    const budgetCounts = brief.budget_counts || {};
    const budgetManageUrl = String(brief.budget_manage_url || '/budget-governance.php');
    const valueFocus = brief.value_focus || null;
    const valueCounts = brief.value_counts || {};
    const valueManageUrl = String(brief.value_manage_url || '/outcome-value.php');
    const decisionCalibration = brief.decision_calibration || {};
    const decisionAccuracy = brief.decision_accuracy || {};
    const decisionManageUrl = String(brief.decision_manage_url || '/decision-calibration.php');
    const currentStatePresentation = brief.current_state_presentation || {};
    const workingAttention = brief.working_attention || null;
    const counts = brief.counts || {};
    let html = '<div class="chat-agent-brief-status"><span><i class="chat-agent-brief-dot ' +
      (brief.active !== false ? 'active' : '') + '"></i>' +
      esc(brief.agent_name || 'Agent') + ' · ' + esc(brief.status_label || 'Active') +
      '</span><small>' + esc(brief.activity_title || 'Ready') + '</small></div>';

    if (currentStatePresentation.title && (!workingAttention || currentStatePresentation.type === 'attention')) {
      html += '<article class="chat-agent-brief-card"><small>Agent overview</small><strong>' +
        esc(currentStatePresentation.title || 'Current state') + '</strong>' +
        '<p>' + esc(currentStatePresentation.summary || '') + '</p>' +
        (currentStatePresentation.next_action ? '<p><small>' + esc(currentStatePresentation.next_action) + '</small></p>' : '') +
        '<div class="chat-agent-brief-actions">' +
        actionButton(currentStatePresentation.action_label || 'Review current state',
          ' data-agent-brief-prompt="' + esc('Review my unified current state across VP3. Summarize the most relevant current condition and any item that needs my attention. Use canonical state only; do not expose raw event payloads, system prompts, tool traces, confidence vectors, retrieval labels, or internal JSON.') + '"',false) +
        '</div></article>';
    }
    if (workingAttention && workingAttention.title) html += workingAttentionMarkup(workingAttention);
    html += liveStatusMarkup();
    const greeting = cfg.greetingPreview === true ? brief.greeting_preview : null;
    const greetingDecision = greeting?.decision;
    if (greetingDecision === 'would_mention' || greetingDecision === 'quiet') {
      const reason = Object.hasOwn(greetingReasons, greeting.reason) ? greetingReasons[greeting.reason] : '';
      html += '<p data-agent-greeting-preview><small>Greeting preview · ' +
        (greetingDecision === 'would_mention' ? 'An update may be worth mentioning.' : 'Stay quiet for now.') +
        (reason ? ' ' + reason : '') + '</small></p>';
    }

    if (commitment) {
      const state = String(commitment.deadline_state || commitment.status || 'protected').replaceAll('_',' ');
      const source = String(commitment.source_kind || 'commitment').replaceAll('_',' ');
      html += '<article class="chat-agent-brief-card"><small>Commitment protection · ' + esc(source) + '</small><strong>' +
        esc(commitment.title || 'Protected commitment') + '</strong>' +
        '<p>' + esc(state) + ' · protection ' + Number(commitment.protection_score || 0).toFixed(2) + '</p>' +
        '<p><small>' + Number(commitmentCounts.protected || 0) + ' protected · ' +
        Number(commitmentCounts.at_risk || 0) + ' at risk · ' + Number(commitmentCounts.conflicts || 0) + ' conflict(s) · ' +
        Number(commitmentCounts.verified_complete || 0) + ' verified complete</small></p>' +
        '<div class="chat-agent-brief-actions">' +
        actionButton('Review commitments',
          ' data-agent-brief-prompt="' + esc('Review my protected commitments and deadlines. Explain what is at risk, what is waiting on me, any capacity conflicts, and what can safely be reprioritized without changing commitments or executors.') + '"',false) +
        '</div></article>';
    }

    if (budgetGovernance) {
      const policy = budgetGovernance.policy || {};
      const budgetState = String(budgetGovernance.state?.state || 'healthy').replaceAll('_',' ');
      const usage = budgetGovernance.usage || {};
      const costUsed = '$' + (Number(usage.known_cost_micros || 0) / 1000000).toFixed(2);
      const tokenUsed = Number(usage.cloud_tokens_charged || 0).toLocaleString();
      html += '<article class="chat-agent-brief-card"><small>Budget governance · ' + esc(String(policy.enforcement_mode || 'soft')) + '</small><strong>' +
        esc(policy.label || 'AI budget') + '</strong>' +
        '<p>' + esc(budgetState) + ' · ' + esc(costUsed) + ' est. cost used · ' + esc(tokenUsed) + ' cloud tokens</p>' +
        '<p><small>' + Number(budgetCounts.held_goals || 0) + ' held goal(s) · ' + Number(budgetCounts.commitment_conflicts || 0) + ' commitment conflict(s) · ' + Number(budgetCounts.active_overrides || 0) + ' active override(s)</small></p>' +
        '<div class="chat-agent-brief-actions">' +
        actionButton('Review budget',
          ' data-agent-brief-prompt="' + esc('Review my explicit AI budget guardrails. Explain current-period usage, projected burn, held autonomous work, commitment conflicts, and any override I need to approve. Do not change budgets, packages, tokens, executors, deadlines, or workflow approvals.') + '"',false) +
        '<a href="' + esc(budgetManageUrl) + '">Manage budgets ↗</a></div></article>';
    }

    if (valueFocus) {
      const row = valueFocus.profile ? valueFocus : null;
      const profile = row?.profile || valueFocus.profile || {};
      const realization = row?.realization || valueFocus.realization || {};
      const money = String(profile.value_kind || '') === 'money';
      const expected = money
        ? String(profile.currency || '') + ' ' + (Number(profile.expected_value_micros || 0) / 1000000).toFixed(2)
        : Number(profile.expected_score || 0) + '/100 score';
      const realized = realization.verified
        ? (money ? String(realization.currency || profile.currency || '') + ' ' + (Number(realization.value_micros || 0) / 1000000).toFixed(2) : Number(realization.score_value || 0) + '/100 score')
        : 'not verified';
      const roi = row && row.expected_roi_percent !== null && row.expected_roi_percent !== undefined ? Number(row.expected_roi_percent).toFixed(1) + '% expected AI-cost ROI' : 'ROI unavailable';
      html += '<article class="chat-agent-brief-card"><small>Outcome value & ROI · explicit value</small><strong>' +
        esc(row?.title || profile.label || 'Outcome value') + '</strong>' +
        '<p>Expected ' + esc(expected) + ' · realized ' + esc(realized) + '</p>' +
        '<p><small>' + esc(roi) + ' · ' + Number(valueCounts.value_at_risk || 0) + ' value-at-risk goal(s) · ' + Number(valueCounts.verified_outcomes || 0) + ' verified outcome(s)</small></p>' +
        '<div class="chat-agent-brief-actions">' +
        actionButton('Review value',
          ' data-agent-brief-prompt="' + esc('Review my explicit outcome value and ROI. Separate expected value from verified realized value, explain value at risk and AI-cost ROI only where the evidence supports it, and do not invent monetary value, convert currencies, change budgets, commitments, executors, deadlines, approvals, or execution state.') + '"',false) +
        '<a href="' + esc(valueManageUrl) + '">Manage value ↗</a></div></article>';
    }

    if (decisionCalibration && Object.keys(decisionCalibration).length) {
      const fc = decisionCalibration.forecast?.cloud || {};
      const cost = decisionCalibration.cost?.cloud || {};
      const value = decisionCalibration.value?.money || {};
      const hit = decisionAccuracy.forecast_window_hit_rate === null || decisionAccuracy.forecast_window_hit_rate === undefined ? 'n/a' : (Number(decisionAccuracy.forecast_window_hit_rate) * 100).toFixed(0) + '% window hit';
      html += '<article class="chat-agent-brief-card"><small>Decision calibration · bounded learning</small><strong>Portfolio calibration</strong>' +
        '<p>Forecast ×' + Number(fc.factor || 1).toFixed(2) + ' · cost ×' + Number(cost.factor || 1).toFixed(2) + ' · value reliability ×' + Number(value.factor || 1).toFixed(2) + '</p>' +
        '<p><small>' + esc(hit) + ' · ' + Number(decisionAccuracy.settled_goals || 0) + ' settled goal(s) · minimum 5 evidence units per factor</small></p>' +
        '<div class="chat-agent-brief-actions">' +
        actionButton('Review calibration',
          ' data-agent-brief-prompt="' + esc('Review my portfolio decision calibration. Compare raw versus calibrated forecast accuracy, cost/token projection accuracy, value realization reliability, and the evidence sample counts. Do not change budgets, expected values, commitments, executors, deadlines, approvals, or execution state.') + '"',false) +
        '<a href="' + esc(decisionManageUrl) + '">Calibration details ↗</a></div></article>';
    }

    if (economics || economicsUsage.available || economicsQuota.available) {
      const knownMicros = Number(economicsUsage.known_cost_micros || 0);
      const knownCost = '$' + (knownMicros / 1000000).toFixed(knownMicros > 0 && knownMicros < 10000 ? 4 : 2);
      const unknown = Number(economicsUsage.unknown_cost_requests || 0);
      const quotaState = String(economicsQuota.state || 'unavailable').replaceAll('_',' ');
      const remaining = economicsQuota.unlimited ? 'unlimited' : Number(economicsQuota.remaining || 0).toLocaleString() + ' tokens remaining';
      html += '<article class="chat-agent-brief-card"><small>Cost & resource economics · 30-day ledger estimate</small><strong>' +
        esc(economics?.title || 'AI resource economics') + '</strong>' +
        '<p>' + esc(knownCost) + ' estimated AI cost from recorded usage' + (unknown ? ' + ' + unknown + ' unknown-priced request(s)' : '') + '</p>' +
        '<p><small>' + esc(quotaState) + ' · ' + esc(remaining) + ' · ' + Number(economicsCounts.planning_adjusted || 0) + ' autonomous goal(s) economically adjusted</small></p>' +
        '<div class="chat-agent-brief-actions">' +
        actionButton('Review economics',
          ' data-agent-brief-prompt="' + esc('Review my AI cost and resource economics. Separate ledger-estimated cost from unknown pricing, explain token pressure and any autonomous planning adjustments, and do not change commitments, executors, deadlines, packages, or token balances.') + '"',false) +
        '</div></article>';
    }

    if (replanning && replanningHealth !== 'unavailable') {
      const health = replanningHealth.replaceAll('_',' ');
      const action = String(replanning.recommended_action || 'keep_plan').replaceAll('_',' ');
      html += '<article class="chat-agent-brief-card"><small>Portfolio replanning · ' +
        esc(health) + '</small><strong>' +
        esc(replanning.title || ('Goal #' + Number(replanning.goal_id || 0))) + '</strong>' +
        '<p>' + esc(action) + ' · recovery score ' + Number(replanning.recovery_score || 0).toFixed(2) + '</p>' +
        '<p><small>' + Number(replanningCounts.deadline_threats || 0) + ' deadline threat(s) · ' +
        Number(replanningCounts.capacity_loss || 0) + ' capacity loss · ' +
        Number(replanningCounts.changes || 0) + ' rank change(s)</small></p>' +
        '<div class="chat-agent-brief-actions">' +
        actionButton('Review replan',
          ' data-agent-brief-prompt="' + esc('Review my portfolio replan. Explain the plan-health issue, proposed ordering changes, capacity impact, and anything that requires my approval. Do not execute or change executors.') + '"',false) +
        '</div></article>';
    }

    if (resourceBudget) {
      const executor = String(resourceBudget.executor || 'cloud');
      const state = String(resourceBudget.reservation_state || 'planned').replaceAll('_',' ');
      const executorBudget = resourceBudgetExecutors?.[executor] || {};
      html += '<article class="chat-agent-brief-card"><small>Capacity reservation · ' +
        esc(executor) + '</small><strong>' +
        esc(resourceBudget.title || ('Goal #' + Number(resourceBudget.goal_id || 0))) + '</strong>' +
        '<p>' + esc(state) + ' · reservation score ' + Number(resourceBudget.reservation_score || 0).toFixed(2) + '</p>' +
        '<p><small>' + Number(resourceBudgetCounts.active || 0) + ' active · ' +
        Number(resourceBudgetCounts.planned || 0) + ' planned · ' +
        Number(executorBudget.capacity_free || 0) + ' current free slot(s)</small></p>' +
        '<div class="chat-agent-brief-actions">' +
        actionButton('Review capacity plan',
          ' data-agent-brief-prompt="' + esc('Review my resource budget and capacity reservations. Explain what capacity is protected, why, and what remains available without changing or executing anything.') + '"',false) +
        '</div></article>';
    }

    if (optimization) {
      const strategy = optimizationStrategy.replaceAll('_',' ') || 'balanced';
      html += '<article class="chat-agent-brief-card"><small>Strategic optimization · ' +
        esc(strategy) + '</small><strong>' +
        esc(optimization.title || ('Goal #' + Number(optimization.goal_id || 0))) + '</strong>' +
        '<p>#' + Number(optimization.rank || 0) + ' optimized sequence · priority ' +
        Number(optimization.priority || 0) + '/100</p>' +
        '<p><small>' + Number(optimizationCounts.strategies || 0) + ' strategies compared · ' +
        Number(optimizationCounts.projected_deadline_risk || 0) + ' projected deadline risk</small></p>' +
        '<div class="chat-agent-brief-actions">' +
        actionButton('Compare strategies',
          ' data-agent-brief-prompt="' + esc('Compare my portfolio optimization strategies and explain why ' + strategy + ' is currently recommended without changing or executing anything.') + '"',false) +
        '</div></article>';
    }

    if (forecast) {
      const risk = String(forecast.risk || 'on_track').replaceAll('_',' ');
      const confidence = String(forecast.confidence?.label || 'low');
      html += '<article class="chat-agent-brief-card"><small>Portfolio forecast · ' +
        esc(forecast.executor || 'cloud') + '</small><strong>' +
        esc(forecast.title || ('Goal #' + Number(forecast.goal_id || 0))) + '</strong>' +
        '<p>' + esc(risk) + ' · ' + esc(confidence) + ' confidence</p>' +
        '<p><small>Likely completion ' + esc(forecast.likely_completion_at || 'unknown') +
        (Number(forecastCounts.conflicts || 0) ? ' · ' + Number(forecastCounts.conflicts || 0) + ' projected conflict(s)' : '') +
        '</small></p></article>';
    }

    if (portfolio) {
      const action = String(portfolio.coordination_action || 'observe').replaceAll('_',' ');
      const hold = String(portfolio.hold_reason || '').replaceAll('_',' ');
      const executor = String(portfolio.executor || 'cloud');
      const free = Number(portfolioCapacity.executors?.[executor]?.free || 0);
      html += '<article class="chat-agent-brief-card"><small>Portfolio coordination · ' +
        esc(executor) + '</small><strong>' +
        esc(portfolio.title || ('Goal #' + Number(portfolio.goal_id || 0))) + '</strong>' +
        '<p>' + Number(portfolio.score_percent || 0) + '/100 coordination score · ' +
        esc(action) + (hold ? ' · held: ' + esc(hold) : '') + '</p>' +
        '<p><small>' + free + ' worker slot' + (free === 1 ? '' : 's') + ' currently free</small></p>' +
        ((portfolio.requires_user || hold === 'semantic overlap') ? '<div class="chat-agent-brief-actions">' +
          actionButton('Review portfolio',
            ' data-agent-brief-prompt="' + esc('Review autonomous goal #' + Number(portfolio.goal_id || 0) + ' in my portfolio, including capacity, overlap, dependencies, and the safest next action.') + '"',true) +
          '</div>' : '') +
        '</article>';
    }

    if (autonomy) {
      const mode = String(autonomy.execution_mode || 'manual');
      const state = String(autonomy.execution_state || 'unknown').replaceAll('_',' ');
      const recommendation = autonomy.recommendation || {};
      html += '<article class="chat-agent-brief-card"><small>Long-horizon goal · ' +
        esc(mode) + '</small><strong>' +
        esc(autonomy.title || ('Goal #' + Number(autonomy.goal_id || 0))) + '</strong>' +
        '<p>' + esc(state) + ' · ' + Number(autonomy.progress_percent || 0) + '% verified</p>' +
        '<p><small>' + esc(String(recommendation.action || 'observe').replaceAll('_',' ')) + '</small></p>' +
        (recommendation.requires_user ? '<div class="chat-agent-brief-actions">' +
          actionButton('Review goal',
            ' data-agent-brief-prompt="' + esc('Review goal #' + Number(autonomy.goal_id || 0) + ' and tell me what is blocking autonomous progress.') + '"',true) +
          '</div>' : '') +
        '</article>';
    }

    if (supervision) {
      const severity = String(supervision.severity || 'info');
      const health = String(supervision.health_state || 'open').replaceAll('_',' ');
      html += '<article class="chat-agent-brief-card"><small>Autonomous supervision · ' +
        esc(severity) + '</small><strong>' +
        esc(supervision.title || 'Open work needs review') + '</strong>' +
        (supervision.reason ? '<p>' + esc(supervision.reason) + '</p>' : '') +
        '<p><small>' + esc(health) +
        (supervision.supervisor_action ? ' · ' + esc(String(supervision.supervisor_action).replaceAll('_',' ')) : '') +
        '</small></p>' +
        (supervision.requires_user ? '<div class="chat-agent-brief-actions">' +
          actionButton(supervision.requires_approval ? 'Review approval' : 'Review with Agent',
            ' data-agent-brief-prompt="' + esc('Review supervised work ' + String(supervision.continuity_ref || '') + ' and tell me the safest next step.') + '"',true) +
          '</div>' : '') +
        '</article>';
    }

    if (Number(awayFollowthrough.count || 0) > 0) {
      html += '<article class="chat-agent-brief-card"><small>While you were away</small><strong>' +
        esc(awayFollowthrough.summary || 'Open work changed while you were away.') + '</strong>' +
        '<p>' + Number(awayFollowthrough.count || 0) + ' meaningful continuity change' +
        (Number(awayFollowthrough.count || 0) === 1 ? '' : 's') + ' detected.</p>' +
        '</article>';
    }

    if (followthrough) {
      const source = String(followthrough.source_surface || 'chat').replaceAll('_',' ');
      const target = String(followthrough.target_surface || 'chat').replaceAll('_',' ');
      const state = String(followthrough.continuity_state || '').replaceAll('_',' ');
      const turn = String(followthrough.turn_type || '').replaceAll('_',' ');
      html += '<article class="chat-agent-brief-card"><small>Follow-through · ' +
        esc(state || 'open') + '</small><strong>' +
        esc(followthrough.title || 'Open work') + '</strong>' +
        (followthrough.body ? '<p>' + esc(followthrough.body) + '</p>' : '') +
        '<p><small>' + esc(source) + ' → ' + esc(target) +
        (turn ? ' · ' + esc(turn) : '') + '</small></p>' +
        '<div class="chat-agent-brief-actions">' +
        (followthrough.target_url ? '<a href="' + esc(followthrough.target_url) + '">' + esc(followthrough.action_label || 'Open') + '</a>' : '') +
        '</div></article>';
    }

    if (suggestion) {
      html += '<article class="chat-agent-brief-card"><small>Suggested next action</small><strong>' +
        esc(suggestion.title || 'Next action') + '</strong>' +
        (suggestion.reason ? '<p>' + esc(suggestion.reason) + '</p>' : '');
      if (suggestion.prompt) {
        html += '<div class="chat-agent-brief-actions">' +
          actionButton('Ask Agent',' data-agent-brief-prompt="' + esc(suggestion.prompt) + '"',true) +
          '</div>';
      }
      html += '</article>';
    }

    if (work) {
      html += '<article class="chat-agent-brief-card"><small>Current work · ' + esc(work.lane || '') +
        '</small><strong>' + esc(work.title || 'Agent work') + '</strong>' +
        (work.detail ? '<p>' + esc(work.detail) + '</p>' : '') +
        '<div class="chat-agent-brief-actions"><a href="/agent-workflows.php">Open work</a></div></article>';
    }

    if (calendar) {
      const preparePrompt = 'Help me prepare for this upcoming calendar item: ' + String(calendar.title || 'meeting');
      html += '<article class="chat-agent-brief-card"><small>Next scheduled</small><strong>' +
        esc(calendar.title || 'Calendar item') + '</strong>' +
        (calendar.start_at_utc ? '<p>' + esc(calendar.start_at_utc) + '</p>' : '') +
        '<div class="chat-agent-brief-actions"><a href="/calendar.php">Open calendar</a>' +
        actionButton('Prepare',' data-agent-brief-prompt="' + esc(preparePrompt) + '"',false) +
        '</div></article>';
    }

    html += '<div class="chat-agent-brief-counts">' +
      '<span><strong>' + Number(counts.approvals || 0) + '</strong><small>Approvals</small></span>' +
      '<span><strong>' + Number(counts.blocked || 0) + '</strong><small>Blocked</small></span>' +
      '<span><strong>' + Number(counts.failed || 0) + '</strong><small>Failed</small></span>' +
      '<span><strong>' + Number(counts.unread || 0) + '</strong><small>Unread</small></span>' +
      (Number(supervisionCounts.critical || 0) + Number(supervisionCounts.high || 0) > 0
        ? '<span><strong>' + (Number(supervisionCounts.critical || 0) + Number(supervisionCounts.high || 0)) + '</strong><small>Supervision</small></span>'
        : '') +
      (Number(autonomyCounts.autonomous || 0) > 0
        ? '<span><strong>' + Number(autonomyCounts.autonomous || 0) + '</strong><small>Autonomous goals</small></span>'
        : '') +
      (Number(portfolioCounts.held || 0) > 0
        ? '<span><strong>' + Number(portfolioCounts.held || 0) + '</strong><small>Portfolio holds</small></span>'
        : '') +
      '</div>';
    return html;
  }

  function renderBrief(brief) {
    renderStatus(brief || {});
    content.setAttribute('aria-busy','false');
    content.innerHTML = briefMarkup(brief || {});
  }

  function briefErrorMessage(error) {
    const raw = String(error && error.message || '').trim();
    if (/account_changed/i.test(raw)) return 'Your session changed. Reload Chat to see your current brief.';
    if (/presentation_schema_not_ready/i.test(raw)) {
      return 'Agent status needs the latest VP3 database upgrade. Apply the database upgrade, then retry.';
    }
    if (/database_unavailable/i.test(raw)) {
      return 'Agent status cannot reach its database right now. Retry in a moment.';
    }
    if (/forbidden|login_required/i.test(raw)) {
      return 'Agent status is not available for this signed-in account.';
    }
    if (/timed out/i.test(raw)) {
      return 'Agent status took too long to respond. Retry the request.';
    }
    return 'Agent status is temporarily unavailable. Retry in a moment.';
  }

  function renderBriefError(error, retry = true) {
    if (statusDot) statusDot.classList.remove('active');
    if (button) {
      button.dataset.active='0';
      button.setAttribute('aria-label','Agent · status unavailable');
    }
    updateHubLauncher();
    if (badge) {
      badge.hidden = true;
      badge.textContent = '';
    }
    content.setAttribute('aria-busy','false');
    const message = briefErrorMessage(error);
    content.innerHTML =
      '<div class="chat-agent-brief-status"><span><i class="chat-agent-brief-dot"></i>Agent</span><small>Unavailable</small></div>' +
      '<article class="chat-agent-brief-card" role="status"><small>Status</small><strong>Agent Brief could not load.</strong>' +
      '<p>' + esc(message) + '</p>' + (retry ? '<div class="chat-agent-brief-actions">' +
      '<button type="button" class="primary" data-agent-brief-retry>Retry</button></div>' : '') + '</article>';
  }

  function stopUpdates() {
    pageController.abort();
    closeInitiativeDebug();
    readController?.abort();
    initiativeController?.abort();
    window.clearInterval(timer);
    window.clearInterval(profileAttentionTimer);
    window.clearTimeout(initiativeTimer);
    observer.disconnect();
  }

  function clearPrivatePresentation() {
    arcDialog?.close();
    state = null;
    clearLiveContext();
    activeVoiceThrough = 0;
    content.replaceChildren();
    thread.querySelectorAll('[data-homeserver-presence-id]').forEach(node => node.remove());
    renderStatus({active:false});
    try { window.STONEFELLOW_NOTIFICATION_CENTER?.cancelSpeech?.(); } catch (_error) {}
  }

  function invalidateAccount(error) {
    if (accountError) return;
    accountError = error;
    stopUpdates();
    clearPrivatePresentation();
    popup.querySelector('footer')?.setAttribute('inert','');
    window.dispatchEvent(new Event('stonefellow:chat-context-changing'));
    renderBriefError(error, false);
  }

  function renderHomeServerPresence(candidate) {
    if (!candidate || !candidate.id || !thread) return;
    const id = Number(candidate.id || 0);
    if (id < 1) return;
    const key = 'vp3:homeserver-presence-presented';
    let previous = 0;
    try { previous = Number(sessionStorage.getItem(key) || 0); } catch (_error) {}
    if (id <= previous || thread.querySelector('[data-homeserver-presence-id="' + id + '"]')) return;
    const message = String(candidate.body || candidate.title || '').trim();
    if (!message) return;
    const node = document.createElement('div');
    node.className = 'message assistant homeserver-presence-update';
    node.dataset.homeserverPresenceId = String(id);
    node.dataset.homeserverPresencePriority = String(candidate.priority || 'status');
    node.innerHTML = '<div class="message-avatar" aria-hidden="true">✦</div>' +
      '<div class="message-body"><div class="message-role">Agent</div><div class="message-text"></div>' +
      '<div class="message-sources"><span class="message-source">HomeServer · ' +
      esc(String(candidate.priority || 'status')) + '</span></div></div>';
    const text = node.querySelector('.message-text');
    if (text) text.textContent = message;
    const welcome = document.getElementById('chatWelcome');
    if (welcome && welcome.parentNode === thread) thread.insertBefore(node,welcome);
    else thread.appendChild(node);
    try { sessionStorage.setItem(key,String(id)); } catch (_error) {}
    thread.scrollTop = thread.scrollHeight;
  }

  async function maybeSpeak(candidate) {
    const signal = pageController.signal;
    if (signal.aborted || document.hidden || activeVoiceThrough || !candidate || !candidate.through_id || !candidate.message) return false;
    const through = Number(candidate.through_id || 0);
    if (through < 1) return false;

    if (through <= Math.max(lastVoiceThrough, suppressedVoiceThrough)) {
      try {
        await post(through <= suppressedVoiceThrough ? 'voice_suppressed' : 'voice_delivered',{through_id:through});
        return true;
      } catch (_error) {
        return false;
      }
    }

    const center = window.STONEFELLOW_NOTIFICATION_CENTER;
    if (!center || typeof center.announceWhen !== 'function') return false;

    let spoken = false;
    activeVoiceThrough = through;
    try {
      const canSpeak = () => !signal.aborted && requireCurrentConfiguration() && !document.hidden
        && activeVoiceThrough === through && !window.VP3LiveContext?.voiceDeferral?.()?.defer;
      spoken = (await Promise.resolve(center.announceWhen(String(candidate.message),canSpeak))) === true;
    } catch (_error) {
      spoken = false;
    }
    if (signal.aborted) return false;
    if (!spoken) {
      if (activeVoiceThrough === through) activeVoiceThrough = 0;
      return false;
    }

    lastVoiceThrough = through;
    if (activeVoiceThrough === through) activeVoiceThrough = 0;
    try {
      await post('voice_delivered',{through_id:through});
      return true;
    } catch (_error) {
      return false;
    }
  }

  async function maybeSpeakNotice(action, identity, conversationId, browserOnly = false) {
    if (noticeVoiceBusy || activeVoiceThrough || conversationId === null) return;
    const center = window.STONEFELLOW_NOTIFICATION_CENTER;
    if (typeof center?.announceWhen !== 'function') return;
    if (browserOnly && (!window.speechSynthesis || !window.SpeechSynthesisUtterance)) return;
    const epoch = noticeVoiceEpoch;
    const signal = pageController.signal;
    const chat = window.STONEFELLOW_CHAT_CONTINUITY_V87 || window.STONEFELLOW_CHAT_CONTINUITY;
    const canSpeak = () => noticeVoiceEnabled && epoch === noticeVoiceEpoch && !signal.aborted && !document.hidden
      && document.hasFocus() && !participantContext() && configurationMatches()
      && liveConversation() === conversationId && !input?.value.trim() && !window.VP3LiveContext?.voiceDeferral?.()?.defer;
    const idle = () => canSpeak() && !chat?.isBusy?.() && !chat?.pendingVoiceSubmit?.()
      && !window.VP3ConversationControls?.isReplyCapturePending?.()
      && !['thinking','processing','speaking','listening'].includes(runtimeState());
    if (!idle()) return;
    noticeVoiceBusy = true;
    try {
      const result = await post(action,{conversation_id:conversationId,...identity},signal);
      const claim = result?.claim;
      if (!claim || Object.entries(identity).some(([key,value]) => claim[key] !== value) || !canSpeak()) return;
      const message = String(claim.message || '');
      if (message) await center.announceWhen(message,canSpeak,{signal,readyToSpeak:idle,autoReply:false,browserOnly});
    } catch (_error) {
      // The durable notice remains available if the voice attempt is interrupted.
    } finally { noticeVoiceBusy = false; }
  }

  function advanceNoticeVoice(credits, github, conversationId) {
    const notices = Array.isArray(credits) ? credits.filter(notice => Number.isSafeInteger(notice?.notification_id)
      && notice.notification_id > 0) : [];
    const ids = notices.map(notice => notice.notification_id).join(',');
    if (ids !== creditNoticeIds) {
      creditNoticeIds = ids;
      void Promise.resolve(window.STONEFELLOW_NOTIFICATION_CENTER?.refresh?.()).catch(()=>{});
    }
    const credit = notices.find(notice => notice.voice_pending === true);
    if (credit && window.speechSynthesis && window.SpeechSynthesisUtterance) {
      void maybeSpeakNotice('credit_voice_claim',{notification_id:credit.notification_id},conversationId,true);
    } else if (Number.isSafeInteger(github?.generation) && github.generation > 0
      && Number.isSafeInteger(github?.through_id) && github.through_id > 0) {
      void maybeSpeakNotice('github_voice_claim',{generation:github.generation,through_id:github.through_id},conversationId);
    }
  }

  async function refresh(force = false) {
    if (window.VP3PageLeavingV1?.()) return;
    const signal = pageController.signal;
    if (navigator.onLine === false || participantContext() || signal.aborted || !requireCurrentConfiguration() || busy || (document.hidden && !force)) return;
    busy = true;
    const includeWorkingAttention = !popup.hidden && !document.hidden;
    const requestedBriefEpoch = briefEpoch;
    const requestedView = workingAttentionView;
    const requestedLiveView = liveView;
    const conversationId = liveConversation();
    const liveRequestIsCurrent = () => conversationId !== null && conversationId === liveConversation()
      && requestedLiveView === liveView;
    content.setAttribute('aria-busy','true');
    try {
      const next = await getState(includeWorkingAttention, conversationId);
      if (signal.aborted || document.hidden || participantContext() || requestedBriefEpoch !== briefEpoch) return;
      state = next;
      if (state.brief && (!includeWorkingAttention || requestedView !== workingAttentionView)) {
        delete state.brief.working_attention;
        delete state.brief.greeting_preview;
      }
      if (liveRequestIsCurrent()) {
        if (cfg.initiativeRuntime === true) {
          const runtime = state.live_context?.initiative?.runtime;
          if (initiativeHealth(runtime,conversationId)) {
            rememberInitiativeRevision(initiativePumpHealth,runtime);
            if (runtime.state !== 'starting') initiativeHealthError = '';
          } else initiativeHealthError = runtime ? 'The Agent returned status that does not match this Chat.'
            : 'The Agent did not return its status for this Chat.';
        }
        renderLiveContext(state.live_context || {state:'unavailable'},state.brief?.agent_name);
      }
      else {
        delete state.live_context;
        if (initiativeNewChat()) renderLiveContext({state:'new_chat'},state.brief?.agent_name);
      }
      renderBrief(state.brief || {});
      renderHomeServerPresence(state.homeserver_presence || null);
      refreshProfileAttention();
      void maybeSpeak(state.voice_candidate || null);
      if (liveRequestIsCurrent()) advanceNoticeVoice(state.credit_notices,state.github_voice,conversationId);
      advanceInitiativeVoice();
    } catch (error) {
      if (!signal.aborted && error?.name !== 'AbortError' && !participantContext() && requestedBriefEpoch === briefEpoch) {
        renderBriefError(error);
        if (liveRequestIsCurrent()) {
          const health = initiativeHealth();
          if (!health) initiativeHealthError = 'The Agent’s first status check could not be completed.';
          renderLiveContext({state:'unavailable',initiative:{...liveState?.initiative,
            runtime:health && {...health,active_jobs:[]}}});
        }
      }
    } finally {
      if (signal === pageController.signal) {
        content.setAttribute('aria-busy','false');
        busy = false;
        // An open or return to the tab can overtake an in-flight background read.
        if (!signal.aborted && !document.hidden && (
          (!popup.hidden && requestedView !== workingAttentionView) ||
          (requestedLiveView !== liveView && liveConversation() !== null)
        )) void refresh();
        else if (!signal.aborted && liveRequestIsCurrent()) void advanceInitiative();
      }
    }
  }

  function schedule() {
    if (timer) window.clearInterval(timer);
    const seconds = Math.max(15, Number((state && state.poll_seconds) || cfg.pollSeconds || 30));
    timer = window.setInterval(refresh, seconds * 1000);
    if (profileAttentionTimer) window.clearInterval(profileAttentionTimer);
    profileAttentionTimer = window.setInterval(refreshProfileAttention, 5000);
    scheduleInitiativeCheck();
  }

  function resumeInitiativeConnection(reconnecting = false) {
    if (pageController.signal.aborted || navigator.onLine === false) return;
    if (reconnecting) initiativeLastTick = 0;
    if (!document.hidden) {
      showAwaitingInitiativeHealth();
      if (reconnecting && liveConversation() !== null) {
        void Promise.resolve(window.StonefellowAgentActivity?.refreshCoreContext?.()).catch(() => {});
      }
      void refresh();
    }
    void advanceInitiative();
  }

  button?.addEventListener('click', event => {
    event.preventDefault();
    if (window.VP3AgentActivityHub?.open) { openBrief(); return; }
    if (popup.hidden) openPopup(); else closePopup();
  });
  const close = popup.querySelector('[data-agent-brief-close]');
  if (close) close.addEventListener('click',closePopup);
  const brain = popup.querySelector('[data-agent-brief-brain]');
  if (brain) brain.addEventListener('click',openBrain);
  const history = popup.querySelector('[data-agent-brief-history]');
  if (history) history.addEventListener('click',openHistory);
  const notifications = popup.querySelector('[data-agent-brief-notifications]');
  if (notifications) notifications.addEventListener('click',openNotifications);

  popup.addEventListener('click', event => {
    if (!pageController.signal.aborted || !event.target.closest('footer')) return;
    event.preventDefault();
    event.stopImmediatePropagation();
  }, true);
  popup.addEventListener('click', event => {
    if (event.target.closest('[data-preserve-chat-draft]')) {
      closePopup();
      return;
    }
    const retry = event.target.closest('[data-agent-brief-retry]');
    if (retry) {
      retry.disabled = true;
      void refresh(true).finally(() => { retry.disabled = false; });
      return;
    }
    const prompt = event.target.closest('[data-agent-brief-prompt]');
    if (prompt) runPrompt(prompt.dataset.agentBriefPrompt || '');
  });

  document.addEventListener('click', event => {
    if (popup.hidden || popup.contains(event.target) || button?.contains(event.target)) return;
    closePopup();
  });
  document.addEventListener('keydown', event => {
    if (initiativeDebug?.panel.querySelector('dialog.ddt[open]'))return;
    if (event.key === 'Escape') {
      closePopup();
      closeInitiativeDebug(true);
    } else initiativeDebugShortcut(event);
  });

  form.addEventListener('submit', () => {
    window.setTimeout(() => post('interaction').catch(() => {}),0);
  }, true);

  window.addEventListener('stonefellow:chat-voice', event => {
    if (String(event.detail && event.detail.type || '') === 'TRANSCRIPT_SUBMIT') {
      void post('interaction').catch(() => {});
    }
  });
  window.addEventListener('vp3:voice-diagnostics-changed',updateInitiativeDebug);
  window.addEventListener('vp3:proactive-voice-queue-changed',updateInitiativeDebug);
  window.addEventListener('vp3:chat-canvas-status-changed',updateInitiativeDebug);
  window.addEventListener('vp3:chat-connection-diagnostics-changed',updateInitiativeDebug);
  window.addEventListener('vp3:gmail-digest-render-changed',updateInitiativeDebug);
  window.addEventListener('vp3:eyes-diagnostics-changed',updateInitiativeDebug);
  window.addEventListener('vp3:motion-diagnostics-changed',updateInitiativeDebug);

  window.addEventListener('stonefellow:agent-stop', () => {
    noticeVoiceEpoch++;
    const center = window.STONEFELLOW_NOTIFICATION_CENTER;
    try { center?.cancelSpeech?.(); } catch (_error) {}
    const through = Math.max(0, Number(activeVoiceThrough || 0));
    if (through < 1) return;
    suppressedVoiceThrough = Math.max(suppressedVoiceThrough, through);
    lastVoiceThrough = Math.max(lastVoiceThrough, through);
    activeVoiceThrough = 0;
    void post('voice_suppressed',{through_id:through}).catch(() => {});
  });

  document.addEventListener('visibilitychange', () => {
    // Tab visibility is not an identity change. Keep the existing diagnostic
    // timer, open detail dialog and replay position. Browsers can throttle
    // timers, so catch up once on return without overlapping a pending read.
    const debug=initiativeDebug;
    reconcileInitiativeDebug();
    if (!document.hidden) {
      resumeInitiativeConnection();
      if (debug && initiativeDebug===debug) {
        updateInitiativeDebug();
        void refreshInitiativeDebug(debug,true);
      }
    } else {
      clearWorkingAttention();
      clearLiveContext({keepInitiative:true});
    }
  });
  if (liveHost) {
    window.addEventListener('vp3:agent-orb-ready',updateOrbInitiativeStatus);
    window.addEventListener('vp3:participant-task-context',updateOrbInitiativeStatus);
    window.addEventListener('vp3:agent-core-context',acceptCoreContext);
    window.addEventListener('vp3:agent-core-context-error',acceptCoreContextError);
    const acceptedCoreContext = window.StonefellowAgentActivity?.coreContext?.();
    if (acceptedCoreContext) acceptCoreContext({detail:acceptedCoreContext});
    window.addEventListener('stonefellow:chat-context-changing', () => {
      // A mounted settings panel belongs to its original Chat context. A
      // late refresh of that conversation cannot restore its old controls.
      initiativeSettingsContext++;
      clearLiveContext();
    });
    window.addEventListener('vp3:chat-context-ready', () => {
      reconcileInitiativeDebug();
      clearLiveContext();
      showAwaitingInitiativeHealth();
      if (liveConversation() !== null || initiativeNewChat()) void refresh();
    });
    window.addEventListener('vp3:chat-canvas-view-changed', () => {
      reconcileInitiativeDebug();
      clearLiveContext();
      showAwaitingInitiativeHealth();
      if (liveConversation() !== null || initiativeNewChat()) void refresh();
    });
    window.addEventListener('vp3:initiative-setting-changed', () => void refresh());
    window.addEventListener('stonefellow:knowledge-scope', () => {
      if (liveState && liveConversation() !== null) renderLiveContext(liveState);
    });
    window.addEventListener('storage', event => {
      if (event.key === liveMemoryPrefix + 'dismissed' && liveState && liveConversation() !== null) {
        renderLiveContext(liveState);
      }
    });
    document.addEventListener('stonefellow:chat-turn', event => {
      if (event.detail?.state === 'pending' && liveConversation() !== null) clearLiveContext({keepInitiative:true});
    });
  }
  window.addEventListener('stonefellow:chat-context-changing', event => {
    arcDialog?.close();
    noticeVoiceEpoch++;
    if (initiativeDebug?.starting && event.detail?.initialRestore===true && initiativeDebugConversation()===0) return;
    closeInitiativeDebug();
    previousPoseAttempt=null;
  });
  window.addEventListener('stonefellow:agent-voice', event => {
    noticeVoiceEnabled = event.detail?.enabled !== false;
    if (!noticeVoiceEnabled) noticeVoiceEpoch++;
    else void refresh();
  });
  window.addEventListener('focus', () => resumeInitiativeConnection());
  window.addEventListener('offline', () => {
    initiativeController?.abort();
    readController?.abort();
    if (initiativeDebug) {
      initiativeDebug.readFailed = true;
      initiativeDebug.request?.abort();
      initiativeDebug.checkpointRequest?.abort();
      updateInitiativeDebug();
    }
  });
  window.addEventListener('online', () => {
    resumeInitiativeConnection(true);
    if (initiativeDebug) void refreshInitiativeDebug(initiativeDebug);
  });

  const observer = new MutationObserver(records => {
    if (records.some(record => record.target === document.body)) {
      if (button) button.dataset.runtimeState = runtimeState();
      if (state && state.brief) renderStatus(state.brief);
    }
  });
  window.addEventListener('pagehide', () => {
    closePopup();
    stopUpdates();
    if (!accountError) clearPrivatePresentation();
  });
  window.addEventListener('pageshow', event => {
    if (!event.persisted || accountError) return;
    pageController = new AbortController();
    busy = false;
    initiativeLastTick = 0;
    startUpdates();
  });

  function startUpdates() {
    if (!pageBinding) {
      invalidateAccount(new Error('account_changed'));
      return;
    }
    observer.observe(document.body,{attributes:true,attributeFilter:['data-stonefellow-agent-state']});
    showAwaitingInitiativeHealth();
    schedule();
    void refresh();
  }

  window.VP3_COGNITIVE_PRESENTATION = {
    refresh:refresh,openBrief,openDetails:openPopup,closeBrief:closePopup,openDiagnostics,mountInitiativeSettings,
    allowsMusicOffer:() => initiativeMayAdvance() && initiativeHealth()?.enabled === true,
    followUpReference(conversationId,{explicitOnly=false}={}) {
      const key = String(liveState?.attention?.key || '');
      if (pageController.signal.aborted || !liveHost || liveHost.hidden || liveConversation() !== conversationId
        || !/^[a-f0-9]{64}$/.test(key)) return null;
      const messages = thread.querySelectorAll('.message');
      const latestMessage = messages[messages.length - 1];
      return explicitlySelectedReference === key || (!explicitOnly && liveHost.contains(latestMessage)) ? key : null;
    }
  };
  function participantChanged() {
    briefEpoch++;
    closePopup();
    reconcileInitiativeDebug();
    readController?.abort();
    if (participantContext()) clearPrivatePresentation();
    else void refresh();
  }
  window.addEventListener('vp3:participant-selection-changed',participantChanged);
  window.addEventListener('vp3:participant-task-context',event => { participantActor = Number(event.detail?.participant_id) || 0; participantChanged(); });
  window.addEventListener('vp3:agent-activity-ready',updateHubLauncher);
  updateHubLauncher();
  startUpdates();
})();
