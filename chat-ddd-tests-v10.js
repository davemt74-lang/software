// Loaded only by the owner’s DDD panel. The server owns the clock and all results.
const modes={open:'Chat open',closed:'Browser closed',compare:'Compare'};
const reasons={
  heartbeat_gap:'Chat stopped checking in for over two minutes. The open test was interrupted.',
  chat_returned:'Chat returned before the end. The closed test was interrupted.',
  chat_still_open:'Chat was still checking in after ten minutes. Arm a new test and close all Chat windows.',
  cancelled:'Test cancelled. Any previous completed results are still available.',
  partial_retest:'The latest read was incomplete. The previous full report is preserved. Repeat the interrupted measurement.',
  history_expired:'The test expired. Read the results within 24 hours.',
  access_changed:'Specialist access changed. Start a new test.'
};
const fields={
  inspections:'Inspections',reviews:'OB1 reviews',acknowledgments:'OB1 reads',assignments:'Assigned',started:'Started',
  completed:'Completed',failed:'Failed',retries:'Retries',held:'Held drafts',private:'Private drafts',superseded:'Superseded',
  storage_contention:'Database contention',source_changed:'Source changed',source_unverified:'Source unverified',
  handoffs:'Sent to peers',received:'Received',resolved:'Finished handoffs',posted:'Feed posts',responses:'Owner responses',
  replies:'Replies',feedback:'Feedback',success_pct:'Completion %',pickup_seconds:'Median pickup (s)',calls:'Model calls',
  measured:'Calls with usage',tokens:'Tokens',tokens_per_result:'Tokens per verified job',result_tokens:'Verified job tokens',measured_results:'Jobs with measured usage',released:'Holds released',cost_micros:'Cost (USD)',
  latency_ms:'Mean model time (ms)',push_queued:'Push queued',push_attempted:'Attempts',push_accepted:'Accepted',
  push_displayed:'Shown',push_opened:'Opened',push_failed:'Push failures',events:'Recorded events',last_at:'Last event',
  proactive:'Proactive posts',requested:'Requested posts',native:'Other native posts',unknown_origin:'Origin unknown',
  findings:'New verified reports',limited:'Partial checks',validated:'Validated reviews',grounded_reviews:'Grounded reviews',grounded_holds:'Verified holds',
  accepted_peers:'Advice accepted',peer_changes:'Advice changed choice',peer_proposed:'Checks proposed',peer_sent:'Checks sent',
  peer_answered:'Checks answered',hardware_failures:'Measured failures',strategy_decisions:'Strategic decisions',at_risk:'At risk',missed:'Missed',no_assignment:'No assignment',
  review_holds:'Hold or verify',decisions:'New decisions',held_decisions:'Held decisions',private_decisions:'Private decisions',
  proposals:'Pending decisions',outputs:'Drafts prepared',positive:'Positive decisions',useful:'Marked useful',
  accepted:'Owner accepted',performed:'Action taken',declined:'Declined',unhelpful:'Unhelpful',corrected:'Corrected',
  dismissed:'Dismissed',snoozed:'Snoozed',prior_feedback:'Feedback on older work',
  ready_checks:'Ready checks',queue_only:'Queue only',unconfigured:'Unconfigured',
  plan_started:'Plans started',prepare_started:'Preparations started',max_pickup_seconds:'Longest pickup (s)',
  p95_pickup_seconds:'P95 pickup (s)',pickup_samples:'Pickup samples',
  checked_handoffs:'Full handoff checks',routing_only:'Local OB1 routing',withdrawn_handoffs:'Withdrawn',unavailable_handoffs:'Unavailable',
  handoff_samples:'Full check samples',p95_handoff_seconds:'P95 handoff to full check (s)',
  stale_replies:'Replies after facts changed',finding_decline:'Finding declined',finding_defer:'Finding deferred',finding_correct:'Finding corrected',
  finding_resolve:'Owner marked resolved',finding_discuss:'Finding discussed',
  changed_handoffs:'Handoffs with changes',unchanged_handoffs:'Unchanged handoffs',partial_handoffs:'Partial handoffs'
};
const highlights=['findings','validated','outputs','proactive','requested','held_decisions','positive','declined'];
const descriptions={
  on_request:'On request only',disabled:'Disabled',no_slot:'No specialist slot',access_unavailable:'Access unavailable',
  ready:'Inspection complete',limited:'More source pages remain',queue_only:'Queue checked only',
  unconfigured:'Source not configured',source_missing:'Source unavailable',partial_source:'Partial source check',
  expired_work:'Work lease expired',changed_source:'Source changed',cleared_source:'No items remain',
  new_report:'Specialist report awaiting review',peer_input:'Peer requested a check',step_finished:'Work step finished',
  queued_work:'Task waiting',active_work:'Task in progress',review_due:'Check due',paused_work:'Tasks paused',
  no_change:'No new evidence or pending work',composing:'Unsent draft',voice_playback:'Voice playback',voice_turn:'Voice conversation',
  voice_preview:'Voice preview',chat_request:'Active Chat request',quiet:'Quiet hours',deferred:'Deferred',
  awaiting_evidence:'Waiting for evidence',question_spacing:'Recent related question',other_hold:'Other hold'
};
const explain=key=>descriptions[key]||String(key||'unknown').replaceAll('_',' ');
function detail(row){
  if(!row.eligible)return explain(row.availability||'access_unavailable')+(row.requested_receipts>0?' · '+row.requested_receipts+' requested completions':'');
  const facts=[],o=row.observation,v=row.review;
  if(o)facts.push(explain(o.reason)+' at '+date(o.at)+(o.next?' · Next evaluation due '+date(o.next):''));
  if(row.fresh_at)facts.push('Last source inspection '+date(row.fresh_at));
  if(v)facts.push('OB1 · '+explain(v.outcome)+(v.basis?' · '+explain(v.basis)+' · '+explain(v.next):' · decision unverified')+' at '+date(v.at));
  const holds=Object.entries(row.hold_reasons||{}).map(([k,n])=>explain(k)+' × '+n);
  if(holds.length)facts.push('Holds · '+holds.join(', '));
  if(row.next_hold_check)facts.push('Earliest scheduled hold check '+date(row.next_hold_check));
  if(!facts.length&&row.events===0)facts.push('No in-window activity recorded. Check worker visits and source availability.');
  return facts.join(' · ');
}
const short=['inspections','reviews','completed','posted'];
const el=(tag,cls='',text='')=>{
  const node=document.createElement(tag);node.className=cls;node.textContent=text;return node;
};
const date=t=>t?new Date(t*1000).toLocaleString():'—';
const duration=s=>Math.floor(s/60)+'m '+String(Math.floor(s%60)).padStart(2,'0')+'s';
const val=(row,k)=>{
  const n=row?.[k];
  if(!Number.isFinite(n))return '—';
  if(k==='last_at')return date(n);
  return k==='cost_micros'?(n/1e6).toFixed(6):n.toLocaleString();
};
function warnings(r){
  const out=[];
  if(!r.settings_match)out.push('Worker or coordination settings changed. Retest using the same settings.');
  if(r.mode==='closed'&&!r.worker_observed&&r.outcome==='complete')out.push('Unverified independent work. No server worker was observed.');
  if(r.mode==='closed'&&r.worker_observed&&r.worker_progress===false&&r.outcome==='complete')
    out.push('Visit only. No committed cycle or timed job was verified for this Main Feed.');
  if(r.mode==='closed'&&r.worker_progress&&r.outcome==='complete'&&r.series?.late_jobs?.count===0)
    out.push('No timed job was observed starting over five minutes after the last Chat signal. An earlier Chat wake could still have contributed.');
  if(r.mode==='closed'&&r.series?.late_jobs?.count===1&&r.outcome==='complete')
    out.push('One later job was observed. Repeated independent execution remains unverified.');
  if(r.regular_progress===false&&r.outcome==='complete')
    out.push('Repeated progress at the configured interval was unconfirmed. Check the gaps between cycles and jobs.');
  if(r.mode==='open'&&r.beats&&r.hidden===r.beats)out.push('All Chat signals were hidden. Foreground use is unverified.');
  if(r.metrics?.partial)out.push('Partial evidence · '+(r.metrics.issues||[]).map(k=>k.replaceAll('_',' ')).join(', '));
  if(r.metrics&&Object.values(r.metrics.roles).some(row=>!row.eligible))out.push('Some roles were outside this Chat’s permissions.');
  return out;
}
function coverage(r){
  const roles=Object.values(r?.metrics?.roles||{}).filter(x=>x.eligible);
  return roles.length?roles.filter(x=>x.events>0).length+' / '+roles.length:'—';
}
function attemptTimeline(r){
  const rows=r.evidence?.timeline;
  if(!Array.isArray(rows)||!rows.length)return [];
  const iso=n=>Number.isSafeInteger(n)&&n>=0&&n<=8640000000000000?new Date(n).toISOString():'unknown';
  const out=['Recent job attempts · '+rows.length+' of '+r.evidence.attempts+' retained · measurement-local references'];
  for(const row of rows){
    const facts=Object.entries(row.facts||{}).filter(([k,v])=>
        /^(?:truncated|(?:job|db)\.[a-z_]{2,20})$/.test(k)&&Number.isSafeInteger(v)&&v>=0&&v<=86400000000)
      .map(([k,v])=>k.startsWith('db.')?k.slice(3)+' '+(v/1000).toFixed(2)+' ms':k==='truncated'?'partial timing':k.slice(4)+' × '+v);
    out.push([r.metrics?.roles?.[row.role]?.label||row.role,row.origin,row.cause,'job '+row.job,'attempt '+row.attempt,
      'claimed '+iso(row.claimed_ms),'began '+iso(row.began_ms),'ended '+iso(row.ended*1000),
      row.distinct?'unique commit':row.committed?'repeat commit':'commit unverified',
      row.matched?'inside matched interval':'outside matched sample',
      row.trace?'trace '+row.trace:'',row.receipt?'receipt '+row.receipt:'',...facts].filter(Boolean).join(' · '));
  }
  return out;
}
function proof(r){
  const first=r.first_worker,last=r.last_worker,end=r.start+r.elapsed;
  const gap=first?duration(Math.max(first-r.start,r.longest_worker_gap,end-last)):'—';
  const facts=[
    r.mode==='open'?r.beats+' Chat signals · '+r.hidden+' hidden · longest gap '+duration(r.max_gap):
      'Last Chat signal '+date(r.last_chat)+' · 90s quiet period',
    r.loops+' worker cycles · '+r.sweeps+' sweep visits · '+r.jobs+' timed jobs · '+r.worker_ms+' ms total',
    'First worker '+date(first)+' · Last '+date(last)+' · Longest silence '+gap
  ];
  if(r.observer_database)facts.push('DDD connection · '+r.observer_database.engine+' · isolation '+r.observer_database.isolation+
    ' · worker isolation may differ');
  if(r.sampled)facts.push('Report sampled '+date(r.sampled)+' · UTC window '+new Date(r.start*1000).toISOString()+' to '+new Date(r.end*1000).toISOString());
  if(r.leadership){
    const c=r.leadership,l=c.leadership||{},q=r.metrics?.observer_queries;
    facts.push('Service · '+c.full+' of '+c.due+' due specialists fully checked · '+c.served+'/'+c.events+' due checks');
    const late=Object.entries(c.waiting||{}).map(([k,v])=>(r.metrics?.roles?.[k]?.label||k)+' '+duration(v));
    if(late.length)facts.push('Still due · '+late.join(', '));
    facts.push('OB1 · '+c.coordinator_pending+' pending of '+c.coordinator+' incoming handoffs · '+c.verified_sites+'/'+c.sites+' site proofs verified');
    facts.push('Matched workers · final '+duration(c.window_seconds)+' · '+c.matched_commits+' results in '+c.matched_passes+
      ' passes · '+c.early+' early attempts excluded');
    facts.push('Job origins · '+c.inherited+' queued earlier · '+c.requested+' owner requests · '+c.routine+' routine assessments · '+c.unknown_origin+' unknown enqueue times');
    if(l.reports!=null)facts.push('New verified reports · '+l.reports+' · '+l.acknowledged+' reviewed by OB1 · '+l.pending+' pending · opportunity recall needs an independent reference');
    if(l.receipts)facts.push('OB1 assessments · '+l.cases+' case decisions · '+l.omitted+' input omissions · '+l.held+' held · '+l.deferred+' deferred · '+l.risks+' at risk · '+l.expired+' elapsed');
    if(l.receipts)facts.push('Peer reviews · '+l.verified+' verified · '+l.unanswered+' unanswered · '+l.supplied+' available supplier observations · '+l.unindexed+' cases above the receipt limit');
    if(l.unverified)facts.push('Incomplete decision history · '+l.unverified+' unverified records');
    if(c.confidence==='competing_session')facts.push('Another Chat session was active. Repeat with one device.');
    if(c.confidence==='exit_unconfirmed')facts.push('Exit unconfirmed. DDD can observe silence only. Confirm a complete exit before comparing.');
    if(c.confidence==='missing_signals')facts.push('Missing or out-of-order Chat signals. Repeat this window.');
    if(q)facts.push('DDD reads · '+q.queries+' bounded queries · '+q.rows+' rows · '+(q.sql_us/1000).toFixed(1)+' ms SQL setup and execution · '+c.observer_ms+' ms total sampling');
  }
  if(r.evidence){
    const e=r.evidence;
    facts.push('Run '+r.id.slice(0,12)+' · pair '+(r.pair||'legacy')+' · VP3 '+(r.build||'unknown')+
      ' · Stoneward '+(r.stoneward?.join(', ')||'no linked build'));
    facts.push(e.due_at_start+' due at baseline · '+e.observed+' full checks · '+e.unknown+' unknown or unconfirmed');
    facts.push(e.attempts+' attempts · '+e.commits+' distinct commits · '+e.independent+' qualifying worker jobs in '+e.passes+' distinct passes');
    if(r.mode==='closed')facts.push(e.repeated?'Repeated independent execution recorded':'Repeated independent execution unverified');
    if(r.proof_gap||r.settings_changed)facts.push('Incomplete evidence or changed settings. Repeat on a stable configuration.');
    for(const [id,x] of Object.entries(e.by_role||{})){
      facts.push((r.metrics?.roles?.[id]?.label||id)+' · '+x.worker+' worker attempts · '+x.foreground+' foreground · '+
        x.uncommitted+' uncommitted · longest claim to start '+x.max_claim_to_start_ms+' ms');
    }
    const missing=Object.keys(e.roles).filter(k=>['unconfirmed','unknown','partial'].includes(e.roles[k]));
    if(missing.length)facts.push('Needs review · '+missing.map(k=>r.metrics?.roles?.[k]?.label||k).join(', '));
  }
  if(r.worker_progress&&r.worker_observed){
    facts.push((r.interval?'Configured interval '+duration(r.interval):'Interval unavailable')+
      ' · Longest cycle or job gap '+(Number.isFinite(r.progress_gap)?duration(r.progress_gap):'—')+
      (r.regular_progress?' · Repeated progress verified':''));
    if(r.first_progress)facts.push('First cycle or job '+date(r.first_progress)+' · Last '+date(r.last_progress));
  }
  if(r.series){
    facts.push('Timed plans '+r.plan_jobs+' · Preparations '+r.prepare_jobs+' · Possibly started before window '+r.carry_in);
    for(const [key,label] of [['loops','Cycles'],['jobs','Timed jobs'],['late_jobs','Jobs starting over 5 min after Chat']]){
      const series=r.series[key];
      if(!series)continue;
      facts.push(label+' · '+series.count+(series.count?' · First finish '+date(series.first)+' · Last '+date(series.last)+
        ' · Longest gap '+duration(series.gap)+(series.regular?' · Repeated at configured interval':''):''));
    }
  }
  for(const [origin,jobs] of Object.entries(r.execution||{})){
    facts.push(origin+' worker · '+jobs.ok+' successful returns · '+jobs.unsuccessful+' unsuccessful · '+
      jobs.started_inside_ok+' successful within window'+(r.mode==='closed'?' · '+jobs.late_ok+' successful starting over 5 min after Chat':''));
  }
  if(r.cycle_sources)facts.push('Cycle origins · '+Object.entries(r.cycle_sources).map(([k,v])=>k+' '+v).join(' · '));
  return facts;
}
function decisionSummary(r){
  const roles=Object.entries(r.metrics.roles).filter(([id,row])=>id!=='ob1'&&row.eligible);
  const inspected=roles.filter(([,row])=>row.inspections>0).length;
  const missing=roles.filter(([,row])=>row.inspections===0);
  const complete=roles.filter(([,row])=>row.ready_checks>0).length;
  const m=r.metrics,q=m.routing;
  const lines=[Number.isFinite(m.totals.inspections)?
    'Fresh inspections '+inspected+' / '+roles.length+' specialists · Full reads '+complete+
    ' · OB1 validated reviews '+val(m.roles.ob1||{},'validated'):'Fresh inspections unavailable'];
  if(Number.isFinite(m.totals.validated)){
    const reviewed=roles.filter(([,row])=>row.validated>0);
    lines.push('Distinct specialists with validated reviews '+reviewed.length+' / '+roles.length+
      ' · Reviews without validation '+(m.totals.reviews-m.totals.validated)+' · Holds or verification '+val(m.totals,'review_holds'));
    const waiting=roles.filter(([,row])=>row.validated===0);
    if(waiting.length)lines.push('No validated review · '+waiting.map(([,row])=>row.label).join(', '));
  }
  if(r.service){
    const sample=roles.filter(([id])=>r.service[id]);
    const count=(key)=>sample.reduce((n,[id])=>n+(r.service[id][key]||0),0);
    const unserved=x=>(x.budget||0)+(x.unreserved||0)+(x.uncommitted||0);
    const missed=sample.filter(([id])=>unserved(r.service[id])>0);
    const due=count('due'),remaining=count('budget')+count('unreserved')+count('uncommitted');
    lines.push('Eligible checks '+due+' · Saved '+(due-remaining)+' · First full '+count('baseline')+' · Changed '+count('changed')+
      ' · Same '+count('same')+' · Limited '+count('limited')+' · Queue only '+count('queue_only')+
      ' · Unconfigured '+count('unconfigured')+' · Unavailable '+(count('unknown')+count('unavailable'))+' · Missed '+remaining);
    const oldest=sample.slice().sort(([a],[b])=>r.service[b].max_wait-r.service[a].max_wait)[0];
    if(oldest)lines.push('Longest observed wait · '+oldest[1].label+' '+duration(r.service[oldest[0]].max_wait));
    for(const [id,row] of missed){
      const x=r.service[id];
      lines.push(row.label+' · Saved '+(x.due-unserved(x))+' / '+x.due+' · Out of time '+(x.budget||0)+
        ' · No reservation '+(x.unreserved||0)+' · No commit '+(x.uncommitted||0));
    }
  }
  if(missing.length)lines.push('No fresh inspection recorded · '+missing.map(([,row])=>row.label).join(', '));
  if(q)lines.push('Routing decisions '+q.routed+' · Deferred '+q.deferred+' · Verified source recoveries '+q.recovered+
    ' · Carried in '+q.carry_in+(q.retained_only?' · Recent history only':''));
  return lines;
}
function decisionDetails(r){
  const {routing:q,roles}=r.metrics;
  if(!q)return [];
  const label=id=>roles[id]?.label||'Unavailable';
  const lines=['Local routing decisions are separate from model reviews. A completed check can leave a business issue open.'];
  for(const item of q.trail||[]){
    lines.push([label(item.from)+' → '+label(item.to),date(item.assigned),
      item.received?'Received '+date(item.received):'',
      item.decided?explain(item.decision)+' · '+explain(item.reason)+' · '+date(item.decided):'',
      item.held?(item.on_hold?'Waiting for evidence since ':'Previously held ')+date(item.held):'',
      item.finished?'Check finished '+date(item.finished):'',item.outcome?explain(item.outcome):'',
      item.recovered?'Source recovery verified '+date(item.recovered):''].filter(Boolean).join(' · '));
  }
  if(q.omitted)lines.push(q.omitted+' earlier routes omitted from this list.');
  return lines;
}
function activity(r){
  const m=r.metrics,t=m.totals;
  const roles=Object.values(m.roles).filter(x=>x.eligible);
  const count=k=>Number.isFinite(t[k])?roles.filter(x=>x[k]>0).length:'—';
  return 'Roles with activity '+coverage(r)+' · With ready checks '+count('ready_checks')+' · With jobs started '+count('started')+' · With prepared drafts '+count('outputs')+
    ' · With proactive posts '+count('proactive')+' · Other assistant messages '+val(m,'unlinked_assistant');
}
const guide='Proactive posts come from background jobs or verified independent findings. Requested posts include owner follow-ups. Other assistant messages have no verified team link and may include ordinary replies. Positive decisions count each item once if marked useful, accepted or acted on. Holds show the latest retained state recorded in the window. Job counts include assessments with no action. A ready check can find no change. Finished handoffs include partial checks and local routing. Owner closure is separate from source recovery. Job success means the executor returned successfully, including decisions to take no action. Eligible checks count each selection in committed cycles, including repeat attempts. Gaps include window edges. Timing alone cannot identify a worker trigger.';
const note='A closed test measures absence of Chat signals. It cannot verify browser shutdown. Push acceptance does not prove display. — means unavailable or inapplicable.';
function mediaNow(data){
  const m=data?.media_now;
  if(!m)return '';
  return 'Stoneward Media now · '+m.consent+' sites with consent · '+m.verified+' verified histories · '+m.playable+
    ' playable repeat selections · '+m.on_demand+' on demand · '+m.unavailable+' unavailable · Last verified '+date(m.last_verified)+
    '. Current saved evidence only. Site publishing has separate permissions.';
}
function reliabilityLines(r){
  const a=r.reliability;
  if(!a)return [];
  const rows=['Complete service '+a.served+' / '+a.specialists+' specialists · '+a.due+' due · '+a.partial+
    ' partial · '+a.unconfirmed+' unconfirmed · '+a.unresolved+' attempts without a final outcome',
    'Local rules evaluated for '+a.evaluated+' roles · OB1 validated reviews for '+a.reviewed+' specialists · '+r.loops+' source cycles'];
  if(r.proof_gap)rows.push('Evidence missing. Repeat this window before comparison.');
  for(const [origin,t] of Object.entries(a.turns)){
    rows.push(origin+' planning visits · '+t.turns+' observed · '+(t.expected==null?'cadence unknown':
      t.expected+' estimated at '+t.interval+'s intervals · '+t.missed+' short of estimate')+' · Last '+date(t.last));
  }
  const when=t=>t?date(t):'—',n=v=>Number.isFinite(v)?v:'—';
  rows.push('Role | Service | Due / offered / checked / skipped | Inspection | Local evaluation | OB1 review | Calls / saved / held / posts | Next check');
  for(const [key,x] of Object.entries(a.rows)){
    const m=r.metrics?.roles?.[key],v=m?.review;
    rows.push([m?.label||key,x.state,[x.due,x.offered,x.checked,x.skipped].join(' / '),
      when(x.inspected_at),when(x.rule_at),when(x.review_at),[x.calls,x.saved,x.holds,x.posts].map(n).join(' / '),
      when(x.next_at),x.finding_age!=null?'finding age '+duration(x.finding_age):'',
      x.waiting_after_turn?'review unconfirmed after a planning visit':'',
      v?.receipt_ref?'review '+v.receipt_ref+' · evidence '+v.source_ref:''].filter(Boolean).join(' | '));
  }
  for(const x of a.operations){
    rows.push([x.role,x.kind,x.origin,'operation '+x.operation,'attempt '+x.attempt,x.stage,x.outcome,'provider '+x.provider,
      x.saw_start?'started '+when(x.start_ms/1000):'start outside evidence','claim '+when(x.claim_ms/1000),
      'last change '+when(x.at)].join(' · '));
  }
  return rows;
}
function comparison(data){
  const {open,closed}=data.runs;
  if(!open||!closed)return 'Complete one test in each mode to compare.';
  if(open.minutes!==closed.minutes)return 'Durations differ. Repeat one test with the same duration.';
  if(data.current_pair===false&&data.comparable)return 'Historical or incomplete pair. Check the run IDs, builds, visibility and settings before comparing.';
  if(!data.comparable)return 'Limited comparison. Review missing evidence or changed settings below.';
  return 'Matched '+open.minutes+' minute windows. Differences show closed minus open. Workload may vary. '+
    (data.all_specialists_served===false?'Full specialist coverage is unconfirmed. ':'')+
    (data.matched_workers===false?'A matched worker sample is missing. ':'')+
    (data.execution_comparable?'Timed jobs were observed in both windows, including after the five-minute wake period.':'Timed execution in both windows remains unverified.');
}
function summary(data){
  const lines=['DDD · Engagement tests',comparison(data),guide,note];
  if(data.site_checks_unavailable)lines.push('Site evidence unavailable. Check the saved run before restarting.');
  if(mediaNow(data))lines.push(mediaNow(data));
  if(reasons[data.last_issue])lines.push(reasons[data.last_issue]);
  for(const r of [data.active,data.runs.open,data.runs.closed].filter(Boolean)){
    lines.push('',modes[r.mode]+' · '+r.outcome+' · '+r.minutes+' min · '+date(r.start)+' – '+date(r.end),
      ...proof(r),...warnings(r),...reliabilityLines(r),...attemptTimeline(r));
    if(!r.metrics)continue;
    lines.push(...decisionSummary(r),...decisionDetails(r),'Measured through '+date(r.metrics.end)+' · '+activity(r),
      ['Role',...Object.values(fields),'Last observation and holds'].join(' | '));
    for(const row of [{...r.metrics.totals,label:'Total',eligible:true},...Object.values(r.metrics.roles)]){
      lines.push(row.label+' | '+(row.eligible?Object.keys(fields).map(k=>val(row,k)).join(' | '):'Unavailable')+' | '+detail(row));
    }
  }
  return lines.join('\n');
}

