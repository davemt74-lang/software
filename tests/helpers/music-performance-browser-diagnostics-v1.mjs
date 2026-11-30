// Browser-test observation only. This function is serialized by addInitScript;
// keep it self-contained and do not change application results or catch them.
export function installPerformanceNativeObserver({key,label}) {
  // This acceptance fixture is deliberately frame-free. The driver records any
  // child attachment as a blocker; a child must never overwrite the main log.
  if(window!==window.top)return;
  if(!/^https?:$/.test(location.protocol))return;
  const limit={records:1200,bytes:524288,text:2048};
  const clip=value=>String(value??'').slice(0,limit.text);
  const safe=value=>clip(value)
    .replace(/\b(authorization|cookie)\s*:[^\r\n]*/gi,'$1: [redacted]')
    .replace(/\b((?:password|secret|signature|api[_-]?key|(?:csrf|access|refresh|session)[_-]?(?:token|id)?|token)\s*[:=]\s*)[^\s,;&]+/gi,'$1[redacted]');
  let state;
  try{state=JSON.parse(sessionStorage.getItem(key)||'null');}catch{state={read_error:true};}
  if(!state)state={version:1,label,records:[],sequence:0,overflow:false,read_error:false,write_error:false};
  if(state.version!==1||state.label!==label||!Array.isArray(state.records))state={version:1,label,records:[],sequence:0,overflow:false,read_error:true,write_error:false};
  const documentId=String(performance.timeOrigin)+':'+crypto.randomUUID();
  const save=()=>{
    try{
      let value=JSON.stringify(state);
      if(value.length>limit.bytes){
        state.overflow=true;
        // Keep the overflow flag durable. Returning without writing it would
        // let the next document mistake an older clean journal for complete.
        while(value.length>limit.bytes&&state.records.length){state.records.pop();value=JSON.stringify(state);}
      }
      sessionStorage.setItem(key,value);
    }catch{
      state.write_error=true;
      try{sessionStorage.setItem(key,JSON.stringify({version:1,label,records:[],sequence:state.sequence,write_error:true}));}catch{}
    }
  };
  const record=(kind,data={})=>{
    const event={sequence:++state.sequence,at:Date.now(),document_id:documentId,kind,...data};
    if(state.records.length>=limit.records){state.overflow=true;save();return event.sequence;}
    state.records.push(event);save();return event.sequence;
  };
  const cleanUrl=value=>{
    try{const url=new URL(value,location.href);url.username='';url.password='';url.hash='';
      const allowed=['action','agent','agent_id','after_id','scope','conversation_id','first_chat','workspace','music_report','period','timezone','channel','traffic','recording_id','album_id','site_id','limit','offset','tab'];
      for(const [name,value] of [...url.searchParams])if(!allowed.includes(name)||!/^[A-Za-z0-9_./:-]{0,120}$/.test(value))url.searchParams.set(name,'[redacted]');
      return clip(url.href);
    }catch{return '[unavailable URL]';}
  };
  record('init',{url:cleanUrl(location.href),native_error_observer:true,native_rejection_observer:true});
  window.addEventListener('error',event=>{
    if(event instanceof ErrorEvent)record('native-error',{name:safe(event.error?.name||'Error'),message:safe(event.message),stack:safe(event.error?.stack||'')});
  },{capture:true});
  window.addEventListener('unhandledrejection',event=>{
    record('native-unhandled-rejection',{name:safe(event.reason?.name||'Error'),message:safe(event.reason?.message??event.reason),stack:safe(event.reason?.stack||'')});
  },{capture:true});
  window.addEventListener('pagehide',event=>record('pagehide',{persisted:event.persisted===true}),{capture:true});
  const nativeFetch=window.fetch;
  let fetchId=0;
  window.fetch=function(input,options){
    const id=++fetchId,url=cleanUrl(input instanceof Request?input.url:input);
    const method=String(options?.method||(input instanceof Request?input.method:'GET')).toUpperCase();
    let action='',bound=false,agentMatches=false;
    try{
      const parsed=new URL(url),config=window.STONEFELLOW_CHAT||{};
      if(parsed.origin===location.origin){
        if(method==='GET')action=parsed.searchParams.get('action')||'';
        else if(parsed.pathname==='/api/chat-v236.php'&&typeof options?.body==='string'&&options.body.length<=131072){
          const body=JSON.parse(options.body);action=typeof body?.action==='string'?body.action:'';
        }
        const headers=new Headers(options?.headers||(input instanceof Request?input.headers:undefined));
        bound=typeof config.workingAttentionBinding==='string'&&config.workingAttentionBinding.length>0&&headers.get('X-VP3-Working-Attention')===config.workingAttentionBinding;
        const agent=Number(parsed.searchParams.get('agent_id')||parsed.searchParams.get('agent'));
        agentMatches=Number.isSafeInteger(agent)&&agent>0&&agent===Number(config.agentId);
      }
    }catch{}
    record('fetch-start',{id,url,method,action:['attention','activity','messages_after'].includes(action)?action:'',bound,agent_matches:agentMatches});
    // Return the derived chain. A detached rejection observer would mark the
    // original promise handled and could conceal a missing application catch.
    return nativeFetch.call(this,input,options).then(response=>{
      record('fetch-resolved',{id,status:response.status});return response;
    },error=>{record('fetch-rejected',{id,name:safe(error?.name),message:safe(error?.message)});throw error;});
  };
  window.__vp3PerformanceNative={documentId,record,snapshot:()=>{
    save();let stored;
    try{stored=JSON.parse(sessionStorage.getItem(key)||'null');}catch{state.read_error=true;}
    if(!stored||stored.sequence!==state.sequence)state.read_error=true;
    return JSON.parse(JSON.stringify(state));
  }};
}

