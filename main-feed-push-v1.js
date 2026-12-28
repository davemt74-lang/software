(() => {
  'use strict';
  const cfg=window.STONEFELLOW_NOTIFICATION_DRAWER;
  if(!cfg?.mainPush||!cfg.csrf||!Number.isSafeInteger(cfg.userId))return;
  const app=new URL('./chat.php',location.href),worker=new URL('./main-feed-worker-v1.js',app);
  const endpoint=new URL('./api/main-feed-push-v1.php',app);
  const marker=id=>'vp3-main-on:'+app.pathname+':'+id;
  const off=id=>'vp3-main-off:'+app.pathname+':'+id;
  const consent=id=>'vp3-main-consent:'+app.pathname+':'+id+':'+endpointHash;
  const apple=/iPhone|iPad|iPod/.test(navigator.userAgent)||(navigator.platform==='MacIntel'&&navigator.maxTouchPoints>1);
  const installed=()=>navigator.standalone===true||matchMedia('(display-mode: standalone)').matches;
  const hash=async text=>Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256',new TextEncoder().encode(text))),
    n=>n.toString(16).padStart(2,'0')).join('');
  const decode=key=>Uint8Array.from(atob(key.replaceAll('-','+').replaceAll('_','/')+'='),c=>c.charCodeAt(0));
  const stateLabels={
    upgrade_required:'Run Admin → Database Upgrade to install alerts.',
    off:'Background delivery is off in Admin → Phone.',
    enrollment_off:'Enable notification enrollment in Admin → Phone.',
    credential_unavailable:'Check notification credentials in Admin → Phone.',
    worker_unavailable:'No recent notification worker check-in. Delivery is unconfirmed.',
    transport_unavailable:'The server cannot send alerts. Check its PHP runtime in Admin → Phone.'
  };
  const outcomes={not_displayed:'The device could not display the last alert. Check notification settings.',queued:'Test queued. Waiting for the worker.',accepted:'Push service accepted the alert. Display unconfirmed.',
    opened:'The last alert was opened on this device.',shown:'The browser accepted the last notification. Display is unconfirmed.',uncertain:'The last send could not be confirmed.',
    failed:'The last alert failed. Check Admin → Phone.',retry:'Waiting to retry delivery.',expired:'Subscription expired. Reconnect to resume.',
    unavailable:'The last delivery check failed. The worker will check again.'};
  let testUntil=0,reg,sub,data,endpointHash='',busy=false,host,timer,report,button,test,preview;
  let routes,ownerPanel,problem='',limitation='',pendingTest=null,pendingPhone=null,phoneError='';
  let panelHome=null,diagnosticUpdate=null,refreshAfterWrite=false;
  const permitted=()=>window.Notification?.permission==='granted';
  const eventKinds={chat:'Chat',gmail:'Gmail',image_ready:'Image Generator',phone_stream:'Live stream',
    phone_location:'Location sharing',youtube:'YouTube',music:'Music',youtube_play:'YouTube playback',
    playlist_play:'Playlist',listening:'Listening',agent_post:'Agent post',reminder:'Reminder',gmail_arrival:'Gmail',image:'Image Generator',agent_result:'Agent activity',
    profile_visit:'Profile visit',profile_message:'Profile chat',profile_call:'Profile call',
    eyes_report:'Agent Eyes',image_concept:'Image concept',check_in:'Agent check-in',initiative:'Proactive update',
    private_chat:'Phone chat',playlist:'Playlist',stream:'Live stream',location:'Location sharing',test:'Test',opportunity:'Opportunity'};
  const routingReasons={
    ready:'Set up for immediate alerts',chat_only:'Chat only. Approve Inbox access for private agent alerts.',
    wrong_agent:'This phone’s Inbox does not include Main Feed.',renew_approval:'Renew approval after the account change.',
    pairing_changed:'The pairing changed. Renew Inbox access.',phone_off:'Notifications are off on this phone.',
    inbox_off:'Inbox alerts are off. Check Permissions.',no_subscription:'Open the installed Phone app to reconnect notifications.',
    deferred:'Activity goes to the briefing or Chat.',key_changed:'The server key changed. Reconnect notifications.',
    agent_unavailable:'Select an available agent.',expired:'Subscription expired. Reconnect notifications.'};
  const stages={queued:'Waiting for delivery',claimed:'Worker picked up',sending:'Sending',retry:'Retry scheduled',
    expired_before_pickup:'Expired before pickup',retry_expired:'Retry window expired',
    accepted:'Push service accepted · device unconfirmed',shown:'Browser accepted for display',opened:'Opened',
    not_displayed:'Display failed',uncertain:'Delivery unknown',expired:'Expired',cancelled:'Cancelled',
    failed:'Delivery failed',skipped:'Skipped'};
  const reasons={missing_consent:'Local approval missing. Reopen Activity Center.',permission_blocked:'Browser permission blocked.',
    storage_unavailable:'Allow site storage.',endpoint_changed:'Reconnect this browser.',verification_failed:'Could not recheck approval.',
    display_failed:'The browser rejected display.',preview_failed:'No safe preview was available.',no_browser:'No active Main Feed subscription.',
    no_inbox:'No subscribed phone with matching Inbox access.',queue_capacity:'Phone queue full. Will retry.',
    source_unavailable:'The source is unavailable or has been withdrawn.',not_eligible:'No current alert for this item.',
    outside_scope:'Outside this agent’s private Chat or no longer available.',before_consent:'Predates approval.',
    grant_changed:'Inbox approval changed.',route_or_read:'Check read status and routing.',storage_retry:'Storage unavailable. Will retry.',
    owner_off:'Owner alerts were off for this phone.',worker_retry:'Worker interrupted. Will retry.',expired:'The alert window expired.'};
  const routeLabels={now:'immediate',brief:'briefing',chat:'Chat'};
  const cleanCode=value=>typeof value==='string'&&/^[a-z][a-z0-9_]{0,63}$/.test(value)?value:'';
  function eventLine(e){
    const kind=cleanCode(e.kind),stage=cleanCode(e.stage),reason=cleanCode(e.reason),times=[];
    for(const k of ['created','worker','attempt','accepted','shown','failed','opened','retry']){
      if(Number.isSafeInteger(e[k])&&e[k]>0)times.push(k+' '+new Date(e[k]*1000).toLocaleTimeString());
    }
    const title=eventKinds[kind]||kind.replaceAll('_',' ')||'Activity';
    const trace=/^[0-9a-f]{10}$/.test(e.trace)?' #'+e.trace:'';
    return [title+trace,stages[stage]||stage,!['waiting','provider_accepted'].includes(reason)&&(reasons[reason]||reason.replaceAll('_',' ')),
      times.join(' → ')].filter(Boolean).join(' · ');
  }
  function routeLabel(d){
    if(d.reason==='wrong_agent'){
      if(d.channel==='main')return 'This browser is linked to a previous feed. Reconnect notifications.';
      if(data.routes.feed_scope==='original')return 'Main Feed uses the original Chat. This phone has the named Inbox only.';
      if(d.agent_scope==='original')return 'This phone has the original Chat Inbox. Main Feed uses the named Inbox.';
    }
    return routingReasons[cleanCode(d.reason)]||'Check setup';
  }
  function deviceLines(d){
    const result=[routeLabel(d),d.registered?'Subscription saved':'No current subscription'];
    if(d.channel==='phone'){
      result.push('Notifications '+(d.notifications?'on':'off'),'Inbox alerts '+(d.inbox?'on':'off'),
        d.approval==='device'?'Device approval':d.approval==='owner_session'?'Owner session approval':'Inbox access missing',
        'Activity '+(routeLabels[d.activity_route]||'unknown'),'Drafts '+(routeLabels[d.draft_route]||'unknown'));
    }
    return [result.join(' · '),...(Array.isArray(d.activity)?d.activity.slice(0,6).map(eventLine):[]),
      ...(d.test?['Last test · '+eventLine(d.test)]:[])];
  }
  function routeInfo(){
    if(!data?.routes?.available)return null;
    const r={...data.routes,...data.routes.companions};
    const summary={};
    for(const k of ['browsers','phones','authorized','off','renew','wrong_agent','registered']){
      if(!Number.isSafeInteger(r[k])||r[k]<0)return null;
      summary[k]=r[k];
    }
    summary.deferred=Number.isSafeInteger(r.deferred)?r.deferred:0;
    const e=r.last;
    if(e&&Number.isSafeInteger(e.age)&&e.age>=0&&e.age<=86400&&Object.hasOwn(outcomes,e.outcome))
      summary.last=(Object.hasOwn(eventKinds,e.kind)?eventKinds[e.kind]:'Activity')+' · '+e.outcome+' · '+e.age+'s ago';
    if(Array.isArray(r.devices))summary.devices=r.devices.map((d,i)=>[
      (d.channel==='phone'?'Phone ':'Browser ')+(i+1)+(d.here?' (here)':''),...deviceLines(d)].join(' · '));
    for(const channel of ['main','phone']){
      const entries=r.unrouted?.[channel];
      if(Array.isArray(entries))summary[channel+'Skipped']=entries.slice(0,3).map(eventLine);
    }
    return summary;
  }
  function renderRoutes(){
    const r=routeInfo();
    const expanded=new Set(Array.from(routes.querySelectorAll('details')).flatMap((row,index)=>row.open?[index]:[]));
    routes.hidden=!r;
    routes.textContent='';
    if(!r)return;
    const name=data.routes.agent||'Your agent';
    const line=t=>{const p=document.createElement('p');p.textContent=t;routes.append(p);return p;};
    if(data.routes.owner_phones){
      if(r.phones)line(r.authorized+' of '+r.phones+' other phones set up for Inbox alerts.');
    }else line(name+(data.routes.feed_scope==='original'?' · Original Chat':'')+' · '+r.browsers+' Main Feed subscription'+(r.browsers===1?'':'s')+' · '+r.authorized+' of '+r.phones+' paired phones set up for agent alerts.');
    if(r.last)line('Last activity alert here · '+r.last);
    for(const [i,d] of (data.routes.devices||[]).entries()){
      const block=document.createElement('details'),summary=document.createElement('summary');
      summary.textContent=[d.label,d.agent,routeLabel(d)].filter(Boolean).join(' · ');
      block.append(summary);
      for(const text of deviceLines(d)){
        const p=document.createElement('p');p.textContent=text;block.append(p);
      }
      if(!d.activity?.length){const p=document.createElement('p');p.textContent='No recent activity alert recorded.';block.append(p);}
      block.open=expanded.has(i);routes.append(block);
    }
    for(const channel of ['main','phone']){
      const missed=r[channel+'Skipped'];
      if(missed?.length)line((channel==='main'?'Browser':'Connected Inbox')+' · '+missed[0]);
    }
    if(r.phones>r.authorized){
      const why=r.renew?'Renew Inbox access after an account or pairing change.':
        r.wrong_agent?'To switch the phone’s Inbox, choose Use Main Feed and save Inbox access.':
        r.deferred?'This phone routes activity to a briefing or Chat. Choose immediate activity alerts on the phone.':
        r.off?'Check Notifications on the phone and in Inbox access.':
        !r.registered?'Open the phone app and turn on Notifications.':
        'Phone Chat works separately. To receive private updates, approve Inbox access for '+name+' on your own phone.';
      const p=line(why+' '),link=document.createElement('a');
      link.href=new URL(r.wrong_agent?'./phone-tracking.php?section=access':'./phone-tracking.php',app).href;
      link.textContent='Phone Tracking → Permissions';
      p.append(link);
    }
  }
  const store=id=>'vp3-main-receipts:'+app.pathname+':'+id;
  const testStages={queued:'Waiting for the worker.',accepted:'Push service accepted. Waiting for the browser.',
    expired_before_pickup:'Expired before pickup. No delivery attempt was made.',retry_expired:'The retry window expired.',
    shown:'Browser accepted. Tap the test notification to verify opening.',opened:'Main Feed test opened on this device.',
    not_displayed:'Browser reported a display failure. Check notification permissions.',
    failed:'Delivery failed.',expired:'Reconnect notifications.',retry:'Delivery retry pending.',unconfirmed:'No opening confirmed.'};
  function latestTest(){
    if(pendingTest)return null;
    const t=data?.last_test;
    return data?.subscribed&&permitted()&&Number.isSafeInteger(t?.age)&&t.age>=0
      &&t.age<=86400&&Object.hasOwn(testStages,t.stage)?t:null;
  }
  // No installation identifier, endpoint, message or proof enters DDD.
  window.VP3MainPushHealthV1=()=>({subscribed:!!data?.subscribed&&permitted(),
    ...(ownerPhones().length?{ownerPhones:ownerPhones().map(p=>({
      enabled:p.enabled===true,reason:cleanCode(p.reason),test:cleanCode(p.test?.stage),activity:cleanCode(p.activity?.stage)
    }))}:{}),
    checked:!!data,...(routeInfo()?{routes:routeInfo()}:{}),...(problem?{problem}:{}),stage:latestTest()?.stage||'',seconds:latestTest()?.age??null,
    ...(data&&(!data.subscribed||!permitted())?{reason:window.Notification?.permission==='denied'?'blocked':
      !permitted()?'permission':data?.result==='expired'||sub?'reconnect':'off'}:{})});
  // Compose the modal and copied report from the same redacted snapshot.
  // Keep phone names on the signed-in settings panel only.
  const integer=n=>Number.isSafeInteger(n)&&n>=0?n:0;
  const when=n=>integer(n)&&n<1e11?new Date(n*1000).toLocaleString(undefined,{dateStyle:'short',timeStyle:'medium'}):'No timestamp';
  const readable=code=>cleanCode(code).replaceAll('_',' ');
  const ownerReasons={ready:'On',off:'Off',renew:'Confirm this phone again',phone_off:'Phone notifications off',
    no_subscription:'Missing phone subscription',expired:'Expired subscription',key_changed:'Subscription key changed'};
  const wakeLabels={available:'Available',response_release_unavailable:'Unavailable. The web server cannot release the response before launch.',
    process_launch_disabled:'Unavailable. PHP process launch is disabled.',cli_unavailable:'Unavailable. No runnable CLI worker was found.'};
  function workerSummary(){
    const w=data?.push_debug,q=data?.queue,lines=[];
    if(w){
      const last=integer(w.worker_at),time=integer(w.at);
      lines.push('Snapshot · '+when(time)+' · Delivery '+readable(data.phone_delivery_state||data.state));
      lines.push(['Scheduled push check',readable(w.heartbeat),last?when(last):'No check-in recorded',
        last>time+5?'Server clock ahead':last?Math.max(0,time-last)+'s ago':'',
        w.interval?'Cloud interval '+integer(w.interval)+'s':'', 'Freshness limit '+integer(w.fresh_for)+'s'].filter(Boolean).join(' · '));
      lines.push(['Transport',last?(w.transport?'Ready at last check':'Unavailable at last check'):'Not checked',
        /^[0-9]+\.[0-9]+(?:\.[0-9]+)?$/.test(w.runtime)?'PHP '+w.runtime:'',readable(w.code)].filter(Boolean).join(' · '));
      lines.push('On-demand launch · '+(wakeLabels[cleanCode(w.wake)]||'Unknown'));
      const test=latestTest();
      if(test&&integer(test.created))lines.push('Last browser test · '+when(test.created)+' · '+testStages[test.stage]+
        ' · '+integer(test.attempts)+' attempts · Last scheduled worker check '+(integer(test.worker_at)?when(test.worker_at):'not recorded'));
      for(const r of (w.checkpoints||[]).slice(0,7)){
        const duration=Math.max(0,integer(r.at)-integer(r.started));
        lines.push(['Worker',readable(r.mode),readable(r.stage),readable(r.issue),when(r.at),
          duration+'s from start',Math.max(0,time-integer(r.at))+'s ago'].filter(Boolean).join(' · '));
      }
      if(!w.checkpoints?.length)lines.push('No worker checkpoints recorded on this server yet.');
    }else lines.push(data?.push_debug_error?'Worker status read failed.':'Waiting for a full notification status check.');
    if(q){
      lines.push('Browser queue · '+integer(q.browser_tests)+' tests · '+(q.browser_items==null?'activity count unavailable':integer(q.browser_items)+' activity items'));
      if(q.routing!=null)lines.push('Awaiting routing · '+integer(q.routing)+' items · '+integer(q.due)+' due now');
      const pending=['queued','retry','claimed','sending'].filter(k=>integer(q[k]?.count));
      if(!pending.length)lines.push('Phone queue · No pending items');
      for(const k of pending)lines.push('Phone queue · '+integer(q[k].count)+' '+k+' · oldest '+when(q[k].oldest)+
        (k==='retry'?' · next retry '+when(q[k].due):''));
    }else if(data?.queue_error)lines.push('Could not read the owner’s pending queues.');
    return lines;
  }
  function pushSnapshot(){
    const entries=[],routes=[],summary=workerSummary(),w=data?.push_debug;
    const add=(label,e)=>{
      if(!e)return;
      const kind=cleanCode(e.kind),stage=cleanCode(e.stage),issue=cleanCode(e.reason||e.code);
      const created=integer(e.created)||(integer(w?.at)&&Number.isSafeInteger(e.age)?w.at-e.age:0);
      const latest=Math.max(created,...['attempt','accepted','shown','failed','opened'].map(k=>integer(e[k])));
      const title=(eventKinds[kind]||readable(kind)||'Activity')+(/^[a-f0-9]{10}$/.test(e.trace)?' #'+e.trace:'');
      const state=stage==='shown'&&!/browser/i.test(label)?'Phone accepted for display':stages[stage]||readable(stage)||'No result';
      const steps=[],parts=[];
      const times={created,queued:e.queued,worker:e.worker,attempt:e.attempt,accepted:e.accepted,shown:e.shown,failed:e.failed,opened:e.opened,retry:e.retry};
      for(const [key,time] of Object.entries(times)){
        const at=integer(time);
        if(!at)continue;
        const name=key==='attempt'&&['skipped','queued'].includes(stage)?'Route check':key[0].toUpperCase()+key.slice(1);
        const elapsed=created&&at>=created&&key!=='created'?'+'+(at-created)+'s':'';
        steps.push({name,at,elapsed});
      }
      if(e.attempts!=null)parts.push(integer(e.attempts)+(e.attempts===1?' attempt':' attempts'));
      if(integer(e.http))parts.push('Provider HTTP '+e.http);
      if(issue&&!['provider_accepted','waiting'].includes(issue))parts.push(reasons[issue]||readable(issue));
      if(integer(e.expires)&&['queued','retry','claimed','sending','expired'].includes(stage))parts.push('Expiry '+when(e.expires));
      const timeline=steps.map(s=>s.name+' '+when(s.at)+(s.elapsed?' ('+s.elapsed+')':''));
      entries.push({label,title,stage,state,latest,steps,note:parts.join(' · '),detail:[...timeline,...parts].join(' · ')});
    };
    const history=(label,h,fallback)=>{
      for(const e of h?.activity?.length?h.activity:[fallback?.activity])add(label,e);
      for(const e of h?.tests?.length?h.tests:[h?.test||fallback?.test])add(label,e);
    };
    const phones=ownerPhones();
    if(data?.owner_phones_error)routes.push('Owner phones · Status read failed');
    else if(data?.owner_phones)routes.push('Owner phones · '+phones.filter(p=>p.enabled).length+' of '+phones.length+' enabled for Main Feed');
    phones.forEach((p,i)=>{
      const label='Owner phone '+(i+1);
      routes.push(label+' · '+(ownerReasons[cleanCode(p.reason)]||'Unavailable')+(p.history_error?' · History read failed':''));
      history(label,p.history,p);
      if(p.phone_history_error)routes.push(label+' · Phone app history read failed');
      history(label+' · Phone app',p.phone_history);
    });
    const r=data?.routes;
    if(r?.available){
      let browser=0,phone=0;
      for(const d of r.devices||[]){
        const label=d.channel==='phone'?'Connected Inbox '+(++phone):d.here?'This browser':'Other browser '+(++browser);
        routes.push(label+' · '+deviceLines(d)[0]);
        history(label,d);
      }
      for(const channel of ['main','phone'])for(const e of r.unrouted?.[channel]||[])add(channel==='main'?'Browser routing':'Inbox routing',e);
    }else if(data)routes.push(r?.available===false?'Browser and Inbox history read failed.':'Detailed history awaiting refresh.');
    const permission=window.Notification?.permission;
    routes.push(['This browser',installed()?'Installed app':'Browser tab',
      'Permission '+(['default','denied','granted'].includes(permission)?permission:'unavailable'),
      reg?.active?'Service worker active':'Service worker unconfirmed',
      sub?'Local subscription found':'No verified local subscription',data?.subscribed?'Server subscription saved':'No verified server subscription',
      data?.preview?'Previews on':'Previews off'].join(' · '));
    entries.sort((a,b)=>b.latest-a.latest);
    const state=data?.phone_delivery_state||data?.state;
    const enabled=phones.some(p=>p.enabled)||(data?.subscribed&&permitted())||routeInfo()?.authorized>0;
    const label=problem?'Check failed':!data?'Check status':state==='worker_unavailable'?'Check late':
      state==='off'?'Off':state!=='ready'?'Check setup':enabled?'On':'Set up';
    const warning=problem?'Last request failed · '+readable(problem):
      !data?'Checking notification status…':state==='worker_unavailable'?
      'No recent notification worker check-in. '+(data.test_available?'Tests can queue while waiting for pickup.':'Delivery is unconfirmed.'):
      stateLabels[state]||'';
    const requests=trail.slice().reverse().map(r=>[
      new Date(r.at).toLocaleTimeString(),readable(r.action),readable(r.state),readable(r.reason),
      r.status?'HTTP '+r.status:'No HTTP response',r.ms+' ms'
    ].filter(Boolean).join(' · '));
    return {label,warning,summary,routes,entries,requests,at:integer(w?.at),busy};
  }
  // A DDD repaint reads the same snapshot for the footer, modal and export.
  // Reformat timelines only when a new reading or request actually arrives.
  let lastSnapshot;
  window.VP3MainPushDiagnosticsV1=()=>{
    const last=trail.at(-1);
    if(lastSnapshot?.data!==data||!lastSnapshot||lastSnapshot.last!==last||lastSnapshot.problem!==problem
      ||lastSnapshot.busy!==busy||lastSnapshot.permission!==window.Notification?.permission){
      lastSnapshot={data,last,problem,busy,permission:window.Notification?.permission,view:pushSnapshot()};
    }
    return lastSnapshot.view;
  };
  window.VP3MainPushWorkerV1=()=>{
    const w=data?.push_debug;
    if(!w)return null;
    const latest=ownerPhones().map(p=>p.test).filter(Boolean).sort((a,b)=>a.age-b.age)[0];
    return {at:integer(w.at),worker:{state:cleanCode(w.heartbeat),last_observed_epoch:integer(w.worker_at),
      ...(w.worker_at?{transport_ready:w.transport===true}:{})},
      latest_test:latest&&integer(w.at)>0&&w.at<1e11?{state:cleanCode(latest.stage),
        created_at:new Date((w.at-integer(latest.age))*1000).toISOString()}:null};
  };
  function hint(message){
    const bell=document.getElementById?.('chatNotificationButton');
    if(!bell)return;
    bell.toggleAttribute('data-main-alert-check',!!message);
    bell.title=message?'Activity Center · '+message:'Activity Center';
  }
  function say(text){if(report)report.textContent=text;else hint(text);}
  function flush(){
    if(data?.subscribed&&reg?.active&&data.installation)
      reg.active.postMessage?.({action:'flush_receipts',installation:data.installation});
  }
  function explain(error){
    if(error?.name==='Error')return error.message;
    if(error?.name==='QuotaExceededError'||error?.name==='SecurityError')return 'Browser storage is blocked or full. Allow site storage for VP3 and check again.';
    if(error?.name==='NotAllowedError')return 'Allow notifications for VP3 in device settings and check again.';
    return 'The browser could not access its push subscription. Check site permissions and try again.';
  }
  // Keep only transport facts in diagnostics. No endpoints, IDs, push keys,
  // receipt proofs, response text or browser exception messages.
  const trail=[];
  window.VP3MainPushTransportV1=()=>trail.map(row=>({...row}));
  let passiveStatus=null;
  const foreground=()=>!!diagnosticUpdate||!!host?.isConnected&&!host.closest('[hidden]');
  function reconcileTest(saved){
    if(!pendingTest)return;
    const {installation,hash,prior,verified}=pendingTest;
    if(!saved.subscribed||installation!==saved.installation||hash!==endpointHash||!permitted()){
      pendingTest=null;
    }else if(Number.isSafeInteger(saved.test_at)&&saved.test_at>prior){
      pendingTest=null;testUntil=Date.now()+90000;verified();
    }
  }
  // A signed-in owner can manage an existing Phone app subscription from
  // any browser. These actions never request permission on this browser.
  const ownerPhones=()=>Array.isArray(data?.owner_phones)?data.owner_phones:[];
  const phoneWatching=()=>!!pendingPhone||ownerPhones().some(p=>p.enabled&&p.test?.age<90&&
    ['queued','accepted','retry','uncertain'].includes(p.test.stage));
  function reconcilePhone(){
    if(!pendingPhone)return;
    const {ref,version,action,trace,until}=pendingPhone;
    const current=ownerPhones().find(p=>p.ref===ref);
    if(current&&(action==='test'?current.version===version&&current.test?.trace===trace:
      current.version!==version&&current.enabled===(action==='enable'))){
      pendingPhone=null;phoneError='';
    }else if(!current||current.version!==version||Date.now()>=until){
      pendingPhone=null;phoneError='Could not confirm the phone update. Check the latest phone status before trying again.';
    }
  }
  async function changePhone(p,action){
    const body={phone:p.ref,version:p.version};
    if(action==='test')body.request_id=Array.from(crypto.getRandomValues(new Uint8Array(16)),v=>v.toString(16).padStart(2,'0')).join('');
    phoneError='';
    try{
      let saved;
      try{saved=await send('phone_'+action,body);}
      catch(error){
        // A typed DB rollback is the only retryable write. Reuse the same
        // request id. A missing HTTP reply must only trigger reconciliation.
        if(action!=='test'||!error.rolledBack)throw error;
        await new Promise(resolve=>setTimeout(resolve,200+Math.random()*200));
        saved=await send('phone_test',body);
      }
      data={...data,owner_phones:saved.owner_phones};
      refreshAfterWrite=true;
    }catch(error){
      if(problem==='session'||problem==='redirect')throw error;
      if(problem==='response')phoneError=explain(error);
      else pendingPhone={ref:p.ref,version:p.version,action,until:Date.now()+60000,
        trace:body.request_id?(await hash(body.request_id)).slice(0,12):''};
      // Lost responses can precede a commit. Only repeat reads, never a write.
      data=await send('status');
    }
  }
  function renderPhones(){
    if(!ownerPanel)return;
    reconcilePhone();
    ownerPanel.replaceChildren();
    const list=ownerPhones();
    ownerPanel.hidden=!list.length&&!data?.owner_phones_error&&!phoneError;
    const heading=host.querySelector('strong[data-browser]');
    heading.textContent=ownerPanel.hidden?'Main Feed notifications':'This browser';
    if(ownerPanel.hidden)return;
    const line=(parent,text,tag='p')=>{
      const el=document.createElement(tag);el.textContent=text;parent.append(el);return el;
    };
    line(ownerPanel,'Main Feed notifications','strong');
    if(data?.owner_phones_error)line(ownerPanel,'Could not load owner phones. Reopen the Activity Center to check them.');
    if(phoneError)line(ownerPanel,phoneError);
    for(const p of list){
      const section=document.createElement('section'),title=p.label+' · Owner phone';
      section.setAttribute('aria-label',title);ownerPanel.append(section);
      const row=document.createElement('div');section.append(row);
      line(row,title,'strong');
      const status={ready:'On',off:'Off',renew:'Confirm this phone again',phone_off:'Turn on Notifications in the Phone app first.',
        no_subscription:'Open the Phone app and allow notifications first.',expired:'Reconnect notifications in the Phone app.',
        key_changed:'Reconnect notifications in the Phone app.'}[p.reason]||'Unavailable';
      const action=(label,name,disabled=false)=>{
        const b=line(row,label,'button');b.type='button';b.disabled=busy||!!pendingPhone||disabled;
        b.addEventListener('click',event=>{if(event.isTrusted&&!busy&&!pendingPhone)void run(()=>changePhone(p,name));});
      };
      const delivery=data.phone_delivery_state||data.state;
      if(p.enabled){
        action('Turn off','disable');
        action('Send test','test',(delivery!=='ready'&&data.test_available!==true)||p.test?.stage==='queued'||p.test?.age<30);
      }else if(['off','renew'].includes(p.reason))action('Turn on','enable');
      const message=line(section,p.agent+' · '+status);
      message.setAttribute('role','status');
      if(pendingPhone?.ref===p.ref)message.textContent+=' · Checking the phone update…';
      else if(p.enabled&&delivery!=='ready')line(section,data.test_available?'Last scheduled check-in is late. A test can queue for the next available worker.':stateLabels[delivery]||'Check the notification worker.');
      else if(!p.enabled&&['off','renew'].includes(p.reason))line(section,'Send agent activity to this phone using its lock screen settings.');
      for(const e of [p.test,p.activity]){
        if(!e)continue;
        const ago=e.age<60?e.age+'s':Math.floor(e.age/60)+' min';
        const reason=cleanCode(e.code);
        const stage=e.stage==='shown'?'Phone app accepted for display':stages[e.stage];
        const explanation=reason==='grant_changed'?'Phone approval changed.':reasons[reason]||reason.replaceAll('_',' ');
        line(section,[(e===p.test?'Last phone test':eventKinds[e.kind]||'Agent activity'),stage||'Unknown',ago+' ago',
          ['failed','cancelled','not_displayed','retry','skipped'].includes(e.stage)&&reason&&explanation].filter(Boolean).join(' · '));
      }
    }
  }
  async function send(action,extra={},retry=action==='status'){
    const read=action==='status';
    const urgent=!read||!retry||foreground();
    const controller=new AbortController(),stop=setTimeout(()=>controller.abort(),10000);
    if(!urgent)passiveStatus=controller;
    const at=performance.now();
    let status=0;
    const record=(state,reason='')=>{
      trail.push({action,state,status,...(reason?{reason}:{}),ms:Math.round(performance.now()-at),at:new Date().toISOString()});
      if(trail.length>24){
        const first=trail.findIndex(r=>r.action==='status'&&r.state==='confirmed');
        trail.splice(Math.max(0,first),1);
      }
    };
    const headers={'Content-Type':'application/json','X-VP3-Main':'1'};
    // The optional, multi-device audit must not hold up a write acknowledgement
    // or a recovery read. An ordinary panel refresh still shows the full audit.
    if(!read||!retry)headers['X-VP3-Main-Core']='1';
    let value;
    try{
      const response=await fetch(endpoint.href,{method:'POST',credentials:'same-origin',mode:'same-origin',cache:'no-store',
        priority:urgent?'high':'auto',redirect:'manual',referrerPolicy:'strict-origin',signal:controller.signal,headers,
        body:JSON.stringify({action,csrf:cfg.csrf,owner:cfg.userId,endpoint_hash:endpointHash,...extra})});
      status=response.status;
      if(response.type==='opaqueredirect'||(status>=300&&status<400)){
        problem='redirect';record(problem);throw Error('The alert service redirected this request. Reopen Chat and check your sign-in.');
      }
      if(status===401||status===403||status===419){
        problem='session';record(problem);throw Error('Session expired or account changed. Reload Chat and sign in again.');
      }
      if(status>=500)throw new TypeError('service');
      value=await response.json();
      if(!response.ok||!value?.ok){
        problem='response';
        const lock=status===409&&value?.code==='alert_busy';
        const reason=lock?(['lock_timeout','deadlock','row_busy'].includes(value.reason)?value.reason:'busy'):
          value?.code==='main_feed_required'?'main_feed_required':status===429?'rate_limited':status===409?'version_changed':'';
        record(problem,reason);
        if(lock)throw Object.assign(Error('The database was busy ('+readable(reason)+'). This update was not saved. Try again.'),{rolledBack:true});
        throw Error(value?.code==='main_feed_required'?'Create your first private Chat with + to activate Main Feed.'
          :status===429?'Wait one minute before sending another test.':status===409?'Subscription changed. Reopen Activity Center.'
          :'Alert service returned HTTP '+status+'. Check your sign-in.');
      }
      problem='';record('confirmed');
      if(read){reconcileTest(value);if(retry)refreshAfterWrite=false;}
      else refreshAfterWrite=true;
      if(!read&&!action.startsWith('phone_')&&data?.owner_phones)value.owner_phones=data.owner_phones;
      return value;
    }catch(error){
      if(error?.name==='Error'){if(problem==='session')pendingTest=null;throw error;}
      const issue=status>=500?'server':navigator.onLine===false?'offline':
        error?.vp3QueueDeferred||controller.signal.reason==='panel'?'queue':controller.signal.aborted?'timeout':
        error?.name==='AbortError'?'cancelled':status||error?.name==='SyntaxError'?'response':'network';
      record(issue);
      if(navigator.onLine!==false&&!window.VP3PageLeavingV1?.()){
        if(read&&retry)return send('status',{},false);
        // A transport error cannot establish whether a write committed. Never
        // replay a write. Match the same browser and a strictly newer test.
        if(['enable','restore','test'].includes(action)&&endpointHash){
          if(action==='test'&&Number.isSafeInteger(data?.test_at)&&extra.installation){
            pendingTest={installation:extra.installation,hash:endpointHash,prior:data.test_at,
              until:Date.now()+60000,verified:()=>record('verified')};
          }
          const saved=await send('status',{},false);
          const same=saved.subscribed&&saved.installation&&(!extra.installation||extra.installation===saved.installation);
          if(action==='test'&&same&&Number.isSafeInteger(data?.test_at))return saved;
          if(action!=='test'&&same&&saved.key_id===extra.key_id){record('verified');return saved;}
        }
      }
      problem=issue;
      const name={phone_enable:'Turn on phone',phone_disable:'Turn off phone',phone_test:'Phone test',status:'Status check',enable:'Turn on',restore:'Reconnect',test:'Send test',disable:'Turn off',preview:'Preview setting'}[action];
      const reason={offline:'This device is offline.',timeout:'The alert service timed out.',
        queue:'Chat postponed the request before it reached the server.',cancelled:'The request was cancelled.',
        server:'Alert service returned HTTP '+status+'.',response:'The alert service returned an incomplete response.',
        network:'No HTTP response reached this browser.'}[issue];
      throw Error(name+' · '+reason+(action==='test'?' Check the last test before sending again.':' Check again.'));
    }finally{
      if(passiveStatus===controller)passiveStatus=null;
      clearTimeout(stop);
    }
  }
  function render(){
    renderPhones();
    if(limitation){
      hint(limitation);
      if(host){button.hidden=test.hidden=preview.parentElement.hidden=true;say(limitation);renderRoutes();}
      return;
    }
    const on=data.subscribed&&permitted();
    const hidden=!on||data.expanded!==true;
    const issue=Notification.permission==='denied'?'Allow notifications for VP3 in device settings.'
      :stateLabels[data.state]||(data.expanded===false||data.audit_ready===false?'Run Database Upgrade for all owner alerts.'
      :data.result==='expired'?'Reconnect notifications on this device.'
      :data.result==='key_changed'?routingReasons.key_changed
      :!on?ownerPhones().length?'Browser alerts are off.':'Main Feed alerts are off here. Connected Phone has separate settings.':'');
    hint(ownerPhones().some(p=>p.enabled)&&!on?'':issue);
    if(!host)return;
    renderRoutes();
    preview.parentElement.hidden=hidden;
    preview.checked=on&&data.preview===true;
    preview.disabled=busy||hidden;
    button.hidden=false;
    button.textContent=on?'Turn off':data.result==='expired'||(sub&&Notification.permission==='granted')?'Reconnect':'Turn on';
    if(ownerPhones().length)button.textContent+=' browser';
    button.disabled=busy||(!on&&(!data.application_server_key||data.state==='off'||Notification.permission==='denied'));
    test.title='Send a test to this browser only';
    test.textContent=ownerPhones().length?'Test browser':'Send test';
    test.hidden=!on;
    test.disabled=busy||(data.state!=='ready'&&data.test_available!==true)||data.result==='queued';
    if(on&&pendingTest){
      test.disabled=busy||Date.now()<pendingTest.until;
      say(test.disabled?'Checking whether the test was saved. Check the last test before sending again.':
        'No newer test was confirmed on this browser. You can send a new test.');
      return;
    }
    const seconds=Number.isSafeInteger(data.display_seconds)&&data.result==='shown'?' Browser receipt +'+data.display_seconds+'s.':'';
    const recent=latestTest();
    const resultLabel=data.result==='opened'&&!recent&&testUntil>Date.now()?testStages.opened:outcomes[data.result];
    const detail=on?(resultLabel||'')+(!recent&&data.result==='shown'&&Date.now()<testUntil?' Tap the test notification to verify opening.':''):'';
    const stage=recent?.stage==='shown'&&recent.age>600?'Browser accepted. The tap window expired without confirmation. Send a new test.':
      recent?testStages[recent.stage]:'';
    const note=recent?'Last test · '+(recent.age<60?recent.age+'s':Math.floor(recent.age/60)+' min')+' ago · '+stage:'';
    say([on?'On for this device.':'',issue,detail&&detail!==stage?detail+seconds:'',
      note,!issue&&!detail&&!note?'Send a test to check delivery.':''].filter(Boolean).join(' '));
  }
  async function bounded(task,message){
    let handle;
    try{
      return await Promise.race([task,new Promise((_,reject)=>{handle=setTimeout(()=>reject(Error(message)),8000);})]);
    }finally{clearTimeout(handle);}
  }
  // The page can be controlled by a different worker. Wait for this exact
  // registration, never a Phone scope or an unrelated serviceWorker.ready.
  async function activeRegistration(candidate){
    if(candidate.scope!==app.href||!candidate.pushManager)throw Error('Main Feed worker unavailable.');
    for(let i=0;i<80;i++){
      if(candidate.active?.scriptURL===worker.href&&(!candidate.active.state||candidate.active.state==='activated'))return candidate;
      if(!candidate.installing&&!candidate.waiting&&!candidate.active)break;
      await new Promise(resolve=>setTimeout(resolve,100));
    }
    throw Error('Main Feed worker did not start. Check again to retry.');
  }
  let restoreAt=0;
  async function remember(id){
    if(await caches.has(off(id)))return;
    await caches.open(marker(id));
    if(endpointHash)await caches.open(consent(id));
  }
  async function restore(){
    const id=data.restore;
    if(!id||data.subscribed||!reg||!data.application_server_key||Date.now()<restoreAt||
        Notification.permission!=='granted'||await caches.has(off(id))||!await caches.has(marker(id)))return;
    restoreAt=Date.now()+30000;
    const key=decode(data.application_server_key),oldKey=sub?.options?.applicationServerKey;
    if(oldKey&&String(new Uint8Array(oldKey))!==String(key))return;
    if(sub&&data.result==='expired'){
      if(!await sub.unsubscribe())return;
      sub=null;
    }
    if(!sub)sub=await bounded(reg.pushManager.subscribe({applicationServerKey:key,userVisibleOnly:true}),
      'Subscription recovery timed out. Reconnect in Activity Center.');
    endpointHash=await hash(sub.endpoint);
    if(Notification.permission!=='granted'||await caches.has(off(id))||!await caches.has(marker(id)))return;
    data=await send('restore',{installation:id,key_id:data.key_id,subscription:sub.toJSON()});
  }
  async function check(){
    limitation=apple&&!installed()?'In Safari, share this Chat to Add to Home Screen. Open VP3 from that icon and turn on alerts.':
      !window.isSecureContext||!navigator.serviceWorker||!('PushManager' in window)||!window.Notification||!window.caches||!crypto.subtle?
        'Push is unavailable in this browser. Open the installed app over HTTPS.':'';
    if(limitation){
      // The owner can still inspect the other devices from a browser without Push.
      if(window.isSecureContext)data=await send('status');
      say(limitation);return;
    }
    // Status checks must never install a worker while Chat is starting.
    // A fresh browser has no local endpoint until the owner chooses Turn on.
    reg=null;sub=null;endpointHash='';
    if(Notification.permission==='granted'){
      try{
        const existing=await bounded(navigator.serviceWorker.getRegistration?.(app.href),'Could not check the Main Feed worker.');
        if(existing?.scope===app.href&&existing.active?.scriptURL===worker.href&&existing.pushManager){
          reg=existing;
          sub=await bounded(reg.pushManager.getSubscription(),'Could not check this browser subscription.');
          endpointHash=sub?await hash(sub.endpoint):'';
        }
      }catch(error){
        if(!host)throw error;
        data=await send('status');
        if(!ownerPhones().length)throw error;
        limitation=explain(error);return;
      }
    }
    data=await send('status');
    try{await syncBrowser();}
    catch(error){
      if(!ownerPhones().length||problem==='session'||problem==='redirect')throw error;
      limitation=explain(error);
    }
  }
  async function syncBrowser(){
    await restore();
    if(data.subscribed&&Notification.permission==='granted'){
      if(await caches.has(off(data.installation))){
        // A previous Off may have lost its HTTP response.
        await send('disable',{installation:data.installation});
        await caches.delete(off(data.installation));
        data={...data,subscribed:false,installation:null,result:null};
        return;
      }
      await remember(data.installation);
      flush();
    }
  }
  async function run(fn){
    if(busy)return;
    if(fn===check&&!pendingPhone)phoneError='';
    busy=true;clearTimeout(timer);
    diagnosticUpdate?.();
    button.disabled=test.disabled=true;
    ownerPanel?.querySelectorAll('button').forEach(b=>b.disabled=true);
    preview.disabled=true;
    let ok=false;
    try{await fn();ok=true;}
    catch(error){say(explain(error));}
    finally{
      busy=false;
      if(ok&&data)render();
      if(!ok){
        if(ownerPanel)ownerPanel.hidden=true;
        button.hidden=false;button.textContent='Check again';button.disabled=false;
        preview.parentElement.hidden=routes.hidden=test.hidden=true;data=null;problem||='browser';
      }
      if(pendingTest&&Date.now()<pendingTest.until&&foreground()){
        // The first status read may have raced the write. Poll only the same
        // subscription. Never send another test, restore or approval here.
        timer=setTimeout(()=>{if(!document.hidden&&foreground())void run(async()=>{
          data=await send('status',{},false);
        });},3000);
      }else if(ok&&data&&foreground()){
        const latest=latestTest();
        const watching=latest?latest.age<90&&['queued','accepted','shown','retry','unconfirmed'].includes(latest.stage):
          Date.now()<testUntil&&['queued','accepted','uncertain','retry','shown'].includes(data.result);
        timer=setTimeout(()=>{if(!document.hidden&&foreground())void run(check);},refreshAfterWrite&&diagnosticUpdate?600:watching||phoneWatching()?3000:diagnosticUpdate?15000:60000);
      }
      diagnosticUpdate?.();
    }
  }
  async function toggle(){
    if(!data)return check();
    if(data.subscribed&&Notification.permission==='granted'){
      const id=data.installation;
      pendingTest=null;
      await caches.open(off(id));
      await caches.delete(consent(id));
      await caches.delete(marker(id));
      await caches.delete(store(id));
      await send('disable',{installation:id});
      await caches.delete(off(id));
      data={...data,subscribed:false,installation:null,result:null};
      try{await sub?.unsubscribe();}catch{/* The server already removed this endpoint. */}
      sub=null;endpointHash='';
      say('Main Feed notifications are off on this device.');
      return;
    }
    // The permission request must start inside the user's tap.
    if(Notification.permission!=='granted'&&await Notification.requestPermission()!=='granted')return;
    reg=await activeRegistration(await bounded(navigator.serviceWorker.register(worker.href,{scope:app.href,updateViaCache:'none'}),
      'Main Feed worker registration timed out. Check again to retry.'));
    sub=await bounded(reg.pushManager.getSubscription(),'Could not check this browser subscription.');
    const key=decode(data.application_server_key);
    const oldKey=sub?.options?.applicationServerKey;
    if(sub&&(data.result==='expired'||(oldKey&&String(new Uint8Array(oldKey))!==String(key)))){
      if(!await sub.unsubscribe())throw Error('This subscription could not be renewed.');
      sub=null;
    }
    sub=sub||await bounded(reg.pushManager.subscribe({applicationServerKey:key,userVisibleOnly:true}),
      'This device has not confirmed the subscription. Check again to reconnect.');
    endpointHash=await hash(sub.endpoint);
    data=await send('enable',{key_id:data.key_id,subscription:sub.toJSON()});
    if(!data.subscribed||!data.installation)throw Error('The server did not confirm enrollment.');
    await caches.delete(off(data.installation));
    await remember(data.installation);
  }
  function ensurePanel(){
    if(!host){
      host=document.createElement('section');host.className='main-push-panel';
      host.innerHTML='<div><strong>Main Feed notifications</strong><button type="button" hidden></button><button type="button" hidden>Send test</button></div><p role="status">Checking this installation…</p>';
      [button,test]=host.querySelectorAll('button');report=host.querySelector('p');
      host.querySelector('strong').dataset.browser='1';
      ownerPanel=document.createElement('section');ownerPanel.className='main-push-phones';ownerPanel.hidden=true;host.prepend(ownerPanel);
      const label=document.createElement('label');label.hidden=true;
      preview=document.createElement('input');preview.type='checkbox';
      label.append(preview,' Show names, Chat and email previews, and media titles on this device');
      routes=document.createElement('section');routes.hidden=true;
      host.append(routes,label);
      preview.addEventListener('change',event=>{
        if(!event.isTrusted||!data?.subscribed||busy)return;
        const value=preview.checked;
        void run(async()=>{data=await send('preview',{installation:data.installation,preview:value});});
      });
      button.addEventListener('click',event=>{if(event.isTrusted)void run(toggle);});
      test.addEventListener('click',event=>{if(event.isTrusted&&data?.subscribed)void run(async()=>{
        pendingTest=null;
        data=await send('test',{installation:data.installation});testUntil=Date.now()+90000;
      });});
      document.addEventListener('visibilitychange',()=>{if(!document.hidden&&foreground())void run(check);});
    }
  }
  function refreshPanel(){
    // Promote an automatic status check already waiting in the background
    // queue. The original read's single retry runs at foreground priority.
    if(passiveStatus)passiveStatus.abort('panel');
    if(!busy)void run(check);
  };
  window.VP3MainPushOpenV1=drawer=>{
    ensurePanel();
    if(!panelHome||!drawer.contains(panelHome)){
      const head=drawer.querySelector('.chat-notification-drawer-head');
      // The close button stays reachable while expanded histories, tabs and
      // the Activity Center list share a single scroll area on small screens.
      const wrap=document.createElement('div');wrap.className='main-push-content';
      panelHome=wrap;
      while(head.nextSibling)wrap.append(head.nextSibling);
      drawer.classList.add('with-main-push');drawer.append(wrap);
    }
    if(!diagnosticUpdate&&host.parentNode!==panelHome)panelHome.prepend(host);
    refreshPanel();
  };
  window.VP3MainPushMountV1=(target,notify)=>{
    ensurePanel();
    diagnosticUpdate=notify;
    target.append(host);
    refreshPanel();
    return {refresh:refreshPanel,dispose(){
      if(diagnosticUpdate!==notify)return;
      diagnosticUpdate=null;
      if(panelHome?.isConnected)panelHome.prepend(host);
      else host.remove();
    }};
  };
  // Reconcile the local permission, service worker, endpoint and signed-in
  // account. Only renew an installation with existing owner and local approval.
  async function inspect(){
    if(busy||document.hidden)return;
    if(host&&foreground()){void run(check);return;}
    busy=true;
    try{await check();if(data)render();}
    catch(error){
      data=null;problem||='browser';
      hint('Open to check Main Feed alerts.');
      if(host){
        if(ownerPanel)ownerPanel.hidden=true;
        data=null;button.hidden=false;button.textContent='Check again';button.disabled=false;test.hidden=true;
        preview.parentElement.hidden=routes.hidden=true;say(explain(error));
      }
    }finally{
      busy=false;
      // A drawer opened while the automatic status read was pending must
      // have usable controls even when the read finishes in the background.
      if(host&&data)render();
      diagnosticUpdate?.();
      if(diagnosticUpdate&&data)timer=setTimeout(()=>{if(diagnosticUpdate)void run(check);},15000);
    }
  }
  // Keep DDD current even when Activity Center has never been opened.
  // The passive read is not an enrollment, a test or a worker heartbeat.
  window.VP3MainPushRefreshV1=async()=>{
    if(foreground()||busy||!window.isSecureContext)return;
    busy=true;
    try{data=await send('status');}
    catch{data=null;problem||='response';}
    finally{
      busy=false;
      if(foreground())void run(check);
    }
  };
  window.addEventListener('online',()=>{flush();void inspect();});
  document.addEventListener('visibilitychange',()=>{if(!document.hidden&&!foreground())void inspect();});
  if(document.readyState==='complete')void inspect();
  else window.addEventListener('load',()=>void inspect(),{once:true});
})();
