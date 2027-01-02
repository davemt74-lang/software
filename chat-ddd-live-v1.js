// Read-only DDD visualization. The presentation controller owns identity,
// polling, lease expiry and exports. Nothing here starts specialist work.
const bundled=import.meta.dddAssets;
const baseURL=new URL(bundled?.base || import.meta.url,document.baseURI);
const asset = name => {
  const url = new URL(name, baseURL);
  url.search = baseURL.search;
  return url.href;
};
const [{icons:glyphs}] = bundled ? [bundled] : await Promise.all([
  import(asset('chat-ddd-icons-v1.js')).catch(()=>({icons:{}})),
  new Promise((resolve, reject) => {
    const sheet = document.createElement('link');
    sheet.rel = 'stylesheet';
    sheet.href = asset('chat-ddd-live-v1.css');
    sheet.onload = resolve;
    sheet.onerror = () => {sheet.remove();reject(new Error('ddd_styles'));};
    document.head.append(sheet);
  })
]);
const portrait = asset('assets/ddd-agent-v1.webp');
const icon = name => '<svg class="ddd-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" ' +
  'stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' +
  (glyphs[name] || glyphs.Activity || '<circle cx="12" cy="12" r="9"/><path d="M6 12h12"/>') + '</svg>';
const control = (key, symbol, label, text = '') => '<button type="button" data-do="' + key +
  '" aria-label="' + label + '" title="' + label + '">' + icon(symbol) + text + '</button>';
const el = (tag, cls, text) => {
  const node = document.createElement(tag);
  node.className = cls;
  if (text !== undefined) node.textContent = text;
  return node;
};
const clean = (value, max = 140) => typeof value === 'string' ?
  value.replace(/[\u0000-\u001f\u007f]/g,' ').trim().slice(0,max) : '';
const nice = value => clean(value).replaceAll('_',' ').replace(/^\w/, c => c.toUpperCase());
const stamp = at => new Date(at).toTimeString().slice(0,8);
const date = value => typeof value === 'string' ? Date.parse(value) || 0 : 0;
const ms = n => Number.isFinite(n) && n >= 0 ? Math.round(n) + ' ms' : '—';
const clamp = (n, min, max) => Math.max(min, Math.min(max, n));
const blue = '#0867fb', violet = '#8640f9', teal = '#009f9f', amber = '#ee7906', red = '#d03942';
const catalog = {
  brainstorm:['Zap','#8042ff','Brainstorm'], production:['Settings','#00a8ae','Production'],
  tasks:['List',blue], planning:['Calendar','#fb7c0b','Planning'], research:['Search',violet],
  education:['GraduationCap','#00b964'], media:['Play','#d831bb','Media'], gmail:['Mail','#f54c4c'],
  curiosity:['Lightbulb','#bc30a3'], profile:['UserRound','#1583aa'], github:['GitBranch','#42559a'],
  coding:['CodeXml','#23735f'], 'app-suggestions':['Lightbulb','#7b62db','App ideas'],
  transcripts:['FileText','#6d56db'], video:['Camera','#a94883','Video'], 'image-generator':['Image','#ce4548','Images'],
  annotation:['BookOpen','#9f41cb'], canvas:['Layers',violet], mission:['Target','#4d59ca'],
  'connected-sites':['Globe','#0c999a','Sites'], advertising:['Megaphone','#a86137','Advertising'],
  marketing:['Megaphone','#cf4752'], hardware:['Cpu','#126ba5','Hardware'], commerce:['Store','#bf7907'],
  eyes:['Eye','#138970'], location:['MapPin','#2f95bc'], operator:['Phone','#188fb1'],
  development:['Wrench','#6159a1','Development'], ob1:['Brain','#1376c2']
};
const firstRow = Object.keys(catalog).slice(0,8);
const channels = {
  assessment:['Assessment','ClipboardList',blue], canvas:['Chat Canvas','Layers',violet],
  delivery:['Chat delivery','Send',teal], voice:['Voice','Mic','#137e8f'], motion:['Motion','PersonStanding','#18709e'],
  phone:['Phone','Smartphone','#088a96'], chat:['Chat','MessagesSquare',blue],
  history:['History','History',blue], network:['Connection','Radio',blue],
  diagnostics:['Diagnostics','Cpu','#286ad6'], agent:['Agent','Link','#158657']
};
const requestStates = {pending:'Pending',complete:'Completed',http_error:'HTTP error',
  aborted:'Cancelled',network_or_blocked:'Network failure'};
const requestChannels = {
  'chat.php':'chat','chat-v236.php':'chat','agent-chat-read-v1.php':'delivery',
  'phone-workspace-v1.php':'phone','agent-phone-shell-v1.php':'phone','player-library-v76.php':'media',
  'gmail-inbox-initial-v1.php':'gmail','cognitive-presentation-v510.php':'diagnostics',
  'chat-notifications-brain-v240.php':'delivery','agent-github-v1.php':'github',
  'agent-task-controls-v1.php':'tasks','agent-missions-cloud-v1.php':'mission'
};
const modeLabel = health => !health ? '—' : health.state === 'paused' ? 'Paused' :
  health.state === 'linked_elsewhere' ? 'Other Chat' : health.enabled ? 'Automated' :
    health.state === 'off' ? 'Off' : nice(health.state) || '—';

// The latest failure can belong to a completely different specialist.
// Bind the explanation to the assessment displayed in this specific frame.
function assessmentView(health,engagement,jobs,status) {
  const unavailable={label:'Unverified',detail:'No current assessment could be verified.'};
  if (status!=='Live') return {...unavailable,label:status};
  if (!health || health.assessment_read==='unavailable') return unavailable;
  const active=jobs.find(j=>j.kind==='assessment' && (!j.specialist || j.specialist==='ob1'));
  const latest=health.latest_assessment_run, last=health.last_assessment;
  const valid=n=>Number.isSafeInteger(n) && n>0;
  if (active) {
    const id=Number(/^workflow:([1-9]\d*)$/.exec(active.id)?.[1]);
    return {label:'Active',run:valid(id)?id:null,at:date(active.at),detail:'OB1 is reviewing current specialist findings.'};
  }
  const run=latest?.run_id;
  if (!valid(run)) {
    if (!valid(last?.run_id) || (latest && latest.status!=='completed')) return unavailable;
    return {label:'Completed',run:last.run_id,at:date(last.at),detail:'The last verified assessment was saved.'};
  }
  const rows=Array.isArray(engagement?.workflow_failures) ? engagement.workflow_failures.slice(0,16) : [];
  const matching=[health.failure_detail,...rows].find(f=>f?.stage==='Assessment' && f.run_id===run &&
    (!f.specialist || f.specialist==='ob1'));
  const at=date(latest.at);
  const reason=latest.reason_code || matching?.reason_code;
  const prior=valid(last?.run_id) && last.run_id!==run ?
    'Last successful assessment · Run '+last.run_id+(date(last.at)?' · '+new Date(last.at).toLocaleString():'') : '';
  if (latest.status==='failed' && reason==='assessment_sources_changed') {
    const count=new Set(rows.filter(f=>f?.specialist==='ob1' && f.stage==='Assessment' && f.status==='failed' &&
      f.reason_code===reason && valid(f.run_id)).map(f=>f.run_id)).size;
    return {run,at,label:'Inputs changed',detail:'Assessment failed. Source records changed during the review, so OB1 discarded the outdated plan. A fresh assessment is needed. No retry is scheduled for this run.',
      extra:[count>1?count+' recent reviews ended for this reason.':'',prior].filter(Boolean).join(' ')};
  }
  if (latest.status==='failed' && reason==='model_unavailable' && matching?.model_diagnostic==='provider_authentication') {
    const provider=matching.model_provider==='openai'?'OpenAI':matching.model_provider==='anthropic'?'Anthropic':'The AI provider';
    return {run,at,label:'Key rejected',detail:provider+' rejected the credential for this assessment'+
      (matching.model_http_status===401?' (HTTP 401)':'')+'. DDD shows recorded attempts and does not retest keys.',extra:prior};
  }
  const states={
    completed:['Completed','The assessment was saved.'],queued:['Queued','Waiting for a worker to start the assessment.'],
    failed:['Failed','OB1 could not complete this assessment.'],retry_scheduled:['Retry scheduled','Another attempt is scheduled.'],
    interrupted:['Expired','The worker stopped reporting before completion.'],paused:['Paused','The review is paused.'],
    cancelled:['Cancelled','The review was cancelled.']
  };
  if (!Object.hasOwn(states,latest.status)) return unavailable;
  const [label,detail]=states[latest.status];
  return {run,at,label,detail,extra:latest.status==='retry_scheduled' && date(latest.retry_at) ?
    'Next attempt · '+new Date(latest.retry_at).toLocaleString() : prior};
}

// Keep compact display facts for the selected replay frame. The server limits
// history to this account, agent, Chat and policy revision.
function workflowIssues(health,engagement,byId,options) {
  const result=[], seen=new Set();
  const history=Array.isArray(engagement?.workflow_failures)?engagement.workflow_failures.slice(0,12):[];
  for (const failure of [...history,health?.failure_detail]) {
    const run=failure?.run_id;
    if (!Number.isSafeInteger(run)||run<1||seen.has(run)) continue;
    seen.add(run);
    const id=byId.has(failure.specialist)?failure.specialist:
      failure.stage==='Assessment'&&run===health.latest_assessment_run?.run_id?'ob1':'agent';
    const name=byId.get(id)?.name || 'Initiative';
    const {facts,key,credentialRun,recovered,superseded}=options.recoveryEvidence(failure,health);
    const provider=({openai:'OpenAI',anthropic:'Anthropic'})[failure.model_provider];
    const auth=failure.model_diagnostic==='provider_authentication';
    const changed=failure.reason_code==='assessment_sources_changed';
    const pending=failure.status==='approved'&&date(failure.retry_at);
    let detail=clean(failure.reason,210) || 'The worker could not verify the result.';
    let impact='No verified result is available for this step.';
    let next='Review the specialist diagnostics before starting new work.';
    if (changed) {
      const source=facts.find(([label])=>label==='Changed source')?.[1];
      const stage=facts.find(([label])=>label==='Detected')?.[1];
      detail=source?[source,facts.find(([label])=>label==='Change')?.[1],stage].filter(Boolean).join(' · '):
        'OB1 stopped this review because the saved inputs changed.';
      impact='The outdated plan cannot assign work.';
      next='A new review must use the latest records.';
    } else if (auth) {
      detail=(typeof provider==='string'?provider:'The AI provider')+' rejected the saved credential.';
      impact='This AI request stopped. DDD shows recorded attempts and does not retest keys.';
      facts.push(...(options.cloudHistory?.(engagement?.provider_proof)||[]));
      next=key==='account'?'Check the key for this provider in My API keys.':
        key==='installation'?(options.keySettings?.installation?'Test the installation key in the provider’s model registry.':'Ask the site administrator to test the installation key.'):
          'The key source was not recorded. Check Cloud API funding before replacing a key.';
    } else if (pending) {
      next='The worker can retry after '+new Date(failure.retry_at).toLocaleString()+'.';
    } else if (failure.reason_code==='quota_exhausted') next='Check the AI allowance before resuming.';
    else if (failure.reason_code==='source_unavailable') next='Check this source’s connection and availability.';
    else if (failure.reason_code==='lease_expired') next='Check the background worker’s last successful sweep.';
    else if (failure.reason_code==='assessment_unverified') next='Inspect the assessment validation code in the full report.';
    if(failure.search_failure==='provider_refused')next='Automated search was declined. Use a configured alternate provider or review the route after cooldown.';
    if(!pending&&failure.reason_code==='source_changed')next='Recheck the changed source. Look for a linked fresh assignment.';
    if(superseded){
      detail='Run '+recovered+' superseded this assessment. '+detail;
      next=auth?'The newer assessment completed. Check the recorded route for the provider used.':
        'Compare the newer assessment with the earlier source changes.';
    }else if (recovered) {
      next='A later run completed with a verified result.';
      detail='Run '+recovered+' verified recovery. '+detail;
      impact=changed?'The earlier plan was never assigned.':'The original failure remains in history.';
    }
    if(auth&&credentialRun)next='Run '+credentialRun+' later succeeded with the same provider and key source.';
    const rows=[];
    if (clean(failure.stage)) rows.push(['Step',clean(failure.stage)]);
    if (clean(failure.phase)) rows.push(['Phase',clean(failure.phase)]);
    if (typeof provider==='string') rows.push(['AI provider',provider]);
    if (Number.isInteger(failure.model_http_status)&&failure.model_http_status>=100&&failure.model_http_status<=599)
      rows.push(['Provider response','HTTP '+failure.model_http_status]);
    if (Number.isInteger(failure.attempt)&&Number.isInteger(failure.max_attempts))
      rows.push(['Attempt',failure.attempt+' of '+failure.max_attempts]);
    if (Number.isSafeInteger(failure.action_id)&&failure.action_id>0) rows.push(['Action',String(failure.action_id)]);
    const evidence=(options.failureRows?.(failure,health)||[]).filter(([label])=>
      ['Database diagnostic','Public search','Office report rejection','Assessment rejection','AI diagnostic',
       'Evidence','Code','Retry status','Retry scheduled for','Recorded at'].includes(label));
    rows.push(...evidence);
    const cause=evidence.find(([k])=>['Database diagnostic','Public search','Office report rejection','Assessment rejection'].includes(k));
    if(cause&&!recovered)detail=cause.join(' · ')+(failure.phase?' · '+clean(failure.phase):'');
    else if(failure.phase&&!recovered)detail=clean(failure.phase)+' · '+detail;
    const state=superseded?'Superseded':recovered?'Recovered':pending?'Retry scheduled':changed?'Inputs changed':auth?'Key rejected':'Failed';
    result.push({key:'failure:'+run,type:id,run,at:date(failure.at),title:name+' · Run '+run,detail,impact,next,
      facts:rows.concat(facts),settings:recovered||credentialRun?'':key,recovered,state,level:recovered?'good':changed||pending?'waiting':'error'});
  }
  return result;
}

function workerView(health,status,previous) {
  const live=status==='Live'&&health?.enabled&&!['off','paused','linked_elsewhere','unavailable'].includes(health.state);
  const state=live?health.runner_state:'unknown';
  const last=live?date(health.runner_last_success_at):0;
  const attempted=live?date(health.runner_last_attempt_at):0;
  const warned=['failed','stale','never_seen'].includes(state);
  // A foreground tick cannot prove that the scheduled worker is back.
  const before=previous?.workerInfo;
  const marker=warned?Math.max(last,attempted,before?.marker||0):before?.marker;
  const restored=state==='fresh'&&last>0&&marker!=null&&last>marker;
  const facts=[['Last attempt',attempted?new Date(attempted).toLocaleString():'No recorded attempt'],
    ['Last success',last?new Date(last).toLocaleString():'No verified sweep']];
  if (live&&date(health.foreground_last_tick_at)) facts.push(['Open Chat check',new Date(health.foreground_last_tick_at).toLocaleString()]);
  const title=restored?'Worker recovered':state==='failed'?'Background sweep failed':state==='stale'?'Worker check-in overdue':
    state==='never_seen'?'No worker check-in':state==='fresh'&&last?'Worker healthy':'Worker unverified';
  return {type:'agent',marker,title,restored,at:attempted||last,facts,
    detail:restored?'A new server sweep succeeded after the last warning.':warned?
      'Background work may be delayed. An open Chat can still run permitted checks.':
      state==='fresh'&&last?'The last scheduled sweep succeeded.':'A current server sweep could not be verified.',
    next:warned?'Check the scheduled VP3 Cloud worker on the server. Recovery requires a successful server sweep.':'',
    warning:warned?(state==='never_seen'?'unseen':state):''};
}

