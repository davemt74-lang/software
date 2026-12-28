(() => {
  'use strict';
  function boot(){
  const config=window.VP3_PHONE_WORKSPACE_V1;
  if(!config||window.VP3PhoneWorkspaceV1)return;
  // The embedding page owns the single phone/audio runtime. Chat popups render
  // its native cards without creating another Twilio registration or microphone.
  try{if(parent!==window&&parent.location.origin===location.origin&&parent.VP3PhoneWorkspaceV1?.ownerId===Number(config.owner_id)){
    const shared=parent.VP3PhoneWorkspaceV1;
    window.VP3PhoneWorkspaceV1=Object.freeze({ownerId:shared.ownerId,bindMessage:shared.bindMessage,open:shared.open,openOperator:shared.openOperator,openHistory:shared.openHistory,openRecordings:shared.openRecordings,
      openOwnerSetup:shared.openOwnerSetup,openConnectedPhone:shared.openConnectedPhone,openBriefCallback:shared.openBriefCallback,openPlaceDialer:shared.openPlaceDialer,close:shared.close,
      operatorDiagnostics:shared.operatorDiagnostics,operatorHealth:shared.operatorHealth,presentVoicemailReadout:shared.presentVoicemailReadout,contextChanged:()=>{},refresh:shared.refresh});
    document.addEventListener('click',event=>{if(event.target.closest?.('[data-phone-workspace-toggle]')){event.preventDefault();shared.open();}});
    window.dispatchEvent(new Event('vp3:phone-workspace-ready'));return;
  }}catch(_){}
  const continuity=window.VP3PhoneContinuityV1||(['inline','view','owner'].includes(config.continuity_role)?{
    ready:Promise.resolve(false),isView:()=>true,isOwner:()=>false,snapshot:()=>({error:'Browser calling could not initialize. Reload VP3 before enabling calls.',registered:false,attention:null,reachable:false}),
    acquire:async()=>false,release:()=>{},focus:()=>false,review:()=>false,control:async()=>false,attach:()=>{},revoke:()=>{}
  }:null),windowOwner=config.continuity_role==='owner';
  const remoteView=()=>continuity?.isView()===true;
  const remoteState=()=>continuity?.snapshot()||{registered:false,attention:null,error:'',reachable:false};
  const positive=value=>Number.isSafeInteger(Number(value))&&Number(value)>0;
  const principal=value=>Number.isSafeInteger(Number(value))&&Number(value)>=0?Number(value):0;
  const text=value=>String(value??'').slice(0,5000);
  const voicemailKey=value=>typeof value==='string'&&/^(?:job|legacy)-[1-9][0-9]{0,14}$/.test(value)?value:positive(value)?String(value):'';
  const publicId=value=>typeof value==='string'&&/^[a-f0-9]{32}$/.test(value);
  const callKey=value=>publicId(value)?value:typeof value==='string'&&/^legacy-[1-9][0-9]{0,14}$/.test(value)?value:'';
  const node=(tag,cls,value)=>{const item=document.createElement(tag);if(cls)item.className=cls;if(value!==undefined)item.textContent=text(value);return item;};
  const endpoint=new URL(config.endpoint,location.href);
  if(endpoint.origin!==location.origin||endpoint.username||endpoint.password)return;
  function captionAsset(value,relative){try{const actual=new URL(value,location.href),expected=new URL(relative,new URL(config.urlbase||'/',location.origin));return actual.origin===location.origin&&!actual.username&&!actual.password&&!actual.hash&&actual.pathname===expected.pathname?actual.href:'';}catch(_){return '';}}
  const greetingEndpoint=captionAsset(config.greeting_endpoint,'api/phone-voicemail-greeting-v1.php'),greetingCaptureAsset=captionAsset(config.greeting_capture_url,'phone-voicemail-capture-v1.js');
  let operatorSignalBusy=false,operatorSignalController=null,operatorVoiceEnabled=config.operator_voice_enabled!==false;
  // Local observation only. No request parameters, response bodies, dialed
  // numbers, claim handles or provider messages enter this rolling window.
  const healthOps=new Set(['state','token','select_number','operator_review','operator_decision','operator_signal_claim',
    'operator_signal_ack','prepare_call','prepare_owner_test','prepare_connected_call','bind_call','route_incoming','cancel_prepared']);
  const healthReads=[];
  // Timing is optional. Embedded runtimes can lack the Performance API.
  const healthNow=()=>window.performance?.now?.()??Date.now();
  let signalHealth=null,lastStateRead=null;
  let playbackLevel=1,audioCheck=null,closeHealthView=null;
  function localAudio(audio){
    try{audio.volume=playbackLevel;}catch(_){}
    audioNodes.add(audio);
  }
  let voicemailDraft=null,greetingCapture=null,greetingDraft=null,greetingSaveRequest=null,voicemailBusy=false;
  const voicemailActions=new Map(),companionDrafts=new Map();
  const liveEndpoint=captionAsset(config.operator_live_endpoint,'api/phone-operator-live-v1.php'),captureAsset=captionAsset(config.operator_capture_url,'phone-operator-capture-v1.js');
  const cards=new Set(),requests=new Set(),pending=new Map(),localStates=new Map(),audioNodes=new Set(),policyDrafts=new Map(),contactDrafts=new Map();
  let savedAgent=null;try{const value=localStorage.getItem('vp3-browser-calls-agent.'+config.owner_id);if(value!==null&&/^(0|[1-9][0-9]*)$/.test(value))savedAgent=Number(value);}catch(_){}
  let context={conversation_id:principal(config.conversation_id??config.conversationId),agent_id:principal(config.global_surface?savedAgent??window.VP3_ORB_CONFIG?.agentId??config.agent_id:config.agent_id??config.agentId),ready:true},generation=0,requestSequence=0;
  let state=null,authorized=true,disposed=false,opened=false,activeTab='connections',opener=null,fetching=null,deviceSession=null,active=null,callBusy=false,sdkPromise=null;
  let callEpoch=0,dialDraft='',recordThisCall=false,preparingTicket=null,setupPending=0,connectedDraft=null,voiceArm=null;
  let restoredGeneration=-1,autoRegisterAfter=0,callingRevisionFloor=0,callingSettingBusy=false;
  let windowReview=null,placeDialDraft=null,deferredContext=null,callbarKeypad=false;
  let viewScopeUnavailable=false;
  let pollTimer=0,keepCallError=false,statusText='Checking phone connections…',contactQuery='',initialState=true,stateError='',autoCallDraft=null,calendarDraft=null,phoneContactDraft=null,admissionDraft=null;
  const layer=node('div','vp3-phone-workspace');layer.hidden=true;
  const backdrop=node('button','vp3-phone-backdrop');backdrop.type='button';backdrop.tabIndex=-1;backdrop.setAttribute('aria-label','Close phone workspace');
  const panel=node('aside','vp3-phone-panel');panel.setAttribute('role','dialog');panel.setAttribute('aria-modal','true');panel.setAttribute('aria-labelledby','vp3PhoneTitle');panel.tabIndex=-1;
  const header=node('header','vp3-phone-header'),title=node('h2',null,'Phone');title.id='vp3PhoneTitle';
  const appButton=button('Operator',event=>{
    if(event.isTrusted&&opened&&!review&&!windowOwner&&!canvasEntry)void launchOperator();
  },'vp3-phone-button vp3-operator-launch');
  const appHelp=node('div','vp3-operator-help');appHelp.hidden=true;appHelp.setAttribute('role','status');
  const closeButton=button('Close',close,'vp3-phone-close');closeButton.setAttribute('aria-label','Close phone workspace');header.append(title,appButton,closeButton);
  if(windowOwner)closeButton.hidden=true;
  const notice=node('p','vp3-phone-notice');notice.setAttribute('role','status');notice.setAttribute('aria-live','polite');
  const recovery=node('div','vp3-phone-recovery'),retryButton=button('Retry',()=>void refresh());recovery.hidden=true;recovery.append(retryButton);
  const tabs=node('div','vp3-phone-tabs');tabs.setAttribute('role','tablist');tabs.setAttribute('aria-label','Phone workspace');
  const tabNames={connections:'Connections',contacts:'Contacts',calls:'Recent calls',voicemail:'Voicemail'};
  const tabButtons={};
  for(const [key,label] of Object.entries(tabNames)){
    const tab=button(label,()=>selectTab(key));tab.id='vp3PhoneTab-'+key;tab.setAttribute('role','tab');tab.setAttribute('aria-controls','vp3PhoneSection-'+key);tabButtons[key]=tab;tabs.append(tab);
  }
  const body=node('div','vp3-phone-body'),sections={};
  const decisionCard=node('section','vp3-call-sheet vp3-phone-decision');
  decisionCard.hidden=true;body.append(decisionCard);
  for(const key of Object.keys(tabNames)){
    const section=node('section','vp3-phone-section');section.id='vp3PhoneSection-'+key;section.setAttribute('role','tabpanel');section.setAttribute('aria-labelledby','vp3PhoneTab-'+key);section.tabIndex=0;sections[key]=section;body.append(section);
  }
  panel.append(header,notice,recovery,appHelp,tabs,body);layer.append(backdrop,panel);document.body.append(layer);
  const callbar=node('section','vp3-phone-callbar');callbar.hidden=true;callbar.id='vp3PhoneCallBar';callbar.setAttribute('aria-label','Current phone call');document.body.append(callbar);

  function button(label,handler,cls='vp3-phone-button'){
    const item=node('button',cls,label);item.type='button';item.addEventListener('click',handler);return item;
  }
  function current(g){return !disposed&&authorized&&g===generation;}
  function sessionCurrent(session){return Boolean(session)&&current(session.generation)&&deviceSession===session&&!session.closed;}
  function updateNotice(){
    const appLine=review?.app&&!keepCallError&&selectedNumber();
    const status=appLine?['Private Chat',appLine.agent_name,appLine.phone_e164].filter(Boolean).join(' · '):statusText;
    notice.textContent=stateError+(stateError&&state?' Showing previously loaded data; retry to refresh.':'')||status;
    recovery.hidden=!stateError;retryButton.disabled=Boolean(fetching);
  }
  function say(message,callError=false){keepCallError=callError;statusText=text(message).slice(0,350);updateNotice();}
  function selectedNumber(){return (state?.numbers||[]).find(item=>Number(item.id)===Number(state?.selected_number_id));}
  const enabled=value=>value===true||value===1||value==='1';
  const contextEndpoint=config.global_surface&&captionAsset(config.context_endpoint,'api/agent-phone-shell-v1.php');
  function chatEligible(){const chat=window.STONEFELLOW_CHAT_CONTINUITY;return context.ready&&(positive(context.conversation_id)||Boolean(contextEndpoint)||Boolean(chat?.ensureConversation&&chat.isReady?.()&&!chat.isRestoring?.()&&!chat.isBusy?.()));}
  function registrationPreference(numberId,save){
    if(!positive(config.owner_id)||!positive(numberId))return false;
    if(typeof save!=='boolean'&&state?.browser_calling?.available===true)return state.browser_calling.enabled===true;
    const key=['vp3-browser-calls-v2',config.owner_id,numberId].join('.');
    const legacy=['vp3-browser-calls',config.owner_id,context.agent_id,numberId].join('.');
    try{
      if(typeof save==='boolean'){window.localStorage.setItem(key,save?'enabled':'off');window.localStorage.setItem('vp3-browser-calls-selected.'+config.owner_id,String(numberId));window.localStorage.setItem('vp3-browser-calls-agent.'+config.owner_id,String(context.agent_id));window.sessionStorage.removeItem(legacy);}
      const saved=window.localStorage.getItem(key);if(saved!==null)return saved==='enabled';
      if(window.sessionStorage.getItem(legacy)==='enabled'){window.localStorage.setItem(key,'enabled');window.sessionStorage.removeItem(legacy);return true;}
      return false;
    }catch{return false;}
  }
  function canCall(){const number=selectedNumber();return !!(!greetingCapture&&!stateError&&number&&enabled(number.voice_enabled)&&enabled(number.browser_enabled)&&state?.readiness?.ready===true&&chatEligible());}
  let contextLookup=null,waitingForChat=null;
  const contextAgent=()=>context.agent_id||principal(selectedNumber()?.agent_id);
  const contextKey=()=>[generation,contextAgent(),selectedNumber()?.id].join('.');
  const waitingMessage='Open a private Chat with this Agent, then enable browser calls again.';
  function chatWait(){return waitingForChat?.key===contextKey()&&Date.now()<waitingForChat.until;}
  async function lookupContext(g,agent,key){
    const controller=new AbortController();requests.add(controller);
    const timer=setTimeout(()=>controller.abort(),15000);
    try{
      const response=await fetch(contextEndpoint,{method:'POST',credentials:'same-origin',cache:'no-store',signal:controller.signal,
        headers:{'Content-Type':'application/json','X-VP3-Working-Attention':config.attention_binding},
        body:JSON.stringify({action:'phone_context',csrf_token:config.csrf,agent_id:agent,create:true})});
      if(!current(g)||key!==contextKey())return false;
      if(response.status===401||response.status===403){revoke();return false;}
      const data=await response.json(),scope=data.context;
      if(!current(g)||key!==contextKey())return false;
      if(response.status===503&&data.code==='phone_context_busy'){
        autoRegisterAfter=Date.now()+3000;
        say('Phone is busy. Try again shortly.');return false;
      }
      if(!response.ok||data.ok!==true||data.owner_user_id!==Number(config.owner_id)||scope?.owner_user_id!==Number(config.owner_id)||scope.agent_id!==agent)throw Error('Phone context could not be confirmed.');
      if(scope.state==='chat_required'&&scope.conversation_id===0){
        // Manual enable can retry immediately. Allow a new Chat in another tab
        // to be discovered without continuously sending binding requests.
        waitingForChat={key,until:Date.now()+300000};
        say(waitingMessage);return false;
      }
      if(!positive(scope.conversation_id))throw Error('Phone context could not be confirmed.');
      contextChanged({conversation_id:scope.conversation_id,agent_id:agent,ready:true});await refresh();
      return context.ready&&context.conversation_id===scope.conversation_id&&context.agent_id===agent?{generation,conversation_id:scope.conversation_id,agent_id:agent}:false;
    }catch(error){if(current(g)&&key===contextKey())say(error.message||'Phone context could not be confirmed.');return false;}
    finally{clearTimeout(timer);requests.delete(controller);}
  }
  async function ensureContext(){
    if(!context.ready)return false;if(positive(context.conversation_id))return {generation,conversation_id:context.conversation_id,agent_id:context.agent_id};
    if(contextEndpoint){
      const key=contextKey();
      if(contextLookup?.key===key)return contextLookup.work;
      const work=lookupContext(generation,contextAgent(),key);
      contextLookup={key,work};
      try{return await work;}finally{if(contextLookup?.work===work)contextLookup=null;}
    }
    const chat=window.STONEFELLOW_CHAT_CONTINUITY,agent=context.agent_id;
    if(!chatEligible()||!chat?.ensureConversation){say('Open an owner Chat conversation before calling.');return false;}
    const id=Number(await chat.ensureConversation());
    if(!positive(id)||context.agent_id!==agent||!chat.isReady?.()||chat.isRestoring?.()||chat.isBusy?.())return false;
    const actual=Number(chat.conversationId?.());if(actual!==id)return false;
    contextChanged({conversation_id:id,agent_id:agent,ready:true});await refresh();
    return context.ready&&context.conversation_id===id&&context.agent_id===agent?{generation,conversation_id:id,agent_id:agent}:false;
  }

  function displayTime(value){const raw=String(value||'');const date=new Date(raw&&!raw.includes('T')?raw.replace(' ','T')+'Z':raw);return Number.isFinite(date.getTime())?date.toLocaleString():'';}
  function displayState(value){return text(value||'unknown').replaceAll('_',' ');}
  function safeUrl(value){if(typeof value!=='string'||!value.trim()||value.length>4096)return '';try{const url=new URL(value,location.href);return url.origin===location.origin&&!url.username&&!url.password&&['http:','https:'].includes(url.protocol)?url.href:'';}catch(_){return '';}}
  function questionPreparationSummary(receipt){
    if(receipt?.kind!=='operator_question_preparation_v1'||!Number.isInteger(receipt.pending_count)||!Number.isInteger(receipt.reviewed_count)||receipt.pending_count<0||receipt.reviewed_count<0||receipt.pending_count+receipt.reviewed_count<1||receipt.pending_count+receipt.reviewed_count>12)return '';
    const reasons={open_question:'An unanswered finding leads this question list',conflicting_question:'An earlier finding needs clarification',answer_needs_review:'An earlier answer still needs review',reviewed_answers_omitted:'Reviewed answers were left out',questions_reviewed:'All saved questions have reviewed answers'};
    return Object.hasOwn(reasons,receipt.reason)?reasons[receipt.reason]+'. Pending questions: '+receipt.pending_count+'. Reviewed answers omitted: '+receipt.reviewed_count+'.':'';
  }
  function renderQuestionPreparation(card,receipt){
    const summary=questionPreparationSummary(receipt);if(!summary)return;
    const box=node('section','vp3-phone-processing');box.setAttribute('aria-label','Call question preparation');
    box.append(node('strong',null,'Question preparation'),node('p','vp3-phone-meta',summary));
    const link=safeUrl(receipt.source_url);if(link){const path=new URL(link).pathname,base=new URL(config.urlbase||'/',location.href).pathname.replace(/\/$/,'');
      if([base+'/artist-listening-evidence.php',base+'/artist-listening.php'].includes(path)){const a=node('a','vp3-phone-report','Review earlier call finding');a.href=link;box.append(a);}}
    card.append(box);
  }
  function peerContact(peer){return (state?.contacts||[]).find(item=>item.phone_e164===peer&&typeof item.name==='string'&&item.name.trim());}
  function callerContact(info){return positive(info?.contact_id)&&typeof info.contact_name==='string'&&info.contact_name.trim()?{id:Number(info.contact_id),name:info.contact_name,phone_e164:info.peer_e164}:peerContact(info?.peer_e164);}
  function peerName(peer){return peerContact(peer)?.name||peer||'Unknown caller';}
  function callPeerName(info){return info?.connected_phone===true?'Connected phone · '+text(info.peer_masked||'Private number'):peerName(info?.peer_e164);}
  function callDuration(value){const seconds=Number(value);if(!Number.isSafeInteger(seconds)||seconds<0||seconds>86400)return '';return Math.floor(seconds/60)+':'+String(seconds%60).padStart(2,'0');}
  function scopeBody(extra={}){return {...extra,conversation_id:context.conversation_id,agent_id:context.agent_id};}
  function phoneError(message,status=0){const error=new Error(message);error.phonePublicMessage=message;error.status=status;return error;}
  function requestErrorMessage(action,data,status){
    if(action==='operator_review'&&/^phone_(review|contact)_/.test(data?.error)&&typeof data.message==='string')return data.message.slice(0,300);
    if(data?.error==='phone_upgrade_required')return 'Phone needs the Cloud database upgrade. Ask an administrator to run upgrade.php, then retry.';
    if(['save_voicemail_settings','use_default_voicemail_greeting','transcribe_voicemail','delete_voicemail','post_voicemail'].includes(action)){
      if(data?.error==='phone_voicemail_upgrade_required')return 'Voicemail needs the Cloud database upgrade. Ask an administrator to run upgrade.php.';
      if(status===409)return 'This voicemail or its settings changed. Refresh before trying again. A transcription already started will not be charged again automatically.';
      if(status===404)return 'This voice message is no longer available.';
      return 'The voicemail action could not be confirmed. Refresh its status before trying again.';
    }
    if(action==='route_incoming'&&['phone_agent_unavailable','phone_call_changed','phone_call_unavailable'].includes(data?.error))return text(data.message).slice(0,250);
    if(action==='state')return status===422?'Phone could not load this Chat context. Refresh the page and try again.':'Phone is temporarily unavailable. Retry to load your connections.';
    if(['assign_scheduled_operator','phone_contact_detail','save_phone_contact','save_phone_contact_schedule','cancel_phone_contact_schedule'].includes(action)&&typeof data?.error==='string'&&data.error.startsWith('phone_contact')&&typeof data.message==='string')return data.message.slice(0,300);
    const operatorError=['save_auto_call_policy','operator_calendar_preview','save_operator_calendar','owner_phone_settings','save_owner_phone','save_owner_call_preferences','prepare_owner_test','confirm_owner_test','prepare_connected_call'].includes(action)&&typeof data?.error==='string'&&data.error.startsWith('operator_')&&typeof data.message==='string';
    return operatorError?data.message.slice(0,300):status===409?'This call changed. Refresh its status before trying again.':'The phone request could not be confirmed.';
  }
  async function api(action,values={},method='POST',g=generation){
    if(!current(g))throw new DOMException('Phone context changed.','AbortError');
    const requestScope={conversation_id:context.conversation_id,agent_id:context.agent_id};
    const controller=new AbortController();requests.add(controller);const timer=setTimeout(()=>controller.abort(),['managed_reconcile','managed_end'].includes(action)?50000:15000);
    const receipt={g,at:Date.now(),op:healthOps.has(action)?action:'other',method,status:0,outcome:'pending'};
    const start=healthNow();
    healthReads.unshift(receipt);healthReads.length=Math.min(healthReads.length,12);
    try{
      const url=new URL(endpoint);const options={method,credentials:'same-origin',cache:'no-store',signal:controller.signal,headers:{Accept:'application/json'}};
      if(config.attention_binding)options.headers['X-VP3-Working-Attention']=config.attention_binding;
      if(method==='GET'){for(const [key,value] of Object.entries(scopeBody({action,...values})))url.searchParams.set(key,String(value));}
      else{options.headers['Content-Type']='application/json';options.body=JSON.stringify(scopeBody({action,csrf_token:config.csrf,...values}));}
      const response=await fetch(url.href,options);
      receipt.status=response.status;
      const timing=response.headers?.get?.('Server-Timing')||'';
      for(const match of timing.matchAll(/(?:^|,)\s*vp3_(session|held|init|total);dur=(\d{1,8})(?=,|$)/g)){
        receipt[match[1]]=Number(match[2]);
      }
      const trace=response.headers?.get?.('X-VP3-Process');
      if(/^[a-f0-9]{16}$/.test(trace||''))receipt.trace=trace;
      const fault=response.headers?.get?.('X-VP3-Phone-Failure');
      if(['missing_column','missing_table','storage_busy','storage_connection','storage_permission','storage_collation',
        'storage_query','unexpected_error','runtime_error'].includes(fault))receipt.fault=fault;
      if(current(g)&&response.status===401){revoke(true);throw phoneError('Phone access is unavailable.',response.status);}
      let data={};try{data=await response.json();}catch(error){if(current(g)&&response.status===403)revoke();if(error.name==='AbortError')throw error;throw phoneError('Phone returned an invalid response. Refresh the page or retry.');}
      if(current(g)&&response.status===403){revoke(['phone_account_changed','authentication_required','phone_assignment_required','phone_account_unavailable'].includes(data?.error));throw phoneError('Phone access is unavailable.',response.status);}
      if(!data||typeof data!=='object'||Array.isArray(data))throw phoneError('Phone returned an invalid response. Refresh the page or retry.');
      if(!current(g)){if(['prepare_call','prepare_owner_test','prepare_connected_call'].includes(action)&&data.ok===true&&publicId(data.call?.public_id))await cancelPrepared({info:data.call,scope:requestScope,prepared:true});throw new DOMException('Phone context changed.','AbortError');}
      if(!response.ok||data.ok!==true)throw phoneError(requestErrorMessage(action,data,response.status),response.status);
      receipt.outcome='ok';
      return data;
    }catch(error){
      receipt.outcome=controller.signal.aborted?'interrupted':receipt.status===409?'busy or changed':
        receipt.status>=400?'failed':receipt.status?'invalid response':'network failure';
      throw error;
    }finally{receipt.ms=Math.max(0,Math.round(healthNow()-start));clearTimeout(timer);requests.delete(controller);}
  }
  function cleanState(raw){
    if(!raw||!Array.isArray(raw.numbers)||!Array.isArray(raw.calls)||!Array.isArray(raw.voicemails))throw phoneError('Phone returned incomplete data. Retry to load your connections.');
    if(raw.browser_calling!==undefined){
      const setting=raw.browser_calling;
      if(setting?.owner_user_id!==Number(config.owner_id)){revoke();throw phoneError('Your phone account changed. Reload VP3.',403);}
      if(typeof setting.available!=='boolean'||typeof setting.enabled!=='boolean'||!Number.isSafeInteger(setting.revision)||setting.revision<0)throw phoneError('Browser calling could not be confirmed. Refresh Phone.');
    }
    return {...raw,numbers:raw.numbers.filter(item=>positive(item?.id)).slice(0,30),contacts:(Array.isArray(raw.contacts)?raw.contacts:[]).filter(item=>positive(item?.id)).slice(0,250),favorites:(Array.isArray(raw.favorites)?raw.favorites:[]).filter(item=>positive(item?.id)).slice(0,100),calls:raw.calls.filter(item=>callKey(item?.public_id)||callKey(item?.call_id)).map(item=>({...item,public_id:callKey(item.public_id)||callKey(item.call_id)})).slice(0,60),voicemails:raw.voicemails.filter(item=>voicemailKey(item?.id)).map(item=>({...item,id:voicemailKey(item.id)})).slice(0,60)};
  }
  function operatorForeground(g){
    if(!current(g)||!context.ready||!positive(context.conversation_id)||document.hidden||!document.hasFocus?.()||window.VP3ParticipantContinuity?.selectedContext?.())return false;
    const chat=window.STONEFELLOW_CHAT,continuity=window.STONEFELLOW_CHAT_CONTINUITY_V87||window.STONEFELLOW_CHAT_CONTINUITY;
    if(chat)return Number(chat.userId)===Number(config.owner_id)&&Number(chat.agentId||0)===context.agent_id&&Number(continuity?.conversationId?.())===context.conversation_id&&continuity?.isReady?.()!==false;
    return config.global_surface===true;
  }
  async function presentOperatorSignals(){
    const g=generation,center=window.STONEFELLOW_NOTIFICATION_CENTER;
    if(config.operator_signals!==true||operatorSignalBusy||!operatorVoiceEnabled||!operatorForeground(g)||typeof center?.announceWhen!=='function')return;
    operatorSignalBusy=true;const controller=new AbortController();operatorSignalController=controller;let claimed=null,spoken=false;
    const timer=setTimeout(()=>controller.abort(),65000);
    const observation={g,at:Date.now(),claim:'checking',playback:'waiting',ack:'none'};
    if(!signalHealth||signalHealth.g!==g)signalHealth={g};
    const observed=signalHealth;
    observed.latest=observation;
    try{
      const data=await api('operator_signal_claim',{},'POST',g),signal=data.signal;
      if(signal===null){observation.claim='nothing pending';return;}
      if(!signal||!Number.isSafeInteger(signal.message_id)||signal.message_id<1||!publicId(signal.claim)||signal.specialist!=='operator'||signal.priority!=='high'||!['incoming','voicemail'].includes(signal.kind)||signal.owner_user_id!==Number(config.owner_id)||signal.agent_id!==context.agent_id||signal.conversation_id!==context.conversation_id||typeof signal.speech!=='string'||signal.speech.length>1000)throw Error('Invalid Operator signal.');
      claimed=signal;
      observation.claim=signal.kind;observation.playback='deferred';observed.last=observation;
      const allowed=()=>operatorVoiceEnabled&&!controller.signal.aborted&&operatorForeground(g);
      if(!allowed())return;
      window.dispatchEvent(new CustomEvent('vp3:phone-workspace-event',{detail:{kind:signal.kind==='incoming'?'incoming':'voicemail',call_id:'',conversation_id:context.conversation_id,agent_id:context.agent_id}}));
      observation.playback='requested';
      spoken=(await Promise.resolve(center.announceWhen(signal.speech,allowed,{signal:controller.signal,autoReply:false,readyToSpeak:()=>allowed()&&!active&&!callBusy})))===true;
      observation.playback=spoken?'browser reported playback':'deferred';
    }catch(_){if(!claimed)observation.claim='unconfirmed';else observation.playback='interrupted';}
    finally{
      clearTimeout(timer);
      if(claimed&&current(g)){
        observation.ack='pending';
        try{
          const result=await api('operator_signal_ack',{message_id:claimed.message_id,claim:claimed.claim,spoken},'POST',g);
          observation.ack=result.acknowledged===true?(spoken?'playback recorded':'deferral recorded'):'unconfirmed';
        }catch(_){observation.ack='unconfirmed';}
      }
      if(operatorSignalController===controller)operatorSignalController=null;operatorSignalBusy=false;
    }
  }
  async function presentVoicemailReadout(data){
    const g=generation,readout=data?.operator_voicemail_readout,scope=data?.phone_tracking_context;
    if(!readout||!scope||scope.owner_user_id!==Number(config.owner_id)||scope.agent_id!==context.agent_id||scope.conversation_id!==context.conversation_id||data.conversation_id!==context.conversation_id||!Number.isSafeInteger(readout.source_message_id)||readout.source_message_id<1||!/^job-[1-9][0-9]{0,14}$|^legacy-[1-9][0-9]{0,14}$/.test(readout.voicemail_id||'')||!operatorForeground(g))return false;
    const controller=new AbortController();operatorSignalController?.abort();operatorSignalController=controller;
    const allowed=()=>!controller.signal.aborted&&operatorForeground(g);
    try{
      if(readout.read_aloud===true){
        if(!operatorVoiceEnabled||typeof data.answer!=='string'||data.answer.length>9000)return false;
        return (await window.STONEFELLOW_NOTIFICATION_CENTER?.announceWhen?.(data.answer,()=>allowed()&&operatorVoiceEnabled,{signal:controller.signal,autoReply:false}))===true;
      }
      if(typeof readout.audio_url!=='string'||!readout.audio_url)return false;
      const expected=new URL('api/phone-recording-audio-v1.php',new URL(config.urlbase||'/',location.origin));expected.searchParams.set('id',readout.voicemail_id);
      const url=new URL(readout.audio_url,location.href);if(url.href!==expected.href||url.origin!==location.origin||url.username||url.password)return false;
      if(!allowed())return false;clearAudio();const audio=new Audio(url.href);localAudio(audio);
      const stop=()=>{audio.pause();audio.removeAttribute('src');audio.load();audioNodes.delete(audio);};
      controller.signal.addEventListener('abort',stop,{once:true});audio.addEventListener('ended',()=>{audioNodes.delete(audio);if(operatorSignalController===controller)operatorSignalController=null;},{once:true});
      audio.addEventListener('error',()=>{stop();say('The voicemail could not be played. Open its card to check the recording.');},{once:true});
      try{await audio.play();if(!allowed()){stop();return false;}void api('mark_voicemail_read',{voicemail_id:readout.voicemail_id},'POST',g).catch(()=>{});return true;}
      catch(_){stop();say('Playback needs a click. Use Play voicemail on its Chat card.');return false;}
    }finally{if(readout?.read_aloud===true&&operatorSignalController===controller)operatorSignalController=null;}
  }
  window.addEventListener('vp3:phone-workspace-event',event=>{if(event.detail?.kind==='voicemail_deleted'&&event.detail.conversation_id===context.conversation_id&&event.detail.agent_id===context.agent_id){operatorSignalController?.abort();clearAudio();}});
  window.addEventListener('stonefellow:agent-voice',event=>{operatorVoiceEnabled=event.detail?.enabled!==false;if(!operatorVoiceEnabled)operatorSignalController?.abort();});
  for(const event of ['stonefellow:chat-context-changing','vp3:participant-selection-changed','vp3:participant-task-context','pagehide','stonefellow:agent-stop'])window.addEventListener(event,()=>operatorSignalController?.abort());
  window.addEventListener('blur',()=>operatorSignalController?.abort());document.addEventListener('visibilitychange',()=>{if(document.hidden)operatorSignalController?.abort();});
  function idlePhone(){
    return !opened&&!cards.size&&!pending.size&&!active&&!callBusy&&!setupPending&&!voiceArm;
  }
  // An explicit access check cannot rely on a read started before the assignment changed.
  // Invalidate its pending render and coalesce callers into the next same-context read.
  async function refreshAccess(idle=false){
    if(!fetching||idle)return refresh(idle);
    const original=generation;
    ++requestSequence;
    await fetching;
    if(current(original))return refresh();
  }
  let fetchingIdle=false;
  async function refresh(idle=false){
    if(!authorized||disposed||!context.ready||viewScopeUnavailable)return;
    if(fetching){
      if(idle||!fetchingIdle)return fetching;
      const original=generation;await fetching;
      if(current(original))return refresh();
      return;
    }
    fetchingIdle=idle;
    const g=generation,sequence=++requestSequence;
    const work=(async()=>{
      try{
        const result=await api('state',idle?{view:'idle'}:{},'GET',g);if(!current(g)||sequence!==requestSequence)return;
        const next=cleanState(result.state);
        if(next.browser_calling?.available===true&&next.browser_calling.revision<callingRevisionFloor)return;
        const greetingNumber=greetingCapture?.number_id||greetingDraft?.number_id;
        if(greetingNumber&&(!next.numbers.some(item=>Number(item.id)===greetingNumber)||Number(next.selected_number_id)!==greetingNumber)){clearGreeting();voicemailDraft=null;}
        if(deviceSession&&(!next.numbers.some(item=>Number(item.id)===deviceSession.numberId&&item.browser_enabled&&item.voice_enabled)||Number(next.selected_number_id)!==deviceSession.numberId))stopDevice(next.browser_calling?.available===true?'Phone connection changed. Checking the saved calling setting…':'Phone connection changed. Enable calls again.');
        const readinessChanged=!state||state.readiness?.ready!==next.readiness?.ready||state.readiness?.reason!==next.readiness?.reason;
        if(next.transcripts_visible===false){
          if(placeDialDraft?.preparation)delete placeDialDraft.preparation;
          if(phoneContactDraft?.schedule?.preparation)phoneContactDraft.schedule=null;
        }
        const recovered=Boolean(stateError);state=next;initialState=false;stateError='';
        if(active?.captionSession?.phase==='listening'&&(next.operator_live?.eligible!==true||next.operator_live.call_id!==active.info.public_id||active.captionSession.voiceTurn&&next.operator_live.voice_available!==true))stopRemoteCaptions(active,'Live assistance permission changed.');
        if(active?.captionSession?.participation&&(next.operator_live?.voice_available!==true||next.operator_live?.participation_state==='closed'))active.captionSession.participation.stop('Agent conversation permission changed. The human call continues.');
        if(voiceArm&&next.operator_live?.voice_available!==true){voiceArm.mixer.close();voiceArm=null;}
        if(!state.numbers.length){revoke();return;}
        if(config.global_surface&&!deviceSession&&!active&&!pending.size){
          let preferred=0;try{preferred=Number(localStorage.getItem('vp3-browser-calls-selected.'+config.owner_id));}catch(_){}
          if(preferred&&preferred!==Number(next.selected_number_id)&&next.numbers.some(n=>Number(n.id)===preferred)){
            await api('select_number',{number_id:preferred},'POST',g);if(!current(g))return;
            state.selected_number_id=preferred;next.selected_number_id=preferred;
          }
        }
        const savedCalling=next.browser_calling?.available===true;
        if(!remoteView()&&!deviceSession&&!chatWait()&&(savedCalling?Date.now()>=autoRegisterAfter:!windowOwner&&restoredGeneration!==g)&&canCall()&&registrationPreference(next.selected_number_id)){
          restoredGeneration=g;autoRegisterAfter=Date.now()+30000;
          void enableDevice().catch(()=>{});
        }
        if(!deviceSession&&!active){
          if(chatWait())say(waitingMessage);
          else if(!keepCallError||readinessChanged||recovered)say(state.readiness?.ready?(savedCalling?'Connecting browser calls automatically…':'Select a number and enable calls in this browser.'):state.readiness?.reason||'The phone connection is not ready.');
        }else if(recovered)say(active?'Phone status refreshed.':deviceSession?.phase==='registered'?'Browser ready for incoming calls.':'Connecting browser…');
        if(opened&&activeTab==='contacts'&&phoneContactDraft)await refreshPhoneContactSchedules(phoneContactDraft);
        if(!current(g)||sequence!==requestSequence)return;
        lastStateRead={g,at:Date.now(),idle};
        render();void presentOperatorSignals();
      }catch(error){
        if(!current(g)||sequence!==requestSequence)return;
        if(active?.captionSession?.voiceTurn||active?.captionSession?.participation)stopRemoteCaptions(active,'Voice permission could not be refreshed. Human control restored.');
        initialState=false;
        stateError=error.phonePublicMessage||(error.name==='AbortError'?'Phone took too long to respond. Retry to load your connections.':'Phone could not reach the server. Check your connection, then retry.');
        render();
      }
    })();
    fetching=work;updateNotice();try{await work;}finally{if(fetching===work){fetching=null;if(current(g))updateNotice();}}
  }
  // The call owner alone can mount the live canvas. Never copy speech, notes or
  // credentials into continuity snapshots, URLs or browser storage.
  const canvas=node('section','vp3-call-canvas'),canvasTools=node('div','vp3-call-tools');
  const canvasLink=button('Live call',()=>{if(canvasEntry){hideCanvas();render();panel.focus({preventScroll:true});}else showCanvas(active||pending.values().next().value);},'vp3-phone-button vp3-phone-primary');
  canvasLink.setAttribute('aria-label','Open live call canvas');
  canvas.hidden=canvasTools.hidden=canvasLink.hidden=true;
  header.append(canvasLink,closeButton);
  panel.append(canvasTools,body);body.append(canvas);
  let canvasEntry=null,canvasClock=0;
  // Keep the editor mounted across Phone polling. No browser storage or automatic writes.
  const reviewPanel=node('section','vp3-post-call');reviewPanel.hidden=true;body.append(reviewPanel);
  let review=null;
  function renderDecision(){
    const item=state?.pending_decisions?.[0],g=generation;
    const valid=()=>current(g)&&reviewAllowed()&&state?.pending_decisions?.[0]?.public_id===item?.public_id
      &&publicId(item?.public_id)&&Number(item.expires_epoch)*1000>Date.now();
    if(!valid()){decisionCard.hidden=true;decisionCard.replaceChildren();delete decisionCard.dataset.decision;return;}
    if(decisionCard.dataset.decision===item.public_id)return;
    decisionCard.dataset.decision=item.public_id;decisionCard.hidden=false;
    const deadline=new Date(Number(item.expires_epoch)*1000).toLocaleTimeString();
    decisionCard.replaceChildren(node('h3',null,'Operator paused · '+item.name),node('p',null,'Caller audio · '+text(item.speech_text).slice(0,600)),
      node('p','vp3-phone-meta','Choose by '+deadline+'. Continuing allows questions only. No payment, booking or agreement is authorized.'));
    const feedback=reviewFeedback(decisionCard);
    for(const [choice,caption] of [['discuss','Continue gathering information'],['end','End this call']]){
      decisionCard.append(button(caption,async event=>{
        if(!event.isTrusted||!valid()){feedback.textContent='This decision is no longer available.';return;}
        const controls=[...decisionCard.querySelectorAll('button')];for(const control of controls)control.disabled=true;
        try{
          const result=await api('operator_decision',{decision_id:item.public_id,choice},'POST',g);
          if(!current(g)||result.decision!==choice)return;
          feedback.textContent='Decision recorded.';say(choice==='end'?'Operator will end the call.':'Operator may ask for information only.');
          void refresh();
        }catch{feedback.textContent='This request may have expired. Checking the call…';void refresh();for(const control of controls)control.disabled=false;}
      }));
    }
    decisionCard.setAttribute('role','alert');body.scrollTop=0;
  }
  const privateChatRequired='Open Main Feed or another saved private Chat to use Operator.';
  function reviewBlocker(){
    if(!current(generation)||!opened||!context.ready||deferredContext||viewScopeUnavailable)
      return 'Wait for Chat to finish loading, then reopen Phone.';
    if(window.VP3ParticipantContinuity?.selectedContext?.()||state?.training_private===false)
      return 'Switch back to your private Chat to use Operator.';
    if(!positive(context.conversation_id))return privateChatRequired;
    if(stateError)return 'Retry the Phone connection before opening Operator.';
    if(!state||state.view==='idle')return 'Phone is loading. Try Operator again in a moment.';
    if(state.training_private!==true)return 'Reopen Phone in your private Chat to verify access.';
    if(state.review_available!==true)return 'An administrator needs to run Database Upgrade to enable Operator reviews.';
    if(remoteView())return 'Another tab or window is handling calls. Use that tab, or close it when idle and reopen Phone here.';
    return '';
  }
  function reviewAllowed(){return !reviewBlocker();}
  // Older Phone responses only carry status. Never override an explicit server denial.
  function reviewLineReady(line){
    return line?.operator_review_ready===true||(line?.operator_review_ready===undefined&&line?.status==='ready');
  }
  function reviewCall(call){
    return reviewAllowed()&&call&&publicId(call.public_id)&&!call.owner_test&&!call.connected_phone
      &&(!call.transport_kind||['browser','operator_scheduled'].includes(call.transport_kind))&&Number(call.conversation_id)===context.conversation_id
      &&/^\+[1-9]\d{7,14}$/.test(call.peer_e164)&&state.numbers.some(line=>Number(line.id)===Number(call.number_id))
      &&(!context.agent_id||Number(call.agent_id)===context.agent_id);
  }
  function postCallCurrent(draft){
    return review===draft&&current(draft.g)&&reviewAllowed()&&!active&&!pending.size
      &&(!draft.app||appAvailable()&&Number(selectedNumber()?.agent_id)===draft.agent)
      &&(draft.insights?Number(selectedNumber()?.id)===draft.line&&reviewLineReady(selectedNumber())&&selectedNumber().phone_e164===draft.number
        :draft.call?reviewCall(draft.call):Number(selectedNumber()?.id)===draft.line&&state.contacts.some(c=>Number(c.id)===draft.contact&&c.phone_e164===draft.peer));
  }
  function clearReview(){
    closeHealthView?.();
    if(!review)return;
    review=null;reviewPanel.replaceChildren();reviewPanel.hidden=true;
    panel.classList.remove('is-operator-app');updateAppButton();updateNotice();
    panel.classList.remove('is-live-canvas');title.textContent='Phone';tabs.hidden=false;selectTab(activeTab);body.scrollTop=0;
  }
  function displayReview(){
    if(!review)return;
    if(!postCallCurrent(review)){clearReview();return;}
    for(const section of Object.values(sections))section.hidden=true;
    appButton.hidden=appHelp.hidden=true;panel.classList.toggle('is-operator-app',!!review.app);if(review.app)updateNotice();
    panel.classList.add('is-live-canvas');title.textContent=review.app?'Operator':review.insights?'Operator insights':review.call?'Post-Call Canvas':'Before the call';
    tabs.hidden=canvasLink.hidden=true;reviewPanel.hidden=false;
    const report=review.call&&state.calls.find(c=>c.public_id===review.call.public_id)?.saved_report;
    if(review.report&&typeof report==='string'&&report.trim()){
      review.report.textContent=report.slice(0,3000);review.reportButton.hidden=false;
    }
  }
  function reviewField(host,name,value='',type='textarea',max=190,choices=[]){
    const label=node('label','vp3-phone-field',name);
    const field=node(type==='textarea'||type==='select'?type:'input');
    if(type==='select')for(const [key,caption] of choices)field.add(new Option(caption,key));
    else if(type==='textarea')field.rows=max>=2000?5:3;else field.type=type;
    field.setAttribute('aria-label',name);field.autocomplete='off';field.value=value;
    if(type!=='select')field.maxLength=max;
    label.append(field);host.append(label);return field;
  }
  function reviewHeading(host,label){
    const box=node('section','vp3-call-sheet');box.append(node('h3',null,label));host.append(box);return box;
  }
  function reviewFeedback(host){
    const message=node('p','vp3-phone-meta');message.setAttribute('role','status');host.append(message);return message;
  }
  function reviewMutation(draft,host,label,mode,values,done,primary=false){
    const control=button(label,async event=>{
      if(!event.isTrusted||!postCallCurrent(draft)||draft.busy)return;
      const input=values();if(!input)return;
      const fields=[...host.querySelectorAll('input,select,textarea,button')].filter(el=>!el.disabled);
      draft.busy=true;feedback.textContent='Saving…';for(const field of fields)field.disabled=true;
      try{
        const result=await api('operator_review',{...draft.target,mode,binding:draft.data.binding,...input},'POST',draft.g);
        if(postCallCurrent(draft))feedback.textContent=done(result);
      }catch(error){if(postCallCurrent(draft))feedback.textContent=error.phonePublicMessage||'Could not confirm this action. Retry to check it.';}
      finally{draft.busy=false;for(const field of fields)field.disabled=false;}
    },'vp3-phone-button'+(primary?' vp3-phone-primary':''));
    host.append(control);const feedback=reviewFeedback(host);return control;
  }
  function stagePrivatePrompt(prompt,feedback){
    const chat=window.STONEFELLOW_CHAT_CONTINUITY,scope=chat?.phoneCameraScope?.();
    if(windowOwner||!scope||Number(scope.owner)!==Number(config.owner_id)||Number(scope.agent)!==context.agent_id
      ||Number(scope.conversation)!==context.conversation_id||chat.stageSpecialistPrompt?.(prompt,context.conversation_id)!==true){
      feedback.textContent='Open the original private Chat with an empty draft and try again.';return false;
    }
    close();document.getElementById('chatInput')?.focus();return true;
  }
  function reviewBriefing(draft,host){
    const data=draft.data,box=reviewHeading(host,'Talking points');
    const add=(label,value)=>{if(value){const p=node('p','vp3-review-copy',value);box.append(node('strong',null,label),p);}};
    const prior=state.calls.filter(c=>reviewCall(c)&&Number(c.number_id)===draft.line&&c.peer_e164===draft.peer&&c.public_id!==draft.call?.public_id).slice(0,3);
    for(const item of prior)add(displayTime(item.created_at),[displayState(item.direction),displayState(item.state),item.saved_report?.slice(0,600)].filter(Boolean).join(' · '));
    for(const item of data.history||[]){
      add('Reviewed · '+new Date(Number(item.created_epoch)*1000).toLocaleDateString(),item.summary);
      add('Check progress on',item.next_step);
    }
    for(const task of data.tasks||[])add('Open task',task);
    for(const event of data.appointments||[])add('Calendar · '+displayTime(event.start_at_utc.replace(' ','T')+'Z'),event.title);
    for(const header of data.mail||[])add('Gmail · '+new Date(Number(header.received_ms)).toLocaleDateString(),header.subject||'No subject');
    if(!data.agenda?.number_id||Number(data.agenda.number_id)===draft.line){
      add('Bring up',data.agenda?.topics);add('Questions to ask',data.agenda?.questions);
    }
    for(const item of data.schedules?.items?.slice(0,3)||[])if(item.next_label)add('Scheduled · '+item.next_label,item.objectives||'Call');
    if(box.childElementCount===1)add('Start here','Confirm the purpose of the call, who will follow up and when.');
    if(data.contact?.email&&!windowOwner){
      const feedback=reviewFeedback(box);
      box.append(button('Prepare Gmail lookup',event=>{
        if(event.isTrusted&&postCallCurrent(draft))stagePrivatePrompt('Find recent mail from the exact address '+JSON.stringify(data.contact.email)+' in my connected Gmail. Summarize open questions privately. Do not send anything.',feedback);
      }),node('p','vp3-phone-meta','Opens an unsent request in Agent Chat. Save any edits before leaving.'));
    }
  }
  const goalResults=[['unknown','Not assessed'],['achieved','Achieved'],['partial','Partly achieved'],['missed','Missed']];
  function learningTotal(data){
    const t=data.totals;
    return [t.achieved+' achieved',t.partial+' partial',t.missed+' missed',t.unknown+' not assessed'].join(' · ');
  }
  function learningEvidence(s){
    return s.uses?s.uses+(s.uses===1?' use':' uses')+' · '+(s.rated?'All objectives achieved on '+s.wins+' of '+s.rated+' fully assessed calls':'No fully assessed calls yet'):'No reported uses yet';
  }
  function suggestedStrategy(data){
    return data?.strategies?.find(item=>item.version===data.suggested_version);
  }
  function activeImprovement(trial){
    return ['trying','kept'].includes(trial?.state)&&trial.goal&&trial.instruction?trial.goal+'\n'+trial.instruction:'';
  }
  function improvementComparison(host,label,counts){
    const block=node('div','vp3-improvement-result'),rate=counts.rated?Math.round(100*counts.achieved/counts.rated):0;
    const heading=node('div');
    heading.append(node('strong',null,label),node('span',null,counts.rated?counts.achieved+' of '+counts.rated+' achieved':'No results yet'));
    const track=node('div','vp3-improvement-track'),fill=node('span');
    fill.style.width=rate+'%';track.setAttribute('aria-hidden','true');track.append(fill);
    block.append(heading,track);
    if(counts.rated)block.append(node('p','vp3-phone-meta',counts.partial+' partial · '+counts.missed+' missed'));
    host.append(block);
  }
  function improvementPanel(draft,host,update){
    let rendered='';
    const card=node('div','vp3-learning-stack'),status=reviewFeedback(host);status.tabIndex=-1;
    host.append(card);
    return (notice='')=>{
      const t=draft.data.learning.improvement;
      if(rendered===t?.token&&!notice)return;
      rendered=t?.token;card.replaceChildren();status.textContent=notice;
      host.hidden=!notice&&(!t||t.state==='idle'&&!t.has_hidden);
      if(!t||host.hidden)return;
      const titles={idle:'Call improvements',proposed:'Suggested improvement',trying:'Trial in progress',review:'Review trial results',kept:'Saved for future briefings',paused:'Trial paused'};
      const box=reviewHeading(card,titles[t.state]);box.classList.add('vp3-improvement');
      const decide=(label,decision,done,values=()=>({}),primary=false)=>{
        reviewMutation(draft,box,label,'improvement',()=>{
          const input=values();if(input)return {decision,token:t.token,...input};
        },({learning})=>{update(learning,done);status.focus({preventScroll:true});return '';},primary);
      };
      if(t.round>1)box.append(node('strong','vp3-phone-meta','Trial '+t.round+' · Same original comparison group'));
      if(t.goal)box.append(node('strong','vp3-improvement-goal',t.goal));
      if(t.state==='proposed'){
        const explanation={partial:'This objective keeps getting partly resolved. Try closing the remaining gap before ending the call.',
          missed:'This objective has been left open more than once. Try moving it earlier in the conversation.',
          repeated_feedback:'You suggested the same change on at least two calls that left this objective open.'};
        box.append(node('p','vp3-review-copy',explanation[t.reason]));
        improvementComparison(box,'Recent calls',t.before);
        const instruction=reviewField(box,'Change to try',t.instruction,'textarea',500);
        box.append(node('p','vp3-phone-meta','Edit the wording before approval. This affects private briefings for this contact, line and Chat. Adding it to a scheduled call is separate.'));
        decide('Try on 3 calls','start','Trial started. Confirm use when you review each later call.',()=>({instruction:instruction.value}),true);
        decide('Dismiss suggestion','skip','Dismissed for this evidence. New results may suggest another change.');
      }else if(t.state==='idle'){
        box.append(node('p','vp3-phone-meta','No change is active for this contact.'));
      }else{
        if(t.state==='paused'){
          box.append(node('p','vp3-review-copy','The original calls no longer support this trial. Guidance is paused. Review the earlier results or remove the trial.'));
        }else{
          box.append(node('p','vp3-review-copy',t.instruction));
          improvementComparison(box,'Before',t.before);improvementComparison(box,'With change',t.after);
          if(t.state==='trying'){
            box.append(node('strong',null,t.after.rated+' of 3 uses assessed'),
              node('p','vp3-phone-meta','Check “I used this change” in the feedback for each later call and assess this same objective. Other calls stay out of the comparison.'));
          }else{
            const points=Math.abs(t.delta),difference=t.delta===0?'No change in the achievement rate':points+' percentage point'+(points===1?'':'s')+(t.delta>0?' higher':' lower');
            box.append(node('strong','vp3-learning-total',difference),
              node('p','vp3-phone-meta','Three uses are an early signal. Other factors may explain the difference.'));
            if(t.state==='review'){
              box.append(node('p','vp3-review-copy','The trial has ended. Choose whether to keep this change in private briefings.'));
              if(t.revision_idea){
                box.append(node('p','vp3-phone-meta','The achievement rate did not improve. Try a different approach on three new calls using the same original comparison group.'));
                const revised=reviewField(box,'Revised approach',t.revision_idea,'textarea',500);
                decide('Try revised approach','revise','New trial started. Earlier uses stay out of this round.',()=>({instruction:revised.value}),true);
              }
              decide('Keep in briefings','keep','Change kept. You can remove it here at any time.',undefined,t.delta>0);
            }else box.append(node('p','vp3-phone-meta','This change stays in private briefings until you remove it. Changes to the results can reopen the decision.'));
          }
        }
        decide(t.state==='kept'?'Remove from briefings':'Stop and remove trial','stop','Change removed. Your original preferences and feedback are unchanged.',()=>{
          if(window.confirm('Remove this change and its comparison? Call feedback and copies already added to plans will remain.'))return {};
        });
      }
      if(t.has_hidden&&['idle','proposed'].includes(t.state))decide('Restore dismissed suggestions','restore','Suggestions will use the latest evidence.');
      if(t.state!=='idle'){
        const details=node('details');
        details.append(node('summary',null,'How Operator compares calls'),node('p','vp3-phone-meta','Operator checks the latest 30 calls with saved feedback. It looks at up to five assessed results per objective. The latest must still be open, with at least two unresolved results making up half or more. Only later calls where you confirm use and assess that objective count toward the trial. Partial results count as unresolved. Unassessed goals are excluded.'));
        box.append(details);
      }
    };
  }
  function learningPriorities(data,add){
    const active=activeImprovement(data?.improvement);
    if(active)add(data.improvement.state==='trying'?'Approved trial':'Approved guidance',active);
    if(!data?.calls)return;
    const date=epoch=>new Date(Number(epoch)*1000).toLocaleDateString();
    for(const goal of data.open.slice(0,3))add('Revisit · '+displayState(goal.status)+' · '+date(goal.created_epoch),goal.text);
    if(data.latest.change)add('Try next time',data.latest.change);
    if(data.latest.worked)add('What worked last time',data.latest.worked);
    const pick=suggestedStrategy(data);
    if(pick)add('Consider '+pick.title,pick.approach+'\n'+learningEvidence(pick));
  }
  function guidancePanel(draft,host,update){
    const area=node('div','vp3-learning-stack'),status=reviewFeedback(area),content=node('div','vp3-learning-stack');
    status.tabIndex=-1;area.append(content);host.prepend(area);
    const kinds=[['scheduled','Scheduled calls'],['automatic','Automatic check-ins'],['both','Both call types']];
    const label=kind=>kinds.find(item=>item[0]===kind)?.[1]||'Agent calls';
    let shown='';
    return (notice='')=>{
      const g=draft.data.learning.guidance;
      if(!g){area.hidden=true;return;}
      const signature=JSON.stringify([g.state,g.revision,g.remaining,g.methods,g.stats]);
      if(!notice&&shown===signature)return;
      shown=signature;content.replaceChildren();area.hidden=false;
      status.textContent=notice;
      const box=reviewHeading(content,'Agent call guidance');box.classList.add('vp3-agent-guidance');
      const method=g.methods.find(m=>m.key===g.method_key);
      const save=(decision,values)=>reviewMutation(draft,box,decision==='stop'?'Stop guidance':'Approve guidance','guidance',()=>{
        const data=values();if(data)return {decision,revision:g.revision,...data};
      },({learning})=>{
        update(learning,'',decision==='stop'?'Guidance stopped. Your call schedule is unchanged.':'Guidance approved. No new call was scheduled.');
        status.focus({preventScroll:true});return '';
      },decision==='approve');
      if(g.state!=='off'){
        const text=g.state==='changed'?'Approach unavailable':g.state==='spent'?'Limit reached':g.remaining+' of '+g.call_limit+' remaining';
        box.append(node('strong','vp3-learning-total',label(g.call_kind)+' · '+text));
        if(method)box.append(node('strong',null,method.title),node('p','vp3-review-copy',method.approach));
        if(g.pause_phrase)box.append(node('p',null,'Pause when the caller says “'+g.pause_phrase+'”.'));
        if(g.state!=='active')box.append(node('p',null,'Stop this approval to choose another approach or renew the limit.'));
        box.append(node('p','vp3-phone-meta','Stopping ends a guided conversation at the next reply or decision check. Future calls keep their original plans.'));
        save('stop',()=>({}));
      }else if(g.methods.length){
        box.append(node('p',null,'Off · Use an approved approach when Operator speaks with this contact.'));
        const methodField=reviewField(box,'Approach for Agent calls','','select',0,[['','Choose an approach'],...g.methods.map(m=>[m.key,m.title])]);
        const preview=node('div','vp3-learning-entry'),words=node('p','vp3-review-copy');
        preview.append(node('strong',null,'What the Agent will use'),words);box.append(preview);
        const kind=reviewField(preview,'Apply to','scheduled','select',0,kinds);
        const limit=reviewField(preview,'Use for','1','select',0,[['1','Next conversation'],['3','Next 3 conversations']]);
        const phrase=reviewField(preview,'Pause if the caller says (optional)','','text',80);
        phrase.placeholder='For example, delivery fee';
        preview.append(node('p','vp3-phone-meta','A matching phrase in the caller’s transcript pauses the call for your decision. You have up to 40 seconds. Without a response the call ends. Speech recognition can miss a phrase.'),
          node('p','vp3-phone-meta','Only for this contact, line and Chat. The Agent may use these words in its replies. Each conversation counts from the caller’s first substantive response after consent. Calling permissions, limits and schedules stay the same.'));
        const approve=save('approve',()=>{
          if(!methodField.value||!g.methods.some(m=>m.key===methodField.value))return;
          return {method_key:methodField.value,call_kind:kind.value,call_limit:Number(limit.value),pause_phrase:phrase.value.trim()};
        });
        const select=()=>{
          const m=g.methods.find(x=>x.key===methodField.value);
          approve.hidden=preview.hidden=!m;words.textContent=m?.approach||'';
        };
        methodField.addEventListener('change',select);select();
      }else{
        box.append(node('p','vp3-phone-meta','Off · Save a strategy or approve a trial to choose how Operator asks questions on future calls.'));
      }
      for(const [kind,s] of Object.entries(g.stats||{})){
        const result=node('div','vp3-learning-entry');
        result.append(node('strong',null,label(kind)+' · '+s.calls+' reviewed'),
          node('p',null,(s.assessed?s.achieved+' of '+s.assessed+' assessed objectives achieved':'No assessed objectives')+' · '+s.pauses+(s.pauses===1?' pause':' pauses')));
        box.append(result);
      }
      if(Object.keys(g.stats||{}).length)box.append(node('p','vp3-phone-meta','Across all approaches in your last 30 reviews with feedback. Only calls with a guided reply count.'));
    };
  }
  function reviewLearning(draft,left,right){
    const info=()=>draft.data.learning;
    if(!info())return;
    if(!info().available){
      left.append(node('p','vp3-phone-meta','Call learning needs one saved contact with a unique matching number.'));
      return;
    }
    const feedbackArea=node('div','vp3-learning-stack'),insights=node('div','vp3-learning-stack');
    const trialArea=node('div','vp3-learning-stack');left.append(trialArea,feedbackArea,insights);
    const showTrial=improvementPanel(draft,trialArea,update);showTrial();
    let refreshTrial=()=>{};
    let refreshUsed=()=>{},refreshStrategies=()=>{};
    function showInsights(){
      const data=info();insights.replaceChildren();
      if(!data.calls&&!activeImprovement(data.improvement))return;
      const box=reviewHeading(insights,'Next call with '+(draft.data.contact?.name||draft.peer));
      box.append(node('p','vp3-phone-meta','Based on '+data.calls+' reviewed '+(data.calls===1?'call':'calls')+' · Latest 30 with feedback'),
        node('strong','vp3-learning-total',learningTotal(data)));
      learningPriorities(data,(label,value)=>{
        const item=node('div','vp3-learning-entry');
        item.append(node('strong',null,label),node('p','vp3-review-copy',value));box.append(item);
      });
      const stats=data.coaching;
      if(stats&&(stats.used||stats.dismissed)){
        const outcomes=node('div','vp3-learning-entry');
        outcomes.append(node('strong',null,'Private coaching results'),
          node('p',null,stats.used+' used · '+stats.dismissed+' dismissed'),
          node('p',null,stats.rated?stats.helped+' of '+stats.rated+' rated helpful':'No helpfulness ratings yet'),
          node('p',null,stats.assessed?stats.achieved+' of '+stats.assessed+' assessed objectives achieved':'No assessed objectives yet'),
          node('p','vp3-phone-meta','Only suggestions you reviewed count. Two suggestions for one objective on the same call share one outcome.'));
        box.append(outcomes);
      }
      if(data.open.length>3){
        const more=node('details');more.append(node('summary',null,'More open objectives ('+(data.open.length-3)+')'));
        for(const goal of data.open.slice(3))more.append(node('p','vp3-review-copy',goal.text));box.append(more);
      }
      box.append(node('p','vp3-phone-meta','The latest assessed result for each matching objective determines what stays open. Suggestions are private until you add them to a plan.'));
    }
    const showGuidance=guidancePanel(draft,right,update);showGuidance();
    const guidanceReceipt=node('div','vp3-learning-stack');feedbackArea.before(guidanceReceipt);
    function receipt(){
      const r=info().guidance?.receipt;
      guidanceReceipt.replaceChildren();
      if(!r)return;
      const panel=reviewHeading(guidanceReceipt,r.kind==='scheduled'?'Scheduled call guidance':'Automatic check-in guidance');
      panel.append(node('strong',null,r.title),
        node('p',null,r.replies+' guided '+(r.replies===1?'reply':'replies')+' · '+r.pauses+' '+(r.pauses===1?'pause':'pauses')),
        node('p','vp3-phone-meta',r.replies?'Confirm what the Agent actually used and assess the outcome in call feedback. No result was assumed.':'No guided reply was prepared. This call is excluded from guidance results.'));
    }
    receipt();
    function update(learning,notice,approval){
      if(!approval&&info().guidance?.state==='active'&&learning.guidance?.state==='off')approval='The approved approach changed. Agent call guidance is off.';
      draft.data.learning=learning;showGuidance(approval);receipt();showInsights();refreshUsed();refreshStrategies();showTrial(notice);refreshTrial();
    }
    const library=reviewHeading(right,'Call strategies');
    library.append(node('p','vp3-phone-meta','For this contact, line and Chat. Saving a strategy never assigns a call. Editing it starts a new results history.'));
    const selector=reviewField(library,'Saved strategy','','select'),evidence=node('p','vp3-phone-meta');library.append(evidence);
    const title=reviewField(library,'Strategy name','','text',80),approach=reviewField(library,'Approach','','textarea',500);
    title.placeholder='Two options';approach.placeholder='Offer two dates and confirm the best one.';
    let editing=null;
    function selectStrategy(item){
      editing=item||null;selector.value=item?.strategy_id||'';title.value=item?.title||'';approach.value=item?.approach||'';
      remove.hidden=!item;evidence.textContent=item?learningEvidence(item):'';
    }
    selector.addEventListener('change',()=>selectStrategy(info().strategies.find(x=>x.strategy_id===selector.value)));
    const strategyKey=()=>({strategy_id:editing?.strategy_id||'',revision:editing?.revision||0});
    reviewMutation(draft,library,'Save strategy','strategy',()=>({...strategyKey(),title:title.value,approach:approach.value}),({learning})=>{
      update(learning);selectStrategy(learning.strategies.find(s=>s.title===title.value.trim()));return 'Strategy saved for this contact.';
    });
    const remove=reviewMutation(draft,library,'Delete strategy','remove_strategy',()=>{
      if(editing&&window.confirm('Delete this strategy? Copies already added to call plans stay in those plans.'))return strategyKey();
    },({learning})=>{update(learning);selectStrategy(null);return 'Strategy deleted.';});
    refreshStrategies=()=>{
      selector.replaceChildren(new Option('New strategy',''));
      for(const item of info().strategies)selector.add(new Option(item.title,item.strategy_id));
      selector.value=editing?.strategy_id||'';
      if(editing){
        const current=info().strategies.find(s=>s.version===editing.version);
        evidence.textContent=current?learningEvidence(current):'Strategy changed on another device. Reopen this review.';
      }
    };
    refreshStrategies();selectStrategy(null);showInsights();
    if(!draft.call)return;
    function editor(){
      feedbackArea.replaceChildren();
      const box=reviewHeading(feedbackArea,'Call objectives and feedback');
      if(!info().eligible){
        const message=reviewFeedback(box);
        message.textContent='Feedback is available once the carrier confirms a completed call.';
        const retry=button('Check call result',async event=>{
          if(!event.isTrusted||!postCallCurrent(draft)||draft.busy)return;
          draft.busy=true;retry.disabled=true;
          try{
            const fresh=await api('operator_review',{...draft.target,mode:'load'},'POST',draft.g);
            if(!postCallCurrent(draft))return;
            if(fresh.binding!==draft.data.binding||!fresh.learning?.available)message.textContent='Contact changed. Reopen this call.';
            else if(fresh.learning.eligible){update(fresh.learning);editor();}
            else message.textContent='No completed call yet. You can still save a review.';
          }catch{message.textContent='Could not verify the completed call. Try again.';}
          finally{draft.busy=false;retry.disabled=false;}
        });box.append(retry);return;
      }
      const lesson=info().lesson,rows=node('div','vp3-learning-stack'),fields=[];
      box.append(node('p','vp3-phone-meta','Confirm results yourself. Only saved feedback informs future briefings. Your private notes stay separate.'),rows);
      const add=button('Add objective',()=>addGoal('', 'unknown',true));
      let counter=0;
      function addGoal(text='',status='unknown',focus=false){
        if(fields.length>=12)return;
        const row=node('div','vp3-learning-entry'),index=++counter;
        const field=reviewField(row,'Objective '+index,text,'text',700);
        const result=reviewField(row,'Result '+index,status,'select',0,goalResults);
        const entry={field,result};fields.push(entry);
        row.append(button('Remove objective '+index,()=>{row.remove();fields.splice(fields.indexOf(entry),1);add.hidden=false;}));
        rows.append(row);add.hidden=fields.length>=12;if(focus)field.focus();
      }
      for(const goal of lesson.goals)addGoal(goal.text,goal.status);
      const carried=!lesson.revision?draft.coaching:null;
      if(carried){
        for(const g of carried.goals)addGoal(g.text,g.status);
        box.prepend(node('p','vp3-phone-meta','Draft from live coaching. Check your marks and confirm any suggestions you used. Nothing is saved until you save feedback.'));
      }else if(!lesson.saved)for(const text of info().suggestions||[])addGoal(text);
      if(!fields.length)addGoal();
      box.append(add);
      if(info().open.length){
        const picker=reviewField(box,'Carry forward an open objective','','select',0,[['','Choose an objective'],...info().open.map((x,i)=>[String(i),x.text])]);
        picker.addEventListener('change',()=>{
          if(!picker.value)return;
          const text=picker.selectedOptions[0].textContent;picker.value='';
          const existing=fields.find(r=>r.field.value.trim()===text)||fields.find(r=>!r.field.value.trim());
          if(existing){existing.field.value=text;existing.result.focus();}else if(fields.length<12)addGoal(text,'unknown',true);
          else message.textContent='Remove an objective to make room.';
        });
      }
      const jump=button('Review improvement',()=>{
        const heading=trialArea.querySelector('h3');
        if(heading){heading.tabIndex=-1;heading.focus();heading.scrollIntoView?.({block:'center'});}
      });
      const trialField=node('div','vp3-trial-use');box.append(trialField);
      let trialCheck=null,shownVersion='';
      refreshTrial=()=>{
        const t=info().improvement;
        const checked=trialCheck?.checked,previous=shownVersion;
        trialField.replaceChildren();trialCheck=null;shownVersion='';
        jump.hidden=!['proposed','review'].includes(t?.state);
        jump.textContent=t?.state==='review'?'See trial results':'Review suggested improvement';
        if(!t?.goal||!t.can_use&&!t.confirmed){trialField.hidden=true;return;}
        trialField.hidden=false;shownVersion=t.version;
        const label=node('label','vp3-phone-check'),control=node('input');control.type='checkbox';
        trialCheck=control;control.checked=previous===t.version?checked:t.confirmed;
        label.append(control,node('span',null,info().guidance?.receipt?.version===t.version&&info().guidance.receipt.replies?'The Agent used this change':'I used this change'));
        trialField.append(node('strong',null,t.goal),node('p','vp3-review-copy',t.instruction),label);
        control.addEventListener('change',()=>{
          if(!control.checked)return;
          const key=text=>text.trim().toLowerCase().replace(/[?？\s]+$/gu,'').replace(/\s+/gu,' ');
          const existing=fields.find(r=>key(r.field.value)===key(t.goal))||fields.find(r=>!r.field.value.trim()&&r.result.value==='unknown');
          if(existing){if(!existing.field.value.trim())existing.field.value=t.goal;existing.result.focus();}
          else if(fields.length<12){addGoal(t.goal);fields.at(-1).result.focus();}
          else{control.checked=false;message.textContent='Remove an objective to make room for the trial.';}
        });
      };
      refreshTrial();
      const grades=[];
      for(const receipt of carried?.receipts||lesson.coaching||[]){
        const label=carried?carried.goals.find(g=>g.key===receipt.goal)?.text:receipt.label;
        if(!label)continue;
        const row=node('div','vp3-learning-entry');
        row.append(node('strong',null,label));
        const grade=reviewField(row,'Suggestion '+(grades.length+1)+' · segment '+receipt.seq,receipt.rating,'select',0,
          [['','Leave out'],['used','Used · no rating'],['helped','Used · helpful'],['unhelpful','Used · not helpful'],['dismissed','Dismissed']]);
        box.append(row);grades.push({receipt,grade,label});
      }
      if(grades.length)box.append(node('p','vp3-phone-meta','These ratings are separate from trial and strategy use. Confirm those separately if applicable.'));
      const worked=reviewField(box,'What worked',lesson.worked,'textarea',500);
      const change=reviewField(box,'What to try next',lesson.change,'textarea',500);
      const used=reviewField(box,'Strategy used on this call','','select');
      refreshUsed=()=>{
        const value=used.options.length?used.value:lesson.used;
        used.replaceChildren(new Option('None reported',''));
        for(const s of info().strategies)used.add(new Option(s.title,s.version));
        if(value&&!info().strategies.some(s=>s.version===value)&&value===lesson.used)used.add(new Option('Previous version',value));
        used.value=value;if(used.selectedIndex<0)used.value='';
      };
      refreshUsed();
      const guided=info().guidance?.receipt;
      if(guided?.replies&&info().strategies.some(item=>item.version===guided.version)){
        box.append(button('Confirm Agent used this strategy',()=>{
          if(!info().strategies.some(item=>item.version===guided.version)){message.textContent='This strategy changed. Review the current version first.';return;}
          used.value=guided.version;used.focus();message.textContent='Save call feedback to confirm use.';
        }));
      }
      box.append(button('Draft strategy from feedback',()=>{
        const text=[worked.value.trim(),change.value.trim()].filter(Boolean).join('\n');
        if(!text){message.textContent='Add what worked or what to try next first.';worked.focus();return;}
        if(text.length>500){message.textContent='Shorten the combined feedback to 500 characters first.';return;}
        if((title.value||approach.value)&&!window.confirm('Replace the current strategy draft?'))return;
        selectStrategy(null);approach.value=text;title.focus();
      }));
      const message=reviewFeedback(box);
      reviewMutation(draft,box,'Save call feedback','learn',()=>{
        const goals=[];
        for(const {field,result} of fields){
          if(!field.value.trim()&&result.value==='unknown')continue;
          if(!field.value.trim()){message.textContent='Add the objective you assessed.';field.focus();return;}
          goals.push({text:field.value.trim(),status:result.value});
        }
        const coaching=[];
        const normal=t=>t.trim().toLowerCase().replace(/[?？\s]+$/gu,'').replace(/\s+/gu,' ');
        for(const {receipt,grade,label} of grades){
          if(!grade.value)continue;
          if(!goals.some(g=>normal(g.text)===normal(label))){
            message.textContent='Keep the original objective for this rating or choose Leave out.';grade.focus();return;
          }
          coaching.push({seq:receipt.seq,goal:receipt.goal,proof:receipt.proof,rating:grade.value});
        }
        message.textContent='';return {revision:lesson.revision,goals,...(grades.length?{coaching}:{}),worked:worked.value,change:change.value,used:used.value,
          ...(trialCheck?{improvement_used:trialCheck.checked?shownVersion:''}:{})};
      },({learning})=>{
        draft.coaching=null;
        Object.assign(lesson,learning.lesson);update(learning);forget.hidden=false;
        if(grades.some(g=>!g.grade.value))editor();
        return 'Feedback saved. Your next briefing is updated.';
      },true);
      box.append(jump);
      const forget=reviewMutation(draft,box,'Forget call feedback','forget',()=>{
        if(window.confirm('Erase feedback for this call? Your review and saved strategies stay separate.'))return {revision:lesson.revision};
      },({learning})=>{
        draft.coaching=null;update(learning);editor();feedbackArea.querySelector('input')?.focus();
        const status=reviewFeedback(feedbackArea);status.textContent='Feedback erased for this call.';return '';
      });
      forget.hidden=!lesson.saved;
    }
    editor();
  }
  function reviewCoaching(draft,host){
    const box=reviewHeading(host,'How should Operator help next time?'),pref=draft.data.preference;
    const style=reviewField(box,'Speaking style',pref.style,'select',0,[['default','Default'],['concise','Concise'],['warm','Warm'],['formal','Formal']]);
    const guidance=reviewField(box,'Recurring instructions',pref.guidance,'textarea',600);
    guidance.placeholder='Ask for delivery dates. Prefer morning calls.';
    box.append(node('p','vp3-phone-meta','For this contact, line and Chat. Review these suggestions before applying them to a scheduled call. Calling permissions and hours stay separate.'));
    const commit=({preference})=>{
      Object.assign(pref,preference);style.value=pref.style;guidance.value=pref.guidance;
      return !pref.guidance&&pref.style==='default'?'Preferences cleared.':'Saved for this contact.';
    };
    reviewMutation(draft,box,'Remember preferences','preference',()=>({revision:pref.revision,style:style.value,guidance:guidance.value}),commit);
    reviewMutation(draft,box,'Forget preferences','preference',()=>({revision:pref.revision,style:'default',guidance:''}),commit);
  }
  function reviewEditor(draft,host){
    const data=draft.data.review,box=reviewHeading(host,'What happened?');
    const reason=draft.data.scheduled_reason;
    if(reason)box.append(node('strong',null,reason==='owner_review_required'?'Owner decision still needed':displayState(reason)));
    draft.report=node('p','vp3-review-copy','A saved Operator report will appear here when available.');
    draft.reportButton=button('Use report as summary',()=>{if(postCallCurrent(draft)&&!summary.value.trim())summary.value=draft.report.textContent;sync();});
    draft.reportButton.hidden=true;box.append(draft.report,draft.reportButton);
    const summary=reviewField(box,'Call summary',data.summary,'textarea',3000);
    const sync=()=>{draft.reportButton.disabled=Boolean(summary.value.trim());};summary.addEventListener('input',sync);sync();
    const outcome=reviewField(box,'Outcome',data.outcome,'select',0,[['unreviewed','Choose an outcome'],['resolved','Resolved'],['follow_up','Needs follow-up'],['unanswered','No answer']]);
    const next=reviewField(box,'Commitments and open questions',data.next_step,'textarea',1000);
    const notes=reviewField(box,'Private notes',[data.notes,draft.notes].filter(Boolean).join('\n'),'textarea',4000);
    draft.notes='';draft.next=next;
    box.append(node('p','vp3-phone-meta','Private notes stay out of briefings and drafts. Closing this view discards unsaved edits. Clear fields and save to remove saved text.'));
    reviewMutation(draft,box,'Save review','save',()=>({revision:data.revision,summary:summary.value,notes:notes.value,outcome:outcome.value,next_step:next.value}),result=>{
      Object.assign(data,result.review);return 'Review saved. Reopen it in Recent calls.';
    },true);
    box.append(button('Discard edits',()=>{summary.value=data.summary;notes.value=data.notes;outcome.value=data.outcome;next.value=data.next_step;sync();}));
  }
  function reviewFollowUp(draft,host){
    const box=reviewHeading(host,'Follow up'),schedule=newContactSchedule();
    const title=reviewField(box,'Follow-up title','','text',190);
    box.append(button('Use first commitment',()=>{title.value=draft.next.value.trim().split('\n')[0].slice(0,190);title.focus();}));
    const when=reviewField(box,'When · '+schedule.timezone,'','datetime-local');
    const length=reviewField(box,'Appointment length','30','select',0,[15,30,45,60,90,120].map(m=>[String(m),m+' minutes']));
    const feedback=reviewFeedback(box);
    for(const [mode,name] of [['task','Create task'],['reminder','Set Chat reminder'],['appointment','Add to Calendar']]){
      reviewMutation(draft,box,name,mode,()=>{
        if(!title.value.trim()){feedback.textContent='Add a title first.';title.focus();return;}
        if(mode!=='task'&&!when.value){feedback.textContent='Choose a date and time.';when.focus();return;}
        feedback.textContent='';return {title:title.value.trim(),start_local:when.value,timezone:schedule.timezone,duration:Number(length.value)};
      },({receipt})=>(receipt.repeat?'Already saved':'Saved')+' · '+displayState(receipt.kind)+' #'+receipt.id);
    }
    if(!windowOwner){
      box.append(node('p','vp3-phone-meta','Save your review before leaving. Agent Chat opens an unsent draft using only the title and contact.'));
      for(const [label,instruction] of [['Draft email','Draft a follow-up email'],['Draft message','Draft a short follow-up message'],['Research question','Research this question with sources']]){
        box.append(button(label,event=>{
          if(!event.isTrusted||!postCallCurrent(draft))return;
          if(!title.value.trim()){feedback.textContent='Enter a title or question first.';title.focus();return;}
          const to=label==='Research question'?'':' for '+JSON.stringify(draft.data.contact?.name||draft.peer);
          stagePrivatePrompt(instruction+to+'. Do not send anything. Topic is '+JSON.stringify(title.value.trim()),feedback);
        }));
      }
    }
  }
  // Reuse the private review surface so Agent Chat, Phone and the app share
  // one audio session, permission checks and the existing interruption path.
  function appBlocker(){
    if(active||pending.size||callBusy||setupPending||canvasEntry)return 'Finish the current call before opening Operator.';
    if(windowOwner)return 'Open Operator from Phone in your private Chat.';
    if(!window.VP3SpecialistAppV1)return 'Operator could not load. Reload this page to get the latest app files.';
    const reason=reviewBlocker();
    if(reason)return reason;
    const line=selectedNumber();
    if(!positive(line?.agent_id))return 'Select an assigned phone number in Connections.';
    if(!reviewLineReady(line))return 'This line is not ready for Operator. Choose another number in Connections or ask an administrator to check voice setup.';
    return '';
  }
  function appAvailable(){return !appBlocker();}
  function updateAppButton(){
    appButton.hidden=!!review||!!canvasEntry||windowOwner||state?.training_private===false
      ||!!window.VP3ParticipantContinuity?.selectedContext?.();
    if(appHelp.hidden)return;
    const reason=appButton.hidden?'':appBlocker();
    if(!reason){appHelp.hidden=true;return;}
    if(appHelp.dataset.reason===reason)return;
    appHelp.dataset.reason=reason;
    appHelp.replaceChildren(node('span',null,reason));
    if(reason===privateChatRequired){
      const link=node('a',null,'Open Main Feed');
      link.href=new URL('chat.php',new URL(config.urlbase||'/',location.origin)).href;
      appHelp.append(link);
    }
  }
  async function launchOperator(){
    const g=generation;
    if(!state||state.view==='idle')await refresh();
    if(!current(g)||!opened||review||canvasEntry)return;
    if(!appAvailable()){appHelp.hidden=false;updateAppButton();return;}
    return showOperator();
  }
  async function openOperator(source=document.activeElement){
    open(source);
    const g=generation;
    if(!opened)return;
    await refresh();
    if(!current(g)||!opened||review||canvasEntry||opener!==source)return;
    return launchOperator();
  }
  async function showOperator(start='home'){
    if(!appAvailable())return;
    const number=selectedNumber(),line=Number(number.id),agent=Number(number.agent_id);
    const draft={app:true,insights:true,line,agent,g:generation,number:number.phone_e164};
    clearReview();review=draft;displayReview();body.scrollTop=0;panel.focus({preventScroll:true});
    const live=()=>postCallCurrent(draft)&&appAvailable();
    const layout=async(operation='load',revision,layout,metadata={})=>{
      if(!live())throw phoneError('Reopen Operator.');
      const result=await api('operator_review',{mode:'app_layout',number_id:line,line_agent:agent,operation,revision,
        ...(operation==='save'?{layout}:{}),...metadata},'POST',draft.g);
      if(operation!=='load'&&(operation!=='observe'||result.app?.personal?.phase==='offer'))void window.VP3Discovery?.refresh?.();
      if(!live()||!result.app||!Array.isArray(result.app.layout?.cards))throw phoneError('Reopen Operator.');
      return result.app;
    };
    const leave=(tab=activeTab)=>{
      if(!live())return;
      clearReview();selectTab(tab);render();body.scrollTop=0;tabButtons[tab].focus({preventScroll:true});
    };
    reviewPanel.append(node('p','vp3-phone-meta','Opening Operator…'));
    try{
      const [saved,overview]=await Promise.all([layout(),api('operator_review',{mode:'insights',number_id:line},'POST',draft.g)]);
      if(!live())return;
      const people=overview.contacts.filter(p=>p.assessed>0).sort((a,b)=>b.recurring-a.recurring);
      const callbacks=(state.calls_to_return||[]).filter(row=>Number(row.number_id)===line);
      const plural=(count,single,many=single+'s')=>count+' '+(count===1?single:many);
      const jump=(label,run)=>button(label,event=>{if(event.isTrusted&&live())run();},'vsa-button');
      const see=(person=null,practice=false)=>void openInsights(person,{practice,app:true});
      const cards={
        insights:{label:'Insights',stat:plural(overview.calls,'review'),detail:plural(overview.recurring,'recurring issue'),run:()=>see()},
        practice:{label:'Training',stat:plural(people.length,'contact'),detail:'Practice using your feedback',run:show=>show('training')},
        calls:{label:'Recent calls',stat:plural(callbacks.length,'callback'),detail:'Return calls and review outcomes',run:()=>leave('calls')},
        voicemail:{label:'Voicemail',detail:'Listen to messages and review transcripts',run:()=>leave('voicemail')},
        contacts:{label:'Contacts',detail:'Prepare a call or update a contact',run:()=>leave('contacts')},
        schedules:{label:'Schedules',aliases:['automations'],detail:'Scheduled calls and automatic check-ins',run:show=>show('automations')}
      };
      function list(host,ids,show){
        for(const id of ids){
          const card=cards[id],row=node('div','vsa-item');
          row.append(node('span','',card.detail),jump(card.label,()=>card.run(show)));host.append(row);
        }
      }
      const sections={
        diagnostics:{label:'Diagnostics',render:host=>mountOperatorDashboard(host,live)},
        chat:{label:'Chat',run:()=>{
          close();const composer=document.getElementById('chatInput');
          if(composer)composer.focus();else location.assign(new URL('chat.php',new URL(config.urlbase||'/',location.origin)).href);
        }},
        knowledge:{label:'Knowledge',render:host=>{
          host.append(node('h4','','Call strategies'),node('p','vsa-hint','Choose a contact in Insights to see saved strategies and the reviews behind them.'));
          const folder=node('a','vsa-button','Open Knowledge');folder.target='_blank';folder.rel='noopener';
          folder.href=new URL('knowledge.php',new URL(config.urlbase||'/',location.origin)).href;
          const group=node('div','vsa-actions');group.append(jump('Find strategies',()=>see()),folder);host.append(group);
        }},
        tools:{label:'Tools',render:(host,show)=>{
          host.append(node('p','vsa-hint','All Operator tools remain available here when hidden on Home.'));
          list(host,Object.keys(cards),show);
        }},
        automations:{label:'Automations',render:host=>{
          host.append(node('h4','','Scheduled calls'),node('p','vsa-hint','Open a contact, choose Edit, then choose Scheduled call to review the date, objective and calling permissions.'),
            jump('Manage schedules',()=>leave('contacts')),node('h4','','Automatic check-ins'),
            node('p','vsa-hint','Choose Agent Auto Call on a contact to review the calling window and frequency for your line.'),
            jump('Review Auto Call',()=>leave('contacts')));
        }},
        training:{label:'Training',render:host=>{
          host.append(node('p','vsa-hint','Practice with recent feedback. Contacts with recurring issues appear first. Your answers stay separate from real call outcomes.'));
          if(!people.length)host.append(node('p','','Assess an objective in a completed call review to unlock practice.'),jump('Review calls',()=>leave('calls')));
          for(const p of people){
            const row=node('div','vsa-item'),copy=node('div');
            copy.append(node('strong','',p.name||p.peer),node('p','vsa-hint',p.achieved+' of '+p.assessed+' objectives achieved · '+plural(p.recurring,'recurring issue')));
            const choose=jump('Practice',()=>see(p,true));choose.setAttribute('aria-label','Practice with '+(p.name||p.peer));
            row.append(copy,choose);host.append(row);
          }
        }},
        activity:{label:'Activity',render:(host,show,settings)=>{
          list(host,['calls','voicemail','insights'],show);
          host.append(node('h4','','Layout changes'));
          if(!settings.history.length)host.append(node('p','vsa-hint','You’re using the original layout.'));
          for(const item of settings.history){
            const action={save:'Layout saved',keep:'Trial layout kept',reset:'Defaults restored',undo:'Previous layout restored'}[item.event];
            host.append(node('p','vsa-hint',action+' · Version '+item.revision+' · '+insightWhen(item.at)));
          }
        }},
        settings:{label:'Settings',render:(host,show)=>{
          host.append(node('h4','','Display'),node('p','vsa-hint','Your layout follows this agent across your devices.'),
            jump('Edit layout',()=>show('customize')),node('h4','','Phone settings'),
            node('p','vsa-hint','Manage your assigned line, browser calling and recording preferences.'),
            jump('Open connections',()=>leave('connections')));
        }}
      };
      window.VP3SpecialistAppV1.mount(reviewPanel,{name:'Operator',saved,agent:number.agent_name||'Operator',line:draft.number,
        backLabel:'Back to Phone',scopeHint:'Calls, schedules and permissions stay as they are.',
        examples:'Try “Move voicemail first”, “Hide contacts” or “Show training”.',
        current:live,back:()=>leave(),load:()=>layout(),save:layout,cards,sections,start,
        leaveView:()=>closeHealthView?.(),
        personalize:(op,app,panel)=>layout(op,app.revision,null,{ticket:app.personal.ticket,preview:app.personal.preview,visit:app.personal.visit,panel}),
        scrollTop:()=>{body.scrollTop=0;panel.scrollTop=0;},
        intro:(host,show)=>{
          const health=node('div','vpo-shortcut');
          const latest=healthReads.find(r=>r.g===generation&&r.op==='state'&&r.outcome==='ok');
          health.append(node('strong','','Phone health'),node('span','',latest?'Last response · '+latest.ms+' ms':'No reading yet'),
            jump('View diagnostics',()=>show('diagnostics')));
          host.append(health);
          const band=node('section','vsa-focus'),copy=node('div');
          const priority=people.find(p=>p.recurring);
          const next=callbacks.length?plural(callbacks.length,'call')+' to return':priority?'Practice with '+(priority.name||priority.peer):
            overview.calls?'Review your progress':'Start with a call review';
          copy.append(node('span','vsa-kicker','Suggested next step'),node('h4','',next),
            node('p','',callbacks.length?'Open recent calls to choose the next callback.':priority?'Rehearse an objective that needed work more than once.':
              overview.calls?'See the results of your latest call reviews.':'Add feedback on a completed call to get a personalized exercise.'));
          band.append(copy,jump(callbacks.length?'Review callbacks':priority?'View training':overview.calls?'See results':'Review calls',()=>{
            if(callbacks.length||!overview.calls)leave('calls');else if(priority)show('training');else see();
          }));
          host.append(band,node('p','vsa-hint','Based on up to 30 reviewed calls on this line.'));
        }
      });
    }catch{
      if(!live())return;
      reviewPanel.replaceChildren(node('p','','Operator could not confirm your layout and call results.'),
        button('Retry Operator',()=>{if(live())void showOperator();}),button('Back to Phone',()=>leave()));
    }
  }

  function insightsEntry(tab){
    if(!reviewAllowed()||active||pending.size||!reviewLineReady(selectedNumber()))return null;
    const g=generation;
    const control=button('Operator insights',event=>{
      if(event.isTrusted&&current(g))void openInsights();
    },'vp3-phone-button vp3-insight-open');
    control.dataset.phoneFocusKey='open-insights-'+tab;
    return control;
  }
  function insightSummary(host,data){
    const bar=node('section','vp3-insight-summary'),t=data.totals;
    const rated=t.achieved+t.partial+t.missed;
    const metric=(number,label)=>{
      const item=node('div');item.append(node('strong',null,number),node('span',null,label));bar.append(item);
    };
    metric(data.calls,data.calls===1?'Reviewed call':'Reviewed calls');
    metric(rated?t.achieved+' / '+rated:'—','Objectives achieved');
    const recurring=data.recurring??data.patterns.length;
    metric(recurring,recurring===1?'Recurring issue':'Recurring issues');
    const track=node('div','vp3-insight-track');track.setAttribute('aria-hidden','true');
    for(const key of ['achieved','partial','missed','unknown']){
      if(t[key]){const part=node('span','is-'+key);part.style.flexGrow=String(t[key]);track.append(part);}
    }
    bar.append(track,node('p',null,learningTotal(data)));host.append(bar);
  }
  const insightResultLabels=Object.fromEntries(goalResults);
  function insightWhen(epoch){
    return new Date(Number(epoch)*1000).toLocaleString(undefined,{month:'short',day:'numeric',year:'numeric',hour:'numeric',minute:'2-digit'});
  }
  function insightOverview(draft,host,data){
    const box=reviewHeading(host,'Contacts on this line');
    if(!data.contacts.length){
      box.append(node('p',null,'No call feedback yet. In Recent calls, review a completed call with a unique saved contact. Add an objective and save call feedback to start tracking it here.'));
      return;
    }
    box.append(node('p','vp3-phone-meta','Latest 30 calls with feedback in this private Chat on the selected line. Open a contact to see their own last 30 reviews and practice a conversation.'));
    for(const person of data.contacts){
      const row=node('div','vp3-insight-row'),identity=node('div');
      identity.append(node('strong',null,person.name||person.peer),node('p','vp3-phone-meta',person.peer+' · '+insightWhen(person.created_epoch)));
      const count=person.calls+(person.calls===1?' review':' reviews');
      const score=node('div');
      score.append(node('strong',null,person.assessed?person.achieved+' of '+person.assessed+' objectives achieved':'No assessed objectives'),
        node('p',person.recurring?'vp3-insight-issue':'vp3-phone-meta',count+' · '+person.recurring+(person.recurring===1?' recurring issue':' recurring issues')));
      const open=button('View insights',event=>{
        if(event.isTrusted&&postCallCurrent(draft))void openInsights(person,draft.origin);
      });
      open.setAttribute('aria-label','View insights for '+(person.name||person.peer));
      row.append(identity,score,open);box.append(row);
    }
  }
  function insightPractice(draft,host,practice){
    const box=reviewHeading(host,'Practice this conversation');box.classList.add('vp3-insight-practice');
    if(!practice||practice.unavailable){
      box.append(node('p','vp3-phone-meta',practice?'Run Database Upgrade to enable Specialist Training.':'Assess an objective in a call review to unlock a practice conversation.'));
      return;
    }
    const label=node('strong','vp3-improvement-goal',practice.goal);
    const scenario=node('div','vp3-call-side');
    box.append(label,node('p','vp3-phone-meta','Private rehearsal. No call is placed. Answers save here and never change your call results.'),scenario);
    const renderStep=(step,focus=false)=>{
      const progress=node('progress');progress.max=3;progress.value=step.stage;progress.setAttribute('aria-label','Practice steps completed');
      const heading=node('strong',null,step.stage===3?'Practice complete':'Step '+(step.stage+1)+' of 3');heading.tabIndex=-1;
      scenario.replaceChildren(heading,progress);
      if(step.feedback){
        const explanation=node('p',step.correct?'vp3-insight-ok':'vp3-insight-issue',(step.correct?'Correct. ':'Try again. ')+step.feedback);
        explanation.setAttribute('role','status');scenario.append(explanation);
      }
      if(step.stage===3){
        scenario.append(node('p',null,'All 3 steps completed in '+step.attempts+' answers.'),node('p','vp3-phone-meta',insightWhen(step.updated)));
      }else{
        scenario.append(node('p',null,step.question));
      }
      const answer=(name,index)=>button(name,async event=>{
        if(!event.isTrusted||!postCallCurrent(draft)||draft.busy||!scenario.contains(event.currentTarget))return;
        draft.busy=true;for(const b of scenario.querySelectorAll('button'))b.disabled=true;
        const message=reviewFeedback(scenario);message.textContent='Saving practice…';
        try{
          const result=await api('operator_review',{...draft.target,mode:'practice',token:step.token,stage:step.stage,revision:step.revision,answer:index},'POST',draft.g);
          if(postCallCurrent(draft))renderStep(result.practice,true);
        }catch(error){
          if(postCallCurrent(draft)){
            scenario.replaceChildren(node('p',null,'Could not verify this answer. Refresh insights to see your saved progress.'));
            const refresh=button('Refresh insights',()=>{if(postCallCurrent(draft))void openInsights(draft.person,draft.origin);});
            scenario.append(refresh);refresh.focus();
          }
        }finally{draft.busy=false;}
      },'vp3-phone-button vp3-insight-answer');
      if(step.stage===3)scenario.append(answer('Practice again','again'));
      else step.choices.forEach((item,index)=>scenario.append(answer(item,index)));
      if(focus)heading.focus();
    };
    if(practice.stage===3)renderStep(practice);
    else{
      scenario.append(node('p',null,'Latest assessed result · '+insightResultLabels[practice.status]),button(practice.attempts?'Resume practice':'Start practice',event=>{
        if(event.isTrusted&&postCallCurrent(draft))renderStep(practice,true);
      },'vp3-phone-button vp3-phone-primary'));
      if(practice.attempts)scenario.append(node('p','vp3-phone-meta',practice.stage+' of 3 complete · Saved '+insightWhen(practice.updated)));
    }
  }
  function insightDetail(draft,host,data){
    const grid=node('div','vp3-review-grid'),left=node('div','vp3-call-side'),right=node('div','vp3-call-side');
    const shortcuts=node('nav','vp3-insight-shortcuts');shortcuts.setAttribute('aria-label','Jump to results');host.append(shortcuts);
    const jump=(label,box)=>shortcuts.append(button(label,()=>{
      if(!postCallCurrent(draft))return;
      box.tabIndex=-1;box.focus({preventScroll:true});box.scrollIntoView({block:'start'});
    }));
    const reviewSource=(item,trial=false)=>event=>{
      if(!event.isTrusted||!postCallCurrent(draft)||draft.busy)return;
      const call={public_id:item.call_id,peer_e164:data.peer,conversation_id:context.conversation_id,agent_id:context.agent_id,
        number_id:draft.line,transport_kind:item.agent?'operator_scheduled':'browser'};
      void openReview(call,null,'',null,{person:draft.person,trial,origin:draft.origin});
    };
    const t=data.trial;
    const titles={proposed:'Suggested improvement',trying:'Trial in progress',review:'Review your trial',kept:'Approved for briefings',paused:'Trial paused'};
    if(titles[t.state]){
      const next=reviewHeading(left,titles[t.state]);
      if(t.goal)next.append(node('strong','vp3-improvement-goal',t.goal),node('p','vp3-review-copy',t.instruction));
      if(t.state==='paused')next.append(node('p',null,'The evidence supporting this trial changed. Review it before continuing.'));
      if(t.before)improvementComparison(next,'Before',t.before);
      if(t.after&&t.state!=='proposed')improvementComparison(next,t.round?'Trial · Round '+t.round:'Trial',t.after);
      if(t.revision_idea)next.append(node('p',null,'Next idea · '+t.revision_idea));
      next.append(button('Open improvement review',reviewSource(data.history[0],true)));
    }
    const patterns=reviewHeading(left,'Recurring issues');
    if(!data.patterns.length)patterns.append(node('p',null,'No repeated shortfalls in the latest assessed results.'));
    for(const p of data.patterns){
      const row=node('div','vp3-learning-entry');
      row.append(node('strong',null,p.goal),node('p',null,p.unmet+' of '+p.rated+' still needed work · '+p.partial+' partial · '+p.missed+' missed'));
      patterns.append(row);
    }
    patterns.append(node('p','vp3-phone-meta','At least two partial or missed results in the last five assessments, at least half unmet, and the latest still open.'));
    insightPractice(draft,right,data.practice);
    const methods=reviewHeading(right,'Strategy results');
    jump('Practice',right.querySelector('.vp3-insight-practice'));jump('Strategies',methods);
    if(!data.strategies.length)methods.append(node('p',null,'Save a strategy and confirm when you use it in a call review to see its results.'));
    for(const s of data.strategies){
      const item=node('div','vp3-learning-entry');
      item.append(node('strong',null,s.title),node('p',null,learningEvidence(s)));
      if(s.suggested)item.append(node('strong','vp3-insight-ok','Worth repeating'),node('p','vp3-review-copy',s.approach));
      methods.append(item);
    }
    if(data.strategies.length)methods.append(node('p','vp3-phone-meta','Only confirmed uses of the current version count. A suggestion needs at least two wins and a majority of fully assessed calls. These results describe what happened. Other factors can affect each call.'));
    if(data.coaching.rated||Object.keys(data.guided).length){
      const support=reviewHeading(left,'Agent assistance');
      if(data.coaching.rated)support.append(node('p',null,data.coaching.helped+' of '+data.coaching.rated+' coaching suggestions rated helpful'));
      for(const [kind,s] of Object.entries(data.guided)){
        support.append(node('strong',null,kind==='automatic'?'Automatic check-ins':'Scheduled calls'),
          node('p',null,s.calls+(s.calls===1?' call':' calls')+' with guided replies · '+s.pauses+(s.pauses===1?' pause':' pauses')+' · '+(s.assessed?s.achieved+' of '+s.assessed+' objectives achieved':'No assessed objectives')));
      }
    }
    grid.append(left,right);host.append(grid);
    const history=reviewHeading(host,'Learning history');jump('History',history);
    history.append(node('p','vp3-phone-meta','Latest 30 calls with feedback for this contact, number and Chat. Reopen the original review to correct or forget feedback.'));
    let shown=0;
    function more(){
      const chunk=data.history.slice(shown,shown+5);
      for(const item of chunk){
        const row=node('div','vp3-insight-row'),identity=node('div'),results=node('div');
        identity.append(node('strong',null,insightWhen(item.created_epoch)),node('p','vp3-phone-meta',[item.agent?'Agent call':'Phone call',item.strategy].filter(Boolean).join(' · ')));
        if(!item.goals.length)results.append(node('p',null,'Feedback only'));
        for(const goal of item.goals){
          const line=node('p');line.append(node('strong',null,insightResultLabels[goal.status]+' · '),document.createTextNode(goal.text));results.append(line);
        }
        row.append(identity,results,button('Open review',reviewSource(item)));history.append(row);
      }
      shown+=chunk.length;
      if(shown<data.history.length)history.append(button('Show earlier reviews',e=>{
        if(!postCallCurrent(draft))return;
        const previous=e.currentTarget.previousElementSibling;e.currentTarget.remove();more();
        previous.nextElementSibling.querySelector('button').focus();
      }));
    }
    more();
  }
  async function openInsights(person=null,origin=null){
    const number=selectedNumber();
    if(!reviewAllowed()||active||pending.size||!reviewLineReady(number))return;
    const line=Number(number.id),target={number_id:line};
    if(person)Object.assign(target,{call_id:person.call_id,binding:person.binding});
    const draft={insights:true,person,line,target,g:generation,number:number.phone_e164,origin};
    clearReview();review=draft;displayReview();body.scrollTop=0;panel.focus({preventScroll:true});
    if(!postCallCurrent(draft))return;
    const tools=node('div','vp3-phone-actions'),host=node('div','vp3-call-side');
    if(origin?.app)tools.append(button('Back to Operator',()=>{
      if(postCallCurrent(draft)&&!draft.busy)void showOperator(origin.practice?'training':'home');
    }));
    tools.append(button(person?'All contacts':'Back to Phone',()=>{
      if(person)void openInsights(null,origin?.app?{app:true}:null);else{clearReview();render();panel.focus();}
    }),node('strong',null,person?[person.name,person.peer].filter(Boolean).join(' · '):'Private Chat · '+number.phone_e164),
      button('Refresh',()=>{if(postCallCurrent(draft)&&!draft.busy)void openInsights(person,origin);}));
    reviewPanel.append(tools,host);
    const status=reviewFeedback(host);status.textContent='Loading call results…';
    try{
      const data=await api('operator_review',{mode:'insights',...target},'POST',draft.g);
      if(!postCallCurrent(draft))return;
      if(person&&data.peer!==person.peer)throw phoneError('This contact changed. Return to All contacts.');
      host.replaceChildren();insightSummary(host,data);
      if(person)insightDetail(draft,host,data);else insightOverview(draft,host,data);
      if(origin?.practice&&person){
        const practice=host.querySelector('.vp3-insight-practice');
        if(practice){practice.tabIndex=-1;practice.focus({preventScroll:true});practice.scrollIntoView({block:'start'});}
      }
    }catch(error){
      if(postCallCurrent(draft))host.replaceChildren(node('p','vp3-phone-empty',person?'These results may have changed. Return to All contacts and reopen the contact.':'Could not load Operator insights. Refresh to try again.'));
    }
  }
  async function openReview(call,contact=null,notes='',coaching=null,insights=null){
    if(!reviewAllowed()||active||pending.size||call&&!reviewCall(call))return;
    const line=Number(call?.number_id||selectedNumber()?.id);
    const target=call?{call_id:call.public_id}:{contact_id:Number(contact.id),number_id:line};
    if(insights)target.expected_binding=insights.person.binding;
    const draft={call,contact:target.contact_id,peer:call?.peer_e164||contact.phone_e164,g:generation,line,target,notes};
    clearReview();review=draft;displayReview();body.scrollTop=0;panel.focus({preventScroll:true});
    if(!postCallCurrent(draft))return;
    const toolbar=node('div','vp3-phone-actions'),back=button(insights?'Back to insights':'Back to Phone',()=>{
      if(insights&&postCallCurrent(draft)&&!draft.busy)void openInsights(draft.data?.learning?.lesson?.saved?insights.person:null,insights.origin);
      else if(!draft.busy){clearReview();render();panel.focus();}
    });
    toolbar.append(back,node('strong',null,draft.peer));const loading=node('p','vp3-phone-meta','Opening private call details…');reviewPanel.append(toolbar,loading);
    try{
      const data=await api('operator_review',{...target,mode:call?'load':'brief'},'POST',draft.g);
      if(!postCallCurrent(draft)||data.peer!==draft.peer||insights&&data.binding!==insights.person.binding||!data.binding||!data.review||!data.preference||!call&&data.contact_id!==draft.contact)throw phoneError('Call details changed. Reopen Phone.');
      draft.coaching=coaching?.binding===data.binding?coaching:null;
      draft.data=data;loading.remove();
      if(data.contact?.name)toolbar.lastChild.textContent=data.contact.name+' · '+draft.peer;
      const grid=node('div','vp3-review-grid'),left=node('div','vp3-call-side'),right=node('div','vp3-call-side');
      grid.append(left,right);reviewPanel.append(grid);
      if(call){reviewEditor(draft,left);reviewFollowUp(draft,right);}
      else toolbar.append(button('Open dialer',()=>{if(!postCallCurrent(draft))return;clearReview();dialDraft=draft.peer;recordThisCall=false;selectTab('connections');render();}));
      reviewLearning(draft,left,right);
      if(data.contact_id){
        for(const schedule of [false,true])toolbar.append(button(schedule?'Schedule a callback':'Edit contact',async event=>{
          if(!event.isTrusted||!postCallCurrent(draft))return;
          const goal=draft.next?.value.trim()||'';clearReview();await openPhoneContact(data.contact_id);
          const editor=phoneContactDraft;
          if(!current(draft.g)||editor?.id!==data.contact_id||editor.model?.phone!==draft.peer||editor.dirty||Number(selectedNumber()?.id)!==draft.line)return;
          if(schedule&&editor.schedules?.available){editor.schedule={...newContactSchedule(),operator_call:false,objectives:goal,preference:data.preference,preferenceLine:draft.line,learning:data.learning,learningBinding:data.binding};render();}
        }));
        reviewBriefing(draft,left);reviewCoaching(draft,right);
      }
      displayReview();
      if(insights?.trial){
        const box=reviewPanel.querySelector('.vp3-improvement');
        if(box){box.tabIndex=-1;box.focus();box.scrollIntoView({block:'start'});}
      }
    }catch(error){
      if(!postCallCurrent(draft))return;
      loading.textContent=error.phonePublicMessage||'Call details are still syncing.';
      reviewPanel.append(button('Retry review',()=>{if(postCallCurrent(draft))void openReview(call,contact,draft.notes,coaching,insights);}));
      if(draft.notes)reviewPanel.append(node('p','vp3-review-copy',draft.notes));
    }
  }
  function canvasOwner(entry){
    return Boolean(entry&&entry.call&&current(entry.generation)
      &&!remoteView()&&context.ready&&sessionCurrent(entry.session)&&!viewScopeUnavailable
      &&!window.VP3ParticipantContinuity?.selectedContext?.());
  }
  function canvasAvailable(entry){return canvasOwner(entry)&&entry===active&&entry.phase==='active';}
  function incomingReview(entry){
    return canvasOwner(entry)&&entry.incoming&&(pending.get(entry.info.public_id)===entry||entry===active&&entry.phase==='connecting');
  }
  function showCanvas(entry){
    if(!canvasAvailable(entry)&&!incomingReview(entry))return;
    if(!opened)open();
    canvasEntry=entry;entry.canvasKeys=false;
    render();body.scrollTop=0;panel.focus({preventScroll:true});
  }
  function hideCanvas(){
    if(!canvasEntry)return;
    canvasEntry.brief=null;clearCoachSpeech(canvasEntry);
    if(canvasEntry.coaching?.loading)canvasEntry.coaching=null;
    canvasEntry=null;clearInterval(canvasClock);canvasClock=0;
    canvasTools.replaceChildren();canvas.replaceChildren();canvas.hidden=canvasTools.hidden=true;
    panel.classList.remove('is-live-canvas');title.textContent='Phone';tabs.hidden=false;
    canvasLink.textContent='Live call';canvasLink.setAttribute('aria-label','Open live call canvas');
    selectTab(activeTab);body.scrollTop=0;
  }
  function liveChat(entry){
    const chat=window.STONEFELLOW_CHAT_CONTINUITY,scope=chat?.phoneCameraScope?.();
    if(!canvasAvailable(entry)||deferredContext||stateError||!scope||Number(scope.owner)!==Number(config.owner_id)
      ||Number(scope.agent)!==Number(context.agent_id)||Number(scope.conversation)!==Number(context.conversation_id)
      ||Number(entry.info.conversation_id)!==Number(scope.conversation)||typeof chat.stageSpecialistPrompt!=='function')return null;
    return chat;
  }
  function canvasNotes(entry){
    if(entry.notesPanel)return entry.notesPanel;
    const box=node('section','vp3-call-sheet'),field=node('textarea'),feedback=node('p','vp3-phone-meta');
    field.setAttribute('aria-label','Private call notes');field.placeholder='Questions, decisions or follow-ups…';field.rows=4;field.maxLength=4000;
    field.dataset.phoneFocusKey='canvas-notes';field.autocomplete='off';feedback.setAttribute('role','status');
    const copy=button('Copy notes',async event=>{
      if(!event.isTrusted||entry!==canvasEntry||!canvasAvailable(entry)||!field.value.trim())return;
      try{await navigator.clipboard.writeText(field.value);feedback.textContent='Notes copied.';}
      catch{field.select();feedback.textContent='Notes selected. Use Copy on your device.';}
    });
    const stage=button('Draft in Agent Chat',event=>{
      if(!event.isTrusted||entry!==canvasEntry||!field.value.trim())return;
      const chat=liveChat(entry);
      if(!chat||chat.stageSpecialistPrompt('Help me review these call notes and suggest follow-ups. Draft only.\n\n'+field.value.trim(),Number(context.conversation_id))!==true){
        feedback.textContent='Open the original private Chat with an empty draft, or copy your notes.';return;
      }
      close();document.getElementById('chatInput')?.focus();
    });
    stage.hidden=windowOwner||!window.STONEFELLOW_CHAT_CONTINUITY?.stageSpecialistPrompt;
    const sync=()=>{stage.disabled=copy.disabled=!field.value.trim();feedback.textContent='';};
    field.addEventListener('input',sync);sync();
    const actions=node('div','vp3-phone-actions');actions.append(copy,stage);
    box.append(node('h3',null,'Private notes'),field,actions,node('p','vp3-phone-meta',stage.hidden?'Copy before hanging up. Notes clear when the call ends.':'Copy or draft before hanging up. Notes clear when the call ends. Drafts wait for you to send.'),feedback);
    if(reviewAllowed()&&!entry.info.connected_phone&&!entry.info.owner_test){
      const keep=node('label','vp3-phone-check'),check=node('input');check.type='checkbox';
      keep.append(check,node('span',null,'Keep these notes for review after hangup'));
      actions.nextElementSibling.replaceWith(keep,node('p','vp3-phone-meta','Unchecked notes clear on hangup. Only Save review stores them.'));
    }
    if(!stage.hidden){
      const question=reviewField(box,'Ask my Agent privately','','text',500);
      question.placeholder='What should I verify before agreeing?';
      box.append(button('Draft a private question',event=>{
        if(!event.isTrusted||entry!==canvasEntry||!liveChat(entry)||!question.value.trim())return;
        stagePrivatePrompt('Help me privately during this call. Check facts and cite sources where possible. Do not speak to the caller or take action. My question is '+JSON.stringify(question.value.trim()),feedback);
      }),node('p','vp3-phone-meta','Opens a draft for you to send. Only your question is included.'));
    }
    entry.notesPanel=box;return box;
  }
  // Use the active call's bound line and private conversation. A display
  // name, partial number or another Chat's report cannot identify a source.
  function briefScope(entry){
    if(!canvasAvailable(entry)||canvasEntry!==entry||stateError||deferredContext||state?.training_private!==true)return null;
    const call=state.calls.find(c=>c.public_id===entry.info.public_id);
    if(!call||call.connected_phone||call.owner_test||call.state!=='answered'||!positive(call.agent_id)
      ||!positive(context.conversation_id)||Number(call.conversation_id)!==context.conversation_id
      ||Number(call.number_id)!==entry.session.numberId||context.agent_id>0&&Number(call.agent_id)!==context.agent_id
      ||call.peer_e164!==entry.info.peer_e164||!/^\+[1-9]\d{7,14}$/.test(call.peer_e164))return null;
    return call;
  }
  async function loadBriefContact(entry,brief){
    try{
      const response=await api('phone_contact_detail',{contact_id:brief.id},'GET',entry.generation);
      if(entry.brief!==brief)return;
      const contact=phoneContactModel(response.contact),book=phoneScheduleBook(response.schedules);
      if(!contact||contact.id!==brief.id||contact.phone!==briefScope(entry)?.peer_e164||!book)throw phoneError('Contact changed.');
      const agenda=response.agenda;
      brief.topics=['topics','questions'].map(key=>typeof agenda?.[key]==='string'?agenda[key].trim().slice(0,700):'').filter(Boolean);
      if(reviewAllowed()){
        const extra=await api('operator_review',{mode:'brief',number_id:entry.session.numberId,contact_id:brief.id},'POST',entry.generation);
        if(entry.brief!==brief||extra.peer!==briefScope(entry)?.peer_e164)return;
        const pref=extra.preference;
        brief.preferred=[pref?.style!=='default'&&pref?.style,pref?.guidance].filter(Boolean).join(' · ');
        brief.learning=extra.learning;brief.tasks=extra.tasks;brief.followUp=extra.history?.[0]?.next_step;
      }
      brief.reminders=book.available?book.items.filter(item=>item.next_label).slice(0,3).map(item=>[item.next_label,item.objectives,item.operator_assignment]):[];
    }catch{brief.failed=true;}
    finally{if(entry.brief===brief){brief.loading=false;render();}}
  }
  function renderPrivateBrief(panel,entry){
    const call=briefScope(entry);
    if(!call){entry.brief=null;return;}
    const id=Number(callerContact(call)?.id)||0;
    if(entry.brief?.id!==id)entry.brief=null;
    const brief=entry.brief;
    const toggle=button(brief?'Hide private briefing':'Show private briefing',event=>{
      const latest=briefScope(entry);
      if(!event.isTrusted||!latest||(Number(callerContact(latest)?.id)||0)!==id)return;
      const load=!brief&&id>0&&state.contact_details_ready===true;
      entry.brief=brief?null:{id,loading:load};
      render();
      if(load&&entry.brief)void loadBriefContact(entry,entry.brief);
    });
    toggle.setAttribute('aria-expanded',String(Boolean(brief)));toggle.dataset.phoneFocusKey='live-brief';panel.append(toggle);
    if(!brief)return;
    const box=node('section','vp3-call-history');box.setAttribute('aria-label','Private call briefing');
    const add=(label,content)=>{
      const item=node('div');item.append(node('strong',null,label),node('p',null,content));box.append(item);
    };
    const same=row=>row.peer_e164===call.peer_e164&&Number(row.agent_id)===Number(call.agent_id)
      &&Number(row.conversation_id)===context.conversation_id&&!row.connected_phone&&!row.owner_test;
    const missed=state.calls_to_return?.find(item=>item.peer_e164===call.peer_e164&&Number(item.number_id)===entry.session.numberId&&positive(item.attempts));
    if(missed)add('Callback still open',[missed.attempts===1?'1 missed call':missed.attempts+' missed calls',displayTime(missed.scheduled_at)].filter(Boolean).join(' · '));
    const prior=state.calls.find(row=>same(row)&&Number(row.number_id)===entry.session.numberId&&row.public_id!==call.public_id
      &&Date.parse(row.created_at)<Date.parse(call.created_at));
    if(prior){
      add('Last call in this Chat',[displayTime(prior.created_at),displayState(prior.direction),displayState(prior.state)].join(' · '));
      if(typeof prior.saved_report==='string'&&prior.saved_report.trim())add('Saved call report',prior.saved_report.slice(0,2400));
    }
    const vm=state.voicemails.find(row=>same(row)&&Number(row.phone_number_id)===entry.session.numberId&&row.kind==='voicemail'
      &&row.error_code!=='recording_unavailable'&&row.call_id!==call.public_id&&Date.parse(row.created_at)<Date.parse(call.created_at));
    if(vm){
      add('Voicemail · '+displayTime(vm.created_at),vm.transcript||'No transcript available.');
      const review=button('View original voicemail',event=>{
        if(!event.isTrusted||!briefScope(entry)||entry.brief!==brief||!state.voicemails.includes(vm))return;
        hideCanvas();selectTab('voicemail');
        const card=[...sections.voicemail.querySelectorAll('[data-delivery-voicemail]')].find(row=>row.dataset.deliveryVoicemail===String(vm.id));
        if(card){card.focus();card.scrollIntoView?.({block:'nearest'});}
      });review.dataset.phoneFocusKey='live-voicemail';box.append(review);
    }
    if(brief.loading)box.append(node('p','vp3-phone-meta','Checking the saved contact agenda and calendar…'));
    if(brief.failed)box.append(node('p','vp3-phone-meta','Could not verify this contact. Reopen the briefing to retry.'));
    learningPriorities(brief.learning,add);
    if(brief.preferred)add('Approved preferences',brief.preferred);
    for(const task of brief.tasks||[])add('Open task',task);
    if(brief.followUp)add('Previous next step',brief.followUp);
    if(brief.topics?.length)add('Saved contact agenda',brief.topics.join('\n'));
    for(const [when,objective,assignment] of brief.reminders||[]){
      const kind=({assigned:'Operator call',off:'Calendar reminder',review:'Review assignment'})[assignment]||'Calendar';
      add(kind+' · '+when,objective||'Scheduled call');
      if(assignment==='assigned')appendDispatchStatus(box);
    }
    if(!box.childElementCount)box.append(node('p','vp3-phone-meta','No matching recent calls, voicemail or call plans found.'));
    box.prepend(node('p','vp3-phone-meta','For your review only. Nothing here is spoken or sent to the caller.'));
    panel.append(box);
  }
  // The checklist is local to this call. Captions can point out a topic, never grade it or start a model request.
  function coachContact(entry){
    const call=reviewAllowed()&&briefScope(entry);
    return call&&reviewCall(call)?Number(callerContact(call)?.id)||0:0;
  }
  function coachingCurrent(entry,c){
    return Boolean(c&&entry.coaching===c&&coachContact(entry)===c.id);
  }
  const coachTopics=[
    [/\b(deliver(?:y|ed|ing)?|shipping|shipment|arriv(?:e|al|ing))\b/i,'Which day should we expect it, and who can confirm that?'],
    [/\b(pric(?:e|ing)|costs?|quot(?:e|ed)|fees?|total)\b/i,'What is the total, including any additional fees?'],
    [/\b(pay(?:ment|ing)?|invoice|deposit|balance)\b/i,'When is payment due, and what terms apply?'],
    [/\b(attend(?:ee|ees|ance|ing)?|guest[s]?|participants?|joining)\b/i,'Who will be there? Could we confirm the names?'],
    [/\b(dates?|times?|schedule|appointment|when|day)\b/i,'Which date and time should we put down?']
  ];
  function cueCoach(entry,session,caption,seq){
    const c=entry.coaching;
    if(!coachingCurrent(entry,c)||!c.plan||!session.assist||!caption.trim()||
      (session.participation&&session.participation.snapshot.phase!=='closed'))return;
    const open=c.plan.goals.filter(g=>g.status!=='achieved');
    if(!open.length)return;
    if(/\b(goodbye|bye|have a (?:great|good|nice) day|before (?:we|you) (?:go|hang up)|that.s (?:everything|all)|talk (?:to you )?(?:soon|later))\b/i.test(caption)){
      if(!c.wrapped){c.wrapped=true;c.cue={wrap:true};}
      return;
    }
    if(c.cue?.wrap)return;
    if(c.cue&&seq-c.cue.seq>=4)c.cue=null;
    for(const goal of open){
      if(c.seen.has(goal.key))continue;
      const topic=coachTopics.find(([re])=>re.test(goal.text)&&re.test(caption));
      const words=goal.text.toLowerCase().match(/[\p{L}\p{N}]{4,}/gu)||[];
      const matches=words.filter(w=>!['what','which','will','with','have','please','confirm','could','would','this','that','need','about'].includes(w)&&caption.toLowerCase().includes(w));
      if(!topic&&!matches.length)continue;
      c.seen.add(goal.key);
      const approved=c.plan.methods.find(m=>m.goal===goal.key);
      c.cue={key:goal.key,seq,tip:approved?.approach||topic?.[1]||'Can we confirm this detail before moving on?'};
      break;
    }
  }
  function clearCoachSpeech(entry){
    const c=entry.coaching;
    if(c){c.cue=null;c.reply=null;c.pending=null;c.needsPaint=true;c.notice='';c.wording='';}
  }
  async function openCoach(entry){
    const id=coachContact(entry);if(!id)return;
    const prev=entry.coaching;
    const c={id,loading:true,receipts:[],seen:new Set(),box:node('section','vp3-call-sheet vp3-call-coach')};
    c.box.setAttribute('aria-label','Private call coaching');entry.coaching=c;render();
    try{
      const plan=await api('operator_review',{mode:'coach',call_id:entry.info.public_id},'POST',entry.generation);
      if(!coachingCurrent(entry,c))return;
      if(plan.call_id!==entry.info.public_id||Number(plan.contact_id)!==id||!plan.binding||!plan.token||
        !Array.isArray(plan.goals)||!Array.isArray(plan.methods)||plan.goals.length>12)throw phoneError('Call details changed.');
      const prior=prev?.plan?.binding===plan.binding?prev:null;
      for(const g of plan.goals)g.status=prior?.plan.goals.find(x=>x.key===g.key)?.status||'unknown';
      c.receipts=prior?.receipts.filter(r=>plan.goals.some(g=>g.key===r.goal))||[];
      c.plan=plan;c.focus=plan.goals.find(g=>g.status!=='achieved')?.key||plan.goals[0]?.key;
    }catch{c.failed=true;}
    finally{if(coachingCurrent(entry,c)){c.loading=false;c.needsPaint=true;render();}}
  }
  function coachHandoff(entry){
    const c=entry.coaching;
    if(!c?.plan?.goals.length||!reviewAllowed()||entry!==canvasEntry)return null;
    return {binding:c.plan.binding,goals:c.plan.goals.map(({text,status,key})=>({text,status,key})),receipts:c.receipts};
  }
  function liveCoach(entry,summary,identity){
    const id=coachContact(entry),c=entry.coaching;
    if(!id||c&&id!==c.id)entry.coaching=null;
    if(!id)return null;
    if(!entry.coaching){
      const start=button('Start private coaching',event=>{if(event.isTrusted&&coachContact(entry))void openCoach(entry);});
      start.dataset.phoneFocusKey='live-coach';summary.append(start);return null;
    }
    const box=c.box;
    // Keep a compact, private reminder reachable while the owner is reading captions or editing notes.
    const shortcut=button('',event=>{
      if(!event.isTrusted||!coachingCurrent(entry,c))return;
      const target=c.prompt?.childElementCount?c.prompt:box;
      target.tabIndex=-1;target.focus({preventScroll:true});target.scrollIntoView({block:'center'});
    },'vp3-coach-jump');
    shortcut.dataset.phoneFocusKey='coach-jump';shortcut.hidden=true;identity.insertBefore(shortcut,identity.lastChild);c.shortcut=shortcut;
    const action=(label,handler,primary=false)=>button(label,event=>{
      if(event.isTrusted&&coachingCurrent(entry,c))handler(event);
    },'vp3-phone-button'+(primary?' vp3-phone-primary':''));
    // Keep the edit field mounted during polling, even when a caption or cooldown changes.
    const paint=()=>{
      const plan=c.plan;
      box.replaceChildren();
      const header=node('div','vp3-coach-head');
      header.append(node('h3',null,'Private coaching'),action('Stop coaching',()=>{entry.coaching=null;render();}));
      box.append(header);
      if(c.loading){box.append(node('p','vp3-phone-meta','Checking the call agenda…'));return;}
      if(!plan?.goals.length){
        box.append(node('p','vp3-phone-meta',c.failed?'Could not verify the call and contact.':'No open objectives. Save questions in this contact’s agenda before the next call.'),action('Refresh objectives',()=>void openCoach(entry)));
        return;
      }
      const open=plan.goals.filter(g=>g.status!=='achieved'),done=plan.goals.length-open.length;
      const goal=plan.goals.find(g=>g.key===c.focus);
      const count=node('strong','vp3-learning-total',done+' of '+plan.goals.length+' achieved');
      const progress=node('progress');progress.max=plan.goals.length;progress.value=done;progress.setAttribute('aria-label','Objectives achieved');
      box.append(count,progress);
      c.prompt=node('div','vp3-coach-cue');c.prompt.setAttribute('role','status');box.append(c.prompt);
      const list=node('div','vp3-coach-list');
      for(const g of plan.goals){
        const row=node('div','vp3-coach-goal');row.dataset.result=g.status;
        const focus=action(g.text,()=>{if(!c.pending){c.focus=g.key;c.method=null;paint();}});
        focus.setAttribute('aria-pressed',String(g===goal));focus.disabled=!!c.pending;
        row.append(focus);
        const select=node('select');select.setAttribute('aria-label','Progress for '+g.text);
        for(const [value,label] of goalResults)select.add(new Option(value==='unknown'?'Open':label,value));
        select.value=g.status;
        select.addEventListener('change',()=>{
          if(!coachingCurrent(entry,c))return;
          g.status=select.value;
          if(g.status==='achieved'&&c.cue?.key===g.key)c.cue=null;
          if(g===goal&&g.status==='achieved'&&!c.pending&&!c.reply){c.focus=plan.goals.find(x=>x.status!=='achieved')?.key||g.key;c.method=null;}
          paint();listFocus(g);
        });
        row.append(select);list.append(row);
      }
      const listFocus=g=>box.querySelectorAll('.vp3-coach-goal select')[plan.goals.indexOf(g)]?.focus({preventScroll:true});
      box.append(list,node('p','vp3-phone-meta','Select an objective to focus. Only you mark results. Review them after hangup before saving.'));
      const methods=plan.methods.filter(m=>!m.goal||m.goal===goal.key);
      const recommended=methods.find(m=>m.goal)||methods.find(m=>m.recommended);
      const pick=methods.find(m=>m.version===(c.method??recommended?.version));
      if(methods.length){
        const field=reviewField(box,'Approach',pick?.version||'','select',0,[['','Objective only'],...methods.map(m=>[m.version,m.title+(m.recommended?' · Recommended':'')])]);
        field.disabled=!!c.pending;
        field.addEventListener('change',()=>{if(coachingCurrent(entry,c)){c.method=field.value;paint();}});
      }
      if(pick){
        box.append(node('p','vp3-review-copy',pick.approach));
        if(pick.recommended)box.append(node('p','vp3-phone-meta','All objectives achieved on '+pick.wins+' of '+pick.rated+' assessed calls using this strategy.'));
      }
      c.hint=node('p','vp3-phone-meta');box.append(c.hint);
      c.ask=action('Suggest for this objective',event=>{
        if(!c.pending&&!c.reply&&entry.captionSession)void requestPrivateSuggestion(entry,entry.captionSession,event,{c,goal,pick});
      },true);
      box.append(c.ask);
      const notice=reviewFeedback(box);notice.textContent=c.notice||'';
      if(c.reply){
        const r=c.reply,card=node('div','vp3-phone-suggestion vp3-coach-reply');
        card.append(node('strong',null,'Private suggestion · '+r.goal.text),node('p',null,r.text),
          node('p','vp3-phone-meta','Based on caller captions through segment '+r.seq+(r.method?' and '+r.method:'')+'. Only you see this.'));
        if(r.editing){
          const edit=reviewField(card,'Improve the wording',r.edit,'textarea',500);
          edit.addEventListener('input',()=>{r.edit=edit.value;});
        }
        const decide=rating=>{
          if(!coachingCurrent(entry,c)||c.reply!==r)return;
          if(rating==='used'&&r.editing&&!r.edit.trim()){card.querySelector('textarea')?.focus();return;}
          c.wording=rating==='used'?(r.editing?r.edit.trim():r.text):'';
          c.receipts.push({...r.receipt,rating});
          c.notice=rating==='used'?'Marked for review. Confirm use after hangup.':'Dismissed. Review after hangup.';
          c.reply=null;paint();
        };
        const controls=node('div','vp3-phone-actions');
        controls.append(action(r.editing?'Use revised suggestion':'Use suggestion',()=>decide('used'),true),
          action(r.editing?'Cancel edit':'Improve suggestion',()=>{r.editing=!r.editing;paint();box.querySelector('textarea')?.focus();}),
          action('Dismiss',()=>decide('dismissed')));
        card.append(controls);box.append(card);
      }
      if(c.wording){
        const chosen=node('div','vp3-phone-suggestion');
        chosen.append(node('strong',null,'For you to say · private'),node('p',null,c.wording),action('Clear wording',()=>{c.wording='';paint();}));
        box.append(chosen);
      }
      const refresh=action('Refresh objectives',()=>void openCoach(entry));refresh.disabled=!!c.pending;box.append(refresh);
      c.drawn='';update();
    };
    const update=()=>{
      if(!c.plan?.goals.length)return;
      const s=entry.captionSession;
      const enabled=s?.phase==='listening'&&s.assist&&(!s.participation||s.participation.snapshot.phase==='closed');
      const open=c.plan.goals.filter(g=>g.status!=='achieved'),goal=c.plan.goals.find(g=>g.key===c.focus);
      const cue=enabled&&c.cue,match=cue&&open.find(g=>g.key===cue.key);
      c.shortcut.hidden=false;
      const alert=open.length&&(match||cue?.wrap);
      c.shortcut.textContent=alert?(cue.wrap?'Wrap up · '+open.length+' open':'Topic match'):open.length?open.length+' open':'All done';
      c.shortcut.dataset.alert=alert?'yes':'no';
      if(c.drawn!==cue){
        c.prompt.replaceChildren();c.drawn=cue;
        if(open.length&&(match||cue?.wrap)){
          c.prompt.append(node('strong',null,match?'Possible topic match':'Before you wrap up · '+open.length+' open'),
            node('p',null,match?match.text:open.map(g=>g.text).join(' · ')));
          if(match)c.prompt.append(node('p',null,cue.tip));
          if(match&&match!==goal)c.prompt.append(action('Focus here',()=>{if(!c.pending){c.focus=match.key;c.method=null;paint();}}));
          c.prompt.append(action('Dismiss reminder',()=>{c.cue=null;update();}));
        }
      }
      const wait=enabled&&(!s.receipts.some(r=>r.speaker==='remote_audio')||(s.receipts.at(-1)?.seq||0)<=s.lastSuggestionSeq);
      const exhausted=enabled&&s.suggestionAttempts>=2;
      c.ask.hidden=!enabled||!!c.reply||goal.status==='achieved'||exhausted&&!c.pending;
      c.ask.disabled=!enabled||wait||s.busy||exhausted||Date.now()<s.nextSuggestionAt||!!s.voiceTurn;
      c.ask.textContent=c.pending?'Preparing suggestion…':'Suggest for this objective';
      c.hint.textContent=!enabled?'For private AI suggestions, enable captions and response suggestions with everyone’s agreement. Automatic Agent participation must be off.':
        c.pending?'Checking the latest captions and selected approach…':c.reply?'Nothing is spoken or shared. Edits stay here until the call or captions end.':
        exhausted?'Both suggestion requests are used. You can still track objectives.':
        goal.status==='achieved'?'Choose an open objective for another suggestion.':
        wait?'Waiting for new caller captions.':Date.now()<s.nextSuggestionAt?'A short wait is required between suggestions.':
        'Send the focused objective, selected approach and recent captions to your configured AI for one private suggestion. '+(2-s.suggestionAttempts)+' of 2 requests left.';
    };
    if(c.needsPaint||!box.childElementCount){c.needsPaint=false;paint();}else update();
    return box;
  }
  function renderIncomingCanvas(entry,info){
    const id=info.public_id,contact=callerContact(info);
    const waiting=entry.phase==='ringing'&&pending.get(id)===entry;
    title.textContent=waiting?'Incoming call':'Connecting';
    const identity=node('div','vp3-call-identity'),controls=node('div','vp3-call-controls');
    identity.append(node('strong',null,info.connected_phone?callPeerName(info):contact?.name||callPeerName(info)));
    const review=node('section','vp3-call-sheet'),options=node('section','vp3-call-sheet');
    const add=(label,key,fn,primary=false)=>{
      const btn=button(label,event=>{
        if(event.isTrusted&&canvasEntry===entry&&incomingReview(entry)&&pending.get(id)===entry&&!callBusy&&!setupPending)void fn();
      },'vp3-phone-button'+(primary?' vp3-phone-primary':''));
      btn.dataset.phoneFocusKey='review-'+key;btn.disabled=!waiting||callBusy||setupPending>0||!positive(context.conversation_id);controls.append(btn);
    };
    if(waiting){
      add('Answer','answer',()=>acceptCall(id),true);
      if(info.incoming_routing_available){
        add('Send to Agent','agent',()=>routeIncoming(entry,'agent'));
        add('Send to voicemail','voicemail',()=>routeIncoming(entry,'voicemail'));
      }else add('Decline','decline',()=>declineCall(id));
    }
    canvasTools.replaceChildren(identity,controls);
    review.append(node('h3',null,contact?'Saved contact':info.caller_familiar?'Seen in recent calls':'Caller details'));
    if(contact&&!info.connected_phone)review.append(node('p',null,info.peer_e164));
    const line=state?.numbers.find(n=>Number(n.id)===entry.session.numberId);
    if(line)review.append(node('p',null,[line.agent_name,line.phone_e164].filter(Boolean).join(' · ')));
    const privateLine=waiting&&state?.training_private===true&&!stateError&&!deferredContext&&!info.connected_phone
      &&Number(info.number_id)===entry.session.numberId&&Number(info.agent_id)===Number(line?.agent_id)
      &&Number(info.conversation_id)===context.conversation_id&&positive(context.conversation_id)&&/^\+[1-9]\d{7,14}$/.test(info.peer_e164);
    if(privateLine){
      const item=state.calls_to_return?.find(row=>Number(row.number_id)===entry.session.numberId&&row.peer_e164===info.peer_e164&&positive(row.attempts));
      if(item)review.append(node('p',null,['Open callback',item.attempts===1?'1 missed call':item.attempts+' missed calls',displayTime(item.scheduled_at)].filter(Boolean).join(' · ')));
    }
    if(entry.routeError)review.append(node('p','vp3-phone-processing-error',entry.routeError));
    options.append(node('h3',null,waiting?'How to handle this call':'Connecting your audio…'),
      node('p',null,waiting?'Answer connects your microphone. Captions and Agent assistance stay off until you choose them.':'Your live call controls will appear when connected.'));
    if(waiting&&info.incoming_routing_available)options.append(node('p',null,'Send to Agent asks your Agent to answer. Send to voicemail lets the caller leave a message. Neither option opens your microphone.'));
    canvas.replaceChildren(review,options);
  }
  function renderCanvas(){
    const candidate=active||pending.values().next().value;
    canvasLink.hidden=!canvasAvailable(candidate)&&!incomingReview(candidate);
    if(!canvasEntry&&incomingReview(candidate)){canvasLink.textContent='Review caller';canvasLink.setAttribute('aria-label','Review caller');}
    else if(!canvasEntry){canvasLink.textContent='Live call';canvasLink.setAttribute('aria-label','Open live call canvas');}
    if(!canvasEntry)return;
    const entry=canvasEntry;
    if(!opened||!canvasAvailable(entry)&&!incomingReview(entry)){hideCanvas();return;}
    const id=entry.info.public_id,info={...entry.info,...state?.calls?.find(c=>c.public_id===id)};
    const contact=callerContact(info),session=entry.captionSession,participation=session?.participation;
    const present=participation&&participation.snapshot.phase!=='closed';
    const valid=()=>canvasEntry===entry&&canvasAvailable(entry);
    panel.classList.add('is-live-canvas');title.textContent='Live call';
    canvasLink.textContent='Phone';canvasLink.setAttribute('aria-label','Back to Phone');
    tabs.hidden=true;canvas.hidden=canvasTools.hidden=false;
    for(const section of Object.values(sections))section.hidden=true;
    if(incomingReview(entry)){renderIncomingCanvas(entry,info);return;}
    const name=node('strong',null,info.connected_phone===true?callPeerName(info):contact?.name||callPeerName(info)),elapsed=node('time');
    const identity=node('div','vp3-call-identity');
    identity.append(name,elapsed);
    const captionClock=node('span','vp3-call-time-left');
    const updateClock=()=>{
      const now=Date.now();
      elapsed.textContent=callDuration(Math.max(0,Math.floor((now-entry.connectedAt)/1000)));
      if(session?.phase==='listening'){
        const left=Math.max(0,Math.ceil((session.deadline-now)/1000));
        captionClock.textContent='Captions · '+callDuration(left)+' left';
        captionClock.classList.toggle('is-ending',left<=15);
      }
    };
    updateClock();clearInterval(canvasClock);canvasClock=setInterval(updateClock,1000);
    const controls=node('div','vp3-call-controls');
    const add=(label,key,action,cls='')=>{
      const control=button(label,event=>{if(event.isTrusted&&valid())action();},'vp3-phone-button '+cls);
      control.dataset.phoneFocusKey='live-'+key;controls.append(control);return control;
    };
    const muted=entry.call.isMuted?.()===true;
    add(muted?'Unmute':'Mute','mute',()=>void continuityControl('mute',id,!muted)).setAttribute('aria-pressed',String(muted));
    add('Keypad','keys',()=>{entry.canvasKeys=!entry.canvasKeys;render();if(entry.canvasKeys)body.scrollTop=0;}).setAttribute('aria-expanded',String(Boolean(entry.canvasKeys)));
    add('Hang up','end',()=>void continuityControl('hangup',id),'vp3-phone-danger');
    if(session){
      const stop=add('Stop captions','stop',()=>{
        if(entry.captionSession===session){stopRemoteCaptions(entry);render();}
      },'vp3-call-stop');
      stop.setAttribute('aria-label','Stop captions and Agent assistance');
      if(session.phase==='listening')stop.append(captionClock);
    }
    if(present||session?.voiceTurn)add('Take over','takeover',()=>{
      if(present)participation.stop();
      if(entry.captionSession?.voiceTurn)takeOverVoice(entry);
      render();
    },'vp3-phone-primary');
    canvasTools.replaceChildren(identity,controls);
    const main=node('div','vp3-call-live'),secondary=node('div','vp3-call-side');
    if(entry.canvasKeys){
      const keys=node('div','vp3-phone-callbar-keypad');
      for(const digit of '123456789*0#'){
        const key=button(digit,event=>{if(event.isTrusted&&valid()&&entry.canvasKeys)void continuityControl('digits',id,undefined,digit);});
        key.setAttribute('aria-label','Send tone '+digit);key.dataset.phoneFocusKey='live-key-'+digit;keys.append(key);
      }
      main.append(keys);
    }
    const details=node('section','vp3-call-sheet vp3-call-brief');
    const line=(state?.numbers||[]).find(n=>Number(n.id)===Number(entry.session.numberId));
    const facts=[entry.incoming?'Incoming':'Outgoing',!info.connected_phone&&contact&&info.peer_e164,line?.agent_name,line?.phone_e164,
      info.recording_enabled===true?'Recording requested':''].filter(Boolean);
    details.append(node('h3',null,'Call details'),node('p',null,facts.join(' · ')));
    renderQuestionPreparation(details,info.question_preparation);
    renderPrivateBrief(details,entry);
    const status=node('div','vp3-call-mode');
    status.append(node('span',null,muted?'Muted':'Connected'),
      node('span',null,session?.phase==='listening'?'Captions on':session?'Starting captions':'Captions off'),
      node('span',null,present?'Agent · '+displayState(participation.snapshot.phase):session?.voiceTurn?'Agent voice turn':'Human control'));
    main.append(status);
    const coach=liveCoach(entry,status,identity);
    renderRemoteCaptions(main,entry,true);
    if(!main.querySelector('.vp3-phone-live-caption')){
      main.append(node('p','vp3-phone-meta','Live captions are unavailable for this call. You can still use the call controls and private notes.'));
    }
    // Keep the most recent exchange visible before the optional setup controls.
    const transcript=main.querySelector('.vp3-phone-caption-lines');
    if(transcript){
      const panel=main.querySelector('.vp3-phone-live-caption');
      panel.insertBefore(transcript,panel.firstChild);
    }
    secondary.append(details);
    renderCallResearch(secondary,info,entry,generation);
    renderCallCompanion(secondary,info,generation);
    if(!entry.notesPanel||!canvas.contains(entry.notesPanel)){
      const notes=canvasNotes(entry);
      if(coach)status.after(coach);
      canvas.replaceChildren(main,secondary);
      secondary.insertBefore(notes,details.nextSibling);
    }else{
      // Keep the editor mounted during caption updates and polling (including mobile IME).
      const side=entry.notesPanel.parentNode;
      if(coach&&coach.parentNode===canvas.firstChild){
        const host=canvas.firstChild;
        for(const child of [...host.children])if(child!==coach)child.remove();
        while(main.firstChild!==status)coach.before(main.firstChild);
        coach.before(status);host.append(...main.childNodes);
      }else{
        if(coach)status.after(coach);
        canvas.firstChild.replaceWith(main);
      }
      for(const item of [...side.children])if(item!==entry.notesPanel)item.remove();
      side.insertBefore(details,entry.notesPanel);side.append(...secondary.childNodes);
    }
  }

  function open(source=document.activeElement){
    clearReview();hideCanvas();
    if(disposed||!authorized)return;
    opener=source;opened=true;appHelp.hidden=true;layer.hidden=false;document.body.classList.add('vp3-phone-open');
    document.querySelectorAll('[data-phone-workspace-toggle]').forEach(item=>item.setAttribute('aria-expanded','true'));renderCallBar();
    render();panel.focus({preventScroll:true});void refresh();
  }
  function close(){
    if(windowOwner&&!disposed&&authorized)return;
    clearReview();hideCanvas();
    clearGreeting();
    clearManagedReview();
    if(connectedDraft)connectedDraft.confirmed=false;
    clearPlaceDialer();
    opened=false;renderDecision();layer.hidden=true;document.body.classList.remove('vp3-phone-open');
    document.querySelectorAll('[data-phone-workspace-toggle]').forEach(item=>item.setAttribute('aria-expanded','false'));
    renderCallBar();
    if(opener?.isConnected)opener.focus({preventScroll:true});
  }
  function selectTab(key,focus=false){
    if(!tabNames[key])return;if(activeTab==='voicemail'&&key!=='voicemail')clearGreeting();activeTab=key;
    for(const name of Object.keys(tabNames)){const selected=name===key;tabButtons[name].setAttribute('aria-selected',String(selected));tabButtons[name].tabIndex=selected?0:-1;sections[name].hidden=!selected;}
    if(focus)tabButtons[key].focus();
  }
  function listEmpty(host,message){host.append(node('p','vp3-phone-empty',message));}
  function replacePhoneContent(host,...contents){
    const previous=[...host.childNodes],playing=[...host.querySelectorAll('audio')].filter(audio=>!audio.paused),nextAudio=contents.flatMap(content=>[...(content.querySelectorAll?.('audio')||[])]);
    host.append(...contents);
    for(const audio of playing){const replacement=nextAudio.find(next=>next.dataset.phoneRecordingKey===audio.dataset.phoneRecordingKey&&next.src===audio.src);if(replacement){replacement.replaceWith(audio);audioNodes.delete(replacement);nextAudio.splice(nextAudio.indexOf(replacement),1);}}
    for(const child of previous)child.remove();
  }
  function render(){
    const callAttention=attention();
    window.dispatchEvent(new CustomEvent('vp3:phone-attention-changed',{detail:callAttention}));
    const focused=document.activeElement,barFocused=callbar.contains(focused),focusKey=layer.contains(focused)||barFocused?focused?.dataset?.phoneFocusKey:'',selection=focusKey&&'selectionStart' in focused?[focused.selectionStart,focused.selectionEnd]:null,scroll=body.scrollTop;
    updateNotice();
    renderConnections();renderContacts();renderCalls();renderVoicemails();renderCards();selectTab(activeTab);renderCallBar();renderCanvas();displayReview();renderDecision();
    updateAppButton();
    for(const audio of [...audioNodes])if(!audio.isConnected){try{audio.pause();audio.removeAttribute('src');audio.load();}catch(_){}audioNodes.delete(audio);}
    if(opened&&focusKey){const replacement=[...layer.querySelectorAll('[data-phone-focus-key]')].find(item=>item.dataset.phoneFocusKey===focusKey&&!item.closest('[hidden]'));if(replacement&&!replacement.disabled&&replacement!==document.activeElement){replacement.focus({preventScroll:true});if(selection)try{replacement.setSelectionRange(...selection);}catch(_){}}}
    body.scrollTop=scroll;
    if(barFocused&&focusKey&&!callbar.hidden)callbar.querySelector('[data-phone-focus-key="'+focusKey+'"]')?.focus({preventScroll:true});
    if(deferredContext&&!active&&!pending.size&&!callBusy&&!setupPending)queueMicrotask(()=>{
      if(!deferredContext||active||pending.size||callBusy||setupPending||disposed)return;
      const next=deferredContext;deferredContext=null;contextChanged(next);
    });
  }
  function renderCallBar(){
    const entry=active||pending.values().next().value,remote=remoteView()?remoteState().attention:null,g=generation;
    callbar.hidden=Boolean(windowOwner||opened||disposed||!authorized||!entry&&!remote&&!callBusy&&!setupPending);
    if(callbar.hidden){callbar.replaceChildren();return;}
    const id=remote?.call_id||entry?.info.public_id||'',ringing=Boolean(remote?.incoming||entry&&pending.has(id)),phase=remote?.phase||entry?.phase;
    const heading=node('div','vp3-phone-callbar-heading'),copy=node('div'),status=node('strong',null,ringing?'Incoming call':phase==='active'?'Call connected':'Connecting call…');status.setAttribute('role','status');
    copy.append(status,node('span',null,remote?.caller||entry&&callPeerName(entry.info)||'Starting phone call'));
    const show=button('Open Phone',()=>{open();selectTab('connections');});show.dataset.phoneFocusKey='callbar-open';heading.append(copy,show);
    const controls=node('div','vp3-phone-callbar-controls');
    const action=(label,fn,key,cls)=>{const b=button(label,event=>{if(event.isTrusted&&current(g))void fn();},cls);b.dataset.phoneFocusKey='callbar-'+key;controls.append(b);return b;};
    if(ringing){
      action('Answer',()=>remote?continuity.control('answer',id):acceptCall(id),'answer','vp3-phone-button vp3-phone-primary');
      action('Decline',()=>remote?continuity.control('decline',id):declineCall(id),'decline','vp3-phone-button');
      if(!remote&&incomingReview(entry))action('Review caller',()=>showCanvas(entry),'review','vp3-phone-button');
    }else if(id){
      const muted=remote?remoteState().muted:entry?.call?.isMuted?.()===true;
      const mute=action(muted?'Unmute':'Mute',()=>remote?continuity.control('mute',id,!muted):continuityControl('mute',id,!muted),'mute','vp3-phone-button');mute.setAttribute('aria-pressed',String(muted));
      const keypad=action('Keypad',()=>{callbarKeypad=!callbarKeypad;renderCallBar();},'keypad','vp3-phone-button');keypad.disabled=phase!=='active';keypad.setAttribute('aria-expanded',String(callbarKeypad));
      action('Hang up',()=>remote?continuity.control('hangup',id):continuityControl('hangup',id),'hangup','vp3-phone-button vp3-phone-danger');
    }else action('Cancel',()=>stopDevice('Call canceled.'),'cancel','vp3-phone-button vp3-phone-danger');
    if(!remote&&canvasAvailable(entry))action('Live call',()=>showCanvas(entry),'canvas','vp3-phone-button vp3-phone-primary');
    const contents=[heading,controls];
    if(callbarKeypad&&!ringing&&phase==='active'){
      const keys=node('div','vp3-phone-callbar-keypad');keys.setAttribute('aria-label','Call keypad');
      for(const digit of ['1','2','3','4','5','6','7','8','9','*','0','#']){
        const key=button(digit,event=>{if(event.isTrusted&&current(g))void(remote?continuity.control('digits',id,digit):continuityControl('digits',id,undefined,digit));});
        key.setAttribute('aria-label','Send tone '+digit);key.dataset.phoneFocusKey='callbar-tone-'+(digit==='*'?'star':digit==='#'?'hash':digit);keys.append(key);
      }contents.push(keys);
    }
    callbar.replaceChildren(...contents);
  }
  function remoteControls(host,callId){
    const s=remoteState(),a=s.attention;if(!a||a.call_id!==callId)return false;
    const controls=node('div','vp3-phone-remote-controls');
    const control=(label,action,muted)=>{const b=button(label,()=>void continuity.control(action,callId,muted));b.disabled=a.busy&&action!=='hangup';controls.append(b);};
    if(a.incoming){control('Answer','answer');control('Decline','decline');}
    else{control('Hang up','hangup');control(s.muted?'Unmute':'Mute','mute',!s.muted);}
    controls.append(button(s.location==='page'?'Show call controls':'Open calling window',()=>s.location==='page'?void continuity.control('show',callId):continuity.focus({agent_id:a.agent_id,conversation_id:a.conversation_id})));host.append(controls);return true;
  }
  function renderRemotePhone(host){
    const s=remoteState();
    if(s.error)host.append(node('p','vp3-phone-continuity-note vp3-phone-continuity-error',s.error));
    if(!remoteView())return;
    host.append(node('p','vp3-phone-continuity-note',s.location==='page'?'Browser calling is handled in another VP3 tab. Keep that tab open.':'Calls stay in the separate Phone window while you browse. Keep that window open.'));
    if(s.everConnected&&!s.reachable)host.append(node('p','vp3-phone-continuity-note','Calling window status is unconfirmed. Open the window to check the current call.'));
    const a=s.attention;if(!a)return;
    const card=node('section','vp3-phone-remote-call');card.append(node('strong',null,a.incoming?'Incoming call':a.phase==='active'?'Call connected':'Call connecting'),node('p',null,a.caller));
    remoteControls(card,a.call_id);host.append(card);
  }
  function renderConnections(){
    const renderGeneration=generation,host=node('div');
    renderRemotePhone(host);
    if(!state){listEmpty(host,viewScopeUnavailable?'This page has no calling context. Your personal calling window stays connected.':initialState?'Loading assigned phone connections…':'Phone connections are unavailable.');if(viewScopeUnavailable&&remoteView())host.append(button('Open calling window',()=>continuity.focus(context)));replacePhoneContent(sections.connections,...host.childNodes);return;}
    const label=node('label','vp3-phone-field','Phone number'),select=node('select');select.setAttribute('aria-label','Selected phone number');select.dataset.phoneFocusKey='number';
    for(const number of state.numbers){const option=node('option',null,number.phone_e164+(number.agent_name?' · '+number.agent_name:''));option.value=String(number.id);select.append(option);}
    select.value=String(state.selected_number_id||'');select.disabled=Boolean(stateError||active||callBusy||setupPending||pending.size||remoteState().attention);
    select.addEventListener('change',async()=>{const g=renderGeneration;if(!current(g))return;const id=Number(select.value);select.disabled=true;try{await api('select_number',{number_id:id},'POST',g);if(!current(g))return;clearGreeting();voicemailDraft=null;stopDevice('Phone number changed. Enable calls for this number.');await refresh();}catch(error){if(current(g))say(error.message);}finally{if(current(g))render();}});
    label.append(select);host.append(label);
    const names=state.caller_names;
    if(names?.available){
      const label=node('label','vp3-phone-check'),toggle=node('input');toggle.type='checkbox';toggle.checked=names.enabled===true;
      toggle.addEventListener('change',async()=>{
        if(!current(renderGeneration))return;
        toggle.disabled=true;
        try{await api('set_caller_names',{enabled:toggle.checked,revision:names.revision},'POST',renderGeneration);}
        catch(error){if(current(renderGeneration))say(error.phonePublicMessage||'Could not save the caller name setting.');}
        finally{if(current(renderGeneration))await refresh();}
      });
      label.append(toggle,node('span',null,'Speak saved caller names when Agent Voice is on'));host.append(label);
    }
    const remoteRegistered=remoteView()&&remoteState().registered;
    const connection=node('div','vp3-phone-connection');connection.append(node('strong',null,remoteRegistered?(remoteState().location==='page'?'Another tab is ready for incoming calls':'Calling window ready for incoming calls'):deviceSession?.phase==='registered'?'Browser ready for incoming calls':deviceSession?'Connecting browser…':'Browser calls are off'));
    const accountCalling=state.browser_calling?.available===true;
    const enable=button(accountCalling?(state.browser_calling.enabled?'Turn off browser calls':'Turn on browser calls'):remoteRegistered||deviceSession?'Turn off browser calls':remoteView()?'Show call controls':'Enable calls in this browser',async()=>{
      if(accountCalling){await saveBrowserCalling(!state.browser_calling.enabled);return;}
      if(remoteView()){
        if(remoteRegistered)await continuity.control('disable',remoteState().attention?.call_id||null);
        else if(remoteState().reachable)await continuity.control('show',remoteState().attention?.call_id||null);
        else continuity.focus(context);
        return;
      }
      if(deviceSession){
        registrationPreference(deviceSession.numberId,false);
        stopDevice('Browser calls are off.');
      }else{
        try{
          const session=await enableDevice();
          if(sessionCurrent(session))registrationPreference(session.numberId,true);
        }catch{}
      }
    });enable.disabled=callingSettingBusy||(!accountCalling&&!remoteRegistered&&!deviceSession&&(!canCall()||Boolean(voiceArm?.pending)));connection.append(enable);host.append(connection);
    if(!windowOwner&&continuity){
      const popout=button('Open calling window',event=>{
        if(!event.isTrusted||!current(renderGeneration)||active||pending.size||callBusy||setupPending||remoteState().attention)return;
        continuity.focus(context,()=>{if(deviceSession){registrationPreference(deviceSession.numberId,false);stopDevice('Enable calls in the separate calling window.');}});
      });popout.disabled=Boolean(active||pending.size||callBusy||setupPending||remoteState().attention||remoteState().registered&&remoteState().location==='page');host.append(popout);
      host.append(node('p','vp3-phone-meta','Optional: use a separate window to keep calls connected while navigating to other pages. Choose it before starting a call.'));
    }
    if(deferredContext&&(active||pending.size))host.append(node('p','vp3-phone-meta','This call stays with its original Chat. New calls will use the Chat you selected after it ends.'));
    if(windowReview?.kind==='owner_test'){
      const review=node('section','vp3-phone-remote-call');review.append(node('strong',null,'Personal phone test call'),node('p',null,'Call the private number saved in your account.'));
      review.append(button('Call my saved phone',()=>void placeCall(windowReview.to_number,{ownerPhoneRevision:windowReview.owner_phone_revision})));host.append(review);
    }
    if(state.operator_live?.voice_available===true&&window.VP3OperatorVoiceMixerV1?.create){
      const arm=button(deviceSession?.voiceMixer?'Agent voice path prepared':voiceArm?'Disable prepared Agent voice':'Prepare Agent voice for browser calls',event=>void toggleVoiceArm(event,renderGeneration));
      arm.disabled=Boolean(deviceSession||active||callBusy||setupPending||pending.size||voiceArm?.pending);
      arm.dataset.phoneFocusKey='operator-voice-arm';
      host.append(arm,node('p','vp3-phone-meta','Optional: prepare Agent voice before enabling browser calls. After connecting, choose reviewed responses or explicitly enable conversation mode. Human audio stays in control.'));
    }
    if(!chatEligible()){host.append(node('p','vp3-phone-empty','Open an owner Chat conversation to make or accept a call.'));const link=node('a','vp3-phone-report','Open Chat');link.href=new URL('chat.php',new URL(config.urlbase||'/',location.origin)).href;host.append(link);}
    if(connectedDraft)renderConnectedDial(host,renderGeneration);
    const draft=placeDialDraft;
    const dial=node('form','vp3-phone-dial'),dialLabel=node('label','vp3-phone-field','Dial a phone number'),input=node('input');
    input.type='tel';input.autocomplete='tel';input.placeholder='+16025550123';input.required=true;input.maxLength=20;
    input.pattern='\\+[1-9][0-9]{7,14}';input.setAttribute('aria-label','Phone number to call');input.dataset.phoneFocusKey='dial';input.value=dialDraft;
    const place=draft?node('strong',null,draft.name):null;
    if(place){place.hidden=dialDraft!==draft.number;host.append(place);}
    const callbackLine=draft?.callback&&originalLine(draft.callback);
    if(draft?.callback){
      host.append(node('p','vp3-phone-meta',callbackLine?'Call '+draft.name+' from '+callbackLine.phone_e164:'The original phone line is no longer assigned to this account.'));
      if(callbackLine&&Number(selectedNumber()?.id)!==draft.callback.number_id)host.append(node('p','vp3-phone-meta','Choose '+callbackLine.phone_e164+' in Phone number above to continue.'));
    }
    if(draft?.callback)renderCallbackPreparation(host,draft.preparation);
    if(draft?.callback)input.readOnly=true;
    input.addEventListener('input',()=>{dialDraft=input.value.slice(0,20);if(place)place.hidden=dialDraft!==draft.number;});
    dialLabel.append(input);
    const send=node('button','vp3-phone-button vp3-phone-primary',remoteView()?(remoteState().location==='page'?'Review in calling tab':'Review in Phone window'):'Call');send.type='submit';send.disabled=Boolean(draft?.callback&&(!callbackLine||Number(selectedNumber()?.id)!==draft.callback.number_id))||!canCall()||Boolean(active||callBusy||setupPending||pending.size||remoteState().attention);dial.append(dialLabel,send);
    if(enabled(selectedNumber()?.recording_enabled)&&state.recording_readiness?.ready!==false){
      const recordLabel=node('label','vp3-phone-check vp3-phone-record'),record=node('input');record.type='checkbox';record.checked=recordThisCall;record.dataset.phoneFocusKey='record-call';record.addEventListener('change',()=>{if(current(renderGeneration))recordThisCall=record.checked;});recordLabel.append(record,node('span',null,'Record this call'));dial.append(recordLabel,node('p','vp3-phone-empty vp3-phone-record','The person you call hears a recording notice. Your saved after-call settings control transcripts and reports.'));
    }
    let confirmedNumber=null;
    if(draft)send.addEventListener('click',event=>{
      confirmedNumber=event.isTrusted&&!send.disabled&&input.validity.valid?input.value:null;
    });
    dial.addEventListener('submit',event=>{
      event.preventDefault();
      const confirmed=confirmedNumber===input.value;
      confirmedNumber=null;
      if(!current(renderGeneration)||draft&&(!confirmed||placeDialDraft!==draft||send.disabled))return;
      const options={record:recordThisCall};
      if(draft?.callback&&(!originalLine(draft.callback)||Number(selectedNumber()?.id)!==draft.callback.number_id)){say('Select the original phone line to return this call.');return;}
      if(draft?.callback)options.callbackLine=draft.callback.number_id;
      if(draft&&input.value===draft.number)options.placeName=draft.name;
      void placeCall(input.value,options);
    });
    if(!connectedDraft)host.append(dial);
    if(document.getElementById('chatThread')){
      host.append(button('My phone in Chat',event=>{if(event.isTrusted){close();void openOwnerSetup();}}));
      const link=node('a','vp3-phone-report','Connected-phone calling');
      const target=new URL('phone-tracking.php',new URL(config.urlbase||'/',location.origin));
      if(target.origin===location.origin&&!target.username&&!target.password){target.searchParams.set('profile','managed');link.href=target.href;host.append(link);}
    }
    if(state.training_private&&selectedNumber()){
      const training=node('a','vp3-phone-report','Specialist Training');
      const target=new URL('specialist-training.php',new URL(config.urlbase||'/',location.origin));
      target.searchParams.set('number_id',selectedNumber().id);training.href=target.href;
      training.target='_blank';training.rel='noopener';host.append(training);
    }
    renderCurrentCall(host);renderPolicy(host);replacePhoneContent(sections.connections,...host.childNodes);
  }
  function renderConnectedDial(host,g){
    const draft=connectedDraft;if(!draft)return;
    const card=node('section','vp3-phone-call');card.dataset.connectedPhoneCall='1';
    card.append(node('strong',null,'Call '+draft.name),node('p','vp3-phone-meta',draft.masked+' · Shared assigned line'),
      node('p','vp3-phone-empty','One browser call, up to three minutes. Voice charges may apply. The phone’s current permissions, hours and limits will be checked. Recording and AI processing are off.'));
    const label=node('label','vp3-phone-check'),confirm=node('input');confirm.type='checkbox';confirm.checked=draft.confirmed;
    confirm.disabled=Boolean(active||callBusy||setupPending||pending.size);label.append(confirm,node('span',null,'Place one call to this connected phone'));
    const call=button('Call connected phone',event=>{
      if(!event.isTrusted||!current(g)||connectedDraft!==draft||!draft.confirmed||!canCall()||active||callBusy||setupPending||pending.size)return;
      draft.confirmed=false;void placeCall('',{connected:draft});
    },'vp3-phone-button vp3-phone-primary');
    const update=()=>{call.disabled=!draft.confirmed||!canCall()||Boolean(active||callBusy||setupPending||pending.size);};
    confirm.addEventListener('change',()=>{draft.confirmed=confirm.checked;update();});update();
    const cancel=button('Close connected phone setup',()=>{if(connectedDraft===draft){connectedDraft=null;render();}});
    cancel.disabled=Boolean(active||callBusy||setupPending||pending.size);card.append(label,call,cancel);
    const review=node('a','vp3-phone-report','Review a Twilio managed callback');
    const target=new URL('phone-tracking.php',new URL(config.urlbase||'/',location.origin));
    if(target.origin===location.origin&&!target.username&&!target.password&&publicId(draft.device_id)){
      target.searchParams.set('device_id',draft.device_id);target.searchParams.set('profile','managed');review.href=target.href;card.append(review);
    }
    host.append(card);
  }
  function clearPlaceDialer(){
    if(!placeDialDraft)return;
    placeDialDraft=null;dialDraft='';recordThisCall=false;
  }
  function openPlaceDialer(number,name,source=document.activeElement){
    if(!authorized||disposed||typeof number!=='string'||!/^\+[1-9][0-9]{7,14}$/.test(number)
        ||typeof name!=='string'||!name.trim()||name.length>200)return false;
    if(active||callBusy||setupPending||pending.size||remoteState().attention){
      open(source);say('Finish the current phone call first.');return false;
    }
    connectedDraft=null;windowReview=null;recordThisCall=false;
    placeDialDraft={number,name};dialDraft=number;
    selectTab('connections');open(source);return true;
  }
  async function openBriefCallback(review,name,source,binding){
    const g=generation;
    const available=()=>current(g)&&authorized&&context.ready&&context.conversation_id===binding.conversation_id
      &&context.agent_id===binding.agent_id&&Number(config.owner_id)===binding.owner_id
      &&!active&&!callBusy&&!setupPending&&!pending.size&&!remoteState().attention;
    if(!available())return false;
    await refresh();
    if(!available()||stateError||!originalLine(review))return false;
    if(Number(selectedNumber()?.id)!==review.number_id){
      await api('select_number',{number_id:review.number_id},'POST',g);
      if(!available())return false;
      if(config.global_surface){try{localStorage.setItem('vp3-browser-calls-selected.'+config.owner_id,String(review.number_id));}catch(_){}}
      await refresh();
    }
    if(!available()||stateError||!originalLine(review)||Number(selectedNumber()?.id)!==review.number_id)return false;
    if(!openPlaceDialer(review.peer,name,source))return false;
    placeDialDraft.callback={number_id:review.number_id,phone_e164:review.phone_e164,agent_id:review.agent_id};
    render();return true;
  }
  function openConnectedPhone(device,source=document.activeElement){
    if(!authorized||disposed||!document.getElementById('phone-workspace'))return false;
    if(active||callBusy||setupPending||pending.size){open(source);say('Finish the current phone call first.');return false;}
    const p=device?.communication,link=device?.agent_chat;
    if(device?.status!=='approved'||!publicId(device.id)||p?.call_permission_saved!==true||!publicId(p.profile_id)
      ||!Number.isSafeInteger(p.revision)||p.revision<1||!Number.isSafeInteger(p.phone_revision)||p.phone_revision<1
      ||!Number.isSafeInteger(link?.conversation_id)||link.conversation_id<1||!Number.isSafeInteger(link.agent_id)||link.agent_id<0)return false;
    clearPlaceDialer();
    contextChanged({conversation_id:link.conversation_id,agent_id:link.agent_id,ready:true});
    connectedDraft={device_id:device.id,profile_id:p.profile_id,profile_revision:p.revision,phone_revision:p.phone_revision,
      name:text(device.name||'connected phone').slice(0,80),masked:text(p.phone_masked||'Private number').slice(0,30),confirmed:false};
    open(source);selectTab('connections');render();return true;
  }

  function normalizePolicy(raw={}){
    const modules=['basic','qa','actions','decisions','followup'];
    return {enabled:raw.enabled===true,retain_audio:raw.retain_audio===true,transcribe:raw.transcribe===true,analyze:raw.analyze===true,modules:Array.isArray(raw.modules)?raw.modules.filter(value=>modules.includes(value)):[...modules]};
  }
  function renderPolicy(host){
    if(state.recording_readiness?.ready===false){host.append(node('p','vp3-phone-empty','Phone recordings need the Cloud database upgrade. Ask an administrator to run upgrade.php, then retry.'));return;}
    const number=selectedNumber();if(!number)return;const g=generation,key=String(number.id);let draft=policyDrafts.get(key);
    if(!draft||!draft.dirty){draft={values:normalizePolicy(state.post_call_policy),dirty:false};policyDrafts.set(key,draft);}
    const form=node('form','vp3-phone-policy');form.append(node('h3',null,'After calls'),node('p','vp3-phone-empty','Recording plays a spoken disclosure. Choose what to save and include in your Chat reports.'));
    form.append(node('p','vp3-phone-worker-status',recordingWorkerStatus(state.processing_worker)));
    const fields={enabled:'Enable Cloud transcription and analysis for recorded calls',retain_audio:'Keep call recordings',transcribe:'Create transcripts',analyze:'Create a call report'};
    for(const [name,labelText] of Object.entries(fields)){
      const label=node('label','vp3-phone-check'),input=node('input');input.type='checkbox';input.dataset.phoneFocusKey='policy-'+name;input.checked=draft.values[name];input.addEventListener('change',()=>{if(current(g)){draft.values[name]=input.checked;draft.dirty=true;}});label.append(input,node('span',null,labelText));form.append(label);
    }
    const modules=node('fieldset','vp3-phone-modules');modules.append(node('legend',null,'Report sections'));
    const moduleLabels={basic:'Summary',qa:'Questions and answers',actions:'Actions',decisions:'Decisions',followup:'Follow-up'};
    for(const [value,labelText] of Object.entries(moduleLabels)){
      const label=node('label','vp3-phone-check'),input=node('input');input.type='checkbox';input.dataset.phoneFocusKey='module-'+value;input.checked=draft.values.modules.includes(value);input.addEventListener('change',()=>{if(!current(g))return;draft.values.modules=draft.values.modules.filter(item=>item!==value);if(input.checked)draft.values.modules.push(value);draft.dirty=true;});label.append(input,node('span',null,labelText));modules.append(label);
    }
    form.append(modules,node('p','vp3-phone-empty','Uses Cloud speech and your account AI route. Automatic processing allows 60 audio minutes per hour; longer transcripts remain available in Transcription.'));
    const save=node('button','vp3-phone-button','Save after-call settings');save.type='submit';form.append(save);form.addEventListener('submit',async event=>{
      event.preventDefault();if(!current(g)||Number(selectedNumber()?.id)!==Number(number.id))return;save.disabled=true;
      try{const result=await api('save_recording_policy',{number_id:Number(number.id),...draft.values},'POST',g);if(!current(g)||policyDrafts.get(key)!==draft)return;state.post_call_policy=normalizePolicy(result.policy);draft.values=normalizePolicy(result.policy);draft.dirty=false;say('After-call settings saved.');render();}catch(error){if(current(g))say(error.message);}finally{if(current(g))save.disabled=false;}
    });host.append(form);
  }
  function renderCurrentCall(host){
    for(const entry of pending.values())host.append(callCard(entry.info,entry));
    if(active)host.append(callCard(active.info,active));
    else if(state?.active_call&&!pending.size)host.append(callCard(state.active_call));
  }
  function autoCallPolicy(contact){
    const book=state?.auto_call,number=selectedNumber();
    if(book?.available!==true||book.execution_enabled!==false||!Array.isArray(book.policies)||!number)return null;
    const policy=book.policies.slice(0,250).find(p=>p?.contact_id===Number(contact.id)&&p.number_id===Number(number.id)&&p.agent_id===Number(number.agent_id));
    if(!policy||policy.execution_enabled!==false||policy.recording_required!==true||policy.transcription_required!==true||
      !Number.isSafeInteger(policy.revision)||policy.revision<0||typeof policy.enabled!=='boolean'||typeof policy.can_enable!=='boolean'||
      !['off','saved','blocked','needs_review'].includes(policy.state)||typeof policy.reason!=='string'||
      typeof policy.destination_e164!=='string'||typeof policy.line_e164!=='string'||
      policy.line_e164!==number.phone_e164||!policy.settings)return null;
    return policy;
  }
  function autoCallKey(policy){return policy.agent_id+':'+policy.number_id+':'+policy.contact_id;}
  function autoCallEditor(contact,policy){
    const draft=autoCallDraft,g=generation,key=autoCallKey(policy);
    const form=node('form','vp3-phone-auto-call-form');form.noValidate=true;
    form.setAttribute('aria-label','Agent Auto Call settings for '+(contact.name||contact.phone_e164));
    const changed=draft.revision!==policy.revision||draft.destination!==policy.destination_e164||draft.line!==policy.line_e164;
    form.append(node('strong',null,'Agent Auto Call'));
    form.append(node('p','vp3-phone-empty','Calling hours and limits for Operator schedules and enabled call agendas. Operator identifies itself and requests recording and transcription consent when the call is answered.'));
    form.append(node('p','vp3-phone-auto-call-target','From '+policy.line_e164+' · '+(selectedNumber()?.agent_name||'Assigned Agent')+'\nTo '+(policy.destination_e164||'No valid primary number')));
    if(policy.state==='needs_review')form.append(node('p','vp3-phone-processing-error','The previously authorized contact or line changed. Review the numbers before saving again.'));
    if(policy.reason)form.append(node('p','vp3-phone-empty',policy.reason));
    if(changed)form.append(node('p','vp3-phone-processing-error','This permission changed while you were editing. Cancel and reopen before saving.'));
    const checkLabel=node('label','vp3-phone-check'),check=node('input');check.type='checkbox';check.checked=draft.enabled;
    check.disabled=draft.saving||changed||(!policy.can_enable&&!policy.enabled);
    check.dataset.phoneFocusKey='auto-call-enable-'+key;
    check.addEventListener('change',()=>{if(current(g)&&autoCallDraft===draft&&!draft.saving){draft.enabled=check.checked;draft.feedback='';}});
    checkLabel.append(check,node('span',null,'Allow Agent Auto Call'));form.append(checkLabel);
    const fields=node('div','vp3-phone-auto-call-fields');
    const definitions=[
      ['timezone','Calling time zone','text',null,null,1],
      ['window_start','Earliest call (local time)','time',null,null,60],
      ['window_end','Latest call (local time)','time',null,null,60],
      ['max_calls_per_day','Maximum calls per day','number',1,3,1],
      ['min_gap_minutes','Minimum minutes between calls','number',60,10080,1],
      ['max_duration_seconds','Maximum call duration (minutes)','number',1,15,1]
    ];
    for(const [name,title,type,min,max,step] of definitions){
      const label=node('label','vp3-phone-field',title),input=node('input');input.type=type;input.required=true;
      input.dataset.phoneFocusKey='auto-call-'+name+'-'+key;input.disabled=draft.saving||changed;
      if(type==='number'){input.min=String(min);input.max=String(max);input.step=String(step);}
      if(type==='time')input.step=String(step);
      if(name==='timezone'){input.maxLength=80;input.placeholder='America/Phoenix';}
      input.value=String(name==='max_duration_seconds'?Number(draft.settings[name])/60:draft.settings[name]??'');
      input.addEventListener('input',()=>{if(current(g)&&autoCallDraft===draft&&!draft.saving){
        draft.settings[name]=type==='number'?(input.value===''?null:Number(input.value)*(name==='max_duration_seconds'?60:1)):input.value;
        draft.feedback='';
      }});
      label.append(input);fields.append(label);
    }
    form.append(fields,node('p','vp3-phone-empty','Calling window applies each day in the selected time zone. Limits are stored here; they do not start calls.'));
    if(draft.feedback){const message=node('p','vp3-phone-processing-error',draft.feedback);message.setAttribute('role','status');form.append(message);}
    const actions=node('div','vp3-phone-actions'),save=node('button','vp3-phone-button vp3-phone-primary','Save Auto Call permissions');save.type='submit';save.disabled=draft.saving||changed;
    save.dataset.phoneFocusKey='auto-call-save-'+key;
    const cancel=button('Cancel',()=>{if(current(g)&&autoCallDraft===draft&&!draft.saving){autoCallDraft=null;render();}});cancel.disabled=draft.saving;
    actions.append(save,cancel);form.append(actions);
    form.addEventListener('submit',async event=>{
      event.preventDefault();
      if(!event.isTrusted||!current(g)||autoCallDraft!==draft||draft.saving||changed||autoCallKey(autoCallPolicy(contact)||{})!==key)return;
      const fresh=autoCallPolicy(contact);
      if(!fresh||fresh.revision!==draft.revision||fresh.destination_e164!==draft.destination||fresh.line_e164!==draft.line)return;
      if(draft.enabled&&!fresh.can_enable){draft.feedback=fresh.reason||'Calling prerequisites are unavailable.';render();return;}
      draft.saving=true;draft.feedback='';render();
      try{
        const result=await api('save_auto_call_policy',{contact_id:Number(contact.id),number_id:policy.number_id,expected_revision:draft.revision,enabled:draft.enabled,
          expected_destination:draft.destination,expected_line:draft.line,settings:draft.settings},'POST',g);
        if(!current(g)||autoCallDraft!==draft)return;
        if(fetching)await fetching;if(!current(g)||autoCallDraft!==draft)return;
        if(result.policy?.contact_id!==Number(contact.id)||result.policy?.number_id!==policy.number_id||result.policy?.execution_enabled!==false||
          result.policy?.enabled!==draft.enabled)throw new Error('The authorization save could not be confirmed. Reopen its current settings.');
        if(state?.auto_call?.available&&Array.isArray(state.auto_call.policies)){
          state.auto_call.policies=state.auto_call.policies.map(item=>item.contact_id===Number(contact.id)&&item.number_id===policy.number_id?result.policy:item);
        }
        autoCallDraft=null;say(draft.enabled?'Auto Call permission saved.':'Auto Call permission revoked.');render();void refresh();
      }catch(error){if(current(g)&&autoCallDraft===draft)draft.feedback=error.message;}
      finally{if(current(g)&&autoCallDraft===draft){draft.saving=false;render();}}
    });
    return form;
  }
  function operatorAppointment(raw){
    if(!raw||!positive(raw.event_id)||raw.execution_enabled!==false||typeof raw.title!=='string'||raw.title.length>380
      ||typeof raw.label!=='string'||raw.label.length>160||!Number.isFinite(Date.parse(raw.start_at))||!Number.isFinite(Date.parse(raw.end_at))||Date.parse(raw.end_at)<=Date.parse(raw.start_at))return null;
    const href=safeUrl(raw.url);if(!href)return null;const u=new URL(href);
    if(!u.pathname.endsWith('/calendar-event.php')||u.searchParams.get('id')!==String(raw.event_id)||u.hash||[...u.searchParams.keys()].length!==1)return null;
    return {...raw,url:href};
  }
  function operatorPlanModel(raw,policy){
    if(!raw||raw.contact_id!==policy.contact_id||raw.number_id!==policy.number_id||raw.revision!==policy.revision||
      raw.coverage!=='cloud_calendar_only'||raw.execution_enabled!==false||!Array.isArray(raw.slots)||raw.slots.length>3)return null;
    const existing=raw.existing===null?null:operatorAppointment(raw.existing);
    if(raw.existing!==null&&!existing||existing&&raw.slots.length)return null;
    const seen=new Set();
    for(const slot of raw.slots){
      if(!Number.isSafeInteger(slot?.start_epoch)||slot.start_epoch<1||slot.start_epoch%900!==0||
        !Number.isSafeInteger(slot.duration_seconds)||slot.duration_seconds<60||slot.duration_seconds>600||
        slot.duration_seconds%60!==0||typeof slot.label!=='string'||!slot.label||slot.label.length>160||
        typeof slot.timezone!=='string'||slot.timezone!==policy.settings.timezone||seen.has(slot.start_epoch))return null;
      seen.add(slot.start_epoch);
    }
    return {...raw,existing};
  }
  async function readOperatorPlan(contact,policy,g){
    const draft={key:autoCallKey(policy),revision:policy.revision,loading:true,saving:false,plan:null,selection:null,feedback:''};
    calendarDraft=draft;render();
    try{
      const response=await api('operator_calendar_preview',{contact_id:policy.contact_id,number_id:policy.number_id,expected_revision:policy.revision},'GET',g);
      if(!current(g)||calendarDraft!==draft)return;
      const fresh=autoCallPolicy(contact);
      if(!fresh||fresh.state!=='saved'||fresh.revision!==draft.revision||autoCallKey(fresh)!==draft.key){calendarDraft=null;return;}
      const plan=operatorPlanModel(response.plan,fresh);if(!plan)throw new Error('The suggested calling times could not be verified.');
      draft.plan=plan;draft.selection=plan.slots[0]?.start_epoch??null;
    }catch(error){if(current(g)&&calendarDraft===draft)draft.feedback=error.message;}
    finally{if(current(g)&&calendarDraft===draft){draft.loading=false;render();}}
  }
  function operatorCalendarEditor(contact,policy){
    const g=generation,draft=calendarDraft,key=autoCallKey(policy);
    const panel=node('section','vp3-phone-auto-call-form');
    panel.setAttribute('aria-label','Plan a phone call');
    panel.append(node('strong',null,'Plan a phone appointment'),node('p','vp3-phone-empty','Suggested times use your contact calling window and Cloud Calendar, including bookings and recurring events. Other calendars and the contact’s availability are not checked. Saving creates a reminder only; it does not dial or invite the contact.'));
    if(draft.loading)panel.append(node('p','vp3-phone-empty','Checking Cloud Calendar…'));
    if(draft.feedback){const status=node('p','vp3-phone-processing-error',draft.feedback);status.setAttribute('role','status');panel.append(status);}
    if(draft.plan?.existing){
      panel.append(node('p',null,draft.plan.existing.title),node('p','vp3-phone-meta',draft.plan.existing.label));
      const link=node('a','vp3-phone-report','Open Calendar appointment');link.href=draft.plan.existing.url;panel.append(link);
    }else if(draft.plan&&!draft.plan.slots.length)panel.append(node('p','vp3-phone-empty','No available time was found in the next seven days.'));
    else if(draft.plan){
      const fields=node('fieldset','vp3-phone-modules');fields.append(node('legend',null,'Suggested calling times'));
      for(const slot of draft.plan.slots){
        const label=node('label','vp3-phone-check'),radio=node('input');radio.type='radio';radio.name='operator-call-slot';radio.value=String(slot.start_epoch);
        radio.checked=draft.selection===slot.start_epoch;radio.disabled=draft.saving;
        radio.dataset.phoneFocusKey='operator-slot-'+slot.start_epoch;
        radio.addEventListener('change',()=>{if(current(g)&&calendarDraft===draft&&!draft.saving){draft.selection=slot.start_epoch;}});
        label.append(radio,node('span',null,slot.label));fields.append(label);
      }
      panel.append(fields);
      const save=button('Save Calendar appointment',async event=>{
        const slot=draft.plan.slots.find(item=>item.start_epoch===draft.selection),fresh=autoCallPolicy(contact);
        if(!event.isTrusted||!current(g)||calendarDraft!==draft||draft.saving||!slot||
          !fresh||fresh.state!=='saved'||fresh.revision!==draft.revision||autoCallKey(fresh)!==key)return;
        draft.saving=true;draft.feedback='';render();
        try{
          const response=await api('save_operator_calendar',{contact_id:policy.contact_id,number_id:policy.number_id,expected_revision:draft.revision,
            start_epoch:slot.start_epoch,duration_seconds:slot.duration_seconds},'POST',g);
          if(!current(g)||calendarDraft!==draft)return;
          const appointment=operatorAppointment(response.appointment);if(!appointment)throw new Error('Calendar save could not be confirmed. Refresh the plan before trying again.');
          draft.plan={...draft.plan,slots:[],existing:appointment};draft.selection=null;
          say('Phone appointment saved to Calendar. No call was placed.');
        }catch(error){if(current(g)&&calendarDraft===draft)draft.feedback=error.message;}
        finally{if(current(g)&&calendarDraft===draft){draft.saving=false;render();}}
      });save.disabled=draft.saving||draft.selection===null;save.dataset.phoneFocusKey='operator-calendar-save';panel.append(save);
    }
    const actions=node('div','vp3-phone-actions');
    const refreshPlan=button('Refresh suggestions',event=>{if(event.isTrusted&&current(g)&&calendarDraft===draft&&!draft.saving&&!draft.loading)void readOperatorPlan(contact,policy,g);});
    refreshPlan.disabled=draft.saving||draft.loading;actions.append(refreshPlan);
    const closePlan=button('Close plan',()=>{if(current(g)&&calendarDraft===draft&&!draft.saving){calendarDraft=null;render();}});
    closePlan.disabled=draft.saving;actions.append(closePlan);panel.append(actions);
    return panel;
  }
  const admissionPurposes={follow_up:'Agreed follow-up conversation',appointment:'Confirm an existing appointment',requested_check_in:'Recipient-requested check-in'};
  const admissionLabels={owner_policy:'Owner permission',recipient_review:'Recorded do-not-call request',calling_window:'Calling hours',daily_limit:'Known daily attempts',minimum_gap:'Time between calls',phone_idle:'Existing phone sessions',cloud_calendar:'Cloud Calendar',recipient_verification:'Agreement on the call',spend_and_dispatch:'Autonomous execution'};
  const admissionStates={not_recorded:'Not recorded',owner_attested:'Owner attested',cleared:'Review cleared',expired:'Expired',review_required:'Review required',withdrawn:'Recipient opted out'};
  function admissionModel(raw,policy){
    if(!raw||raw.contact_id!==policy.contact_id||raw.number_id!==policy.number_id||raw.policy_revision!==policy.revision||
      raw.destination_e164!==policy.destination_e164||raw.line_e164!==policy.line_e164||raw.execution_enabled!==false||
      !Number.isSafeInteger(raw.consent_revision)||raw.consent_revision<0||!Object.hasOwn(admissionStates,raw.consent_state)||
      (raw.purpose!==''&&!Object.hasOwn(admissionPurposes,raw.purpose))||
      !['can_attest','can_clear','can_withdraw','local_checks_pass'].every(key=>typeof raw[key]==='boolean')||
      !Number.isFinite(Date.parse(raw.checked_at))||!Array.isArray(raw.gates)||raw.gates.length!==Object.keys(admissionLabels).length)return null;
    const ids=new Set();
    for(const gate of raw.gates){
      if(!gate||!Object.hasOwn(admissionLabels,gate.id)||ids.has(gate.id)||!['pass','blocked','unverified','off'].includes(gate.status)||
        typeof gate.detail!=='string'||gate.detail.length>600)return null;
      ids.add(gate.id);
    }
    if(raw.gates.find(g=>g.id==='spend_and_dispatch')?.status!=='off'||
      raw.gates.find(g=>g.id==='recipient_verification')?.status!=='unverified')return null;
    return raw;
  }
  async function readAdmission(contact,policy,g){
    const draft={key:autoCallKey(policy),revision:policy.revision,destination:policy.destination_e164,line:policy.line_e164,
      loading:true,saving:false,model:null,purpose:'follow_up',attested:false,withdraw:false,feedback:''};
    admissionDraft=draft;render();
    try{
      const result=await api('operator_admission_preview',{contact_id:policy.contact_id,number_id:policy.number_id,expected_revision:policy.revision},'GET',g);
      if(!current(g)||admissionDraft!==draft)return;
      const fresh=autoCallPolicy(contact);
      if(!fresh||autoCallKey(fresh)!==draft.key||fresh.revision!==draft.revision||fresh.destination_e164!==draft.destination||fresh.line_e164!==draft.line){admissionDraft=null;return;}
      const model=admissionModel(result.readiness,fresh);if(!model)throw new Error('Auto Call readiness could not be verified.');
      draft.model=model;if(model.purpose)draft.purpose=model.purpose;
    }catch(error){if(current(g)&&admissionDraft===draft)draft.feedback=error.message;}
    finally{if(current(g)&&admissionDraft===draft){draft.loading=false;render();}}
  }
  function admissionEditor(contact,policy){
    const draft=admissionDraft,g=generation,key=autoCallKey(policy),panel=node('section','vp3-phone-auto-call-form');
    panel.setAttribute('aria-label','Autonomous call readiness');
    panel.append(node('strong',null,'Auto Call readiness'),node('p','vp3-phone-empty','Review the permissions for this contact and line. The Cloud worker checks these permissions again before dialing from a call agenda or assigned schedule.'));
    if(draft.loading)panel.append(node('p','vp3-phone-meta','Checking current permission and known call limits…'));
    if(draft.feedback){const p=node('p','vp3-phone-processing-error',draft.feedback);p.setAttribute('role','status');panel.append(p);}
    const model=draft.model;
    async function save(decision,event){
      const fresh=autoCallPolicy(contact);
      if(!event.isTrusted||!current(g)||admissionDraft!==draft||draft.saving||!model||!fresh||autoCallKey(fresh)!==key||
        fresh.revision!==draft.revision||fresh.destination_e164!==draft.destination||fresh.line_e164!==draft.line)return;
      if(decision==='attest'&&(!draft.attested||!model.can_attest||!Object.hasOwn(admissionPurposes,draft.purpose)))return;
      if(decision==='clear'&&!model.can_clear||decision==='withdraw'&&(!model.can_withdraw||!draft.withdraw))return;
      draft.saving=true;draft.feedback='';render();
      try{
        const result=await api('save_operator_consent',{contact_id:policy.contact_id,number_id:policy.number_id,expected_revision:draft.revision,
          expected_consent_revision:model.consent_revision,expected_destination:draft.destination,expected_line:draft.line,
          decision,...(decision==='attest'?{purpose:draft.purpose,recipient_agreement_attested:true}:{})},'POST',g);
        if(!current(g)||admissionDraft!==draft)return;
        const latest=autoCallPolicy(contact),next=latest&&admissionModel(result.readiness,latest);
        if(!next||decision==='withdraw'&&next.consent_state!=='withdrawn'||decision==='attest'&&next.consent_state!=='owner_attested')
          throw new Error('Consent review result could not be verified. Refresh before another action.');
        draft.model=next;draft.attested=false;draft.withdraw=false;
        draft.feedback=decision==='withdraw'?'Recipient opt-out saved for this destination across your Agents.':decision==='clear'?'Consent review cleared.':'Owner attestation saved. No call was placed.';
      }catch(error){if(current(g)&&admissionDraft===draft)draft.feedback=error.message;}
      finally{if(current(g)&&admissionDraft===draft){draft.saving=false;render();}}
    }
    if(model){
      panel.append(node('p','vp3-phone-meta','From '+model.line_e164+' · To '+model.destination_e164));
      panel.append(node('p',null,'Optional agreement note: '+admissionStates[model.consent_state]));
      if(model.expires_at&&model.consent_state==='owner_attested')panel.append(node('p','vp3-phone-meta','Expires '+displayTime(model.expires_at)));
      panel.append(node('p','vp3-phone-meta','Snapshot checked '+displayTime(model.checked_at)+'. Refresh to re-evaluate.'));
      appendDispatchStatus(panel);
      const checks=node('dl','vp3-phone-call-details');
      for(const gate of model.gates){const row=node('div');row.append(node('dt',null,admissionLabels[gate.id]),node('dd',null,({pass:'Local check passed',blocked:'Blocked',unverified:'Not verified',off:'Disabled'}[gate.status])+'. '+gate.detail));checks.append(row);}
      panel.append(node('p','vp3-phone-meta','Outgoing contact calls use your assigned schedule or enabled call agenda and Auto Call settings. A connected phone is not required. Phone Tracking calls use that phone’s separate permissions.'));
      panel.append(checks);
      if(model.can_attest){
        const label=node('label','vp3-phone-field','Agreed purpose'),select=node('select');select.setAttribute('aria-label','Agreed purpose');select.dataset.phoneFocusKey='admission-purpose-'+key;
        for(const [id,title] of Object.entries(admissionPurposes)){const opt=node('option',null,title);opt.value=id;select.append(opt);}select.value=draft.purpose;select.disabled=draft.saving;
        select.addEventListener('change',event=>{if(current(g)&&admissionDraft===draft){draft.purpose=select.value;draft.attested=false;render();}});label.append(select);panel.append(label);
        const checkLabel=node('label','vp3-phone-check'),check=node('input');check.type='checkbox';check.checked=draft.attested;check.disabled=draft.saving;
        check.dataset.phoneFocusKey='admission-attest-'+key;
        check.addEventListener('change',event=>{if(event.isTrusted&&current(g)&&admissionDraft===draft){draft.attested=check.checked;render();}});
        checkLabel.append(check,node('span',null,'The recipient affirmatively agreed to an AI-initiated call for this purpose, including AI disclosure, recording and transcription.'));panel.append(checkLabel);
        const attest=button('Save recipient agreement review',event=>void save('attest',event));attest.disabled=draft.saving||!draft.attested;attest.dataset.phoneFocusKey='admission-save-'+key;panel.append(attest);
      }
      if(model.can_clear){const clear=button('Clear my consent review',event=>void save('clear',event));clear.disabled=draft.saving;panel.append(clear);}
      if(model.can_withdraw){
        const label=node('label','vp3-phone-check'),check=node('input');check.type='checkbox';check.checked=draft.withdraw;check.disabled=draft.saving;check.dataset.phoneFocusKey='admission-optout-'+key;
        check.addEventListener('change',event=>{if(event.isTrusted&&current(g)&&admissionDraft===draft){draft.withdraw=check.checked;render();}});
        label.append(check,node('span',null,'The recipient withdrew permission or asked not to receive automated calls to this number.'));panel.append(label);
        const withdraw=button('Save recipient opt-out',event=>void save('withdraw',event),'vp3-phone-button vp3-phone-danger');withdraw.disabled=draft.saving||!draft.withdraw;panel.append(withdraw,node('p','vp3-phone-meta','Opt-out blocks the destination across your Agents and cannot be cleared by a new owner attestation.'));
      }
    }
    const actions=node('div','vp3-phone-actions');
    const update=button('Refresh readiness',event=>{if(event.isTrusted&&current(g)&&admissionDraft===draft&&!draft.saving&&!draft.loading)void readAdmission(contact,policy,g);});update.disabled=draft.saving||draft.loading;actions.append(update);
    const close=button('Close readiness',()=>{if(current(g)&&admissionDraft===draft&&!draft.saving){admissionDraft=null;render();}});close.disabled=draft.saving;actions.append(close);panel.append(actions);
    return panel;
  }
  function contactRow(contact){
    const renderGeneration=generation;
    const row=node('article','vp3-phone-row'),details=node('div','vp3-phone-row-copy');details.append(node('strong',null,contact.name||contact.phone_e164),node('span',null,contact.phone_e164));
    const favorite=button(contact.favorite?'★':'☆',async()=>{const g=renderGeneration;if(!current(g))return;favorite.disabled=true;try{await api('favorite',{contact_id:Number(contact.id),favorite:!contact.favorite},'POST',g);if(current(g))await refresh();}catch(error){if(current(g))say(error.message);}finally{if(current(g))favorite.disabled=false;}});favorite.setAttribute('aria-label',(contact.favorite?'Remove favorite ':'Favorite ')+(contact.name||contact.phone_e164));favorite.setAttribute('aria-pressed',String(Boolean(contact.favorite)));
    if(contact.relationship)details.append(node('span',null,contact.relationship));
    const edit=button('Edit',()=>{if(current(renderGeneration))void openPhoneContact(Number(contact.id));});edit.setAttribute('aria-label','Edit contact '+(contact.name||contact.phone_e164));edit.disabled=Boolean(autoCallDraft||calendarDraft||stateError);
    const call=button('Call',()=>{if(current(renderGeneration))void placeCall(contact.phone_e164);});call.disabled=!canCall()||Boolean(active||callBusy||setupPending||pending.size);row.append(details,favorite,edit,call);
    if(reviewAllowed()&&selectedNumber()&&!active&&!pending.size&&!edit.disabled)
      row.append(button('Prepare call',event=>{if(event.isTrusted&&current(renderGeneration))void openReview(null,contact);}));
    const policy=autoCallPolicy(contact);if(!policy)return row;
    const wrap=node('div','vp3-phone-contact-with-policy'),key=autoCallKey(policy);wrap.append(row);
    const openEditor=button('Agent Auto Call · '+({off:'Off',saved:'Permission saved',blocked:'Blocked',needs_review:'Review required'}[policy.state]),event=>{
      if(!event.isTrusted||!current(renderGeneration)||!positive(context.conversation_id)||autoCallDraft?.saving||calendarDraft||admissionDraft)return;
      const fresh=autoCallPolicy(contact);if(!fresh||autoCallKey(fresh)!==key)return;
      if(autoCallDraft?.key===key){autoCallDraft=null;render();return;}
      if(autoCallDraft)return;
      const settings={...fresh.settings};
      if(fresh.revision===0){try{settings.timezone=Intl.DateTimeFormat().resolvedOptions().timeZone||settings.timezone;}catch(_){}}
      autoCallDraft={key,revision:fresh.revision,enabled:fresh.enabled,destination:fresh.destination_e164,line:fresh.line_e164,settings,saving:false,feedback:''};render();
    });
    openEditor.setAttribute('aria-label','Agent Auto Call for '+(contact.name||contact.phone_e164));
    openEditor.setAttribute('aria-expanded',String(autoCallDraft?.key===key));openEditor.dataset.phoneFocusKey='auto-call-open-'+key;
    openEditor.disabled=!positive(context.conversation_id)||Boolean(autoCallDraft&&autoCallDraft.key!==key)||Boolean(autoCallDraft?.saving)||Boolean(calendarDraft||admissionDraft);
    wrap.append(openEditor);
    if(autoCallDraft?.key===key)wrap.append(autoCallEditor(contact,policy));
    if(policy.state==='saved'){
      const planner=button('Plan a call',event=>{
        const fresh=autoCallPolicy(contact);
        if(!event.isTrusted||!current(renderGeneration)||autoCallDraft||calendarDraft||admissionDraft||!fresh||fresh.state!=='saved'||autoCallKey(fresh)!==key||!positive(context.conversation_id))return;
        void readOperatorPlan(contact,fresh,renderGeneration);
      });
      planner.setAttribute('aria-label','Plan a call with '+(contact.name||contact.phone_e164));planner.dataset.phoneFocusKey='operator-plan-'+key;
      planner.disabled=Boolean(autoCallDraft||calendarDraft||admissionDraft)||!positive(context.conversation_id);wrap.append(planner);
      if(calendarDraft?.key===key)wrap.append(operatorCalendarEditor(contact,policy));
    }
    if(state?.operator_admission_available===true&&policy.revision>0){
      const readiness=button('Auto Call readiness',event=>{
        const fresh=autoCallPolicy(contact);
        if(event.isTrusted&&current(renderGeneration)&&!autoCallDraft&&!calendarDraft&&!admissionDraft&&fresh&&autoCallKey(fresh)===key&&fresh.revision>0)
          void readAdmission(contact,fresh,renderGeneration);
      });
      readiness.setAttribute('aria-label','Auto Call readiness for '+(contact.name||contact.phone_e164));readiness.dataset.phoneFocusKey='admission-open-'+key;
      readiness.disabled=Boolean(autoCallDraft||calendarDraft||admissionDraft)||!positive(context.conversation_id);wrap.append(readiness);
      if(admissionDraft?.key===key)wrap.append(admissionEditor(contact,policy));
    }
    return wrap;
  }
  function renderContacts(){
    const host=sections.contacts;host.replaceChildren();if(!state){listEmpty(host,'Phone contacts are unavailable.');return;}
    if(state.contacts_readiness?.ready===false){listEmpty(host,'Phone contacts need the Cloud database upgrade. Ask an administrator to run upgrade.php, then retry.');host.append(button('Retry',()=>void refresh()));return;}
    if(phoneContactDraft){renderPhoneContact(host);return;}
    const tools=node('div','vp3-phone-contact-toolbar'),search=node('input');search.type='search';search.placeholder='Search contacts';search.setAttribute('aria-label','Search phone contacts');search.dataset.phoneFocusKey='contact-search';search.value=contactQuery;
    const add=button('+ Contact',()=>void openPhoneContact(0),'vp3-phone-button vp3-phone-primary');add.disabled=state.contact_details_ready!==true||Boolean(stateError||autoCallDraft||calendarDraft);const scan=node('a','vp3-phone-button','Scan a business card');scan.href=new URL('companion-tools.php?mode=scan',new URL(config.urlbase||'/',location.origin)).href;const share=node('a','vp3-phone-button','Show my contact QR');
    share.href=new URL('my-contact-qr.php',scan.href).href;
    tools.append(search,add,scan,share);host.append(tools);
    const insights=insightsEntry('contacts');if(insights&&!autoCallDraft&&!calendarDraft&&!admissionDraft)host.append(insights);
    if(state.contact_details_ready===false)host.append(node('p','vp3-phone-empty','Run the Cloud database upgrade to add contacts and save private notes.'));
    if(state.auto_call?.available===false)host.append(node('p','vp3-phone-empty','Auto Call preferences are unavailable. Run the Cloud database upgrade if needed. Manual calling is unchanged.'));
    else if(state.auto_call?.available===true&&!positive(context.conversation_id))host.append(node('p','vp3-phone-empty','Open a saved private Chat to change Auto Call permissions.'));
    if(autoCallDraft&&!state.contacts.some(contact=>{const policy=autoCallPolicy(contact);return policy&&autoCallKey(policy)===autoCallDraft.key;}))autoCallDraft=null;
    if(calendarDraft&&!state.contacts.some(contact=>{const policy=autoCallPolicy(contact);return policy?.state==='saved'&&autoCallKey(policy)===calendarDraft.key&&policy.revision===calendarDraft.revision;}))calendarDraft=null;
    if(admissionDraft&&(state.operator_admission_available!==true||!state.contacts.some(contact=>{const p=autoCallPolicy(contact);return p&&autoCallKey(p)===admissionDraft.key&&p.revision===admissionDraft.revision&&p.destination_e164===admissionDraft.destination&&p.line_e164===admissionDraft.line;})))admissionDraft=null;
    const results=node('div','vp3-phone-contact-results');host.append(results);
    function fill(){results.replaceChildren();const query=contactQuery.trim().toLocaleLowerCase();const contacts=state.contacts.filter(item=>!query||(String(item.name)+' '+String(item.phone_e164)).toLocaleLowerCase().includes(query));
      const favoriteIds=new Set(state.favorites.map(item=>Number(item.id)));const favorites=contacts.filter(item=>item.favorite||favoriteIds.has(Number(item.id)));
      if(favorites.length){results.append(node('h3',null,'Favorites'));for(const item of favorites)results.append(contactRow({...item,favorite:true}));}
      results.append(node('h3',null,'Contacts'));for(const item of contacts.filter(item=>!favorites.includes(item)))results.append(contactRow(item));if(!contacts.length)listEmpty(results,'No matching phone contacts.');
    }
    if(autoCallDraft||calendarDraft||admissionDraft)search.disabled=true;
    search.addEventListener('input',()=>{if(autoCallDraft||calendarDraft||admissionDraft)return;contactQuery=search.value.slice(0,120);fill();});fill();
  }
  function phoneContactModel(raw){
    if(!raw||!positive(raw.id)||typeof raw.revision!=='string'||!/^[a-f0-9]{64}$/.test(raw.revision)
      ||typeof raw.name!=='string'||typeof raw.phone_e164!=='string'||typeof raw.relationship!=='string'||typeof raw.notes!=='string')return null;
    return {id:Number(raw.id),revision:raw.revision,name:text(raw.name).slice(0,120),phone:raw.phone_e164.slice(0,80),email:text(raw.email||'').slice(0,190),relationship:text(raw.relationship).slice(0,80),notes:text(raw.notes).slice(0,2000)};
  }
  function phoneScheduleModel(raw){
    if(!raw||!positive(raw.event_id)||raw.execution_enabled!==false||typeof raw.revision!=='string'||!/^[a-f0-9]{64}$/.test(raw.revision)
      ||!['none','daily','weekly'].includes(raw.recurrence)||typeof raw.date!=='string'||!/^\d{4}-\d{2}-\d{2}$/.test(raw.date)
      ||typeof raw.time!=='string'||!/^(?:[01]\d|2[0-3]):[0-5]\d$/.test(raw.time)||!Number.isSafeInteger(raw.duration_minutes)||raw.duration_minutes<1||typeof raw.editable!=='boolean'
      ||typeof raw.timezone!=='string'||raw.timezone.length>80||typeof raw.objectives!=='string'||typeof raw.next_label!=='string')return null;
    const href=safeUrl(raw.url);if(!href)return null;const url=new URL(href),expected=new URL('calendar-event.php',new URL(config.urlbase||'/',location.origin));
    if(url.pathname!==expected.pathname||url.searchParams.get('id')!==String(raw.event_id)||url.hash||[...url.searchParams.keys()].length!==1)return null;
    return {...raw,url:href,objectives:text(raw.objectives).slice(0,2000),next_label:text(raw.next_label).slice(0,160)};
  }
  function phoneScheduleBook(raw){
    if(!raw||typeof raw.available!=='boolean'||raw.execution_enabled!==false||!Array.isArray(raw.items)||raw.items.length>20)return null;
    const items=raw.items.map(phoneScheduleModel);if(items.some(item=>!item))return null;return {...raw,items};
  }
  async function loadPhoneContact(draft){
    const g=generation;draft.loading=true;draft.feedback='';render();
    try{
      const response=await api('phone_contact_detail',{contact_id:draft.id},'GET',g);
      if(!current(g)||phoneContactDraft!==draft)return;
      const model=phoneContactModel(response.contact),schedules=phoneScheduleBook(response.schedules);
      if(!model||model.id!==draft.id||!schedules)throw phoneError('Contact details could not be confirmed. Reload the contact.');
      draft.devices=Array.isArray(response.connected_phones)?response.connected_phones.filter(d=>publicId(d.id)&&typeof d.device_name==='string'):[];draft.deviceId=publicId(response.connected_phone_id)?response.connected_phone_id:'';
      draft.agenda=response.agenda||null;draft.editingAgenda=false;draft.model=model;draft.fields={...model};draft.editable=response.editable===true;draft.schedules=schedules;draft.dirty=false;draft.schedule=null;draft.cancelId=0;
    }catch(error){if(current(g)&&phoneContactDraft===draft)draft.feedback=error.phonePublicMessage||'Contact details could not be loaded. Retry.';}
    finally{if(current(g)&&phoneContactDraft===draft){draft.loading=false;render();}}
  }
  async function refreshPhoneContactSchedules(draft){
    if(!draft.id||draft.loading||draft.saving||draft.dirty||draft.schedule||draft.editingAgenda||draft.callSettings)return;
    if(draft.statusRequest)return draft.statusRequest;
    const g=generation;
    const work=(async()=>{
      try{
        const response=await api('phone_contact_detail',{contact_id:draft.id},'GET',g);
        if(!current(g)||phoneContactDraft!==draft||draft.loading||draft.saving||draft.dirty||draft.schedule||draft.editingAgenda)return;
        const schedules=phoneScheduleBook(response.schedules);
        if(Number(response.contact?.id)!==draft.id||!schedules)throw phoneError('Call status could not be confirmed.');
        draft.schedules=schedules;draft.statusError='';
      }catch(error){if(current(g)&&phoneContactDraft===draft)draft.statusError=error.phonePublicMessage||'Call status could not be refreshed. Retry to read the latest result.';}
    })();
    draft.statusRequest=work;
    try{await work;}finally{if(draft.statusRequest===work)draft.statusRequest=null;}
  }
  async function openPhoneContact(id){
    if(!current(generation)||!state||stateError||autoCallDraft||calendarDraft||phoneContactDraft?.saving)return;
    const draft={id,fields:{name:'',phone:'',email:'',relationship:'',notes:''},model:null,editable:state.contact_details_ready===true,dirty:false,loading:false,saving:false,feedback:'',schedules:null,schedule:null,cancelId:0};
    phoneContactDraft=draft;selectTab('contacts');render();if(id>0)await loadPhoneContact(draft);
  }
  function phoneDetailField(form,draft,key,labelText,type='text',limit=120){
    const label=node('label','vp3-phone-field',labelText),input=node(type==='textarea'?'textarea':'input');if(type!=='textarea')input.type=type;else input.rows=4;
    input.value=String(draft.fields[key]||'');input.maxLength=limit;input.disabled=draft.loading||draft.saving||!draft.editable;input.required=['name','phone'].includes(key);input.dataset.phoneFocusKey='contact-detail-'+key;
    if(key==='phone'){input.autocomplete='tel';input.placeholder='+1 602 555 0123';}
    if(key==='email')input.autocomplete='email';
    if(key==='name')input.autocomplete='name';if(key==='relationship')input.placeholder='Friend, family, colleague, client…';
    const g=generation;input.addEventListener('input',()=>{if(current(g)&&phoneContactDraft===draft&&!draft.saving){const firstChange=!draft.dirty;draft.fields[key]=input.value;draft.dirty=true;draft.feedback='';if(firstChange)render();}});label.append(input);form.append(label);
  }
  function renderPhoneAgenda(host,draft){
    const g=generation,fields=draft.agendaFields;
    const form=node('form','vp3-phone-agenda-form');
    form.append(node('h4',null,'Call agenda for '+draft.model.name));
    form.append(node('p','vp3-phone-empty','Add topics or questions you want Operator to discuss with this person. A saved agenda can be used once for an agreed follow-up or requested check-in.'));
    for(const [key,title] of [['topics','Conversation topics'],['questions','Specific questions']]){
      const label=node('label','vp3-phone-field',title),input=node('textarea');
      input.rows=3;input.maxLength=700;input.value=fields[key];input.disabled=draft.saving;input.dataset.phoneFocusKey='agenda-'+key;
      input.addEventListener('input',()=>{fields[key]=input.value;});label.append(input);form.append(label);
    }
    for(const [key,title] of [
      ['review_missed','Look for a missed one-time call with this contact to follow up on'],
      ['review_account','Privately review this contact’s relationship, notes and recent call outcomes for a useful reason'],
      ['enabled','Let Operator initiate calls when a reason and my Auto Call permissions are current']]){
      const label=node('label','vp3-phone-check'),input=node('input');input.type='checkbox';input.checked=fields[key];input.disabled=draft.saving;
      input.dataset.phoneFocusKey='agenda-'+key;input.addEventListener('change',()=>{fields[key]=input.checked;render();});
      label.append(input,node('span',null,title));form.append(label);
    }
    const line=Number(fields.number_id||state.selected_number_id);
    const number=(state.numbers||[]).find(item=>Number(item.id)===line);
    form.append(node('p','vp3-phone-empty','Calling line '+(number?.phone_e164||'unavailable')));
    const save=node('button','vp3-phone-button vp3-phone-primary','Save call agenda');save.type='submit';save.disabled=draft.saving||(!number&&fields.enabled)||Boolean(stateError);
    const cancel=button('Back to contact',()=>{draft.editingAgenda=false;draft.feedback='';render();});cancel.disabled=draft.saving;
    form.append(save,cancel);host.append(form);
    form.addEventListener('submit',async event=>{
      event.preventDefault();if(!current(g)||phoneContactDraft!==draft||draft.saving||(!number&&fields.enabled)||stateError)return;
      draft.saving=true;draft.feedback='';render();
      try{
        const result=await api('save_operator_agenda',{contact_id:draft.id,number_id:line,expected_revision:fields.revision,
          topics:fields.topics,questions:fields.questions,review_missed:fields.review_missed,review_account:fields.review_account,enabled:fields.enabled},'POST',g);
        if(!current(g)||phoneContactDraft!==draft)return;
        if(!result.agenda||result.agenda.revision!==fields.revision+1)throw phoneError('Reload the contact to confirm its call agenda.');
        draft.agenda=result.agenda;draft.editingAgenda=false;draft.feedback='Call agenda saved.';
      }catch(error){if(current(g)&&phoneContactDraft===draft)draft.feedback=error.phonePublicMessage||'Call agenda could not be saved.';}
      finally{if(current(g)&&phoneContactDraft===draft){draft.saving=false;render();}}
    });
  }
  function renderPhoneContact(host){
    const draft=phoneContactDraft,g=generation;
    if(draft.callSettings&&!autoCallDraft)draft.callSettings=false;
    const back=button('Back to contacts',()=>{if(current(g)&&phoneContactDraft===draft&&!draft.saving){phoneContactDraft=null;render();}});back.disabled=draft.saving;host.append(back,node('h3',null,draft.id?'Contact details':'New contact'));
    if(draft.loading){host.append(node('p','vp3-phone-empty','Loading contact…'));return;}
    if(draft.feedback){const message=node('p','vp3-phone-processing-error',draft.feedback);message.setAttribute('role','status');host.append(message);}
    if(draft.id&&!draft.model){host.append(button('Retry contact',()=>void loadPhoneContact(draft)));return;}
    if(draft.callSettings&&autoCallDraft){
      const policy=autoCallPolicy({id:draft.id});
      if(policy){host.append(autoCallEditor({id:draft.id,name:draft.model.name,phone_e164:draft.model.phone},policy),button('Back to scheduled call',()=>{if(!autoCallDraft?.saving){autoCallDraft=null;draft.callSettings=false;render();}}));return;}
    }
    if(draft.editingAgenda){renderPhoneAgenda(host,draft);return;}
    const form=node('form','vp3-phone-contact-editor');form.setAttribute('aria-label',draft.id?'Edit phone contact':'Add phone contact');
    phoneDetailField(form,draft,'name','Name');phoneDetailField(form,draft,'phone','Phone number','tel',80);phoneDetailField(form,draft,'email','Email','email',190);phoneDetailField(form,draft,'relationship','Relationship','text',80);phoneDetailField(form,draft,'notes','Private notes','textarea',2000);
    if(!draft.editable)form.append(node('p','vp3-phone-empty','Run the Cloud database upgrade to edit contact details.'));
    const actions=node('div','vp3-phone-actions'),save=node('button','vp3-phone-button vp3-phone-primary','Save contact');save.type='submit';save.disabled=!draft.editable||draft.saving||Boolean(stateError);actions.append(save);
    if(draft.id){const reload=button('Reload saved contact',()=>{if(current(g)&&phoneContactDraft===draft&&!draft.saving)void loadPhoneContact(draft);});reload.disabled=draft.saving;actions.append(reload);}
    form.append(actions);form.addEventListener('submit',async event=>{
      event.preventDefault();if(!current(g)||phoneContactDraft!==draft||draft.saving||!draft.editable||stateError)return;
      draft.saving=true;draft.feedback='';render();
      try{
        const result=await api('save_phone_contact',{contact_id:draft.id,expected_revision:draft.model?.revision||'',name:draft.fields.name,phone:draft.fields.phone,email:draft.fields.email,relationship:draft.fields.relationship,notes:draft.fields.notes},'POST',g);
        if(!current(g)||phoneContactDraft!==draft)return;const contact=phoneContactModel(result.contact);
        if(!contact||(draft.id&&contact.id!==draft.id))throw phoneError('The contact save could not be confirmed. Reload before trying again.');
        draft.id=contact.id;draft.model=contact;draft.fields={...contact};draft.dirty=false;say(result.created?'Contact added.':'Contact saved.');
        if(fetching)await fetching;if(!current(g)||phoneContactDraft!==draft)return;await refresh();if(current(g)&&phoneContactDraft===draft)await loadPhoneContact(draft);
      }catch(error){if(current(g)&&phoneContactDraft===draft)draft.feedback=error.phonePublicMessage||'The contact could not be saved. Retry when connected.';}
      finally{if(current(g)&&phoneContactDraft===draft){draft.saving=false;render();}}
    });host.append(form);
    if(!draft.id){host.append(node('p','vp3-phone-empty','Save the contact to add scheduled calls.'));return;}
    if(draft.agenda){
      const edit=button('Call agenda',()=>{draft.agendaFields={...draft.agenda};draft.editingAgenda=true;draft.feedback='';render();});
      edit.disabled=draft.saving||draft.dirty;host.append(edit);
    }
    if(draft.devices?.length||draft.deviceId){
      const label=node('label','vp3-phone-field','Connected phone'),select=node('select');
      select.dataset.phoneFocusKey='contact-linked-phone';
      const none=node('option',null,'No connected phone');none.value='';select.append(none);
      for(const device of draft.devices){const option=node('option',null,device.device_name);option.value=device.id;select.append(option);}
      if(draft.deviceId&&!draft.devices.some(device=>device.id===draft.deviceId)){
        const old=node('option',null,'Previously connected phone (unavailable)');old.value=draft.deviceId;select.append(old);
      }
      select.value=draft.deviceId;select.disabled=draft.dirty||draft.saving;
      select.addEventListener('change',async()=>{
        if(!current(g)||phoneContactDraft!==draft||draft.dirty||draft.saving)return;
        const deviceId=select.value;draft.saving=true;render();
        try{
          const result=await api('assign_contact_phone',{contact_id:draft.id,device_id:deviceId,expected_revision:draft.model.revision},'POST',g);
          if(result.assigned!==true)throw phoneError('The connected phone change could not be confirmed.');
          if(current(g)&&phoneContactDraft===draft){await loadPhoneContact(draft);await refresh();}
        }catch(error){if(current(g)&&phoneContactDraft===draft)draft.feedback=error.phonePublicMessage||'Could not assign the connected phone.';}
        finally{if(current(g)&&phoneContactDraft===draft){draft.saving=false;render();}}
      });
      label.append(select);host.append(label);
    }
    renderContactSchedules(host,draft,g);
    const calls=(state?.calls||[]).filter(call=>Number(call.contact_id)===draft.id||call.peer_e164===draft.model.phone).slice(0,5);
    host.append(node('h3',null,'Recent calls with this contact'));
    if(!calls.length)host.append(node('p','vp3-phone-empty','No calls in the recent history.'));
    for(const call of calls)host.append(node('p','vp3-phone-meta',[displayTime(call.created_at),displayState(call.state),callDuration(call.duration_seconds)].filter(Boolean).join(' · ')));
  }
  function nextCallMinute(timezone){
    try{
      const at=new Date(Math.ceil((Date.now()+60000)/60000)*60000);
      const parts=Object.fromEntries(new Intl.DateTimeFormat('en-US',{timeZone:timezone,year:'numeric',month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit',hourCycle:'h23'}).formatToParts(at).map(part=>[part.type,part.value]));
      return {date:parts.year+'-'+parts.month+'-'+parts.day,time:parts.hour+':'+parts.minute};
    }catch{return null;}
  }
  function newContactSchedule(raw=null){
    let timezone='UTC';try{const saved=localStorage.getItem('vp3-calendar-timezone.'+config.owner_id);if(saved){new Intl.DateTimeFormat('en-US',{timeZone:saved});timezone=saved;}else timezone=Intl.DateTimeFormat().resolvedOptions().timeZone||timezone;}catch(_){try{timezone=Intl.DateTimeFormat().resolvedOptions().timeZone||'UTC';}catch{}}
    timezone=raw?.timezone||timezone;const soon=nextCallMinute(timezone)||nextCallMinute('UTC');
    const mutation=globalThis.crypto?.randomUUID?.()||Date.now().toString(36)+'-'+Math.random().toString(36).slice(2)+'-'+Math.random().toString(36).slice(2);
    return {event_id:raw?.event_id||0,expected_revision:raw?.revision||'',mutation_id:'phone-schedule-'+mutation,
      operator_call:raw?['assigned','review'].includes(raw.operator_assignment):true,assignment_revision:Number.isSafeInteger(raw?.assignment_revision)?raw.assignment_revision:0,
      date:raw?.date||soon.date,time:raw?.time||soon.time,timezone,
      recurrence:raw?.recurrence||'none',duration_minutes:raw?.duration_minutes||10,objectives:raw?.objectives||(raw?'':'Check in and ask how things are going.'),feedback:''};
  }
  function recordingWorkerStatus(worker){
    if(!worker||worker.observation_scope!=='server'||!['observed','stale'].includes(worker.state))return 'No check-in recorded. Automatic processing is waiting for the server worker.';
    const result={idle:'Idle',processing:'Processing',completed:'Last run completed',failed:'Last run reported an error'}[worker.outcome];
    return ['Recording worker',worker.state==='stale'&&'Last run is overdue',result||'Outcome unknown',
      worker.last_observed_at&&displayTime(worker.last_observed_at)].filter(Boolean).join(' · ');
  }
  function scheduleWorkerStatus(worker){
    if(!worker)return 'Cloud worker status unavailable';
    if(worker.state!=='stale'&&worker.state!=='observed')return 'No run observed';
    const lastRun=worker.state==='stale'?'Last run is overdue':'Recent run';
    const mode=worker.mode==='dispatch'?'Dispatch mode':worker.mode==='prepare'?'Last run was preparation only':'Last run mode unknown';
    return [lastRun,worker.outcome==='failed'&&'Last run reported an error',mode,worker.last_observed_at&&displayTime(worker.last_observed_at)].filter(Boolean).join(' · ');
  }
  // A server check-in describes the most recent run, never this call's result.
  function appendDispatchStatus(host){
    const w=state?.schedule_worker;
    let message='';
    if(stateError||w?.observation_scope!=='server'||!['observed','stale'].includes(w.state)){
      message='Automatic dialing is unconfirmed. No current server check-in is available.';
    }else if(w.state==='stale'){
      message='Scheduled calls may be delayed. The last worker check-in is overdue.';
    }else if(w.outcome==='failed'){
      message='The last scheduled calling run reported an error. Check call history before rescheduling.';
    }else if(w.mode==='prepare'){
      message='The last run only prepared calls. Automatic dialing needs a dispatch run.';
    }else if(w.mode!=='dispatch'||w.outcome!=='completed'){
      message='Automatic dialing is unconfirmed. The last run did not confirm dispatch mode.';
    }
    if(message)host.append(node('p','vp3-phone-processing-error',message+' Check Admin → Phone or contact your administrator.'));
    else host.append(node('p','vp3-phone-meta','The last worker run used dispatch mode. Operator rechecks permissions, calling hours and limits before dialing. Check call history for the actual result.'));
  }
  function renderContactSchedules(host,draft,g){
    const section=node('section','vp3-phone-contact-schedules');section.append(node('h3',null,'Scheduled calls'),node('p','vp3-phone-empty','Choose when Operator should call, or turn Operator off to save a reminder.'));
    section.append(node('p','vp3-phone-meta','Last cron run · '+scheduleWorkerStatus(state?.schedule_worker)));
    if(!draft.schedules?.available){section.append(node('p','vp3-phone-empty','Run the Cloud Calendar upgrade to manage scheduled calls.'));host.append(section);return;}
    const blocked=draft.saving||draft.dirty||Boolean(stateError);
    if(draft.dirty)section.append(node('p','vp3-phone-empty','Save the contact changes before editing a schedule.'));
    if(draft.schedule){renderContactScheduleForm(section,draft,g);host.append(section);return;}
    for(const schedule of draft.schedules.items){
      const card=node('article','vp3-phone-scheduled-call');card.append(node('strong',null,({none:'One time',daily:'Every day',weekly:'Every week'})[schedule.recurrence]),node('p','vp3-phone-meta',schedule.next_label||'No upcoming occurrence'));
      const latest=schedule.last_occurrence;
      if(latest&&Number.isSafeInteger(latest.start_epoch)&&latest.start_epoch>0&&typeof latest.description==='string'){
        card.append(node('p','vp3-phone-meta','Latest call · '+new Date(latest.start_epoch*1000).toLocaleString()+' · '+latest.description.slice(0,400)));
      }
      if(schedule.objectives)card.append(node('p','vp3-phone-schedule-objectives',schedule.objectives));
      const actions=node('div','vp3-phone-actions'),edit=button('Edit schedule',()=>{if(current(g)&&phoneContactDraft===draft&&!draft.saving&&!draft.dirty&&!stateError&&schedule.editable){draft.schedule=newContactSchedule(schedule);draft.cancelId=0;render();}});
      const cancel=button('Cancel schedule',()=>{if(current(g)&&phoneContactDraft===draft&&!draft.saving&&!draft.dirty&&!stateError){draft.cancelId=schedule.event_id;render();}});edit.disabled=blocked||!schedule.editable;cancel.disabled=blocked;actions.append(edit,cancel);
      if(Number.isSafeInteger(schedule.assignment_revision)&&['off','review','assigned'].includes(schedule.operator_assignment)){
        const assigned=schedule.operator_assignment==='assigned',line=selectedNumber();
        card.append(node('p','vp3-phone-meta',assigned?'Assigned to Operator. Uses your Auto Call settings; no connected phone is required.':schedule.operator_assignment==='review'?'Schedule changed. Review the Operator assignment.':'Calendar reminder'));
        if(assigned)appendDispatchStatus(card);
        if(schedule.operator_assignment==='review'){
          const remove=button('Remove previous assignment',async event=>{
            if(!event.isTrusted||!current(g)||phoneContactDraft!==draft||draft.saving||draft.dirty)return;
            await changeAssignment(false);
          });
          remove.disabled=blocked;actions.append(remove);
        }
        const changeAssignment=async enable=>{
          draft.saving=true;render();
          try{
            const result=await api('assign_scheduled_operator',{event_id:schedule.event_id,contact_id:draft.id,expected_revision:schedule.revision,
              assignment_revision:schedule.assignment_revision,number_id:line?.id,expected_destination:draft.model.phone,expected_line:line?.phone_e164,enabled:enable},'POST',g);
            if(result.assigned!==enable)throw phoneError('The assignment could not be confirmed.');
            if(current(g)&&phoneContactDraft===draft)await loadPhoneContact(draft);
          }catch(error){if(current(g)&&phoneContactDraft===draft)draft.feedback=error.phonePublicMessage||'Reload the contact to check its Operator assignment.';}
          finally{if(current(g)&&phoneContactDraft===draft){draft.saving=false;render();}}
        };
        const assign=button('Operator makes this call · '+(assigned?'On':'Off'),async event=>{
          if(!event.isTrusted||!current(g)||phoneContactDraft!==draft||draft.saving||draft.dirty)return;
          if(!assigned&&!schedule.objectives){draft.schedule=newContactSchedule(schedule);draft.schedule.operator_call=true;draft.schedule.objectives='Check in and ask how things are going.';render();return;}
          if(!assigned&&!window.confirm('Assign every occurrence of this schedule to Operator, calling '+draft.model.phone+' from '+line.phone_e164+'?'))return;
          await changeAssignment(!assigned);
        });
        assign.setAttribute('role','switch');assign.setAttribute('aria-checked',String(assigned));
        assign.disabled=blocked||(!assigned&&!line);actions.append(assign);
        if(!assigned&&!line)card.append(node('p','vp3-phone-processing-error','Select an assigned calling line in Connections to enable an Operator call.'));
      }
      if(!schedule.editable)card.append(node('p','vp3-phone-empty','This event has additional Calendar details. Open it in Calendar to edit.'));
      const link=node('a','vp3-phone-report','Open in Calendar');link.href=schedule.url;card.append(actions,link);
      if(draft.cancelId===schedule.event_id){
        card.append(node('p','vp3-phone-empty',schedule.recurrence==='none'?'Cancel this call reminder?':'Cancel this schedule and all future repeats?'));
        const confirm=button('Confirm cancellation',async()=>{if(!current(g)||phoneContactDraft!==draft||draft.saving||draft.dirty)return;draft.saving=true;draft.feedback='';render();
          try{const result=await api('cancel_phone_contact_schedule',{contact_id:draft.id,event_id:schedule.event_id,expected_revision:schedule.revision,confirmed:true},'POST',g);
            if(!current(g)||phoneContactDraft!==draft)return;if(result.cancelled!==true||result.event_id!==schedule.event_id||result.execution_enabled!==false)throw phoneError('Schedule cancellation could not be confirmed. Reload the contact.');
            say('Scheduled call canceled.');await loadPhoneContact(draft);
          }catch(error){if(current(g)&&phoneContactDraft===draft)draft.feedback=error.phonePublicMessage||'Schedule cancellation could not be confirmed. Reload before trying again.';}
          finally{if(current(g)&&phoneContactDraft===draft){draft.saving=false;render();}}
        },'vp3-phone-button vp3-phone-danger');confirm.disabled=blocked;
        const keep=button('Keep schedule',()=>{if(current(g)&&phoneContactDraft===draft&&!draft.saving){draft.cancelId=0;render();}});keep.disabled=draft.saving;card.append(confirm,keep);
      }
      section.append(card);
    }
    if(!draft.schedules.items.length)section.append(node('p','vp3-phone-empty','No scheduled calls.'));
    const add=button('+ Scheduled call',()=>{if(current(g)&&phoneContactDraft===draft&&!draft.saving&&!draft.dirty&&!stateError){draft.schedule=newContactSchedule();render();}});add.disabled=blocked||draft.schedules.items.length>=20;section.append(add);
    const reasons={conversation_active:'Conversation in progress',conversation_completed:'Recipient ended the conversation by voice',
      conversation_silent:'Call ended while waiting for a spoken response',conversation_turn_limit:'Conversation reached its eight-turn limit',
      conversation_reply_withheld:'Call authorization ended before the agent could reply',conversation_model_failed:'Agent could not generate a reply',conversation_ended:'Call ended during the conversation',ended_before_consent:'Call ended before the recipient confirmed',carrier_busy:'Recipient line was busy',carrier_no_answer:'Call went unanswered',carrier_failed:'Carrier could not complete the call',carrier_canceled:'Call canceled',answer_prompted:'Waiting for the recipient’s keypad response',answer_declined:'Recipient declined the conversation',answer_no_input:'No keypad response',answer_consented:'Recipient agreed to a recorded and transcribed conversation',answer_permission_changed:'Call ended because permission or availability changed',carrier_submitting:'Carrier submission pending confirmation',carrier_uncertain:'Carrier response uncertain. Check call history before retrying.',carrier_submitted:'Carrier accepted the call request',calendar_conflict:'Another Calendar event or booking overlaps the call',chat_unavailable:'Assigned Chat is unavailable',awaiting_dispatch_checks:'Prepared for dispatch checks',recipient_permission:'Blocked by the earlier recipient-permission check',recipient_opted_out:'A recorded do-not-call request blocks this number',specialist_unavailable:'Operator is unavailable',dispatch_window_expired:'Call window ended before dialing',window_ended:'Missed call window',contact_or_line_changed:'Contact or line changed'};
    Object.assign(reasons,{owner_permission:'Owner Auto Call permission is off',calling_window:'Outside the owner’s saved calling hours',call_frequency:'Owner daily call limit or minimum time between calls reached',phone_busy:'Another call or unsettled attempt occupies the phone',route_or_recording_changed:'Assigned line or recording/transcription permission changed',assignment_changed:'Schedule or Operator assignment changed',agenda_changed:'Enabled call agenda changed',access_changed:'Calling access changed',carrier_unavailable:'Carrier configuration or callback route unavailable',question_preparation_changed:'Reviewed call questions changed',questions_reviewed:'Agenda questions already reviewed; no new call reason'});
    {
      const history=node('details','vp3-phone-scheduled-history');
      history.open=draft.historyOpen!==false;history.addEventListener('toggle',()=>{if(phoneContactDraft===draft)draft.historyOpen=history.open;});
      history.append(node('summary',null,'Scheduled call history'));
      Object.assign(reasons,{operator_not_assigned:'Calendar reminder only. Operator was not assigned to place this call.',worker_not_observed:'No Operator execution result has been recorded for this call.',window_unobserved:'The call window ended without an Operator execution result.',schedule_canceled:'Schedule canceled before an execution result was recorded.'});
      const entries=Array.isArray(draft.schedules.history)?draft.schedules.history:[];
      if(!entries.length)history.append(node('p','vp3-phone-empty',positive(context.conversation_id)?'No scheduled call results in this Chat yet. Results stay with the Chat where Operator was assigned.':'Open the private Chat where the call was scheduled to read its results.'));
      for(const entry of entries.slice(0,20)){
        const start=Number(entry?.start_epoch);
        if(!Number.isSafeInteger(start)||start<=0)continue;
        const reason=typeof entry.description==='string'?entry.description.slice(0,400):(reasons[entry.reason]||'Call status is unavailable. Refresh its result.');
        const outcome=entry.state==='missed'&&!['dispatch_window_expired','window_ended'].includes(entry.reason)?'Call window ended. Last dialing check: '+reason:reason;
        const row=node('article','vp3-phone-history-entry');row.dataset.scheduleReceipt='scheduled:'+entry.event_id+':'+start;row.append(node('p','vp3-phone-meta',[new Date(start*1000).toLocaleString(),'Schedule #'+entry.event_id,outcome].join(' · ')));
        const recovery=entry.recovery;
        if(recovery&&typeof recovery.message==='string')row.append(node('p','vp3-phone-meta',recovery.message.slice(0,400)));
        if(recovery?.state==='ready'&&recovery.event_id===entry.event_id&&recovery.start_epoch===start&&/^[a-f0-9]{64}$/.test(recovery.revision||'')){
          const openRecovery=()=>{
            if(!current(g)||phoneContactDraft!==draft||draft.saving||draft.dirty||stateError)return;
            if(recovery.number_id>0&&Number(state?.selected_number_id)!==recovery.number_id){draft.feedback='Select the original assigned line in Connections before retrying this call.';render();return;}
            const replacement=newContactSchedule();replacement.timezone=recovery.timezone;Object.assign(replacement,nextCallMinute(recovery.timezone)||{});
            replacement.duration_minutes=recovery.duration_minutes;replacement.objectives=text(recovery.objectives).slice(0,2000);replacement.recovery={...recovery};draft.schedule=replacement;render();
          };
          const actions=node('div','vp3-phone-actions');
          for(const title of ['Retry call','Reschedule call']){const action=button(title,openRecovery);action.disabled=blocked||!positive(state?.selected_number_id);actions.append(action);}row.append(actions);
        }else if(recovery?.state==='scheduled'&&positive(recovery.event_id)){
          const link=node('a','vp3-phone-report','Open replacement in Calendar');link.href=new URL('calendar-event.php?id='+Number(recovery.event_id),new URL(config.urlbase||'/',location.origin)).href;row.append(link);
        }
        history.append(row);
      }
      if(draft.statusError)history.append(node('p','vp3-phone-processing-error',draft.statusError));
      const read=button('Refresh call status',async()=>{await refreshPhoneContactSchedules(draft);if(current(g)&&phoneContactDraft===draft)render();});
      read.disabled=Boolean(draft.statusRequest)||blocked;history.append(read);
      section.append(history);
    }
    host.append(section);
  }
  function learningPlan(box,draft,schedule,g,line,currentPlan){
    const data=schedule.learning;
    if(schedule.preferenceLine!==line||!data?.available)return;
    const choices=[];
    const guidance=activeImprovement(data.improvement);
    if(guidance)choices.push({name:'Approved change · '+data.improvement.goal,value:guidance,trial:data.improvement.version});
    for(const item of data.open)choices.push({name:'Revisit · '+item.text,value:item.text});
    for(const item of data.strategies)choices.push({name:'Strategy · '+item.title,value:item.approach,method:item});
    if(!choices.length)return;
    const pick=suggestedStrategy(data);
    if(pick)box.append(node('strong',null,'Consider '+pick.title),node('p','vp3-phone-meta',learningEvidence(pick)));
    const field=reviewField(box,'Open objectives and strategies','','select',0,[['','Choose an item to preview'],...choices.map((item,i)=>[String(i),item.name])]);
    const preview=node('p','vp3-review-copy'),note=reviewFeedback(box);
    box.append(preview,node('p','vp3-phone-meta','This adds a separate copy. Stopping Agent call guidance won’t remove it. Review the instructions before saving. Operator may shorten long plans.'));
    const apply=button('Add selection to call plan',async event=>{
      const valid=()=>currentPlan()&&reviewAllowed()&&line===Number(selectedNumber()?.id)&&field.isConnected;
      const choice=choices[field.value];
      if(!event.isTrusted||!valid()||!choice)return;
      apply.disabled=field.disabled=true;
      try{
        const result=await api('operator_review',{mode:'brief',contact_id:draft.id,number_id:line},'POST',g);
        if(!valid())return;
        const fresh=result.learning;
        const present=fresh?.available&&(choice.trial?
          fresh.improvement?.version===choice.trial&&activeImprovement(fresh.improvement)===choice.value:choice.method?fresh.strategies.some(item=>item.version===choice.method.version&&item.approach===choice.value):fresh.open.some(item=>item.text===choice.value));
        if(!present||result.peer!==draft.model.phone||result.binding!==schedule.learningBinding){
          note.textContent='This suggestion changed. Review contact preferences again.';return;
        }
        const value=choice.value;
        if(('\n'+schedule.objectives+'\n').includes('\n'+value+'\n')){note.textContent='Already in your call plan.';return;}
        const objectives=(choice.trial?[value,schedule.objectives]:[schedule.objectives,value]).filter(Boolean).join('\n');
        if(plannedObjectives({...schedule,objectives}).length>2000){note.textContent='Shorten the plan to fit 2,000 characters.';return;}
        schedule.objectives=objectives;render();
        panel.querySelector('[data-phone-focus-key="contact-schedule-objectives"]')?.focus();
      }catch{note.textContent='Could not verify this suggestion. Try again.';}
      finally{apply.disabled=field.disabled=false;}
    });
    apply.hidden=true;box.append(apply);
    field.addEventListener('change',()=>{
      const choice=choices[field.value];
      note.textContent=choice?.method?learningEvidence(choice.method):'';
      preview.textContent=choice?.value||'';apply.hidden=!choice;
    });
  }
  function renderCallPlan(form,draft,schedule,g){
    if(!schedule.operator_call)return;
    const currentPlan=()=>current(g)&&phoneContactDraft===draft&&draft.schedule===schedule&&!draft.saving&&!stateError;
    const box=node('section','vp3-call-sheet'),fields=[['success','Success means'],['limits','Discussion limits']];
    box.append(node('h3',null,'Call plan'));
    for(const [key,name] of fields){
      const input=reviewField(box,name,schedule[key]||'','text',240);
      input.placeholder=key==='success'?'Get a delivery date and a quote':'Ask about options under $200. No purchase.';
      input.disabled=draft.saving;input.dataset.phoneFocusKey='plan-'+key;
      input.addEventListener('input',()=>{if(currentPlan())schedule[key]=input.value;});
    }
    box.append(node('p','vp3-phone-meta','Operator gathers information. A detected request for approval pauses the call for up to 40 seconds. Open Phone in this Chat to continue discussion or end it. No answer or busy line? Review the result before scheduling a retry.'));
    if(reviewAllowed()){
      const feedback=reviewFeedback(box),line=Number(selectedNumber()?.id);
      const check=button('Review contact preferences',async event=>{
        if(!event.isTrusted||!currentPlan()||!reviewAllowed()||!line)return;
        check.disabled=true;
        try{
          const data=await api('operator_review',{mode:'brief',contact_id:draft.id,number_id:line},'POST',g);
          if(!currentPlan()||!reviewAllowed()||line!==Number(selectedNumber()?.id)||data.peer!==draft.model.phone)return;
          schedule.preference=data.preference;schedule.preferenceLine=line;schedule.learning=data.learning;schedule.learningBinding=data.binding;render();
        }catch{feedback.textContent='Could not verify preferences. Try again.';}
        finally{check.disabled=false;}
      });
      check.disabled=draft.saving;box.append(check,node('p','vp3-phone-meta','Includes approved changes, saved strategies and open objectives for this contact and line.'));
      learningPlan(box,draft,schedule,g,line,currentPlan);
      const pref=schedule.preference;
      if(pref&&schedule.preferenceLine===line){
        const approved=[pref.style!=='default'&&'Style — '+pref.style,pref.guidance].filter(Boolean).join('\n');
        if(!approved)feedback.textContent='No saved guidance for this contact and line.';
        else{
          box.append(node('p','vp3-review-copy',approved));
          const apply=button('Add to editable objectives',event=>{
            if(!event.isTrusted||!currentPlan()||!reviewAllowed()||line!==Number(selectedNumber()?.id))return;
            if(!schedule.objectives.includes(approved))schedule.objectives=[schedule.objectives,approved].filter(Boolean).join('\n');
            render();
          });
          apply.disabled=draft.saving||schedule.objectives.includes(approved);box.append(apply);
        }
      }
    }
    form.append(box);
  }
  function plannedObjectives(schedule){
    return [schedule.operator_call&&schedule.limits?.trim()&&'Discussion limits — '+schedule.limits.trim(),
      schedule.operator_call&&schedule.success?.trim()&&'Success means — '+schedule.success.trim(),schedule.objectives].filter(Boolean).join('\n');
  }
  function renderContactScheduleForm(host,draft,g){
    const schedule=draft.schedule,form=node('form','vp3-phone-schedule-form');form.setAttribute('aria-label','Scheduled call');
    renderCallbackPreparation(form,schedule.preparation);
    const operatorLabel=node('label','vp3-phone-check'),operator=node('input');operator.type='checkbox';operator.checked=schedule.operator_call;operator.disabled=draft.saving||Boolean(schedule.recovery);operator.dataset.phoneFocusKey='contact-schedule-operator';
    operator.addEventListener('change',()=>{if(current(g)&&phoneContactDraft===draft&&draft.schedule===schedule&&!draft.saving){schedule.operator_call=operator.checked;render();}});
    operatorLabel.append(operator,node('span',null,'Operator makes this call'));form.append(operatorLabel);
    if(schedule.operator_call)appendDispatchStatus(form);
    const line=selectedNumber();
    if(schedule.recovery)form.append(node('p','vp3-phone-meta',schedule.recovery.message));
    form.append(node('p','vp3-phone-empty',schedule.operator_call?'Saving also assigns Operator to call '+draft.model.phone+(line?' from '+line.phone_e164:'')+'. Blank notes use a general check-in. Calls follow your saved Auto Call hours and limits.':'Save a Calendar reminder for a call you make yourself.'));
    const policy=autoCallPolicy({id:draft.id});
    if(schedule.operator_call&&policy?.state!=='saved')form.append(node('p','vp3-phone-processing-error','Operator also needs current Auto Call permission. Review Agent Auto Call for this contact before the scheduled time.'));
    if(policy){
      form.append(node('p','vp3-phone-meta','Calling hours: '+policy.settings.window_start+'–'+policy.settings.window_end+' · '+policy.settings.timezone));
      const permissions=button('Calling permissions',()=>{
        if(!current(g)||phoneContactDraft!==draft||draft.saving||autoCallDraft)return;
        const fresh=autoCallPolicy({id:draft.id});if(!fresh)return;
        const settings={...fresh.settings};if(fresh.revision===0)settings.timezone=schedule.timezone;
        autoCallDraft={key:autoCallKey(fresh),revision:fresh.revision,enabled:fresh.enabled,destination:fresh.destination_e164,line:fresh.line_e164,settings,saving:false,feedback:''};draft.callSettings=true;render();
      });permissions.disabled=draft.saving;form.append(permissions);
    }
    if(!schedule.event_id){
      const soon=button('In one minute',()=>{
        if(!current(g)||phoneContactDraft!==draft||draft.schedule!==schedule||draft.saving)return;
        const next=nextCallMinute(schedule.timezone);if(next){Object.assign(schedule,next);schedule.feedback='';}else schedule.feedback='Choose a valid time zone first.';
        render();
      });soon.disabled=draft.saving;form.append(soon,node('p','vp3-phone-meta','Same-day calls are allowed. Choose a time at least one minute from now in the selected time zone.'));
    }
    for(const [key,labelText,type] of [['date',schedule.event_id?'Series start date':'First call date','date'],['time','Call time','time'],['timezone','Time zone','text'],['duration_minutes','Call length (minutes)','number']]){
      const label=node('label','vp3-phone-field',labelText),input=node('input');input.type=type;input.required=true;input.value=String(schedule[key]);input.disabled=draft.saving;input.dataset.phoneFocusKey='contact-schedule-'+key;
      if(key==='duration_minutes'){input.min='1';input.max='60';input.step='1';}if(key==='timezone'){input.maxLength=80;input.placeholder='America/Phoenix';}
      input.addEventListener('input',()=>{if(current(g)&&phoneContactDraft===draft&&draft.schedule===schedule&&!draft.saving){schedule[key]=type==='number'?Number(input.value):input.value;queuePreview();}});label.append(input);form.append(label);
    }
    const repeatLabel=node('label','vp3-phone-field','Repeat'),repeat=node('select');repeat.setAttribute('aria-label','Repeat');repeat.dataset.phoneFocusKey='contact-schedule-recurrence';
    for(const [value,title] of [['none','One time'],['daily','Every day'],['weekly','Every week']]){const option=node('option',null,title);option.value=value;repeat.append(option);}repeat.value=schedule.recurrence;repeat.disabled=draft.saving||Boolean(schedule.recovery||schedule.returnAnchor);
    repeat.addEventListener('change',()=>{if(current(g)&&phoneContactDraft===draft&&draft.schedule===schedule&&!draft.saving){schedule.recurrence=repeat.value;queuePreview();}});repeatLabel.append(repeat);form.append(repeatLabel);
    renderCallPlan(form,draft,schedule,g);
    const notesLabel=node('label','vp3-phone-field','Call notes and objectives'),notes=node('textarea');notes.rows=4;notes.maxLength=2000;notes.value=schedule.objectives;notes.disabled=draft.saving;notes.dataset.phoneFocusKey='contact-schedule-objectives';notes.addEventListener('input',()=>{if(current(g)&&phoneContactDraft===draft&&draft.schedule===schedule&&!draft.saving)schedule.objectives=notes.value;});notesLabel.append(notes);form.append(notesLabel);
    form.append(node('p','vp3-phone-empty','Repeats keep the same local time and objectives. Calendar conflicts are checked for the next 90 days. Saving schedules future work; it does not place a call now.'));
    const preview=node('div','vp3-phone-schedule-preview');preview.setAttribute('aria-live','polite');preview.setAttribute('aria-label','Upcoming call times');form.append(preview);
    const previewButton=button('Preview call times',()=>void readPreview());previewButton.disabled=draft.saving;form.append(previewButton);
    if(schedule.feedback){const message=node('p','vp3-phone-processing-error',schedule.feedback);message.setAttribute('role','status');form.append(message);}
    const actions=node('div','vp3-phone-actions'),save=node('button','vp3-phone-button vp3-phone-primary','Save scheduled call');save.type='submit';save.disabled=true;actions.append(save);
    const cancel=button('Close schedule',()=>{if(current(g)&&phoneContactDraft===draft&&!draft.saving){draft.schedule=null;render();}});cancel.disabled=draft.saving;actions.append(cancel);form.append(actions);
    const previewValues=()=>({contact_id:draft.id,event_id:schedule.event_id,date:schedule.date,time:schedule.time,timezone:schedule.timezone,recurrence:schedule.recurrence,duration_minutes:schedule.duration_minutes});
    const previewKey=()=>JSON.stringify(previewValues());
    const live=()=>current(g)&&phoneContactDraft===draft&&draft.schedule===schedule&&form.isConnected;
    let previewTimer;
    const showPreview=()=>{
      const valid=schedule.preview?.key===previewKey()&&Array.isArray(schedule.preview.items)&&schedule.preview.items.length>0;
      if(!schedule.time){preview.replaceChildren(node('p','vp3-phone-meta','Choose the exact callback time.'));save.disabled=true;return;}
      preview.replaceChildren(node('strong',null,schedule.recurrence==='none'?'Next call':'Next 3 calls'));
      if(valid){const list=node('ol');for(const item of schedule.preview.items)list.append(node('li',null,item.label));preview.append(list,node('p','vp3-phone-meta',schedule.timezone));}
      else preview.append(node('p','vp3-phone-meta',schedule.previewError||'Checking call times…'));
      save.disabled=!valid||draft.saving||draft.dirty||Boolean(stateError)||!positive(state?.selected_number_id);
    };
    async function readPreview(){
      clearTimeout(previewTimer);if(!live()||draft.saving||!schedule.time)return;
      const key=previewKey(),request={};schedule.previewRequest=request;schedule.previewError='';previewButton.disabled=true;showPreview();
      try{
        const result=await api('phone_contact_schedule_preview',previewValues(),'GET',g),model=result.preview;
        if(!live()||schedule.previewRequest!==request||previewKey()!==key)return;
        if(!model||model.execution_enabled!==false||model.timezone!==schedule.timezone||model.recurrence!==schedule.recurrence||!Array.isArray(model.items)||!model.items.length||model.items.length>3||model.items.some(item=>typeof item.label!=='string'||item.label.length>160||!Number.isFinite(Date.parse(item.start_at))))throw phoneError('Call times could not be confirmed. Preview again.');
        schedule.preview={key,items:model.items};
      }catch(error){if(live()&&schedule.previewRequest===request&&previewKey()===key){schedule.preview=null;schedule.previewError=error.phonePublicMessage||'Call times could not be loaded. Preview again when connected.';}}
      finally{if(live()&&schedule.previewRequest===request){previewButton.disabled=false;showPreview();}}
    }
    function queuePreview(){schedule.preview=null;schedule.previewError='';schedule.previewRequest=null;previewButton.disabled=false;clearTimeout(previewTimer);showPreview();previewTimer=setTimeout(()=>void readPreview(),350);}
    showPreview();
    form.addEventListener('submit',async event=>{event.preventDefault();if(!current(g)||phoneContactDraft!==draft||draft.schedule!==schedule||draft.saving||draft.dirty||stateError||!positive(state?.selected_number_id)||schedule.preview?.key!==previewKey())return;
      draft.saving=true;schedule.feedback='';render();
      try{const payload={contact_id:draft.id,contact_revision:draft.model.revision,number_id:Number(state.selected_number_id),
          event_id:schedule.event_id,expected_revision:schedule.expected_revision,mutation_id:schedule.mutation_id,date:schedule.date,time:schedule.time,timezone:schedule.timezone,recurrence:schedule.recurrence,duration_minutes:schedule.duration_minutes,objectives:plannedObjectives(schedule),operator_call:schedule.operator_call,assignment_revision:schedule.assignment_revision,confirmed:true};
        if(payload.objectives.length>2000)throw phoneError('Shorten the call plan and objectives to 2,000 characters in total.');
        if(schedule.callbackLine&&Number(state.selected_number_id)!==schedule.callbackLine)throw phoneError('Select the original phone line to schedule this callback.');
        if(schedule.returnAnchor)payload.return_anchor=schedule.returnAnchor;
        if(schedule.recovery){for(const key of ['event_id','expected_revision','mutation_id','recurrence','operator_call','assignment_revision'])delete payload[key];Object.assign(payload,{source_event_id:schedule.recovery.event_id,source_start_epoch:schedule.recovery.start_epoch,source_revision:schedule.recovery.revision});}
        const result=await api(schedule.recovery?'recover_phone_contact_schedule':'save_phone_contact_schedule',payload,'POST',g);
        if(!current(g)||phoneContactDraft!==draft)return;const saved=phoneScheduleModel(result.schedule);if(!saved||result.execution_enabled!==false)throw phoneError('The schedule save could not be confirmed. Reload before trying again.');
        if(saved.operator_assignment!==(schedule.operator_call?'assigned':'off'))throw phoneError('The Operator setting could not be confirmed. Reload the saved schedule before retrying.');
        say(schedule.operator_call?'Operator call and Calendar schedule saved.':'Call reminder saved to Calendar.');await loadPhoneContact(draft);if(schedule.returnAnchor&&current(g))await refresh();
      }catch(error){if(current(g)&&phoneContactDraft===draft&&draft.schedule===schedule)schedule.feedback=error.phonePublicMessage||'The schedule could not be saved. Retry when connected.';}
      finally{if(current(g)&&phoneContactDraft===draft){draft.saving=false;render();}}
    });host.append(form);if(schedule.preview?.key!==previewKey()&&!draft.saving)queuePreview();
  }
  function agendaReviewAvailable(info){
    return publicId(info?.public_id)&&info.transport_kind!=='managed_callback'&&info.state==='completed'&&
      state?.operator_objectives_available===true&&context.ready&&Number(info.conversation_id)===context.conversation_id;
  }
  function renderCallbackPreparation(host,prep){
    if(!prep)return;
    if(prep.recorded_at)host.append(node('strong',null,'Last saved voicemail · '+displayTime(prep.recorded_at)));
    if(voicemailKey(prep.voicemail_id)){
      const audio=node('audio');audio.controls=true;audio.preload='none';audio.dataset.phoneRecordingKey=prep.voicemail_id;
      const url=new URL('api/phone-recording-audio-v1.php',new URL(config.urlbase||'/',location.origin));url.searchParams.set('id',prep.voicemail_id);
      audio.src=url.href;audio.setAttribute('aria-label','Play last voicemail');localAudio(audio);host.append(audio);
    }
    if(prep.quote)host.append(node('blockquote',null,prep.quote));
    for(const item of prep.followups||[])host.append(node('p',null,(item.reviewed?'Reviewed follow-up · ':'Open question · ')+item.text));
    if(safeUrl(prep.report_url)){const link=node('a','vp3-phone-report','Open call report');link.href=safeUrl(prep.report_url);host.append(link);}
  }
  function callbackDate(prep,timezone){
    if(!prep?.recorded_at||!prep.quote||!/\b(call me|call us|call back|return my call|give me a call)\b/i.test(prep.quote))return '';
    const days=['sunday','monday','tuesday','wednesday','thursday','friday','saturday'];
    const words=prep.quote.toLowerCase().match(/\b(sunday|monday|tuesday|wednesday|thursday|friday|saturday|tomorrow|today)\b/g)||[];
    if(words.length!==1||/\b(next|last|except|not|instead|or)\b/i.test(prep.quote))return '';
    const parts=Object.fromEntries(new Intl.DateTimeFormat('en-US',{timeZone:timezone,year:'numeric',month:'2-digit',day:'2-digit'}).formatToParts(new Date(prep.recorded_at)).map(p=>[p.type,p.value]));
    const date=new Date(parts.year+'-'+parts.month+'-'+parts.day+'T12:00:00Z'),word=words[0];
    const offset=word==='today'?0:word==='tomorrow'?1:(days.indexOf(word)-date.getUTCDay()+7)%7;
    date.setUTCDate(date.getUTCDate()+offset);
    const result=date.toISOString().slice(0,10);
    return result>=nextCallMinute(timezone).date?result:'';
  }
  function originalLine(call){
    const line=Number(call.number_id||call.phone_number_id);
    return state?.numbers.find(n=>Number(n.id)===line&&(!call.phone_e164||n.phone_e164===call.phone_e164)&&(!call.agent_id||Number(n.agent_id)===Number(call.agent_id)));
  }
  function returnActions(host,call,group,g,allowSchedule=true){
    const contact=callerContact(call),line=Number(call.number_id||call.phone_number_id),peer=call.peer_e164;
    if(!/^\+[1-9]\d{7,14}$/.test(peer||''))return;
    const assigned=originalLine(call);
    if(!assigned){host.append(node('p','vp3-phone-meta','The original phone line is unavailable for this callback.'));return;}
    const sameLine=()=>Number(selectedNumber()?.id)===line;
    const available=()=>current(g)&&!stateError&&!active&&!callBusy&&!setupPending&&!pending.size&&!remoteState().attention;
    if(!sameLine())host.append(node('p','vp3-phone-meta','Select the original phone line in Connections to call back.'));
    async function preparation(){
      if(!group)return null;
      return (await api('callback_preparation',{anchor:group.anchor,number_id:line},'GET',g)).preparation;
    }
    const review=button('Call back',async()=>{
      if(!available())return;
      if(!openPlaceDialer(peer,contact?.name||peer,review))return;
      const draft=placeDialDraft;draft.callback={number_id:line,phone_e164:assigned.phone_e164,agent_id:assigned.agent_id};render();
      try{const prep=await preparation();if(current(g)&&draft===placeDialDraft&&state?.transcripts_visible!==false)draft.preparation=prep;}
      catch(error){if(current(g)&&draft===placeDialDraft)say(error.phonePublicMessage||'Callback preparation is unavailable.');}
      finally{if(current(g)&&draft===placeDialDraft)render();}
    });review.disabled=!available();host.append(review);
    if(group?.scheduled_event_id){
      const link=node('a','vp3-phone-report','Callback scheduled · '+displayTime(group.scheduled_at));
      link.href=new URL('calendar-event.php?id='+Number(group.scheduled_event_id),new URL(config.urlbase||'/',location.origin)).href;
      host.append(link);return;
    }
    if(!allowSchedule||!contact)return;
    const schedule=button('Schedule callback',async()=>{
      if(!available()||!sameLine()||phoneContactDraft?.dirty||phoneContactDraft?.schedule||phoneContactDraft?.saving)return;
      open(schedule);
      const loading=openPhoneContact(contact.id),draft=phoneContactDraft;
      if(!draft||draft.id!==contact.id)return;
      try{
        const [received]=await Promise.all([preparation(),loading]);
        const prep=state?.transcripts_visible===false?null:received;
        if(!available()||!sameLine()||phoneContactDraft!==draft||!draft.schedules?.available||!draft.model)return;
        if(draft.model.phone!==peer){say('The caller used a different number from the contact’s primary phone. Review the contact first.');return;}
        draft.schedule=newContactSchedule();
        Object.assign(draft.schedule,{callbackLine:line,returnAnchor:group?.anchor,preparation:prep,operator_call:false,time:'',
          date:callbackDate(prep,draft.schedule.timezone)||draft.schedule.date,objectives:prep?.quote?'Caller said “'+prep.quote+'”':'Return call to '+contact.name+'.'});
        render();
      }catch(error){if(current(g))say(error.phonePublicMessage||'Could not open the callback schedule.');}
    });schedule.disabled=!available()||!sameLine();host.append(schedule);
  }
  const browserRouteLabels={another_call:'Another call occupied the line',no_registered_browser:'No recent browser registration',different_agent:'Browser registered to another Agent',line_disabled:'Browser calls disabled for this line',browser_unavailable:'Browser routing unavailable'};
  function incomingDeliveryDetails(call,expanded){
    const id=call.public_id,timeline=state.delivery_timelines?.[id];
    if(call.direction!=='inbound'||!timeline)return null;
    const details=node('details','vp3-phone-delivery'),summary=node('summary',null,'View delivery details');
    details.dataset.deliveryCall=id;details.open=expanded.has(id);summary.dataset.phoneFocusKey='delivery-'+id;details.append(summary);
    const events=node('ol');details.append(events);
    const entry=(label,value,time)=>{
      const item=node('li');item.append(node('strong',null,label),node('span',null,[value,displayTime(time)].filter(Boolean).join(' · ')));events.append(item);return item;
    };
    entry('Incoming call',call.phone_e164?'To '+call.phone_e164:'Received',call.created_at);
    if(browserRouteLabels[timeline.browser_route])entry('Browser routing',browserRouteLabels[timeline.browser_route]);
    const chat=timeline.chat;
    if(chat&&positive(chat.conversation_id)&&positive(chat.message_id)&&Number.isSafeInteger(chat.agent_id)&&chat.agent_id>=0){
      const item=entry('Agent Chat','Call card posted',chat.posted_at),link=node('a','vp3-phone-report','Open Chat message');
      const url=new URL('chat.php',new URL(config.urlbase||'/',location.origin));
      url.searchParams.set('agent',chat.agent_id||'system');url.searchParams.set('conversation_id',chat.conversation_id);
      url.searchParams.set('message_id',chat.message_id);link.href=url.href;item.append(link);
    }else entry('Agent Chat','No saved Chat receipt');
    const voice={spoken:'Browser reported announcement played',deferred:'Announcement deferred',off:'Agent Voice was off at arrival'};
    entry('Agent Voice',voice[timeline.voice]||'Playback unconfirmed',timeline.voice==='spoken'?timeline.announced_at:null);
    const vm=state.voicemails.find(row=>row.id===timeline.voicemail_id&&row.kind==='voicemail');
    const outcomes={answered:'Answered',conversation_active:'Agent answered',no_answer:'Missed',busy:'Busy',declined:'Declined',voicemail_ready:'Sent to voicemail',voicemail_offered:'Voicemail offered'};
    const outcome=vm?'Sent to voicemail':call.agent_conversation_active?'Agent answered':call.source_kind==='browser'&&call.state==='completed'&&call.duration_seconds>0?'Answered · Call completed':outcomes[call.state]||displayState(call.state);
    const last=entry('Call outcome',outcome);
    if(vm){
      const g=generation;
      last.append(button('View voicemail',()=>{
        if(!current(g)||state?.delivery_timelines?.[id]?.voicemail_id!==vm.id)return;
        selectTab('voicemail');
        const card=[...sections.voicemail.querySelectorAll('[data-delivery-voicemail]')].find(row=>row.dataset.deliveryVoicemail===vm.id);
        if(card){card.focus();card.scrollIntoView?.({block:'nearest'});}
      }));
    }
    return details;
  }
  function renderCalls(){
    const host=sections.calls,insights=insightsEntry('calls');
    const renderGeneration=generation,contents=insights?[insights]:[];
    if(!state||(!state.calls.length&&!state.calls_to_return?.length)){
      host.replaceChildren(...contents);listEmpty(host,state?'No recent calls.':'Recent calls are unavailable.');return;
    }
    if(state.calls_to_return?.length){
      const group=node('section','vp3-phone-return-list');group.append(node('h3',null,'Calls to return'));
      for(const item of state.calls_to_return){
        const row=node('article','vp3-phone-row'),details=node('div','vp3-phone-row-copy');
        details.append(node('strong',null,callerContact(item)?.name||item.peer_e164),node('span',null,item.attempts===1?'1 incoming call to return':item.attempts+' incoming calls to return'));
        const actions=node('div','vp3-phone-actions');returnActions(actions,item,item,renderGeneration);row.append(details,actions);group.append(row);
      }
      contents.push(group,node('h3',null,'Recent calls'));
    }
    const expanded=new Set([...host.querySelectorAll('[data-delivery-call]')].filter(item=>item.open).map(item=>item.dataset.deliveryCall));
    for(const call of state.calls){
      let row;
      if((call.transport_kind==='managed_callback'&&Number(call.conversation_id)===context.conversation_id)||agendaReviewAvailable(call)||questionPreparationSummary(call.question_preparation))row=callCard(call);
      else{
        row=node('article','vp3-phone-row');
        const details=node('div','vp3-phone-row-copy'),contact=callerContact(call);
        details.append(node('strong',null,contact?.name||callPeerName(call)));if(contact)details.append(node('span',null,call.peer_e164));
        details.append(node('span',null,[call.transport_kind==='operator_scheduled'?'Agent call':'',displayState(localStates.get(call.public_id)||call.state),displayTime(call.created_at)].filter(Boolean).join(' · ')));
        row.append(details);returnActions(row,call,null,renderGeneration,false);
      }
      if(!active&&!pending.size&&reviewCall(call)&&(['completed','ended','no_answer','no-answer','busy','canceled','failed'].includes(call.state)||localStates.get(call.public_id)==='ended'))
        row.append(button('Review call',event=>{if(event.isTrusted&&current(renderGeneration))void openReview(call);}));
      const timeline=incomingDeliveryDetails(call,expanded);
      if(timeline){row.classList.add('vp3-phone-delivery-group');row.append(timeline);}
      contents.push(row);
    }
    replacePhoneContent(host,...contents);
  }
  function voicemailCard(voicemail){
    const renderGeneration=generation;
    const card=node('article','vp3-phone-voicemail');card.dataset.deliveryVoicemail=voicemail.id;card.tabIndex=-1;card.append(node('strong',null,(voicemail.kind==='call_recording'?'Call recording from ':'Voicemail from ')+peerName(voicemail.peer_e164)),node('p','vp3-phone-meta',[displayTime(voicemail.created_at),displayState(voicemail.state||voicemail.stage||'saved')].filter(Boolean).join(' · ')));
    const contact=callerContact(voicemail);if(contact){card.querySelector('strong').textContent=(voicemail.kind==='call_recording'?'Call recording from ':'Voicemail from ')+text(contact.name).slice(0,180);card.append(node('p','vp3-phone-peer-number',voicemail.peer_e164));}
    if(voicemail.state==='failed'||voicemail.error||voicemail.last_error)card.append(node('p','vp3-phone-processing-error',voicemail.error||voicemail.last_error||'Call processing needs attention.'));
    appendRecording(card,voicemail,renderGeneration);
    if(voicemail.kind==='voicemail')renderVoicemailActions(card,voicemail,renderGeneration);
    returnActions(card,voicemail,null,renderGeneration,false);return card;
  }
  function appendRecording(card,voicemail,renderGeneration,isCall=false){
    const audioUrl=voicemail.error_code==='recording_unavailable'?'':safeUrl(voicemail.audio_url);if(audioUrl){const audio=node('audio');localAudio(audio);audio.controls=true;audio.preload='none';audio.src=audioUrl;audio.dataset.phoneRecordingKey=voicemailKey(voicemail.id);audio.setAttribute('aria-label',isCall?'Play call recording':'Play voicemail');audio.addEventListener('play',()=>{if(!current(renderGeneration)){audio.pause();return;}if(!voicemail.read)void api('mark_voicemail_read',{voicemail_id:voicemailKey(voicemail.id)},'POST',renderGeneration).catch(()=>{});});card.append(audio);}
    if(voicemail.transcript){
      card.append(node('strong',null,'Transcript'),node('p','vp3-phone-transcript',voicemail.transcript));
    }else if(voicemail.transcription_requested===true){
      const worker=state?.processing_worker;
      if(voicemail.state==='queued')card.append(node('p','vp3-phone-meta',worker?.state!=='observed'||worker?.outcome==='failed'?'Transcription queued. '+recordingWorkerStatus(worker):'Transcription queued.'));
      if(voicemail.state==='transcribing')card.append(node('p','vp3-phone-meta','Transcribing voicemail…'));
    }
    const transcriptUrl=safeUrl(voicemail.transcript_url);if(transcriptUrl){const transcript=node('a','vp3-phone-report','Open transcript');transcript.href=transcriptUrl;card.append(transcript);}
    const reportUrl=safeUrl(voicemail.report_url);if(reportUrl){const report=node('a','vp3-phone-report',isCall?'Open call report':'Open voicemail report');report.href=reportUrl;card.append(report);}
  }
  function renderVoicemails(){
    if(state?.recording_readiness?.ready===false){
      const contents=[node('p','vp3-phone-empty','Phone recordings need the Cloud database upgrade. Ask an administrator to run upgrade.php, then retry.')];
      if(!stateError)contents.push(button('Retry',()=>void refresh()));
      replacePhoneContent(sections.voicemail,...contents);return;
    }
    const controls=node('div');if(state)renderVoicemailSettings(controls);
    const contents=state?.voicemails.length?state.voicemails.map(voicemailCard):[node('p','vp3-phone-empty',state?'No saved voicemail.':'Voicemail is unavailable.')];replacePhoneContent(sections.voicemail,...controls.childNodes,...contents);
  }
  function voicemailSettingsDraft(){
    const saved=state?.voicemail_settings;
    if(!saved?.available||Number(saved.number_id)!==Number(state?.selected_number_id))return null;
    if(!voicemailDraft||voicemailDraft.number_id!==Number(saved.number_id)||!voicemailDraft.dirty){voicemailDraft={number_id:Number(saved.number_id),revision:Number(saved.revision),rings:Number(saved.rings),transcribe:enabled(saved.transcribe),announce:enabled(saved.announce),dirty:false};}
    return voicemailDraft;
  }
  function voicemailSettingsResult(saved,number,revision){
    if(saved?.available!==true||Number(saved.number_id)!==number||!Number.isSafeInteger(saved.revision)||saved.revision<=revision||!Number.isSafeInteger(saved.rings)||saved.rings<2||saved.rings>10||saved.ring_seconds!==saved.rings*6||typeof saved.transcribe!=='boolean'||typeof saved.announce!=='boolean'||typeof saved.greeting?.present!=='boolean')throw phoneError('Voicemail returned an incomplete confirmation. Refresh its settings before trying again.');
    return saved;
  }
  function renderVoicemailSettings(host){
    const saved=state?.voicemail_settings;if(!saved)return;
    const section=node('section','vp3-phone-voicemail-settings');section.setAttribute('aria-label','Voicemail settings');
    section.append(node('h3',null,'Voicemail settings'));
    if(!saved.available){section.append(node('p','vp3-phone-empty',saved.reason_code==='private_owner_required'?'Open your private Phone workspace to manage voicemail.':'Voicemail settings need the Cloud database upgrade. Ask an administrator to run upgrade.php.'));host.append(section);return;}
    const draft=voicemailSettingsDraft();if(!draft)return;const g=generation;
    section.append(node('p','vp3-phone-meta',selectedNumber()?.phone_e164||''));
    const form=node('form','vp3-phone-voicemail-form'),label=node('label','vp3-phone-field','Approximate rings before voicemail'),select=node('select');select.setAttribute('aria-label','Approximate rings before voicemail');select.dataset.phoneFocusKey='voicemail-rings';
    for(let rings=2;rings<=10;rings++){const option=node('option',null,rings+' rings · about '+(rings*6)+' seconds');option.value=String(rings);select.append(option);}select.value=String(draft.rings);select.disabled=voicemailBusy;
    select.addEventListener('change',()=>{if(current(g)&&voicemailDraft===draft){draft.rings=Number(select.value);draft.dirty=true;}});label.append(select);form.append(label);
    form.append(node('p','vp3-phone-empty','Rings are approximate; carriers control the ringing sound. If browser calling is unavailable, voicemail answers immediately.'));
    for(const [key,caption] of [['transcribe','Automatically transcribe new voicemail'],['announce','Post new voicemail in Agent Chat']]){
      const row=node('label','vp3-phone-check'),input=node('input');input.type='checkbox';input.checked=draft[key];input.disabled=voicemailBusy;input.dataset.phoneFocusKey='voicemail-'+key;
      input.addEventListener('change',()=>{if(current(g)&&voicemailDraft===draft){draft[key]=input.checked;draft.dirty=true;}});row.append(input,node('span',null,caption));form.append(row);
    }
    form.append(node('p','vp3-phone-empty','Transcription uses your existing Cloud speech service and may use credits. New voicemail and available transcripts are posted in Chat when enabled.'));
    form.append(node('p','vp3-phone-worker-status',recordingWorkerStatus(state.processing_worker)));
    const save=node('button','vp3-phone-button','Save voicemail settings');save.type='submit';save.disabled=voicemailBusy||Boolean(stateError);form.append(save);
    form.addEventListener('submit',async event=>{event.preventDefault();if(!current(g)||stateError||voicemailBusy||voicemailDraft!==draft||Number(state?.selected_number_id)!==draft.number_id)return;draft.dirty=true;voicemailBusy=true;render();try{const result=await api('save_voicemail_settings',{number_id:draft.number_id,expected_revision:draft.revision,rings:draft.rings,transcribe:draft.transcribe,announce:draft.announce},'POST',g);if(!current(g)||voicemailDraft!==draft||Number(state?.selected_number_id)!==draft.number_id)return;state.voicemail_settings=voicemailSettingsResult(result.voicemail_settings,draft.number_id,draft.revision);voicemailDraft=null;say('Voicemail settings saved.');await refresh();}catch(error){if(current(g))say(error.phonePublicMessage||'The voicemail settings could not be confirmed. Refresh before trying again.');}finally{if(current(g)){voicemailBusy=false;render();}}});section.append(form);
    const greeting=node('div','vp3-phone-greeting');greeting.append(node('h4',null,'Personal greeting'));
    if(greetingCapture)greeting.append(node('p','vp3-phone-empty',greetingCapture.phase==='recording'?'Recording your greeting. Stops after 60 seconds.':'Waiting for microphone permission…'));
    else greeting.append(node('p','vp3-phone-empty',greetingDraft?'Preview your new greeting before saving.':saved.greeting?.present?'Your recorded greeting is active.':'The standard greeting is active.'));
    const preview=greetingDraft?.url||safeUrl(saved.greeting?.preview_url);if(preview&&!greetingCapture){const audio=node('audio');audio.controls=true;audio.preload='none';audio.src=preview;audio.dataset.phoneRecordingKey='greeting-'+draft.number_id;audio.setAttribute('aria-label','Preview voicemail greeting');localAudio(audio);greeting.append(audio);}
    const actions=node('div','vp3-phone-greeting-actions');
    if(greetingCapture){actions.append(button('Stop recording greeting',()=>{finishGreeting();render();}),button('Cancel greeting',()=>{clearGreeting();render();}));}
    else{
      const record=button(greetingDraft?'Record again':'Record greeting',event=>{if(event.isTrusted&&current(g))void startGreeting(draft);});record.disabled=voicemailBusy||Boolean(active||callBusy||setupPending||pending.size||stateError)||!greetingCaptureAsset||!greetingEndpoint;actions.append(record);
      if(greetingDraft){const saveGreeting=button('Save greeting',()=>void saveGreetingDraft());saveGreeting.disabled=voicemailBusy||Boolean(stateError);actions.append(saveGreeting,button('Cancel greeting',()=>{clearGreeting();render();}));}
      else if(saved.greeting?.present){const reset=button('Use standard greeting',async()=>{if(voicemailBusy||stateError||!current(g)||Number(state?.selected_number_id)!==draft.number_id)return;const revision=draft.revision;voicemailBusy=true;render();try{const result=await api('use_default_voicemail_greeting',{number_id:draft.number_id,expected_revision:revision},'POST',g);if(current(g)&&Number(state?.selected_number_id)===draft.number_id){state.voicemail_settings=voicemailSettingsResult(result.voicemail_settings,draft.number_id,revision);if(voicemailDraft?.number_id===draft.number_id)voicemailDraft.revision=Number(result.voicemail_settings.revision);say('Standard voicemail greeting restored.');}}catch(error){if(current(g))say(error.phonePublicMessage||'The greeting change could not be confirmed. Refresh before trying again.');}finally{if(current(g)){voicemailBusy=false;render();}}});reset.disabled=voicemailBusy||Boolean(stateError);actions.append(reset);}
    }
    greeting.append(actions,node('p','vp3-phone-empty','Record 1–60 seconds. Callers still hear the recording notice before leaving a message.'));section.append(greeting);host.append(section);
  }
  function stopGreetingCapture(){
    const capture=greetingCapture;greetingCapture=null;if(!capture)return null;capture.stopped=true;clearTimeout(capture.timer);
    try{capture.source?.disconnect();capture.worklet?.disconnect();if(capture.worklet)capture.worklet.port.onmessage=null;}catch(_){}
    for(const track of capture.stream?.getTracks?.()||[])track.stop();capture.ticket?.release();capture.ticket=null;void capture.ctx?.close?.().catch(()=>{});return capture;
  }
  function clearGreeting(){
    stopGreetingCapture();if(greetingSaveRequest){greetingSaveRequest.abort();greetingSaveRequest=null;voicemailBusy=false;}
    for(const audio of [...audioNodes])if(String(audio.dataset.phoneRecordingKey||'').startsWith('greeting-')){audio.pause();audio.removeAttribute('src');audio.load();audioNodes.delete(audio);}
    if(greetingDraft?.url)URL.revokeObjectURL(greetingDraft.url);greetingDraft=null;
  }
  async function startGreeting(draft){
    if(stateError||voicemailBusy||greetingCapture||active||callBusy||setupPending||pending.size||Number(state?.selected_number_id)!==draft.number_id||!greetingCaptureAsset||!greetingEndpoint)return;
    clearGreeting();clearAudio();const g=generation,capture={generation:g,number_id:draft.number_id,revision:draft.revision,chunks:[],bytes:0,phase:'starting',stopped:false};greetingCapture=capture;render();
    try{
      const lease=window.StonefellowVoiceLeaseV122;capture.ticket=lease?.acquireCapture?.('phone-voicemail-greeting');if(!capture.ticket)throw new Error('Stop the other microphone session before recording your greeting.');
      const AudioContext=window.AudioContext||window.webkitAudioContext;if(!AudioContext||!navigator.mediaDevices?.getUserMedia||!window.AudioWorkletNode)throw new Error('Greeting recording is unavailable in this browser.');
      capture.ctx=new AudioContext();await capture.ctx.resume();await capture.ctx.audioWorklet.addModule(greetingCaptureAsset);
      if(!current(g)||greetingCapture!==capture||capture.stopped)return;
      const stream=await navigator.mediaDevices.getUserMedia({audio:{echoCancellation:true,noiseSuppression:true},video:false});
      if(!current(g)||greetingCapture!==capture||capture.stopped){for(const track of stream.getTracks())track.stop();return;}
      capture.stream=stream;if(!capture.ticket.isCurrent?.()||capture.ticket.ownStream(stream)!==true)throw new Error('Microphone ownership changed. Record your greeting again.');capture.source=capture.ctx.createMediaStreamSource(stream);capture.worklet=new AudioWorkletNode(capture.ctx,'vp3-voicemail-greeting-v1');
      capture.worklet.port.onmessage=event=>{if(greetingCapture!==capture||!current(g)||!(event.data instanceof ArrayBuffer)||event.data.byteLength!==3200||capture.bytes>=1920000)return;capture.chunks.push(new Uint8Array(event.data));capture.bytes+=event.data.byteLength;};
      capture.source.connect(capture.worklet);capture.worklet.connect(capture.ctx.destination);capture.phase='recording';capture.timer=setTimeout(()=>{if(greetingCapture===capture){finishGreeting();render();}},60000);render();
    }catch(error){if(greetingCapture===capture){stopGreetingCapture();if(current(g)){say(error.name==='NotAllowedError'?'Microphone permission was not allowed.':error.message);render();}}}
  }
  function finishGreeting(){
    const capture=stopGreetingCapture();if(!capture||!current(capture.generation))return;
    if(capture.bytes<32000){say('Record at least one second before saving your greeting.');return;}
    const buffer=new ArrayBuffer(44+capture.bytes),view=new DataView(buffer),bytes=new Uint8Array(buffer);const write=(offset,value)=>{for(let i=0;i<value.length;i++)view.setUint8(offset+i,value.charCodeAt(i));};
    write(0,'RIFF');view.setUint32(4,36+capture.bytes,true);write(8,'WAVE');write(12,'fmt ');view.setUint32(16,16,true);view.setUint16(20,1,true);view.setUint16(22,1,true);view.setUint32(24,16000,true);view.setUint32(28,32000,true);view.setUint16(32,2,true);view.setUint16(34,16,true);write(36,'data');view.setUint32(40,capture.bytes,true);let offset=44;for(const chunk of capture.chunks){bytes.set(chunk,offset);offset+=chunk.length;}
    const blob=new Blob([buffer],{type:'audio/wav'});greetingDraft={blob,url:URL.createObjectURL(blob),number_id:capture.number_id,revision:capture.revision,generation:capture.generation};say('Preview your greeting, then save it.');
  }
  async function saveGreetingDraft(){
    const draft=greetingDraft,g=generation;if(!draft||draft.generation!==g||stateError||voicemailBusy||!current(g)||Number(state?.selected_number_id)!==draft.number_id||!greetingEndpoint)return;
    const revision=draft.revision;voicemailBusy=true;render();const controller=new AbortController();greetingSaveRequest=controller;requests.add(controller);const timer=setTimeout(()=>controller.abort(),30000);
    try{
      const form=new FormData();for(const [key,value] of Object.entries(scopeBody({csrf_token:config.csrf,number_id:draft.number_id,expected_revision:revision})))form.append(key,String(value));form.append('greeting',draft.blob,'greeting.wav');
      const response=await fetch(greetingEndpoint,{method:'POST',credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'},body:form,signal:controller.signal});
      if(current(g)&&(response.status===401||response.status===403)){revoke();return;}
      if(!current(g)||greetingDraft!==draft||Number(state?.selected_number_id)!==draft.number_id)return;const data=await response.json();
      if(!current(g)||greetingDraft!==draft||Number(state?.selected_number_id)!==draft.number_id)return;
      if(!response.ok||data?.ok!==true)throw phoneError(response.status===409?'Voicemail settings changed. Record and review a new greeting before saving.':'The greeting could not be saved. Try recording again.');
      state.voicemail_settings=voicemailSettingsResult(data.voicemail_settings,draft.number_id,revision);if(voicemailDraft?.number_id===draft.number_id)voicemailDraft.revision=Number(data.voicemail_settings.revision);clearGreeting();say('Your personal voicemail greeting is saved.');render();
    }catch(error){if(current(g)&&greetingDraft===draft&&Number(state?.selected_number_id)===draft.number_id)say(error.phonePublicMessage||(error.name==='AbortError'?'Saving the greeting timed out. Refresh to check whether it was saved.':'The greeting could not be confirmed. Refresh before trying again.'));}
    finally{clearTimeout(timer);requests.delete(controller);if(greetingSaveRequest===controller){greetingSaveRequest=null;if(current(g)){voicemailBusy=false;render();}}}
  }
  function renderVoicemailActions(card,voicemail,g){
    const id=voicemailKey(voicemail.id);if(!id)return;const pendingAction=voicemailActions.get(id),actions=node('div','vp3-phone-voicemail-actions');
    const invoke=async action=>{
      if(!current(g)||stateError||voicemailActions.get(id)?.busy)return;voicemailActions.set(id,{busy:true,action});render();
      try{const result=await api(action,{voicemail_id:id},'POST',g);if(!current(g))return;
        if(action==='delete_voicemail'){
          if(result.deleted!==true||!Array.isArray(result.redacted_chat_message_ids)||result.redacted_chat_message_ids.length>100||result.redacted_chat_message_ids.some(value=>!Number.isSafeInteger(value)||value<1))throw phoneError('The voicemail deletion could not be confirmed. Refresh its status before trying again.');
          clearAudio();state.voicemails=state.voicemails.filter(item=>item.id!==id);say('Voice message deleted.');window.dispatchEvent(new CustomEvent('vp3:phone-workspace-event',{detail:{kind:'voicemail_deleted',conversation_id:context.conversation_id,agent_id:context.agent_id,voicemail_id:id,redacted_chat_message_ids:[...new Set(result.redacted_chat_message_ids)]}}));
        }
        else if(action==='transcribe_voicemail')say(result.already_transcribed?'This voicemail already has a saved transcript.':'Voicemail transcription queued. Its saved result will appear here.');
        else{if(result.posted!==true||Number(result.conversation_id)!==context.conversation_id)throw phoneError('The voicemail Chat post could not be confirmed. Refresh before trying again.');say('Voicemail posted in Agent Chat.');window.dispatchEvent(new CustomEvent('vp3:phone-workspace-event',{detail:{kind:'voicemail',conversation_id:result.conversation_id,agent_id:context.agent_id}}));}
        await refresh();
      }catch(error){if(current(g))say(error.message);}finally{if(current(g)){voicemailActions.delete(id);render();}}
    };
    if(pendingAction?.confirm){actions.append(node('p','vp3-phone-empty','Delete this voice message, its saved transcript and its Phone posts in Chat?'),button('Delete voicemail permanently',()=>void invoke('delete_voicemail')),button('Keep voicemail',()=>{voicemailActions.delete(id);render();}));}
    else{
      if(voicemail.can_transcribe&&voicemail.error_code!=='recording_unavailable'){const transcribe=button('Transcribe voicemail',()=>void invoke('transcribe_voicemail'));transcribe.disabled=Boolean(pendingAction?.busy||stateError);actions.append(transcribe);}
      if(voicemail.can_post&&voicemail.error_code!=='recording_unavailable'){const post=button('Post voicemail to Chat',()=>void invoke('post_voicemail'));post.disabled=Boolean(pendingAction?.busy||stateError);actions.append(post);}
      if(voicemail.can_delete){const remove=button('Delete voicemail',()=>{if(current(g)&&!stateError){voicemailActions.set(id,{confirm:true});render();}});remove.disabled=Boolean(pendingAction?.busy||stateError);actions.append(remove);}
    }
    if(pendingAction?.busy)actions.append(node('p','vp3-phone-empty','Updating voicemail…'));card.append(actions);
  }
  const voicePrefix="This is the VP3 AI assistant, relaying the owner's approved response. ";
  async function toggleVoiceArm(event,g){
    if(remoteView()){if(event.isTrusted)continuity.focus(context);return;}
    if(!event.isTrusted||!current(g)||deviceSession||active||callBusy||pending.size||state?.operator_live?.voice_available!==true)return;
    if(voiceArm){voiceArm.mixer.close();voiceArm=null;render();return;}
    const Audio=window.AudioContext||window.webkitAudioContext;
    if(typeof Audio!=='function'||typeof window.VP3OperatorVoiceMixerV1?.create!=='function')return;
    let arm;
    try{
      const audio=new Audio();
      const mixer=window.VP3OperatorVoiceMixerV1.create(audio,reason=>{
        if(deviceSession?.voiceMixer!==mixer)return;
        if(reason==='audio_context_lost'||reason==='input_lost')stopDevice('The prepared phone audio path was interrupted. Reconnect browser calls.');
        else if(active){stopRemoteCaptions(active,'Agent audio path changed. Human control restored.');render();}
      });
      arm={mixer,pending:true,generation:g};voiceArm=arm;render();
      await audio.resume();
      if(!current(g)||voiceArm!==arm||audio.state!=='running'){mixer.close();if(voiceArm===arm)voiceArm=null;return;}
      arm.pending=false;say('Agent voice path prepared. Enable browser calls when ready.');render();
    }catch(error){arm?.mixer.close();if(voiceArm===arm)voiceArm=null;if(current(g)){say('Agent voice preparation unavailable. Manual phone calling is unchanged.');render();}}
  }
  function voiceMixerCurrent(entry){
    return Boolean(entry&&active===entry&&entry.phase==='active'&&sessionCurrent(entry.session)&&entry.ticket?.isCurrent()&&
      entry.call?.isMuted?.()!==true&&entry.session.voiceMixer?.matches(entry.call?.getLocalStream?.()));
  }
  function canReviewVoice(entry,session){
    const suggestion=session.suggestion;
    return captionCurrent(entry,session)&&session.phase==='listening'&&state?.operator_live?.voice_available===true&&
      voiceMixerCurrent(entry)&&(!session.participation||session.participation.snapshot.phase==='closed')&&!session.busy&&!session.voiceTurn&&suggestion&&typeof suggestion.proof==='string'&&/^[a-f0-9]{64}$/.test(suggestion.proof)&&
      Array.from(suggestion.text).length<=180&&!/[<>]/.test(suggestion.text)&&suggestion.seq>session.voiceUsedSeq&&session.deadline>Date.now()+15000;
  }
  function takeOverVoice(entry,reason='You took over. AI speech and live assistance stopped.'){
    // Local source stops synchronously before any server request; do not mute
    // or disconnect the existing human call.
    entry?.session?.voiceMixer?.stop();
    if(entry?.captionSession)stopRemoteCaptions(entry,reason);
    render();
  }
  function decodeVoicePcm(raw,samples){
    if(!Number.isSafeInteger(samples)||samples<1600||samples>320000||typeof raw!=='string'||raw.length!==Math.ceil(samples*2/3)*4)
      throw new Error('The prepared voice audio is invalid.');
    const binary=atob(raw);if(binary.length!==samples*2)throw new Error('The prepared voice audio is invalid.');
    const pcm=new Int16Array(samples);
    for(let i=0;i<samples;i++){const n=binary.charCodeAt(i*2)|(binary.charCodeAt(i*2+1)<<8);pcm[i]=n>32767?n-65536:n;}
    return pcm;
  }
  async function prepareVoiceTurn(entry,session,event){
    if(!event.isTrusted||!canReviewVoice(entry,session)||session.voiceConsent!==true)return;
    const suggestion=session.suggestion;
    const turn={state:'preparing',seq:suggestion.seq,script:voicePrefix+suggestion.text,token:'',pcm:null,samples:0,timer:0,poll:0};
    session.voiceTurn=turn;session.voiceConsent=false;session.voiceReview=false;session.voiceUsedSeq=turn.seq;session.busy=true;
    // Discard partial caption frames and pause the caption worklet until the
    // approved turn is finished; AI audio must not masquerade as owner speech.
    session.worklet.port.postMessage('stop');render();
    try{
      const result=await liveCaptionRequest(entry,session,'voice_prepare',{token:session.token,source_seq:turn.seq,
        suggestion:suggestion.text,proof:suggestion.proof,voice_consent_attested:true});
      if(!captionCurrent(entry,session)||session.voiceTurn!==turn)return;
      if(!voiceMixerCurrent(entry)||result.call_id!==entry.info.public_id||result.source_seq!==turn.seq||result.script!==turn.script||
        result.state!=='ready'||result.sample_rate!==16000||typeof result.turn_token!=='string'||!/^[a-f0-9]{64}$/.test(result.turn_token)||
        !Number.isSafeInteger(result.expires_epoch)||result.expires_epoch*1000<=Date.now())throw new Error('The approved voice turn could not be verified.');
      turn.pcm=decodeVoicePcm(result.pcm,result.samples);turn.samples=result.samples;turn.token=result.turn_token;turn.expires=result.expires_epoch*1000;turn.state='ready';
      turn.timer=setTimeout(()=>{if(captionCurrent(entry,session)&&session.voiceTurn===turn)takeOverVoice(entry,'Prepared voice expired. Human control restored.');},Math.max(0,turn.expires-Date.now()));
      render();
    }catch(error){if(captionCurrent(entry,session)&&session.voiceTurn===turn)takeOverVoice(entry,error.message||'Voice preparation stopped. Human control restored.');}
  }
  async function finishVoiceTurn(entry,session,turn,removed=false){
    if(!captionCurrent(entry,session)||session.voiceTurn!==turn)return;
    entry.session.voiceMixer?.stop();clearTimeout(turn.timer);clearInterval(turn.poll);turn.pcm?.fill(0);turn.pcm=null;turn.state='finishing';render();
    try{
      const result=await liveCaptionRequest(entry,session,'voice_finish',{token:session.token,source_seq:turn.seq,turn_token:turn.token});
      if(!captionCurrent(entry,session)||session.voiceTurn!==turn)return;
      if(result.call_id!==entry.info.public_id||result.source_seq!==turn.seq||result.state!=='closed')throw new Error('Voice turn closure was not verified.');
      session.voiceTurn=null;session.suggestion=null;session.busy=false;
      if(removed)session.voiceParticipant=false;
      session.voiceNotice=removed?'Agent removed. The human call and captions continue.':
        session.voiceParticipant?'Agent response finished. The Agent remains in this call for another approved response.':
        'Approved turn finished locally. You are speaking again.';
      session.worklet.port.postMessage('start');render();
    }catch(error){if(captionCurrent(entry,session))takeOverVoice(entry,'Voice turn closure was uncertain. Human control restored.');}
  }
  async function speakVoiceTurn(entry,session,event,alongsideHumans=false){
    const turn=session.voiceTurn;
    if(!event.isTrusted||!captionCurrent(entry,session)||!voiceMixerCurrent(entry)||turn?.state!=='ready'||Date.now()>=turn.expires)return;
    clearTimeout(turn.timer);turn.alongsideHumans=alongsideHumans;turn.state='claiming';render();
    try{
      const result=await liveCaptionRequest(entry,session,'voice_claim',{token:session.token,source_seq:turn.seq,turn_token:turn.token});
      if(!captionCurrent(entry,session)||session.voiceTurn!==turn)return;
      if(!voiceMixerCurrent(entry)||result.call_id!==entry.info.public_id||result.source_seq!==turn.seq||result.samples!==turn.samples||
        result.state!=='playing'||!Number.isSafeInteger(result.start_by_epoch)||!Number.isSafeInteger(result.expires_epoch)||
        Date.now()>result.start_by_epoch*1000||Date.now()+turn.samples/16>result.expires_epoch*1000)
        throw new Error('The approved voice playback permission expired.');
      turn.state='playing';if(alongsideHumans)session.voiceParticipant=true;
      entry.session.voiceMixer.play(turn.pcm,entry.call.getLocalStream(),()=>void finishVoiceTurn(entry,session,turn),alongsideHumans);
      turn.pcm.fill(0);turn.pcm=null;
      turn.timer=setTimeout(()=>{if(captionCurrent(entry,session)&&session.voiceTurn===turn)takeOverVoice(entry,'Voice turn time limit reached. Human control restored.');},Math.max(0,result.expires_epoch*1000-Date.now()));
      turn.poll=setInterval(()=>{if(captionCurrent(entry,session)&&session.voiceTurn===turn){if(!voiceMixerCurrent(entry))takeOverVoice(entry,'Voice audio changed. Human control restored.');else void refresh();}},2000);
      render();
    }catch(error){if(captionCurrent(entry,session)&&session.voiceTurn===turn)takeOverVoice(entry,error.message||'Voice turn stopped. Human control restored.');}
  }
  function removeVoiceParticipant(entry,session,event){
    if(!event.isTrusted||!captionCurrent(entry,session)||!session.voiceParticipant)return;
    const turn=session.voiceTurn;
    if(turn){
      if(!['ready','playing'].includes(turn.state))return;
      void finishVoiceTurn(entry,session,turn,true);return;
    }
    session.voiceParticipant=false;session.voiceNotice='Agent removed. The human call and captions continue.';render();
  }
  function renderVoiceTurn(panel,entry,session){
    if(session.voiceNotice)panel.append(node('p','vp3-phone-meta',session.voiceNotice));
    if(session.voiceParticipant&&!session.voiceTurn){
      const presence=node('section','vp3-phone-suggestion');
      presence.append(node('strong',null,'Operator voice · In this call'),
        node('p','vp3-phone-meta','Both people stay connected. Every new Agent response still requires review and approval.'));
      const remove=button('Remove Agent from call',event=>removeVoiceParticipant(entry,session,event),'vp3-phone-button vp3-phone-danger');
      remove.dataset.phoneFocusKey='operator-voice-remove';presence.append(remove);panel.append(presence);
    }
    const turn=session.voiceTurn;
    if(turn){
      const box=node('section','vp3-phone-suggestion');box.append(node('strong',null,'Operator voice · '+({preparing:'Preparing',ready:'Ready for your approval',claiming:'Authorizing playback',playing:'AI speaking',finishing:'Returning to owner'}[turn.state]||'Working')));
      box.append(node('p',null,turn.script));
      if(turn.state==='ready'){
        if(session.voiceParticipant){
          const play=button('Speak approved Agent response',event=>void speakVoiceTurn(entry,session,event,true),'vp3-phone-button vp3-phone-primary');
          play.dataset.phoneFocusKey='operator-voice-play';box.append(play);
        }else{
          const play=button('Speak approved response',event=>void speakVoiceTurn(entry,session,event),'vp3-phone-button vp3-phone-primary');play.dataset.phoneFocusKey='operator-voice-play';box.append(play);
          const join=button('Add Agent to call',event=>void speakVoiceTurn(entry,session,event,true));
          join.dataset.phoneFocusKey='operator-voice-join';box.append(join,node('p','vp3-phone-meta','Both people stay connected. The Agent remains available for future approved responses until you remove it.'));
        }
      }
      const participant=session.voiceParticipant||turn.alongsideHumans;
      const takeover=button(participant?'Remove Agent from call':'Take over now',event=>{
        if(participant)removeVoiceParticipant(entry,session,event);
        else if(event.isTrusted&&captionCurrent(entry,session))takeOverVoice(entry);
      },'vp3-phone-button vp3-phone-danger');
      takeover.disabled=participant&&!['ready','playing'].includes(turn.state);
      takeover.dataset.phoneFocusKey='operator-voice-takeover';box.append(takeover);panel.append(box);return;
    }
    if(!canReviewVoice(entry,session))return;
    const review=button(session.voiceReview?'Cancel voice review':'Review Agent voice response',event=>{
      if(event.isTrusted&&canReviewVoice(entry,session)){session.voiceReview=!session.voiceReview;session.voiceConsent=false;render();}
    });review.dataset.phoneFocusKey='operator-voice-review';panel.append(review);
    if(!session.voiceReview)return;
    const box=node('section','vp3-phone-suggestion');box.append(node('strong',null,'Exact synthetic voice script'),node('p',null,voicePrefix+session.suggestion.text),
      node('p','vp3-phone-meta','Ask everyone for agreement to this AI voice turn. Preparation sends this script to the Cloud speech service and may incur a charge. Playback requires a second explicit click.'));
    const label=node('label','vp3-phone-check'),check=node('input');check.type='checkbox';check.checked=session.voiceConsent===true;check.dataset.phoneFocusKey='operator-voice-consent';
    check.addEventListener('change',event=>{if(event.isTrusted&&captionCurrent(entry,session)){session.voiceConsent=check.checked;render();}});
    label.append(check,node('span',null,'Everyone agrees to hear this AI assistant, and I approve the exact script.'));box.append(label);
    const prepare=button('Prepare approved voice',event=>void prepareVoiceTurn(entry,session,event));prepare.disabled=!session.voiceConsent;prepare.dataset.phoneFocusKey='operator-voice-prepare';box.append(prepare);panel.append(box);
  }
  async function liveCaptionRequest(entry,session,action,fields={}){
    if(!liveEndpoint||!current(session.generation)||active!==entry||entry.captionSession!==session)throw new Error('Live caption context changed.');
    const controller=new AbortController();session.request=controller;const timer=setTimeout(()=>controller.abort(),38000);
    try{
      const response=await fetch(liveEndpoint,{method:'POST',credentials:'same-origin',cache:'no-store',signal:controller.signal,
        headers:{Accept:'application/json','Content-Type':'application/json'},body:JSON.stringify({action,csrf_token:config.csrf,call_id:entry.info.public_id,
          ...session.scope,...fields})});
      const data=await response.json();
      if(!response.ok||data?.ok!==true)throw new Error(typeof data?.message==='string'?text(data.message).slice(0,300):'Live caption request could not be verified.');
      return data;
    }finally{clearTimeout(timer);if(session.request===controller)session.request=null;}
  }
  function stopCaptionReceipt(entry,session,token){
    if(!liveEndpoint||typeof token!=='string'||!/^[a-f0-9]{64}$/.test(token))return;
    // Stop is bound to the original Chat, never the newly selected Chat.
    // Local capture has already stopped; a failed stop request cannot send audio.
    void fetch(liveEndpoint,{method:'POST',credentials:'same-origin',cache:'no-store',keepalive:true,
      headers:{Accept:'application/json','Content-Type':'application/json'},body:JSON.stringify({action:'stop',csrf_token:config.csrf,
        call_id:entry.info.public_id,...session.scope,token})}).catch(()=>{});
  }
  function stopRemoteCaptions(entry,reason='Live captions stopped.'){
    if(!entry)return;const session=entry.captionSession;
    entry.captionPrompt=false;entry.captionConsent=false;entry.captionBoth=false;entry.captionAssist=false;
    if(!session)return;
    clearCoachSpeech(entry);
    session.participation?.stop(reason);
    entry.session?.voiceMixer?.stop();
    if(session.voiceTurn){clearTimeout(session.voiceTurn.timer);clearInterval(session.voiceTurn.poll);session.voiceTurn.pcm?.fill(0);session.voiceTurn.pcm=null;session.voiceTurn=null;}
    entry.captionSession=null;entry.captionNotice=reason;entry.captionClosed=Boolean(session.startSent);
    session.phase='closed';session.request?.abort();clearTimeout(session.timer);
    // This is a derived remote stream; do not stop or mute the actual phone tracks.
    if(session.track&&session.trackEnded)session.track.removeEventListener('ended',session.trackEnded);
    if(session.localTrack&&session.trackEnded)session.localTrack.removeEventListener('ended',session.trackEnded);
    if(session.worklet){session.worklet.port.onmessage=null;try{session.worklet.port.postMessage('stop');session.worklet.port.close();session.worklet.disconnect();}catch(_){}}
    try{session.source?.disconnect();}catch(_){}
    try{session.localSource?.disconnect();}catch(_){}
    if(session.context){session.context.onstatechange=null;try{void session.context.close().catch(()=>{});}catch(_){}}
    session.captions.length=0;session.receipts.length=0;session.suggestion=null;stopCaptionReceipt(entry,session,session.token);
  }
  function captionCurrent(entry,session){
    return current(session.generation)&&active===entry&&entry.captionSession===session&&entry.phase==='active'&&sessionCurrent(entry.session);
  }
  function encodeCaptionPcm(buffer){
    if(!(buffer instanceof ArrayBuffer)||buffer.byteLength!==128000)throw new Error('Invalid caption audio frame.');
    const bytes=new Uint8Array(buffer),parts=[];
    for(let offset=0;offset<bytes.length;offset+=8192)parts.push(String.fromCharCode(...bytes.subarray(offset,offset+8192)));
    return btoa(parts.join(''));
  }
  function captionTracksCurrent(entry,session){
    const remote=entry.call?.getRemoteStream?.()?.getAudioTracks?.()||[];
    if(remote.length!==1||remote[0]!==session.track||session.track.readyState!=='live'||session.track.enabled===false)return false;
    if(session.mode==='both'){
      const local=(session.rawLocal?entry.session.voiceMixer?.originalStream:entry.call?.getLocalStream?.())?.getAudioTracks?.()||[];
      if(local.length!==1||local[0]!==session.localTrack||session.localTrack.readyState!=='live'||session.localTrack.enabled===false||
        entry.call?.isMuted?.()===true||!entry.ticket?.isCurrent()||(session.rawLocal&&!voiceMixerCurrent(entry)))return false;
    }
    return true;
  }
  function highlightCaption(block,line,entry,session){
    const hints=[];
    if(/\b(?:i|we)\s*(?:will|['’]ll|can|promise|agree|plan to)\b|\b(?:committed to|follow up|send you)\b/i.test(line.text))hints.push('Confirm who will follow up');
    if(/\b(?:today|tonight|tomorrow|next week|(?:mon|tues|wednes|thurs|fri|satur|sun)day|jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|may\s+\d+|june?|july?|aug(?:ust)?|sept?(?:ember)?|oct(?:ober)?|nov(?:ember)?|dec(?:ember)?)\b|\b\d{1,2}[/:.-]\d{1,2}\b|\b\d{1,2}\s?[ap]m\b/i.test(line.text))hints.push('Verify the date and time');
    if(/[$€£]\s?\d|\b\d[\d,.]*\s*(?:dollars?|euros?|pounds?|usd|percent)\b|\d%/i.test(line.text))hints.push('Confirm the amount');
    if(/\?/.test(line.text))hints.push('Check the answer before replying');
    if(!hints.length)return;
    const feedback=node('p','vp3-phone-meta',hints.join(' · '));
    const add=button('Add to private notes',event=>{
      if(!event.isTrusted||canvasEntry!==entry||!captionCurrent(entry,session))return;
      const field=entry.notesPanel?.querySelector('textarea');if(!field)return;
      const item=(line.side==='local_audio'?'My audio':'Caller audio')+' · '+callDuration(line.elapsed)+' — '+line.text;
      if(field.value.includes(item)){feedback.textContent='Already in notes.';return;}
      const next=[field.value,item].filter(Boolean).join('\n');
      if(next.length>field.maxLength){feedback.textContent='Make room in private notes first.';return;}
      field.value=next;field.dispatchEvent(new Event('input'));feedback.textContent='Added to private notes. Verify wording before saving.';
    });
    block.append(feedback,add);
  }
  function addCaptionLine(session,side,value,seq,elapsed){
    if(typeof value!=='string'||value.length>2400)throw new Error('The live caption result could not be verified.');
    if(value.trim())session.captions.push({side,text:text(value),seq,elapsed});
    // Capture is bounded by the server's session grant, at most 60 segments.
  }
  function readCaptionReceipts(session,result,seq){
    if(!session.assist)return;
    const expected=[['remote_audio',result.text],...(session.mode==='both'?[['local_audio',result.local_text]]:[])].filter(([,value])=>value.trim());
    if(!Array.isArray(result.receipts)||result.receipts.length!==expected.length)throw new Error('Caption evidence could not be verified.');
    for(let i=0;i<expected.length;i++){
      const [speaker,value]=expected[i],receipt=result.receipts[i];
      if(!receipt||receipt.seq!==seq||receipt.speaker!==speaker||receipt.text!==value||typeof receipt.proof!=='string'||!/^[a-f0-9]{64}$/.test(receipt.proof))
        throw new Error('Caption evidence could not be verified.');
      session.receipts.push({seq,speaker,text:value,proof:receipt.proof});
    }
    session.receipts=session.receipts.filter(r=>r.seq>=Math.max(1,seq-7)).slice(-8);
    while(session.receipts.reduce((sum,r)=>sum+Array.from(r.text).length,0)>5000)session.receipts.shift();
  }
  async function requestPrivateSuggestion(entry,session,event,focus=null){
    if(!event.isTrusted||!captionCurrent(entry,session)||session.phase!=='listening'||!session.assist||session.busy||
      (session.participation&&session.participation.snapshot.phase!=='closed')||
      session.suggestionAttempts>=2||Date.now()<session.nextSuggestionAt||!session.receipts.some(r=>r.speaker==='remote_audio'))return;
    if(!captionTracksCurrent(entry,session)){stopRemoteCaptions(entry,'Call audio changed. Live captions stopped.');render();return;}
    const last=session.receipts.at(-1)?.seq||0;if(last<=session.lastSuggestionSeq)return;
    const receipts=session.receipts.map(r=>({...r}));
    if(focus&&(!coachingCurrent(entry,focus.c)||focus.c.reply||session.voiceTurn||focus.goal.status==='achieved'))return;
    const coach=focus?{token:focus.c.plan.token,goal:focus.goal.key,method:focus.pick?.version||''}:null;
    if(focus){focus.c.pending=focus;focus.c.notice='';focus.c.wording='';focus.c.needsPaint=true;}
    session.busy=true;session.suggestionPending=true;session.suggestion=null;session.suggestionError='';
    session.suggestionAttempts++;session.lastSuggestionSeq=last;session.nextSuggestionAt=Date.now()+20000;render();
    try{
      const result=await liveCaptionRequest(entry,session,'suggest',{token:session.token,receipts,...(coach?{coach}:{})});
      if(!captionCurrent(entry,session))return;
      if(!captionTracksCurrent(entry,session)){stopRemoteCaptions(entry,'Call audio changed. Live captions stopped.');render();return;}
      if(result.call_id!==entry.info.public_id||result.based_on_seq!==last||result.speech_enabled!==false||
        typeof result.suggestion!=='string'||!result.suggestion.trim()||result.suggestion.length>1000||
        !Number.isInteger(result.prior_call_count)||result.prior_call_count<0||result.prior_call_count>3)
        throw new Error('The response suggestion could not be verified.');
      if(focus){
        const c=focus.c,r=result.coaching;
        if(!coachingCurrent(entry,c)||c.pending!==focus)return;
        if(r?.goal!==coach.goal||r.seq!==last||!/^[a-f0-9]{64}$/.test(r.proof)||result.speech_proof)
          throw new Error('Could not verify private coaching.');
        c.reply={text:result.suggestion,seq:last,edit:result.suggestion,receipt:r,goal:focus.goal,method:focus.pick?.title};
        return;
      }
      if(result.coaching)throw new Error('Unexpected coaching response.');
      session.suggestion={text:result.suggestion,prior:result.prior_call_count,seq:last,proof:typeof result.speech_proof==='string'?result.speech_proof:''};session.voiceReview=false;session.voiceConsent=false;
    }catch(error){
      if(captionCurrent(entry,session)){
        if(focus){if(focus.c.pending===focus)focus.c.notice=error.message||'Refresh objectives before trying again.';}
        else session.suggestionError=error.message||'Private suggestion unavailable.';
      }
    }finally{
      if(focus&&focus.c.pending===focus){focus.c.pending=null;focus.c.needsPaint=true;}
      if(captionCurrent(entry,session)){session.busy=false;session.suggestionPending=false;render();}
    }
  }
  async function sendRemoteCaption(entry,session,buffer){
    if(!captionCurrent(entry,session)||session.phase!=='listening')return;
    if(!captionTracksCurrent(entry,session)){stopRemoteCaptions(entry,'Call audio changed. Live captions stopped.');render();return;}
    // Slow speech responses never accumulate a private audio backlog.
    if(session.busy){session.skipped=Math.min(999,session.skipped+1);render();return;}
    if(!captionTracksCurrent(entry,session)){stopRemoteCaptions(entry,'Call audio changed. Live captions stopped.');render();return;}
    if(session.seq>session.maxSequences||Date.now()>=session.deadline){stopRemoteCaptions(entry,'Live caption allowance ended.');render();return;}
    const cost=session.mode==='both'?8:4;
    if(Number.isInteger(session.audioRemaining)&&session.audioRemaining<cost){stopRemoteCaptions(entry,'Caption processing allowance ended. The human call continues.');render();return;}
    if(Number.isInteger(session.audioRemaining))session.audioRemaining-=cost;
    // Timestamp each captured segment against this call, before Cloud latency.
    const elapsed=Math.max(0,Math.floor((Date.now()-entry.connectedAt)/1000));
    session.busy=true;const seq=session.seq++;
    try{
      const fields={token:session.token,seq,pcm:encodeCaptionPcm(session.mode==='both'?buffer?.remote:buffer)};
      if(session.mode==='both')fields.local_pcm=encodeCaptionPcm(buffer?.local);
      const result=await liveCaptionRequest(entry,session,'chunk',fields);
      if(!captionCurrent(entry,session))return;
      if(result.call_id!==entry.info.public_id||result.seq!==seq||result.speaker!=='remote_audio'||typeof result.text!=='string'||result.text.length>2400)
        throw new Error('The live caption result could not be verified.');
      if(!captionTracksCurrent(entry,session)){stopRemoteCaptions(entry,'Call audio changed. Live captions stopped.');render();return;}
      if(Number.isInteger(session.audioRemaining)){
        if(!Number.isInteger(result.audio_seconds_remaining)||result.audio_seconds_remaining<0||result.audio_seconds_remaining>session.audioLimit-seq*cost)
          throw new Error('The caption processing balance could not be verified.');
        session.audioRemaining=result.audio_seconds_remaining;
      }
      addCaptionLine(session,'remote_audio',result.text,seq,elapsed);
      if(session.mode==='both')addCaptionLine(session,'local_audio',result.local_text,seq,elapsed);
      else if('local_text' in result)throw new Error('Unexpected local caption.');
      readCaptionReceipts(session,result,seq);
      cueCoach(entry,session,result.text,seq);
      render();
    }catch(error){if(captionCurrent(entry,session)){stopRemoteCaptions(entry,error.message||'Live captions stopped.');render();}}
    finally{session.busy=false;if(captionCurrent(entry,session)){render();session.participation?.observe(session.receipts);}}
  }
  async function startRemoteCaptions(entry,event){
    const view=state?.operator_live;
    if(!event.isTrusted||!liveEndpoint||!captureAsset||active!==entry||entry.phase!=='active'||entry.captionSession||
      !entry.captionConsent||entry.captionClosed||view?.eligible!==true||view.state!=='off'||view.call_id!==entry.info.public_id)return;
    const Audio=window.AudioContext||window.webkitAudioContext;
    const remote=entry.call?.getRemoteStream?.(),tracks=remote?.getAudioTracks?.()||[];
    const mode=view.assist_available===true&&entry.captionBoth===true?'both':'remote';
    const assist=view.assist_available===true&&entry.captionAssist===true;
    const seconds=view.controls_available===true?(entry.captionSeconds??(mode==='both'?60:120)):(mode==='both'?60:120);
    const rawLocal=mode==='both'&&Boolean(entry.session.voiceMixer?.originalStream);
    const local=mode==='both'?(rawLocal?entry.session.voiceMixer.originalStream:entry.call?.getLocalStream?.()):null,localTracks=local?.getAudioTracks?.()||[];
    if(typeof Audio!=='function'||typeof window.AudioWorkletNode!=='function'||tracks.length!==1||tracks[0].readyState!=='live'){
      entry.captionNotice='A supported live remote audio stream is not available. Manual calling is unchanged.';entry.captionPrompt=false;entry.captionConsent=false;entry.captionBoth=false;entry.captionAssist=false;render();return;
    }
    if(mode==='both'&&(localTracks.length!==1||localTracks[0]===tracks[0]||localTracks[0].readyState!=='live'||localTracks[0].enabled===false||
      entry.call?.isMuted?.()===true||!entry.ticket?.isCurrent())){
      entry.captionNotice='Both-sided capture requires the unmuted, already-owned local phone track. No new microphone will be opened.';render();return;
    }
    const session={generation,scope:{conversation_id:context.conversation_id,agent_id:context.agent_id},phase:'starting',captions:[],receipts:[],
      skipped:0,seq:1,maxSequences:mode==='both'?15:30,busy:false,startSent:false,track:tracks[0],localTrack:localTracks[0],rawLocal,mode,assist,token:'',
      suggestionAttempts:0,lastSuggestionSeq:0,nextSuggestionAt:0,suggestionPending:false,suggestion:null,suggestionError:'',
      voiceTurn:null,voiceUsedSeq:0,voiceReview:false,voiceConsent:false,voiceNotice:'',voiceParticipant:false};
    entry.captionSession=session;entry.captionPrompt=false;entry.captionConsent=false;entry.captionBoth=false;entry.captionAssist=false;entry.captionNotice='';render();
    try{
      session.context=new Audio();
      if(!session.context.audioWorklet||session.context.sampleRate<16000||session.context.sampleRate>96000)throw new Error('This browser does not support live caller audio capture.');
      await session.context.resume();await session.context.audioWorklet.addModule(captureAsset);
      if(!captionCurrent(entry,session)||session.context.state!=='running'||!captionTracksCurrent(entry,session))throw new Error('The required call audio is not available.');
      session.source=session.context.createMediaStreamSource(remote);
      if(mode==='both')session.localSource=session.context.createMediaStreamSource(local);
      session.worklet=new AudioWorkletNode(session.context,'vp3-operator-remote-capture-v1',{numberOfInputs:mode==='both'?2:1,numberOfOutputs:1,outputChannelCount:[1],channelCount:1,channelCountMode:'explicit',processorOptions:{mode}});
      session.worklet.port.onmessage=message=>{
        if(!captionCurrent(entry,session)||session.phase!=='listening')return;
        if(message.data?.activity===true){session.participation?.activity();return;}
        const phase=session.participation?.snapshot.phase;
        if(phase&&!['listening','closed','paused'].includes(phase)){
          session.participation?.missedCaption?.();
          return;
        }
        if(phase==='paused'&&session.participation.snapshot.pending)return;
        void sendRemoteCaption(entry,session,message.data);
      };
      session.worklet.onprocessorerror=()=>{if(captionCurrent(entry,session)){stopRemoteCaptions(entry,'Remote caption capture stopped.');render();}};
      session.trackEnded=()=>{if(captionCurrent(entry,session)){stopRemoteCaptions(entry,'Remote call audio ended.');render();}};
      session.track.addEventListener('ended',session.trackEnded,{once:true});
      session.localTrack?.addEventListener('ended',session.trackEnded,{once:true});
      // The explicit consent confirmation was made before any audio capture.
      session.startSent=true;
      const result=await liveCaptionRequest(entry,session,'start',{consent_attested:true,...(view.assist_available===true?{capture_mode:mode,suggestions_attested:assist}:{}),
        ...(view.controls_available===true?{session_seconds:seconds}:{})});
      if(!captionCurrent(entry,session)){stopCaptionReceipt(entry,session,result.token);return;}
      if(result.call_id!==entry.info.public_id||typeof result.token!=='string'||!/^[a-f0-9]{64}$/.test(result.token)||
        result.execution!=='captions_only'||result.chunk_seconds!==4||!Number.isSafeInteger(result.expires_epoch))throw new Error('Live caption authorization could not be verified.');
      session.token=result.token;
      if((result.capture_mode??'remote')!==mode||(result.suggestions_enabled??false)!==assist)throw new Error('Live assistance preferences could not be verified.');
      if(view.controls_available===true){
        if(result.session_seconds!==seconds||result.audio_limit_seconds!==seconds*(mode==='both'?2:1)||result.max_sequences!==Math.floor(seconds/4))
          throw new Error('Live caption limits could not be verified.');
        if(!Number.isInteger(result.audio_seconds_remaining)||result.audio_seconds_remaining<(mode==='both'?8:4)||result.audio_seconds_remaining>result.audio_limit_seconds)
          throw new Error('The caption processing balance could not be verified.');
        session.audioRemaining=result.audio_seconds_remaining;session.audioLimit=result.audio_limit_seconds;
        session.maxSequences=result.max_sequences;
      }
      session.deadline=Math.min(Date.now()+seconds*1000,result.expires_epoch*1000);
      if(session.deadline<=Date.now()||session.context.state!=='running'||!captionTracksCurrent(entry,session))throw new Error('Live caption authorization expired.');
      session.phase='listening';session.timer=setTimeout(()=>{if(captionCurrent(entry,session)){stopRemoteCaptions(entry,'Live caption time limit reached.');render();}},session.deadline-Date.now());
      session.context.onstatechange=()=>{if(captionCurrent(entry,session)&&session.context.state!=='running'){stopRemoteCaptions(entry,'Browser audio processing stopped.');render();}};
      session.source.connect(session.worklet,0,0);if(session.localSource)session.localSource.connect(session.worklet,0,1);
      session.worklet.connect(session.context.destination);
      // Worklet output is always silent: do not duplicate or inject audio.
      session.worklet.port.postMessage('start');render();
    }catch(error){if(captionCurrent(entry,session)){stopRemoteCaptions(entry,error.message||'Live captions are unavailable.');render();}}
  }
  function revokeParticipationReceipt(entry,session,token){
    if(!hashParticipation(token))return Promise.resolve();
    return fetch(liveEndpoint,{method:'POST',credentials:'same-origin',cache:'no-store',keepalive:true,
      headers:{Accept:'application/json','Content-Type':'application/json'},body:JSON.stringify({action:'participation_stop',csrf_token:config.csrf,
        call_id:entry.info.public_id,...session.scope,token:session.token,participation_token:token})}).catch(()=>{});
  }
  function hashParticipation(token){return typeof token==='string'&&/^[a-f0-9]{64}$/.test(token);}
  function startParticipation(entry,session,event){
    if(!event.isTrusted||!captionCurrent(entry,session)||session.phase!=='listening'||session.participation||!session.participationConsent||session.busy||session.voiceTurn||
      session.mode!=='both'||!session.assist||!session.rawLocal||!voiceMixerCurrent(entry)||state?.operator_live?.participation_available!==true||
      typeof window.VP3OperatorParticipationV1?.create!=='function')return;
    session.voiceParticipant=false;session.suggestion=null;session.voiceConsent=false;session.voiceReview=false;
    const controller=window.VP3OperatorParticipationV1.create({callId:entry.info.public_id,deadline:session.deadline,
      current:()=>captionCurrent(entry,session)&&captionTracksCurrent(entry,session)&&voiceMixerCurrent(entry)&&!stateError&&state?.operator_live?.eligible===true,
      request:(action,fields)=>liveCaptionRequest(entry,session,action,{token:session.token,...fields}),
      canResume:()=>!session.busy,imageNotices:true,
      imageUpdated:()=>window.dispatchEvent(new CustomEvent('vp3:personal-phone-activity',{detail:{owner_id:Number(config.owner_id),agent_id:session.scope.agent_id,conversation_id:session.scope.conversation_id}})),
      revoke:token=>revokeParticipationReceipt(entry,session,token),decode:decodeVoicePcm,
      play:(pcm,ended)=>entry.session.voiceMixer.play(pcm,entry.call.getLocalStream(),ended,true),
      stopVoice:()=>entry.session.voiceMixer?.stop(),refresh:()=>void refresh(),
      capture:mode=>{
        if(!captionCurrent(entry,session)||!session.worklet)return;
        if(mode==='off'){session.worklet.port.postMessage('observe_off');session.worklet.port.postMessage('start');}
        else session.worklet.port.postMessage(mode==='listen'?'start':mode);
      },changed:()=>{if(captionCurrent(entry,session))render();}});
    session.participation=controller;session.participationConsent=false;
    void controller.start(session.participationHelpful?'helpful':'addressed',state?.operator_live?.controls_available===true?
      {max_decisions:session.participationDecisions??4,max_responses:session.participationResponses??2}:{});render();
  }
  function operatorLimitField(parent,labelText,choices,value,changed,key){
    const label=node('label','vp3-phone-field',labelText),select=node('select');select.setAttribute('aria-label',labelText);select.dataset.phoneFocusKey=key;
    for(const [amount,title] of choices){const option=node('option',null,title);option.value=String(amount);select.append(option);}
    select.value=String(value);select.addEventListener('change',()=>changed(Number(select.value)));label.append(select);parent.append(label);
  }
  function renderCallImages(box,entry,session,controller,status){
    if(!['listening','paused'].includes(status.phase))return;
    const open=button(session.imageSettingsOpen?'Close image settings':'Images during this call',async event=>{
      if(!event.isTrusted||!captionCurrent(entry,session)||session.imageSettingsBusy||status.phase!=='listening')return;
      session.imageSettingsOpen=!session.imageSettingsOpen;
      if(!session.imageSettingsOpen){render();return;}
      session.imageSettingsBusy=true;session.imageSettingsMessage='';render();
      try{const result=await liveCaptionRequest(entry,session,'images_status',{token:session.token,participation_token:controller.token});
        if(captionCurrent(entry,session)&&result.call_id===entry.info.public_id)session.imageSettings={...result};
      }catch(error){session.imageSettingsMessage=error.message;}
      finally{session.imageSettingsBusy=false;if(captionCurrent(entry,session))render();}
    });open.disabled=status.phase!=='listening'||session.imageSettingsBusy;box.append(open);
    if(!session.imageSettingsOpen)return;
    const panel=node('fieldset'),legend=node('legend',null,'Images during this call');panel.append(legend);
    const settings=session.imageSettings;
    if(settings){
      const enabled=node('input');enabled.type='checkbox';enabled.checked=settings.enabled===true;enabled.disabled=session.imageSettingsBusy;
      enabled.setAttribute('aria-label','Allow image requests for this call');
      enabled.addEventListener('change',()=>{settings.enabled=enabled.checked;if(!enabled.checked)settings.send_to_phone=false;render();});
      const label=node('label','vp3-phone-check');label.append(enabled,document.createTextNode('Allow image requests for this call'));panel.append(label);
      const phone=node('input');phone.type='checkbox';phone.checked=settings.send_to_phone===true;
      phone.disabled=!settings.enabled||!settings.phone_available||session.imageSettingsBusy;phone.setAttribute('aria-label','Send completed images to the caller’s phone Inbox');
      phone.addEventListener('change',()=>{settings.send_to_phone=phone.checked;render();});
      const phoneLabel=node('label','vp3-phone-check');phoneLabel.append(phone,document.createTextNode('Send completed images to the caller’s phone Inbox'));panel.append(phoneLabel);
      if(settings.collaboration_available){
        const reference=node('input');reference.type='checkbox';reference.checked=settings.reference_enabled===true;
        reference.disabled=!settings.enabled||!settings.send_to_phone||session.imageSettingsBusy;reference.setAttribute('aria-label','Allow caller reference photos during this call');
        reference.addEventListener('change',()=>{settings.reference_enabled=reference.checked;});
        const referenceLabel=node('label','vp3-phone-check');referenceLabel.append(reference,document.createTextNode('Allow caller reference photos during this call'));panel.append(referenceLabel);
        panel.append(node('p','vp3-phone-meta','The caller can select versions, request a revision, or upload a reference photo from a delivered image. The two-image call limit includes revisions.'));
      }
      if(settings.visuals_available){
        for(const [key,label]of [['visual_suggestions','Offer one relevant visual idea during this call'],['apps_enabled','Allow one private app draft during this call'],['app_phone_enabled','Send the app draft preview to the caller’s approved phone']]){
          const input=node('input');input.type='checkbox';input.checked=settings[key]===true;input.disabled=session.imageSettingsBusy||!settings.enabled||key==='app_phone_enabled'&&(!settings.apps_enabled||!settings.send_to_phone);input.setAttribute('aria-label',label);input.addEventListener('change',()=>{settings[key]=input.checked;render();});const option=node('label','vp3-phone-check');option.append(input,document.createTextNode(label));panel.append(option);
        }
        panel.append(node('p','vp3-phone-meta','Visual suggestions ask before creating an image. App requests use your Coding Agent budget. Say: Agent, build an app for… Draft previews are untested, private and unpublished; review and test them before applying.'));
      }
      panel.append(node('p','vp3-phone-meta',settings.phone_available?'Uses the caller’s assigned approved phone. The Agent confirms delivery in the conversation.':'Assign an approved connected phone with Agent access to this caller’s contact to enable delivery.'));
      const save=button('Save call image settings',async event=>{
        if(!event.isTrusted||!captionCurrent(entry,session)||session.imageSettingsBusy)return;
        session.imageSettingsBusy=true;render();
        try{const result=await liveCaptionRequest(entry,session,'images_save',{token:session.token,participation_token:controller.token,
          enabled:settings.enabled===true,send_to_phone:settings.send_to_phone===true,reference_enabled:settings.enabled===true&&settings.send_to_phone===true&&settings.reference_enabled===true,visual_suggestions:settings.enabled===true&&settings.visual_suggestions===true,apps_enabled:settings.enabled===true&&settings.apps_enabled===true,app_phone_enabled:settings.enabled===true&&settings.apps_enabled===true&&settings.send_to_phone===true&&settings.app_phone_enabled===true,expected_revision:settings.revision});
          if(captionCurrent(entry,session)&&result.call_id===entry.info.public_id){session.imageSettings={...result};session.imageSettingsMessage='Saved. Say: Agent, create an image of…';}
        }catch(error){session.imageSettingsMessage=error.message;session.imageSettings=null;}
        finally{session.imageSettingsBusy=false;if(captionCurrent(entry,session))render();}
      });save.disabled=session.imageSettingsBusy||status.phase!=='listening';panel.append(save);
    }
    const message=node('p',null,session.imageSettingsBusy?'Checking image permissions…':session.imageSettingsMessage||'');message.setAttribute('role','status');panel.append(message);box.append(panel);
  }
  function renderParticipation(panel,entry,session){
    const controller=session.participation;
    if(controller){
      const status=controller.snapshot,box=node('section','vp3-phone-suggestion');
      box.append(node('strong',null,'Agent · Conversation'),node('p',null,status.message));
      const balance=node('p','vp3-phone-meta',status.seconds_remaining+' seconds left · '+status.checks_remaining+' AI checks left · '+status.responses_remaining+' speech reservations left');
      balance.dataset.operatorBalance='';box.append(balance);
      if(status.phase!=='closed'){
        if(status.controls){
          const paused=status.phase==='paused',control=button(paused?'Resume Agent':'Pause Agent',event=>{
            if(event.isTrusted&&captionCurrent(entry,session))void (paused?controller.resume():controller.pause());
          });control.disabled=['starting','pausing','resuming'].includes(status.phase)||(paused&&(status.pending||session.busy||status.seconds_remaining<15||!status.checks_remaining||!status.responses_remaining));
          control.dataset.phoneFocusKey='operator-conversation-pause';box.append(control);
        }
        const remove=button('Remove Agent from conversation',event=>{if(event.isTrusted&&captionCurrent(entry,session))controller.stop();},'vp3-phone-button vp3-phone-danger');
        remove.dataset.phoneFocusKey='operator-conversation-remove';box.append(remove);
      }
      renderCallImages(box,entry,session,controller,status);panel.append(box);return status.phase!=='closed';
    }
    if(session.phase!=='listening'||state?.operator_live?.participation_available!==true||session.mode!=='both'||!session.assist||!session.rawLocal||
      !voiceMixerCurrent(entry)||typeof window.VP3OperatorParticipationV1?.create!=='function')return false;
    const open=button(session.participationPrompt?'Cancel conversation setup':'Conversation mode',event=>{
      if(event.isTrusted&&captionCurrent(entry,session)&&!session.busy&&!session.voiceTurn){session.participationPrompt=!session.participationPrompt;session.participationConsent=false;render();}
    });open.disabled=session.busy||Boolean(session.voiceTurn);open.dataset.phoneFocusKey='operator-conversation-setup';panel.append(open);
    if(!session.participationPrompt)return false;
    const box=node('section','vp3-phone-suggestion');box.append(node('p',null,'Let the Agent answer when addressed as Agent or VP3. It waits for a pause, and either person can interrupt. Say Agent, stop to end automatic replies. The existing caption deadline and hourly allowances still apply. Service charges may apply.'));
    if(state?.operator_live?.controls_available===true){
      operatorLimitField(box,'AI checks for this call',[[2,'2 checks'],[4,'4 checks'],[8,'8 checks']],session.participationDecisions??4,value=>{if(captionCurrent(entry,session)){session.participationDecisions=value;session.participationConsent=false;render();}},'operator-check-limit');
      operatorLimitField(box,'Speech reservations for this call',[[1,'1 speech reservation'],[2,'2 speech reservations'],[4,'4 speech reservations']],session.participationResponses??2,value=>{if(captionCurrent(entry,session)){session.participationResponses=value;session.participationConsent=false;render();}},'operator-speech-limit');
    }
    box.append(node('p','vp3-phone-meta','Limits include earlier requests on this call. A check that waits, or speech that is interrupted or discarded, still uses its reservation. Pause keeps the same clock and balance.'));
    const consent=node('label','vp3-phone-check'),check=node('input');check.type='checkbox';check.checked=session.participationConsent===true;
    check.dataset.phoneFocusKey='operator-conversation-consent';check.addEventListener('change',event=>{if(event.isTrusted&&captionCurrent(entry,session)){session.participationConsent=check.checked;render();}});
    consent.append(check,node('span',null,'Everyone agrees to automatic AI replies and Cloud processing for this conversation.'));box.append(consent);
    const helpful=node('label','vp3-phone-check'),choice=node('input');choice.type='checkbox';choice.checked=session.participationHelpful===true;
    choice.dataset.phoneFocusKey='operator-conversation-helpful';choice.addEventListener('change',event=>{if(event.isTrusted&&captionCurrent(entry,session)){session.participationHelpful=choice.checked;render();}});
    helpful.append(choice,node('span',null,'Also allow brief helpful contributions.'));box.append(helpful);
    const join=button('Let Agent join conversation',event=>startParticipation(entry,session,event),'vp3-phone-button vp3-phone-primary');
    join.disabled=!session.participationConsent||session.busy||Boolean(session.voiceTurn)||session.deadline<Date.now()+15000;
    join.dataset.phoneFocusKey='operator-conversation-start';box.append(join);panel.append(box);return false;
  }
  function renderRemoteCaptions(card,entry,inCanvas=false){
    if(!entry||entry!==active||entry.phase!=='active'||!liveEndpoint||!captureAsset)return;
    const view=state?.operator_live,session=entry.captionSession;
    if(view?.available!==true&&!session&&!entry.captionNotice)return;
    const panel=node('section','vp3-phone-live-caption');panel.append(node('strong',null,'Operator · Live caller captions'));
    panel.append(node('p','vp3-phone-meta','Short Cloud speech segments may be delayed or missed. Processing uses your speech allowance and may incur provider charges. Live captions and private suggestions are not saved in Chat.'));
    if(entry.captionNotice)panel.append(node('p','vp3-phone-meta',entry.captionNotice));
    if(session){
      panel.append(node('p','vp3-phone-meta',session.phase==='listening'?'Live captions on · human call remains in control':'Authorizing live captions…'));
      const participating=session.assist?renderParticipation(panel,entry,session):false;
      if(Number.isInteger(session.audioRemaining))panel.append(node('p','vp3-phone-meta','Caption processing left: up to '+
        Math.floor(session.audioRemaining/(session.mode==='both'?8:4))*4+' seconds for '+(session.mode==='both'?'both audio sides.':'caller audio.')));
      if(session.captions.length){
        if(session.captions.length>8){
          const history=button(session.showEarlier?'Show recent captions':'Show earlier captions',()=>{
            if(!captionCurrent(entry,session))return;
            session.showEarlier=!session.showEarlier;
            render();
          });
          history.setAttribute('aria-expanded',String(Boolean(session.showEarlier)));
          history.dataset.phoneFocusKey='caption-history-'+entry.info.public_id;
          panel.append(history);
        }
        const list=node('div','vp3-phone-caption-lines');
        list.setAttribute('role','log');
        list.setAttribute('aria-live','polite');
        const visible=session.showEarlier?session.captions:session.captions.slice(-8);
        if(inCanvas){
          list.append(node('small','vp3-phone-meta',session.showEarlier?'In call order · segment end times':'Latest captions first · segment end times'));
          if(!session.showEarlier)visible.sort((a,b)=>b.seq-a.seq);
        }
        for(const line of visible){
          const block=node('div','vp3-phone-caption-turn');
          const label=node('strong',null,line.side==='local_audio'?'Your audio':'Caller audio');
          if(inCanvas)label.append(node('time',null,callDuration(line.elapsed)));
          block.append(label,node('p',null,line.text));
          if(inCanvas)highlightCaption(block,line,entry,session);
          list.append(block);
        }
        panel.append(list);
      }
      panel.append(node('p','vp3-phone-meta',session.mode==='both'?'Both audio sides · labels describe tracks, not verified people':'Caller audio only'));
      if(session.skipped)panel.append(node('p','vp3-phone-meta',session.skipped+' audio segments skipped while processing.'));
      if(session.assist){
        if(!participating){
        const suggest=button(session.suggestionPending?'Preparing suggestion…':'Suggest a response',event=>void requestPrivateSuggestion(entry,session,event));
        suggest.disabled=session.phase!=='listening'||session.busy||session.suggestionAttempts>=2||Date.now()<session.nextSuggestionAt||!session.receipts.some(r=>r.speaker==='remote_audio')||(session.receipts.at(-1)?.seq||0)<=session.lastSuggestionSeq;
        suggest.dataset.phoneFocusKey='suggest-response-'+entry.info.public_id;panel.append(suggest);
        if(session.suggestion){const note=node('div','vp3-phone-suggestion');note.append(node('strong',null,'Private suggestion · review before saying'),node('p',null,session.suggestion.text),node('p','vp3-phone-meta','Based on captions through segment '+session.suggestion.seq+' and '+session.suggestion.prior+' prior call records. Not sent or spoken.'));const linked=state?.companion_cards?.[entry.info.public_id];
          if(linked)appendShareDraftButton(note,entry.info.public_id,linked,session.suggestion.text,'Review suggestion for phone');
          panel.append(note);}
        if(session.suggestionError)panel.append(node('p','vp3-phone-meta',session.suggestionError));
        renderVoiceTurn(panel,entry,session);
        }
      }
      if(!inCanvas){
        const stop=button('Stop live captions',event=>{if(event.isTrusted&&active===entry){stopRemoteCaptions(entry);render();}});stop.dataset.phoneFocusKey='stop-caption-'+entry.info.public_id;panel.append(stop);
      }
    }else if(view?.call_id===entry.info.public_id&&view.eligible===true&&view.state==='off'&&!entry.captionClosed){
      if(!entry.captionPrompt){
        const start=button('Live transcription',event=>{if(event.isTrusted&&active===entry){entry.captionPrompt=true;entry.captionConsent=false;entry.captionBoth=false;entry.captionAssist=false;render();}});
        start.dataset.phoneFocusKey='enable-caption-'+entry.info.public_id;panel.append(start);
      }else{
        panel.append(node('p',null,'Ask everyone on the call whether they agree to live AI transcription using the Cloud speech service. A recording notice alone is not consent to this feature.'));
        const label=node('label','vp3-phone-check'),check=node('input');check.type='checkbox';check.checked=entry.captionConsent===true;
        check.dataset.phoneFocusKey='consent-caption-'+entry.info.public_id;
        check.addEventListener('change',event=>{if(event.isTrusted&&active===entry){entry.captionConsent=check.checked;render();}});
        label.append(check,node('span',null,'Everyone on this call has agreed to live Cloud AI transcription.'));panel.append(label);
        if(view.assist_available===true){
          const bothLabel=node('label','vp3-phone-check'),both=node('input');both.type='checkbox';both.checked=entry.captionBoth===true;
          both.dataset.phoneFocusKey='both-caption-'+entry.info.public_id;
          both.addEventListener('change',event=>{if(event.isTrusted&&active===entry){entry.captionBoth=both.checked;if(both.checked&&entry.captionSeconds>120){entry.captionSeconds=120;entry.captionConsent=false;}render();}});
          bothLabel.append(both,node('span',null,view.controls_available===true?'Include both audio sides (everyone agrees).':'Include both audio sides (everyone agrees; up to 60 seconds).'));panel.append(bothLabel);
          const assistLabel=node('label','vp3-phone-check'),assist=node('input');assist.type='checkbox';assist.checked=entry.captionAssist===true;
          assist.dataset.phoneFocusKey='assist-caption-'+entry.info.public_id;
          assist.addEventListener('change',event=>{if(event.isTrusted&&active===entry){entry.captionAssist=assist.checked;render();}});
          assistLabel.append(assist,node('span',null,'Everyone agrees that recent captions may be sent to my configured AI model for private response suggestions (up to two paid requests).'));panel.append(assistLabel);
        }
        if(view.controls_available===true)operatorLimitField(panel,'Caption session limit',[[30,'30 seconds'],[60,'60 seconds'],[120,'120 seconds'],...(entry.captionBoth?[]:[[180,'3 minutes · caller only'],[240,'4 minutes · caller only']])],entry.captionSeconds??(entry.captionBoth?60:120),value=>{
          if(active===entry){entry.captionSeconds=value;entry.captionConsent=false;render();}
        },'operator-session-limit');
        if(view.controls_available===true)panel.append(node('p','vp3-phone-meta','Hourly caption allowance: 240 seconds of audio in total. Both audio sides each use allowance. Earlier call processing reduces what remains.'));
        const actions=node('div','vp3-phone-actions'),start=button('Start live captions',event=>void startRemoteCaptions(entry,event),'vp3-phone-button vp3-phone-primary');
        start.disabled=!entry.captionConsent;start.dataset.phoneFocusKey='start-caption-'+entry.info.public_id;
        const cancel=button('Cancel',()=>{if(active===entry){entry.captionPrompt=false;entry.captionConsent=false;entry.captionBoth=false;entry.captionAssist=false;render();}});actions.append(start,cancel);panel.append(actions);
      }
    }else if(!entry.captionNotice)panel.append(node('p','vp3-phone-meta',view?.state==='authorized'?'Live caption permission belongs to another browser session.':view?.state==='closed'?'Live captions are closed for this call.':view?.reason||'Waiting for a verified answered call and transcription permission.'));
    card.append(panel);
  }
  const managedControlBusy=new Set();
  async function runManagedControl(action,id,g){
    if(!current(g)||managedControlBusy.has(id)||!publicId(id))return;
    managedControlBusy.add(id);render();
    try{
      const result=await api(action,{call_id:id,...(action==='managed_end'?{confirmed:true}:{})},'POST',g);
      if(!current(g))return;
      const row=result.call;
      if(row?.public_id===id&&row.transport_kind==='managed_callback'&&state){
        state.calls=state.calls.map(c=>c.public_id===id?{...c,...row}:c);
        if(state.active_call?.public_id===id)state.active_call={...state.active_call,...row};
      }
      say(action==='managed_end'?'End request processed. Review carrier evidence; hang up on the phone if needed.':'Carrier status checked. Unresolved calls remain unconfirmed.');
      render();void refresh();
    }catch(error){if(current(g))say(error.message||'Carrier result was not confirmed.');}
    finally{managedControlBusy.delete(id);if(current(g))render();}
  }

  // One private, foreground, context-bound review; never persist report speech.
  let managedReview=null,managedReviewTimer=0;
  function clearManagedReview(){
    clearTimeout(managedReviewTimer);managedReviewTimer=0;managedReview=null;
    for(const el of document.querySelectorAll('[data-managed-conversation-review]'))el.remove();
  }
  function reviewCurrent(item){
    return managedReview===item&&current(item.g)&&context.ready&&!document.hidden&&
      context.conversation_id===item.conversation&&context.agent_id===item.agent;
  }
  async function reviewManagedCall(info,g,agenda=false){
    if(!current(g)||document.hidden||!context.ready||(!agenda&&info.transport_kind!=='managed_callback')||
      info.state!=='completed'||Number(info.conversation_id)!==context.conversation_id||!publicId(info.public_id))return;
    clearManagedReview();
    const item={id:info.public_id,g,conversation:context.conversation_id,agent:context.agent_id,agenda,busy:true,data:null,error:''};
    managedReview=item;render();
    try{
      const result=await api(agenda?'operator_objectives_review':'managed_review',{call_id:item.id},'GET',g);
      if(!reviewCurrent(item))return;
      const data=result?.review;
      if(!data||data.call_id!==item.id||data.execution_enabled!==false||(agenda&&data.view!=='call_agenda'))throw new Error('Conversation evidence was not confirmed.');
      item.data=data;
    }catch(error){if(reviewCurrent(item))item.error='Conversation review could not be verified.';}
    finally{
      if(reviewCurrent(item)){
        item.busy=false;render();
        // Explicitly re-open after expiry rather than display stale consent or evidence.
        managedReviewTimer=setTimeout(()=>{if(managedReview===item){clearManagedReview();if(current(g))render();}},60000);
      }
    }
  }
  function appendManagedReview(card,info,g){
    const item=managedReview;
    if(!item||item.id!==info.public_id||!reviewCurrent(item))return;
    const host=node('section','vp3-phone-managed-review');host.dataset.managedConversationReview='1';
    host.setAttribute('aria-label','Private conversation review');
    host.append(node('h3',null,item.agenda?'Call agenda review':'Conversation intelligence'));
    const closeReview=button('Close review',()=>{if(managedReview===item){clearManagedReview();render();}});
    host.append(closeReview);
    if(item.busy){host.append(node('p','vp3-phone-meta','Checking the original saved conversation evidence…'));card.append(host);return;}
    if(item.error){host.append(node('p','vp3-phone-processing-error',item.error));card.append(host);return;}
    const data=item.data||{},coverage=data.coverage;
    if(item.agenda){
      const messages={ready:'Current saved Q&A evidence. Review findings before using them.',partial:'Only part of the transcript has current analysis. Answers are not verified.',stale:'Transcript or Q&A evidence changed. Current answers are not confirmed.',
        not_captured:'No agenda reference was captured when this call began.',none:'No saved agenda applied when this call began.',ambiguous:'More than one agenda matched this call. No agenda was selected.',agenda_changed:'The saved agenda changed after this call. Review the original transcript.',contact_changed:'The saved contact changed after this call.',call_changed:'The original call binding changed.',
        analysis_off:'Q&A analysis was not authorized for this recording.',no_report:'No completed, saved call report is confirmed.',upgrade_required:'Run upgrade.php to enable call agenda review.',unavailable:'Current call evidence could not be verified.'};
      host.append(node('p','vp3-phone-meta',messages[coverage]||messages.unavailable));
      if(data.topics)host.append(node('h4',null,'Saved topics'),node('p',null,String(data.topics).slice(0,700)));
      const labels={answer_reviewed:'Answer found · reviewed',answer_suggested:'Answer suggestion · review needed',open:'Still open',conflicting:'Conflicting findings · review needed',unverified:'No verified matching answer'};
      for(const row of (Array.isArray(data.questions)?data.questions:[]).slice(0,12)){
        if(!row||!Object.hasOwn(labels,row.state)||typeof row.question!=='string')continue;
        const box=node('div','vp3-phone-managed-finding');box.append(node('strong',null,labels[row.state]),node('p',null,row.question.slice(0,700)));
        if(typeof row.answer==='string'&&row.answer)box.append(node('p',null,row.answer.slice(0,700)));
        const link=safeUrl(row.source_url);if(link){const a=node('a','vp3-phone-report','Review original Q&A item');a.href=link;box.append(a);}host.append(box);
      }
      const transcript=safeUrl(data.transcript_url);if(transcript){const a=node('a','vp3-phone-report','Open source transcript');a.href=transcript;host.append(a);}
      host.append(node('p','vp3-phone-meta','An answer does not establish that a real-world objective is complete. Use the original Transcription item to review or prepare a follow-up.'));
      if(data.continuity?.state==='available'){
        host.append(node('h4',null,'Carried forward for review'));
        for(const q of (Array.isArray(data.continuity.questions)?data.continuity.questions:[]).slice(0,12)){
          if(typeof q.question!=='string')continue;const box=node('div','vp3-phone-managed-finding');box.append(node('p',null,q.question.slice(0,700)));
          const link=safeUrl(q.source_url);if(link){const a=node('a','vp3-phone-report','Review earlier call finding');a.href=link;box.append(a);}host.append(box);
        }
        if(!data.continuity.questions?.length)host.append(node('p','vp3-phone-meta','No earlier, still-open matching question was verified.'));
      }else host.append(node('p','vp3-phone-meta','Earlier-call carry-forward requires the connected recipient’s current memory permission.'));
      card.append(host);return;
    }
    const messages={no_report:'No saved report is confirmed.',queued:'Recording queued for processing.',processing:'Recording is being processed.',failed:'Recording processing needs review.',unavailable:'Saved evidence is unavailable.',consent_unavailable:'Original recording consent could not be verified.',transcription_off:'Transcription was not authorized for this call.',analysis_off:'Automatic analysis was not authorized for this call.',stale:'Transcript or saved analysis changed. Current report evidence is not confirmed.',ready:'Saved AI report · review before using any finding.'};
    host.append(node('p','vp3-phone-meta',messages[coverage]||'Review evidence is unavailable.'));
    const transcript=safeUrl(data.transcript_url);if(transcript){
      const a=node('a','vp3-phone-report','Open source transcript');a.href=transcript;host.append(a);
    }
    if(coverage==='ready'&&typeof data.report?.text==='string'){
      const report=node('p','vp3-phone-managed-report');report.textContent=data.report.text.slice(0,9000);host.append(report);
      const items=Array.isArray(data.followups)?data.followups.slice(0,3):[];
      host.append(node('h4',null,'Open follow-ups'));
      if(!items.length)host.append(node('p','vp3-phone-meta','No open, source-linked follow-ups in the saved review.'));
      for(const row of items){
        const link=safeUrl(row?.source_url);if(!link||!['unreviewed','accepted'].includes(row.review_state))continue;
        const box=node('div','vp3-phone-managed-finding');
        box.append(node('strong',null,row.review_state==='accepted'?'Reviewed · still open':'Unreviewed suggestion'),node('p',null,row.text||''));
        if(row.next_step)box.append(node('p','vp3-phone-meta',row.next_step));
        const a=node('a','vp3-phone-report','Review original finding');a.href=link;box.append(a);host.append(box);
      }
      host.append(node('p','vp3-phone-meta','Open the original Transcription item to approve or create a task. No task or message is sent by this review.'));
    }
    host.append(node('h4',null,'Connected-profile continuity'));
    const continuity=data.continuity;
    if(continuity?.state==='available'){
      host.append(node('p','vp3-phone-meta','Previous managed calls through this connected phone. This does not establish who answered the destination.'));
      for(const previous of (Array.isArray(continuity.calls)?continuity.calls:[]).slice(0,5)){
        host.append(node('p','vp3-phone-meta',[displayTime(previous.created_at),displayState(previous.state),callDuration(previous.duration_seconds)].filter(Boolean).join(' · ')));
      }
      if(!continuity.calls?.length)host.append(node('p','vp3-phone-meta','No earlier verified call in this profile and conversation.'));
    }else host.append(node('p','vp3-phone-meta','Ongoing conversation context requires the connected user’s current memory permission.'));
    card.append(host);
  }

  function callMessageWithLinks(message){
    const paragraph=node('p');
    for(const [index,line] of text(message).split('\n').entries()){
      if(index)paragraph.append(node('br'));
      let url;
      if(/^https?:\/\/[^\s]+$/i.test(line)){
        try{url=new URL(line);}catch{}
      }
      if(url&&!url.username&&!url.password){
        const link=node('a',null,line);
        link.href=url.href;link.target='_blank';link.rel='noopener noreferrer';paragraph.append(link);
      }else paragraph.append(node('span',null,line));
    }
    return paragraph;
  }
  function renderCallResearch(card,info,entry,g){
    if(!entry||entry!==active||entry.phase!=='active'||!window.VP3CallResearch)return;
    const available=()=>current(g)&&active===entry&&entry.phase==='active'&&!stateError&&state?.calls.some(call=>call.public_id===info.public_id&&call.state==='answered');
    if(!available())return;
    const section=node('section','vp3-phone-call-research');
    const research=button('Research during call',event=>{
      if(!event.isTrusted||!available())return;
      if(opened)close();
      const started=window.VP3CallResearch.open({...context,current:available,accept:finding=>{
        if(!available()||typeof finding!=='string'||!finding.trim())return false;
        entry.findings||=[];
        if(!entry.findings.includes(finding))entry.findings.push(finding);
        render();return true;
      }});
      if(!started)say('Finish the current research request before opening call research.');
    });
    section.append(research);
    const shared=state?.companion_cards?.[info.public_id];
    for(const finding of entry.findings||[]){
      section.append(node('strong',null,'Private research finding'),callMessageWithLinks(finding));
      if(shared)appendShareDraftButton(section,info.public_id,shared,finding,'Review finding for phone');
    }
    card.append(section);
  }
  function appendShareDraftButton(section,id,link,message,label){
    const choose=button(label,event=>{
      if(!event.isTrusted||active?.info.public_id!==id||state?.companion_cards?.[id]?.device_id!==link.device_id)return;
      const draft=companionDrafts.get(id);
      if(draft?.busy)return;
      if(draft?.text&&draft.text!==message&&!window.confirm('Replace your current sharing draft?'))return;
      companionDrafts.set(id,{device:link.device_id,text:message,key:'',busy:false,error:''});render();
      const field=Array.from(document.querySelectorAll('[data-phone-focus-key]')).find(el=>el.dataset.phoneFocusKey==='companion-'+id&&el.getClientRects().length);
      field?.focus();
    });
    section.append(choose);
  }
  function renderCallCompanion(card,info,g){
    const id=info.public_id,link=state?.companion_cards?.[id];
    if(!link||!publicId(link.device_id)||Number(info.conversation_id)!==context.conversation_id)return;
    const section=node('section','vp3-phone-companion');
    section.append(node('strong',null,'Shared with '+text(link.name).slice(0,48)));
    for(const item of link.items||[]){
      section.append(callMessageWithLinks(item.message),node('small','vp3-phone-meta',item.state==='acknowledged'?'Acknowledged on phone':'Available on phone'));
    }
    if(info.state==='answered'){
      let draft=companionDrafts.get(id);
      if(!draft||draft.device!==link.device_id){draft={device:link.device_id,text:'',key:'',busy:false,error:''};companionDrafts.set(id,draft);}
      const field=node('textarea');field.dataset.phoneFocusKey='companion-'+id;field.setAttribute('aria-label','Link or note to share');field.placeholder='Link or note to share';field.maxLength=1000;field.value=draft.text;field.disabled=draft.busy;
      const lengthNotice=node('small','vp3-phone-meta');
      lengthNotice.setAttribute('aria-live','polite');
      const byteLength=()=>new TextEncoder().encode(draft.text.trim()).length;
      const send=button('Share to phone',async()=>{
        if(!current(g)||draft.busy||!draft.text.trim()||byteLength()>1000||companionDrafts.get(id)!==draft)return;
        draft.key||=crypto.randomUUID().replace(/-/g,'');draft.busy=true;draft.error='';render();
        try{
          const result=await api('share_call_item',{call_id:id,contact_id:link.contact_id,device_id:draft.device,exchange_id:draft.key,message:draft.text.trim()},'POST',g);
          if(result.shared!==true||result.exchange_id!==draft.key)throw phoneError('Sharing could not be confirmed.');
          if(current(g)&&companionDrafts.get(id)===draft){draft.text='';draft.key='';await refresh();}
        }catch(error){if(current(g))draft.error=error.phonePublicMessage||'Could not share this item.';}
        finally{if(current(g)&&companionDrafts.get(id)===draft){draft.busy=false;render();}}
      });
      const updateShare=()=>{
        const bytes=byteLength();
        send.disabled=draft.busy||bytes===0||bytes>1000;
        lengthNotice.hidden=bytes<=1000;
        lengthNotice.textContent=bytes>1000?'Shorten this draft by '+(bytes-1000)+' bytes to share it.':'';
      };
      field.addEventListener('input',()=>{draft.text=field.value;draft.key='';updateShare();});
      updateShare();section.append(field,lengthNotice,send);
      if(draft.error)section.append(node('p','vp3-phone-processing-error',draft.error));
    }
    if(info.state==='answered'||link.items?.length)card.append(section);
  }

  function callCard(info,entry=null){
    const renderGeneration=generation;
    info={...info,...state?.calls.find(call=>call.public_id===info.public_id)};
    const id=info.public_id,readOnlyLegacy=/^legacy-/.test(id),currentState=localStates.get(id)||info.state,card=node('article','vp3-phone-call');card.dataset.phoneCallId=id;
    const incoming=entry?.incoming===true||info.direction==='inbound',outgoing=entry?.incoming===false||info.direction==='outbound',contact=callerContact(info);
    card.append(node('strong','vp3-phone-call-heading',info.transport_kind==='managed_callback'?(info.managed_mode==='twilio_native'?'Twilio native dial-through':'Twilio managed callback'):info.connected_phone===true?'Connected phone call':info.owner_test===true?'Personal phone test call':incoming?'Incoming phone call':outgoing?'Outgoing phone call':'Phone call'),node('p','vp3-phone-peer-name',text(contact?.name||callPeerName(info)).slice(0,180)));
    if(contact)card.append(node('p','vp3-phone-peer-number',info.peer_e164));
    const prior=info.caller_familiar===true||info.caller_familiar===undefined&&(state?.calls||[]).some(call=>call.public_id!==id&&call.peer_e164===info.peer_e164&&info.peer_e164&&typeof call.created_at==='string'&&typeof info.created_at==='string'&&call.created_at<info.created_at);
    if(contact||prior)card.append(node('p','vp3-phone-peer-context',contact?'Saved contact':'Seen in recent calls'));
    const details=node('dl','vp3-phone-call-details'),addDetail=(label,value)=>{if(value===undefined||value===null||value==='')return;const row=node('div');row.append(node('dt',null,label),node('dd',null,value));details.append(row);};
    const terminal=['ended','completed','voicemail_ready','voicemail','no_answer','no-answer','busy','failed','declined','cancelled','canceled','missed'].includes(info.state);
    addDetail('Status',info.agent_conversation_active?'Routed to Agent':terminal?displayState(info.state):currentState==='answered'?'Answered':entry?.phase==='connected'?'Browser connected':displayState(entry?.phase||currentState));addDetail('Call time',displayTime(info.created_at));
    if(terminal&&Number.isInteger(info.duration_seconds)&&(!readOnlyLegacy||info.duration_seconds>0))addDetail(readOnlyLegacy?'Recording duration':'Call duration',callDuration(info.duration_seconds));
    addDetail('Your line',info.phone_e164);
    const managed=info.transport_kind==='managed_callback',control=info.managed_control;
    if(managed){addDetail('Transport',info.managed_mode==='twilio_native'?'Twilio native dial-through':'Twilio managed callback');if(control?.missed_leg)addDetail('No answer',control.missed_leg==='holder'?'Connected phone':'Destination');addDetail('Connection stage',displayState(control?.dispatch_state));addDetail('Carrier check',control?.read_state==='none'?'':displayState(control?.read_state));addDetail('End request',control?.end_state==='none'?'':displayState(control?.end_state));}
    const line=(state?.numbers||[]).find(number=>Number(number.id)===Number(info.number_id)&&Number(number.agent_id)===Number(info.agent_id)&&number.phone_e164===info.phone_e164);
    if(line?.agent_name)addDetail('Agent',text(line.agent_name).slice(0,180));
    const recording=(state?.voicemails||[]).find(voicemail=>callKey(voicemail.call_id)===id);
    if(info.incoming_choice)addDetail('Incoming call action',({agent:'Send to Agent',voicemail:'Send to voicemail',answer:'Answer'})[info.incoming_choice]);
    if(recording&&safeUrl(recording.audio_url))addDetail('Recording','Available');else if(info.recording_enabled===true)addDetail('Recording','Requested');
    if(info.saved_report){const report=node('details','vp3-phone-call-report');report.append(node('summary',null,'Call summary and follow-ups'),node('p','vp3-phone-meta','Saved Operator report · Review before acting'),node('p','vp3-phone-transcript',info.saved_report));card.append(report);}
    if(recording?.transcript||safeUrl(recording?.transcript_url))addDetail('Transcript','Available');
    if(safeUrl(recording?.report_url))addDetail('Call report','Available');
    card.append(details);renderQuestionPreparation(card,info.question_preparation);renderCallResearch(card,info,entry,renderGeneration);renderCallCompanion(card,info,renderGeneration);if(recording)appendRecording(card,recording,renderGeneration,true);
    const actions=node('div','vp3-phone-actions');
    if(contact&&(incoming||outgoing)){
      const emailButton=button('Send Email',async()=>{
        if(!current(renderGeneration)||emailButton.disabled)return;
        emailButton.disabled=true;
        try{
          const result=await api('phone_contact_detail',{contact_id:contact.id},'GET',renderGeneration);
          if(!current(renderGeneration)||Number(result.contact?.id)!==contact.id)return;
          const address=result.contact.email;
          if(typeof address==='string'&&address.length<=190&&/^[^\s@]+@[^\s@]+$/u.test(address)){
            location.href='mailto:'+encodeURIComponent(address).replace('%40','@');
          }else{
            open(emailButton);
            await openPhoneContact(contact.id);
            if(current(renderGeneration)&&phoneContactDraft?.id===contact.id){
              phoneContactDraft.feedback='Add an email address for this contact, then save.';
              render();
              panel.querySelector('[data-phone-focus-key="contact-detail-email"]')?.focus();
            }
          }
        }catch(error){
          if(current(renderGeneration)){open(emailButton);say(error.phonePublicMessage||'The contact email could not be loaded.');}
        }finally{emailButton.disabled=false;}
      });
      actions.append(emailButton);
    }
    if(entry?.incoming&&pending.get(id)===entry){
      if(incomingReview(entry))actions.append(button('Review caller',()=>showCanvas(entry)));
      const answer=button('Answer',()=>{if(current(renderGeneration))void acceptCall(id);},'vp3-phone-button vp3-phone-primary');
      answer.disabled=callBusy||setupPending>0||Boolean(active)||!positive(context.conversation_id);
      actions.append(answer);
      if(info.incoming_routing_available){
        for(const [destination,label] of [['agent','Send to Agent'],['voicemail','Send to voicemail']]){
          const send=button(label,()=>{if(current(renderGeneration))void routeIncoming(entry,destination);});
          send.disabled=answer.disabled;actions.append(send);
        }
        if(entry.routeError)card.append(node('p','vp3-phone-processing-error',entry.routeError));
      }else{
        actions.append(button('Decline',()=>{if(current(renderGeneration)&&!callBusy)declineCall(id);}));
      }
    }
    if(canvasAvailable(entry))actions.append(button('Open live call',()=>showCanvas(entry),'vp3-phone-button vp3-phone-primary'));
    if(entry&&entry===active){const hangup=button('Hang up',()=>{if(current(renderGeneration)&&entry===active)endActive('Call ended.');},'vp3-phone-button vp3-phone-danger');actions.append(hangup);if(entry.call){const muted=entry.call.isMuted?.()===true;const mute=button(muted?'Unmute':'Mute',()=>{if(current(renderGeneration)&&active===entry){if(!muted&&entry.captionSession?.voiceTurn)takeOverVoice(entry,'AI voice stopped when you muted the call.');else if(!muted&&entry.captionSession?.mode==='both')stopRemoteCaptions(entry,'Both-sided captions stopped when you muted your audio.');entry.call.mute(!muted);render();}});mute.setAttribute('aria-pressed',String(muted));actions.append(mute);}
      const participation=entry.captionSession?.participation;
      if(participation&&participation.snapshot.phase!=='closed'){
        const remove=button('Remove Agent',event=>{if(event.isTrusted&&current(renderGeneration)&&active===entry)participation.stop();},'vp3-phone-button vp3-phone-danger');
        remove.dataset.phoneFocusKey='operator-conversation-quick-remove-'+entry.info.public_id;actions.append(remove);
      }
    }
    if(managed&&!entry&&!terminal){
      if(control?.can_reconcile===true){const check=button('Check carrier status',event=>{if(event.isTrusted&&current(renderGeneration))void runManagedControl('managed_reconcile',id,renderGeneration);});check.disabled=managedControlBusy.has(id);actions.append(check);}
      if(control?.can_end===true){const end=button('End managed call',event=>{if(event.isTrusted&&current(renderGeneration)&&window.confirm('End this managed call and block any pending destination connection?'))void runManagedControl('managed_end',id,renderGeneration);},'vp3-phone-button vp3-phone-danger');end.disabled=managedControlBusy.has(id);actions.append(end);}
      if(control?.end_state==='uncertain'||control?.end_state==='awaiting_identity'||control?.read_state==='destination_unresolved')card.append(node('p','vp3-phone-meta','Carrier outcome is unconfirmed. Check status or hang up directly on the connected phone. Do not retry a call.'));
    }
    const remoteControlled=!entry&&remoteView()&&remoteState().attention?.call_id===id;
    if(remoteControlled)remoteControls(actions,id);
    if(!entry&&!remoteControlled&&!readOnlyLegacy&&!managed&&['ringing','incoming','offered'].includes(currentState))actions.append(button('Open Phone',()=>open()));
    if(!entry&&!managed&&['ended','completed','voicemail_ready','voicemail','no_answer','no-answer','busy','failed','declined','cancelled','canceled','missed'].includes(currentState)){
      const group=state?.calls_to_return?.find(item=>item.public_id===id||info.return_state==='outstanding'&&item.number_id===info.number_id&&item.peer_e164===info.peer_e164);
      if(info.return_state==='dismissed')card.append(node('p','vp3-phone-meta','No callback needed'));
      if(info.return_state==='returned')card.append(node('p','vp3-phone-meta','Call returned · Outbound connection confirmed'));
      if(!info.connected_phone)returnActions(actions,info,group,renderGeneration,incoming&&(Boolean(group)||Number(info.conversation_id)===context.conversation_id&&context.conversation_id>0));
    }
    const draft=contactDrafts.get(id);
    if(!contact&&callKey(id)&&/^\+[1-9]\d{7,14}$/.test(info.peer_e164||'')&&!draft){
      const addContact=button('Add to contacts',()=>{if(!current(renderGeneration)||state?.contact_write_ready===false)return;const focusHost=addContact.closest('.vp3-phone-chat-card')||sections.connections;contactDrafts.set(id,{name:'',saving:false,error:'',generation:renderGeneration});render();const field=[...focusHost.querySelectorAll('[data-phone-focus-key]')].find(input=>input.dataset.phoneFocusKey==='caller-name-'+id);field?.focus({preventScroll:true});});addContact.disabled=state?.contact_write_ready===false;addContact.dataset.phoneAddContact=id;actions.append(addContact);
    }
    if(managed&&info.state==='completed'&&context.ready&&Number(info.conversation_id)===context.conversation_id){
      const review=button('Review conversation',event=>{if(event.isTrusted)void reviewManagedCall(info,renderGeneration);});
      review.disabled=managedReview?.id===id&&managedReview.busy;review.dataset.phoneFocusKey='managed-review-'+id;actions.append(review);
    }
    if(agendaReviewAvailable(info)){
      const review=button('Review call agenda',event=>{if(event.isTrusted)void reviewManagedCall(info,renderGeneration,true);});
      review.disabled=managedReview?.id===id&&managedReview.busy;review.dataset.phoneFocusKey='agenda-review-'+id;actions.append(review);
    }
    if(actions.childNodes.length)card.append(actions);
    if(managed||managedReview?.agenda)appendManagedReview(card,info,renderGeneration);
    renderRemoteCaptions(card,entry);
    if(!contact&&state?.contact_write_ready===false)card.append(node('p','vp3-phone-meta','An administrator needs to update Contacts before this caller can be saved.'));
    if(!contact&&draft?.generation===renderGeneration)appendContactForm(card,info,draft,renderGeneration);
    return card;
  }
  function appendContactForm(card,info,draft,g){
    const id=info.public_id,form=node('form','vp3-phone-contact-form');form.setAttribute('aria-label','Add caller to contacts');
    const nameLabel=node('label','vp3-phone-field','Name'),name=node('input');name.type='text';name.maxLength=120;name.required=true;name.autocomplete='off';name.value=draft.name;name.disabled=draft.saving;name.setAttribute('aria-label','Contact name');name.dataset.phoneFocusKey='caller-name-'+id;
    name.addEventListener('input',()=>{if(current(g)&&contactDrafts.get(id)===draft&&!draft.saving)draft.name=name.value.slice(0,120);});nameLabel.append(name);
    const phoneLabel=node('label','vp3-phone-field','Phone number'),phone=node('input');phone.type='tel';phone.readOnly=true;phone.setAttribute('readonly','');phone.value=info.peer_e164;phone.setAttribute('aria-label','Caller phone number');phoneLabel.append(phone);
    form.append(nameLabel,phoneLabel);
    if(draft.error){const error=node('p','vp3-phone-processing-error',draft.error);error.setAttribute('role','alert');form.append(error);}
    const controls=node('div','vp3-phone-actions'),save=node('button','vp3-phone-button vp3-phone-primary',draft.saving?'Saving…':'Save contact');save.type='submit';save.disabled=draft.saving||state?.contact_write_ready===false;
    const cancel=button('Cancel',()=>{if(current(g)&&contactDrafts.get(id)===draft&&!draft.saving){contactDrafts.delete(id);render();}});cancel.disabled=draft.saving;controls.append(save,cancel);form.append(controls);
    form.addEventListener('submit',async event=>{
      event.preventDefault();if(!current(g)||contactDrafts.get(id)!==draft||draft.saving)return;
      if(state?.contact_write_ready===false){draft.error='An administrator needs to update Contacts before this caller can be saved.';render();return;}
      const value=name.value.trim();draft.name=name.value.slice(0,120);if(!value){draft.error='Enter a contact name.';render();return;}
      draft.saving=true;draft.error='';render();
      try{
        const result=await api('save_caller_contact',{call_id:id,name:value},'POST',g);
        if(!current(g)||contactDrafts.get(id)!==draft)return;
        const contact=result.contact;if(!positive(contact?.id)||typeof contact.name!=='string'||!contact.name.trim()||contact.phone_e164!==info.peer_e164)throw new Error('The saved contact could not be confirmed. Refresh Phone.');
        if(fetching)await fetching;if(!current(g)||contactDrafts.get(id)!==draft)return;
        if(state){state.contacts=[contact,...state.contacts.filter(row=>Number(row.id)!==Number(contact.id)&&row.phone_e164!==contact.phone_e164)];for(const call of [...state.calls,...state.voicemails])if(call.peer_e164===contact.phone_e164){call.contact_id=Number(contact.id);call.contact_name=contact.name;}}
        contactDrafts.delete(id);say('Contact saved.');render();await refresh();
      }catch(error){if(current(g)&&contactDrafts.get(id)===draft)draft.error=error.message;}
      finally{if(current(g)&&contactDrafts.get(id)===draft){draft.saving=false;render();}}
    });card.append(form);
  }
  // Owner settings never enter the normal Chat transcript/model request.
  // A single ephemeral private card is tied to the current Chat generation.
  let ownerSetup=null;
  function clearOwnerSetup(){if(ownerSetup){ownerSetup.element.remove();ownerSetup=null;}}
  function ownerSetupCurrent(card){return ownerSetup===card&&current(card.g)&&card.element.isConnected&&context.ready&&positive(context.conversation_id);}
  function ownerPhoneModel(raw){
    if(!raw||typeof raw.phone_e164!=='string'||(raw.phone_e164!==''&&!/^\+[1-9]\d{7,14}$/.test(raw.phone_e164))
      ||!Number.isSafeInteger(raw.revision)||raw.revision<0||!Number.isSafeInteger(raw.phone_revision)||raw.phone_revision<0
      ||typeof raw.updates_requested!=='boolean'||typeof raw.hello_requested!=='boolean'||raw.execution_enabled!==false)
      throw new Error('Private phone settings could not be confirmed.');
    return raw;
  }
  function renderOwnerSetup(card){
    if(!ownerSetupCurrent(card))return;
    const host=card.host;host.replaceChildren();
    host.append(node('h3',null,'Connect your phone'),node('p','vp3-phone-empty','Private phone settings shared with your Account. No SMS or verification code is required.'));
    const feedback=node('p','vp3-phone-notice',card.feedback||'');feedback.setAttribute('role','status');
    const model=card.model;
    if(!model){host.append(feedback,button('Refresh phone settings',event=>{if(event.isTrusted)void loadOwnerSetup(card);}));return;}
    const form=node('form','vp3-phone-policy'),label=node('label','vp3-phone-field','Your personal phone number'),input=node('input');
    input.type='tel';input.autocomplete='tel';input.maxLength=64;input.value=model.phone_e164;input.setAttribute('aria-label','Your personal phone number');label.append(input);
    const save=node('button','vp3-phone-button','Save number');save.type='submit';save.disabled=card.busy;form.append(label,save);
    const choices=node('div','vp3-phone-policy'),checks={};
    for(const [key,title] of [['updates_requested','Call me with Chat Canvas updates'],['hello_requested','Call just to say hello']]){
      const label=node('label','vp3-phone-check'),check=node('input');check.type='checkbox';check.checked=model[key];check.disabled=card.busy||!model.phone_e164;checks[key]=check;label.append(check,node('span',null,title));choices.append(label);
    }
    const savePrefs=button('Save calling preferences',event=>{
      if(!event.isTrusted||!ownerSetupCurrent(card)||card.busy)return;
      void ownerSetupAction(card,'save_owner_call_preferences',{expected_revision:String(model.revision),updates_requested:checks.updates_requested.checked,hello_requested:checks.hello_requested.checked});
    });savePrefs.disabled=card.busy||!model.phone_e164;choices.append(savePrefs,node('p','vp3-phone-empty','Autonomous calls are not enabled. Set calling hours and limits in Account Settings.'));
    const consentLabel=node('label','vp3-phone-check'),consent=node('input');consent.type='checkbox';consentLabel.append(consent,node('span',null,'This is my phone number. I want one test call (voice charges may apply).'));
    const test=button('Test call',async event=>{
      if(!event.isTrusted||!ownerSetupCurrent(card)||card.busy||!consent.checked||input.value!==model.phone_e164||!model.phone_revision)return;
      if(!canCall()){card.feedback='Select an enabled assigned phone line first.';renderOwnerSetup(card);open(event.currentTarget);return;}
      card.busy=true;card.feedback='Starting browser reachability test…';renderOwnerSetup(card);
      open(card.element);selectTab('connections');
      const started=await placeCall(model.phone_e164,{ownerPhoneRevision:model.phone_revision});
      if(ownerSetupCurrent(card)){card.busy=false;await loadOwnerSetup(card);if(ownerSetupCurrent(card)&&!started&&card.model){card.feedback='Test call did not start. Check the Phone panel for details.';renderOwnerSetup(card);}}
    });
    const updateTest=()=>{test.disabled=card.busy||!model.phone_e164||input.value!==model.phone_e164||!consent.checked||Boolean(active||callBusy||setupPending||pending.size);};
    consent.disabled=card.busy||!model.phone_e164;consent.addEventListener('change',updateTest);input.addEventListener('input',updateTest);updateTest();
    form.addEventListener('submit',event=>{event.preventDefault();if(event.isTrusted&&ownerSetupCurrent(card)&&!card.busy)void ownerSetupAction(card,'save_owner_phone',{phone_e164:input.value,expected_revision:String(model.revision)});});
    host.append(form,choices,consentLabel,test,node('p','vp3-phone-empty','The test uses your assigned line and browser microphone, lasts at most one minute, and does not record or use AI speech.'));
    const last=model.last_test;
    if(last&&publicId(last.call_id)){
      host.append(node('p',null,last.received===true?'You confirmed receiving the test call.':'Last test: '+displayState(last.state)));
      if(last.can_confirm===true&&!last.received){
        const received=button('I received it',event=>{if(event.isTrusted&&ownerSetupCurrent(card)&&!card.busy)void ownerSetupAction(card,'confirm_owner_test',{call_id:last.call_id,phone_revision:model.phone_revision,received:true});});
        received.disabled=card.busy;host.append(received);
      }
    }
    const reload=button('Refresh test status',event=>{if(event.isTrusted&&!card.busy)void loadOwnerSetup(card);});reload.disabled=card.busy;host.append(reload,feedback);
  }
  async function loadOwnerSetup(card){
    if(!ownerSetupCurrent(card)||card.busy)return;
    card.busy=true;try{const result=await api('owner_phone_settings',{},'GET',card.g);if(ownerSetupCurrent(card)){card.model=ownerPhoneModel(result.owner_phone);card.feedback='';}}
    catch(error){if(ownerSetupCurrent(card)){card.model=null;card.feedback=error.message;}}
    finally{if(ownerSetupCurrent(card)){card.busy=false;renderOwnerSetup(card);}}
  }
  async function ownerSetupAction(card,action,values){
    if(!ownerSetupCurrent(card)||card.busy)return;
    card.busy=true;renderOwnerSetup(card);
    try{
      const result=await api(action,values,'POST',card.g);
      if(ownerSetupCurrent(card)){card.model=ownerPhoneModel(result.owner_phone);card.feedback=action==='confirm_owner_test'?'Test receipt saved.':'Private phone settings saved.';}
    }catch(error){if(ownerSetupCurrent(card))card.feedback=error.message;}
    finally{if(ownerSetupCurrent(card)){card.busy=false;renderOwnerSetup(card);}}
  }
  async function openOwnerSetup(){
    if(!authorized||disposed||!context.ready)return false;
    const scope=await ensureContext(),thread=document.getElementById('chatThread');
    if(!scope||!thread||!current(scope.generation)||!context.ready)return false;
    clearOwnerSetup();
    const element=node('article','message assistant vp3-phone-message'),avatar=node('div','message-avatar','A'),body=node('div','message-body'),host=node('div','vp3-phone-chat-card');
    body.append(node('div','message-role','Agent'),host);element.append(avatar,body);element.dataset.ownerPhoneSetup='1';thread.append(element);
    const card={element,host,g:generation,model:null,busy:false,feedback:'Loading private phone settings…'};ownerSetup=card;
    renderOwnerSetup(card);await loadOwnerSetup(card);if(ownerSetupCurrent(card))element.scrollIntoView?.({block:'nearest'});
    return true;
  }

  function renderCards(){
    for(const item of [...cards]){
      if(!item.element.isConnected){cards.delete(item);continue;}
      const focused=document.activeElement,focusKey=item.host.contains(focused)?focused?.dataset?.phoneFocusKey:'',selection=focusKey&&'selectionStart' in focused?[focused.selectionStart,focused.selectionEnd]:null;
      if(!authorized){item.host.replaceChildren(node('p',null,'Phone access is unavailable.'));continue;}
      if(item.generation!==generation){item.host.replaceChildren(button('Open current Phone workspace',()=>open()));continue;}
      if(item.kind==='scheduled_outcome'){
        const action=button('View scheduled call result',async()=>{
          const g=item.generation;
          if(!current(g)||item.conversationId!==Number(context.conversation_id))return;
          open();
          if(!state)await refresh();
          if(!current(g)||!opened||phoneContactDraft?.dirty||phoneContactDraft?.schedule||phoneContactDraft?.editingAgenda)return;
          await openPhoneContact(item.contactId);
          if(!current(g)||!opened||phoneContactDraft?.id!==item.contactId)return;
          const receipt=panel.querySelector('[data-schedule-receipt="'+item.callId+'"]');
          if(receipt){const history=receipt.closest('details');if(history)history.open=true;receipt.scrollIntoView?.({block:'nearest'});}
          else if(phoneContactDraft.model&&!phoneContactDraft.feedback){phoneContactDraft.feedback='This result is outside the recent history shown here. The original outcome is saved in Chat.';render();}
        });
        replacePhoneContent(item.host,action);continue;
      }
      if(item.kind==='voicemail'){const voicemail=state?.voicemails.find(row=>voicemailKey(row.id)===item.voicemailId);replacePhoneContent(item.host,voicemail?voicemailCard(voicemail):button('Open voicemail',()=>{open();selectTab('voicemail');}));}
      else{const pendingCall=pending.get(item.callId),entry=active?.info.public_id===item.callId?active:pendingCall,call=entry?.info||state?.calls.find(row=>row.public_id===item.callId);replacePhoneContent(item.host,call?callCard(call,entry):button('Open call history',()=>{open();selectTab('calls');}));}
      if(focusKey){const replacement=[...item.host.querySelectorAll('[data-phone-focus-key]')].find(field=>field.dataset.phoneFocusKey===focusKey);if(replacement&&!replacement.disabled){replacement.focus({preventScroll:true});if(selection)try{replacement.setSelectionRange(...selection);}catch(_){}}}
    }
  }
  function removeAnnouncements(callId=null){
    for(const announcement of document.querySelectorAll('[data-phone-announcement]')){
      if(callId&&announcement.dataset.phoneAnnouncement!==callId)continue;
      for(const item of [...cards])if(item.element===announcement||announcement.contains(item.element)){item.host.remove();cards.delete(item);}
      announcement.remove();
    }
  }
  function bindMessage(element,payload){
    if(!authorized||disposed||!element?.append||!payload||!['call','voicemail','scheduled_outcome'].includes(payload.kind))return;
    const scheduled=payload.kind==='scheduled_outcome';
    if(scheduled&&(!/^scheduled:[1-9][0-9]{0,14}:[1-9][0-9]{0,14}$/.test(payload.call_id)||!positive(payload.contact_id)||!positive(payload.conversation_id)||Number(payload.conversation_id)!==Number(context.conversation_id)))return;
    const callId=scheduled?payload.call_id:callKey(payload.call_id),voicemailId=voicemailKey(payload.voicemail_id);
    if(payload.kind==='call'&&!callId||payload.kind==='voicemail'&&!voicemailId)return;
    if(callId&&!element.closest('[data-phone-announcement]'))removeAnnouncements(callId);
    let item=[...cards].find(row=>row.element===element);if(item){if(item.callId===callId&&item.voicemailId===voicemailId&&item.generation===generation)return;item.host.remove();cards.delete(item);}
    const host=node('div','vp3-phone-chat-card');host.dataset.phoneWorkspaceCard='1';
    // A canonical Chat message is an avatar/content grid. A third direct child
    // falls into the narrow avatar column, so cards belong inside its body.
    const messageBody=element.querySelector?.('.message-body');(messageBody||element).append(host);element.classList?.add('vp3-phone-message');
    item={element,host,kind:payload.kind,callId,voicemailId,contactId:Number(payload.contact_id),conversationId:Number(payload.conversation_id),generation};cards.add(item);
    if(cards.size>100){const first=cards.values().next().value;first.host.remove();cards.delete(first);}
    renderCards();if(!state||(item.kind==='voicemail'&&!state.voicemails.some(row=>row.id===item.voicemailId))||(item.kind==='call'&&!state.calls.some(row=>row.public_id===item.callId)))void refresh();
  }
  function announceIncoming(entry){
    const thread=document.getElementById('chatThread');
    // Keep account-wide ringing controls available without injecting a call into another Chat.
    const cfg=window.STONEFELLOW_CHAT;
    const feed=cfg?.mainFeedDestination;
    if(cfg && Object.hasOwn(cfg,'mainFeedDestination') &&
      (!feed || feed.conversation_id!==context.conversation_id || feed.agent_id!==context.agent_id))return;
    if(thread&&positive(context.conversation_id)){
    let card=thread.querySelector('[data-phone-announcement="'+entry.info.public_id+'"]');
    if(!card){card=node('div','vp3-phone-announcement');card.dataset.phoneAnnouncement=entry.info.public_id;card.setAttribute('role','status');thread.append(card);}
    bindMessage(card,{kind:'call',call_id:entry.info.public_id});
    }
    window.dispatchEvent(new CustomEvent('vp3:phone-workspace-event',{detail:{kind:'incoming',call_id:entry.info.public_id,conversation_id:context.conversation_id,agent_id:context.agent_id}}));
  }
  function trustedSdkUrl(){
    const expected=new URL('assets/twilio-voice-2.18.5.min.js',new URL(config.urlbase||'/',location.origin));
    const url=new URL(config.sdk_url||expected.href,location.href);
    if(url.origin!==location.origin||url.href!==expected.href||url.username||url.password)throw new Error('The phone audio client is unavailable.');return url.href;
  }
  async function loadSdk(){
    if(window.Twilio?.Device)return window.Twilio;
    if(sdkPromise)return sdkPromise;
    const url=trustedSdkUrl();sdkPromise=new Promise((resolve,reject)=>{const script=node('script');script.src=url;script.crossOrigin='anonymous';if(config.sdk_integrity){script.integrity=config.sdk_integrity;script.referrerPolicy='no-referrer';}const timer=setTimeout(()=>{script.remove();reject(new Error('The phone audio client did not load.'));},15000);script.onload=()=>{clearTimeout(timer);window.Twilio?.Device?resolve(window.Twilio):reject(new Error('The phone audio client is unavailable.'));};script.onerror=()=>{clearTimeout(timer);script.remove();reject(new Error('The phone audio client did not load.'));};document.head.append(script);}).catch(error=>{sdkPromise=null;throw error;});return sdkPromise;
  }
  function expiry(value){const numeric=Number(value);return Number.isFinite(numeric)&&numeric>0?(numeric<1e12?numeric*1000:numeric):Date.parse(value);}
  async function credentials(numberId,g){const result=await api('token',{number_id:numberId},'POST',g);if(typeof result.token!=='string'||result.token.length<20||result.token.length>32768||typeof result.identity!=='string'||!result.identity||result.identity.length>150||!Number.isFinite(expiry(result.expires_at))||expiry(result.expires_at)<=Date.now()+1000)throw new Error('Phone authorization was not confirmed.');return result;}
  async function enableDevice(){
    if(remoteView())throw new Error('Browser calls are handled in another VP3 tab or calling window.');
    const preparedScope=await ensureContext();if(!preparedScope||preparedScope.generation!==generation)return null;
    if(deviceSession)return deviceSession.ready||Promise.resolve(deviceSession);
    if(!canCall()){say('Select a ready phone number and open a Chat conversation first.');return Promise.resolve(null);}
    if(voiceArm?.pending)throw new Error('Finish preparing Agent voice first.');
    const mixer=voiceArm&&voiceArm.generation===generation&&state?.operator_live?.voice_available===true?voiceArm.mixer:null;
    if(voiceArm&&!mixer)voiceArm.mixer.close();voiceArm=null;
    const session={generation,identity:'',numberId:Number(selectedNumber().id),device:null,phase:'connecting',closed:false,refreshing:false,voiceMixer:mixer};deviceSession=session;say('Connecting this browser for calls…');render();
    session.ready=(async()=>{try{
      if(continuity){
        const available=await continuity.ready;if(!sessionCurrent(session))return null;
        if(!available)throw new Error('Browser calling could not initialize. Reload VP3 and try again.');
        const claimed=await continuity.acquire();
        if(!sessionCurrent(session)){if(claimed)continuity.release();return null;}
        if(!claimed)throw new Error('Browser calls are already handled in another VP3 tab or calling window.');
      }
      const [sdk,auth]=await Promise.all([loadSdk(),credentials(session.numberId,session.generation)]);if(!sessionCurrent(session))return null;
      session.identity=auth.identity;const device=new sdk.Device(auth.token,{logLevel:4,allowIncomingWhileBusy:false,tokenRefreshMs:30000,closeProtection:true});session.device=device;
      if(session.voiceMixer){if(typeof device.audio?.addProcessor!=='function')throw new Error('The pinned phone SDK does not support Agent voice preparation.');await device.audio.addProcessor(session.voiceMixer,false);if(!sessionCurrent(session)){session.voiceMixer.close();try{device.destroy();}catch(_){}return null;}}
      device.on('registered',()=>{if(sessionCurrent(session)){session.phase='registered';say('Ready for incoming calls.');render();}});
      device.on('unregistered',()=>{if(sessionCurrent(session)){if(state?.browser_calling?.available===true){autoRegisterAfter=Date.now()+10000;stopDevice('Browser calls disconnected. Reconnecting automatically…');}else{session.phase='unregistered';say('Browser calls are disconnected. Turn them off and enable them again.');render();}}});
      device.on('incoming',call=>{if(sessionCurrent(session))incomingCall(session,call);else stopCall(call,true);});
      device.on('tokenWillExpire',()=>void refreshToken(session));
      device.on('error',()=>{if(sessionCurrent(session))stopDevice(state?.browser_calling?.available===true?'Phone connection interrupted. Reconnecting automatically…':'Phone connection needs attention. Enable calls to reconnect.');});
      await device.register();if(!sessionCurrent(session)){try{device.destroy();}catch(_){}return null;}session.phase='registered';say('Ready for incoming calls.');render();return session;
    }catch(error){if(sessionCurrent(session)){stopDevice(error.name==='AbortError'?'Phone context changed.':error.message);throw error;}return null;}})();return session.ready;
  }
  async function refreshToken(session){
    if(!sessionCurrent(session)||session.refreshing)return;session.refreshing=true;
    try{const auth=await credentials(session.numberId,session.generation);if(sessionCurrent(session)){if(auth.identity!==session.identity)throw new Error('Phone identity changed.');session.device.updateToken(auth.token);}}catch(error){if(sessionCurrent(session))stopDevice(state?.browser_calling?.available===true?'Refreshing phone authorization automatically…':'Phone authorization expired. Enable calls again.');}finally{session.refreshing=false;}
  }
  function stopCall(call,reject=false){
    if(!call)return;try{const stream=call.getLocalStream?.();for(const track of stream?.getTracks?.()||[])track.stop();}catch(_){}
    try{reject?call.reject():call.disconnect();}catch(_){}
  }
  function cancelPrepared(entry){
    if(entry?.cancelPromise)return entry.cancelPromise;
    if(!entry?.prepared||entry.cancelSent||!publicId(entry.info?.public_id)||!entry.scope)return Promise.resolve();entry.cancelSent=true;
    const controller=new AbortController(),timer=setTimeout(()=>controller.abort(),8000);
    entry.cancelPromise=fetch(endpoint.href,{method:'POST',credentials:'same-origin',cache:'no-store',keepalive:true,signal:controller.signal,headers:{Accept:'application/json','Content-Type':'application/json'},body:JSON.stringify({action:'cancel_prepared',csrf_token:config.csrf,call_id:entry.info.public_id,conversation_id:entry.scope.conversation_id,agent_id:entry.scope.agent_id})}).catch(()=>{}).finally(()=>clearTimeout(timer));
    return entry.cancelPromise;
  }
  function releaseEntry(entry){if(!entry)return;
    if(entry===canvasEntry)hideCanvas();
    entry.coaching=null;
    if(entry.notesPanel){entry.notesPanel.querySelector('textarea').value='';entry.notesPanel.replaceChildren();entry.notesPanel=null;}
    stopRemoteCaptions(entry,'Call ended.');if(entry.prepared&&entry.phase!=='active')cancelPrepared(entry);stopCall(entry.call,entry.incoming&&entry.phase==='ringing');entry.ticket?.release();entry.ticket=null;}
  function stopDevice(message='Browser calls are off.'){
    callEpoch++;preparingTicket?.release();preparingTicket=null;if(voiceArm){voiceArm.mixer.close();voiceArm=null;}const session=deviceSession;deviceSession=null;if(session)session.closed=true;
    const owned=active,ringing=[...pending.values()];active=null;pending.clear();releaseEntry(owned);for(const entry of ringing)releaseEntry(entry);callBusy=false;
    if(session?.device){try{session.device.disconnectAll();}catch(_){}try{session.device.destroy();}catch(_){}}
    session?.voiceMixer?.close();
    continuity?.release?.();callbarKeypad=false;
    say(message);render();signalCallState();
  }
  function captureTicket(){
    const lease=window.StonefellowVoiceLeaseV122;if(!lease?.acquireCapture)throw new Error('Microphone ownership is unavailable.');
    const ticket=lease.acquireCapture('phone-workspace');if(!ticket)throw new Error('Another browser surface is using the microphone. Stop it there before calling.');return ticket;
  }
  function signalCallState(){window.dispatchEvent(new CustomEvent('vp3:phone-call-state',{detail:{busy:Boolean(active||callBusy||setupPending),source:'phone-workspace-v1'}}));}
  function ownStream(entry){const stream=entry.call?.getLocalStream?.();if(stream)entry.ticket?.ownStream(stream);const original=entry.session?.voiceMixer?.originalStream;if(original&&original!==stream)entry.ticket?.ownStream(original);}
  function bindCall(entry){
    const call=entry.call;
    const matches=()=>active===entry&&sessionCurrent(entry.session)&&(!entry.ticket||entry.ticket.isCurrent());
    const accepted=()=>{if(!matches()){stopCall(call);return;}entry.connectedAt??=Date.now();entry.phase='active';entry.prepared=false;recordThisCall=false;ownStream(entry);localStates.set(entry.info.public_id,'active');say('Call connected.');render();signalCallState();void refresh();};
    call.on('accept',accepted);
    call.on('ringing',()=>{if(matches()){entry.phase='ringing';render();}});
    call.on('mute',muted=>{
      if(!muted||!matches())return;
      if(entry.captionSession?.voiceTurn)takeOverVoice(entry,'AI voice stopped when the call was muted.');
      else if(entry.captionSession?.mode==='both'){
        stopRemoteCaptions(entry,'Both-sided captions stopped when you muted your audio.');
        render();
      }
    });
    for(const event of ['disconnect','cancel','reject','error'])call.on(event,()=>{if(active===entry){if(event==='disconnect'&&entry.phase==='active'){endActive('Call ended.');return;}localStates.set(entry.info.public_id,event==='error'?'failed':'ended');active=null;releaseEntry(entry);callBusy=false;say(event==='error'?'The call ended with a connection problem.':'Call ended.');render();signalCallState();void refresh();}else if(!sessionCurrent(entry.session))stopCall(call);});
    if(call.status?.()==='open')accepted();
  }
  async function placeCall(rawNumber,options={}){
    const ownerTest=Number.isSafeInteger(options.ownerPhoneRevision)&&options.ownerPhoneRevision>0;
    const paired=options.connected||null;
    if(paired&&paired!==connectedDraft)return false;
    const destination=String(rawNumber||'').trim();if(!paired&&!/^\+[1-9]\d{7,14}$/.test(destination)){say('Enter a phone number in international format, starting with +.');return;}
    if(remoteView()){
      const payload={scope:{agent_id:context.agent_id,conversation_id:context.conversation_id},kind:paired?'connected':ownerTest?'owner_test':'dial',to_number:destination,
        record:options.record===true,owner_phone_revision:ownerTest?options.ownerPhoneRevision:0,connected:paired?{...paired,confirmed:false}:null};
      if(options.placeName)payload.place_name=options.placeName;
      if(options.callbackLine)payload.callback_line=options.callbackLine;
      const ok=continuity.review(payload);say(ok?(remoteState().location==='page'?'Review this call in the tab handling browser calls.':'Review this call in the Phone window.'):'Open the Phone window before calling.');return false;
    }
    if(active||callBusy||setupPending||pending.size){say('Finish the current call before starting another.');return;}
    if(!canCall()){say('Select a ready phone connection and open a Chat conversation first.');open();return;}
    const preparedScope=await ensureContext();if(!preparedScope||active||callBusy||setupPending||pending.size||preparedScope.generation!==generation)return;
    const g=generation,operation=++callEpoch;clearAudio();callBusy=true;signalCallState();let entry=null,ticket=null,setupOwned=false,receipt=null;
    try{
      ticket=captureTicket();preparingTicket=ticket;const session=await enableDevice();if(!current(g)||operation!==callEpoch||!sessionCurrent(session)){ticket.release();return;}
      if(options.callbackLine&&session.numberId!==options.callbackLine)throw phoneError('Select the original phone line before calling back.');
      const callScope={conversation_id:context.conversation_id,agent_id:context.agent_id};setupPending++;setupOwned=true;
      const prepared=await api(paired?'prepare_connected_call':ownerTest?'prepare_owner_test':'prepare_call',paired?{number_id:session.numberId,device_id:paired.device_id,profile_id:paired.profile_id,profile_revision:paired.profile_revision,phone_revision:paired.phone_revision,confirmed:true}:ownerTest?{number_id:session.numberId,phone_revision:options.ownerPhoneRevision,confirmed:true}:{number_id:session.numberId,to_number:destination,recording_enabled:Boolean(options.record===true&&enabled(selectedNumber()?.recording_enabled)&&state.recording_readiness?.ready!==false)},'POST',g);
      receipt=publicId(prepared.call?.public_id)?{info:prepared.call,scope:callScope,prepared:true}:null;
      if(!current(g)||operation!==callEpoch||!sessionCurrent(session)){cancelPrepared(receipt);ticket.release();return;}
      if(!publicId(prepared.call?.public_id)||typeof prepared.connect_params?.call_intent!=='string'||prepared.connect_params.call_intent.length<16||prepared.connect_params.call_intent.length>512)throw new Error('The call destination was not confirmed.');
      entry=Object.assign(receipt,{session,generation:g,call:null,ticket,phase:'connecting',incoming:false});active=entry;if(preparingTicket===ticket)preparingTicket=null;ticket=null;render();
      const call=await session.device.connect({params:{call_intent:prepared.connect_params.call_intent}});
      if(!current(g)||operation!==callEpoch||!sessionCurrent(session)||active!==entry){stopCall(call);releaseEntry(entry);return;}
      entry.call=call;bindCall(entry);ownStream(entry);callBusy=false;render();
      if(ownerTest||paired)window.dispatchEvent(new CustomEvent('vp3:phone-workspace-event',{detail:{kind:'outgoing',call_id:entry.info.public_id,conversation_id:callScope.conversation_id,agent_id:callScope.agent_id}}));
      return true;
    }catch(error){cancelPrepared(receipt);ticket?.release();if(preparingTicket===ticket)preparingTicket=null;if(current(g)&&operation===callEpoch){if(entry&&active===entry){active=null;releaseEntry(entry);}say(error.name==='NotAllowedError'?'Microphone access was not allowed.':error.message,true);render();}}
    finally{if(receipt?.cancelPromise)await receipt.cancelPromise;if(setupOwned)setupPending=Math.max(0,setupPending-1);if(preparingTicket===ticket)preparingTicket=null;if(current(g)&&operation===callEpoch)callBusy=false;if(current(g)){signalCallState();render();}}
  }
  function incomingCall(session,call){
    const id=call.customParameters?.get?.('phone_call_id');if(!publicId(id)||active||callBusy||setupPending||pending.size||greetingCapture){stopCall(call,true);return;}
    const record=state?.calls.find(item=>item.public_id===id),entry={session,generation,info:record||{public_id:id,peer_e164:text(call.parameters?.From).slice(0,32),state:'ringing'},call,ticket:null,phase:'ringing',incoming:true};pending.set(id,entry);
    for(const event of ['cancel','reject','disconnect','error'])call.on(event,()=>{if(pending.get(id)===entry){pending.delete(id);localStates.set(id,event==='error'?'failed':'ended');render();void refresh();}});
    say('Incoming phone call from '+(callerContact(entry.info)?.name||peerName(entry.info.peer_e164)));render();announceIncoming(entry);void refresh();
  }
  async function acceptCall(id){
    const entry=pending.get(id);if(!entry||active||callBusy||setupPending||!sessionCurrent(entry.session)||!positive(context.conversation_id))return;
    const g=generation,operation=++callEpoch;clearAudio();callBusy=true;signalCallState();render();let ticket=null;
    try{
      ticket=captureTicket();preparingTicket=ticket;const result=await api('bind_call',{call_id:id},'POST',g);
      if(!current(g)||operation!==callEpoch||pending.get(id)!==entry||!sessionCurrent(entry.session)){ticket.release();return;}
      if(result.call?.public_id!==id||Number(result.call.conversation_id)!==context.conversation_id||context.agent_id>0&&Number(result.call.agent_id)!==context.agent_id)throw new Error('Incoming call ownership was not confirmed.');
      pending.delete(id);entry.info=result.call;entry.ticket=ticket;if(preparingTicket===ticket)preparingTicket=null;ticket=null;entry.phase='connecting';active=entry;bindCall(entry);say('Connecting phone audio…');entry.call.accept({rtcConstraints:{audio:{echoCancellation:true,noiseSuppression:true,autoGainControl:true}}});ownStream(entry);render();
    }catch(error){ticket?.release();if(preparingTicket===ticket)preparingTicket=null;if(current(g)&&operation===callEpoch){if(active===entry){active=null;releaseEntry(entry);}say(error.name==='NotAllowedError'?'Microphone access was not allowed.':error.message);}}
    finally{if(current(g)&&operation===callEpoch){callBusy=false;signalCallState();render();}}
  }
  async function routeIncoming(entry,destination){
    const id=entry.info.public_id,g=generation;
    if(pending.get(id)!==entry||callBusy||!sessionCurrent(entry.session))return;
    callBusy=true;entry.routeError='';render();
    try{
      const result=await api('route_incoming',{call_id:id,destination},'POST',g);
      if(!current(g)||pending.get(id)!==entry||!sessionCurrent(entry.session))return;
      if(result.call_id!==id||result.destination!==destination)throw phoneError('Phone routing could not be confirmed.');
      pending.delete(id);
      releaseEntry(entry);
      localStates.set(id,destination==='agent'?'Agent handoff requested':'Voicemail requested');
      void refresh();
    }catch(error){
      if(current(g)&&pending.get(id)===entry)entry.routeError=error.phonePublicMessage||'Could not change the incoming call route.';
    }finally{if(current(g)){callBusy=false;render();}}
  }
  function declineCall(id){const entry=pending.get(id);if(!entry)return;pending.delete(id);releaseEntry(entry);localStates.set(id,'declined');say('Call declined.');render();void refresh();}
  function endActive(message){
    const entry=active;if(!entry)return;
    const call=entry===canvasEntry&&canvasAvailable(entry)&&reviewAllowed()&&(state.calls.find(item=>item.public_id===entry.info.public_id)
      ||{...entry.info,number_id:entry.session.numberId,agent_id:entry.info.agent_id||context.agent_id});
    const reviewable=reviewCall(call)&&call.peer_e164===entry.info.peer_e164&&Number(call.number_id)===entry.session.numberId;
    const notes=reviewable&&entry.notesPanel?.querySelector('input[type=checkbox]')?.checked?entry.notesPanel.querySelector('textarea').value:'';
    const coaching=reviewable?coachHandoff(entry):null;
    active=null;localStates.set(entry.info.public_id,'ended');releaseEntry(entry);callBusy=false;say(message);render();signalCallState();
    if(reviewable)void openReview(call,null,notes,coaching);
    void refresh();
  }
  function clearAudio(){for(const audio of [...audioNodes]){audio.pause();audio.removeAttribute('src');audio.load();if(!audio.isConnected)audioNodes.delete(audio);}}

  function revoke(global=false){
    clearPlaceDialer();
    if(remoteView()&&!global){
      viewScopeUnavailable=true;generation++;for(const request of requests)request.abort();requests.clear();fetching=null;state=null;initialState=false;clearGreeting();clearAudio();
      for(const section of Object.values(sections))section.replaceChildren();renderCards();render();return;
    }
    if(!authorized)return;voicemailDraft=null;voicemailBusy=false;voicemailActions.clear();companionDrafts.clear();connectedDraft=null;clearOwnerSetup();authorized=false;generation++;stateError='';autoCallDraft=null;calendarDraft=null;admissionDraft=null;phoneContactDraft=null;contactDrafts.clear();for(const request of requests)request.abort();requests.clear();fetching=null;clearAudio();removeAnnouncements();stopDevice('Phone access is unavailable.');state=null;close();
    for(const item of document.querySelectorAll('[data-phone-workspace-toggle]'))item.hidden=true;
    for(const section of Object.values(sections))section.replaceChildren();renderCards();
    continuity?.revoke();
  }
  function contextChanged(next={}){
    const normalized={conversation_id:principal(next.conversation_id),agent_id:principal(next.agent_id),ready:next.ready!==false};
    if(normalized.conversation_id===context.conversation_id&&normalized.agent_id===context.agent_id&&normalized.ready===context.ready){deferredContext=null;return;}
    if(windowOwner&&(active||pending.size||callBusy||setupPending)||continuity?.isOwner?.()&&(active||pending.size)){deferredContext=normalized;renderCallBar();if(canvasEntry)renderCanvas();return false;}
    deferredContext=null;
    waitingForChat=null;contextLookup=null;
    windowReview=null;viewScopeUnavailable=false;clearPlaceDialer();
    clearGreeting();voicemailDraft=null;voicemailBusy=false;voicemailActions.clear();companionDrafts.clear();clearManagedReview();connectedDraft=null;clearOwnerSetup();generation++;requestSequence++;autoRegisterAfter=0;stateError='';for(const request of requests)request.abort();requests.clear();fetching=null;clearAudio();removeAnnouncements();stopDevice('Phone context changed.');state=null;context=normalized;dialDraft='';recordThisCall=false;contactQuery='';initialState=true;localStates.clear();policyDrafts.clear();contactDrafts.clear();autoCallDraft=null;calendarDraft=null;admissionDraft=null;phoneContactDraft=null;render();void refresh();
  }
  function dispose(){if(disposed)return;deferredContext=null;voicemailDraft=null;voicemailBusy=false;voicemailActions.clear();companionDrafts.clear();connectedDraft=null;clearOwnerSetup();generation++;stateError='';autoCallDraft=null;calendarDraft=null;admissionDraft=null;phoneContactDraft=null;contactDrafts.clear();for(const request of requests)request.abort();requests.clear();removeAnnouncements();stopDevice('Phone is closed.');clearAudio();disposed=true;clearInterval(pollTimer);close();state=null;for(const section of Object.values(sections))section.replaceChildren();renderCards();}
  document.addEventListener('click',event=>{const trigger=event.target.closest?.('[data-phone-workspace-toggle]');if(trigger){event.preventDefault();opened?close():open(trigger);}});
  backdrop.addEventListener('click',close);closeButton.addEventListener('click',close);
  document.addEventListener('keydown',event=>{
    if(event.key==='Escape'&&active?.captionSession?.participation&&active.captionSession.participation.snapshot.phase!=='closed'){
      event.preventDefault();active.captionSession.participation.stop();render();return;
    }
    if(event.key==='Escape'&&active?.captionSession?.voiceTurn){event.preventDefault();takeOverVoice(active);return;}
    if(!opened)return;if(event.key==='Escape'){event.preventDefault();if(review){clearReview();render();panel.focus();}else if(canvasEntry){hideCanvas();render();canvasLink.focus();}else close();return;}
    if(event.key!=='Tab')return;const focusable=[...panel.querySelectorAll('button:not([disabled]),input:not([disabled]),textarea:not([disabled]),select:not([disabled]),a[href],audio[controls],[tabindex="0"]')].filter(item=>!item.closest('[hidden]'));
    if(!focusable.length){event.preventDefault();panel.focus();return;}const first=focusable[0],last=focusable[focusable.length-1];if(event.shiftKey&&(document.activeElement===first||document.activeElement===panel)){event.preventDefault();last.focus();}else if(!event.shiftKey&&document.activeElement===last){event.preventDefault();first.focus();}
  });
  tabs.addEventListener('keydown',event=>{const list=Object.values(tabButtons),index=list.indexOf(event.target);if(index<0||!['ArrowRight','ArrowLeft','Home','End'].includes(event.key))return;event.preventDefault();selectTab(Object.keys(tabNames)[event.key==='Home'?0:event.key==='End'?list.length-1:(index+(event.key==='ArrowRight'?1:-1)+list.length)%list.length],true);});
  window.addEventListener('stonefellow:chat-context-changing',()=>contextChanged({...context,ready:false}));
  window.addEventListener('vp3:participant-selection-changed',()=>{
    hideCanvas();if(active?.notesPanel){active.notesPanel.querySelector('textarea').value='';active.notesPanel=null;}
    requestSequence++;for(const request of requests)request.abort();fetching=null;
    clearAudio();clearPlaceDialer();phoneContactDraft=null;state=null;render();
    const scope=window.STONEFELLOW_CHAT_CONTINUITY?.phoneCameraScope?.();contextChanged(scope?{conversation_id:scope.conversation,agent_id:scope.agent,ready:true}:{...context,ready:false});if(context.ready)void refresh();});
  document.addEventListener('visibilitychange',()=>{if(document.hidden){clearManagedReview();if(!windowOwner&&active?.captionSession)stopRemoteCaptions(active,'Live captions stopped when Chat left the foreground.');render();}});
  window.addEventListener('pagehide',dispose,{once:true});window.addEventListener('stonefellow:session-expired',revoke);window.addEventListener('stonefellow:logout',dispose);
  window.addEventListener('beforeunload',event=>{if(!disposed&&!remoteView()&&(active||pending.size||callBusy||setupPending)){event.preventDefault();event.returnValue='';}});
  window.addEventListener('stonefellow:voice-lease-lost',()=>{if(greetingCapture){clearGreeting();say('Microphone ownership changed. Greeting recording stopped.');render();}if(active||callBusy)stopDevice('Microphone ownership changed. Phone audio has stopped.');});
  async function saveBrowserCalling(enabled){
    if(callingSettingBusy||state?.browser_calling?.available!==true)return;
    callingSettingBusy=true;const g=generation;
    try{
      const result=await api('set_browser_calling',{enabled,revision:state.browser_calling.revision},'POST',g);if(!current(g))return;
      const value=result.browser_calling;if(value?.owner_user_id!==Number(config.owner_id)||value.enabled!==enabled||!Number.isSafeInteger(value.revision))throw Error('Browser calling could not be confirmed. Refresh Phone.');
      const detail={owner_id:Number(config.owner_id),enabled:value.enabled,revision:value.revision};
      try{localStorage.setItem('vp3:browser-calling-sync:'+config.owner_id,JSON.stringify({...detail,at:Date.now()}));}catch{}
      window.dispatchEvent(new CustomEvent('vp3:browser-calling-changed',{detail}));
    }catch(error){if(current(g))say(error.phonePublicMessage||error.message||'Browser calling could not be saved.');}
    finally{callingSettingBusy=false;render();}
  }
  function callingChanged(detail){
    if(Number(detail?.owner_id)!==Number(config.owner_id)||typeof detail.enabled!=='boolean'||!Number.isSafeInteger(detail.revision)||detail.revision<callingRevisionFloor)return;
    callingRevisionFloor=Math.max(callingRevisionFloor,detail.revision);autoRegisterAfter=0;waitingForChat=null;
    if(!detail.enabled)stopDevice('Browser calls are off.');
    void refresh().then(()=>{if(!disposed)void refresh();});
  }
  window.addEventListener('vp3:browser-calling-changed',event=>callingChanged(event.detail));
  window.addEventListener('storage',event=>{if(event.key==='vp3:browser-calling-sync:'+config.owner_id)try{callingChanged(JSON.parse(event.newValue));}catch{}});
  window.addEventListener('online',()=>{autoRegisterAfter=0;if(!disposed)void refresh();});
  pollTimer=setInterval(()=>{if((windowOwner||deviceSession||document.visibilityState==='visible')&&(opened||deviceSession||cards.size||config.operator_signals===true||state?.browser_calling?.enabled===true))void refresh(idlePhone());},10000);
  // Only these closed labels, counts and timings may be copied into DDD.
  function workerObservation(conversation,agent,observation){
    const local=state?.delivery_status?.minute;
    const last=lastStateRead?.g===generation?lastStateRead.at:0;
    if(observation?.agent!==agent||observation?.conversation!==conversation
      ||!Number.isFinite(observation.at)||observation.at<=last||observation.at>Date.now()
      ||Date.now()-observation.at>=40000||!['completed','overdue','limited','busy','failed'].includes(observation.minute?.state))return local;
    return observation.minute;
  }
  function operatorHealth(conversation,agent,observation=null){
    if(!current(generation)||!context.ready||!positive(conversation)||context.conversation_id!==conversation||
      context.agent_id!==agent||viewScopeUnavailable||state?.training_private===false||
      window.VP3ParticipantContinuity?.selectedContext?.())return null;
    const groups=[],reads=healthReads.filter(r=>r.g===generation).map(({g,...r})=>({...r,ms:r.ms??Math.max(0,Date.now()-r.at)}));
    const section=title=>{const rows=[];groups.push({title,rows});return (name,value,tone='neutral',detail='')=>rows.push({name,value,tone,detail});};
    const number=n=>Number.isSafeInteger(n)&&n>=0;
    const stamp=v=>v&&Number.isFinite(Date.parse(v))?new Date(v).toISOString().slice(0,19).replace('T',' ')+' UTC':'';
    const ago=at=>number(at)?Math.max(0,Math.floor((Date.now()-at)/1000))+'s ago':'';
    const join=(...values)=>values.filter(Boolean).join(' · ');
    const status=section('Connection');
    const local=deviceSession?.phase==='registered',elsewhere=remoteView()&&remoteState().registered;
    const last=lastStateRead?.g===generation?lastStateRead:null;
    status('Phone workspace',stateError?'Refresh failed':fetching?'Refreshing':last?'Loaded':'Waiting',stateError?'bad':last?'ok':'neutral',
      last?join(last.idle?'Idle check':'Full check',ago(last.at)):'No successful read yet');
    status('Browser calling',local?'Registered here':elsewhere?'Registered elsewhere':deviceSession?.phase==='connecting'?'Connecting':'Unregistered',
      local||elsewhere?'ok':'warn',state?.browser_calling?.enabled===false?'Auto registration off':'');
    status('Line readiness',!state?'Unknown':state.readiness?.ready?'Ready':'Unavailable',!state?'neutral':state.readiness?.ready?'ok':'warn',
      !state?'':join(state.numbers.length+' assigned',state.readiness?.ready?'':'Check Connections'));
    status('Call activity',active?'Active call':pending.size?'Ringing':callBusy?'Connecting':'Idle','neutral',
      state?.view==='idle'?'History omitted on idle checks':state?state.calls.length+' recent calls · '+state.voicemails.length+' voicemail items':'');
    const voice=section('Announcements');
    const enabled=config.operator_signals===true&&operatorVoiceEnabled;
    const reason=!enabled?'Off':!operatorForeground(generation)?'Waiting for focus':typeof window.STONEFELLOW_NOTIFICATION_CENTER?.announceWhen!=='function'?'Voice unavailable':
      operatorSignalBusy?'Checking or speaking':'Ready';
    voice('Voice',reason,reason==='Ready'?'ok':'neutral',operatorVoiceEnabled?'Agent voice on':'Agent voice off');
    const signals=signalHealth?.g===generation?signalHealth:null;
    const check=signals?.latest,event=signals?.last;
    voice('Last claim',check?.claim||'No check yet',check?.claim==='unconfirmed'?'warn':'neutral',ago(check?.at));
    voice('Last announcement',event?.playback||'None this session',event?.playback==='browser reported playback'?'ok':'neutral',join(event?.claim,ago(event?.at)));
    voice('Acknowledgment',event?.ack||'None expected',event?.ack==='unconfirmed'?'warn':event?.ack==='playback recorded'?'ok':'neutral');
    const workers=section('Workers');
    const delivery=state?.delivery_status,push=window.VP3MainPushWorkerV1?.();
    const notifications={worker:push?.worker||state?.notification_health?.worker,
      latest_test:push?.latest_test||state?.notification_health?.latest_test};
    const labels={never_seen:'No check-in',observed:'Checked in',stale:'Stale',completed:'Completed',overdue:'Overdue',limited:'Partial',
      busy:'Busy',failed:'Failed',processing:'Processing',idle:'Idle',dispatch:'Dispatch mode',prepare:'Preparation only'};
    const minute=workerObservation(conversation,agent,observation);
    for(const [label,w] of [[[300,900].includes(minute?.expected_seconds)?(minute.expected_seconds/60)+'-minute worker':'One-minute worker',minute],['Backup sweep',delivery?.minute_backup],['Scheduled calls',state?.schedule_worker],
      ['Recordings',state?.processing_worker],['Push notifications',notifications?.worker]]){
      const key=w?.state;
      const detail=join(number(w?.age)?w.age+'s at check':'',number(w?.duration_ms)?w.duration_ms+' ms':'',
        number(w?.interval_seconds)?w.interval_seconds+'s between runs':'',w?.cadence_verified?'Cadence verified':'',
        Object.hasOwn(labels,w?.mode)?labels[w.mode]:'',Object.hasOwn(labels,w?.outcome)?labels[w.outcome]:'',
        w?.last_success?'Last success '+stamp(w.last_success):stamp(w?.last_observed_at),
        number(w?.last_observed_epoch)&&w.last_observed_epoch>0?ago(w.last_observed_epoch*1000):'',
        typeof w?.transport_ready==='boolean'?(w.transport_ready?'Transport ready':'Transport unavailable'):'');
      workers(label,Object.hasOwn(labels,key)?labels[key]:'No reading',
        key==='failed'||w?.outcome==='failed'?'bad':['overdue','stale','limited'].includes(key)||w?.transport_ready===false?'warn':
        ['completed','observed'].includes(key)?'ok':'neutral',detail);
    }
    const alerts=section('Notification receipts');
    const results={not_subscribed:'No subscription',subscribed:'Subscribed',upgrade_required:'Upgrade needed',queued:'Queued',retry:'Retry scheduled',
      accepted:'Provider accepted',shown:'Browser receipt',opened:'Opened',not_displayed:'Display failed',expired:'Expired',
      sending:'Sending',claimed:'Claimed',failed:'Failed',uncertain:'Unconfirmed',cancelled:'Cancelled',unavailable:'Unavailable'};
    for(const [label,v] of [['Main Feed',delivery?.main],['Connected phone',delivery?.phone],['Last push test',notifications?.latest_test]]){
      const key=v?.result??v?.state;
      const times=[['attempt','attempt_seconds'],['accepted','accepted_seconds'],['receipt','displayed_seconds']]
        .map(([name,k])=>number(v?.[k])?name+' +'+v[k]+'s':'');
      alerts(label,Object.hasOwn(results,key)?results[key]:'No reading',key==='opened'?'ok':['failed','not_displayed'].includes(key)?'bad':'neutral',
        join(stamp(v?.created_at),...times,number(v?.attempts)?v.attempts+' attempts':'',
          ['accepted','shown'].includes(key)?'Display unconfirmed':''));
    }
    const day=delivery?.main_day;
    if(day&&[day.total,day.prompt,day.rejected,day.unconfirmed].every(number))
      alerts('Main Feed · 24h',day.prompt+' of '+day.total+' receipts within 5s',day.rejected?'warn':'neutral',day.unconfirmed+' unconfirmed · '+day.rejected+' failed');
    const sound=section('Local audio');
    const audio=audioCheck?.g===generation?audioCheck:null;
    sound('Input test',audio?.state||'Off','neutral',number(audio?.peak)?'Peak '+(audio.peak-60)+' dBFS':'');
    sound('Playback volume',Math.round(playbackLevel*100)+'%','neutral','Test tone and local recordings');
    return {groups,reads};
  }
  function mountOperatorDashboard(host,live){
    closeHealthView?.();
    const g=generation,root=node('section','vpo'),speed=node('div','vpo-speed'),audio=node('div','vpo-audio');
    const cards=node('div','vpo-cards'),history=node('div','vpo-history');
    const bar=node('div','vpo-head'),measure=button('Check speed',sample,'vsa-button'),result=node('span','vpo-note');
    bar.append(node('h4','','Connection speed'),measure);
    result.setAttribute('role','status');
    const grid=node('div','vpo-top'),readings=node('section','vpo-network');
    readings.append(bar,speed,result);grid.append(readings,audio);root.append(grid,cards,history);host.append(root);
    const ready=()=>root.isConnected&&current(g)&&live()&&opened&&!active&&!pending.size&&!callBusy&&!document.hidden;
    const AudioEngine=window.AudioContext||window.webkitAudioContext;
    const meter=node('meter','vpo-meter'),level=node('output','','Off'),gain=node('input'),percent=node('output'),testStatus=node('span','vpo-note');
    const mic=button('Test microphone',toggleMic,'vsa-button'),tone=button('Play tone',playTone,'vsa-button');
    meter.min=-60;meter.max=0;meter.value=-60;meter.setAttribute('aria-label','Microphone level in dBFS');
    gain.type='range';gain.min='0';gain.max='100';gain.step='1';gain.value=String(Math.round(playbackLevel*100));gain.setAttribute('aria-label','Playback volume');
    const titled=(title,value)=>{const row=node('div','vpo-head');row.append(node('strong','',title),value);return row;};
    const controls=node('div','vpo-controls');controls.append(mic,tone);
    audio.append(node('h4','','Audio check'),titled('Input level',level),meter,titled('Playback volume',percent),gain,controls,testStatus,
      node('p','vpo-note','Mic stops after 30 seconds. Audio stays on this device. Volume applies to the tone and local recordings in this tab.'));
    testStatus.setAttribute('role','status');
    let input=null,output=null,disposedView=false,refreshTimer;
    percent.textContent=gain.value+'%';
    gain.oninput=()=>{
      if(!ready())return;
      playbackLevel=Number(gain.value)/100;percent.textContent=gain.value+'%';
      for(const a of audioNodes)try{a.volume=playbackLevel;}catch(_){}
      if(output?.gain)output.gain.gain.setTargetAtTime(playbackLevel*.08,output.ctx.currentTime,.01);
    };
    function stopInput(message='Off'){
      const previous=input;input=null;
      if(previous){
        clearTimeout(previous.timer);cancelAnimationFrame(previous.frame);
        previous.stream?.getTracks().forEach(track=>track.stop());
        previous.ctx?.close().catch(()=>{});
        previous.check.state=message;
      }
      mic.textContent='Test microphone';meter.value=-60;level.textContent=message;
    }
    function stopOutput(){
      const previous=output;output=null;
      if(previous){clearTimeout(previous.timer);previous.ctx.close().catch(()=>{});}
      tone.disabled=false;
    }
    async function toggleMic(event){
      if(!event.isTrusted||!ready())return;
      if(input){stopInput();return;}
      if(!AudioEngine||!navigator.mediaDevices?.getUserMedia){level.textContent='Unsupported';return;}
      stopOutput();testStatus.textContent='';
      const activeTest={check:{g,state:'Waiting for permission'}};
      input=activeTest;audioCheck=activeTest.check;
      mic.textContent='Stop microphone';level.textContent='Waiting';
      activeTest.timer=setTimeout(()=>{if(input===activeTest)stopInput('Stopped');},30000);
      try{
        const ctx=activeTest.ctx=new AudioEngine();
        const stream=await navigator.mediaDevices.getUserMedia({audio:true,video:false});
        if(input!==activeTest||!ready()){
          stream.getTracks().forEach(track=>track.stop());
          if(input===activeTest)stopInput();return;
        }
        activeTest.stream=stream;
        const track=stream.getAudioTracks()[0];
        if(!track||track.readyState==='ended')throw Error();
        track.addEventListener('ended',()=>{if(input===activeTest)stopInput('Disconnected');},{once:true});
        await ctx.resume();
        if(input!==activeTest)return;
        const analyser=ctx.createAnalyser();analyser.fftSize=1024;
        ctx.createMediaStreamSource(stream).connect(analyser);
        const samples=new Float32Array(analyser.fftSize);
        activeTest.check.state='Measuring';
        const draw=()=>{
          if(input!==activeTest)return;
          if(!ready()){stopInput();return;}
          analyser.getFloatTimeDomainData(samples);
          let sum=0;for(const v of samples)sum+=v*v;
          const db=Math.max(-60,Math.min(0,Math.round(10*Math.log10(sum/samples.length||1e-9))));
          meter.value=db;level.textContent=db<=-60?'≤ −60 dBFS':db+' dBFS';
          activeTest.check.peak=Math.max(activeTest.check.peak||0,60+db);
          activeTest.frame=requestAnimationFrame(draw);
        };
        draw();
      }catch(error){
        if(input===activeTest)stopInput(error.name==='NotAllowedError'?'Permission denied':'Input unavailable');
      }
    }
    async function playTone(event){
      if(!event.isTrusted||!ready())return;
      stopInput();stopOutput();testStatus.textContent='';
      if(!AudioEngine){testStatus.textContent='Audio unavailable';return;}
      let test;
      try{
        const ctx=new AudioEngine();test=output={ctx};tone.disabled=true;
        test.timer=setTimeout(()=>{if(output===test)stopOutput();},3000);
        await ctx.resume();if(output!==test||!ready())return;
        const osc=ctx.createOscillator(),volume=test.gain=ctx.createGain(),env=ctx.createGain(),t=ctx.currentTime;
        osc.frequency.value=440;volume.gain.value=playbackLevel*.08;
        env.gain.setValueAtTime(0,t);env.gain.linearRampToValueAtTime(1,t+.03);
        env.gain.setValueAtTime(1,t+.65);env.gain.linearRampToValueAtTime(0,t+.72);
        osc.connect(volume).connect(env).connect(ctx.destination);
        osc.onended=()=>{if(output===test)stopOutput();};osc.start(t);osc.stop(t+.74);
        testStatus.textContent=playbackLevel?'Test tone requested':'Playback muted';
      }catch(_){if(output===test){stopOutput();testStatus.textContent='Audio unavailable';}}
    }
    async function sample(event){
      if(!event.isTrusted||!ready()||measure.disabled)return;
      measure.disabled=true;result.textContent='Checking Phone connection…';
      try{
        // One state read only. Do not register the line, claim speech or start a call.
        await api('state',{view:'idle'},'GET',g);
        result.textContent='Connection checked';
      }catch(_){result.textContent='Check failed. See recent requests.';}
      finally{measure.disabled=false;if(ready())paint();}
    }
    function paint(){
      if(disposedView)return;
      if(!root.isConnected||!current(g)||!live()){cleanup();return;}
      const health=operatorHealth(context.conversation_id,context.agent_id);
      if(!health){cleanup();return;}
      const finished=health.reads.filter(r=>r.outcome!=='pending'),times=finished.filter(r=>r.outcome==='ok').map(r=>r.ms).sort((a,b)=>a-b);
      const ms=n=>Number.isFinite(n)?n+' ms':'—',middle=Math.floor(times.length/2);
      const median=times.length?Math.round((times[middle]+times[(times.length-1)>>1])/2):null;
      const stats=node('div','vpo-stats');
      for(const [label,n] of [['Latest',finished[0]?.ms],['Median',median],['Slowest',times.at(-1)]]){
        const stat=node('div');stat.append(node('span','',label),node('strong','',ms(n)));stats.append(stat);
      }
      const chart=node('div','vpo-chart'),maximum=Math.max(1,...finished.map(r=>r.ms));
      const descriptions=[];
      for(const r of [...finished].reverse()){
        const column=node('div','vpo-bar'),inner=node('span');
        column.style.height=Math.max(3,100*r.ms/maximum)+'%';
        if(r.outcome!=='ok')column.dataset.fault='1';
        if(Number.isFinite(r.total)){inner.style.height=Math.min(100,100*r.total/Math.max(1,r.ms))+'%';column.append(inner);}
        column.title=[r.op,ms(r.ms),r.outcome].join(' · ');descriptions.push(column.title);chart.append(column);
      }
      chart.setAttribute('role','img');chart.setAttribute('aria-label',descriptions.join(', ')||'No completed requests');
      const latest=finished[0],legend=node('div','vpo-key');
      legend.append(node('span','','Round trip'),node('span','','Server'),node('span','','Issue'));
      speed.replaceChildren(stats,chart,legend,node('p','vpo-note','Latest on right · '+times.length+' successful of '+finished.length+' completed. Median and slowest use successful requests.'),
        node('p','vpo-note','Latest startup '+ms(latest?.init)+' · Session wait '+ms(latest?.session)+' · Held '+ms(latest?.held)));
      cards.replaceChildren();
      for(const group of health.groups.slice(0,4)){
        const card=node('section','vpo-card');card.append(node('h4','',group.title));
        for(const row of group.rows){
          const entry=node('div','vpo-row'),value=node('strong','',row.value);
          value.dataset.tone=row.tone;entry.append(node('span','',row.name),value);
          if(row.detail)entry.append(node('small','',row.detail));card.append(entry);
        }
        cards.append(card);
      }
      history.replaceChildren(node('h4','','Recent requests'),node('p','vpo-note','Phone requests in this Chat · newest first · UTC'));
      for(const r of health.reads){
        const item=node('div','vpo-request');
        item.append(node('time','',new Date(r.at).toISOString().slice(11,19)),node('strong','',r.op.replaceAll('_',' ')),
          node('span','',[r.status||'',r.fault||r.outcome].filter(Boolean).join(' · ')),node('b','',ms(r.ms)));
        if(r.trace)item.append(node('code','',r.trace));history.append(item);
      }
    }
    function pause(){stopInput();stopOutput();}
    function hide(){if(document.hidden)pause();}
    function cleanup(){
      disposedView=true;pause();clearInterval(refreshTimer);
      document.removeEventListener('visibilitychange',hide);window.removeEventListener('pagehide',pause);
      root.remove();if(closeHealthView===cleanup)closeHealthView=null;
    }
    closeHealthView=cleanup;
    document.addEventListener('visibilitychange',hide);window.addEventListener('pagehide',pause);
    refreshTimer=setInterval(paint,2000);paint();
  }
  function operatorDiagnostics(conversation,agent,observation=null){
    if(!current(generation)||stateError||!state||!context.ready||!positive(conversation)||context.conversation_id!==conversation||context.agent_id!==agent)return null;

    const ringSeconds=state.voicemail_settings?.ring_seconds??state.idle_ring_seconds;
    const pairs=[['Browser',deviceSession?.phase==='registered'?'Registered in this tab':'Unregistered in this tab'],
      ['Voicemail timeout',Number.isSafeInteger(ringSeconds)&&ringSeconds>0?ringSeconds+' seconds':'Unavailable'],
      ['Recording worker',state.processing_worker?recordingWorkerStatus(state.processing_worker).replace(/^Recording worker · /,''):'Status unavailable']];
    const stats=state.delivery_status, minute=workerObservation(conversation,agent,observation);
    const states={completed:'Completed',busy:'Another run was active',limited:'Partial',failed:'Failed',overdue:'Overdue',never_seen:'No run recorded',unknown:'Unknown'};
    if(minute&&Object.hasOwn(states,minute.state)){
      const age=Number.isSafeInteger(minute.age)?' · '+minute.age+'s ago':'';
      const duration=Number.isSafeInteger(minute.duration_ms)?' · '+minute.duration_ms+' ms':'';
      pairs.push([[300,900].includes(minute.expected_seconds)?(minute.expected_seconds/60)+'-minute worker':'One-minute worker',states[minute.state]+age+duration]);
      if(minute.last_success&&displayTime(minute.last_success))pairs.push(['Last complete short pass',displayTime(minute.last_success)]);
    }
    const results={not_subscribed:'No subscription',subscribed:'Subscribed',upgrade_required:'Database upgrade needed',queued:'Queued',retry:'Retry scheduled',accepted:'Provider accepted',shown:'Browser accepted · display unconfirmed',opened:'Test opened',not_displayed:'Device could not display',expired:'Expired',sending:'Sending',claimed:'Claimed',failed:'Failed',uncertain:'Outcome uncertain',cancelled:'Cancelled',unavailable:'Unavailable',unknown:'Unknown'};
    for(const [label,value] of [['Main Feed alert',stats?.main],['Connected phone alert',stats?.phone]]){
      if(!value||!Object.hasOwn(results,value.result))continue;
      const details=[results[value.result]];
      if(value.created_at&&displayTime(value.created_at))details.push(displayTime(value.created_at));
      for(const [key,what] of [['attempt_seconds','attempt'],['accepted_seconds','accepted'],['displayed_seconds','browser receipt']]){
        const elapsed=value[key];
        if(Number.isSafeInteger(elapsed)&&elapsed>=0)details.push(what+' +'+elapsed+'s');
      }
      if(!['opened','not_displayed'].includes(value.result)&&value.accepted_seconds!=null&&value.displayed_seconds==null)details.push('Display unconfirmed');
      pairs.push([label,details.join(' · ')]);
    }
    const day=stats?.main_day;
    if(day&&['total','prompt','rejected','unconfirmed'].every(k=>Number.isSafeInteger(day[k])&&day[k]>=0)&&day.total){
      pairs.push(['Main Feed sends · 24h',day.prompt+' of '+day.total+' browser receipts within 5s · '+day.unconfirmed+' unconfirmed · '+day.rejected+' display failures']);
    }
    if(stats?.unavailable===true)pairs.push(['Delivery timing','Could not verify']);
    const why={prepared:'Call prepared for dispatch',owner_permission:'Owner permission is off',recipient_permission:'Earlier recipient-permission check blocked the call',recipient_opted_out:'A recorded do-not-call request blocks this number',
      no_reason:'No current reason to call',questions_reviewed:'All saved questions already have reviewed answers',question_preparation_changed:'Question evidence or memory permission changed',brainstorm_unavailable:'Private reason review unavailable',already_planned:'Agenda already used',contact_changed:'Contact number changed',route_or_recording_changed:'Line or recording settings changed',
      calling_window:'Outside allowed calling hours',call_frequency:'Call frequency limit reached',phone_busy:'Phone already in use',calendar_conflict:'Calendar is busy',
      chat_unavailable:'Private Chat unavailable',carrier_unavailable:'Carrier route unavailable',access_changed:'Access changed',changed:'Agenda changed',error:'Worker could not verify the decision'};
    const review=state.outreach_review;
    if(review&&Object.hasOwn(why,review.reason)&&typeof review.at==='string'&&Number.isFinite(Date.parse(review.at))){
      pairs.push(['Last spontaneous call review',why[review.reason]+' · '+displayTime(review.at)]);
    }
    const preparation=state.question_preparation_review,summary=questionPreparationSummary(preparation);
    if(summary&&Number.isInteger(preparation.prepared_epoch)&&preparation.prepared_epoch>0){pairs.push(['Last call question preparation',summary+' · '+displayTime(new Date(preparation.prepared_epoch*1000).toISOString())]);}
    if(state.notification_health){const health=state.notification_health;pairs.push(['PWA notifications',health.state||'Unavailable']);if(health.worker)pairs.push(['PWA notification worker',health.worker.state||'Unavailable']);if(health.latest_test)pairs.push(['Latest PWA test',health.latest_test.state+' · '+health.latest_test.attempts+' attempts'+(health.latest_test.last_code?' · '+health.latest_test.last_code:'')]);}
    if(state.schedule_worker)pairs.push(['Scheduled call worker',scheduleWorkerStatus(state.schedule_worker)]);
    const schedules=state.schedule_history;
    if(schedules?.coverage==='ready'&&Array.isArray(schedules.items)){
      const last=schedules.items[0];
      if(last&&Number.isSafeInteger(last.start_epoch)&&typeof last.description==='string')pairs.push(['Latest scheduled call',displayTime(new Date(last.start_epoch*1000).toISOString())+' · '+text(last.description).slice(0,240)]);
      else pairs.push(['Scheduled call results','No execution receipts in this Chat yet. Check the contact’s Operator setting.']);
    }else if(schedules)pairs.push(['Scheduled call results',schedules.coverage==='no_chat'?'Open the private Chat where Operator was assigned.':'Scheduled call history needs the Cloud database upgrade.']);
    for(const trace of (state.operator_trace||[]).slice(0,8)){
      const call=state.calls.find(row=>row.public_id===trace.call_id);
      const voicemail=state.voicemails.find(row=>row.call_id===trace.call_id&&row.kind==='voicemail');
      const rendered=[...cards].some(item=>item.callId===trace.call_id&&item.host.isConnected);
      pairs.push(['Chat message '+trace.message_id,[call?.created_at&&displayTime(call.created_at),displayState(call?.state||'saved'),browserRouteLabels[trace.browser_route],
        call?.incoming_choice&&('Requested '+call.incoming_choice),rendered?'Card rendered':'Card saved',voicemail&&('Voicemail '+displayState(voicemail.state)),voicemail?.transcript&&'Transcript ready'].filter(Boolean).join(' · ')]);
    }
    return {pairs,working:Boolean(active||pending.size),registered:deviceSession?.phase==='registered'};
  }
  function openHistory(source=document.activeElement){open(source);if(opened)selectTab('calls');}
  function openRecordings(source=document.activeElement){open(source);if(opened)selectTab('voicemail');}
  function attention(){const entry=active||pending.values().next().value;
    if(remoteView())return remoteState().attention;
    if(!entry||!current(entry.generation)||!context.ready)return null;
    return {owner_id:Number(config.owner_id),call_id:entry.info.public_id,caller:callerContact(entry.info)?.name||callPeerName(entry.info),
      incoming:pending.has(entry.info.public_id),busy:callBusy||Boolean(setupPending),phase:entry.phase,conversation_id:context.conversation_id,agent_id:context.agent_id};
  }
  function continuitySnapshot(){return {owner_id:Number(config.owner_id),authorized:authorized&&!disposed,busy:Boolean(active||pending.size||callBusy||setupPending),generation,call_epoch:callEpoch,number_id:Number(selectedNumber()?.id||0),
    registered:deviceSession?.phase==='registered',muted:active?.call?.isMuted?.()===true,scope:{agent_id:context.agent_id,conversation_id:context.conversation_id},attention:attention()?{...attention(),caller:String(attention().caller).slice(0,180)}:null};}
  async function continuityControl(action,id,muted,digit){
    if(!authorized||disposed||continuity&&!continuity.isOwner?.())return false;
    if(action==='disable'){
      if(state?.browser_calling?.available===true){await saveBrowserCalling(false);return true;}
      const number=deviceSession?.numberId;if(number)registrationPreference(number,false);stopDevice('Browser calls are off.');return true;
    }
    if(!publicId(id))return false;
    if(action==='answer'){await acceptCall(id);return active?.info.public_id===id;}
    if(action==='decline'){if(!pending.has(id))return false;declineCall(id);return true;}
    if(active?.info.public_id!==id)return false;
    if(action==='hangup'){endActive('Call ended.');return true;}
    if(action==='mute'&&typeof muted==='boolean'&&active.call){
      if(muted&&active.captionSession?.voiceTurn)takeOverVoice(active,'AI voice stopped when you muted the call.');
      else if(muted&&active.captionSession?.mode==='both')stopRemoteCaptions(active,'Both-sided captions stopped when you muted your audio.');
      active.call.mute(muted);render();return true;
    }
    if(action==='digits'&&active.phase==='active'&&typeof digit==='string'&&/^[0-9*#]$/.test(digit)&&typeof active.call?.sendDigits==='function'){
      try{active.call.sendDigits(digit);return true;}catch{say('The keypad tone could not be sent.');return false;}
    }
    return false;
  }
  function continuityReview(value){
    if(continuity&&!continuity.isOwner?.()||!authorized||disposed||active||pending.size||callBusy||setupPending||!value||!['dial','owner_test','connected'].includes(value.kind)||
      !Number.isSafeInteger(value.scope?.agent_id)||value.scope.agent_id<0||!Number.isSafeInteger(value.scope?.conversation_id)||value.scope.conversation_id<0||
      typeof value.to_number!=='string'||value.to_number.length>32||typeof value.record!=='boolean')return false;
    if(value.kind!=='connected'&&!/^\+[1-9]\d{7,14}$/.test(value.to_number))return false;
    if(value.kind==='owner_test'&&(!Number.isSafeInteger(value.owner_phone_revision)||value.owner_phone_revision<1))return false;
    if(value.place_name!==undefined&&(value.kind!=='dial'||typeof value.place_name!=='string'||!value.place_name.trim()||value.place_name.length>200))return false;
    if(value.callback_line!==undefined&&(value.kind!=='dial'||!value.place_name||!positive(value.callback_line)))return false;
    const p=value.connected;
    if(value.kind==='connected'&&(!p||!publicId(p.device_id)||!publicId(p.profile_id)||!Number.isSafeInteger(p.profile_revision)||p.profile_revision<1||
      !Number.isSafeInteger(p.phone_revision)||p.phone_revision<1||typeof p.name!=='string'||p.name.length>80||typeof p.masked!=='string'||p.masked.length>30))return false;
    contextChanged({...value.scope,ready:true});windowReview=value;dialDraft=value.kind==='dial'?value.to_number:'';recordThisCall=value.record;
    placeDialDraft=value.place_name?{number:value.to_number,name:value.place_name,...(value.callback_line?{callback:{number_id:value.callback_line}}:{})}:null;
    connectedDraft=value.kind==='connected'?{device_id:p.device_id,profile_id:p.profile_id,profile_revision:p.profile_revision,phone_revision:p.phone_revision,name:p.name,masked:p.masked,confirmed:false}:null;
    open();selectTab('connections');say('Review the destination and choose Call in this window.');render();return true;
  }
  const publicAccept=id=>remoteView()?continuity.control('answer',id):acceptCall(id),publicDecline=id=>remoteView()?continuity.control('decline',id):declineCall(id);
  window.VP3PhoneWorkspaceV1=Object.freeze({ownerId:Number(config.owner_id),attention,acceptCall:publicAccept,declineCall:publicDecline,endCall:id=>{if(remoteView())return continuity.control('hangup',id);if(active?.info.public_id===id)endActive('Call ended.');},operatorDiagnostics,operatorHealth,presentVoicemailReadout,open,openOperator,openHistory,openRecordings,openOwnerSetup,openConnectedPhone,openBriefCallback,openPlaceDialer,close,bindMessage,contextChanged,refresh:refreshAccess,dispose,continuitySnapshot,continuityControl,continuityReview});
  layer.id='vp3PhoneWorkspace';
  continuity?.attach(window.VP3PhoneWorkspaceV1);
  window.addEventListener('vp3:phone-continuity-changed',()=>{if(!disposed){render();window.dispatchEvent(new CustomEvent('vp3:phone-call-state',{detail:{busy:Boolean(remoteState().attention),source:'phone-window'}}));}});
  window.dispatchEvent(new Event('vp3:phone-workspace-ready'));
  render();void refresh();
  }
  if(window.VP3_PHONE_WORKSPACE_V1?.continuity_role==='owner'){
    const ready=window.VP3PhoneContinuityV1?.ready;if(ready)void ready.then(ok=>{if(ok)boot();});
  }else boot();
})();
