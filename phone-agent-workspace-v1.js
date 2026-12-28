(() => {
  'use strict';
  const references = /^[a-f0-9]{32}$/, revisions = /^[a-f0-9]{64}$/;
  const filters = ['all','needs_you','for_you','history'];
  const labels = {shopping_watch:'Shopping alert',gmail_draft:'Email draft',gmail_attention:'Important email',gmail_arrival:'Inbox arrival',agent_result:'Result',sponsored_ad:'Sponsored ad',image:'Image',canvas:'Canvas'};
  const openLabels = {shopping_watch:'Review alert',gmail_draft:'Review email',gmail_attention:'Read email',gmail_arrival:'Read inbox update',agent_result:'Read result',sponsored_ad:'View ad',image:'View image',canvas:'Open canvas'};
  const states = {ready:'Ready',needs_review:'Needs review',waiting:'Waiting',completed:'Completed',unavailable:'Unavailable'};
  const isObject = value => value !== null && typeof value === 'object' && !Array.isArray(value);
  const integer = (value,min=0) => Number.isSafeInteger(value) && value >= min;
  const text = (value,max) => typeof value === 'string' && value.length <= max && !/[\u0000-\u0008\u000b\u000c\u000e-\u001f]/.test(value);
  const reference = value => typeof value === 'string' && references.test(value);
  const uuid = value => typeof value === 'string' && /^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/.test(value);
  const revision = value => typeof value === 'string' && revisions.test(value);
  const stamp = value => value === null || typeof value === 'string' && /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|\+00:00)$/.test(value) && Number.isFinite(Date.parse(value));
  const check = (ok,message='The Agent workspace response could not be verified.') => {if(!ok){const error=new Error(message);error.code='invalid_workspace_response';throw error;}};
  const counts = value => {
    check(isObject(value)&&integer(value.unread)&&integer(value.needs_action)&&typeof value.complete==='boolean');
    check(value.new_canvases===undefined||integer(value.new_canvases));
    return {unread:value.unread,needs_action:value.needs_action,new_canvases:value.new_canvases??0,complete:value.complete};
  };
  function target(value,kind,agentId){
    check(isObject(value)&&integer(value.agent_id)&&value.agent_id===agentId&&integer(value.conversation_id,1));
    const expected = {shopping_watch:'shopping_watch',gmail_draft:'gmail_draft',gmail_attention:'gmail_attention',gmail_arrival:'chat_message',agent_result:'chat_message',sponsored_ad:'chat_message',image:'image',canvas:'canvas'}[kind];
    check(value.kind===expected);
    const result={kind:value.kind,agent_id:value.agent_id,conversation_id:value.conversation_id};
    if(kind==='shopping_watch'){check(reference(value.watch_ref));result.watch_ref=value.watch_ref;}
    if(kind==='gmail_draft'){check(reference(value.draft_id));result.draft_id=value.draft_id;}
    if(kind==='gmail_attention'){
      check(revision(value.item_ref)&&integer(value.generation,1)&&value.origin==='gmail_mailbox'&&value.conversation_role==='discussion_target');
      Object.assign(result,{item_ref:value.item_ref,generation:value.generation,origin:value.origin,conversation_role:value.conversation_role});
    }
    if(kind==='gmail_arrival'||kind==='agent_result'||kind==='sponsored_ad'){check(integer(value.message_id,1));result.message_id=value.message_id;}
    if(kind==='image'){check(uuid(value.generation_id));result.generation_id=value.generation_id;}
    if(kind==='canvas'){check(uuid(value.canvas_id)&&integer(value.revision,1));result.canvas_id=value.canvas_id;result.revision=value.revision;}
    check(Object.keys(value).every(key=>Object.hasOwn(result,key)));
    return result;
  }
  function item(value,agentId){
    check(isObject(value)&&reference(value.item_ref)&&integer(value.revision,1)&&integer(value.state_version,1)
      &&value.agent_id===agentId&&integer(value.conversation_id,1)
      &&Object.hasOwn(labels,value.source_kind)&&revision(value.source_revision)&&text(value.title,480)&&text(value.summary,2400)
      &&Object.hasOwn(states,value.state)&&typeof value.needs_action==='boolean'
      &&['normal','important','urgent'].includes(value.priority)&&stamp(value.occurred_at)&&value.occurred_at!==null
      &&stamp(value.updated_at)&&value.updated_at!==null&&isObject(value.receipt));
    const receipt={};
    for(const key of ['seen_at','read_at','acknowledged_at','snoozed_until']){check(stamp(value.receipt[key]));receipt[key]=value.receipt[key];}
    const destination=target(value.target,value.source_kind,agentId);check(destination.conversation_id===value.conversation_id);
    return {item_ref:value.item_ref,revision:value.revision,state_version:value.state_version,source_kind:value.source_kind,agent_id:agentId,conversation_id:value.conversation_id,
      source_revision:value.source_revision,title:value.title,summary:value.summary,state:value.state,needs_action:value.needs_action,
      priority:value.priority,occurred_at:value.occurred_at,updated_at:value.updated_at,receipt,target:destination};
  }
  function scopeResponse(raw,scope){
    check(isObject(raw)&&raw.ok===true&&raw.device_id===scope.device_id&&raw.enrollment_revision===scope.enrollment_revision
      &&raw.scope_revision===scope.scope_revision,'Your phone or Agent authorization changed. Refresh the connection.');
  }
  function status(raw,deviceId){
    check(isObject(raw)&&raw.ok===true&&raw.device_id===deviceId&&['sign_in_required','approval_required','not_enrolled','ready','unavailable'].includes(raw.state)
      &&typeof raw.enrolled==='boolean'&&typeof raw.owner_eligible==='boolean'&&integer(raw.revision)
      &&integer(raw.enrollment_revision)&&raw.enrollment_revision===raw.revision);
    const value={state:raw.state,enrolled:raw.enrolled,owner_eligible:raw.owner_eligible,device_id:deviceId,
      revision:raw.revision,enrollment_revision:raw.enrollment_revision,scope_revision:null,agents:[],agent:null,csrf_token:'',
      counts:null,preferences:{notifications_enabled:false}};
    if(raw.owner_eligible){
      check(text(raw.csrf_token,256)&&raw.csrf_token.length>=16&&Array.isArray(raw.agents)&&raw.agents.length<=101);
      const ids=new Set();
      value.agents=raw.agents.map(agent=>{check(isObject(agent)&&integer(agent.id)&&text(agent.name,480)&&!ids.has(agent.id));ids.add(agent.id);return {id:agent.id,name:agent.name};});
      value.csrf_token=raw.csrf_token;
    }
    if(raw.state==='ready'){
      check(raw.enrolled&&raw.owner_eligible&&raw.enrollment_revision>0&&revision(raw.scope_revision)
        &&isObject(raw.agent)&&integer(raw.agent.id)&&text(raw.agent.name,480)&&integer(raw.conversation_id)
        &&isObject(raw.preferences)&&typeof raw.preferences.notifications_enabled==='boolean');
      value.agent={id:raw.agent.id,name:raw.agent.name};value.conversation_id=raw.conversation_id;
      value.scope_revision=raw.scope_revision;value.counts=raw.counts===null?null:counts(raw.counts);value.preferences={notifications_enabled:raw.preferences.notifications_enabled};
    }else check(raw.scope_revision===null);
    if(raw.state==='approval_required'&&['owner_session_only','pairing_changed','renew_approval','agent_unavailable','discussion_unavailable'].includes(raw.approval_reason))
      value.approval_reason=raw.approval_reason;
    if(raw.authorization_mode==='paired_device')value.authorization_mode='paired_device';
    return value;
  }
  function page(raw,scope){
    scopeResponse(raw,scope);check(Array.isArray(raw.items)&&raw.items.length<=20&&typeof raw.has_more==='boolean'
      &&(raw.next_cursor===null||text(raw.next_cursor,2048)&&raw.next_cursor.length>0)&&raw.has_more===(raw.next_cursor!==null));
    const ids=new Set(),items=raw.items.map(value=>{const row=item(value,scope.agent_id);check(!ids.has(row.item_ref));ids.add(row.item_ref);return row;});
    const missing=isObject(raw.coverage)&&Object.values(raw.coverage).some(state=>state==='unavailable'||state==='forbidden');
    return {items,counts:counts(raw.counts),next_cursor:raw.next_cursor,has_more:raw.has_more,...(missing?{missing:true}:{})};
  }
  function offerControls(value){
    check(isObject(value)&&typeof value.muted==='boolean'&&typeof value.can_try==='boolean'&&['','In Inbox','In Considering'].includes(value.saved));
    if(value.why!==undefined)check(text(value.why,600));
    return {muted:value.muted,can_try:value.can_try,saved:value.saved,why:value.why||''};
  }
  function detail(raw,scope){
    scopeResponse(raw,scope);const row=item(raw.item,scope.agent_id);check(isObject(raw.detail)&&raw.detail.kind===row.source_kind);
    let content;
    if(row.source_kind==='shopping_watch'||row.source_kind==='gmail_arrival'||row.source_kind==='agent_result'){check(text(raw.detail.text,24000)&&typeof raw.detail.truncated==='boolean');content={kind:row.source_kind,text:raw.detail.text,truncated:raw.detail.truncated};}
    else if(row.source_kind==='sponsored_ad'){
      check(text(raw.detail.text,24000)&&integer(raw.detail.asset_id,1));
      content={kind:row.source_kind,text:raw.detail.text,asset_id:raw.detail.asset_id};
      if(raw.detail.offer)content.offer=offerControls(raw.detail.offer);
    }
    else{const value=target(raw.detail.target,row.source_kind,scope.agent_id);check(JSON.stringify(value)===JSON.stringify(row.target));content={kind:row.source_kind,target:value};}
    return {item:row,detail:content};
  }
  // The same fence protects list, detail and mutation responses, including delayed results after a phone/Agent change.
  function createState(){
    let key='',generation=0;const latest=new Map(),controllers=new Set();
    return Object.freeze({
      bind(next){if(next===key)return false;key=next;generation++;for(const controller of controllers)controller.abort();controllers.clear();latest.clear();return true;},
      capture:()=>({key,generation}),current:value=>value?.key===key&&value?.generation===generation&&key!=='',
      request(){const controller=new AbortController();controllers.add(controller);return {controller,finish:()=>controllers.delete(controller)};},
      cancel(){for(const controller of controllers)controller.abort();controllers.clear();},
      merge(row){const previous=latest.get(row.item_ref);if(previous&&(row.state_version<previous.state_version||row.revision<previous.revision))return previous;
        latest.set(row.item_ref,row);if(latest.size>200)latest.delete(latest.keys().next().value);return row;},
      get:ref=>latest.get(ref),clear(){key='';generation++;for(const controller of controllers)controller.abort();controllers.clear();latest.clear();}
    });
  }
  window.VP3PhoneAgentWorkspaceContractV1=Object.freeze({status,item,page,detail,scopeResponse,createState});

  window.VP3PhoneAgentWorkspaceV1=({shell,health,readReplies,seenReplies,onAccessChange})=>{
    const root=document.getElementById('phone-location'),panel=document.getElementById('phone-agent');
    const host=document.getElementById('phone-agent-workspace'),enrollment=document.getElementById('phone-agent-enrollment');
    if(!root||!panel||!host||!enrollment||!shell)return null;
    const endpoint=new URL(root.dataset.endpoint,location.href);if(endpoint.origin!==location.origin)return null;endpoint.searchParams.set('workspace','1');
    const model=createState();
    let device=null,reachable=false,visible=false,owner=null,scope=null,selected='all',rows=[],nextCursor=null,hasMore=false;
    let loading=false,writing=false,statusLoading=false,statusAt=0,statusSerial=0,listSerial=0,detailSerial=0,auditSerial=0;
    let native=null,nativeController=null,opened=null,returnRef=null,feedScroll=0,pendingNotification=null,settingsSignature='',renewed=false,inspecting=false,statusWork=null;
    let callClient=null,callSettings=null,callSettingsHost=null,callLoading=false,callSerial=0,callAt=0,callRefreshPending=false;
    const callContract=window.VP3EmailCallSettingsContractV1,callState=callContract?.createCallState();
    const callEndpoint=root.dataset.emailCallSettingsApi||'';
    const sourceRefreshes=new Set();
    const make=(tag,value='',className='')=>{const node=document.createElement(tag);node.textContent=value;if(className)node.className=className;return node;};
    const button=(label,handler,className='')=>{const node=make('button',label,className);node.type='button';node.addEventListener('click',event=>{if(event.isTrusted)void handler(event);});return node;};
    const enrollmentContent=make('div');
    const head=make('header','','phone-agent-head'),heading=make('h1','Inbox'),sub=make('p','Results and decisions, brought to you.','phone-agent-subtitle');
    const title=make('div');title.append(heading,sub);const headControls=make('div','','phone-agent-head-controls');
    async function refreshFeed(){
      if(!visible||writing||!detailHost.hidden)return;
      await refreshStatus(true);
      if(visible&&live()&&!opened)void loadFeed();
    }
    headControls.append(button('Refresh',refreshFeed),button('Settings',()=>shell.openConnection()));head.append(title,headControls);
    const filterBar=make('nav','','phone-agent-filters');filterBar.setAttribute('aria-label','Filter Agent results');
    const filterButtons=new Map();
    for(const [key,label] of [['all','All'],['needs_you','Needs you'],['for_you','For you'],['history','History']]){
      const control=button(label,()=>chooseFilter(key));control.setAttribute('aria-pressed',String(key===selected));filterButtons.set(key,control);filterBar.append(control);
    }
    const feedback=make('p','','phone-agent-feedback');feedback.setAttribute('role','status');feedback.setAttribute('aria-live','polite');
    const list=make('div','','phone-agent-list');list.setAttribute('aria-label','Agent results');
    const empty=make('p','','phone-agent-empty');empty.hidden=true;
    const more=button('Load more',()=>loadFeed(true),'secondary phone-agent-more');more.hidden=true;
    const callBanner=make('aside','','phone-agent-email-call-banner');callBanner.hidden=true;callBanner.setAttribute('aria-label','Exact email call review');
    const replies=make('section','','phone-inbox-replies');replies.hidden=true;replies.setAttribute('aria-label','Incoming Chat replies');
    const destinationNote=make('p','','phone-agent-feedback');destinationNote.hidden=true;
    const feed=make('div');feed.append(head,destinationNote,callBanner,filterBar,replies,list,empty,more);
    let replySerial=0;
    function clearReplies(){replySerial++;replies.replaceChildren();replies.hidden=true;}
    async function refreshReplies(){
      if(!readReplies||!visible||!live()||opened||!['all','for_you'].includes(selected))return;
      const held=captured(),serial=++replySerial;
      const currentView=()=>serial===replySerial&&current(held)&&visible&&live()&&!opened;
      try{
        // Use only this phone's existing paired transcript. Outgoing requests
        // and general owner Chat history never become incoming Inbox cards.
        const result=await readReplies(held.device);
        if(!currentView())return;
        const seen=seenReplies(held.device);
        const incoming=result.turns.filter(t=>t.state==='replied'&&uuid(t.request_id)&&
          typeof (t.owner_reply||t.reply)==='string'&&(t.owner_reply||t.reply).trim()).reverse().slice(0,3);
        const nodes=incoming.map(t=>{
          const author=t.owner_reply||t.reply_author==='owner'?'Owner':'Agent';
          const card=button('',()=>{if(current(held)&&visible&&live())shell.openNotification(t.request_id);},'phone-inbox-reply');
          card.append(make('strong',author+(seen.has(t.request_id)?'':' · New')),make('span',t.owner_reply||t.reply));
          return card;
        });
        replies.replaceChildren(...nodes);replies.hidden=!nodes.length;
      }catch{if(currentView())clearReplies();}
    }
    const detailHost=make('div','','phone-agent-detail');detailHost.hidden=true;
    const gate=make('section','','phone-agent-approval');
    gate.append(make('h1','Inbox'),make('p','Email drafts, custom canvases, images and private Agent results arrive here.'));
    const gateStatus=make('p');gateStatus.setAttribute('role','status');
    let checkNote='',feedFailure=false,manualCheck=0;
    const checkApproval=button('Check for approval',()=>refreshStatus(true,true),'secondary');
    gate.append(gateStatus,checkApproval);
    host.append(gate,feedback,feed,detailHost);
    function message(value,error=false){feedback.textContent=value;feedback.dataset.error=String(error);}
    function live(){return reachable&&device?.status==='approved'&&owner?.state==='ready'&&scope!==null&&!document.hidden;}
    function captured(){return {fence:model.capture(),device:device?.id,scope};}
    function current(value){return value.device===device?.id&&value.scope===scope&&model.current(value.fence);}
    function setCounts(value){if(owner)owner.counts=value;shell.setAgent({enabled:owner?.state==='ready',unread:value.new_canvases??0,countsComplete:value.complete});sub.textContent=value.complete
      ? value.needs_action>0?value.needs_action+' '+(value.needs_action===1?'item needs':'items need')+' you.':'Results and decisions, brought to you.'
      :'Recent results and decisions. More may be available.';}
    function closeNative(){nativeController?.abort();nativeController=null;try{native?.close?.();}catch{}native=null;panel.classList.remove('phone-agent-native');root.classList.remove('phone-canvas-open');}
    function disposeCalls(){
      callSerial++;callLoading=false;callAt=0;callRefreshPending=false;callClient?.dispose();callClient=null;
      callSettings?.dispose();callSettings=null;callSettingsHost?.remove();callSettingsHost=null;callState?.clear();callBanner.replaceChildren();callBanner.hidden=true;
    }
    function clearPrivate(){
      feedFailure=false;clearReplies();destinationNote.hidden=true;destinationNote.textContent='';
      model.clear();listSerial++;detailSerial++;auditSerial++;sourceRefreshes.clear();disposeCalls();closeNative();scope=null;opened=null;rows=[];nextCursor=null;hasMore=false;loading=false;writing=false;
      list.replaceChildren();detailHost.replaceChildren();detailHost.hidden=true;feed.hidden=false;empty.hidden=true;more.hidden=true;message('');
      shell.setAgent({enabled:false});
    }
    function invalidate(value){clearPrivate();owner=null;settingsSignature='';renderEnrollment(value);}
    async function api(action,body={},capture=null){
      const held=device?.id,view=visible,series=statusSerial,reads=window.VP3PhoneReadsV1;
      const call=()=>sendRequest(action,body,capture);
      const valid=()=>held===device?.id&&reachable&&!document.hidden&&
        (capture?current(capture)&&view===visible:series===statusSerial);
      return reads?reads.read('workspace_'+action,call,valid,()=>{
        health?.report('inbox','neutral','Retrying','Reconnecting to Inbox');
      }):call();
    }
    async function sendRequest(action,body,capture){
      const held=device?.id;check(reference(held));
      const request=model.request(),input={action,device_id:held};
      if(action!=='status'){
        check(owner?.owner_eligible&&owner.csrf_token,'Sign in as the account owner to continue.');input.csrf_token=owner.csrf_token;
        if(scope&&action!=='enroll'){input.enrollment_revision=scope.enrollment_revision;input.scope_revision=scope.scope_revision;}
      }
      Object.assign(input,body);let timedOut=false;
      const timer=setTimeout(()=>{timedOut=true;request.controller.abort();},15000);
      try{
        const response=await fetch(endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',mode:'same-origin',referrerPolicy:'strict-origin',
          headers:{'Content-Type':'application/json','X-VP3-Phone':'1'},signal:request.controller.signal,body:JSON.stringify(input)});
        const result=await response.json().catch(()=>null);
        if(device?.id!==held||capture&&!current(capture)||request.controller.signal.aborted)throw new DOMException('Connection changed','AbortError');
        if(!response.ok||result?.ok!==true){const error=new Error('This Agent item could not be verified. Refresh to check its current state.');error.status=response.status;
          error.retryAfter=window.VP3PhoneReadsV1?.waitFor(response)||0;
          if(result?.ok!==false)error.code='unexpected_response';
          else if(result.code==='upgrade_required')error.code=result.code;
          throw error;}
        return result;
      }catch(error){
        if(timedOut)throw Object.assign(new Error('The Inbox check timed out. Try Refresh.'),{code:'timeout'});
        if(error instanceof TypeError)throw Object.assign(new Error('Cannot reach Inbox. Check the connection.'),{code:'network'});
        throw error;
      }finally{clearTimeout(timer);request.finish();}
    }
    function failure(error,capture){
      if(error?.name==='AbortError'||capture&&!current(capture))return;
      health?.failed('inbox',error);
      const denied=error.code!=='unexpected_response'&&[401,403,404,409,419].includes(error.status);
      if(denied||error.code==='invalid_workspace_response'){
        // A new session can change the revision on every attempt. Allow one
        // immediate renewal until an authorized feed has actually succeeded.
        const recover=denied&&scope&&!renewed;
        if(recover)renewed=true;
        statusSerial++;statusLoading=false;statusAt=0;invalidate('Your private Agent workspace changed. Check this phone’s approval in the main app.');
        if(recover)return refreshStatus(true);
      }else message(error.message||'The Agent workspace is temporarily unavailable. Try Refresh.',true);
    }
    function controls(){
      more.disabled=!live()||loading||writing;more.hidden=!hasMore;
      for(const [key,control] of filterButtons){control.disabled=!live()||writing;control.setAttribute('aria-pressed',String(key===selected));}
      for(const control of list.querySelectorAll('button'))control.disabled=!live()||writing;
    }
    function localDate(value){try{return new Intl.DateTimeFormat(undefined,{dateStyle:'medium',timeStyle:'short'}).format(new Date(value));}catch{return value;}}
    function callDescription(value){
      if(!value)return '';
      const label=callContract.labels[value.state];
      return value.state==='uncertain'?label+'. No automatic redial.':label;
    }
    function callLine(ref){
      const line=make('p',callDescription(callState?.get(ref)),'phone-agent-email-call-status');line.dataset.emailCallStatus=ref;line.hidden=!line.textContent;return line;
    }
    function renderCallProgress(){
      for(const element of list.querySelectorAll('[data-email-call-status]')){
        const value=callDescription(callState?.get(element.dataset.emailCallStatus));if(element.textContent!==value)element.textContent=value;element.hidden=!value;
      }
      const active=callState?.active();
      const signature=active?JSON.stringify(active):'';
      if(callBanner.dataset.signature!==signature){
        callBanner.dataset.signature=signature;callBanner.replaceChildren();callBanner.hidden=!active;
        if(active){
          const action=make('div','','phone-agent-actions');action.append(button(active.source_kind==='gmail_draft'?'Review email for this call':'Read email for this call',()=>openItem(active.item_ref)));
          callBanner.append(make('h2',callDescription(active)),make('p','Open the exact email for this call. Sending requires its own review and approval.'),action);
        }
      }
      const detail=detailHost.querySelector('[data-email-call-detail]');
      if(detail&&opened){
        const value=callState?.get(opened.item.item_ref),matching=active?.item_ref===opened.item.item_ref;
        detail.textContent=callDescription(value||matching&&active)+(matching?' · This is the exact email linked to the call.':'');detail.hidden=!detail.textContent;
      }
    }
    function setupCalls(){
      if(!scope||callClient||!callEndpoint||!callContract||!window.VP3EmailCallSettingsV1?.createClient)return;
      const capture=captured();
      try{callClient=window.VP3EmailCallSettingsV1.createClient({endpoint:callEndpoint,context:capture.scope,isCurrent:()=>current(capture)});}
      catch{callClient=null;}
    }
    function mountCallSettings(){
      if(!scope||!callClient||!window.VP3EmailCallSettingsV1?.mount)return;
      if(!callSettingsHost)callSettingsHost=make('div','','phone-agent-email-call-settings');
      if(!enrollment.contains(callSettingsHost))enrollment.append(callSettingsHost);
      if(!callSettings){
        const capture=captured();callSettings=window.VP3EmailCallSettingsV1.mount({host:callSettingsHost,endpoint:callEndpoint,context:capture.scope,
          isCurrent:()=>current(capture),onAccessChanged:error=>{if(error.code==='invalid_email_calls_response')error.code='invalid_workspace_response';failure(error,capture);},onSaved:()=>void refreshCalls(true)});
      }
    }
    function visibleCallRefs(){
      const refs=[];if(opened)refs.push(opened.item.item_ref);
      if(!feed.hidden){
        const area=panel.getBoundingClientRect();
        for(const card of list.children){const box=card.getBoundingClientRect();if(box.bottom>=area.top-200&&box.top<=area.bottom+200)refs.push(card.dataset.item);}
      }
      if(!refs.length)refs.push(...rows.slice(-40).map(row=>row.item_ref));
      return [...new Set(refs)].slice(0,40);
    }
    async function refreshCalls(force=false){
      if(!live()||!callClient||!callState||!visible&&document.getElementById('phone-connection')?.hidden!==false)return;
      if(callLoading){if(force)callRefreshPending=true;return;}
      if(!force&&Date.now()-callAt<10000)return;
      const capture=captured(),serial=++callSerial,refs=visibleCallRefs();callLoading=true;
      try{
        const result=callContract.statuses(await callClient.request('statuses',{item_refs:refs}),capture.scope,refs);
        if(!current(capture)||serial!==callSerial)return;callState.merge(result);callAt=Date.now();renderCallProgress();
      }catch(error){
        if(!current(capture)||serial!==callSerial||error.name==='AbortError')return;
        callState.clear();renderCallProgress();
        if(error.code==='invalid_email_calls_response')error.code='invalid_workspace_response';
        if([401,403,404,409,419].includes(error.status)||error.code==='invalid_workspace_response')failure(error,capture);
      }finally{
        if(current(capture)&&serial===callSerial){callLoading=false;if(callRefreshPending){callRefreshPending=false;void refreshCalls(true);}}
      }
    }
    function metadata(row){
      const line=make('div','','phone-agent-meta');line.dataset.agentMetadata='true';line.append(make('span',labels[row.source_kind]));
      if(!row.receipt.read_at)line.append(make('span','Unread','phone-agent-tag unread'));
      if(row.needs_action)line.append(make('span','Needs you','phone-agent-tag attention'));
      else line.append(make('span',states[row.state],'phone-agent-tag'));
      if(row.priority!=='normal')line.append(make('span',row.priority==='urgent'?'Urgent':'Important','phone-agent-tag attention'));
      if(row.receipt.acknowledged_at)line.append(make('span','Acknowledged','phone-agent-tag'));
      if(row.receipt.snoozed_until)line.append(make('span','Snoozed until '+localDate(row.receipt.snoozed_until),'phone-agent-tag'));
      return line;
    }
    function renderFeed(){
      const retained=new Map(Array.from(list.children,node=>[node.dataset.item,node]));let previous=null;
      for(const row of rows){
        let card=retained.get(row.item_ref);const signature=JSON.stringify(row);
        if(!card){card=make('article','','phone-agent-item');card.dataset.item=row.item_ref;}
        const next=previous?previous.nextElementSibling:list.firstElementChild;if(next!==card)list.insertBefore(card,next);previous=card;
        retained.delete(row.item_ref);
        if(card.dataset.signature!==signature){
          card.dataset.signature=signature;card.dataset.unread=String(!row.receipt.read_at);const title=make('h2',row.title||'Agent result');
          const actions=make('div','','phone-agent-actions');actions.append(button(openLabels[row.source_kind],()=>openItem(row.item_ref)));
          card.replaceChildren(metadata(row),title,make('p',row.summary),make('small',localDate(row.occurred_at),'phone-agent-meta'),callLine(row.item_ref),actions);
        }
      }
      for(const node of retained.values())node.remove();
      empty.hidden=rows.length>0||loading||feedFailure||hasMore;empty.textContent=selected==='needs_you'?'Nothing in this view needs your decision.':selected==='history'?'No completed or acknowledged items in this view yet.':selected==='for_you'?'Your Agent’s results will appear here.':'Email drafts, generated images, canvases and other private results will appear here.';
      controls();renderCallProgress();
    }
    function reportFeed(result){
      renewed=false;
      if(scope?.conversation_id===0)health?.report('inbox','warn','Check Agent','Inbox approved. The selected Agent has no private Chat.');
      else if(result.missing)health?.report('inbox','warn','Partial','Some Inbox sources could not load');
      else health?.report('inbox','ok',result.items.length?'Loaded':'Empty',result.items.length?'Inbox items available':'No items in this view');
    }
    async function loadFeed(append=false,{silent=false}={}){
      if(!live()||loading||writing||append&&!nextCursor)return false;
      const capture=captured(),serial=++listSerial,cursor=append?nextCursor:null,filter=selected;loading=true;controls();
      empty.hidden=true;
      if(!append)void refreshReplies();
      if(!silent)message(append?'Loading more results…':'Checking your Agent’s results…');
      try{
        const result=page(await api('feed',{filter,limit:10,visit:visible&&!opened,...(cursor?{cursor}:{})},capture),capture.scope);
        if(!current(capture)||serial!==listSerial||filter!==selected)return false;
        reportFeed(result);const received=result.items.map(row=>model.merge(row));
        if(append){const values=new Map(rows.map(row=>[row.item_ref,row]));for(const row of received)values.set(row.item_ref,row);rows=[...values.values()];}else rows=received;
        nextCursor=result.next_cursor;hasMore=result.has_more;setCounts(result.counts);
        const previousFailure=feedFailure;feedFailure=!!result.missing&&!rows.length;
        if(feedFailure)message('Some Inbox sources could not load. Use Refresh to check again.',true);
        else if(!silent||previousFailure)message('');
        callRefreshPending=true;return true;
      }catch(error){
        if(current(capture)&&serial===listSerial&&error.name!=='AbortError'){
          feedFailure=true;failure(error,capture);
        }
        return false;
      }
      finally{if(current(capture)&&serial===listSerial){loading=false;renderFeed();if(callRefreshPending){callRefreshPending=false;void refreshCalls(true);}}}
    }
    let badgeLoading=false;
    async function refreshBadge(){
      if(!live()||visible||badgeLoading)return;const capture=captured();badgeLoading=true;
      try{const result=page(await api('feed',{filter:'all',limit:1,canvas_badge:true},capture),capture.scope);if(current(capture)&&!visible){renewed=false;setCounts(result.counts);}}
      catch(error){failure(error,capture);}finally{badgeLoading=false;}
    }
    async function canClose(){
      if(native?.canClose)return (await native.canClose())!==false;
      if(native?.requestClose)return (await native.requestClose())!==false;
      return true;
    }
    function resetDetail(){
      detailSerial++;auditSerial++;closeNative();opened=null;detailHost.replaceChildren();detailHost.hidden=true;feed.hidden=false;message('');panel.scrollTop=feedScroll;
      const card=Array.from(list.children).find(node=>node.dataset.item===returnRef);card?.querySelector('button')?.focus({preventScroll:true});
    }
    async function back(){
      if(!await canClose())return false;resetDetail();
      return true;
    }
    async function chooseFilter(filter){
      if(!filters.includes(filter)||selected===filter||!await canClose())return;
      if(opened)resetDetail();listSerial++;loading=false;clearReplies();selected=filter;rows=[];nextCursor=null;hasMore=false;renderFeed();panel.scrollTop=0;void loadFeed();
    }
    function offerBar(value){
      const bar=make('div','','phone-agent-actions'),ref=value.item.item_ref;
      const note=make('p');note.setAttribute('role','status');
      function render(){
        const offer=value.detail.offer;
        bar.replaceChildren();
        const add=(label,op,secondary=false)=>{
          const control=button(label,()=>act(op),secondary?'secondary':'');
          control.disabled=!op;bar.append(control);
        };
        if(offer.muted)add('Undo Not Interested','undo',true);
        else{
          add('Shop Now','shop');add(offer.saved||'Save',offer.saved?null:'save',true);
          if(offer.can_try)add('Try It On','try',true);
          add('Not Interested','mute',true);
        }
        if(offer.why){
          const details=make('details');
          details.style.flexBasis='100%';
          details.append(make('summary','Why this ad?'),make('p',offer.why));
          bar.append(details);
        }
        bar.append(note);
      }
      async function act(operation){
        if(!operation||!live()||writing||opened!==value)return;
        const capture=captured(),row=value.item;
        writing=true;controls();updateDetailRow(row);note.textContent='Working…';
        for(const b of bar.querySelectorAll('button'))b.disabled=true;
        try{
          const result=await sendRequest('ad_offer',{item_ref:ref,expected_revision:row.revision,source_revision:row.source_revision,operation},capture);
          scopeResponse(result,capture.scope);
          if(!current(capture)||opened!==value||!live())return;
          value.detail.offer=offerControls(result.offer);note.textContent='';
          if(operation==='shop'){
            check(text(result.destination,4096)&&/^https?:\/\//i.test(result.destination));
            const dest=new URL(result.destination);check(!dest.username&&!dest.password);
            const link=make('a');link.href=dest.href;link.referrerPolicy='no-referrer';link.click();
          }else if(operation==='try'){
            check(result.message===row.target.message_id);
            const url=new URL('chat.php',location.href);
            url.search=new URLSearchParams({agent:row.agent_id||'system',conversation_id:row.conversation_id,vp3_offer:result.message});
            location.assign(url.href);
          }else note.textContent=operation==='save'?value.detail.offer.saved+'.':operation==='mute'?'You won’t see new ads from this campaign.':'Matching restored for this campaign.';
        }catch(error){note.textContent='Refresh this offer to try again.';failure(error,capture);}
        finally{if(current(capture)){writing=false;controls();if(opened===value){render();updateDetailRow(value.item);}}}
      }
      render();return bar;
    }
    function detailActions(row){
      const actions=make('div','','phone-agent-actions');actions.dataset.agentActions='true';
      if(!row.receipt.read_at)actions.append(button('Mark read',()=>mutate('read',row.item_ref),'secondary'));
      if(!row.receipt.read_at&&!row.receipt.acknowledged_at){
        if(!row.receipt.snoozed_until){
          actions.append(button('Remind me in 30 minutes',()=>mutate('snooze',row.item_ref,new Date(Date.now()+1800000)),'secondary'));
          actions.append(button('Tomorrow at 9 AM',()=>{
            const morning=new Date();morning.setDate(morning.getDate()+1);morning.setHours(9,0,0,0);
            return mutate('snooze',row.item_ref,morning);
          },'secondary'));
        }
      }
      if(!row.needs_action&&!row.receipt.acknowledged_at)actions.append(button('Acknowledge',()=>mutate('ack',row.item_ref),'secondary'));
      actions.append(button(row.source_kind==='gmail_attention'?'Discuss with your Agent':'Open original Chat',()=>discuss(row.item_ref),'secondary'));
      for(const control of actions.querySelectorAll('button'))control.disabled=!live()||writing;
      return actions;
    }
    function updateDetailRow(row){
      if(opened?.item.item_ref!==row.item_ref)return;
      opened.item=row;const actions=detailHost.querySelector('[data-agent-actions]');if(actions)actions.replaceWith(detailActions(row));
      const meta=detailHost.querySelector('[data-agent-metadata]');if(meta)meta.replaceWith(metadata(row));
      native?.updateItem?.(row);
    }
    async function sourceChanged(ref,capture){
      if(!current(capture)||!live())return;
      const audit=++auditSerial,refresh={};sourceRefreshes.add(refresh);
      try{const value=detail(await api('detail',{item_ref:ref},capture),capture.scope);if(!current(capture)||opened?.item.item_ref!==ref)return;
        if(audit!==auditSerial)return;
        const row=model.merge(value.item);updateDetailRow(row);rows=rows.map(value=>value.item_ref===ref?row:value);renderFeed();void loadFeed(false,{silent:true});
      }catch(error){failure(error,capture);}finally{sourceRefreshes.delete(refresh);}
    }
    async function auditOpenSource(){
      if(!live()||!opened||sourceRefreshes.size)return;const capture=captured(),ref=opened.item.item_ref,source=opened.item.source_revision,serial=++auditSerial;
      try{
        const value=detail(await api('detail',{item_ref:ref},capture),capture.scope);
        if(!current(capture)||serial!==auditSerial||opened?.item.item_ref!==ref)return;
        const row=model.merge(value.item);
        if(row.source_revision!==source||row.state==='unavailable'){
          resetDetail();rows=rows.filter(row=>row.item_ref!==ref);renderFeed();message('This item changed. Reopen its current version before continuing.');void loadFeed(false,{silent:true});
        }else updateDetailRow(row);
      }catch(error){if(serial===auditSerial)failure(error,capture);}
    }
    async function openItem(ref,{notification=false}={}){
      if(!reference(ref)||!live()||writing||!await canClose())return false;
      const capture=captured(),serial=++detailSerial;closeNative();opened=null;returnRef=ref;feedScroll=panel.scrollTop;
      feed.hidden=true;detailHost.hidden=false;detailHost.replaceChildren();message('Opening current result…');panel.scrollTop=0;
      try{
        const value=detail(await api('detail',{item_ref:ref},capture),capture.scope);
        if(!current(capture)||serial!==detailSerial)return false;
        const sourceRevision=value.item.source_revision;value.item=model.merge(value.item);check(value.item.item_ref===ref&&value.item.source_revision===sourceRevision);
        opened=value;const top=make('div','','phone-agent-detail-top');top.append(button('← Back to Inbox',back,'phone-agent-back'));
        if(['gmail_draft','gmail_attention'].includes(value.item.source_kind)){
          const progress=make('p','','phone-agent-email-call-status');progress.dataset.emailCallDetail='true';progress.hidden=true;top.append(progress);
        }
        detailHost.append(top);
        const row=value.item;
        if(row.source_kind==='shopping_watch'||row.source_kind==='gmail_arrival'||row.source_kind==='agent_result'||row.source_kind==='sponsored_ad'){
          const title=make('h1',row.title||'Agent result');title.tabIndex=-1;
          detailHost.append(title,metadata(row),make('div',value.detail.text,'phone-agent-body'),detailActions(row));
          if(value.detail.truncated)detailHost.append(make('p','This is a preview of a longer result. Open the original Chat to read the full result.','phone-agent-source-note'));
          if(row.source_kind==='shopping_watch'){
            const url=new URL('chat.php',location.href);
            url.search=new URLSearchParams({agent:row.agent_id||'system',conversation_id:row.conversation_id,vp3_watch:row.target.watch_ref});
            detailHost.append(button('Open shopping alert',()=>location.assign(url.href),'secondary'));
            if(notification)location.assign(url.href);
          }
          if(row.source_kind==='sponsored_ad'){
            const img=make('img');img.alt=row.title;img.style.maxWidth='100%';
            const imageUrl=new URL('api/phone-location-v1.php',location.href);
            imageUrl.search=new URLSearchParams({workspace_image:'1',device_id:capture.scope.device_id,item_ref:row.item_ref,
              scope_revision:capture.scope.scope_revision,source_revision:row.source_revision});
            img.referrerPolicy='no-referrer';img.src=imageUrl.href;
            title.after(img);
            if(value.detail.offer)img.after(offerBar(value));
          }
          title.focus({preventScroll:true});
        }else{
          check(typeof window.VP3PhoneAgentMediaV1?.open==='function','The private viewer is unavailable. Refresh the app to try again.');
          panel.classList.add('phone-agent-native');const body=make('div','','phone-agent-native-host');detailHost.append(body,detailActions(row));
          if(row.source_kind==='canvas')root.classList.add('phone-canvas-open');
          nativeController=new AbortController();const openedController=nativeController;
          const controller=await window.VP3PhoneAgentMediaV1.open({host:body,item:row,detail:value.detail,scope:{...capture.scope},signal:openedController.signal,
            onChanged:()=>void sourceChanged(ref,capture),onBack:()=>void back(),discuss:()=>void discuss(ref)});
          if(!current(capture)||serial!==detailSerial||openedController.signal.aborted){controller?.close?.();return false;}
          native=controller;
        }
        renderCallProgress();void refreshCalls(true);message(notification?'Opened the current notified item.':'');return true;
      }catch(error){
        if(current(capture)&&serial===detailSerial){closeNative();opened=null;detailHost.replaceChildren(button('← Back to results',back,'phone-agent-back'));
          message('This result is no longer available in the current Agent workspace. Refresh your results to check.',true);}
        failure(error,capture);return false;
      }
    }
    async function mutate(operation,ref,until=null){
      if(!live()||writing||!['read','ack','snooze'].includes(operation))return;
      const capture=captured(),row=model.get(ref);if(!row)return;writing=true;listSerial++;loading=false;statusSerial++;statusLoading=false;controls();
      if(opened)updateDetailRow(opened.item);
      try{
        const result=await api('mutate',{item_ref:ref,expected_revision:row.revision,operation,...(until?{snooze_until:until.toISOString().replace(/\.\d{3}Z$/,'Z')}:{})},capture);scopeResponse(result,capture.scope);
        const changed=model.merge(item(result.item,capture.scope.agent_id));check(changed.item_ref===ref);
        if(!current(capture))return;rows=rows.map(value=>value.item_ref===ref?changed:value);updateDetailRow(changed);
        if(result.counts)setCounts(counts(result.counts));message(operation==='snooze'?'Reminder scheduled.':operation==='read'?'Marked read. Any requested approval is still pending.':'Acknowledged.');
      }catch(error){failure(error,capture);}
      finally{if(current(capture)){writing=false;renderFeed();if(opened)updateDetailRow(opened.item);void loadFeed(false,{silent:true});void refreshStatus(true);}}
    }
    async function discuss(ref){
      if(!live()||writing||!await canClose())return false;
      const capture=captured(),row=model.get(ref);if(!row)return false;
      try{
        const result=await api('discuss',{item_ref:ref,expected_revision:row.revision},capture);scopeResponse(result,capture.scope);
        const value=result.target;check(isObject(value)&&['chat','chat_message'].includes(value.kind)&&value.agent_id===scope.agent_id&&integer(value.conversation_id,1)
          &&(value.kind!=='chat_message'||integer(value.message_id,1)),'The source conversation is unavailable.');
        if(!current(capture))return false;
        const url=new URL('chat.php',location.href);url.searchParams.set('agent',value.agent_id>0?String(value.agent_id):'system');url.searchParams.set('conversation_id',String(value.conversation_id));
        // Navigation carries only server-verified identifiers. It never sends a Chat message.
        location.assign(url.href);return true;
      }catch(error){failure(error,capture);return false;}
    }
    function approvalHelp(){
      if(owner?.approval_reason==='discussion_unavailable')return 'Inbox permission is saved. The server could not find a private Chat for that Agent. Check the selected Agent in Phone Tracking → Permissions.';
      const reason={owner_session_only:'The owner previously used a signed-in session.',pairing_changed:'The saved approval belongs to an earlier pairing.',
        renew_approval:'The saved approval needs confirmation.',agent_unavailable:'The approved Agent is unavailable.'}[owner?.approval_reason];
      return reason?reason+' In Phone Tracking, select #'+device.id.slice(0,8)+' → Permissions. Confirm the Agent and Allow Inbox access, then Save Inbox access.':'';
    }
    function renderEnrollment(note=''){
      gate.hidden=owner?.state==='ready';
      if(!gate.hidden){
        feed.hidden=true;
        checkApproval.disabled=statusLoading||!reachable;
        checkApproval.textContent=statusLoading?'Checking…':'Check for approval';
        gateStatus.textContent=!reachable?'Reconnect to check Inbox approval.':statusLoading?'Checking this phone’s Inbox access…':
          approvalHelp()||checkNote||note||(owner?.state==='unavailable'?'Inbox is unavailable. Ask the owner to run Database Upgrade.':
          owner?.state==='not_enrolled'?'Open Phone settings and choose Connect my Agent to finish setup.':
          'In Phone Tracking, select '+(device?.name||'this phone')+' (#'+device?.id.slice(0,8)+'). Under Permissions, choose Allow Inbox access and Save Inbox access. No login is needed on this phone.');
      }
      enrollment.hidden=!device||device.status!=='approved';if(enrollment.hidden)return;
      const signature=JSON.stringify([device.id,reachable,owner?.state,owner?.revision,owner?.scope_revision,owner?.agents,owner?.preferences,writing,note,
        owner?.state!=='ready'&&statusLoading,checkNote]);
      if(signature===settingsSignature)return;settingsSignature=signature;
      if(!enrollment.contains(enrollmentContent))enrollment.replaceChildren(enrollmentContent);
      enrollmentContent.replaceChildren();
      const heading=make('h2','My Agent on this phone');heading.id='phone-agent-enrollment-title';enrollmentContent.append(heading);
      if(note&&owner&&owner.state!=='approval_required')enrollmentContent.append(make('p',note,'phone-agent-feedback'));
      if(!reachable){enrollmentContent.append(make('p','Reconnect to check your private Agent workspace.'));return;}
      if(!owner||owner.state==='approval_required'){
        const waiting=owner?.state==='approval_required';
        const feedback=make('p',statusLoading?'Checking this phone’s Inbox access…':checkNote||note||(waiting?
          'Approve Inbox access for this phone in the main app’s Phone Tracking permissions. You do not need to sign in on the phone.':
          'Check whether this phone can receive your private Agent results.'));
        feedback.setAttribute('role','status');
        const control=button(statusLoading?'Checking…':waiting?'Check for approval':'Check Agent access',()=>refreshStatus(true,true),'secondary');
        control.disabled=statusLoading;enrollmentContent.append(feedback,control);return;
      }
      if(owner.state==='sign_in_required'){
        enrollmentContent.append(make('p','Sign in as the account owner to receive your private Agent results and review email on this phone.'));
        const link=make('a','Sign in to your account');const url=new URL('login.php',location.href);url.searchParams.set('return_to',new URL('phone-location.php',location.href).pathname);link.href=url.href;
        const actions=make('div','','phone-agent-enrollment-actions');actions.append(link,button('Check sign-in',()=>refreshStatus(true),'secondary'));enrollmentContent.append(actions);return;
      }
      if(!owner.owner_eligible||owner.state==='unavailable'){enrollmentContent.append(make('p','Private Agent access is unavailable for this connection. Your existing phone features are still available.'),button('Check again',()=>refreshStatus(true),'secondary'));return;}
      if(owner.authorization_mode==='paired_device'){
        enrollmentContent.append(make('p','Inbox access was approved from the main app. No phone login is required.'),button('Open Inbox',()=>shell.openAgent(),'secondary'));
        enrollmentContent.append(button('Remove Agent access',()=>changeEnrollment('revoke',{}),'text-button'));return;
      }
      const select=make('select');select.setAttribute('aria-label','Main Agent for this phone');
      for(const candidate of owner.agents){
        const option=make('option',candidate.name+(candidate.id===0?' · Original Chat':''));
        option.value=String(candidate.id);select.append(option);
      }
      select.value=String(owner.agent?.id??0);const field=make('label','','phone-agent-setting');field.append(make('span','Main Agent'),select);enrollmentContent.append(field);
      if(owner.state==='ready'){
        enrollmentContent.append(make('p','Your private Agent results and email decisions are available in Inbox.'));
        const actions=make('div','','phone-agent-enrollment-actions');actions.append(button('Use selected Agent',()=>changeEnrollment('select_agent',{agent_id:Number(select.value)}),'secondary'),
          button('Open Inbox',()=>shell.openAgent(),'secondary'));enrollmentContent.append(actions);
        enrollmentContent.append(button('Remove Agent access',()=>changeEnrollment('revoke',{}),'text-button'));
        mountCallSettings();
      }else{
        const label=make('label'),confirm=make('input');confirm.type='checkbox';label.append(confirm,make('span','This is my phone. Allow it to show my private Agent results and email reviews while I am signed in.'));
        const enroll=button('Connect my Agent',()=>{if(confirm.checked)return changeEnrollment('enroll',{confirmed:true,agent_id:Number(select.value)});});enroll.disabled=true;
        confirm.addEventListener('change',()=>{enroll.disabled=!confirm.checked||writing;});enrollmentContent.append(label,enroll);
      }
      if(callSettingsHost)callSettingsHost.inert=writing;
      for(const control of enrollmentContent.querySelectorAll('button,select,input'))if(writing)control.disabled=true;
    }
    function acceptStatus(value){
      const previousCounts=owner?.counts;
      const next=value.state==='ready'?{device_id:value.device_id,enrollment_revision:value.enrollment_revision,scope_revision:value.scope_revision,
        agent_id:value.agent.id,agent_name:value.agent.name,conversation_id:value.conversation_id,csrf_token:value.csrf_token}:null;
      const changed=!next||!scope||scope.device_id!==next.device_id||scope.scope_revision!==next.scope_revision||scope.enrollment_revision!==next.enrollment_revision;
      if(changed)clearPrivate();value.counts=value.counts||(!changed&&previousCounts)||{unread:0,needs_action:0,complete:false};owner=value;
      if(next){gate.hidden=true;feed.hidden=Boolean(opened);scope=changed?next:Object.assign(scope,next);model.bind([next.device_id,next.enrollment_revision,next.scope_revision].join('/'));heading.textContent=value.agent.name||'Your Agent';
        destinationNote.hidden=scope.conversation_id!==0;
        destinationNote.textContent=destinationNote.hidden?'':'Inbox is approved. '+scope.agent_name+' has no private Chat. In Phone Tracking → #'+device.id.slice(0,8)+' → Permissions, choose the Agent that creates your drafts and images, then save Inbox access.';
        setCounts(value.counts);shell.setAgent({enabled:true,unread:value.counts.new_canvases??0,countsComplete:value.counts.complete,defaultView:true});setupCalls();}
      settingsSignature='';renderEnrollment();
      if(!next){
        const gateText={
          approval_required:['Approval needed','The owner can save Inbox access in Phone Tracking'],
          not_enrolled:['Set up','Choose Connect my Agent in settings'],
          sign_in_required:['Sign in','Check account sign-in in Phone settings'],
          unavailable:['Unavailable','Ask the owner to check Database Upgrade']
        };
        if(approvalHelp())health?.report('inbox','warn','Review approval',approvalHelp());
        else health?.report('inbox','warn',...(gateText[value.state]||['Check access','Open Inbox to review access']));
      }else if(scope?.conversation_id===0)health?.report('inbox','warn','Check Agent','Inbox approved. The selected Agent has no private Chat.');
      else if(changed)health?.report('inbox','neutral','Approved','Open Inbox or use Check now to verify results');
      if(next&&visible&&!opened){
        // Keep a populated first page live. Preserve a reader's position in
        // older pages and never replace an open review while they are typing.
        if(!rows.length||changed||feedFailure)void loadFeed();
        else if(rows.length<=10&&panel.scrollTop<40)void loadFeed(false,{silent:true});
        else void refreshReplies();
      }
      if(next&&!visible&&!inspecting)void refreshBadge();
      else if(next&&visible&&opened)void auditOpenSource();
      if(next)void refreshCalls();
      if(next&&pendingNotification){const ref=pendingNotification;pendingNotification=null;void shell.openAgent().then(ok=>{if(ok)void showNotification(ref);});}
    }
    async function checkHealth(){
      if(inspecting||writing)return;
      inspecting=true;
      try{
        const held=device?.id;
        await refreshStatus(true);
        for(let attempt=0;attempt<2&&live()&&device.id===held&&!visible&&!writing;attempt++){
          const capture=captured();
          try{
            const result=page(await api('feed',{filter:'all',limit:1,visit:false},capture),capture.scope);
            if(current(capture))reportFeed(result);
            return;
          }catch(error){
            if(!current(capture))return;
            const renewal=failure(error,capture);
            if(!renewal)return;
            await renewal;
          }
        }
      }finally{inspecting=false;}
    }
    function refreshStatus(force=false,manual=false){
      if(statusLoading){
        // A manual check joining a background refresh must still receive its result.
        if(manual){manualCheck=statusSerial;renewed=false;renderEnrollment();}
        return statusWork;
      }
      statusWork=loadStatus(force,manual);
      return statusWork;
    }
    async function loadStatus(force,manual){
      if(!device||!reachable||document.hidden||statusLoading||!force&&Date.now()-statusAt<30000)return;
      const held=device.id,serial=++statusSerial;statusLoading=true;
      if(manual){manualCheck=serial;renewed=false;}
      if(!owner||owner.state==='approval_required'||manual)renderEnrollment();
      try{
        const result=await api('status');if(device?.id!==held||serial!==statusSerial)return;
        const value=status(result,held);
        const requested=manualCheck===serial;
        const stillPending=owner?.state==='approval_required'&&Boolean(checkNote);
        checkNote='';
        if((requested||stillPending)&&value.state==='approval_required'){
          checkNote='Checked. Still waiting for approval. In Phone Tracking, select '+(device.name||'this phone')+' (#'+held.slice(0,8)+'). Under Permissions, choose Allow Inbox access and Save Inbox access. No login is needed on this phone.';
        }else if(requested&&value.state==='sign_in_required'){
          checkNote='The phone could not be verified. Check the connection in Phone settings.';
        }
        const accessChanged=owner?.state!==value.state||owner?.enrollment_revision!==value.enrollment_revision;
        acceptStatus(value);statusAt=Date.now();
        if(requested||accessChanged)onAccessChange?.();
      }catch(error){
        if(device?.id===held&&serial===statusSerial&&error.name!=='AbortError'){
          health?.failed('inbox',error);
          checkNote=error.code==='unexpected_response'?'VP3 did not return Inbox data. Check the connection and try again.':
            error.code==='upgrade_required'?'Inbox is unavailable. Ask the owner to check Database Upgrade.':
            [401,403,419].includes(error.status)?'VP3 could not verify this session. Check this phone in Phone settings.':
            'Inbox access could not be verified. Check the connection and try again.';
          invalidate(checkNote);statusAt=Date.now();
        }
      }finally{if(serial===statusSerial){statusLoading=false;if(!gate.hidden)renderEnrollment();}}
    }
    async function changeEnrollment(action,body){
      if(!reachable||writing||!owner?.owner_eligible||!await canClose()||callSettings&&!await callSettings.requestClose())return;
      const held=device.id,revision=owner.revision;writing=true;statusSerial++;statusLoading=false;renderEnrollment();
      try{const result=await api(action,{expected_revision:revision,...body});if(device?.id!==held)return;
        writing=false;acceptStatus(status(result,held));statusAt=Date.now();if(action==='enroll')void shell.openAgent();}
      catch(error){if(device?.id===held){writing=false;failure(error);settingsSignature='';renderEnrollment('The change could not be confirmed. Check the current settings before trying again.');}}
      finally{if(device?.id===held){writing=false;controls();settingsSignature='';renderEnrollment();}}
    }
    function bind(next,available){
      const valid=next?.status==='approved'&&reference(next.id),changed=(valid?next.id:null)!==device?.id;
      const wasReachable=reachable;reachable=Boolean(valid&&available);device=valid?next:null;
      if(changed||wasReachable&&!reachable){checkNote='';statusSerial++;statusLoading=false;statusAt=0;pendingNotification=null;owner=null;clearPrivate();settingsSignature='';if(changed)renewed=false;}
      enrollment.hidden=!device;if(!device)return;
      renderEnrollment();controls();if(reachable)void refreshStatus(!wasReachable||changed);
    }
    function setVisible(value){visible=value===true;if(!visible)clearReplies();if(visible){void refreshStatus();if(live()&&!opened)void loadFeed(false,{silent:rows.length>0});}void refreshCalls();}
    async function showNotification(ref){
      if(!Array.isArray(ref))return openItem(ref,{notification:true});
      if(ref.length===1)return openItem(ref[0],{notification:true});
      const capture=captured(),serial=++detailSerial;
      closeNative();opened=null;feed.hidden=true;detailHost.hidden=false;
      detailHost.replaceChildren(button('← Back to Inbox',back,'phone-agent-back'),make('h3','Email drafts'));
      for(const member of ref){
        try{
          const row=detail(await api('detail',{item_ref:member},capture),capture.scope).item;
          if(!current(capture)||serial!==detailSerial)return false;
          if(row.source_kind==='gmail_draft'&&row.item_ref===member)
            detailHost.append(button(row.title,()=>openItem(member,{notification:true}),'secondary'));
        }catch{if(!current(capture)||serial!==detailSerial)return false;}
      }
      if(detailHost.children.length===2)detailHost.append(make('p','These email drafts are no longer available.'));
      return true;
    }
    async function openNotification(ref){
      if(Array.isArray(ref)?!ref.length||ref.length>12||!ref.every(reference):!reference(ref))return false;pendingNotification=ref;
      if(live()){pendingNotification=null;if(await shell.openAgent())return showNotification(ref);return false;}
      await refreshStatus(true);return false;
    }
    document.addEventListener('visibilitychange',()=>{
      if(document.hidden){clearReplies();model.cancel();statusSerial++;listSerial++;detailSerial++;statusLoading=loading=false;}
      else{statusAt=0;callAt=0;void refreshStatus(true);}
    });
    window.addEventListener('pagehide',()=>{statusSerial++;statusLoading=false;owner=null;clearPrivate();enrollment.replaceChildren();});
    window.addEventListener('pageshow',()=>{statusAt=0;callAt=0;void refreshStatus(true);});
    setInterval(()=>{if(device&&reachable&&!document.hidden)void refreshStatus();},30000);
    setInterval(()=>void refreshCalls(),10000);
    panel.addEventListener('scroll',()=>{if(!opened)void refreshCalls();},{passive:true});
    async function leave(){if(!await canClose())return false;if(opened)resetDetail();return true;}
    function recoverySummary(id){
      if(device?.id!==id||!reachable||!owner)return null;
      if(owner.state==='approval_required')return {approval:true};
      return live()?{unread:owner.counts.unread,needs:owner.counts.needs_action,complete:owner.counts.complete}:null;
    }
    return Object.freeze({bind,checkHealth,recoverySummary,setVisible,canClose,leave,openNotification,refreshFeed,refresh:()=>refreshStatus(true)});
  };
})();