// Map a verified snapshot into small presentation records. Retain neither
// response bodies, the original snapshot nor a copy of the full report.
function project(input, options, roster, previous) {
  const {signals, snapshot, health, browserCanvas:canvas, browserVoice:voice, motion,
    brief, summary, clock, stale, readFailed} = input;
  const {conversationId:cid, agentId} = options;
  const conn = input.connection?.conversationId && input.connection.conversationId !== cid ? null : input.connection;
  const now = Date.now();
  const offline = navigator.onLine === false || conn?.online === false;
  const failed = readFailed || stale || offline;
  const fresh = !!snapshot && !failed;
  const status = offline ? 'Offline' : readFailed ? 'Read failed' : stale ? 'Stale' :
    !cid ? 'Browser only' : !snapshot ? 'Connecting' : health?.state === 'unavailable' ? 'Unavailable' : 'Live';
  const engagement = snapshot?.engagement;
  const jobs = fresh && Array.isArray(health?.active_jobs) ?
    health.active_jobs.filter(j => j && Number.isSafeInteger(j.expiresAt) && j.expiresAt > clock.now) : [];
  const assessmentInfo=assessmentView(health,engagement,jobs,status);
  const lanes = roster.map(({id,name}) => {
    const s = signals.get(id);
    const expired = failed && s.state === 'working';
    const projected = engagement?.specialist_jobs?.[id];
    const job = s.workflow && jobs.find(j => j.id===s.workflow);
    const at = date(job?.at) || date(projected?.at) || date(engagement?.specialist_activity?.[id]?.at) ||
      date(engagement?.specialist_assignments?.[id]?.at);
    const prior = previous?.byId.get(id);
    const state = expired ? 'stale' : s.state;
    const label = expired ? 'Status out of date' : clean(s.label);
    const work = expired ? '' : clean(s.work || job?.step);
    const decision=fresh&&Array.isArray(engagement?.owner_review?.items)
      ?engagement.owner_review.items.find(item=>item?.role===id&&/^[a-f0-9]{12}$/.test(item.id)):null;
    const review=decision&&/^[a-z_]{2,25}$/.test(decision.route)&&/^[a-z]{2,16}$/.test(decision.priority)
      ?'Decision '+decision.id+' · '+decision.priority+' · '+decision.route.replaceAll('_',' '):'';
    const key = [state,label,work,job?.id,projected?.run_id,review].join('|');
    return {id,name,state,label,work,review,key,at,changed: prior?.key === key ? prior.changed : now,
      workflow:job?.id, progress:job && state==='working' ? s.progress ?? null : null,
      next: clean(s.details?.find(([field]) => field === 'Waiting for')?.[1] ||
        s.details?.find(([field]) => field === 'Work destination')?.[1]),
      intensity:s.intensity};
  });
  const byId = new Map(lanes.map(item => [item.id,item]));
  const active = lanes.filter(s => s.state === 'working')
    .sort((a,b) => b.changed - a.changed || b.at - a.at);
  const waiting = lanes.filter(s => s.state === 'waiting');
  const errors = lanes.filter(s => s.state === 'error');
  const focus = active[0] || waiting.find(s => s.work) || waiting[0];
  const goal = fresh && health?.enabled && brief?.autonomy_focus;
  // An expired or missing lease is not a completion. Show the last result
  // for one snapshot only when this same specialist and run finish.
  const prior = previous?.objective;
  const result = prior?.workflow && engagement?.specialist_jobs?.[prior.specialist];
  const finished = status==='Live' && health?.enabled && !active.length && !focus?.work &&
    !['off','paused','linked_elsewhere','failed','blocked'].includes(health.state) &&
    result?.state==='completed' && Number.isSafeInteger(result.run_id) &&
    prior.workflow==='workflow:'+result.run_id &&
    (prior.running || (prior.completed && previous.observed===snapshot.observed_at));
  let objective = {title: status === 'Live' ? 'No active work' : status, sub: '', progress:null};
  if (finished) {
    objective = {...prior,running:false,completed:true,progress:100,sub:byId.get(prior.specialist).name+' · Completed'};
  } else if (focus) {
    objective = {title:focus.work || focus.name + ' · ' + focus.label, progress:focus.progress,
      specialist:focus.id,workflow:focus.workflow,running:focus.state==='working' && status==='Live',
      sub:focus.next ? 'Next · ' + focus.next : focus.work ? focus.name + ' · ' + focus.label : 'Specialist activity'};
    if (focus.id==='ob1' && focus.state==='waiting' &&
        health?.latest_assessment_run?.reason_code==='assessment_sources_changed' &&
        health.latest_assessment_run.run_id===engagement?.specialist_jobs?.ob1?.run_id) {
      objective.sub = 'OB1 · Inputs changed. Waiting for a new review.';
    }
  } else if (goal?.title && !['completed','cancelled','failed'].includes(goal.execution_state)) {
    objective = {title:clean(goal.title), sub: goal.recommendation?.action ?
      'Next · ' + nice(goal.recommendation.action) : 'Agent goal · ' + nice(goal.execution_state),
      progress:Number.isFinite(goal.progress_percent) ? clamp(goal.progress_percent,0,100) : null};
  } else if (fresh) {
    objective.title = ({off:'Initiative off',paused:'Initiative paused',linked_elsewhere:'Linked to another Chat',
      blocked:'Initiative blocked',failed:health?.failure_detail?.stage==='Assessment'?'Assessment failed':'Work stopped',waiting:'Waiting for next check',
      starting:'Starting initiative',running:'Checking current work'})[health?.state] || objective.title;
    objective.sub = nice(health?.reason);
  }
  const identity = window.STONEFELLOW_AGENT_IDENTITY_V236;
  const name = clean(brief?.agent_name || (Number(identity?.agentId) === agentId && identity?.displayName) ||
    window.STONEFELLOW_CHAT?.agentDisplayName,80) || 'Agent';
  const chat = window.STONEFELLOW_CHAT;
  const main = cid > 0 && (Number(chat?.mainFeedConversationId) === cid ||
    (chat?.mainFeedDestination?.agent_id === agentId && chat.mainFeedDestination.conversation_id === cid));
  const conversation = main ? 'Main Feed' : !cid ? 'Unsaved' :
    clean(document.querySelector('#chatHistory [data-conversation-id="' + cid + '"] > span')?.textContent,90) || 'Chat ' + cid;
  const post = input.verifiedPosts?.[0];
  const source = byId.get(post?.specialist)?.name;
  const rendered = !!post && canvas?.view === 'chat' && canvas.ready === true &&
    Array.isArray(canvas.renderedMessageIds) && canvas.renderedMessageIds.includes(post.message_id);
  // A receipt from a different run is history, not proof of the current handoff.
  const job = focus && engagement?.specialist_jobs?.[focus.id];
  const handoff = focus && engagement?.specialist_handoffs?.[focus.id];
  const pending = handoff && Number.isSafeInteger(handoff.run_id) && handoff.run_id > 0 &&
    job?.run_id === handoff.run_id && ['queued','working','waiting'].includes(handoff.state);
  const workerInfo=workerView(health,status,previous), worker=workerInfo.warning;
  const issues=status==='Live'&&health?.enabled&&!['paused','off','linked_elsewhere'].includes(health.state)
    ?workflowIssues(health,engagement,byId,options):[];
  const currentIssue=issues.find(row=>row.run===assessmentInfo.run && row.type==='ob1');
  if (currentIssue && ['Inputs changed','Key rejected','Failed'].includes(assessmentInfo.label)) {
    Object.assign(assessmentInfo,{facts:currentIssue.facts,impact:currentIssue.impact,next:currentIssue.next,settings:currentIssue.settings});
  }
  const saved=health?.last_assessment;
  const changes=assessmentInfo.label==='Completed'&&saved?.run_id===assessmentInfo.run?options.assessmentChanges(saved):[];
  if(changes.length){
    assessmentInfo.facts=[['Jobs queued',saved.queued],...changes];
    assessmentInfo.detail=saved.ob1_rebuilt===1?'OB1 refreshed Recent activity before sending the request.':
      'OB1 skipped outdated inputs and saved the verified part of the review.';
    assessmentInfo.extra='Matching input codes identify the same source across reviews in this Chat.';
  }
  const attention=new Set(errors.filter(row=>!issues.some(issue=>issue.type===row.id&&issue.recovered
    &&engagement?.specialist_jobs?.[row.id]?.run_id===issue.run)).map(row=>row.id));
  for (const issue of issues) if (!issue.recovered) attention.add(issue.type);
  const incidentCount=attention.size+(worker?1:0);
  const assessment = health?.latest_assessment_run;
  const voiceEvent = [voice?.reply,voice?.announcement,voice?.greeting,voice?.microphone]
    .filter(Boolean).sort((a,b) => date(b.at) - date(a.at))[0];
  const runtime = [
    ['assessment',assessmentInfo.label,assessmentInfo.label==='Key rejected'?'Last review':'Assessment'],
    ['delivery', failed ? status : pending ? nice(handoff.state) : post ? 'Verified' : 'Unverified',
      pending ? 'Chat delivery' : 'Last post'],
    ['canvas', canvas?.view === 'other' ? 'Other view' : canvas?.ready ? 'Ready' : canvas ? 'Loading' : 'Unverified'],
    ['voice', nice(voiceEvent?.state) || (voice?.queue?.activeMessageId ? 'Active' : voice ? 'Idle' : 'Unverified')],
    ['motion', !motion ? 'Unverified' : !motion.enabled ? 'Off' : nice(motion.tracking) || 'Enabled']
  ];
  const requests = (conn?.requests || []).filter(r => r && Object.hasOwn(requestStates,r.reason));
  const last = requests.findLast(r => r.action !== 'initiative_diagnostics' && r.status && Number.isFinite(r.durationMs)) ||
    requests.findLast(r => r.status && Number.isFinite(r.durationMs));
  const latency = last?.durationMs ?? (conn?.history?.conversationId === cid ? conn.history.durationMs : null);
  const usage = brief?.economics_usage;
  const cost = usage?.available !== false && Number.isFinite(usage?.known_cost_micros) && usage.known_cost_micros >= 0 ?
    '$' + (usage.known_cost_micros/1e6).toFixed(usage.known_cost_micros > 0 && usage.known_cost_micros < 10000 ? 4 : 2) +
      (usage.unknown_cost_requests > 0 ? '+' : '') : '—';
  const updates = [];
  const add = (key,type,title,detail,when,level='',extra='',inspection=null) => {
    const at = when || now;
    updates.push({key,type,title:clean(title),detail:clean(detail,220),at,level,extra:clean(extra,280),inspection});
  };
  if (previous?.status !== status) add('state:'+status+':'+now,'agent',status === 'Live' ? 'Agent connected' : status,
    failed ? 'Live signals paused' : conversation,now,failed?'error':'');
  if (fresh && snapshot.observed_at !== previous?.observed) {
    const at = date(assessment?.at) || date(health?.last_assessment?.at);
    if (at) add('a:'+at+summary[0],'assessment','Assessment',assessmentInfo.detail,
      at,assessmentInfo.label==='Inputs changed'?'waiting':assessment?.status==='failed'?'error':'',
      [assessmentInfo.run?'Run '+assessmentInfo.run:'',assessmentInfo.extra].filter(Boolean).join(' · '),currentIssue);
    if (post) add('post:'+post.message_id,'delivery','Message posted',
      [source,conversation,'Message ' + post.message_id].filter(Boolean).join(' · '),date(post.at),'',
      Number.isSafeInteger(post.run_id) && post.run_id>0 ? 'Run ' + post.run_id : '');
    for (const issue of issues) {
      if (issue.recovered) {
        const replaced=issue.state==='Superseded';
        add('verified:'+issue.run+':'+issue.recovered,issue.type,replaced?'New assessment':'Recovery verified',
          issue.title+(replaced?' · Superseded by run ':' · Verified by run ')+issue.recovered,now,'good',issue.next);
      }
    }
    if (workerInfo.restored && !previous?.workerInfo?.restored)
      add('worker:recovered:'+workerInfo.at,'agent',workerInfo.title,workerInfo.detail,workerInfo.at,'good');
    if (worker && previous?.worker !== worker) {
      const lastSuccess = date(health.runner_last_success_at);
      add('worker:'+worker+':'+now,'agent',workerInfo.title,
        lastSuccess ? 'Last successful sweep · '+new Date(lastSuccess).toLocaleString() : 'No successful sweep time available',
        now,'error','The open Chat can still advance permitted work.',workerInfo);
    }
  }
  if (conn?.history?.conversationId === cid && date(conn.history.at)) {
    const h = conn.history;
    add('h:'+h.at+h.state,'history','History ' + (h.state === 'ready' ? 'loaded' : h.state),
      conversation + (Number.isFinite(h.durationMs) ? ' · ' + ms(h.durationMs) : ''),date(h.at),h.state === 'failed'?'error':'');
  }
  if (canvas && (previous?.canvasKey !== [canvas.view,canvas.ready,rendered,post?.message_id,canvas.lastSync?.at].join('|'))) {
    add('canvas:'+now,'canvas', rendered ? 'Message rendered' : 'Canvas ' + runtime[2][1].toLowerCase(),
      rendered ? [source,'Message ' + post.message_id + ' in ' + conversation].filter(Boolean).join(' · ') :
        canvas.lastSync?.state ? nice(canvas.lastSync.state) : 'Chat Canvas',
      date(canvas.lastSync?.at),canvas.lastSync?.state==='failed'?'error':'');
  }
  if (voiceEvent && date(voiceEvent.at)) add('v:'+voiceEvent.at+voiceEvent.state,'voice','Voice',
    nice(voiceEvent.state),date(voiceEvent.at),voiceEvent.state === 'failed' ? 'error':'');
  if (motion && (previous || motion.enabled) && previous?.runtime[4][1] !== runtime[4][1])
    add('motion:'+now,'motion','Motion',runtime[4][1],now);
  for (const lane of lanes) {
    if (previous?.byId.get(lane.id)?.key === lane.key || !fresh && lane.id !== 'operator') continue;
    if (!['working','waiting','error'].includes(lane.state) && previous?.byId.get(lane.id)?.state !== 'working') continue;
    const run=engagement?.specialist_jobs?.[lane.id]?.run_id;
    const issue=lane.state==='error' && issues.find(row=>row.type===lane.id && row.run===run);
    if (issue) updates.push({...issue,key:'s:'+lane.id+':'+lane.changed,at:issue.at||now});
    else add('s:'+lane.id+':'+lane.changed,lane.id,lane.name,lane.work || lane.label,
      lane.state === 'stale' ? now : lane.at || now,lane.state,lane.work ? lane.label : '');
  }
  for (const row of requests) {
    const endpoint = /^[\w-]+\.php$/.test(row.endpoint) ? row.endpoint : '';
    if (!endpoint || !Number.isSafeInteger(row.id)) continue;
    const action = /^[\w.-]{1,50}$/.test(row.action) ? row.action : '';
    // Inspecting a role must not evict real work from the 160-event replay.
    // The process log retains request timing. Surface failed reads here as well.
    if(endpoint==='cognitive-presentation-v510.php' && action==='initiative_diagnostics' &&
       ['pending','complete','aborted'].includes(row.reason))continue;
    const type = byId.has(action) ? action : requestChannels[endpoint] || 'network';
    const title = action === 'initiative_diagnostics' ? 'Diagnostic snapshot' :
      nice(action) || nice(endpoint.replace(/(-v\d+)?\.php$/,'').replaceAll('-',' '));
    const detail = [requestStates[row.reason],row.status ? 'HTTP '+row.status : '',
      Number.isFinite(row.durationMs) ? ms(row.durationMs) : ''].filter(Boolean).join(' · ');
    add('r:'+row.id+':'+row.reason,type,title,detail,date(row.finishedAt || row.at),
      row.reason === 'pending' ? 'waiting' : ['complete','aborted'].includes(row.reason) ? '' : 'error',
      [row.method === 'POST' ? 'POST' : 'GET',endpoint,action].join(' '));
  }
  // A transport timeout does not refresh the observation or erase the last
  // scoped counters. Never reuse a snapshot across a policy or Chat change.
  const sameScope=snapshot&&snapshot.conversation_id===cid&&snapshot.agent_id===agentId&&!input.revoked;
  const check=!fresh&&!input.revoked?input.checkpoint:null;
  const loop=loopFrame(check?.loop||(sameScope?snapshot.loop:null),byId,
    check?.loop?check.queue:health?.queue_review);
  if(loop&&!fresh){
    loop.observed=check?.loop?check.at:snapshot?.observed_at;
    loop.last_status=loop.status;
    loop.status=check?.loop?'checkpoint':'stale';
  }
  return {now,observed:snapshot?.observed_at,status,name,conversation,mode:modeLabel(health),loop,roles:roleFrame(input,options,lanes,fresh),
    uptime: Math.floor(performance.now()/1000),latency,latencySource:last?.endpoint || 'Chat history',cost,
    active,lanes,byId,waiting:waiting.length,errors:errors.length,runtime,objective,worker,workerInfo,issues,incidentCount,assessmentInfo,processLines:conn?.processLines,
    canvasKey:[canvas?.view,canvas?.ready,rendered,post?.message_id,canvas?.lastSync?.at].join('|'),
    updates};
}


function layout() {
  return '<div class="ddd-strip"><div class="ddd-row"><h3>Specialist activity</h3>' +
    '<div class="ddd-controls">' + control('prev','ChevronLeft','Previous specialists') +
    control('next','ChevronRight','Next specialists') + control('follow','Crosshair','Follow active specialists') +
    '<button type="button" data-do="motion" aria-pressed="true" aria-label="Animate waveforms"><span>Animate waveforms</span><i></i></button></div></div>' +
    '<div class="ddd-rail" role="region" aria-label="Specialist activity slider"><div class="ddd-track"></div></div>' +
    '<div class="ddd-connections" hidden>'+control('loops','Activity','Open continuous activity for all roles','Connections<small></small>')+
    '<div class="ddd-handoffs" role="group" aria-label="Recent recorded handoffs"></div></div></div>' +
    '<svg class="ddd-wires" aria-hidden="true"></svg>' +
    '<div class="ddd-board"><aside class="ddd-info"><h3>Agent info</h3>' +
    '<div class="ddd-profile"><div class="ddd-avatar"><img alt=""></div><div><strong></strong><small></small></div></div>' +
    '<dl class="ddd-fields"></dl><h3 class="ddd-runtime-title">' + icon('Cpu') + ' Runtime</h3><div class="ddd-runtime"></div>' +
    control('details','ClipboardList','View diagnostics','View diagnostics') + '</aside>' +
    '<section class="ddd-stage" aria-label="Live ticker"><div class="ddd-objective"><b>' + icon('Target') +
    '<em>Current objective</em></b><strong></strong><div class="ddd-progress" hidden>' +
    '<div class="ddd-meter"><progress max="100" aria-label="Workflow progress"></progress>' +
    '<i class="ddd-fill" aria-hidden="true"><i class="ddd-shine"></i></i></div><span aria-hidden="true"></span></div><small></small></div>' +
    '<div class="ddd-tools ddd-row"><h3>' + icon('Activity') + 'Live ticker</h3><div class="ddd-controls">' +
    control('pause','Pause','Pause live view') + control('expand','Maximize2','Expand live ticker') + '</div></div>' +
    '<div class="ddd-body"><div class="ddd-floor"></div><img class="ddd-person" alt="Wireframe agent" draggable="false"></div>' +
    '<div class="ddd-chats"></div></section>' +
    '<aside class="ddd-events"><div class="ddd-row"><h3>Agent activity</h3>' +
    '<label class="ddd-filter" title="Filter agent activity">'+icon('Funnel')+'<select aria-label="Filter agent activity">' +
    '<option value="">All activity</option><option value="working">Working</option><option value="waiting">Pending</option>' +
    '<option value="error">Errors</option><option value="specialists">Specialists</option></select></label></div>' +
    '<div class="ddd-list"></div>' + control('log','History','View full log','View full log') + '</aside></div>' +
    '<div class="ddd-replay"><h3 title="Last five minutes observed while DDD is open">'+icon('History')+'Activity replay</h3><div class="ddd-controls">' +
    control('back','SkipBack','Previous observation')+control('play','Play','Play recorded activity')+
    control('forward','SkipForward','Next observation')+'</div>' +
    '<div class="ddd-timeline"><div class="ddd-ticks"></div><input type="range" min="0" max="1" value="1" aria-label="Replay activity by time">' +
    '<div class="ddd-times"></div></div><button type="button" data-do="live" aria-label="Return to live activity"><b>Live</b><time></time></button></div>' +
    '<div class="ddd-metrics"></div>';
}

const colorOf = (id, index) => catalog[id]?.[1] || [blue,teal,violet,amber][index%4];
function waveform(index, state, intensity) {
  if (state === 'inactive' || state === 'stale') return 'M0 20H170';
  const size = state === 'working' ? 16 + Math.min(intensity || 1,3) : state === 'checked' ? 5 : 8;
  let d = 'M0 20';
  const n = [23,20,26,10,22,8,25,29][index%8];
  for (let i=0; i<n; i++) {
    const x = i*170/n, step = 170/n;
    const k = Math.abs(Math.sin(3.2*index + i*1.7))*.42+.32+Math.cos(i*1.1+index)*.23;
    const amp = size * (state === 'waiting' && i%5 ? .14 : k);
    d += ' Q'+(x+step*.25).toFixed(1)+' '+(20-amp*2).toFixed(1)+' '+(x+step*.5).toFixed(1)+' 20 T'+(x+step).toFixed(1)+' 20';
  }
  return d;
}

