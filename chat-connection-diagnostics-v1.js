(() => {
  'use strict';
  if(window.VP3ChatConnectionDiagnosticsV1)return;
  const cfg=window.STONEFELLOW_CHAT;if(!cfg)return;
  const owner=Number(cfg.userId),agent=Number(cfg.agentId||0),binding=String(cfg.workingAttentionBinding||'');
  if(!Number.isSafeInteger(owner)||owner<1||!binding)return;
  const endpoints=new Set(['chat.php','chat-v236.php','agent-phone-shell-v1.php','agent-missions-cloud-v1.php',
    'chat-notifications-brain-v240.php','player-library-v76.php','agent-chat-read-v1.php','cognitive-presentation-v510.php',
    'phone-workspace-v1.php','gmail-inbox-initial-v1.php']);
  const actions=new Set(['load','list','activity','messages_after','new','send','state','history','attention','recent_history',
    'progress.feed','sidebar','acknowledge','phone_context','initiative_diagnostics','status','advance','check_overdue','analyze_recent']);
  const requests=[],assets=[];let history=null,historyRequest=null,phoneWorkspace=null,sequence=0,disposed=false,participant=0;
  const clear=()=>{requests.length=0;assets.length=0;history=null;historyRequest=null;phoneWorkspace=null;};
  const current=()=>!disposed&&Number(window.STONEFELLOW_CHAT?.userId)===owner
    &&Number(window.STONEFELLOW_CHAT?.agentId||0)===agent&&String(window.STONEFELLOW_CHAT?.workingAttentionBinding||'')===binding
    &&!participant&&!window.VP3ParticipantContinuity?.selectedContext?.();
  const changed=()=>window.dispatchEvent(new Event('vp3:chat-connection-diagnostics-changed'));
  function filename(value){
    try{const u=new URL(value,location.href);if(u.origin!==location.origin||u.username||u.password)return '';
      const name=u.pathname.split('/').at(-1);return /^[a-zA-Z0-9_-]{1,100}\.(?:php|js|css)$/.test(name)?name:'';
    }catch{return '';}
  }
  const duration=start=>Math.max(0,Math.round(performance.now()-start));
  const copyRequest=row=>({...row,...(row.diagnostic?{diagnostic:{...row.diagnostic}}:{})});
  function finish(row,start,status,reason){
    if(!current()||!requests.includes(row)&&row!==phoneWorkspace&&row!==historyRequest)return;
    row.status=Number.isInteger(status)&&status>=100&&status<=599?status:null;
    row.reason=reason;row.durationMs=duration(start);row.finishedAt=new Date().toISOString();changed();
  }
  // Observe transport metadata only. Never read/clone a response body, retain a
  // request body, or copy credentials, query strings, drafts or error messages.
  const previousFetch=window.fetch;
  window.fetch=function(input,init){
    const name=filename(typeof input==='string'||input instanceof URL?String(input):input?.url);
    if(!current()||!endpoints.has(name))return previousFetch.apply(this,arguments);
    let action='';
    try{if(typeof init?.body==='string'&&init.body.length<=16384){const value=JSON.parse(init.body)?.action;if(actions.has(value))action=value;}}
    catch{}
    if(!action)try{const value=new URL(typeof input==='string'||input instanceof URL?String(input):input.url,location.href).searchParams.get('action');if(actions.has(value))action=value;}catch{}
    const start=performance.now(),signal=init?.signal||input?.signal;
    const row={id:++sequence,endpoint:name,action,method:String(init?.method||input?.method||'GET').toUpperCase()==='POST'?'POST':'GET',
      at:new Date().toISOString(),status:null,reason:'pending',durationMs:null};
    if(name==='phone-workspace-v1.php'&&action==='state')phoneWorkspace=row;
    if(['chat.php','chat-v236.php'].includes(name)&&action==='load')historyRequest=row;
    requests.push(row);if(requests.length>40)requests.shift();changed();
    try{return previousFetch.apply(this,arguments).then(response=>{
      if(row===phoneWorkspace&&current()&&!response.ok){
        const pick=(header,values)=>{const value=response.headers?.get(header);return values.includes(value)?value:'';};
        const component=pick('X-VP3-Phone-Component',['request','access','connections','contacts','call_history','caller_history','active_call',
          'voicemail','recording_settings','voicemail_settings','live_assistance','call_companion','calling_configuration','state']);
        const failure=pick('X-VP3-Phone-Failure',['unexpected_error','missing_column','missing_table','storage_busy','storage_connection',
          'storage_permission','storage_collation','storage_query','runtime_error']);
        const source=pick('X-VP3-Phone-Source',['phone-workspace-v1.php','phone-browser-v1.php','phone-cloud-v100.php',
          'phone-recording-pipeline-v1.php','phone-voicemail-v1.php','phone-call-companion-v1.php','agent-operator-live-v1.php',
          'phone-managed-control-v1.php','ai-settings.php','db.php']);
        const line=Number(response.headers?.get('X-VP3-Phone-Line'));
        if(component&&failure)row.diagnostic={component,failure,source,line:source&&Number.isSafeInteger(line)&&line>0&&line<100000?line:0};
      }
      finish(row,start,response.status,response.ok?'complete':'http_error');return response;
    },error=>{finish(row,start,null,signal?.aborted?'aborted':'network_or_blocked');throw error;});}
    catch(error){finish(row,start,null,signal?.aborted?'aborted':'network_or_blocked');throw error;}
  };
  window.addEventListener('error',event=>{
    if(!current())return;
    const target=event.target,name=filename(target?.src||target?.href||event.filename);
    if(!name||!name.endsWith('.js')&&!name.endsWith('.css'))return;
    const kind=target?.tagName==='SCRIPT'||target?.tagName==='LINK'?'asset_load_failed':
      ['TypeError','ReferenceError','SyntaxError','RangeError'].includes(event.error?.name)?event.error.name:'script_error';
    assets.push({file:name,kind,at:new Date().toISOString(),line:Number.isSafeInteger(event.lineno)?event.lineno:0});
    if(assets.length>10)assets.shift();changed();
  },true);
  function historyLoad(value){
    if(!current()||!['loading','ready','failed','cancelled'].includes(value?.state)
      ||!Number.isSafeInteger(value.conversationId)||value.conversationId<1)return;
    const reason=['server','session','network','timeout','aborted','response','unavailable'].includes(value.reason)?value.reason:null;
    const same=history?.conversationId===value.conversationId&&!(value.state==='loading'&&history.state!=='loading');
    history={state:value.state,conversationId:value.conversationId,reason,
      phase:['request','response','rendering'].includes(value.phase)?value.phase:same?history.phase:'request',
      startedAt:same?history.startedAt:Date.now(),
      loaded:Number.isSafeInteger(value.loaded)&&value.loaded>=0?value.loaded:same?history.loaded:0,
      total:Number.isSafeInteger(value.total)&&value.total>=0?value.total:same?history.total:0,
      status:Number.isInteger(value.status)&&value.status>=100&&value.status<=599?value.status:same?history.status:null,
      durationMs:Number.isSafeInteger(value.durationMs)&&value.durationMs>=0?value.durationMs:same?history.durationMs:null,at:new Date().toISOString()};changed();
  }
  function snapshot(){
    if(!current()){clear();return null;}
    const runtime=window.STONEFELLOW_CHAT_CONTINUITY_V87;
    const restoring=runtime?.isRestoring?.()===true,ready=runtime?.isReady?.()===true&&!restoring;
    const shell=window.VP3AgentPhoneShellV1;
    const phone=shell?.ownerId===owner?shell.activityStatus?.()||null:null;
    return {build:'chat-connection-diagnostics-v1',state:!runtime?'runtime_missing':restoring?'loading':ready?'ready':'unavailable',
      online:navigator.onLine!==false,ready,restoring,conversationId:ready?Number(runtime.conversationId?.()||0):0,
      history:history?{...history}:null,historyRequest:historyRequest?copyRequest(historyRequest):null,phone,phoneWorkspace:phoneWorkspace?copyRequest(phoneWorkspace):null,
      requests:requests.slice(-25).map(copyRequest),assets:assets.map(row=>({...row}))};
  }
  window.addEventListener('stonefellow:chat-context-changing',()=>{
    if(history?.state==='loading'){history={...history,state:'cancelled',reason:'aborted',at:new Date().toISOString()};changed();}
  });
  window.addEventListener('vp3:chat-context-ready',changed);
  window.addEventListener('vp3:participant-selection-changed',()=>{clear();changed();});
  window.addEventListener('vp3:participant-task-context',event=>{participant=Math.max(0,Number(event.detail?.participant_id)||0);clear();changed();});
  for(const event of ['stonefellow:session-expired','stonefellow:logout','pagehide'])window.addEventListener(event,()=>{disposed=true;clear();changed();});
  window.VP3ChatConnectionDiagnosticsV1=Object.freeze({snapshot,historyLoad});
})();