// Serialized unchanged into the held browser document. A busy forced tick is
// incomplete evidence; the normal scheduled cycle can later satisfy this.
export function completedPerformanceAttentionCycle(after){
  const rows=window.__vp3PerformanceNative.snapshot().records,documentId=window.__vp3PerformanceNative.documentId;
  for(const finished of rows.filter(record=>record.kind==='attention-tick-finished'&&record.document_id===documentId&&record.sequence>after)){
    const started=rows.find(record=>record.kind==='attention-tick-start'&&record.document_id===documentId&&record.sequence===finished.tick_id&&record.sequence>after);
    if(!started)continue;
    const reads=rows.filter(record=>record.kind==='fetch-start'&&record.document_id===documentId&&record.method==='GET'&&record.action==='attention'
      &&record.sequence>started.sequence&&record.sequence<finished.sequence
      &&rows.some(end=>end.document_id===documentId&&end.id===record.id&&['fetch-resolved','fetch-rejected'].includes(end.kind)&&end.sequence>record.sequence&&end.sequence<finished.sequence));
    if(reads.length)return {tick_id:started.sequence,finished_sequence:finished.sequence,read_ids:reads.map(record=>record.id)};
  }
  return false;
}

function knownRead(start,init){
  if(start?.kind!=='fetch-start'||start.bound!==true||start.agent_matches!==true)return false;
  let url,source;try{url=new URL(start.url);source=new URL(init.url);}catch{return false;}
  if(url.origin!==source.origin||url.username||url.password||url.hash||url.href.includes('redacted'))return false;
  const keys=[...url.searchParams.keys()];
  if(new Set(keys).size!==keys.length)return false;
  if(start.method==='GET'&&start.action==='attention'&&url.pathname==='/api/_fixture-notifications.php'){
    return [...url.searchParams.keys()].every(key=>['action','agent_id','after_id','scope'].includes(key))
      &&url.searchParams.get('action')==='attention'&&/^\d+$/.test(url.searchParams.get('agent_id')||'')
      &&/^\d+$/.test(url.searchParams.get('after_id')||'')
      &&['','connection_activations','profile_orders','profile'].includes(url.searchParams.get('scope')||'');
  }
  return start.method==='POST'&&['activity','messages_after'].includes(start.action)&&url.pathname==='/api/chat-v236.php'
    &&[...url.searchParams.keys()].every(key=>key==='agent')&&/^\d+$/.test(url.searchParams.get('agent')||'');
}
function exactFetchDiagnostic(error,url){
  const message='Fetch API cannot load '+url+' due to access control checks.',colon=message.indexOf(':');
  // This deliberately mirrors the pinned driver's splitErrorMessage, including
  // its dropped first slash. Never classify a partial or merely similar text.
  return error?.name===message.slice(0,colon)&&error.message===message.substring(colon+2)
    &&error.stack?.split('\n')[0]===message;
}
export function classifyPerformanceBrowserErrors({browser,journals={},applications=[],driverErrors=[],windows=[],controls={},controlWindowId}){
  const errors=[],classified=[],used=new Set();
  const recordError=(kind,detail)=>errors.push({kind,detail});
  for(const label of [...applications,controls.label]){
    const journal=journals[label];
    if(!journal||journal.version!==1||journal.label!==label||journal.frame_free!==true||journal.overflow||journal.read_error||journal.write_error||!Array.isArray(journal.records)){
      recordError('native-journal-unavailable',label);continue;
    }
    const inits=journal.records.filter(record=>record.kind==='init');
    if(!inits.length||inits.some(record=>!record.native_error_observer||!record.native_rejection_observer))recordError('native-observer-not-installed',label);
    if(applications.includes(label))for(const record of journal.records)if(['native-error','native-unhandled-rejection'].includes(record.kind))recordError(record.kind,{label,...record});
  }
  const controlRecords=journals[controls.label]?.records||[];
  const controlFetch=controlRecords.find(record=>record.kind==='fetch-rejected');
  if(controlRecords.filter(record=>record.kind==='native-error').length!==1
    ||!controlRecords.some(record=>record.kind==='native-error'&&record.message.includes(controls.message))
    ||controlRecords.filter(record=>record.kind==='native-unhandled-rejection').length!==2
    ||!controlRecords.some(record=>record.kind==='native-unhandled-rejection'&&record.message===controls.message)
    ||!controlFetch||!controlRecords.some(record=>record.kind==='native-unhandled-rejection'&&record.name===controlFetch.name&&record.message===controlFetch.message))recordError('native-positive-controls-missing',controls.label);
  const lookup=window=>journals[window?.label]?.records||[];
  const initial=window=>lookup(window).find(record=>record.kind==='init'&&record.document_id===window.document_id);
  const opened=window=>{
    const init=window&&initial(window);
    try{if(new URL(init?.url).origin!==new URL(window?.reload_url).origin)return false;}catch{return false;}
    return lookup(window).some(record=>record.kind==='marker'&&record.name==='reload-window-open'&&record.window_id===window.id
      &&record.document_id===window.document_id&&record.sequence===window.open_sequence&&record.mode===window.mode&&record.reload_url===window.reload_url)
      &&lookup(window).some(record=>record.kind==='marker'&&record.name==='reload-window-close'&&record.window_id===window.id&&record.sequence===window.close_sequence);
  };
  const inWindow=(record,window)=>record.document_id===window.document_id&&record.sequence>window.open_sequence&&record.sequence<window.close_sequence;
  const pendingRead=(record,window)=>inWindow(record,window)&&record.sequence<(window.stop_sequence
    ||lookup(window).find(event=>event.kind==='pagehide'&&event.document_id===window.document_id)?.sequence||window.close_sequence);
  const control=windows.find(window=>window.id===controlWindowId&&window.mode==='protocol-control');
  const controlRows=lookup(control),controlInit=control&&initial(control);
  const stop=controlRows.find(record=>record.kind==='marker'&&record.name==='stop-complete'&&record.window_id===control?.id&&record.document_id===control?.document_id);
  const recovery=control&&stop&&controlRows.find(record=>record.sequence>stop.sequence&&inWindow(record,control)&&record.method==='GET'&&knownRead(record,controlInit)
    &&controlRows.some(done=>done.document_id===record.document_id&&done.kind==='fetch-resolved'&&done.id===record.id&&done.status===200&&done.sequence>record.sequence&&inWindow(done,control)));
  const caught=control&&controlRows.find(record=>inWindow(record,control)&&record.method==='GET'&&record.url===recovery?.url&&knownRead(record,controlInit)
    &&record.sequence<stop?.sequence&&controlRows.some(rejected=>rejected.document_id===record.document_id&&rejected.kind==='fetch-rejected'&&rejected.id===record.id&&rejected.sequence<stop.sequence
      &&controlRows.some(done=>done.document_id===record.document_id&&done.kind==='attention-tick-finished'&&done.sequence>rejected.sequence&&done.sequence<stop.sequence
        &&controlRows.some(tick=>tick.kind==='attention-tick-start'&&tick.document_id===record.document_id&&tick.sequence===done.tick_id&&tick.sequence<record.sequence&&inWindow(tick,control)))));
  if(!control||!opened(control)||!control.request_observed||control.request_url!==control.reload_url
    ||!stop||control.stop_sequence!==stop.sequence||!recovery||(browser==='webkit'&&!caught))recordError('protocol-reload-control-incomplete',controlWindowId);
  for(const raw of driverErrors){
    if(!applications.includes(raw.label)){if(raw.label!==controls.label)recordError('unobserved-page-error',raw);continue;}
    const window=windows.find(window=>window.id===raw.window_id&&window.label===raw.label),rows=lookup(window),init=window&&initial(window);
    let matching;
    if(browser==='webkit'&&errors.length===0&&caught&&recovery&&window?.request_observed&&raw.reload_request_observed===true
      &&window.request_url===window.reload_url&&raw.url===window.reload_url&&opened(window)
      &&['protocol-control','script-control','original-history'].includes(window.mode)){
      matching=rows.find(start=>pendingRead(start,window)&&knownRead(start,init)&&exactFetchDiagnostic(raw.error,start.url)
        &&!used.has(window.label+':'+start.document_id+':'+start.id)
        &&rows.some(end=>end.document_id===start.document_id&&end.id===start.id&&end.kind==='fetch-rejected'&&pendingRead(end,window)));
    }
    if(matching){used.add(window.label+':'+matching.document_id+':'+matching.id);classified.push({raw,read:matching,reason:'Pinned WebKit provisional-load console diagnostic; native channels clear and post-Stop recovery proved.'});}
    else recordError('unclassified-driver-pageerror',raw);
  }
  return {errors,classified,raw_driver_errors:driverErrors,native_journals:journals,windows,controls,control_window_id:controlWindowId};
}