// Pick a contiguous window with the most active specialists including the
// newest one. If they cannot all fit, rotate to an uncovered group after a dwell.
function slider(root, roster, onMove, reduced, signal) {
  const rail = root.querySelector('.ddd-rail');
  const track = rail.firstElementChild;
  const button = key => root.querySelector('[data-do="'+key+'"]');
  const cells = new Map();
  let frame, ids = [], timeout, focus = '', manualUntil = 0, dragging = false;
  let pointer = null, suppressClick = false;
  const listen = (node, type, fn) => node.addEventListener(type,fn,{signal});
  for (const item of roster) {
    const {id,name,index} = item;
    const tile = el('button','ddd-tile');
    tile.type = 'button';
    tile.dataset.id = id;
    tile.style.setProperty('--tone',colorOf(id,index));
    tile.innerHTML = '<strong>'+icon(catalog[id]?.[0])+'<span></span></strong>' +
      '<svg aria-hidden="true" class="ddd-wave" viewBox="0 0 170 40" preserveAspectRatio="none"><path/><path/></svg>';
    tile.querySelector('span').textContent = catalog[id]?.[2] || name;
    tile.addEventListener('click', e => {
      if (suppressClick && e.detail) { e.preventDefault(); e.stopPropagation(); }
    });
    cells.set(id,tile);
    track.append(tile);
  }
  const step = () => track.firstElementChild?.getBoundingClientRect().width || 1;
  const capacity = () => Math.max(1,Math.round(rail.clientWidth / step()));
  const visible = id => {
    const r = rail.getBoundingClientRect(), c = cells.get(id).getBoundingClientRect();
    return c.width > 0 && c.left >= r.left-1 && c.right <= r.right+1;
  };
  const indexOf = id => roster.findIndex(s => s.id === id);
  function scroll(start) {
    rail.scrollTo({left:start*step(),behavior:reduced.matches || root.dataset.still==='true' ? 'instant' : 'smooth'});
  }
  function schedule(delay, fn) {
    clearTimeout(timeout);
    timeout = setTimeout(fn,delay);
  }
  function follow(id = ids[0], force = false) {
    clearTimeout(timeout);
    if (root.closest('.ddd')?.querySelector('.ddd-role[open]'))return;
    if (force) manualUntil=0;
    if (!id || !ids.includes(id) || signal.aborted || !rail.clientWidth || root.hidden) return;
    if (!force && (dragging || performance.now() < manualUntil || rail.matches(':focus-within') && rail.querySelector(':focus-visible'))) {
      schedule(Math.max(800,manualUntil-performance.now()),() => follow());
      return;
    }
    const width = capacity(), target = indexOf(id);
    let best = -Infinity, start = 0;
    for (let x=Math.max(0,target-width+1); x<=Math.min(target,Math.max(0,roster.length-width)); x++) {
      const count = ids.filter(key => indexOf(key)>=x && indexOf(key)<x+width).length;
      const score = count*100 - Math.abs(target-x-(width-1)/2) - Math.abs(x-rail.scrollLeft/step())*.05;
      if (score>best) { best = score; start = x; }
    }
    focus = id;
    const first=Math.round(rail.scrollLeft/step());
    if (force || !ids.every(visible)) scroll(start);
    else if (Math.abs(rail.scrollLeft/step()-first)>.005) scroll(first);
    if (!reduced.matches && root.dataset.still!=='true' && !root.hasAttribute('data-history') &&
        ids.some(key => indexOf(key)<start || indexOf(key)>=start+width)) {
      schedule(6200,() => {
        const ordered = ids.slice(ids.indexOf(focus)+1).concat(ids.slice(0,ids.indexOf(focus)+1));
        follow(ordered.find(key => !visible(key)));
      });
    }
  }
  function manual() {
    manualUntil = performance.now()+8000;
    schedule(8100,()=>follow());
  }
  function nudge(direction) {
    manual();
    scroll(Math.round(rail.scrollLeft/step()) + direction * Math.max(1,capacity()-1));
  }
  listen(button('prev'),'click',()=>nudge(-1));
  listen(button('next'),'click',()=>nudge(1));
  listen(button('follow'),'click',()=>{manualUntil=0; follow(ids[0],true);});
  listen(rail,'scroll',() => { controls(); onMove(); });
  listen(rail,'wheel',manual);
  listen(rail,'pointerdown',e=>{
    manual(); suppressClick=false;
    if (e.pointerType==='mouse' && e.button===0) pointer={id:e.pointerId,x:e.clientX,left:rail.scrollLeft};
  });
  listen(rail,'pointermove',e=>{
    if (!pointer || e.pointerId!==pointer.id || !(e.buttons&1)) return;
    const delta=pointer.x-e.clientX;
    if (!dragging && Math.abs(delta)<5) return;
    if (!dragging) rail.setPointerCapture(e.pointerId);
    dragging=suppressClick=true;
    rail.scrollLeft=pointer.left+delta;
  });
  function release() {
    if (dragging) scroll(Math.round(rail.scrollLeft/step()));
    dragging=false; pointer=null;
  }
  listen(rail,'pointerup',release);
  listen(rail,'pointercancel',release);
  listen(rail,'lostpointercapture',release);
  listen(rail,'keydown',e=>{
    const i=roster.findIndex(s=>s.id===e.target.dataset.id);
    const to={ArrowLeft:i-1,ArrowRight:i+1,Home:0,End:roster.length-1}[e.key];
    if (!Number.isInteger(to)) return;
    e.preventDefault(); manual();
    const t=clamp(to,0,roster.length-1);
    cells.get(roster[t].id).focus({preventScroll:true});
    if (!visible(roster[t].id)) scroll(t-Math.floor(capacity()/2));
  });
  function controls() {
    button('prev').disabled=rail.scrollLeft<=1;
    button('next').disabled=rail.scrollLeft+rail.clientWidth>=rail.scrollWidth-1;
    button('follow').disabled=!ids.length;
  }
  function resize() {
    controls();
    if (ids.length && !root.hidden) follow(ids[0]);
    onMove();
  }
  signal.addEventListener('abort',()=>clearTimeout(timeout),{once:true});
  return {cells,rail,resize, update(next, seek) {
    for (const {id,index} of roster) {
      const lane = next.byId.get(id), tile = cells.get(id);
      const before = frame?.byId.get(id);
      if (lane.key===before?.key && lane.intensity===before.intensity) continue;
      tile.dataset.state = lane.state;
      tile.title = [lane.name,lane.label,lane.work,lane.review].filter(Boolean).join(' · ');
      tile.setAttribute('aria-label',tile.title);
      const d=waveform(index,lane.state,lane.intensity);
      tile.querySelectorAll('.ddd-wave path').forEach(p=>p.setAttribute('d',d));
    }
    frame=next;
    const keys = next.active.map(s=>s.id);
    const changed = keys.join()!==ids.join();
    const added = keys.find(id=>!ids.includes(id));
    ids=keys;
    controls();
    if (changed || seek) follow(added || ids[0],seek);
    onMove();
  }};
}


// Paths live in the same coordinate space as the scrolling scene. Measure the
// visible specialist source, bubble and image boxes after scrolling, zoom and rotation.
const anchors = [[.41,.08],[.596,.216],[.255,.405],[.731,.54],[.488,.32],[.61,.4],[.35,.215]];
function drawWires(root, strip, frame) {
  if (!frame || root.hidden || !root.isConnected) return;
  const svg = root.querySelector('.ddd-wires');
  const origin = svg.getBoundingClientRect(), body = root.querySelector('.ddd-person').getBoundingClientRect();
  if (!body.height || !origin.width) return;
  const projected=root.querySelector('.ddd-body').poseAnchors || anchors;
  const point = n => [body.left-origin.left + body.width*projected[n][0],body.top-origin.top+body.height*projected[n][1]];
  const rail = strip.rail.getBoundingClientRect();
  const goal = root.querySelector('.ddd-objective').getBoundingClientRect();
  const paths = [];
  const active = frame.active.filter(({id})=>{
    const rect = strip.cells.get(id).getBoundingClientRect();
    const mid = rect.left+rect.width/2;
    return mid>=rail.left+5 && mid<=rail.right-5;
  }).sort((a,b)=>strip.cells.get(a.id).offsetLeft - strip.cells.get(b.id).offsetLeft);
  const dock = active.length===1 ? [4] : active.length===2 ? [0,4] : [0,1,4,6,5,2,3];
  const used = new Set();
  function line(key,d,color,x,y,flow) {
    used.add(key);
    let g = svg.querySelector('[data-wire="'+key+'"]');
    if (!g) {
      g=document.createElementNS(svg.namespaceURI,'g');
      g.dataset.wire=key;
      g.setAttribute('class',flow?'ddd-flow':'ddd-lead');
      g.innerHTML = (flow?'<path class="ddd-glow"/><path/><path pathLength="100" class="ddd-dots"/>':'<path/>')+
        '<circle class="ddd-halo" r="'+(flow?11:7)+'"/><circle class="ddd-pin" r="'+(flow?6:4.5)+'"/>';
      svg.append(g);
    }
    g.style.color=color;
    for (const p of g.querySelectorAll('path')) if (p.getAttribute('d')!==d) p.setAttribute('d',d);
    for (const c of g.querySelectorAll('circle')) {
      c.setAttribute('cx',x);
      c.setAttribute('cy',y);
    }
  }
  const expanded = root.classList.contains('ddd-expanded');
  for (const [i,item] of active.entries()) {
    const source = strip.cells.get(item.id).querySelector(expanded ? '.ddd-icon' : '.ddd-wave').getBoundingClientRect();
    const x = source.left+source.width/2-origin.left;
    const y = (expanded ? source.bottom : source.top+source.height*.65)-origin.top;
    const [endX,endY] = point(dock[i%dock.length]);
    const side = x < origin.width/2 ? -1 : 1;
    const margin = Math.min(origin.width*.47,goal.width*.5+14+(side<0?active.length-i-1:i)*14);
    const bend = origin.width*.5 + side*margin;
    const shoulder = goal.bottom-origin.top-20;
    // The compact strip leaves very little space above the objective.
    const apex = Math.min(expanded ? 8 : 32,(shoulder-y)*.35);
    const underGoal = origin.width < 611;
    const turn = shoulder + (expanded && underGoal ? 21 : 32);
    const d = ['M',x,y,'C',x,y+apex,bend,y+apex,bend,shoulder,
      'C',bend,turn,underGoal?endX:endX+side*56,underGoal?turn:endY-5,endX,endY].join(' ');
    paths.push(['energy-'+item.id,d,strip.cells.get(item.id).style.getPropertyValue('--tone'),endX,endY,true]);
  }
  for (const bubble of root.querySelectorAll('.ddd-bubble')) {
    const slot = Number(bubble.dataset.slot);
    const rect = bubble.getBoundingClientRect();
    const [endX,endY]=point(slot);
    const x = (slot%2 ? rect.left : rect.right)-origin.left, y=rect.top+rect.height*.55-origin.top;
    const d = ['M',x,y,'H',x+(endX-x)*.25,'L',endX,endY].join(' ');
    paths.push(['bubble-'+slot,d,bubble.style.getPropertyValue('--tone'),endX,endY,false]);
  }
  paths.forEach(args=>line(...args));
  for (const item of Array.from(svg.children)) if (!used.has(item.dataset.wire)) item.remove();
}

const timeText = seconds => seconds < 60 ? seconds + 's' :
  (seconds>=3600 ? Math.floor(seconds/3600)+'h ' : '') + Math.floor(seconds/60)%60+'m';
const metricData = (frame,links) => [
  frame.worker ? ['TriangleAlert','Worker '+frame.worker,frame.workerInfo.title] :
    ['Timer','Uptime '+timeText(frame.uptime),frame.workerInfo.title+' · View server checks'],
  ['Activity','Latency '+ms(frame.latency),'Most recent response · '+frame.latencySource],
  ['Users',frame.active.length+' active specialist'+(frame.active.length===1?'':'s'),'Verified active work'],
  ['Hourglass',frame.waiting+' pending','Specialists waiting for a next step'],
  ['Coins','API cost '+frame.cost,'30-day ledger estimate. + means some requests are unpriced.'],
  ['Monitor','HomeServer','HomeServer connection and updates','home',links.home.state],
  ['Cpu','Hardware','Hardware connections and updates','hardware',links.hardware.state],
  ['Bell','Notifications','Notification history, diagnostics and settings','notifications',window.VP3MainPushDiagnosticsV1?.().label||'Unavailable'],
  [frame.incidentCount?'TriangleAlert':'CircleCheck',frame.incidentCount?
    frame.incidentCount+' to review':'Recovery', 'View failures, server checks and verified recoveries']
];
function theme(item) {
  const channel = channels[item.type], row = catalog[item.type];
  return [channel?.[0] || row?.[2] || item.title,channel?.[1] || row?.[0] || 'Activity',
    item.level === 'error' ? red : item.level === 'waiting' ? amber : channel?.[2] || row?.[1] || blue];
}

function renderEvent(item,slot=null,existing=null) {
  const [label,symbol,color]=theme(item);
  const chat = slot!==null;
  const node=existing || el('button',chat?'ddd-bubble':'ddd-event');
  node.type='button';
  node.dataset.event=item.key;
  if (chat) node.dataset.slot=String(slot);
  node.style.setProperty('--tone',color);
  const heading=el('strong','',chat ? label : item.title);
  const time=el('time','',stamp(item.at));
  time.dateTime=new Date(item.at).toISOString();
  const text=el('span','',chat && item.title!==label && !item.title.startsWith(label+' ') &&
    !['agent','diagnostics','canvas','delivery'].includes(item.type) ? item.title+' · '+item.detail : item.detail);
  node.title=[item.title,item.detail,item.extra].filter(Boolean).join(' · ');
  node.innerHTML='<i>'+icon(symbol)+'</i>';
  node.append(heading,time,text);
  return node;
}
function paintBubbles(chats,events) {
  // Keep each occupied slot's button in the document. Replacing or moving
  // a focused button sends keyboard focus back to the page on a live poll.
  const bubbles=latestChannels(events);
  let index=0;
  for (let slot=0;slot<4;slot++) {
    const item=bubbles[slot];
    const node=chats.querySelector('[data-slot="'+slot+'"]');
    if (!item) { node?.remove(); continue; }
    if (!node) chats.insertBefore(renderEvent(item,slot),chats.children[index] || null);
    else if (node.dataset.event!==item.key) renderEvent(item,slot,node);
    index++;
  }
}
function showProfile(root, frame, cid, links) {
  const $ = selector=>root.querySelector(selector);
  const set = (where,value)=>{const node=$(where);node.textContent=value;node.title=value;};
  set('.ddd-profile strong',frame.name);
  set('.ddd-profile small',frame.conversation==='Main Feed'?'Main agent':'Chat agent');
  $('.ddd-profile').dataset.live=String(frame.status==='Live');
  const fields = [['Conversation',frame.conversation],['Chat ID',cid || '—'],['Mode',frame.mode],['Last response',ms(frame.latency)]];
  $('.ddd-fields').replaceChildren(...fields.flatMap(([k,v])=>{
    const value=el('dd','',v); value.title=k==='Last response'?frame.latencySource:String(v);
    return [el('dt','',k),value];
  }));
  const runtime=$('.ddd-runtime');
  frame.runtime.forEach(([id,value,label],index)=>{
    const [title,symbol,color] = channels[id];
    const inspectable=id==='assessment';
    // Live updates must not remove the focused button or break a tap.
    const row=runtime.children[index] || el(inspectable?'button':'div','ddd-state');
    if (inspectable) {
      row.type='button';
      row.dataset.do='assessment';
      row.setAttribute('aria-haspopup','dialog');
      row.title=frame.assessmentInfo.detail;
    }
    if (!row.parentNode) runtime.append(row);
    row.style.setProperty('--tone',color);
    const good=/^(Ready|Verified|Succeeded|Active|Completed|Running|Tracking|Speaking|Listening)$/.test(value);
    const bad=/^(Failed|Key rejected|Error|Offline|Blocked|Read failed|Stale)$/.test(value);
    const waiting=value==='Inputs changed';
    row.dataset.tone=good?'good':bad?'bad':waiting?'waiting':'neutral';
    row.innerHTML=icon(symbol)+'<b>'+(label || title)+'</b>'+icon(good?'CircleCheck':bad||waiting?'CircleAlert':'CircleDot');
    const status=el('span','',value);status.title=value;
    row.append(status);
  });
  const {running,completed,workflow,progress:amount} = frame.objective;
  set('.ddd-objective em',completed?'Last completed':'Current objective');
  set('.ddd-objective strong',frame.objective.title);
  set('.ddd-objective small',frame.objective.sub);
  const meter=$('.ddd-meter'), row=$('.ddd-progress');
  const progress=$('.ddd-objective progress');
  row.hidden=amount===null && !running;
  // Interpolate only within an observed run. Seeking, switching jobs and
  // resetting a retry must never show a previous job's partial fill.
  meter.toggleAttribute('data-advance',!!workflow && meter.dataset.workflow===workflow &&
    progress.hasAttribute('value') && amount!==null && amount>=progress.value && !root.hasAttribute('data-history'));
  meter.dataset.workflow=workflow || '';
  meter.dataset.mode=completed?'complete':running ? amount>0?'active':'pending' : 'static';
  meter.style.setProperty('--amount',(amount ?? 0)+'%');
  if (amount===null) progress.removeAttribute('value');
  else progress.value=amount;
  row.title=completed?'Completed and saved':running ? (amount===null?'Working · No percentage reported':
    'Completed workflow steps · '+amount+'%') : 'Objective progress';
  progress.setAttribute('aria-label',workflow?'Workflow steps completed':'Objective progress');
  set('.ddd-objective span',amount===null?'':amount+'%');
  const metrics=$('.ddd-metrics');
  metrics.toggleAttribute('data-worker-warning',!!frame.worker);
  metrics.toggleAttribute('data-issues',!!frame.incidentCount);
  metricData(frame,links).forEach(([symbol,title,tooltip,connection,state],index)=>{
    const key=connection||(index===0?'worker':index===1?'conversation':index===2?'productivity':index===8?'recovery':'');
    const label=metrics.children[index]||el(key?'button':'span','');
    if (key) {
      label.type='button';label.dataset.do=key;label.setAttribute('aria-haspopup','dialog');
      label.setAttribute('aria-label',title+' · '+(state||tooltip));
    }
    label.title=tooltip;
    // A live update can run during pointerdown. Keep each equipment button's
    // icon and status mounted so the browser can finish the same click.
    if(key==='conversation'||key==='productivity'){
      const productivity=key==='productivity';
      const heading=productivity?'Productivity':'Conversation timeline';
      label.setAttribute('aria-label',heading+' · '+title);
      label.title=heading+' · '+(productivity?'Team results, warnings and OB1 decisions':tooltip);
      if(!label.parentNode){
        label.innerHTML=icon(symbol);
        label.append(el('small','',title),el('b','',productivity?heading:'Timeline'));
      }
      const value=label.querySelector('small');
      if(value.textContent!==title)value.textContent=title;
    }else if(!connection || !label.parentNode){
      label.innerHTML=icon(symbol);
      label.append(title);
      if(connection)label.append(el('small','',state));
    }
    if(connection){
      label.dataset.connected=String(connection==='notifications'?state==='On':connection==='home'?links.home.connected===true:parseInt(state,10)>0&&state.includes('/'));
      const status=label.lastElementChild;
      if(status.textContent!==state)status.textContent=state;
    }
    if (!label.parentNode) metrics.append(label);
  });
}