export function mountTests({panel,url,owner,agent,chat,binding,csrf,live,changed,saved}){
  const dialog=el('dialog','ddt');
  dialog.setAttribute('aria-label','Engagement tests');
  dialog.innerHTML=`
    <div class="ddt-head"><div><small>DDD / MAIN FEED</small><h2>Engagement tests</h2></div>
    <button type="button" data-close aria-label="Close tests">×</button></div>
    <div class="ddt-tabs" role="tablist" aria-label="Test modes"></div>
    <div class="ddt-body" role="tabpanel" tabindex="0">
      <div class="ddt-setup"><p></p><div class="ddt-controls">
        <label>Duration <select aria-label="Duration"><option value="30">30 min</option><option value="35">35 min</option><option value="40">40 min</option><option value="45">45 min</option></select></label>
        <button type="button" class="ddt-primary" data-start>Start test</button>
      </div></div>
      <div class="ddt-active"><strong></strong><progress></progress><p></p><button type="button" data-cancel>Cancel test</button></div>
      <div class="ddt-content"></div>
    </div>
    <div class="ddt-foot"><span role="status"></span><button type="button" data-refresh>Refresh</button>
      <button type="button" data-copy>Copy results</button></div>`;
  panel.append(dialog);
  const $=s=>dialog.querySelector(s);
  const tabs=$('.ddt-tabs'),body=$('.ddt-body'),content=$('.ddt-content'),status=$('[role=status]');
  const start=$('[data-start]'),cancel=$('[data-cancel]'),select=$('select'),refreshButton=$('[data-refresh]'),copy=$('[data-copy]');
  let mode='open',data=null,request=null,disposed=false,lastRead=0,clock=0,poll=0,initial=true,error='',cached='';
  const valid=()=>!disposed&&live();
  const running=()=>data?.active;
  function choose(key){
    mode=key;initial=false;body.scrollTop=0;draw();
  }
  for(const [key,name] of Object.entries(modes)){
    const tab=el('button','',name);tab.type='button';tab.dataset.mode=key;tab.setAttribute('role','tab');
    tab.onclick=()=>choose(key);
    tab.onkeydown=e=>{
      if(!['ArrowLeft','ArrowRight','Home','End'].includes(e.key))return;
      e.preventDefault();
      const keys=Object.keys(modes);
      const index=e.key==='Home'?0:e.key==='End'?2:(keys.indexOf(key)+(e.key==='ArrowLeft'?2:1))%3;
      tabs.children[index].click();tabs.children[index].focus();
    };
    tabs.append(tab);
  }
  function tick(){
    const r=running();if(!r||!dialog.open)return;
    const now=data.now+Math.floor((performance.now()-lastRead)/1000);
    const armed=r.outcome==='armed';
    const seconds=Math.max(0,r.end-now);
    $('.ddt-active strong').textContent=modes[r.mode]+' · '+(armed?'Armed':seconds?duration(seconds)+' left':'Checking results…');
    const bar=$('progress');bar.max=r.end-r.start;bar.value=armed?0:Math.max(0,now-r.start);
    $('.ddt-active p').textContent=armed?
      'Close the entire browser now. Wait at least '+(r.minutes+2)+' minutes after closing before reopening. Any Chat check-in resets the 90-second wait.':
      'Ends '+date(r.end)+(r.mode==='open'?' · Keep this Chat open. You can close DDD.':' · Reopening Chat early interrupts this test.');
    if(!seconds&&!request&&!error)void refresh();
  }
  function stats(rows,keys,compare=false){
    const grid=el('dl',compare?'ddt-compare':'ddt-grid');
    if(compare){
      const h=el('div');
      for(const s of ['Metric','Open','Closed',data.comparable&&data.current_pair!==false?'Change':''])h.append(el('b','',s));
      grid.append(h);
    }
    for(const k of keys){
      const box=el('div');box.append(el('dt','',fields[k]));
      for(const r of rows)box.append(el('dd','',val(r,k)));
      if(compare){
        const a=rows[0]?.[k],b=rows[1]?.[k],diff=Math.round((b-a)*1e6)/1e6;
        const show=data.comparable&&data.current_pair!==false&&Number.isFinite(a)&&Number.isFinite(b)&&k!=='last_at';
        box.append(el('dd','',show?(diff>0?'+':'')+val({[k]:diff},k):''));
      }
      grid.append(box);
    }
    return grid;
  }
  function results(runs,compare){
    const expanded=new Set([...content.querySelectorAll('details[open]')].map(n=>n.dataset.key));
    const focus=document.activeElement?.parentElement?.dataset.key;
    const summaryRow=(label,key,rows,open=false)=>{
      const d=el('details'),head=el('summary');d.dataset.key=key;d.open=expanded.has(key)||open;
      head.append(el('strong','',label));
      for(const k of short)head.append(el('span','',rows.map(r=>val(r,k)).join(' / ')));
      d.append(head);
      const fill=()=>{
        if(!d.open||d.children.length!==1)return;
        rows.forEach((row,i)=>{
          const text=detail(row);
          if(text)d.append(el('p','ddt-role-note',(compare?(i?'Closed':'Open')+' · ':'')+text));
        });
        if(rows.some(row=>row.eligible))d.append(stats(rows,Object.keys(fields),compare));
      };
      d.ontoggle=fill;fill();return d;
    };
    const block=document.createDocumentFragment();
    if(mediaNow(data))block.append(el('p','ddt-info',mediaNow(data)));
    if(compare)block.append(el('p',data.comparable&&data.current_pair!==false?'ddt-info':'ddt-warn',comparison(data)));
    for(const r of runs){
      block.append(el('h3','',modes[r.mode]+' · '+r.minutes+' min · '+r.outcome),
        el('p','ddt-dates',date(r.start)+' – '+date(r.end)),
        el('p','ddt-facts',proof(r).join('\n')));
      const reliability=reliabilityLines(r);
      if(reliability.length){
        const section=el('details','ddt-more');
        section.dataset.key='reliability-'+r.mode;section.open=expanded.has(section.dataset.key);
        section.append(el('summary','',reliability[1]));
        for(const item of reliability.slice(2))section.append(el('p','ddt-role-note',item));
        block.append(el('p',r.reliability.complete?'ddt-info':'ddt-warn',reliability[0]),section);
      }
      const timeline=attemptTimeline(r);
      if(timeline.length){
        const trail=el('details','ddt-more');trail.dataset.key='attempts-'+r.mode;trail.open=expanded.has(trail.dataset.key);
        trail.append(el('summary','',timeline[0]));
        for(const item of timeline.slice(1))trail.append(el('p','ddt-role-note',item));
        block.append(trail);
      }
      for(const warning of warnings(r))block.append(el('p','ddt-warn',warning));
      if(r.metrics){
        block.append(el('p','ddt-info',decisionSummary(r).join('\n')),
          el('p','ddt-caption',activity(r)+' · Measured through '+date(r.metrics.end)));
        const steps=decisionDetails(r);
        if(steps.length){
          const trail=el('details','ddt-more');trail.dataset.key='routing-'+r.mode;trail.open=expanded.has(trail.dataset.key);
          trail.append(el('summary','','OB1 decision history · '+modes[r.mode]));
          for(const step of steps)trail.append(el('p','ddt-role-note',step));
          block.append(trail);
        }
      }
    }
    if(runs.length===(compare?2:1)&&runs.every(r=>r.metrics)){
      const rows=runs.map(r=>r.metrics.totals);
      if(compare)block.append(stats(rows,[...highlights,...Object.keys(fields).filter(key=>!highlights.includes(key))],true));
      else {
        block.append(stats(rows,highlights));
        const more=el('details','ddt-more');more.dataset.key='all';more.open=expanded.has('all');
        more.append(el('summary','','All metrics and push evidence'),stats(rows,Object.keys(fields)));block.append(more);
      }
      block.append(el('h3','','Specialists and OB1'),el('p','',compare?'Open / closed per role. Select a row for all measures.':'Select a role for reviews, handoffs, results, costs and push evidence.'));
      const top=el('div','ddt-row');for(const label of ['Role','Checks','Reviews','Done','Posts'])top.append(el('b','',label));
      block.append(top);
      for(const [key,role] of Object.entries(runs[0].metrics.roles)){
        block.append(summaryRow(role.label+(role.eligible?'':' · Unavailable'),key,runs.map(r=>r.metrics.roles[key])));
      }
    }
    if(runs.length)block.append(el('p','ddt-caption',guide+' Push counts cover linked Main Feed records. '+note));
    if(!runs.length&&!error&&!request){
      block.append(el('h3','','What this test records'));
      for(const [title,detail] of [
        ['Worker activity','Chat signals, independent checks and gaps in processing.'],
        ['28 specialists and OB1','Reviews, assignments, handoffs, completed work and retries by role.'],
        ['Visible engagement','Main Feed posts, replies, feedback and available notification receipts.'],
        ['Processing cost','Model calls, reported tokens, estimated cost and pickup time.']
      ]){
        const row=el('div','ddt-guide');row.append(el('strong','',title),el('span','',detail));block.append(row);
      }
    }
    content.replaceChildren(block);
    if(focus)Array.from(content.querySelectorAll('details')).find(n=>n.dataset.key===focus)?.firstChild.focus({preventScroll:true});
  }
  function siteDiagnostics(d){
    const date=t=>t?new Date(t*1000).toLocaleString():'—';
    const handoffs=[];
    if(d?.siteChecks?.length)for(const r of [d.active,d.runs?.open,d.runs?.closed]){
      const h=r?.metrics?.site_handoffs;
      if(!h)continue;
      handoffs.push(['Chat '+r.mode+' · OB1 site handoffs',h.assigned+' assigned',h.received+' received',
        h.verified+' verified',h.withdrawn+' withdrawn',h.longest_seconds==null?'':'Longest completion '+h.longest_seconds+'s',
        h.retention_limited?'Recent history only':''].filter(Boolean).join(' · '));
    }
    return handoffs.concat((d?.siteChecks||[]).flatMap(s=>[
      ['Current site · '+s.origin+' · Workspace '+s.workspace+' · '+s.status,
      'Approved '+date(s.approved),'First verified '+date(s.first),'Scheduled attempt '+date(s.attempt),
      'Last manual sync '+date(s.manual),'Last Stoneward worker receipt '+date(s.worker),'Source '+s.source,'Open issues '+s.open_cases,
      s.retry?'Retry eligible '+date(s.retry):'',s.live_pending?'Live card queued':'','Contact '+date(s.contact),'Verified through '+date(s.verified),
      'Sequence '+s.sequence,'Pending '+s.pending,'Oldest '+date(s.oldest),'Duplicates suppressed '+s.duplicates,
      'Last event '+date(s.activity),'Next report '+date(s.next),'Last card created '+date(s.delivery),'Last content update '+date(s.content_updated),
      s.incomplete.length?'Incomplete '+s.incomplete.join(', '):''].filter(Boolean).join(' · '),
      ...Object.entries(s.windows||{}).map(([name,w])=>[
        s.origin+' · Chat '+w.mode+(name==='running'?' so far':'')+(w.joined?' · Joined mid-test':''),
        w.worker+' worker batches',w.manual+' manual',w.legacy?w.legacy+' unknown source':'',
        w.accepted+' accepted events',w.duplicates+' repeated',w.partials+' partial batches',
        w.accepted_by_source?'Accepted by worker '+w.accepted_by_source.worker+' / manual '+w.accepted_by_source.manual+' / legacy '+w.accepted_by_source.legacy:'',
        'Peak queue '+w.peak,'Max sync delay '+w.lag+'s',
        Number.isFinite(w.event_lag)?'Oldest event at receipt '+w.event_lag+'s ('+w.event_count+' events)':'No event delay sample',
        w.clock_skew?w.clock_skew+' events ahead of server clock':'','Last card created '+date(w.delivery),'Last content update '+date(w.content_updated)
      ].filter(Boolean).join(' · '))
    ]));
  }
  function draw(){
    const compare=mode==='compare',active=running();
    for(const t of tabs.children){
      t.setAttribute('aria-selected',String(t.dataset.mode===mode));t.tabIndex=t.dataset.mode===mode?0:-1;
    }
    body.setAttribute('aria-label',modes[mode]);
    $('.ddt-setup').hidden=compare||!!active;
    $('.ddt-active').hidden=!active;
    $('.ddt-setup p').textContent=mode==='open'?
      'Keep one Main Feed tab visible and focused. Hidden tabs invalidate the comparison. A gap of more than two minutes between Chat signals interrupts the test.':
      'Arm the test, then close the browser and every VP3 Chat on other devices. Measurement begins after 90 seconds of silence. Return after the full duration plus two minutes.';
    const prior=data?.runs[mode];
    start.textContent=mode==='open'?'Start test':'Arm test';
    start.disabled=!data||!!request||!!error;
    cancel.disabled=!!request||!!error;
    refreshButton.disabled=!!request;copy.disabled=!data||!!error;
    const visible=compare?[data?.runs.open,data?.runs.closed]:[active?.mode===mode?active:prior];
    results(visible.filter(Boolean),compare);
    for(const line of siteDiagnostics(data))content.prepend(el('p','ddt-caption',line));
    if(!compare&&!active)content.prepend(el('p','ddt-caption',prior?
      'A successful retest replaces this result. Copy it first to keep a record.':'Results are available for 24 hours. Use the same duration for both tests.'));
    if(reasons[data?.last_issue])content.prepend(el('p','ddt-warn',reasons[data.last_issue]));
    status.textContent=error||(request?'Reading…':data?'Updated '+new Date(data.now*1000).toLocaleTimeString():'');
    tick();
  }
  async function read(action='status'){
    if(!valid()||request)return;
    const controller=new AbortController();request=controller;
    const body=new URLSearchParams({action,owner,agent,chat,csrf_token:csrf});
    if(action==='start'){
      body.set('minutes',select.value);body.set('mode',mode);
      if(data.runs[mode])body.set('id',data.runs[mode].id);
    }
    if(action==='cancel')body.set('id',data.active.id);
    const slow=setTimeout(()=>{
      if(valid()&&request===controller)status.textContent=data?'Stale · last snapshot '+date(data.now)+' · still reading…':'Still reading…';
    },5000);
    const timeout=setTimeout(()=>controller.abort(),15000);
    start.disabled=cancel.disabled=refreshButton.disabled=true;status.textContent='Reading…';
    try{
      const res=await fetch(url,{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',body,
        signal:controller.signal,headers:{'X-VP3-Working-Attention':binding,...(action==='start'&&window.VP3DddDocumentV14?.()?{'X-VP3-DDD-Tab':window.VP3DddDocumentV14()}:{}),Accept:'application/json'}});
      if(!res.ok)throw res.status;
      const result=await res.json();
      if(!valid()||request!==controller)return;
      if(!result.ok||result.owner!==owner||result.agent!==agent||result.chat!==chat||!result.data?.runs||!Number.isFinite(result.data.now))throw 403;
      data=result.data;lastRead=performance.now();error='';
      if(initial){
        mode=data.active?.mode||(data.runs.open&&data.runs.closed?'compare':data.runs.closed?'closed':'open');
        select.value=String(data.active?.minutes||data.runs.open?.minutes||data.runs.closed?.minutes||45);
        initial=false;
      }
      cached=[summary(data),...siteDiagnostics(data)].join('\n');
    }catch(code){
      if(!valid()||request!==controller)return;
      // Only a transient status read can reuse a prior complete public result.
      // Never reuse on scope, credential or binding errors, or after a mutation.
      const transient=action==='status'&&data&&!data.active&&
        (code===502||code===503||code===504||code?.name==='AbortError'||code?.name==='TypeError');
      if(transient){
        error='Test data unavailable. Showing the previous report from '+date(data.now)+'. Refresh to retry.';
        cached=error+'\n'+[summary(data),...siteDiagnostics(data)].join('\n');
        return;
      }
      data=null;cached='';
      error=code===403?'Open the linked private Main Feed with proactive work enabled.':
        code===419?'Session expired. Reload Chat.':code===409?'Test changed or another test is active. Refresh.':'Test data unavailable. Refresh to retry.';
    }finally{
      clearTimeout(slow);clearTimeout(timeout);
      if(request===controller){
        request=null;
        if(valid()){draw();changed();}
      }
    }
  }
  const refresh=()=>read();
  start.onclick=()=>void read('start');cancel.onclick=()=>void read('cancel');
  refreshButton.onclick=refresh;
  copy.onclick=async()=>{
    if(!valid()||!cached)return;
    try{await navigator.clipboard.writeText(cached);status.textContent='Results copied.';}
    catch{status.textContent='Use Download report in DDD.';}
  };
  $('[data-close]').onclick=()=>dialog.close();
  dialog.onkeydown=e=>e.stopPropagation();
  dialog.oncancel=e=>{e.preventDefault();e.stopPropagation();dialog.close();};
  dialog.onclose=()=>clearInterval(clock);
  poll=setInterval(()=>{if(running()&&valid())void refresh();},45000);
  if(saved)void refresh();
  return {
    open(){
      if(!valid()||dialog.open)return;
      draw();dialog.showModal();tick();
      if(!data||performance.now()-lastRead>5000)void refresh();
      clock=setInterval(tick,1000);

    },
    refresh,report:()=>valid()?(cached||(error?'Engagement tests · '+error:'')):'',
    dispose(){disposed=true;request?.abort();clearInterval(clock);clearInterval(poll);dialog.remove();data=null;cached='';}
  };
}