// One message per source. A completed HTTP request replaces its pending bubble,
// but both transitions remain available in the time-ordered log.
function latestChannels(events) {
  const chosen=[], types=new Set();
  // Keep our own successful polls from crowding out actual work.
  const quiet = item => ['diagnostics','agent','history'].includes(item.type) && item.level!=='error';
  for (const item of [...events.filter(e=>!quiet(e)),...events.filter(quiet)]) {
    // The footer shows current worker health. Keep historical warnings in
    // the log so they cannot displace a receipt or linger after recovery.
    if (item.key.startsWith('worker:')) continue;
    if (types.has(item.type)) continue;
    types.add(item.type); chosen.push(item);
    if (chosen.length===4) break;
  }
  const slots=[];
  const reserved={assessment:0,canvas:1,delivery:2,gmail:3};
  for (const item of chosen) if (Object.hasOwn(reserved,item.type)) slots[reserved[item.type]]=item;
  for (const item of chosen) if (!slots.includes(item)) {
    const open=[0,1,2,3].find(i=>!slots[i]);
    slots[open]=item;
  }
  return slots;
}
function timeline(root,frames,current,live,playing) {
  const first=frames[0].now, last=frames.at(-1).now, span=Math.max(1,last-first);
  const range=root.querySelector('input');
  range.min=first;
  range.max=last===first?first+1:last;
  range.value=live?range.max:current.now;
  range.disabled=frames.length<2;
  range.setAttribute('aria-valuetext',stamp(current.now));
  range.style.setProperty('--pct',(live?100:100*clamp((current.now-first)/span,0,1))+'%');
  const liveButton=root.querySelector('[data-do=live]');
  liveButton.querySelector('b').textContent=live ? current.status==='Live'?'Live':'Now' : 'Go live';
  liveButton.dataset.live=String(live && current.status==='Live');
  liveButton.querySelector('time').textContent=stamp(current.now);
  const ticks=root.querySelector('.ddd-ticks');
  const gap = ticks.clientWidth < 450 ? 4 : 8;
  let prev=-Infinity;
  const markers=[];
  for (const row of frames) {
    const pct=(row.now-first)/span*100;
    if (pct-prev<gap/2 || !row.marker) continue;
    const marker=el('i','');
    marker.style.left=pct+'%'; marker.style.color=theme(row.marker)[2];
    marker.title=stamp(row.now)+' · '+row.marker.title;
    markers.push(marker); prev=pct;
  }
  ticks.replaceChildren(...markers);
  const count=Math.min(frames.length,clamp(Math.floor(ticks.clientWidth/91),2,6));
  const labels=Array.from({length:count},(_,i)=>stamp(first+span*i/Math.max(1,count-1)).slice(0,span>300000?5:8));
  root.querySelector('.ddd-times').replaceChildren(...labels.filter((s,i)=>s!==labels[i-1]).map(s=>el('span','',s)));
  const btn = key=>root.querySelector('[data-do="'+key+'"]');
  btn('back').disabled=current.now<=first;
  btn('forward').disabled=live;
  btn('play').disabled=frames.length<2;
  const display = (key,play,title) => {
    const button=btn(key);
    if (button.title===title) return;
    button.title=title; button.setAttribute('aria-label',title);
    button.innerHTML=icon(play?'Play':'Pause');
  };
  display('pause',!live,live?'Pause live view':'Resume live view');
  display('play',!playing,playing?'Pause replay':'Play recorded activity');
}


// Read the active Chat only. The recorder remains independent of dashboard
// polling and replay. Controls stay mounted while clocks and bars advance.
function mountConversationTimeline(detail,options){
  const trace=window.VP3ConversationTrace;
  const inside=detail.querySelector('.ddd-inside');
  detail.classList.add('ddd-conversation');
  detail.querySelector('h3').textContent='Conversation timeline';
  inside.replaceChildren();
  if(!trace){
    inside.append(el('p','','Capture is unavailable. Reload Agent Chat to load the conversation recorder.'));
    return ()=>{};
  }
  const toolbar=el('div','ddd-turn-controls');
  const select=el('select','');
  select.setAttribute('aria-label','Conversation turn');
  const button=label=>{const b=el('button','',label);b.type='button';return b;};
  const follow=button('Latest'),pause=button('Pause capture'),clear=button('Clear history');
  toolbar.append(select,follow,pause,clear);
  const hint=el('p','ddd-turn-hint');
  const body=el('section','ddd-turn-body');
  const caption=el('p','ddd-turn-caption','Times start at the first recorded event. Bars show measured durations and dots mark events. Server offsets start at dispatch and may overlap. Network transit is included in browser timings.');
  const privacy=el('p','ddd-turn-caption','Up to 50 turns in page memory. The DDD report includes the newest 16 here and omits names and message content from this timeline. Reloading clears these timings.');
  inside.append(toolbar,hint,body,caption,privacy);
  let picked=0,lastVersion=-1,running=false,disposed=false;
  const put=(node,value)=>{if(node.textContent!==value)node.textContent=value;};
  const refresh=(force=false)=>{
    if(disposed)return;
    const snap=trace.snapshot(options.conversationId);
    if(!force&&snap.version===lastVersion&&!running&&!snap.unavailable)return;
    const entries=snap.rows;
    let row=entries.find(r=>r.id===picked);
    if(!row){picked=0;row=entries[0];}
    running=!!row?.live;
    if(force||lastVersion!==snap.version||snap.unavailable){
      const choices=entries.map(r=>new Option(stamp(r.time)+' · '+r.label+' #'+r.id+' · '+r.status,String(r.id)));
      select.replaceChildren(...choices.length?choices:[new Option('No turns yet','')]);
      if(row)select.value=String(row.id);
      select.disabled=!row;
      follow.disabled=!picked;
      pause.disabled=!!snap.unavailable;
      put(pause,snap.enabled?'Pause capture':'Resume capture');
      clear.disabled=!row;
      lastVersion=snap.version;
    }
    caption.hidden=!row;
    if(!row){
      body.replaceChildren();
      put(hint,snap.unavailable?'Open your own private Chat to view conversation timings.':
        snap.enabled?'Send a message, speak or request an image in this Chat. Reopen Timeline to see each step.':'Capture paused. Resume to time new turns.');
      return;
    }
    const last=row.events.at(-1);
    const note=[snap.enabled?(picked?'Selected turn':'Following latest'):'Capture paused',entries.length+' of '+snap.maxTurns+' turns',
      row.live?'Last event · '+last.label+' · '+ms(row.elapsed-row.last)+' ago':'',
      row.trimmed?row.trimmed+' steps omitted':''].filter(Boolean).join('  ·  ');
    put(hint,note);
    const stats=el('div','ddd-turn-stats');
    const metric=(name,value)=>{
      const tile=el('div','');
      tile.append(el('small','',name),el('strong','',value));
      stats.append(tile);
    };
    metric(row.live?'Elapsed':'Total recorded',ms(row.elapsed));
    if(row.responseMs!==null)metric('Dispatch to reply attachment',ms(row.responseMs));
    for(const m of row.metrics)metric(m.label,ms(m.ms));
    const summary=el('div','ddd-turn-focus');
    const outcome=[...row.events].reverse().find(e=>/\.(failed|error|rejected|cancelled|stop|cancel)$/.test(e.code));
    const focus=row.longest;
    if(outcome||focus||row.serverMs!==null){
      if(row.serverMs!==null)summary.append(el('span','','PHP total · '+ms(row.serverMs)+' · Outside measured stages · '+ms(row.otherMs)));
      if(outcome)summary.append(el('span','',outcome.label+' · '+(trace.describe(outcome.fields,true)||'No reason recorded')));
      if(focus)summary.append(el('span','','Longest measured server stage · '+focus.label+' · '+ms(focus.fields.duration_ms)));
    }else summary.hidden=true;
    const chart=el('ol','ddd-turn-chart');
    chart.setAttribute('aria-label','Events in order');
    const extent=Math.max(row.elapsed,1,...row.events.map(e=>e.at+(e.fields.duration_ms||0)));
    for(const e of row.events){
      const li=el('li','');
      const fail=/\.(failed|error|rejected)$/.test(e.code)||e.fields.status==='error';
      li.dataset.group=fail?'error':e.code.startsWith('server.')?'server':e.code.split('.')[0];
      const text=el('div','');
      text.append(el('b','',e.label+(e.repeats?' ×'+e.repeats:'')));
      const meta=trace.describe(e.fields,true);
      if(meta)text.append(el('small','',meta));
      const scale=el('div','ddd-turn-scale'),bar=el('i','');
      scale.setAttribute('aria-hidden','true');
      bar.style.left=(100*e.at/extent)+'%';
      if(e.fields.duration_ms)bar.style.width=(100*e.fields.duration_ms/extent)+'%';
      scale.append(bar);
      li.append(el('time','','+'+ms(e.at)),text,scale);
      chart.append(li);
    }
    body.replaceChildren(stats,summary,chart);
  };
  select.onchange=()=>{picked=Number(select.value);refresh(true);};
  follow.onclick=()=>{picked=0;refresh(true);};
  pause.onclick=()=>{trace.pause(trace.enabled());refresh(true);};
  clear.onclick=()=>{trace.clear();picked=0;refresh(true);};
  const off=trace.subscribe(()=>refresh());
  const ticking=setInterval(()=>{if(running)refresh();},500);
  refresh(true);
  return ()=>{disposed=true;off();clearInterval(ticking);inside.replaceChildren();};
}

// A frame contains a bounded projection of diagnostic fields. Do not keep the API response,
// provider payloads, message text or the credentials used to fetch a later page.
const reportCode=v=>typeof v==='string'&&/^[a-z0-9_:-]{1,64}$/.test(v)?v:'';
const reportNumber=v=>Number.isSafeInteger(v)&&v>=0?v:null;
const reportArray=v=>Array.isArray(v)?v:[];
// Keep only the scoped counters and directed handoffs in each replay frame.
// A busy waveform, an OB1 decision or a queue entry is never a receipt.
function loopFrame(raw,byId,dispatch){
  if(!raw||!['running','late','off','pending','unavailable'].includes(raw.status))return null;
  const number=reportNumber;
  const roles={}, exchanges=[], labels={}, seen=new Set();
  const code=v=>{
    const k=reportCode(v);
    if(k&&Object.hasOwn(raw.labels||{},k))labels[k]=clean(raw.labels[k],160);
    return k;
  };
  const loop={status:raw.status,origin:['timer','cron'].includes(raw.origin)?raw.origin:'',
    presence:['recent','away'].includes(raw.presence)?raw.presence:'unknown',
    at:number(raw.at),began:number(raw.began),cycles:number(raw.cycles),fault:reportCode(raw.fault),roles,exchanges,labels};
  if(!['running','late'].includes(raw.status))return loop;
  for(const id of byId.keys()){
    const item=raw.roles?.[id];
    if(!item||typeof item!=='object'||Array.isArray(item))continue;
    const r=roles[id]={action:code(item.action),reason:code(item.reason),coverage:reportCode(item.coverage)};
    for(const k of ['at','next','cycles','waiting','running','expired','paused','found','inbox','sent','received',
      'inspections','blocked','changes','away_cycles','last_change','last_inspection','last_ob1','model_calls','tokens'])r[k]=number(item[k]);
  }
  for(const [id,r] of Object.entries(roles)){
    const src=raw.roles[id];
    if(number(src.review_at)){
      r.review_at=src.review_at;r.review_state=reportCode(src.review_state);
      if(Object.hasOwn(roles,src.review_peer))r.review_peer=src.review_peer;
    }
  }
  const trace=raw.management;
  if(number(trace?.at)){
    const records=(items,max)=>reportArray(items).slice(0,max).flatMap(x=>{
      if(!x||!Object.hasOwn(roles,x.role)||!number(x.at)||x.peer&&!Object.hasOwn(roles,x.peer))return [];
      const row={role:x.role,at:x.at};
      for(const key of ['run','assessment','attempts','start','resolved','until','posted_at'])
        if(number(x[key])!==null)row[key]=x[key];
      for(const key of ['peer','status','code','action','output','delivery','reason'])
        if(reportCode(x[key]))row[key]=x[key];
      return [row];
    });
    loop.management={at:trace.at,partial:trace.partial===true,behind:trace.behind===true,omitted:number(trace.omitted),
      assignments:records(trace.assignments,64),actions:records(trace.actions,24)};
  }
  if(Array.isArray(dispatch?.rows)){
    loop.dispatch=dispatch.rows.slice(0,byId.size).flatMap(x=>{
      const role=x?.kind==='assessment'?'ob1':x?.specialist;
      if(!Object.hasOwn(roles,role)||!number(x?.run_id))return [];
      return [{role,run:x.run_id,age:number(x.age_seconds),due:number(x.due_seconds),reason:reportCode(x.reason),
        attempts:number(x.attempts),due_at:date(x.due_at)?Math.floor(date(x.due_at)/1000):null}];
    });
    loop.more=dispatch.more===true;
  }
  for(const x of reportArray(raw.exchanges)){
    if(!x||typeof x.id!=='string'||!/^[a-f0-9]{12}$/.test(x.id)||seen.has(x.id)||!number(x.at)||
      typeof x.from!=='string'||typeof x.to!=='string'||!Object.hasOwn(roles,x.from)||!Object.hasOwn(roles,x.to)||x.from===x.to||
      !['finding','report','progress','request','review'].includes(x.kind))continue;
    seen.add(x.id);
    exchanges.push({id:x.id,from:x.from,to:x.to,kind:x.kind,at:x.at,reason:code(x.reason),purpose:clean(x.purpose,220),
      received:number(x.received),outcome:code(x.outcome),completed:number(x.completed),count:number(x.count),run_id:number(x.run_id),
      offered_run:number(x.offered_run),compared_run:number(x.offered_run)&&x.compared_run===x.offered_run?x.compared_run:null});
    if(exchanges.length===192)break;
  }
  exchanges.sort((a,b)=>handoffUpdated(b)-handoffUpdated(a));
  return loop;
}
function loopExport(loop,id='ob1'){
  if(!loop)return null;
  const {labels,roles,exchanges,management,dispatch,...worker}=loop;
  const include=x=>id==='ob1'||x.role===id||x.peer===id;
  if(management)worker.management={...management,assignments:management.assignments.filter(include),actions:management.actions.filter(include)};
  if(dispatch)worker.dispatch=dispatch.filter(include);
  return {...worker,roles:id==='ob1'?roles:roles[id]?{[id]:roles[id]}:{},
    exchanges:exchanges.filter(x=>id==='ob1'||x.from===id||x.to===id).map(({purpose,...item})=>item)};
}
function loopText(loop){
  const data=loopExport(loop);
  if(!data)return 'Continuous activity · No verified snapshot';
  const {roles,exchanges,management,dispatch,...worker}=data;
  const fields=row=>Object.entries(row).filter(([,v])=>v!==null&&v!=='').map(([k,v])=>k+'='+v).join(' ');
  return ['Continuous activity · Server counters and recorded handoffs · Unix seconds',
    'OB1 handoff receipt = local rule. last_ob1 = latest model receipt for the role.',fields(worker),
    ...Object.entries(roles).map(([id,r])=>id+' · '+fields(r)),...exchanges.map(fields),
    ...(dispatch||[]).map(x=>'Dispatch · '+fields(x)),
    ...(management?['OB1 management · '+fields({at:management.at,partial:management.partial,behind:management.behind,omitted:management.omitted}),
      ...management.actions.map(x=>'Intervention · '+fields(x)),...management.assignments.map(x=>'Assignment · '+fields(x))]:[])
  ].join('\n');
}
const handoffUpdated=x=>Math.max(x.at,x.received||0,x.completed||0);
function handoffResult(x,loop){
  if(x.to==='ob1'&&x.received)return 'Local rule · '+(loop.labels[x.outcome]||nice(x.outcome));
  return nice(x.outcome);
}
function handoffRoute(x,names){
  return names.get(x.from)+' → '+names.get(x.to);
}
function paintConnections(root,frame){
  const band=root.querySelector('.ddd-connections'),loop=frame.loop;
  root.toggleAttribute('data-loop',!!loop);
  band.hidden=!loop;
  const list=band.querySelector('.ddd-handoffs');
  if(!loop){list.replaceChildren();return;}
  band.querySelector('small').textContent=nice(loop.status);
  band.dataset.health=loop.status;
  const names=new Map(frame.lanes.map(x=>[x.id,x.name]));
  const kept=new Set();
  for(const [i,x] of loop.exchanges.slice(0,8).entries()){
    let b=list.querySelector('[data-exchange="'+x.id+'"]');
    if(!b){
      b=el('button','ddd-handoff');b.type='button';b.dataset.exchange=x.id;
      b.append(el('b','',handoffRoute(x,names)),el('span',''));
    }
    b.lastChild.textContent=[nice(x.kind),handoffResult(x,loop),stamp(handoffUpdated(x)*1000)].filter(Boolean).join(' · ');
    b.title=handoffRoute(x,names)+' · '+b.lastChild.textContent+' · Open handoff details';
    b.setAttribute('aria-label',b.title);
    b.dataset.state=['withdrawn','unavailable','partial'].includes(x.outcome)?'incomplete':
      x.completed?'complete':x.received?'received':'sent';
    if(list.children[i]!==b)list.insertBefore(b,list.children[i]||null);
    kept.add(b);
  }
  for(const b of [...list.children])if(!kept.has(b))b.remove();
  if(!kept.size)list.append(el('span','',loop.status==='running'?'No handoffs recorded in this window':'No current handoffs available'));
}

function roleFrame(input,options,lanes,fresh) {
  if(!fresh)return null;
  const e=input.snapshot?.engagement||{}, owner=e.owner_review||{}, reviews=e.role_reviews||{};
  const roles=new Map(), rendered=new Set(reportArray(input.browserCanvas?.renderedMessageIds));
  for(const {id} of lanes){
    const signal=input.signals.get(id), hist=owner.roles?.[id]?.history;
    const check=reviews.roles?.[id], d=check?.diagnostics, metrics=d?.workload;
    const details=options.reportDetails?.(id,signal)||[];
    const queue=reportArray(input.health?.execution_timeline)
      .filter(x=>x?.specialist===id||(!x?.specialist&&x?.kind==='assessment'&&id==='ob1'))
      .map(x=>({run:reportNumber(x.run_id),state:reportCode(x.state),at:date(x.queued_at),started:date(x.started_at),
        finished:date(x.finished_at),pickup:reportNumber(x.pickup_seconds),waiting:reportNumber(x.waiting_seconds)}));
    roles.set(id,{details:details.slice(0,70).map(([k,v])=>[clean(k,90),clean(String(v),420)]),
      coverage:reportCode(check?.coverage),found:reportNumber(d?.findings??check?.found),history:reportCode(hist?.state),scope:reportCode(hist?.scope),
      tasks:reportArray(hist?.rows).slice(0,5).map(reportTask),queue,checks:reportArray(d?.recent||check?.recent_checks).slice(0,5)
        .map(r=>({at:reportNumber(r.at)*1000||date(r.at),coverage:reportCode(r.coverage),ms:reportNumber(r.ms),found:reportNumber(r.found)})),
      running:reportNumber(metrics?.running),waiting:reportNumber(metrics?.waiting),due:date(check?.due),checked:date(check?.checked),
      wait:reportNumber(d?.coverage_wait_seconds),handoff:!!check?.awaiting_ob1,review:reportCode(owner.roles?.[id]?.state),
      ob1:reportNumber(d?.assessment_run_id),intro:clean(reviews.onboarding?.[id]?.label),
      posts:[],decisions:[]});
  }
  for(const row of reportArray(owner.items).slice(0,64)){
    if(!roles.has(row?.role)||!/^[a-f0-9]{12}$/.test(row?.id))continue;
    const channels=row.channels;
    roles.get(row.role).decisions.push({id:row.id,role:row.role,at:reportNumber(row.at)*1000,
      summary:clean(row.summary,260),message:reportNumber(row.message),priority:reportCode(row.priority),
      route:reportCode(row.route),response:reportCode(row.response),outcome:reportCode(row.outcome),work:reportCode(row.execution),
      verified:row.verified===true,kind:reportCode(row.kind),due:reportNumber(row.review?.due)*1000,
      why:reportCode(row.review?.reason),bell:reportCode(channels?.bell),voice:reportCode(channels?.voice),
      main:reportArray(channels?.main_push).map(reportCode).filter(Boolean).join(', ')||reportCode(channels?.main_reason),
      phone:reportArray(channels?.phone_push).map(reportCode).filter(Boolean).join(', ')||reportCode(channels?.phone_reason)});
  }
  for(const p of [...reportArray(e.card_history),...reportArray(e.recent_posts)]){
    const role=p?.specialist||(p?.source==='gmail'?'gmail':null);
    if(!roles.has(role)||!reportNumber(p.message_id))continue;
    roles.get(role).posts.push({message:p.message_id,run:reportNumber(p.run_id),at:date(p.at),rendered:rendered.has(p.message_id),
      state:reportCode(p.delivery||p.display),kind:reportCode(p.result||p.kind||p.source),copy:reportCode(p.copy)});
  }
  return roles;
}

function reportTask(t){
  if(!/^(?:workflow|execution):[1-9]\d*$/.test(t?.id))return null;
  const item={id:t.id,title:clean(t.title,140),receipt:t.receipt===true,conflict:t.clock_conflict===true};
  for(const k of ['run_id','action_id','attempt','started_epoch','updated_epoch','created_epoch','last_engagement_epoch',
    'retry_epoch','lease_expires_epoch','pickup_seconds','calls','tokens','measured','max_ms','cost'])item[k]=reportNumber(t[k]);
  for(const k of ['phase','state','assignment_reason','delivery','failed_step','failure_code','search_failure'])item[k]=reportCode(t[k]);
  if(t.storage)item.storage=[reportCode(t.storage.code),reportCode(t.storage.reference),reportNumber(t.storage.database_code)].filter(Boolean).join(' · ');
  return item;
}

const profileNames={profile_visit:'Profile visit',profile_message:'Profile chat',profile_call:'Profile call'};
const profileBlock={
  feed_missing:'No saved Main Feed at posting time.',feed_changed:'This Chat no longer matched Main Feed at posting time.',
  enqueue_failed:'The queue write failed. Check the notification worker and database in DDD.',
  queue_unavailable:'The notification queue was unavailable. Check the installed database version.',
  unlinked:'No linked Chat card. Older visits can predate visit tracking.'
};
const profileReasons={
  owner_off:'Main Feed alerts were off for this phone.',phone_off:'The phone had notifications turned off.',
  no_subscription:'No active subscription.',source_unavailable:'The worker could not verify the original source.',
  outbox_missing:'A handoff was recorded but the delivery record is unavailable.',waiting:'Waiting for the worker.',
  grant_changed:'Permission changed before delivery.',display_failed:'The app could not display this notification.',
  preview_failed:'The app could not retrieve the preview.',worker_retry:'The worker will check again.',
  expired:'Subscription expired.',key_changed:'The subscription key changed.',renew:'Renew the subscription.'
};
const profileStages={queued:'Queued',sending:'Sending',retry:'Retry scheduled',uncertain:'Delivery uncertain',
  accepted:'Provider accepted',shown:'App accepted for display',opened:'Opened',skipped:'Skipped',expired:'Expired',
  failed:'Failed',cancelled:'Cancelled',not_displayed:'Display failed',suppressed:'Suppressed',unknown:'Unknown'};
function profileDelivery(raw){
  if(!raw||!['ready','partial','unavailable','main_feed_only'].includes(raw.status))return null;
  const result={status:raw.status,phones:reportNumber(raw.phones),enabled:reportNumber(raw.enabled),browsers:reportNumber(raw.browsers),events:[]};
  if(!['ready','partial'].includes(raw.status))return result;
  for(const event of reportArray(raw.events).slice(0,25)){
    if(!event||!Object.hasOwn(profileNames,event.kind))continue;
    const e={kind:event.kind,message_id:reportNumber(event.message_id),posted:reportNumber(event.posted),
      recorded:reportNumber(event.recorded),block:Object.hasOwn(profileBlock,event.block)?event.block:'',routes:[]};
    for(const route of reportArray(event.routes).slice(0,24)){
      if(!['browser','owner'].includes(route?.channel))continue;
      const r={channel:route.channel,stage:Object.hasOwn(profileStages,route.stage)?route.stage:'unknown',
        trace:typeof route.trace==='string'&&/^[a-f0-9]{10}$/.test(route.trace)?route.trace:''};
      if(Object.hasOwn(profileReasons,route.reason)||['no_browser','unavailable','delivery_disabled','transport_unavailable',
        'provider_rejected','subscription_gone','timeout','source_missing','source_expired','source_changed','not_current','no_match','off'].includes(route.reason))r.reason=route.reason;
      for(const k of ['number','created','worker','attempt','queued','accepted','shown','opened','expires','retry','failed','attempts','http']){
        const n=reportNumber(route[k]);if(n!==null)r[k]=n;
      }
      e.routes.push(r);
    }
    result.events.push(e);
  }
  return result;
}


// One top-layer dialog. Neither inspection nor paging acknowledges work or dispatches an alert.
function roleInspector(panel,options,roster,signal,showDetails){
  const modal=el('dialog','ddd-role');
  modal.setAttribute('aria-labelledby','ddd-role-title');
  modal.innerHTML='<header><div class="dr-heading"><div><small>DDD &nbsp; / &nbsp; Specialist report</small><h2 id="ddd-role-title"></h2></div>'+
    '<select aria-label="Switch specialist"></select><button type="button" data-r="close" aria-label="Close specialist report">×</button></div>'+
    '<div class="dr-status"></div><nav aria-label="Report sections"></nav></header>'+
    '<div class="dr-controls"><input type="search" placeholder="Find a run, decision or issue" aria-label="Search loaded records">'+
    '<select aria-label="Time range"><option value="0">All loaded</option><option value="1">Last hour</option><option value="6">6 hours</option><option value="24">Day</option><option value="168">Week</option></select>'+
    '<button type="button" data-r="refresh">Refresh</button><button type="button" data-r="export">Export</button></div>'+
    '<div class="dr-note" role="status"></div><div class="dr-content" tabindex="0"></div>';
  const q=s=>modal.querySelector(s), role=q('select'), search=q('input'), range=q('.dr-controls select'), body=q('.dr-content');
  const pages=['Overview','Activity','Tasks','Reports & outputs','OB1 decisions','Errors & recovery','Analytics','Evidence','Delivery','Continuous activity'];
  const button=(label,key)=>{const b=el('button','',label);b.type='button';b.dataset.r=key;return b;};
  const when=t=>t>0&&t<8640000000000000?new Date(t).toLocaleString():'Unknown time';
  const sec=n=>n===null||n===undefined?'—':(n>=60?Math.floor(n/60)+'m ':'')+n%60+'s';
  const val=(title,v)=>v||v===0?title+' '+v:'';
  const line=parts=>parts.filter(x=>x||x===0).join(' · ');
  const count=(n,noun)=>n+' '+noun+(n===1?'':'s');
  function mergedTasks(recent,history){
    const map=new Map();
    for(const t of [...history,...recent])if(t){
      const saved=map.get(t.id);
      if(!saved){map.set(t.id,t);continue;}
      if(t.updated_epoch<saved.updated_epoch)continue;
      // The live five carry the latest status. Keep the timings and usage from the paged read.
      const row={...t};
      for(const k of ['started_epoch','pickup_seconds','calls','measured','tokens','max_ms','cost'])
        row[k]??=saved[k];
      row.conflict=!!(t.conflict||saved.conflict);
      map.set(t.id,row);
    }
    return [...map.values()];
  }
  const label=k=>nice(k)||'Unknown';
  const tabs=pages.map((p,i)=>button(p,'tab'+i));
  q('nav').append(tabs[0],tabs[8],tabs[9],...tabs.slice(1,8));
  for(const {name,id} of roster)role.add(new Option(name,id));
  panel.append(modal);
  let frame,origin,tab=0,selectedExchange='',delivery=null,request,older=[],records=[],cursor=null,stamp='',last=0,mode='',status='',blocked=false;
  const names=new Map(roster.map(x=>[x.id,x.name]));
  const reset=()=>{request?.abort();request=null;selectedExchange='';delivery=null;cursor=null;records=[];older=[];stamp='';last=0;status='';blocked=false;};
  function note(){
    q('.dr-note').textContent=line([mode==='Replay'?'Recorded frame only':status, tab!==9&&cursor?'More history available':'',
      tab!==9&&last?'History checked '+when(last):'', 'Times shown in '+Intl.DateTimeFormat().resolvedOptions().timeZone]);
  }
  function draw(){
    const id=role.value,lane=frame?.byId.get(id),data=frame?.roles?.get(id);
    if(!lane)return;
    const name=lane.name, all=id==='ob1';
    q('h2').textContent=name;
    q('.dr-status').textContent=line([mode,lane.label,when(frame.now),'Chat '+options.conversationId]);
    q('[data-r=refresh]').disabled=mode==='Replay';
    tabs[8].hidden=id!=='profile';
    search.placeholder=tab===9?'Find a role, handoff or outcome':'Find a run, decision or issue';
    tabs.forEach((b,i)=>b.setAttribute('aria-pressed',String(tab===i)));
    const focused=body.contains(document.activeElement)?document.activeElement.dataset.role:null;
    body.replaceChildren();note();
    if((!data&&!(tab===9&&frame.loop))||blocked){
      body.append(el('p','dr-warning',blocked?'Report access changed. Refresh the current Chat.':'Waiting for a verified Chat snapshot.'));return;
    }
    const text=search.value.toLowerCase().trim(),from=Number(range.value)>0?frame.now-Number(range.value)*3600000:0;
    const matches=(v,t)=>t>=from&&(!text||JSON.stringify(v).replaceAll('_',' ').toLowerCase().includes(text)||JSON.stringify(v).toLowerCase().includes(text));
    const tasks=mergedTasks(data?.tasks||[],older).filter(t=>matches(t,1000*t.updated_epoch)).sort((a,b)=>b.created_epoch-a.created_epoch);
    const decisions=(!data?[]:all?[...frame.roles.values()].flatMap(x=>x.decisions):data.decisions).filter(d=>matches(d,d.at)).sort((a,b)=>b.at-a.at);
    const issues=frame.issues.filter(i=>i.type===id&&matches(i,i.at));
    const posts=(data?.posts||[]).filter(p=>matches(p,p.at));
    const ledger=records.filter(r=>matches(r,r.observed_epoch*1000));
    const checks=(data?.checks||[]).filter(c=>matches(c,c.at));
    const queue=(data?.queue||[]).filter(r=>matches(r,r.at));
    const section=(title,sub='')=>{body.append(el('h3','',title));if(sub)body.append(el('p','dr-sub',sub));};
    const card=(title,meta,desc='',tone='')=>{
      const c=el('article','dr-card '+tone);c.append(el('strong','',title));
      if(meta)c.append(el('small','',meta));if(desc)c.append(el('p','',desc));body.append(c);return c;
    };
    const facts=(c,rows)=>{
      const dl=el('dl','');
      for(const [k,v] of rows)if(v||v===0)dl.append(el('dt','',k),el('dd','',String(v)));
      if(dl.childElementCount)c.append(dl);
    };
    const metrics=entries=>{
      const row=el('div','dr-metrics');for(const [k,n] of entries){
        const c=el('div','');c.append(el('small','',k),el('b','',String(n??'—')));row.append(c);
      }body.append(row);
    };
    const trace=task=>line([task.id,task.action_id?'Action '+task.action_id:'',val('Attempt',task.attempt),label(task.state),nice(task.phase)]);
    const renderTask=t=>{
      const c=card(t.title||t.id,trace(t),line([nice(t.failed_step),nice(t.failure_code),nice(t.search_failure),t.storage,
        t.conflict?'Clock conflict. Elapsed time excluded.':'']),t.failure_code?'dr-alert':'');
      facts(c,[['Created',t.created_epoch&&when(t.created_epoch*1000)],['First claim',t.started_epoch?when(t.started_epoch*1000):''],
        ['Pickup',t.pickup_seconds!==null?sec(t.pickup_seconds):''],['Updated',when(t.updated_epoch*1000)],
        ['Result',line([t.receipt?'Matching receipt':'',nice(t.delivery)])],['Retry eligible',t.retry_epoch?when(t.retry_epoch*1000):''],
        ['Owner action',t.last_engagement_epoch?when(t.last_engagement_epoch*1000):'No explicit decision linked'],
        ['Usage',line([val('Calls',t.calls),val('Tokens',t.tokens),t.max_ms!==null?'Longest call '+t.max_ms+' ms':''])]]);
    };
    const renderIssue=i=>{
      const c=card(i.title+' · '+i.state,when(i.at),i.detail,i.recovered?'':'dr-alert');
      facts(c,[...i.facts,['Impact',i.impact],['Next',i.next]]);
    };
    if(tab===9){
      const loop=frame.loop;
      if(!loop){card('Continuous activity unavailable','No verified worker snapshot for this Chat.');return;}
      const time=n=>n?when(n*1000):'';
      const describe=k=>Object.hasOwn(loop.labels,k)?loop.labels[k]:nice(k);
      const timing=(n,start)=>!n?'':line([time(n),start&&n>=start?sec(n-start)+' after send':'']);
      const r=loop.roles[id];
      const results=loop.exchanges.filter(x=>(!selectedExchange||x.id===selectedExchange)&&(all||id===x.from||id===x.to)&&matches([x,handoffRoute(x,names),describe(x.reason),handoffResult(x,loop)],handoffUpdated(x)*1000));
      const handoffs=()=>{
        if(selectedExchange)body.append(button('Show all handoffs','clear-exchange'));
        else section('Recorded handoffs · '+results.length,all?'All visible roles, latest updates first.':'Incoming and outgoing, latest updates first.');
        if(!results.length)body.append(el('p','dr-empty','No matching handoffs in this snapshot.'));
        for(const x of results){
          const c=card(handoffRoute(x,names),line([nice(x.kind),handoffResult(x,loop),x.id]),x.purpose);
          facts(c,[['Why',describe(x.reason)],['Items',x.count],['Sent',time(x.at)],[x.to==='ob1'?'Rule receipt':'Received',timing(x.received,x.at)||'No receipt recorded'],
            ['Completed',timing(x.completed,x.at)||'No completion recorded'],['Run',x.run_id||''],
            ['Offered to OB1',x.offered_run?'Run '+x.offered_run:''],['Verified comparison',x.compared_run?'Run '+x.compared_run:'']]);
        }
      };
      if(text||selectedExchange)handoffs();
      const worker=card('Continuous activity · '+nice(loop.status),
        line([loop.origin?'Worker · '+nice(loop.origin):'',loop.at?'Last check '+time(loop.at):'No worker check recorded']),
        'Arrows show recorded handoffs. Lines from waveforms show active work. Rule checks run independently of model calls.',
        loop.fault||['stale','late','unavailable'].includes(loop.status)?'dr-alert':'');
      if(loop.observed)facts(worker,[['Last verified',when(date(loop.observed))],
        ['Scope',loop.status==='checkpoint'?'Worker checkpoint only. Full dashboard pending.':'Historical reading. Waiting for a new snapshot.']]);
      facts(worker,[['Started',time(loop.began)],['Cycles',loop.cycles],['Chat presence',loop.presence==='away'?'No recent Chat presence':
        loop.presence==='recent'?'Recent Chat presence':'Unknown'],['Worker issue',nice(loop.fault)]]);
      if(r){
        section(name+' · Latest rule check',time(r.at)||'No check recorded');
        const c=card(describe(r.action)||'No action recorded',describe(r.reason),'',r.action==='blocked'?'dr-alert':'');
        facts(c,[['Next check',time(r.next)||'No time recorded'],['Coverage',nice(r.coverage)],['Findings',r.found],['Pending inputs',r.inbox],
          ['Work',line([val('Queued',r.waiting),val('Running',r.running),val('Expired',r.expired),val('Paused',r.paused)])],
          ['Last change',time(r.last_change)],['Last inspection',time(r.last_inspection)],['Latest OB1 model receipt',time(r.last_ob1)||'No receipt recorded']]);
        if(r.review_at)facts(c,[['OB1 review',line([nice(r.review_state),time(r.review_at)])],['Peer',names.get(r.review_peer)]]);
        section('Totals since joining the loop','Away cycles had no recent Chat presence. See Analytics for model usage by task.');
        metrics([['Rule cycles',r.cycles],['Away cycles',r.away_cycles],['Inspections',r.inspections],['Changes',r.changes],
          ['Blocked cycles',r.blocked],['Sent',r.sent],['Received',r.received],...(r.model_calls!==null?[['Model calls',r.model_calls],['Tokens',r.tokens]]:[])]);
      }else body.append(el('p','dr-empty','No current loop record for '+name+'.'));
      if(all&&!selectedExchange){
        const items=[...names].filter(([key,title])=>loop.roles[key]&&matches([key,title,loop.roles[key]],loop.roles[key].at*1000));
        section('Role checks · '+items.length,'Select a role to see its reasons, timings and handoffs.');
        const grid=el('div','dr-loop-grid');
        for(const [key,title] of items){
          const row=loop.roles[key],b=button('','loop-role');b.dataset.role=key;
          b.append(el('strong','',title),el('span','',describe(row.action)||'No action recorded'),
            el('small','',line([row.at?time(row.at):'',val('Sent',row.sent),val('Received',row.received)])));
          grid.append(b);
        }
        body.append(grid);
        if(focused)[...grid.children].find(b=>b.dataset.role===focused)?.focus({preventScroll:true});
      }
      if(!selectedExchange){
        const relevant=x=>all||id===x.role||id===x.peer;
        const waiting=(loop.dispatch||[]).filter(x=>relevant(x)&&(!text||matches(x,frame.now)));
        if(waiting.length){
          section('Dispatch queue · '+waiting.length,loop.more?'More work exists outside this sample.':'Age starts at creation. A job may have been held before becoming due.');
          for(const job of waiting){
            const c=card(names.get(job.role)+' · Run '+job.run,nice(job.reason));
            facts(c,[['Age',job.age===null?'Unknown':sec(job.age)],['Past due',job.due===null?'':sec(job.due)],
              ['Scheduled',time(job.due_at)],['Attempts',job.attempts]]);
          }
        }
        const audit=loop.management;
        if(audit){
          const jobs=audit.assignments.filter(x=>relevant(x)&&matches(x,x.at*1000));
          const actions=audit.actions.filter(x=>relevant(x)&&matches(x,Math.max(x.at,x.resolved||0)*1000));
          section('OB1 follow-through',line([time(audit.at),audit.behind?'Previous worker turn':'',
            audit.partial?'Incomplete evidence':'',audit.omitted?audit.omitted+' older assignments outside this view':'']));
          for(const action of actions){
            const c=card(line([names.get(action.role),nice(action.action),nice(action.status)]),line([time(action.at),nice(action.code)]));
            facts(c,[['Peer',names.get(action.peer)],['Run',action.run],['Resolved',time(action.resolved)]]);
          }
          for(const job of jobs){
            const c=card(names.get(job.role)+' · Run '+job.run,line([nice(job.status),time(job.at)]));
            facts(c,[['OB1 assessment',job.assessment?'Run '+job.assessment:''],['Created',time(job.start)],
              ['Attempts',job.attempts],['Output',nice(job.output)],['Chat',line([nice(job.delivery),nice(job.reason),time(job.posted_at)])]]);
          }
          if(!actions.length&&!jobs.length)body.append(el('p','dr-empty','No matching assignments or interventions in this snapshot.'));
        }
      }
      if(!text&&!selectedExchange)handoffs();
      return;
    }
    if(tab===8&&id==='profile'){
      section('Profile delivery timeline','Up to 25 recent events in the saved Main Feed. Refresh to check for new receipts.');
      if(mode==='Replay'){card('Live evidence only','Exit replay to check delivery.');return;}
      if(!delivery||delivery.status==='unavailable'){card(last?'Delivery records unavailable':'Waiting for delivery records',status||'Check the current Profile report again.');return;}
      if(delivery.status==='main_feed_only'){card('Open Main Feed','Delivery history is available in the private Main Feed only.');return;}
      if(delivery.status==='partial')body.append(el('p','dr-warning','Some delivery records could not be read. Counts may be incomplete.'));
      // A message number must never match part of an internal epoch. Keep
      // the selected date window while searching the visible event details.
      const messageQuery=text.match(/^(?:(?:chat )?message +|#)?([0-9]+)$/);
      const events=delivery.events.filter(e=>{
        const stamp=1000*(e.posted||e.recorded);
        if(messageQuery)return stamp>=from&&e.message_id>0&&String(e.message_id)===messageQuery[1];
        return matches([e.kind,profileNames[e.kind],e.block,profileBlock[e.block],
          ...e.routes.map(r=>[r.channel,r.number,r.stage,profileStages[r.stage],r.reason,
            profileReasons[r.reason],r.trace,r.http?'HTTP '+r.http:''])],stamp);
      });
      const phones=events.flatMap(e=>e.routes).filter(r=>r.channel==='owner');
      metrics([['Events',events.length],['Phone approvals on',delivery.enabled+' / '+delivery.phones],['Phone display receipts',phones.filter(r=>r.shown).length],['Phone opens',phones.filter(r=>r.opened).length]]);
      section('From visit to notification',line([delivery.enabled?'Only current phone approvals are included':'No current owner phone approval. Check Notifications in Activity Center',
        count(delivery.browsers,'registered browser')+' now','Provider acceptance alone cannot confirm a phone displayed the alert.']));
      if(!events.length)body.append(el('p','dr-empty','No matching Profile events in this window.'));
      for(const e of events){
        const missing=!e.routes.some(r=>r.channel==='owner');
        const explanation=profileBlock[e.block]||(missing?'No matching owner phone record for the current approvals.':'');
        const c=card(profileNames[e.kind],line([when((e.posted||e.recorded)*1000),e.message_id?'Chat message '+e.message_id:'']),explanation,e.block||missing?'dr-alert':'');
        const list=el('ol','dr-timeline');
        const add=(time,title,detail)=>{
          const li=el('li','');if(time)li.append(el('small','',when(time*1000)));li.append(el('strong','',title));
          if(detail)li.append(el('span','',detail));list.append(li);
        };
        if(e.recorded)add(e.recorded,'Activity recorded');
        if(e.posted)add(e.posted,'Posted in Main Feed');
        for(const r of e.routes){
          const name=(r.channel==='owner'?'Owner phone ':'Browser ')+r.number;
          add(0,name+' · '+profileStages[r.stage],line([profileReasons[r.reason]||nice(r.reason||''),r.trace?'Trace '+r.trace:'',val('Attempts',r.attempts),val('HTTP',r.http)]));
          for(const [key,title] of [['created','Alert captured'],['worker','Worker checked'],['queued','Queued'],['attempt','Send attempt'],
            ['accepted','Provider accepted'],['shown','App accepted for display'],['opened','Opened'],['failed','Display failed'],['retry','Next retry']]){
            if(r[key])add(r[key],title,r[key]>=e.posted&&e.posted?sec(r[key]-e.posted)+' after post':'');
          }
        }
        if(list.childElementCount)c.append(list);
      }
      return;
    }

    if(tab===0){
      metrics([['Running at check',data.running],['Waiting',data.waiting],['Findings',data.found],['Needs review',issues.filter(i=>!i.recovered).length]]);
      if(id==='profile')body.append(button('View delivery timeline','tab8'));
      section('Current work',line([label(data.review||lane.state),nice(data.coverage),data.intro]));
      const c=card(lane.work||lane.label,line([lane.next, data.wait?'Full inspection overdue by '+sec(data.wait):'']));
      facts(c,data.details.filter(([k])=>['Last attempt','Last verified inspection','Worker','Next inspection due','Cause','Retry','Handoff','Assignment','Next review','Work phase','Current job','Last task activity','Latest assignment'].includes(k)||k.startsWith('Coverage · ')));
      if(issues.some(i=>!i.recovered))renderIssue(issues.find(i=>!i.recovered));
      if(all){
        section('Specialist handoffs','Select a specialist to inspect its activity. Counts reflect the latest available inspection.');
        for(const r of frame.lanes.filter(x=>x.id!=='ob1')){
          const d=frame.roles.get(r.id);
          const b=button(r.name+' · '+r.label,'role');b.dataset.role=r.id;
          const c=card('',line([nice(d.review),nice(d.coverage),val('Waiting',d.waiting),d.wait?'Coverage due '+sec(d.wait):'',val('Decisions',d.decisions.length)]));
          c.firstChild.replaceWith(b);
        }
      }else{
        section('Most recent assignments',tasks.length?'':'No matching workflow in this view.');
        tasks.slice(0,2).forEach(renderTask);
      }
    }
    if(tab===1){
      section('Timeline','Recorded stages in local time. Blank intervals have no observation.');
      const events=[];
      const add=(at,kind,detail)=>{if(at&&at>=from)events.push({at,kind,detail});};
      for(const t of tasks){
        add(t.created_epoch*1000,'Queued',t.id+' · '+t.title);
        add(t.started_epoch*1000,'First claim',line([t.id,t.pickup_seconds!==null?'Pickup '+sec(t.pickup_seconds):'']));
        add(t.updated_epoch*1000,label(t.state),trace(t));
        add(t.last_engagement_epoch*1000,'Owner decision',t.id);
      }
      for(const r of queue)if(!tasks.some(t=>t.run_id===r.run)){
        add(r.at,'Queued','Run '+r.run+' · '+label(r.state));add(r.started,'First claim','Run '+r.run+' · '+sec(r.pickup));
        add(r.finished,'Finished','Run '+r.run);
      }
      for(const c of checks)add(c.at,'Inspection',line([nice(c.coverage),val('Found',c.found),c.ms!==null?c.ms+' ms':'']));
      for(const i of issues)add(i.at,i.state,i.title+' · '+i.detail);
      for(const d of decisions)add(d.at,'Decision',names.get(d.role)+' · '+d.id+' · '+label(d.route));
      for(const p of posts)add(p.at,'Chat card','Message '+p.message+' · '+nice(p.kind));
      for(const r of ledger){add(r.observed_epoch*1000,label(r.kind),nice(r.status));add(r.ob1_epoch*1000,'OB1 received',nice(r.kind));}
      const list=el('ol','dr-timeline');
      for(const x of events.sort((a,b)=>b.at-a.at)){
        const li=el('li','');li.append(el('small','',when(x.at)),el('strong','',x.kind),el('span','',x.detail));list.append(li);
      }
      if(list.childElementCount)body.append(list);
    }
    if(tab===2){
      section('Tasks and questions',line([tasks.length+' matching',data.history?'Recent history '+label(data.history):'History unavailable',data.intro]));
      for(const t of tasks)renderTask(t);
      for(const r of queue)if(!tasks.some(t=>t.run_id===r.run))
        card('Run '+r.run+' · '+label(r.state),when(r.at),line([r.waiting!==null?'Waiting '+sec(r.waiting):'',r.pickup!==null?'Pickup '+sec(r.pickup):'']));
    }
    if(tab===3){
      section('Reports and saved outputs','Only verified metadata is shown. Open the original Chat or source for private content.');
      for(const p of posts)card('Message '+p.message+' · '+label(p.kind||'specialist update'),line([when(p.at),p.run?'Run '+p.run:'']),
        line([nice(p.state),nice(p.copy),p.rendered?'Loaded in this Chat view':'Outside the current view']));
      for(const r of ledger)card(label(r.kind)+' · '+label(r.status),line([when(r.observed_epoch*1000),val('Items',r.item_count),r.run_id?'Run '+r.run_id:'',r.message_id?'Message '+r.message_id:'']),
        line([r.ob1_epoch?'OB1 received '+when(r.ob1_epoch*1000):'',r.superseded?'Superseded':'','Retained through '+when(r.expiry_epoch*1000)]));
      for(const d of decisions)if(d.verified||d.message)card(names.get(d.role)+' · '+(d.message?'Message '+d.message:'Verified output'),d.id+' · '+label(d.route),d.summary);
      for(const t of tasks)if(t.delivery||t.state==='completed'||t.state==='step_completed')
        card(t.title||t.id,trace(t),line([nice(t.delivery),t.receipt?'Receipt matched':'']));
    }
    if(tab===4){
      section('OB1 decisions',count(decisions.length,'decision')+' across '+count(new Set(decisions.map(d=>d.role)).size,'role')+' in the latest review. Private decisions can still have pending work.');
      for(const d of decisions){
        const c=card(names.get(d.role)+' · '+label(d.route),line([when(d.at),d.id,nice(d.priority),nice(d.kind)]),d.summary);
        facts(c,[['Decision',line([nice(d.response),nice(d.outcome),nice(d.why)])],['Preparation',line([nice(d.work),d.verified?'Verified':''])],
          ['Reconsider',d.due?when(d.due):''],['Chat',d.message?'Message '+d.message:''],['Channels',line([val('Bell',d.bell),val('Voice',d.voice),val('Main',d.main),val('Phone',d.phone)])]]);
      }
    }
    if(tab===5){
      section('Errors and recovery','Failed attempts remain in history. Only a linked successor can verify completion of a failed assignment.');
      const cause=data.details.filter(([k])=>/Cause|failure|Coverage ·|Retry|Last attempt|Worker|Next review/.test(k));
      if(cause.length&&data.coverage!=='ready')facts(card('Source inspection',label(data.coverage)),cause);
      for(const i of issues)renderIssue(i);
      for(const t of tasks)if((t.failure_code||t.state==='failed')&&!issues.some(i=>i.run===t.run_id))renderTask(t);
      for(const p of posts)if(p.copy&&!['sealed','not_required'].includes(p.copy))card('Saved copy · '+label(p.copy),'Message '+p.message,nice(p.state),'dr-alert');
    }
    if(tab===6){
      const final=tasks.filter(x=>['completed','step_completed','failed'].includes(x.state)),failed=final.filter(t=>t.state==='failed');
      const measured=tasks.filter(t=>!t.conflict);
      const pickup=measured.filter(t=>t.pickup_seconds!==null).map(t=>t.pickup_seconds);
      const paid=tasks.filter(t=>t.measured>0),sum=(rows,k)=>rows.reduce((n,r)=>n+(r[k]||0),0);
      section('Performance', count(tasks.length,'loaded task')+' and '+count(checks.length,'retained inspection')+'. Failure rates exclude unfinished tasks.');
      metrics([['Failed / terminal',failed.length+' / '+final.length],['Confirmed outputs',decisions.filter(x=>x.verified).length],
        ['Posts loaded',posts.filter(x=>x.rendered).length+' / '+posts.length],['Clock conflicts',tasks.length-measured.length]]);
      for(const [name,values,unit] of [['Queue to claim',pickup,'s'],['Inspection',checks.map(r=>r.ms).filter(v=>v!==null),'ms'],
        ['Longest provider request per job',tasks.map(t=>t.max_ms).filter(v=>v!==null),'ms']]){
        values.sort((a,b)=>a-b);
        const pct=p=>values.length?values[Math.ceil(values.length*p)-1]+unit:'—';
        card(name,count(values.length,'observation'),'Median '+pct(.5)+' · p95 '+pct(.95)+' · Maximum '+pct(1));
      }
      section('Usage','Only matched, measured workflow usage. Missing billing data is unknown.');
      metrics([['Calls',tasks.some(t=>t.calls!==null)?sum(tasks,'calls'):null],['Measured calls',paid.length?sum(paid,'measured'):null],
        ['Tokens',paid.length?sum(paid,'tokens'):null],['Estimated USD',paid.some(t=>t.cost!==null)?(sum(paid,'cost')/1e6).toFixed(5):null]]);
      section('Outcomes','Select a status to filter the task history.');
      for(const state of new Set(tasks.map(t=>t.state).filter(Boolean))){
        const n=tasks.filter(t=>t.state===state).length;
        const bar=button(label(state)+' · '+n,'filter');bar.dataset.filter=state;
        const m=el('meter','');m.min=0;m.max=tasks.length;m.value=n;bar.append(m);body.append(bar);
      }
    }
    if(tab===7){
      section('Inspection evidence','Current Chat · '+frame.status+' · '+when(frame.now));
      facts(card(name,lane.label,lane.work),data.details);
      for(const row of queue)card('Run '+row.run+' · '+label(row.state),when(row.at),line([row.started?'Claim '+when(row.started):'',
        row.pickup!==null?'Pickup '+sec(row.pickup):'',row.waiting!==null?'Waiting '+sec(row.waiting):'']));
      body.append(button('Open classic diagnostics','classic'));
    }
    if(tab!==0&&!body.querySelector('article,ol,.dr-metrics'))body.append(el('p','dr-empty','No matching records in the loaded window.'));
    if(cursor&&mode!=='Replay')body.append(button('Load older records','older'));
    if(mode!=='Replay'&&!cursor&&last)body.append(el('small','dr-end','End of retained task and journal pages. Decisions, cards and inspections use their own recent windows.'));
  }

  async function read(next=false){
    if(mode==='Replay'||!options.reportPage||!options.conversationId||!modal.open||!frame?.roles)return;
    request?.abort();
    const mine=new AbortController(),id=role.value, timer=setTimeout(()=>mine.abort(),10000);
    request=mine;status='Checking saved history…';note();
    try{
      const page=await options.reportPage(id,next?cursor:null,mine.signal);
      if(request!==mine||mine.signal.aborted||!modal.open||role.value!==id)return;
      if(page.state==='restricted'||(next&&stamp!==page.scope)){
        reset();blocked=true;draw();return;
      }
      stamp=page.scope;
      const extra=page.rows.map(reportTask).filter(Boolean);
      const journal=page.records.map(r=>({id:reportNumber(r.id),kind:reportCode(r.kind),status:reportCode(r.status),
        item_count:reportNumber(r.item_count),observed_epoch:reportNumber(r.observed_epoch),expiry_epoch:reportNumber(r.expiry_epoch),
        ob1_epoch:reportNumber(r.ob1_epoch),run_id:reportNumber(r.run_id),message_id:reportNumber(r.message_id),superseded:r.superseded===1}));
      older=next?older.concat(extra):extra;records=next?records.concat(journal):journal;
      if(!next)delivery=id==='profile'?profileDelivery(page.profile):null;
      last=page.observed*1000;cursor=page.next;
      status=page.state==='partial'?'Partial history · '+reportArray(page.issues).map(reportCode).map(nice).join(', '):'';
      const y=body.scrollTop;draw();body.scrollTop=y;
    }catch(err){
      if(request!==mine||!modal.open)return;
      if(err.message==='changed'||err.message==='access'){reset();blocked=true;draw();return;}
      status='History check unavailable. Showing the dashboard snapshot. Refresh to retry.';
      delivery=null;older=[];records=[];cursor=null;last=0;draw();
    }finally{clearTimeout(timer);if(request===mine)request=null;}
  }
  function select(id,first=false,loop=false,exchange=''){
    reset();role.value=id;selectedExchange=exchange;search.value='';range.value='0';
    tab=loop?9:first&&frame.byId.get(id)?.state==='error'?5:0;
    body.scrollTop=0;draw();if(tab!==9)void read();
  }
  function close(){if(modal.open)modal.close();reset();body.replaceChildren();frame=null;}
  modal.addEventListener('cancel',event=>{event.preventDefault();event.stopPropagation();close();});
  modal.addEventListener('close',()=>{
    if(modal.open)return;
    close();if(origin?.isConnected)origin.focus({preventScroll:true});origin=null;
  });
  modal.addEventListener('keydown',e=>{if(e.key==='Escape'){e.preventDefault();e.stopPropagation();close();}});
  role.addEventListener('change',()=>select(role.value,false,tab===9));
  search.addEventListener('input',()=>{selectedExchange='';body.scrollTop=0;draw();});
  range.addEventListener('change',()=>{body.scrollTop=0;draw();});
  modal.addEventListener('click',e=>{
    const b=e.target.closest('button[data-r]');if(!b||!frame)return;
    const k=b.dataset.r;
    if(k==='close')close();
    if(k==='refresh'){
      if(tab===9)options.refreshLoop?.();
      else void read();
    }
    if(k==='loop-role')select(b.dataset.role,false,true);
    if(k==='clear-exchange'){selectedExchange='';body.scrollTop=0;draw();body.focus();}
    if(k==='older'&&!request)void read(true);
    if(k==='role')select(b.dataset.role);
    if(k==='classic'){const id=role.value;origin=null;close();showDetails(id);}
    if(k==='filter'){search.value=b.dataset.filter;tab=2;draw();body.scrollTop=0;}
    if(k.startsWith('tab')){
      selectedExchange='';tab=Number(k.slice(3));draw();body.scrollTop=0;
      if(tab!==9&&!last&&!request&&!blocked)void read();
    }
    if(k==='export'){
      // Export a closed set of numeric and categorical fields; no human text, URLs, tokens or IDs of people.
      const d=frame.roles?.get(role.value);if(!d||blocked)return;
      const file={format:'vp3-ddd-role-v1',role:role.value,as_of:new Date(frame.now).toISOString(),mode,
        window_hours:Number(range.value),filter_active:!!search.value,more:!!cursor,history_checked:last,
        coverage:d.coverage,queue:d.queue,checks:d.checks,records,posts:d.posts,
        decisions:d.decisions.map(({summary,...r})=>r),
        tasks:mergedTasks(d.tasks,older).map(({title,...r})=>r),
        incidents:frame.issues.filter(i=>i.type===role.value).map(i=>({run:i.run,at:i.at,state:i.state,successor:i.recovered||null}))};
      if(role.value==='profile'&&delivery)file.profile=delivery;
      if(frame.loop)file.loop=loopExport(frame.loop,role.value);
      const a=el('a','');a.href=URL.createObjectURL(new Blob([JSON.stringify(file,null,2)],{type:'application/json'}));
      a.download='DDD-'+role.value+'-'+frame.now+'.json';a.click();setTimeout(()=>URL.revokeObjectURL(a.href),5000);
      status='Exported loaded records without private text. Display filters do not limit this export.';note();
    }
  });
  signal.addEventListener('abort',()=>{origin=null;close();modal.remove();},{once:true});
  return {
    open(id,current,replay,from,loop=false,exchange=''){
      origin=from;frame=current;mode=replay?'Replay':'Live';modal.showModal();select(id,true,loop,exchange);q('[data-r=close]').focus();
    },
    clearReplayLoop(){
      if(!modal.open||mode!=='Replay')return;
      frame.loop=null;selectedExchange='';if(tab===9)draw();
    },
    refresh(snapshot){
      if(!modal.open||mode==='Replay')return;
      const id=role.value;
      if(!snapshot.roles||frame?.roles?.get(id)?.scope!==snapshot.roles?.get(id)?.scope)reset();
      frame=snapshot;
      if(tab!==9&&body.contains(document.activeElement)&&snapshot.roles&&!blocked&&older.length){status='New observations available. Refresh to update this view.';note();return;}
      const y=body.scrollTop;draw();body.scrollTop=y;
      if(tab!==9&&!last&&!request&&!blocked)void read();
    }
  };
}


export function mount(panel,options) {
  const scope=new AbortController(), {signal}=scope;
  const header=panel.querySelector('.initiative-debug-header');
  const old=panel.querySelector('.initiative-debug-content');
  const title=header.querySelector('h2');
  const root=el('div','ddd-viz');
  const $=selector=>root.querySelector(selector);
  const action=name=>$('[data-do="'+name+'"]');
  root.innerHTML=layout();
  root.querySelectorAll('img').forEach(img=>{
    // A decorative portrait must never take down the activity graph or controls.
    img.addEventListener('error',()=>{
      img.style.visibility='hidden';
      img.parentElement.classList.add('ddd-no-portrait');
      options.assetIssue?.('portrait');
    },{signal,once:true});
    img.src=portrait;
  });
  if(!glyphs.Activity)options.assetIssue?.('icons');
  const badge=el('span','ddd-status');
  const mark=el('span','ddd-logo');
  mark.innerHTML='<svg viewBox="0 0 36 32" aria-hidden="true"><path fill="#009cf6" d="M1 2h8q4 0 6 4l5 10-6 13Z"/><path fill="#006bda" d="M14 29 25 6q2-4 6-4h4L22 29Z"/></svg>VP3';
  const tag=el('span','ddd-tag','DDD');
  title.prepend(mark);
  title.append(tag,badge);
  const iconsAdded=[];
  for (const [key,symbol] of Object.entries({refresh:'RefreshCw',copy:'Copy',download:'Download',close:'X'})) {
    const btn=header.querySelector('[data-initiative-debug-'+key+']');
    btn.setAttribute('aria-label',btn.textContent);
    btn.title=btn.textContent;
    btn.insertAdjacentHTML('afterbegin',icon(symbol));
    iconsAdded.push(btn.firstChild);
  }
  const back=el('button','ddd-return','Back to live view');
  back.type='button';
  back.hidden=true;
  header.querySelector('.initiative-debug-actions').prepend(back);
  panel.classList.add('ddd');
  old.hidden=true;
  old.before(root);
  const detail=el('dialog','ddd-inspect');
  detail.setAttribute('aria-labelledby','ddd-inspect-title');
  detail.innerHTML='<div class="ddd-row"><h3 id="ddd-inspect-title"></h3>'+control('dismiss','X','Close detail')+'</div><div class="ddd-inside"></div>';
  panel.append(detail);
  const reduced=window.matchMedia('(prefers-reduced-motion: reduce)');
  const roster=options.specialists.map(([id,name])=>({id,name})).sort((a,b)=>
    (firstRow.includes(a.id)?firstRow.indexOf(a.id):99)-(firstRow.includes(b.id)?firstRow.indexOf(b.id):99))
    .map((row,index)=>({...row,index}));
  const reports=roleInspector(panel,options,roster,signal,diagnostics);
  let productivity=null, loadingProductivity=false;
  async function showProductivity(button){
    if(loadingProductivity||signal.aborted||!options.live())return;
    stopPlayback();
    loadingProductivity=true;
    button.setAttribute('aria-busy','true');
    try{
      if(!productivity){
        const module=await import(asset('chat-ddd-productivity-v1.js'));
        if(signal.aborted||!options.live())return;
        productivity=module.createDashboard(panel,options,roster,signal,icon,id=>{
          const latest=frames.at(-1);
          if(options.live()&&latest?.roles?.has(id))reports.open(id,latest,false,button);
        });
      }
      if(!panel.querySelector('dialog[open]'))productivity.open(button);
    }catch{
      if(!signal.aborted&&options.live()&&!panel.querySelector('dialog[open]'))
        inspect({type:'ob1',title:'Productivity unavailable',detail:'Could not load the dashboard. Close this message and try again.'});
    }finally{
      button.removeAttribute('aria-busy');loadingProductivity=false;
    }
  }
  let current=null, paused=null, playing=false, timer=0, raf=0, animate=true;
  let frames=[], events=[], known=new Set(), filter='', seq=0;
  let lastSignature='', logItems=[];
  function requestDraw() {
    if (raf || signal.aborted) return;
    raf=requestAnimationFrame(()=>{ raf=0; drawWires(root,strip,current); });
  }
  const strip=slider(root,roster,requestDraw,reduced,signal);
  const observer=new ResizeObserver(()=>{ if (!signal.aborted && !root.hidden) {
    strip.resize(); if (current) timeline(root,frames,current,!paused,playing);
  }});
  for (const node of [root,strip.rail,$('.ddd-person'),$('.ddd-stage')]) observer.observe(node);
  const on=(node,type,fn)=>node.addEventListener(type,fn,{signal});
  function motionChange() {
    const off=reduced.matches || !animate;
    root.dataset.still=String(off);
    action('motion').setAttribute('aria-pressed',String(!off));
    action('motion').disabled=reduced.matches;
    action('motion').title=reduced.matches?'Motion reduced in device settings':'Animate waveforms and connections';
    strip.resize();
  }
  on(reduced,'change',motionChange);
  motionChange();
  // Load the editable model independently of the diagnostics. The original
  // portrait stays in place if a partial deploy or device cannot render it.
  let wire=null;
  import(asset('modules/ddd-wire-v1.js')).then(({mountWire})=>
    mountWire({root,panel,asset,options,signal,requestDraw})
  ).then(instance=>{wire=instance;wire?.suspend(root.hidden)}).catch(()=>{});
  const filtered = list => filter ? list.filter(e=>filter==='specialists' ? current.byId.has(e.type) : e.level===filter) : list;
  function displayList() {
    // Keep both transport transitions in the log. Only the latest state of
    // each request belongs in the narrow sidebar and its Pending filter.
    const seen=new Set();
    const items=filtered(current.events.filter(item=>{
      if (!item.key.startsWith('r:')) return true;
      const id=item.key.split(':')[1];
      if (seen.has(id)) return false;
      seen.add(id);
      return true;
    }));
    const list=$('.ddd-list');
    list.replaceChildren(...items.slice(0,6).map(e=>renderEvent(e)));
    if (!items.length) list.append(el('p','ddd-empty',filter?'No matching events':'Waiting for events'));
    $('.ddd-filter').classList.toggle('selected',!!filter);
  }
  function paint(frame,seek=false) {
    const before=current;
    current=frame;
    if(paused)wire?.haltTracking();
    root.toggleAttribute('data-history',!!paused);
    root.dataset.playing=String(playing);
    badge.textContent=paused ? playing?'Replay':'Paused' : frame.status;
    badge.dataset.live=String(!paused && frame.status==='Live');
    // End a connection in the same update as its meter. Only the geometry
    // of the remaining lines needs to wait for the next animation frame.
    if (before?.active.length) {
      for (const wire of root.querySelectorAll('.ddd-wires .ddd-flow')) {
        if (!frame.active.some(s=>wire.dataset.wire==='energy-'+s.id)) wire.remove();
      }
    }
    paintConnections(root,frame);
    strip.update(frame,seek);
    showProfile(root,frame,options.conversationId,links);
    if (seek || frame.events!==before?.events) {
      paintBubbles($('.ddd-chats'),frame.events);
      displayList();
    }
    timeline(root,frames,current,!paused,playing);
    requestDraw();
  }
  // A bounded, in-memory replay of observed state changes, per open dialog.
  // The time slider selects the last sample at or before the requested time.
  function update(input) {
    if (signal.aborted || !options.live()) return;
    const prior=frames.at(-1);
    const frame=project(input,options,roster,prior);
    // A removed role or a new access scope invalidates past directed edges too.
    // Preserve prior scope markers only for comparing grants across transport gaps.
    frame.scopes=frame.roles?new Map([...frame.roles].map(([id,r])=>[id,r.scope])):frame.loop?prior?.scopes:null;
    if(prior?.loop&&(!frame.loop||Object.keys(prior.loop.roles).some(id=>
      !frame.loop.roles[id]||prior.scopes?.get(id)!==frame.scopes?.get(id)))){
      for(const row of frames)row.loop=null;
      if(paused){paused.loop=null;paintConnections(root,paused);}
      reports.clearReplayLoop();
      productivity?.invalidate();
    }else if(productivity&&prior?.roles&&frame.roles&&roster.some(({id})=>
      prior.roles.get(id)?.scope!==frame.roles?.get(id)?.scope)){
      // A permission change can also occur before the very first loop snapshot.
      productivity.invalidate();
    }
    const incoming=frame.updates.filter(item=>!known.has(item.key));
    delete frame.updates;
    for (const item of incoming) { known.add(item.key); item.seq=++seq; }
    if (known.size>640) known=new Set(Array.from(known).slice(-400));
    if (incoming.length) {
      events=incoming.concat(events).sort((a,b)=>b.at-a.at || b.seq-a.seq).slice(0,160);
      frame.marker=events[0];
    }
    const signature=JSON.stringify([frame.name,frame.status,frame.conversation,frame.mode,frame.observed,frame.objective,frame.loop,
      frame.runtime,frame.assessmentInfo,frame.issues,frame.workerInfo,frame.latency,frame.cost,frame.lanes.map(x=>[x.key,x.intensity])]);
    if (prior && !incoming.length && signature===lastSignature) return;
    lastSignature=signature;
    frame.now=Math.max(frame.now,(prior?.now||0)+1);
    frame.events=events;
    frames.push(frame);
    while (frames.length>180 || frames.length>1 && frame.now-frames[0].now>300000) frames.shift();
    reports.refresh(frame);
    if (!paused) paint(frame);
    else timeline(root,frames,current,false,playing);
  }
  function stopPlayback() {
    clearTimeout(timer);playing=false;
  }
  function choose(frame) {
    stopPlayback();
    paused=frame||null;
    paint(paused || frames.at(-1),true);
  }
  function next() { return frames.find(f=>f.now>current.now); }
  function advance() {
    const upcoming=next();
    if (!upcoming) { choose(null); return; }
    timer=setTimeout(()=>{
      if (signal.aborted || !options.live()) return;
      paused=upcoming; paint(paused,true); advance();
    },clamp((upcoming.now-current.now)/4,240,2200));
  }
  function play() {
    if (playing) { choose(current); return; }
    if (!paused || !next()) paused=frames[0];
    playing=true; paint(paused,true); advance();
  }
  function diagnostics(id) {
    if (!options.live()) return;
    if (detail.open) detail.close();
    wire?.suspend(true);choose(null);root.hidden=true;old.hidden=false;back.hidden=false;
    panel.classList.add('ddd-details');
    panel.scrollTop=0;
    back.focus({preventScroll:true});
    if (id) {
      options.inspect(id);
      panel.querySelector('#initiativeDebugDetailTitle').scrollIntoView({block:'center'});
    }
  }
  on(back,'click',()=>{
    old.hidden=true;root.hidden=false;back.hidden=true;wire?.suspend(false);
    panel.classList.remove('ddd-details');
    panel.scrollTop=0;
    choose(null);strip.resize();action('details').focus({preventScroll:true});
  });
  function recoveryList() {
    const inside=detail.querySelector('.ddd-inside');
    detail.querySelector('h3').textContent='Failures and recovery';
    const snapshot=current;
    const worker={...snapshot.workerInfo,key:'worker-status',state:snapshot.workerInfo.title,
      level:snapshot.worker?'error':snapshot.workerInfo.restored?'good':''};
    const active=snapshot.issues.filter(item=>!item.recovered);
    const history=snapshot.issues.filter(item=>item.recovered);
    const review=snapshot.assessmentInfo;
    const retained=review?.label==='Completed'&&review.facts?.length?
      [{...review,key:'saved-review',type:'ob1',title:'OB1 · Run '+review.run,state:'Work saved',level:'good'}]:[];
    logItems=[worker,...active,...retained,...history];
    inside.replaceChildren(el('p','ddd-caption',(paused?'Replay':'Recorded')+' · '+stamp(snapshot.now)));
    const render=(parent,item)=>{
      const row=el('button','ddd-issue');
      row.type='button';row.dataset.event=item.key;row.dataset.level=item.level;
      const title=item.run?item.title:'Background worker';
      row.append(el('b','',title),el('strong','',item.state),el('small','',item.detail));
      parent.append(row);
    };
    render(inside,worker);
    const reviews=snapshot.lanes.filter(lane=>lane.review);
    if(reviews.length){
      const list=el('details','ddd-owner-review');
      list.append(el('summary','','OB1 decisions · '+reviews.length+' roles'));
      const total=reviews.reduce((n,l)=>n+(snapshot.roles?.get(l.id)?.decisions.length||0),0);
      list.append(el('p','ddd-caption',total+' decision records in this sample. Showing one per role. Private and posted are routing decisions.'));
      for(const lane of reviews)list.append(el('p','ddd-caption',lane.name+' · '+lane.review));
      inside.append(list);
    }
    if(active.length){
      inside.append(el('h4','ddd-group-title','Needs review · '+active.length));
      for(const item of active)render(inside,item);
    }else inside.append(el('p','ddd-caption',snapshot.status==='Live'?
      'No outstanding workflow failures in this Chat.':'Live evidence is unavailable.'));
    if(retained.length)inside.append(el('h4','ddd-group-title','Latest saved review'));
    for(const item of retained)render(inside,item);
    if(history.length){
      const group=el('details','ddd-recovered');
      group.append(el('summary','','Recovery history · '+history.length));
      const reviews=new Map();
      for(const item of history)if(item.type==='ob1'&&item.recovered){
        reviews.set(item.recovered,(reviews.get(item.recovered)||0)+1);
      }
      for(const [run,count] of reviews)if(count>1){
        group.append(el('p','ddd-caption','Run '+run+' verified a new assessment after '+count+' earlier reviews.'));
      }
      for(const item of history)render(group,item);
      inside.append(group);
    }
    if (!detail.open) detail.showModal();
    detail.scrollTop=0;
  }
  function inspect(item) {
    // The log and replay open evidence captured for that exact event.
    item=item?.inspection || item;
    const inside=detail.querySelector('.ddd-inside');
    inside.replaceChildren();
    const headline=detail.querySelector('h3');
    if (item) {
      headline.textContent=item.title;
      if (item.at) inside.append(el('time','',new Date(item.at).toLocaleString()));
      inside.append(el('p','',item.detail));
      if (item.extra) inside.append(el('p','',item.extra));
      if (item.facts?.length) {
        const facts=el('dl','ddd-facts');
        for (const [name,value] of item.facts) facts.append(el('dt','',name),el('dd','',String(value)));
        inside.append(facts);
      }
      if (item.impact) inside.append(el('p','ddd-impact',item.impact));
      if (item.next) inside.append(el('p','ddd-next',item.next));
      else if (item.level==='error') {
        const help=item.type==='network'||item.key?.startsWith('r:') ?
          'The request did not finish successfully. Check the connection and refresh diagnostics before trying again.' :
          'Check the full diagnostics for this step before starting more work.';
        inside.append(el('p','ddd-next',help));
      }
      const url=item.settings && options.keySettings?.[item.settings];
      if (url) {
        const dest=new URL(url,location.href);
        if (dest.origin===location.origin && /\/(settings-ai-providers|admin\/ai)\.php$/.test(dest.pathname)) {
          const link=el('a','ddd-settings',item.settings==='account'?'Open My API keys':'Open AI / API settings');
          link.href=dest.href;link.target='_blank';link.rel='noopener noreferrer';inside.append(link);
        }
      }
      if (current.byId.has(item.type)) {
        const button=el('button','ddd-more','View current specialist diagnostics');
        button.type='button';button.dataset.specialist=item.type;
        inside.append(button);
      }
    } else {
      headline.textContent='Agent activity';
      logItems=filtered(current.events);
      inside.append(el('p','',logItems.length+' events · '+stamp(current.now)));
      if(current.processLines?.length){
        const box=el('details','ddd-processes');
        box.append(el('summary','',current.processLines[0]));
        const query=el('input');query.type='search';query.placeholder='Route, action or trace';
        query.setAttribute('aria-label','Filter processes');
        const filter=el('select');filter.setAttribute('aria-label','Process state');
        for (const label of ['All processes','Pending','Errors','Cancelled'])filter.append(el('option','',label));
        const list=el('div');
        const show=()=>{
          const q=query.value.toLowerCase().trim();
          const rule=[null,/ · pending · /,/HTTP [45]\d\d|network_or_blocked|Partial · /,/ · aborted · /][filter.selectedIndex];
          const found=current.processLines.slice(1).filter(line=>line.toLowerCase().includes(q)&&(!rule||rule.test(line)));
          list.replaceChildren(...(found.length?found:['No matching requests.']).map(line=>el('p','',line)));
        };
        query.oninput=filter.onchange=show;
        box.append(query,filter,list);inside.append(box);show();
      }
      inside.append(...logItems.map(e=>renderEvent(e)));
    }
    if (!detail.open) detail.showModal();
    detail.scrollTop=0;
  }
  on(detail,'click',e=>{
    const btn=e.target.closest('button');
    if (btn?.dataset.do==='dismiss') detail.close();
    if (btn?.dataset.specialist) diagnostics(btn.dataset.specialist);
    if (btn?.dataset.event) inspect(logItems.find(v=>v.key===btn.dataset.event));
  });
  let notificationPanel=null;
  function closeNotifications(){
    notificationPanel?.dispose();
    notificationPanel=null;
    detail.classList.remove('ddd-notifications');
  }
  function openNotifications(){
    detail.classList.add('ddd-notifications');
    detail.querySelector('h3').textContent='Notifications';
    const inside=detail.querySelector('.ddd-inside');
    const nav=el('div','ddd-notification-nav'),warning=el('p','ddd-notification-warning');
    const tabs=['History','Diagnostics','Settings'];
    const sections=tabs.map(()=>el('section','ddd-notification-section'));
    const [history,diagnostics,settings]=sections;
    const controls=el('div','ddd-notification-controls');
    const filter=el('select',''),list=el('div','ddd-notification-items');
    filter.setAttribute('aria-label','Show notification history');
    for(const label of ['All activity','Tests','Awaiting confirmation','Problems','Owner phones','Browsers','Connected Inbox']){
      filter.append(el('option','',label));
    }
    const count=el('span','');
    controls.append(filter,count);
    history.append(controls,list);
    const summary=el('div',''),routes=el('div',''),requests=el('div','');
    for(const [title,node] of [['Worker and queues',summary],['Destinations',routes],['Requests on this page',requests]]){
      diagnostics.append(el('h4','',title),node);
    }
    const choices=tabs.map((name,index)=>{
      const button=el('button','',name);
      button.type='button';
      button.onclick=()=>select(index);
      nav.append(button);
      sections[index].setAttribute('aria-label',name);
      return button;
    });
    function select(index){
      choices.forEach((button,i)=>{
        button.setAttribute('aria-pressed',String(i===index));
        sections[i].hidden=i!==index;
      });
      detail.scrollTop=0;
    }
    const refresh=el('button','ddd-link-refresh','Refresh');
    refresh.type='button';
    refresh.onclick=()=>notificationPanel?.refresh();
    nav.append(refresh);
    warning.setAttribute('role','status');
    const updated=el('p','ddd-notification-time');
    inside.replaceChildren(nav,updated,warning,...sections);
    let snapshot;
    function renderHistory(){
      if(!snapshot)return;
      const rows=snapshot.entries.filter(e=>[
        true,e.title==='Test'||e.title.startsWith('Test #'),
        ['queued','claimed','sending','accepted','retry','uncertain','unconfirmed'].includes(e.stage),
        ['failed','expired','not_displayed','cancelled','skipped','retry','uncertain'].includes(e.stage),
        e.label.startsWith('Owner phone'),/browser/i.test(e.label),/Inbox/.test(e.label)
      ][filter.selectedIndex]);
      count.textContent=rows.length+' '+(rows.length===1?'event':'events');
      list.replaceChildren();
      if(!rows.length)list.append(el('p','ddd-caption',filter.selectedIndex?'No matching notifications.':
        snapshot.busy?'Checking recent notifications…':'No history returned for these destinations. Check Diagnostics for routing and queue status.'));
      for(const row of rows){
        const item=el('article',''),head=el('div',''),status=el('span','',row.state);
        head.append(el('strong','',row.title),el('span','',row.label));
        status.dataset.tone=['opened','shown'].includes(row.stage)?'good':
          ['failed','expired','not_displayed','cancelled','skipped','uncertain'].includes(row.stage)?'bad':'pending';
        item.append(head,status);
        const times=el('dl','ddd-notification-steps');
        for(const {name,at,elapsed} of row.steps){
          const date=new Date(at*1000);
          const day=date.toLocaleDateString(undefined,{month:'short',day:'numeric'});
          times.append(el('dt','',name),el('dd','',day+' · '+date.toLocaleTimeString()),el('dd','',elapsed));
        }
        if(times.childElementCount)item.append(times);
        if(row.note)item.append(el('p','',row.note));
        list.append(item);
      }
    }
    filter.onchange=renderHistory;
    function renderNotifications(){
      if(!options.live()||!detail.open)return;
      snapshot=window.VP3MainPushDiagnosticsV1?.();
      if(!snapshot){
        warning.textContent='Notification controls are unavailable for this session. Open Chat as the signed-in owner.';
        refresh.disabled=true;
        return;
      }
      refresh.disabled=snapshot.busy;
      updated.textContent=snapshot.busy?'Checking notifications…':snapshot.at?'Checked '+new Date(snapshot.at*1000).toLocaleString()+' · Latest events':'Waiting for a full status check';
      warning.hidden=!snapshot.warning;
      warning.textContent=snapshot.warning;
      renderHistory();
      for(const [node,rows] of [[summary,snapshot.summary],[routes,snapshot.routes],[requests,snapshot.requests]]){
        node.replaceChildren(...(rows.length?rows:['No reading yet.']).map(line=>el('p','',line)));
      }
      if(!snapshot.busy)options.connectionChanged?.();
    }
    select(0);
    detail.showModal();
    notificationPanel=window.VP3MainPushMountV1?.(settings,renderNotifications);
    renderNotifications();
  }
  let stopTimeline=null;
  function closeTimeline(){
    stopTimeline?.();stopTimeline=null;detail.classList.remove('ddd-conversation');
  }
  on(detail,'close',()=>{closeTimeline();closeNotifications();logItems=[];connectionPanel='';});
  on(detail,'keydown',e=>{if(e.key==='Escape')e.stopPropagation();});
  on($('.ddd-filter select'),'change',e=>{filter=e.target.value;displayList();});
  on($('input'),'input',e=>choose(frames.findLast(f=>f.now<=Number(e.target.value)) || frames[0]));
  on(root,'click',e=>{
    const btn=e.target.closest('button');
    if (!btn || !current) return;
    if(btn.dataset.do==='loops'||btn.dataset.exchange){
      const exchange=current.loop?.exchanges.find(x=>x.id===btn.dataset.exchange);
      if(!current.loop||btn.dataset.exchange&&!exchange)return;
      stopPlayback();
      reports.open(exchange?.from||'ob1',current,!!paused,btn,true,exchange?.id);
      return;
    }
    if (btn.dataset.id) {
      stopPlayback();
      reports.open(btn.dataset.id,current,!!paused,btn);
      return;
    }
    if (btn.dataset.event) { inspect(current.events.find(row=>row.key===btn.dataset.event));return; }
    switch (btn.dataset.do) {
      case 'productivity': void showProductivity(btn);break;
      case 'recovery': recoveryList();break;
      case 'worker': inspect(current.workerInfo);break;
      case 'conversation':
        stopTimeline=mountConversationTimeline(detail,options);
        detail.showModal();detail.scrollTop=0;break;
      case 'notifications': openNotifications();break;
      case 'home': case 'hardware': openConnection(btn.dataset.do);break;
      case 'assessment': {
        const info=current.assessmentInfo;
        inspect({...info,type:'ob1',title:'Assessment'+(info.run?' · Run '+info.run:'')});
        break;
      }
      case 'motion': animate=!animate; motionChange(); break;
      case 'pause': choose(paused?null:current);break;
      case 'expand': {
        const expanded=root.classList.toggle('ddd-expanded');
        btn.title=expanded?'Restore full dashboard':'Expand live ticker';
        btn.setAttribute('aria-label',btn.title);
        btn.innerHTML=icon(expanded?'Minimize2':'Maximize2');
        requestDraw();
        break;
      }
      case 'back': choose(frames.findLast(f=>f.now<current.now)||frames[0]);break;
      case 'forward': choose(next());break;
      case 'play': play();break;
      case 'live': choose(null);break;
      case 'log': inspect();break;
      case 'details': diagnostics();break;
    }
  });
  const unavailable=state=>({home:{state},hardware:{state}});
  let links=unavailable(options.connections?'Checking…':'Unavailable'),linkRequest,connectionPanel='';
  const statusModel=globalThis.VP3HomeServerStatusR7;
  function paintHomeContact(view){
    if(signal.aborted||!options.live())return;
    links.home={...links.home,...view,connected:view.online};
    if(connectionPanel==='home')describeConnection();
    if(current)showProfile(root,current,options.conversationId,links);
    options.connectionChanged?.();
  }
  const homeObservation=statusModel?.watch(paintHomeContact);
  const contactButton=document.getElementById('vp3HomeServerStatus');
  // DDD pauses its equipment poll while a detail dialog is open. Reuse the
  // sidebar's checked display fields and expiry events so a fresh heartbeat
  // can replace an older observation without another request or a focus reset.
  if(homeObservation&&contactButton&&options.connections)on(contactButton,'vp3:home-contact-r7',event=>{
    const owner=options.connections.owner;
    if(linkRequest||links.owner!==owner||!links.home.settings||
        contactButton.dataset.healthOwner!==String(owner)||String(window.STONEFELLOW_CHAT?.userId)!==String(owner))return;
    const {state,saved,online,identity,contact,verified,installed,update,capabilities,blocker,gnm}=event.detail;
    homeObservation.stop();
    paintHomeContact({state,saved,online,identity,contact,verified,installed,update,capabilities,blocker,gnm});
  });
  const displayTime=iso=>iso&&Number.isFinite(Date.parse(iso))?new Date(iso).toLocaleString():'Not reported';
  function connectionReport(){
    const home=links.home;
    return ['Current connections · '+displayTime(links.checked),
      ['HomeServer',home.state,home.identity,home.transport,home.installed&&'Installed '+home.installed,
        home.latest&&'Latest '+home.latest,home.update,home.contact&&'Last seen '+home.contact,
        home.capabilities,home.blocker,home.verified&&'Last verified round trip '+home.verified].filter(Boolean).join(' · '),
      'Hardware · '+links.hardware.state,
      ...(links.hardware.devices||[]).map((unit,i)=>['Unit '+(i+1),unit.state,unit.firmware&&'Firmware '+unit.firmware,
        unit.sdk&&'SDK '+unit.sdk,unit.contact&&'Last contact '+displayTime(unit.contact)].filter(Boolean).join(' · '))
    ].join('\n');
  }
  function connectionLink(value,label,kind='ddd-settings'){
    if(!value)return '';
    const url=new URL(value,location.href);
    if(url.origin!==location.origin||!['http:','https:'].includes(url.protocol))return '';
    const link=el('a',kind,label);
    link.href=url.href;link.target='_blank';link.rel='noopener noreferrer';
    link.addEventListener('click',event=>event.stopPropagation());
    return link;
  }
  function facts(rows){
    const list=el('dl','ddd-facts');
    for(const [name,value] of rows)list.append(el('dt','',name),el('dd','',value||'Not reported'));
    return list;
  }
  function protectionSummary(body){
    if(connectionPanel!=='home')return;
    // The ordinary Cloud connection only reports contact. Protected status
    // belongs to the separately approved client, never the diagnostics export.
    body.append(el('h4','ddd-group-title','Data Protection & Recovery'),
      facts([['Protection status','Unknown'],['Backup coverage','Private'],['Restore controls','Local owner only']]),
      el('p','ddd-caption','On your HomeServer, open Setup & Diagnostics → System Health to check protection and recovery.'));
    const check=el('a','ddd-settings','Open the phone check on this PC ↗');
    check.href='http://127.0.0.1:4377/assets/phone-check-r7.html';
    check.target='_blank'; check.rel='noopener noreferrer';
    check.addEventListener('click',event=>event.stopPropagation());
    body.append(el('h4','ddd-group-title','Connected phone diagnostics'),
      facts([['Camera delivery','Local check required'],['Microphone delivery','Local check required']]),
      el('p','ddd-caption','Use this link on the HomeServer PC. Choose a connected phone, then approve the camera or microphone on the phone. Results stay on the two devices.'),check);
  }
  function describeConnection(){
    const body=detail.querySelector('.ddd-connection-body');
    if(!body||!connectionPanel)return;
    const data=links[connectionPanel];
    const fields=connectionPanel==='home'&&body.querySelector('[data-home-contact]');
    if(!fields||data.state==='Unavailable')body.replaceChildren();
    if(data.state==='Unavailable'){
      body.append(el('p','ddd-next','Connection records are unavailable. Refresh to try again.'));
      protectionSummary(body);
      return;
    }
    if(connectionPanel==='home'){
      const contact=facts([['Connection record',data.identity],['Availability',data.state],['Transport',data.transport],
        ['Last seen',data.contact||displayTime(data.seen)],['Last verified round trip',data.verified],
        ['Capability readiness',data.capabilities],['Blocker',data.blocker],
        ['GNM packages',data.connected&&data.gnm||'Check Local Apps on HomeServer'],
        ['Installed version',data.installed],['Latest stable',data.latest],['Update status',data.update]]);
      contact.dataset.homeContact='';
      if(fields){fields.replaceWith(contact);return;}
      body.append(contact,connectionLink(data.settings,'Open HomeServer settings'));
    }else{
      if(data.state==='Registering')body.append(el('p','ddd-next','Your purchase is being registered. Open My hardware to finish setup.'));
      else if(data.count===0){
        body.append(el('p','ddd-caption','No hardware purchases are registered to this account.'),
          el('h4','ddd-group-title','Available in the VP3 Store'));
        if(!data.products?.length)body.append(el('p','ddd-next','No products are currently available.'));
        for(const product of data.products||[]){
          const link=connectionLink(product.url,product.title,'ddd-issue ddd-product');
          if(link){link.append(el('strong','',product.price+' ↗'));body.append(link);}
        }
      }else{
        body.append(el('p','ddd-caption',data.count+' registered · '+data.state));
        for(const unit of data.devices||[]){
          const hardware=unit.revision&&unit.current_revision?
            unit.revision===unit.current_revision?'Matches current hardware revision':'Store revision '+unit.current_revision:'Not reported';
          body.append(connectionLink(unit.url,unit.name+' ↗','ddd-unit-link'),
            facts([['Product',unit.product],['Connection',unit.state],['Setup',unit.setup],
              ['Last contact',displayTime(unit.contact)],['Last report',displayTime(unit.report)],
              ['Reported firmware',unit.firmware],['Reported SDK',unit.sdk],['Hardware revision',unit.revision],
              ['Revision check',hardware]]));
        }
        body.append(el('p','ddd-caption','Firmware update status is unverified. VP3 has no published firmware version to compare.'));
        if(data.count>data.devices.length)body.append(el('p','ddd-caption','Showing the latest '+data.devices.length+' units. Open My hardware for the full list.'));
      }
      body.append(connectionLink(data.manage,'Open My hardware'));
    }
    protectionSummary(body);
  }
  async function refreshConnections(){
    if(!options.connections||!options.live())return;
    linkRequest?.abort();
    const request=linkRequest=new AbortController();
    const timeout=setTimeout(()=>request.abort(),8500);
    const {owner,url}=options.connections;
    const action=connectionPanel==='hardware'?'hardware':'status';
    const refresh=detail.querySelector('[data-refresh-connections]');
    if(refresh){refresh.disabled=true;refresh.textContent='Checking…';}
    let next,clearOwner=false;
    try{
      const endpoint=new URL(url,location.href);
      if(endpoint.origin!==location.origin)throw new Error();
      const response=await fetch(endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',signal:request.signal,
        body:new URLSearchParams({action,owner,csrf_token:options.csrf})});
      clearOwner=[401,403,419].includes(response.status);
      const item=await response.json();
      if(response.ok&&item.owner!==owner)clearOwner=true;
      if(!response.ok||!item.ok||item.owner!==owner||!item.home?.state||!item.hardware?.state)throw new Error();
      next=item;
    }catch{next=unavailable('Unavailable');}
    finally{clearTimeout(timeout);}
    if(request!==linkRequest||signal.aborted||!options.live())return;
    const failed=next.home.state==='Unavailable';
    // A transient outage can leave a saved connection uncertain. Never
    // retain the previous owner's identity after access changes.
    if(clearOwner)homeObservation?.stop();
    else if(failed&&homeObservation&&links.owner===owner&&links.home.saved===true&&
        contactButton?.dataset.healthOwner===String(owner)&&String(window.STONEFELLOW_CHAT?.userId)===String(owner)){
      // A sidebar refresh stops our expiry timer and clears its cached sample.
      // The displayed, owner-bound record still identifies a saved connection.
      next.owner=owner;
      next.home=links.home;
    }
    links=next;linkRequest=null;
    if(refresh){refresh.disabled=false;refresh.textContent='Refresh status';}
    const time=detail.querySelector('.ddd-connection-time');
    if(time)time.textContent=links.checked?'Checked '+displayTime(links.checked):'Check failed';
    if(homeObservation)homeObservation.observe(next.home,failed);
    else{
      if(current)showProfile(root,current,options.conversationId,links);
      options.connectionChanged?.();
    }
    if(!homeObservation||connectionPanel!=='home')describeConnection();
  }
  function openConnection(key){
    connectionPanel=key;
    detail.querySelector('h3').textContent=key==='home'?'HomeServer connection':'Hardware connections';
    const row=el('div','ddd-row');
    const refresh=el('button','ddd-link-refresh','Refresh status');
    refresh.type='button';refresh.dataset.refreshConnections='';
    refresh.addEventListener('click',refreshConnections);
    row.append(el('span','ddd-caption ddd-connection-time','Checking current status…'),refresh);
    const inside=detail.querySelector('.ddd-inside');
    inside.replaceChildren(row);
    if(key==='hardware'&&options.openArcSimulator){
      const launch=el('button','ddd-arc-launch');
      launch.type='button';
      launch.setAttribute('aria-haspopup','dialog');
      launch.setAttribute('aria-label','Open VP3 ARC simulator');
      launch.title='Open VP3 ARC simulator (press x three times)';
      launch.append(el('strong','','VP3 ARC'),el('kbd','','xxx'),el('span','','Open simulator'));
      launch.insertAdjacentHTML('beforeend',icon('Maximize2'));
      launch.addEventListener('click',options.openArcSimulator);
      inside.append(launch);
    }
    inside.append(el('div','ddd-connection-body'));
    detail.showModal();detail.scrollTop=0;
    if(options.connections)void refreshConnections();
    else{refresh.disabled=true;describeConnection();}
  }
  on(header.querySelector('[data-initiative-debug-refresh]'),'click',refreshConnections);
  const canPoll=()=>!statusModel||!window.STONEFELLOW_CHAT||statusModel.chatReady();
  const refreshWhenReady=()=>{if(canPoll()&&!connectionPanel&&!linkRequest)void refreshConnections();};
  const linkTimer=options.connections?setInterval(refreshWhenReady,20000):0;
  if(options.connections){
    if(canPoll())refreshWhenReady();
    else on(window,'vp3:chat-context-ready',refreshWhenReady);
  }

  const clockTimer=setInterval(()=>{
    if (!current || paused || root.hidden || !options.live()) return;
    const now=Date.now();
    $('[data-do=live] time').textContent=stamp(now);
    const uptime=action('worker');
    if (uptime && !current.worker) {
      const label='Uptime '+timeText(Math.floor(performance.now()/1000));
      uptime.lastChild.textContent=label;
      uptime.setAttribute('aria-label',label+' · '+uptime.title);
    }
  },1000);
  function destroy() {
    stopPlayback();
    clearInterval(linkTimer);linkRequest?.abort();homeObservation?.stop();
    clearInterval(clockTimer);scope.abort();observer.disconnect();cancelAnimationFrame(raf);
    if (detail.open) detail.close();
    closeTimeline();closeNotifications();
    detail.remove(); root.remove();back.remove();tag.remove();mark.remove();badge.remove();
    iconsAdded.forEach(node=>node.remove());
    old.hidden=false; panel.classList.remove('ddd','ddd-details');
    frames=[]; events=[];current=paused=null;known.clear();
  }
  return {update,destroy,diagnostics,connectionReport,loopReport:()=>loopText(frames.at(-1)?.loop)};
}
