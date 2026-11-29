import assert from 'node:assert/strict';
import {createHash} from 'node:crypto';
import {mkdirSync,writeFileSync} from 'node:fs';
import {resolve,join} from 'node:path';
import {startMusicPerformanceFixture,startMusicPerformanceDestinationFixture,performanceRoute} from './music-performance-fixture-v1.mjs';
import {installPerformanceNativeObserver,completedPerformanceAttentionCycle,classifyPerformanceBrowserErrors} from './helpers/music-performance-browser-diagnostics-v1.mjs';

const playwright=await import(process.env.PLAYWRIGHT_MODULE||'playwright');
const browserName=process.env.MUSIC_PERFORMANCE_BROWSER||'chromium';
assert.ok(['chromium','webkit'].includes(browserName));
const artifacts=resolve(process.env.MUSIC_PERFORMANCE_ARTIFACT_DIR||`artifacts/music-performance-v1/${browserName}`);
mkdirSync(artifacts,{recursive:true});
const f=await startMusicPerformanceFixture(),native=await startMusicPerformanceDestinationFixture();
let browser,checks=0,browserFailure=null;const evidence=[],screenshots=[],errors=[];
const nativeJournals={},rawDriverErrors=[],reloadWindows=[],applicationPages=[],observedPages=new Map();
const nativeControls={label:'native-error-controls',message:'Fetch API cannot load http://127.0.0.1/native-observer-control due to access control checks.'};
let controlWindowId=null,runtimeErrorGate=null;
// Retain bounded original driver evidence. The separate native journal and
// explicit reload controls below make the error gate precise and fail closed.
const diagnosticLimits={events:600,bytes:262144,text:4096,stack:16384};
const diagnosticStarted=Date.now(),diagnosticEvents=[];
let diagnosticBytes=0,diagnosticDropped=0,diagnosticSequence=0,diagnosticRequestSequence=0;
const diagnosticRequests=new WeakMap();
const diagnosticQueryKeys=new Set(['action','agent','agent_id','after_id','scope','conversation_id','first_chat','workspace','music_report','period','timezone','channel','traffic','recording_id','album_id','site_id','limit','offset','tab']);
function diagnosticClip(value,limit){
  const text=String(value??''),marker='…[truncated]';
  return text.length>limit?text.slice(0,Math.max(0,limit-marker.length))+marker.slice(0,limit):text;
}
function diagnosticUrl(value){
  try{
    const url=new URL(String(value));
    if(!['http:','https:'].includes(url.protocol))return '[non-HTTP URL]';
    url.username='';url.password='';url.hash='';
    for(const [key,item] of [...url.searchParams]){
      if(!diagnosticQueryKeys.has(key)||!/^[A-Za-z0-9_./:-]{0,120}$/.test(item))url.searchParams.set(key,'[redacted]');
    }
    return diagnosticClip(url.toString(),diagnosticLimits.text);
  }catch{return '[unavailable URL]';}
}
function diagnosticText(value,limit=diagnosticLimits.text){
  const text=String(value??'')
    .replace(/https?:\/\/[^\s<>"'`]+/g,value=>diagnosticUrl(value))
    .replace(/\b(authorization|cookie)\s*:[^\r\n]*/gi,'$1: [redacted]')
    .replace(/\b((?:password|secret|signature|api[_-]?key|(?:csrf|access|refresh|session)[_-]?(?:token|id)?|token)\s*[:=]\s*)(?:Bearer\s+)?[^\s,;&]+/gi,'$1[redacted]');
  return diagnosticClip(text,limit);
}
function diagnosticError(error){
  return {name:diagnosticText(error?.name||'Error',120),message:diagnosticText(error?.message??error),stack:diagnosticText(error?.stack||'',diagnosticLimits.stack)};
}
function recordDiagnostic(page,kind,data={}){
  const event={sequence:++diagnosticSequence,elapsed_ms:Date.now()-diagnosticStarted,page,kind,...data};
  const bytes=Buffer.byteLength(JSON.stringify(event));
  if(bytes>diagnosticLimits.bytes){diagnosticDropped++;return;}
  while(diagnosticEvents.length&&(diagnosticEvents.length>=diagnosticLimits.events||diagnosticBytes+bytes>diagnosticLimits.bytes)){
    diagnosticBytes-=Buffer.byteLength(JSON.stringify(diagnosticEvents.shift()));diagnosticDropped++;
  }
  diagnosticEvents.push(event);diagnosticBytes+=bytes;
}
function diagnosticSnapshot(){
  return {version:1,started_at:new Date(diagnosticStarted).toISOString(),limits:diagnosticLimits,
    retained_events:diagnosticEvents.length,retained_event_bytes:diagnosticBytes,dropped_events:diagnosticDropped,events:diagnosticEvents};
}
async function boundedDiagnostic(stage,operation,timeout=30000){
  let timer;
  try{
    return await Promise.race([Promise.resolve().then(operation),new Promise((_resolve,reject)=>{
      timer=setTimeout(()=>reject(new Error('Browser diagnostic timed out: '+stage)),timeout);
    })]);
  }finally{clearTimeout(timer);}
}
// Install before navigation. All held-document work runs in native tasks;
// reporting never awaits the driver's evaluate-based binding return delivery.
function armPerformanceReloadProbe(expected,completedCycle){
  const capturedDocument=document,observer=window.__vp3PerformanceNative,lifecycle=window.__vp3AttentionLifecycle;
  const nativeFetch=window.fetch,barrierHeader='X-VP3-Performance-Barrier';
  const barrier={selected:false,resolved:false,error:null};
  let barrierFetch;
  let finished=false,completed=false,started=false,deadlineTimer;
  function currentDocument(){
    if(!observer||!lifecycle||typeof lifecycle.tick!=='function'||document!==capturedDocument
      ||window.__vp3PerformanceNative!==observer||window.__vp3AttentionLifecycle!==lifecycle
      ||observer.documentId!==expected.document_id||document.hidden
      ||observer.snapshot().records.some(row=>row.document_id===expected.document_id&&row.kind==='pagehide'))
      throw new Error('The retained Performance probe document is no longer current');
    return observer;
  }
  function current(){
    if(finished)throw new Error('The retained Performance probe document is no longer current');
    return currentDocument();
  }
  const send=(stage,data={})=>{
    const sequence=observer.record('marker',{name:'reload-probe-'+stage,window_id:expected.id,mode:expected.mode});
    if(stage==='result'||stage==='failure')data.journal=observer.snapshot();
    const delivery=window.__vp3PerformanceReloadProbeReport({stage,sequence,window_id:expected.id,mode:expected.mode,
      document_id:expected.document_id,...data});
    // This catch belongs only to the test's transport. Its durable failure is
    // fatal at the original final error gate; application promises are untouched.
    void Promise.resolve(delivery).catch(error=>observer.record('marker',{name:'reload-probe-transport-failed',
      window_id:expected.id,message:String(error?.message||error).slice(0,2048)}));
  };
  const dispose=()=>{
    clearTimeout(deadlineTimer);window.removeEventListener('beforeunload',beforeUnload);
    if(barrierFetch&&window.fetch===barrierFetch)window.fetch=nativeFetch;
  };
  const fail=error=>{
    if(finished)return;
    finished=true;dispose();
    send('failure',{error:{name:String(error?.name||'Error'),message:String(error?.message||error)}});
  };
  function waitFor(predicate){
    const deadline=Date.now()+30000;
    return new Promise((resolve,reject)=>{
      const poll=()=>{try{
        current();const value=predicate();
        if(value){resolve(value);return;}
        if(Date.now()>=deadline)throw new Error('The retained Performance probe condition timed out');
        setTimeout(poll,100);
      }catch(error){reject(error);}};
      poll();
    });
  }
  async function run(){
    // The exact pre-navigation poll response is released by the driver only
    // after it owns the real document request. No driver return is awaited.
    const barrier_cycle=await waitFor(()=>{
      if(barrier.error)throw barrier.error;
      if(!barrier.resolved)return false;
      const cycle=completedCycle(barrier.owner_tick_id-1);
      return cycle&&cycle.tick_id===barrier.owner_tick_id&&cycle.read_ids.includes(barrier.read_id)?cycle:false;
    });
    const barrier_witness={read_id:barrier.read_id,read_sequence:barrier.read_sequence,owner_tick_id:barrier.owner_tick_id,
      response_sequence:barrier.response_sequence,status:barrier.status,owner_finished_sequence:barrier_cycle.finished_sequence};
    send('barrier-complete',{barrier:barrier_witness});
    current();const before=lifecycle.reads;
    const pending={api:Boolean(window.navigation),navigations:lifecycle.navigations,navigationType:lifecycle.navigationType||null,
      trusted:lifecycle.trusted===true,sameDocument:lifecycle.sameDocument??null,hasSignal:lifecycle.hasSignal===true,hidden:document.hidden};
    // Match native interval invocation; do not handle or await its promise.
    const cycleAfter=observer.record('marker',{name:'reload-probe-cycle-start',window_id:expected.id});
    void lifecycle.tick();pending.reads=lifecycle.reads-before;
    send('held',{pending});
    const fulfilled_cycle=await waitFor(()=>completedCycle(cycleAfter));
    send('cycle',{fulfilled_cycle});
    send('before-stop');
    // Publish the one-way cutoff before the task that calls Stop. No binding
    // return/acknowledgment is required to let the surviving document run.
    await new Promise(resolve=>setTimeout(resolve,0));
    current();window.stop();current();
    const stop_sequence=observer.record('marker',{name:'stop-complete',window_id:expected.id});
    send('stopped',{stop_sequence});
    void lifecycle.tick();
    await waitFor(()=>{
      const rows=observer.snapshot().records;
      return rows.some(start=>start.kind==='fetch-start'&&start.sequence>stop_sequence&&start.document_id===observer.documentId
        &&start.method==='GET'&&start.action==='attention'&&rows.some(end=>end.kind==='fetch-resolved'&&end.id===start.id&&end.document_id===start.document_id&&end.status===200));
    });
    current();
    const close_sequence=observer.record('marker',{name:'reload-window-close',window_id:expected.id});
    completed=true;
    send('result',{pending,fulfilled_cycle,barrier:barrier_witness,stop_sequence,same_document:observer.documentId===expected.document_id&&!document.hidden,
      close_sequence});
    finished=true;dispose();
  }
  function beforeUnload(event){
    if(started||finished)return;
    started=true;
    try{
      current();
      if(event.isTrusted!==true)throw new Error('The Performance probe requires a native beforeunload event');
      send('beforeunload',{trusted:true});
      setTimeout(()=>{void run().catch(fail);},0);
    }catch(error){fail(error);}
  }
  current();
  if(typeof window.__vp3PerformanceReloadProbeReport!=='function')throw new Error('The Performance probe bridge is unavailable');
  window.addEventListener('beforeunload',beforeUnload,{once:true});
  deadlineTimer=setTimeout(()=>fail(new Error('The in-document Performance reload probe timed out')),30000);
  const probe={
    verifySurvived(documentId){
      if(!completed||documentId!==expected.document_id||window.__vp3PerformanceReloadProbe!==probe)
        throw new Error('The completed Performance probe is unavailable');
      currentDocument();
      return {document_id:observer.documentId,same_document:true};
    },
    cancel(){finished=true;dispose();return {window_id:expected.id,barrier_selected:barrier.selected};}
  };
  window.__vp3PerformanceReloadProbe=probe;
  // Correlate one existing authorized polling read without adding a fetch or
  // changing its URL, method, credentials, signal, body or application result.
  barrierFetch=function(input,options){
    let headers,owner;
    if(!barrier.selected&&!finished)try{
      const url=new URL(input instanceof Request?input.url:input,location.href),cfg=window.STONEFELLOW_CHAT||{};
      const method=String(options?.method||(input instanceof Request?input.method:'GET')).toUpperCase();
      const keys=[...url.searchParams.keys()];
      headers=new Headers(options?.headers||(input instanceof Request?input.headers:undefined));
      const rows=observer.snapshot().records;
      const active=rows.filter(row=>row.kind==='attention-tick-start'&&row.document_id===observer.documentId
        &&!rows.some(done=>['attention-tick-finished','attention-tick-rejected'].includes(done.kind)&&done.document_id===row.document_id&&done.tick_id===row.sequence));
      if(method==='GET'&&url.origin===location.origin&&url.pathname==='/api/_fixture-notifications.php'
        &&new Set(keys).size===keys.length&&keys.every(key=>['action','agent_id','after_id','scope'].includes(key))
        &&url.searchParams.get('action')==='attention'&&Number(url.searchParams.get('agent_id'))===Number(cfg.agentId)
        &&/^\d+$/.test(url.searchParams.get('after_id')||'')&&['','connection_activations','profile_orders','profile'].includes(url.searchParams.get('scope')||'')
        &&typeof cfg.workingAttentionBinding==='string'&&cfg.workingAttentionBinding.length>0
        &&headers.get('X-VP3-Working-Attention')===cfg.workingAttentionBinding&&active.length===1)owner=active[0];
    }catch{}
    if(!owner)return nativeFetch.call(this,input,options);
    barrier.selected=true;barrier.owner_tick_id=owner.sequence;
    headers.set(barrierHeader,expected.id);
    const before=observer.snapshot().sequence;
    const response=nativeFetch.call(this,input,{...options,headers});
    if(window.fetch===barrierFetch)window.fetch=nativeFetch;
    try{
      const starts=observer.snapshot().records.filter(row=>row.kind==='fetch-start'&&row.sequence>before&&row.document_id===observer.documentId);
      if(starts.length!==1||starts[0].method!=='GET'||starts[0].action!=='attention'||!starts[0].bound||!starts[0].agent_matches)
        throw new Error('The exact authorized polling read could not be identified');
      barrier.read_id=starts[0].id;barrier.read_sequence=starts[0].sequence;
      send('barrier-selected',{barrier:{read_id:barrier.read_id,read_sequence:barrier.read_sequence,owner_tick_id:barrier.owner_tick_id,url:starts[0].url}});
    }catch(error){barrier.error=error;}
    // Return the derived chain, including the same rejection. The probe's
    // observation must not suppress a missing application rejection handler.
    return response.then(value=>{
      const end=observer.snapshot().records.find(row=>row.kind==='fetch-resolved'&&row.document_id===observer.documentId&&row.id===barrier.read_id);
      if(value.status!==200||!end||end.status!==200)barrier.error=new Error('The original authorized polling response was not200');
      barrier.status=value.status;barrier.response_sequence=end?.sequence;barrier.resolved=true;
      return value;
    },error=>{barrier.error=error;throw error;});
  };
  window.fetch=barrierFetch;
  void lifecycle.tick();
  return {document_id:expected.document_id,armed:true};
}
function writeFailureDiagnostic(error){
  try{
    writeFileSync(join(artifacts,'failure.json'),JSON.stringify({browser:browserName,checks,screenshots,error:diagnosticError(error),
      page_error_count:rawDriverErrors.length,page_errors:rawDriverErrors,native_journals:nativeJournals,reload_windows:reloadWindows,runtime_error_gate:runtimeErrorGate,diagnostics:diagnosticSnapshot()},null,2)+'\n');
  }catch(diagnosticFailure){console.error('Unable to save browser failure diagnostics: '+diagnosticText(diagnosticFailure?.message));}
}
async function observePage(page,label,application=true){
  const observed={label,activeWindow:null,childAttached:false};observedPages.set(page,observed);
  if(application)applicationPages.push(label);
  page.on('frameattached',frame=>{if(frame!==page.mainFrame()){observed.childAttached=true;recordDiagnostic(label,'unexpected-child-frame');}});
  const requestId=request=>{
    if(!diagnosticRequests.has(request))diagnosticRequests.set(request,++diagnosticRequestSequence);
    return diagnosticRequests.get(request);
  };
  page.on('pageerror',error=>{
    const raw={label,window_id:observed.activeWindow?.id||null,reload_request_observed:observed.activeWindow?.request_observed===true,url:diagnosticUrl(page.url()),error:diagnosticError(error)};
    rawDriverErrors.push(raw);recordDiagnostic(label,'pageerror',raw);
  });
  page.on('console',message=>{
    if(['error','warning'].includes(message.type()))recordDiagnostic(label,'console',{level:message.type(),url:diagnosticUrl(page.url()),text:diagnosticText(message.text())});
  });
  page.on('request',request=>{
    if(observed.activeWindow&&request.isNavigationRequest()&&request.frame()===page.mainFrame()&&request.method()==='GET'&&diagnosticUrl(request.url())===observed.activeWindow.reload_url){
      observed.activeWindow.request_observed=true;observed.activeWindow.request_url=diagnosticUrl(request.url());
    }
    recordDiagnostic(label,'request',{request_id:requestId(request),url:diagnosticUrl(request.url()),method:request.method(),resource_type:request.resourceType(),navigation:request.isNavigationRequest()});
  });
  page.on('response',response=>recordDiagnostic(label,'response',{request_id:requestId(response.request()),url:diagnosticUrl(response.url()),status:response.status()}));
  page.on('requestfinished',request=>recordDiagnostic(label,'requestfinished',{request_id:requestId(request),url:diagnosticUrl(request.url())}));
  page.on('requestfailed',request=>recordDiagnostic(label,'requestfailed',{request_id:requestId(request),url:diagnosticUrl(request.url()),error:diagnosticText(request.failure()?.errorText)}));
  page.on('framenavigated',frame=>{if(frame===page.mainFrame()){
    if(observed.activeWindow){observed.activeWindow.committed=true;observed.activeWindow=null;}
    recordDiagnostic(label,'navigation',{url:diagnosticUrl(frame.url())});
  }});
  page.on('close',()=>recordDiagnostic(label,'close'));
  page.on('crash',()=>recordDiagnostic(label,'crash'));
  await page.exposeBinding('__vp3PerformanceDiagnostic',(_source,event)=>{
    recordDiagnostic(label,'document',{event:diagnosticText(event?.event,40),url:diagnosticUrl(event?.url),
      browser_time_ms:Number(event?.time)||0,document_origin_ms:Number(event?.origin)||0,
      hidden:event?.hidden===true,ready_state:diagnosticText(event?.readyState,40),persisted:event?.persisted===true});
  });
  await page.addInitScript(()=>{
    const observe=event=>{
      // A closing document can discard the diagnostic binding. Observing it
      // must not create a rejection or interfere with the actual page event.
      try{
        const report=window.__vp3PerformanceDiagnostic;
        if(typeof report!=='function')return;
        void Promise.resolve(report({event:event.type,url:location.href,time:Date.now(),origin:performance.timeOrigin,
          hidden:document.hidden,readyState:document.readyState,persisted:event.persisted===true})).catch(()=>{});
      }catch{}
    };
    window.addEventListener('pagehide',observe,{capture:true});
    window.addEventListener('pageshow',observe,{capture:true});
    document.addEventListener('visibilitychange',observe,{capture:true});
    document.addEventListener('DOMContentLoaded',observe,{once:true});
  });
  await page.addInitScript(installPerformanceNativeObserver,{key:'__vp3_performance_native_v1:'+label,label});
}
async function flushNative(page){
  const observed=observedPages.get(page);
  nativeJournals[observed.label]=await page.evaluate(()=>window.__vp3PerformanceNative?.snapshot()||null);
  if(nativeJournals[observed.label])nativeJournals[observed.label].frame_free=!observed.childAttached&&page.frames().length===1;
  return nativeJournals[observed.label];
}
async function openReloadWindow(page,mode){
  const observed=observedPages.get(page),id='reload-'+(reloadWindows.length+1);
  const captured=await page.evaluate(({id,mode})=>{
    const observer=window.__vp3PerformanceNative;
    return {document_id:observer.documentId,reload_url:location.href,open_sequence:observer.record('marker',{name:'reload-window-open',window_id:id,mode,reload_url:location.href})};
  },{id,mode});
  const window={id,label:observed.label,mode,...captured,close_sequence:null,request_observed:false};
  reloadWindows.push(window);observed.activeWindow=window;return window;
}
async function closeReloadWindow(page,window){
  window.close_sequence=await page.evaluate(id=>window.__vp3PerformanceNative.record('marker',{name:'reload-window-close',window_id:id}),window.id);
  await flushNative(page);observedPages.get(page).activeWindow=null;
}
const equal=(a,b,label)=>{assert.deepEqual(a,b,label);checks++;evidence.push(label);};
const ok=(a,label)=>{assert.ok(a,label);checks++;evidence.push(label);};
const launch={headless:true};
if(browserName==='chromium'&&process.env.MUSIC_PERFORMANCE_CHROMIUM_EXECUTABLE)launch.executablePath=process.env.MUSIC_PERFORMANCE_CHROMIUM_EXECUTABLE;
const count=async table=>Number((await f.rows('SELECT COUNT(*) AS n FROM '+table))[0].n);
const query='Show my artist performance for workspace 330 for the last 7 days';
const plan={operation:'music_performance_read',ids:['music.performance.read'],workspace_id:330,view:'dated',period:'7d',timezone:'America/Phoenix',channel:'all',traffic:'audience'};
const ready=page=>page.waitForFunction(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87?.isReady?.());
const cardReady=page=>page.waitForFunction(()=>document.querySelector('.vp3-music-performance')?.dataset.performanceState==='ready');
const send=async(page,text)=>{await page.locator('#chatInput').fill(text);await page.locator('#sendChatButton').click();};
const capture=async(page,name)=>{await page.screenshot({path:join(artifacts,name),fullPage:false});screenshots.push(name);};
const geometry=async(page,card,label)=>{
  const result=await card.evaluate(node=>({viewport:innerWidth,documentWidth:document.documentElement.scrollWidth,
    cardWidth:node.getBoundingClientRect().width,cardScroll:node.scrollWidth,cardClient:node.clientWidth,
    controls:[...node.querySelectorAll('button,.vp3-performance-actions>a,summary,.vp3-performance-next>a')].map(n=>({text:n.textContent,height:n.getBoundingClientRect().height}))}));
  ok(result.documentWidth<=result.viewport+1,label+' has no document horizontal overflow');
  ok(result.cardScroll<=result.cardClient+1,label+' wraps report content within the card');
  ok(result.cardWidth>=Math.min(280,result.viewport-70),label+' report occupies the content column rather than the avatar column');
  ok(result.controls.every(x=>x.height>=44),label+' controls and disclosures have44px targets');
  evidence.push({label,geometry:result});
};
try{
  await f.plan(query,plan);
  browser=await playwright[browserName].launch(launch);
  const context=await browser.newContext({viewport:{width:1440,height:1000},timezoneId:'America/Phoenix'}),page=await context.newPage();
  await observePage(page,'original-chat');
  // Positive controls run in a separate same-origin document. They remain in
  // the evidence; application errors are never cleared to make controls pass.
  const controls=await context.newPage();await observePage(controls,nativeControls.label,false);
  await controls.goto(f.base+'/health');
  await controls.evaluate(message=>{setTimeout(()=>{throw new Error(message);},0);},nativeControls.message);
  await controls.waitForFunction(()=>window.__vp3PerformanceNative.snapshot().records.some(record=>record.kind==='native-error'));
  await controls.evaluate(message=>{void Promise.reject(new Error(message));},nativeControls.message);
  await controls.waitForFunction(()=>window.__vp3PerformanceNative.snapshot().records.some(record=>record.kind==='native-unhandled-rejection'));
  const failedControlRead=f.base+'/api/_fixture-notifications.php?native-control=1';
  await controls.route(failedControlRead,route=>route.abort('failed'));
  await controls.evaluate(url=>{void fetch(url);},failedControlRead);
  await controls.waitForFunction(()=>window.__vp3PerformanceNative.snapshot().records.filter(record=>record.kind==='native-unhandled-rejection').length===2);
  const controlRecords=(await flushNative(controls)).records;
  ok(controlRecords.some(record=>record.kind==='native-error'&&record.message.includes(nativeControls.message)),'Native ErrorEvent observer detects a real thrown error even when its text resembles a network diagnostic');
  ok(controlRecords.some(record=>record.kind==='native-unhandled-rejection'&&record.message===nativeControls.message),'Native rejection observer detects a real uncaught rejection with network-looking text');
  ok(controlRecords.some(record=>record.kind==='fetch-rejected')&&controlRecords.filter(record=>record.kind==='native-unhandled-rejection').length===2,'Fetch observation preserves an unhandled native rejection through its returned chain');
  await controls.close();
  const requests=[],turns=[];
  page.on('request',r=>{if(new URL(r.url()).pathname===performanceRoute&&r.method()==='POST')requests.push(r.postDataJSON());});
  page.on('response',async r=>{if(r.url().includes('/api/chat-v236.php')&&r.request().postDataJSON()?.action==='send'){try{turns.push(await r.json());}catch{}}});
  equal((await page.goto(f.base+'/chat.php?conversation_id=14')).status(),200,'Actual Chat shell opens');await ready(page);
  const before=await count('chat_messages');await send(page,query);await cardReady(page);
  const card=page.locator('.vp3-music-performance').last();
  await page.waitForFunction(()=>document.querySelector('.vp3-performance-status')?.textContent.includes('Last report'));
  equal(await card.locator('.vp3-performance-metrics strong').allTextContents(),['3','45 s','50%','3'],'Actual typed Chat card shows the canonical native/provider metrics');
  equal(await count('chat_messages'),before+2,'The composer creates one original user/assistant turn');
  equal(requests.filter(x=>x.action==='review').length,1,'One visible live card acknowledges its original display proof');
  const live=turns.find(x=>x.music_performance_v1),report=live.music_performance_v1;
  equal((await f.latest()).reference,report.reference,'The visible result becomes the exact Last report');
  ok((await card.textContent()).includes('no percentage baseline')&&(await card.textContent()).includes('preceding period'),'Comparison includes an honest zero baseline');
  ok(!(await page.locator('.message.assistant').last().locator('.message-text').textContent()).includes('qualified listens'),'Revocable report figures live only inside the canonical card');
  for(const field of ['PRIVATE RIGHTS','private@example.test','PRIVATE-QUERY'])ok(!(await card.textContent()).includes(field),'Card omits private evidence '+field);
  const nativeLink=new URL(await card.locator('.vp3-performance-actions a').getAttribute('href'));
  for(const [key,value] of Object.entries(report.selectors))if(key!=='workspace_id')equal(nativeLink.searchParams.get(key),String(value),'Native action preserves '+key);
  const top=(await f.json('/api/agent-top-of-mind-v1.php?agent_id=7&conversation_id=14&scope=chat',undefined,{'X-VP3-Working-Attention':f.binding})).data;
  equal(top.ok,true,'Actual Top of Mind controller accepts the current owner/Agent/Chat');
  equal(top.state.music_performance_v1.reference,report.reference,'Top of Mind projects the exact reviewed report');
  equal(top.state.music_performance_v1.music_performance_review_v1,undefined,'Top of Mind history never supplies new display proof');
  await page.evaluate(()=>{
    const cfg=window.STONEFELLOW_CHAT;
    window.STONEFELLOW_NOTIFICATION_DRAWER={endpoint:'/api/_fixture-notifications.php',topOfMindEndpoint:'/api/agent-top-of-mind-v1.php',
      userId:cfg.userId,agentId:cfg.agentId,csrf:cfg.csrf,workingAttentionBinding:cfg.workingAttentionBinding};
    const menu=document.createElement('div');menu.id='chatNotificationMenu';
    const button=document.createElement('button');button.id='chatNotificationButton';button.type='button';button.className='chat-icon-button';button.textContent='○';button.setAttribute('aria-label','Activity Center');menu.append(button);
    const actions=document.createElement('div');actions.className='chat-topbar-actions';
    const profile=document.createElement('div');profile.id='chatProfileMenu';actions.append(menu,profile);document.querySelector('.chat-topbar').append(actions);
    // Retain the actual scheduled callback and count attempted reads; every
    // timer and fetch still delegates to its native implementation unchanged.
    const nativeInterval=window.setInterval,nativeFetch=window.fetch;
    const lifecycle=window.__vp3AttentionLifecycle={tick:null,reads:0,navigations:0,aborted:false};
    window.setInterval=function(callback,delay,...args){
      if(delay!==5000)return nativeInterval.call(this,callback,delay,...args);
      const observed=()=>{
        const tickId=window.__vp3PerformanceNative.record('attention-tick-start');
        return Promise.resolve(callback(...args)).then(value=>{
          window.__vp3PerformanceNative.record('attention-tick-finished',{tick_id:tickId});return value;
        },error=>{window.__vp3PerformanceNative.record('attention-tick-rejected',{tick_id:tickId});throw error;});
      };
      lifecycle.tick=observed;return nativeInterval.call(this,observed,delay);
    };
    window.fetch=function(input,...args){
      const url=new URL(input instanceof Request?input.url:input,location.href);
      if(url.pathname==='/api/_fixture-notifications.php'&&url.searchParams.get('action')==='attention')lifecycle.reads++;
      return nativeFetch.call(this,input,...args);
    };
    const navigate=event=>{
      if(event.destination?.sameDocument!==false)return;
      lifecycle.navigations++;lifecycle.aborted=false;
      lifecycle.navigationType=event.navigationType;
      lifecycle.trusted=event.isTrusted;
      lifecycle.sameDocument=event.destination.sameDocument;
      lifecycle.hasSignal=typeof event.signal?.addEventListener==='function';
      event.signal?.addEventListener('abort',()=>{lifecycle.aborted=true;},{once:true});
    };
    window.navigation?.addEventListener('navigate',navigate);
    lifecycle.restoreInterval=()=>{window.setInterval=nativeInterval;};
    lifecycle.restore=()=>{window.fetch=nativeFetch;window.navigation?.removeEventListener('navigate',navigate);};
  });
  for(const file of ['agent-top-of-mind-v1.css','chat-notifications-drawer-v240.css'])await page.addStyleTag({url:f.base+'/'+file});
  await page.addScriptTag({url:f.base+'/chat-notifications-drawer-v240.js'});
  await page.waitForFunction(()=>typeof window.__vp3AttentionLifecycle?.tick==='function');
  await page.evaluate(()=>window.__vp3AttentionLifecycle.restoreInterval());
  await page.addScriptTag({url:f.base+'/agent-top-of-mind-v1.js'});

  for(const [width,height,label] of [[1440,1000,'desktop'],[390,844,'phone390'],[320,700,'phone320']]){
    await page.setViewportSize({width,height});await card.evaluate(n=>n.scrollIntoView({block:'start'}));await geometry(page,card,label);
    await capture(page,'report-'+label+'.png');
    await card.getByText('Source-page activity (2)',{exact:true}).click();
    await card.getByText('Source-page activity (2)',{exact:true}).scrollIntoViewIfNeeded();
    ok((await card.textContent()).includes('Registered site · reported page'),label+' states reported source-page provenance');
    await capture(page,'sources-'+label+'.png');
    await card.getByText('Source-page activity (2)',{exact:true}).click();
    const action=card.locator('[data-performance-refresh]');await action.scrollIntoViewIfNeeded();
    await card.locator('.vp3-performance-actions a').focus();await page.keyboard.press('Tab');
    equal(await action.evaluate(n=>document.activeElement===n),true,label+' actual Tab navigation reaches Refresh');
    const hit=await action.evaluate(n=>{const r=n.getBoundingClientRect(),p=document.elementFromPoint(r.left+r.width/2,r.top+r.height/2);return n===p||n.contains(p);});
    ok(hit,label+' Refresh is clear of the fixed composer and header');
    equal(await action.evaluate(n=>getComputedStyle(n).outlineStyle),'solid',label+' keyboard focus remains visible');
    const reviews=requests.filter(x=>x.action==='review').length;
    await page.evaluate(()=>window.STONEFELLOW_NOTIFICATION_CENTER.openBrain());
    const last=page.locator('[aria-label="Last music performance report"]');await last.waitFor();await last.scrollIntoViewIfNeeded();
    ok((await last.textContent()).includes('3 qualified listens')&&(await last.textContent()).includes('America/Phoenix'),label+' Last report states captured metrics and reporting timezone');
    ok(await last.evaluate(n=>n.scrollWidth<=n.clientWidth+1),label+' Last report wraps within its drawer');
    ok(await last.getByRole('button',{name:'Open saved report'}).evaluate(n=>n.getBoundingClientRect().height>=44),label+' Last report has a44px action');
    await page.locator('#chatNotificationDrawer').screenshot({path:join(artifacts,'top-of-mind-'+label+'.png')});screenshots.push('top-of-mind-'+label+'.png');
    await last.getByRole('button',{name:'Open saved report'}).click();await cardReady(page);
    await page.waitForFunction(()=>['#chatNotificationDrawer','.chat-notification-drawer-backdrop'].every(selector=>{
      const node=document.querySelector(selector),style=node&&getComputedStyle(node);
      return node?.hidden&&style.display==='none'&&!node.classList.contains('open')
        &&(selector!=='.chat-notification-drawer-backdrop'||Number(style.opacity)===0)
        &&node.getAnimations().every(animation=>animation.playState!=='running');
    }));
    equal(requests.filter(x=>x.action==='review').length,reviews,label+' Top of Mind rediscovery reads without a new acknowledgment');
  }
  await card.locator('[data-performance-refresh]').scrollIntoViewIfNeeded();await capture(page,'actions-phone320.png');

  // The server commits the refresh but its response is lost. A retry must use
  // the same frozen UUID/selectors, never create a second report generation.
  await f.rows('UPDATE music_listening_sessions_v1 SET accepted_played_ms=0 WHERE session_id=3301');
  const snapshots=await count('music_performance_snapshots_v1');let dropped=false;
  await page.route('**'+performanceRoute,async route=>{const body=route.request().postDataJSON();
    if(body.action==='report'&&!dropped){dropped=true;await route.fetch();await route.abort('failed');}else await route.continue();});
  await card.locator('[data-performance-refresh]').click();await card.getByRole('button',{name:'Retry refresh',exact:true}).waitFor();
  equal(await card.locator('.vp3-performance-metrics strong').allTextContents(),['3','45 s','50%','3'],'Uncertain refresh keeps explicitly labeled earlier evidence');
  equal(await count('music_performance_snapshots_v1'),snapshots+1,'Lost response already committed one canonical new report');
  await capture(page,'refresh-retry-phone320.png');
  await card.getByRole('button',{name:'Retry refresh',exact:true}).click();
  await page.waitForFunction(()=>document.querySelector('.vp3-performance-metrics strong')?.textContent==='2');
  const refreshRequests=requests.filter(x=>x.action==='report');equal(refreshRequests.length,2,'One refresh and one explicit recovery request');
  equal(refreshRequests[0],refreshRequests[1],'Recovery resends exact original UUID, current scope and selectors');
  equal(await count('music_performance_snapshots_v1'),snapshots+1,'Recovery does not duplicate the committed snapshot');
  await page.unroute('**'+performanceRoute);

  // Both reload paths leave the existing document active until pagehide. A
  // provisional reload may reject its fetches, which the real polling code
  // must handle, and Stop must leave polling usable without an abort event.
  // After proving native Stop and recovery, teardown aborts the fixture-owned
  // withheld request instead of continuing it into a replacement document.
  // The original history page.reload remains below.
  async function heldReloadProbe(mode){
    const heldDocument=url=>url.origin===f.base&&url.pathname==='/chat.php';
    const attentionUrl=url=>url.origin===f.base&&url.pathname==='/api/_fixture-notifications.php';
    const barrierHeader='x-vp3-performance-barrier';
    let releaseDocument,documentHandled=null,heldNavigationError=null,reloadWindow=null,navigation=null,bridge=null,pageBinding='';
    let enterDocument,documentRequest=null,releaseBarrier,enterBarrier,selectBarrier,captureBarrier;
    let barrierHandled=null,barrierRequest=null,barrierSelection=null,barrierResponse=null,barrierWitness=null,barrierError=null,barrierReleased=false;
    let probeSucceeded=false;
    let completeProbe,bridgeError=null,bridgeSequence=0,bridgePhase=0;
    const probeCompletion=new Promise(resolve=>{completeProbe=resolve;});
    const phases=['barrier-selected','beforeunload','barrier-complete','held','cycle','before-stop','stopped','result'];
    const stage=name=>recordDiagnostic('original-chat','navigation-stage',{mode,window_id:reloadWindow?.id||null,stage:name});
    const bounded=(name,operation,timeout=30000)=>{stage(name);return boundedDiagnostic(mode+': '+name,operation,timeout);};
    const documentReleased=new Promise(resolve=>{releaseDocument=resolve;});
    const documentEntered=new Promise(resolve=>{enterDocument=resolve;});
    const barrierEntered=new Promise(resolve=>{enterBarrier=resolve;});
    const barrierSelected=new Promise(resolve=>{selectBarrier=resolve;});
    const barrierCaptured=new Promise(resolve=>{captureBarrier=resolve;});
    const barrierRelease=new Promise(resolve=>{releaseBarrier=resolve;});
    const attentionPassHandlers=[];
    const ownedRequestId=request=>{
      if(!diagnosticRequests.has(request))diagnosticRequests.set(request,++diagnosticRequestSequence);
      return diagnosticRequests.get(request);
    };
    const holdDocument=route=>{
      if(documentHandled){
        const error=new Error('The Performance probe intercepted more than one document request');
        bridgeError??=error;completeProbe({error});
        documentHandled=Promise.all([documentHandled,route.abort('aborted').then(()=>error,abortError=>abortError)])
          .then(results=>results.find(Boolean)||error);
        return documentHandled.then(()=>{});
      }
      documentRequest=route.request();
      documentHandled=(async()=>{
        assert.equal(documentRequest.isNavigationRequest(),true);assert.equal(documentRequest.frame(),page.mainFrame());
        assert.equal(documentRequest.method(),'GET');assert.equal(documentRequest.url(),reloadWindow.reload_url);
        await documentReleased;
        recordDiagnostic('original-chat','fixture-document-teardown',{mode,window_id:reloadWindow?.id||null,
          operation:'abort',native_stop_and_recovery_proved:probeSucceeded});
        await route.abort('aborted');
      })().then(()=>null,error=>error);
      recordDiagnostic('original-chat','owned-document-intercepted',{mode,window_id:reloadWindow?.id||null,request_id:ownedRequestId(documentRequest)});
      enterDocument({request:documentRequest});
      return documentHandled.then(()=>{});
    };
    const holdAttention=route=>{
      const request=route.request(),tag=request.headers()[barrierHeader];
      if(!tag){
        const handled=route.continue().then(()=>null,error=>{
          barrierError??=error;completeProbe({error});
          recordDiagnostic('original-chat','navigation-pass-through-failed',{mode,error:diagnosticError(error)});return error;
        });
        attentionPassHandlers.push(handled);return handled.then(()=>{});
      }
      if(barrierHandled){
        const error=new Error('The Performance probe selected more than one polling request');
        barrierError??=error;completeProbe({error});
        barrierHandled=Promise.all([barrierHandled,route.abort('aborted').then(()=>error,abortError=>abortError)])
          .then(results=>results.find(Boolean)||error);
        return barrierHandled.then(()=>{});
      }
      barrierRequest=request;enterBarrier({request});
      barrierHandled=(async()=>{
        let response,settled=false;
        try{
          assert.equal(tag,reloadWindow.id);assert.equal(request.frame(),page.mainFrame());assert.equal(request.method(),'GET');
          const url=new URL(request.url()),keys=[...url.searchParams.keys()];
          assert.ok(attentionUrl(url));assert.equal(new Set(keys).size,keys.length);
          assert.ok(keys.every(key=>['action','agent_id','after_id','scope'].includes(key)));
          assert.equal(url.searchParams.get('action'),'attention');assert.equal(url.searchParams.get('agent_id'),'7');
          assert.match(url.searchParams.get('after_id')||'',/^\d+$/);assert.ok(['','connection_activations','profile_orders','profile'].includes(url.searchParams.get('scope')||''));
          assert.equal(request.headers()['x-vp3-working-attention']===pageBinding,true,
            'The tagged polling request matches the current original-page binding');
          response=await route.fetch({timeout:30000,maxRedirects:0});
          const body=await response.body();assert.equal(response.status(),200);assert.ok(body.length<=1048576);
          let data;try{data=JSON.parse(body.toString('utf8'));}catch{throw new Error('The original polling response was not valid JSON');}
          assert.equal(data?.ok,true);assert.notEqual(data.complete,false);
          barrierResponse={request_id:ownedRequestId(request),url:diagnosticUrl(request.url()),status:200,
            body_bytes:body.length,body_sha256:createHash('sha256').update(body).digest('hex'),auth_matches:true};
          recordDiagnostic('original-chat','barrier-response-captured',{mode,window_id:reloadWindow.id,...barrierResponse});
          captureBarrier({response:barrierResponse});
          const decision=await barrierRelease;
          if(decision==='fulfill'){
            assert.equal(barrierReleased,true);assert.ok(documentHandled&&documentRequest);
            assert.equal(reloadWindow.request_observed,true);assert.equal(reloadWindow.request_url,reloadWindow.reload_url);
            await route.fulfill({response});settled=true;
            recordDiagnostic('original-chat','barrier-response-fulfilled',{mode,window_id:reloadWindow.id,...barrierResponse});
          }else{await route.abort('aborted');settled=true;}
        }catch(error){
          if(!settled)try{await route.abort('aborted');}catch(abortError){recordDiagnostic('original-chat','navigation-cleanup',{error:diagnosticError(abortError)});}
          throw error;
        }finally{if(response)await response.dispose();}
      })().then(()=>null,error=>{
        barrierError??=error;captureBarrier({error});completeProbe({error});
        recordDiagnostic('original-chat','navigation-barrier-failed',{mode,error:diagnosticError(error)});return error;
      });
      return barrierHandled.then(()=>{});
    };
    try{
      await bounded('install-document-route',()=>page.route(heldDocument,holdDocument));
      reloadWindow=await bounded('open-reload-window',()=>openReloadWindow(page,mode));
      // The fixture's Node client and browser have different PHP sessions.
      // Capture this page's exact binding privately before arming its tick;
      // never copy the credential into a journal or diagnostic assertion.
      const pageScope=await bounded('capture-current-page-binding',()=>page.evaluate(documentId=>{
        const observer=window.__vp3PerformanceNative,cfg=window.STONEFELLOW_CHAT||{};
        if(document.hidden||observer?.documentId!==documentId)throw new Error('The original Performance page is no longer current');
        return {document_id:observer.documentId,user_id:cfg.userId,agent_id:cfg.agentId,binding:cfg.workingAttentionBinding};
      },reloadWindow.document_id));
      assert.equal(pageScope.document_id,reloadWindow.document_id);assert.equal(pageScope.user_id,1);assert.equal(pageScope.agent_id,7);
      assert.equal(typeof pageScope.binding==='string'&&/^[a-f0-9]{64}$/.test(pageScope.binding),true,'The original page has a current binding');
      pageBinding=pageScope.binding;
      await bounded('install-attention-barrier',()=>page.route(attentionUrl,holdAttention));
      bridge=await bounded('install-probe-bridge',()=>page.exposeBinding('__vp3PerformanceReloadProbeReport',(source,message)=>{
        try{
          assert.equal(source.page,page);assert.equal(source.frame,page.mainFrame());
          assert.equal(message?.window_id,reloadWindow.id);assert.equal(message.document_id,reloadWindow.document_id);assert.equal(message.mode,mode);
          assert.ok(Number.isSafeInteger(message.sequence)&&message.sequence>bridgeSequence);
          bridgeSequence=message.sequence;
          assert.equal(observedPages.get(page).childAttached,false);assert.equal(page.frames().length,1);
          if(message.stage==='failure')throw new Error(message.error?.message||'The in-document Performance probe failed');
          assert.equal(message.stage,phases[bridgePhase++],'The one-way probe phases arrive in native order');
          if(message.stage==='barrier-selected'){
            const value=message.barrier;assert.ok(Number.isSafeInteger(value?.read_id)&&value.read_id>0);
            assert.ok(Number.isSafeInteger(value.owner_tick_id)&&value.owner_tick_id>0&&value.read_sequence>value.owner_tick_id);
            barrierSelection=value;selectBarrier({selection:value});
          }else if(message.stage==='beforeunload')assert.equal(message.trusted,true);
          else{
            assert.equal(reloadWindow.request_observed,true,'The exact main-frame reload request precedes the held probe report');
            assert.equal(reloadWindow.request_url,reloadWindow.reload_url);assert.notEqual(reloadWindow.committed,true);
            assert.equal(barrierReleased,true,'The actual polling response is released only after owned document interception');
          }
          stage('in-document-'+message.stage);
          if(message.stage==='barrier-complete'){
            const value=message.barrier;assert.equal(value.read_id,barrierSelection.read_id);assert.equal(value.read_sequence,barrierSelection.read_sequence);
            assert.equal(value.owner_tick_id,barrierSelection.owner_tick_id);assert.equal(value.status,200);
            assert.ok(value.response_sequence>value.read_sequence&&value.owner_finished_sequence>value.response_sequence);
            barrierWitness=value;recordDiagnostic('original-chat','barrier-native-complete',{mode,window_id:reloadWindow.id,...value});
          }
          if(message.stage==='held')recordDiagnostic('original-chat','navigation-held',{mode,window_id:reloadWindow.id,pending:message.pending});
          // The binding callback handles this report before its return value
          // is delivered by Playwright. The page never awaits that delivery.
          if(message.stage==='before-stop')observedPages.get(page).activeWindow=null;
          if(message.stage==='stopped')reloadWindow.stop_sequence=message.stop_sequence;
          if(message.stage==='result'){
            assert.deepEqual(message.barrier,barrierWitness);
            assert.equal(message.stop_sequence,reloadWindow.stop_sequence);
            reloadWindow.close_sequence=message.close_sequence;
            message.journal.frame_free=!observedPages.get(page).childAttached&&page.frames().length===1;
            nativeJournals[reloadWindow.label]=message.journal;completeProbe({result:message});
          }
        }catch(error){
          bridgeError??=error;recordDiagnostic('original-chat','navigation-bridge-failed',{mode,error:diagnosticError(error)});
          completeProbe({error});
        }
      }));
      // The predicate is serialized unchanged. Arm while the current document
      // is available; no driver evaluation is made during the held navigation.
      const armProbe=new Function('expected',`return (${armPerformanceReloadProbe})(expected,${completedPerformanceAttentionCycle});`);
      const armed=await bounded('arm-outgoing-document',()=>page.evaluate(armProbe,reloadWindow));
      assert.equal(armed.armed,true);assert.equal(armed.document_id,reloadWindow.document_id);
      const prepared=await bounded('capture-original-poll-response',()=>Promise.race([
        Promise.all([barrierSelected,barrierCaptured]).then(([selected,captured])=>captured.error?captured:{...selected,...captured}),
        probeCompletion
      ]));
      if(prepared.error)throw prepared.error;
      assert.equal(prepared.selection,barrierSelection);assert.equal(prepared.response,barrierResponse);
      assert.ok(barrierRequest&&barrierHandled);assert.equal(barrierSelection.url,barrierResponse.url);
      assert.equal(barrierResponse.request_id,ownedRequestId(barrierRequest));
      if(mode==='protocol-control')controlWindowId=reloadWindow.id;
      const requestedDocument=page.waitForRequest(request=>request.isNavigationRequest()&&request.frame()===page.mainFrame()&&heldDocument(new URL(request.url())),{timeout:30000});
      stage('start-navigation');
      navigation=(mode==='protocol-control'?page.reload():page.evaluate(()=>location.reload()))
        .then(()=>({completed:true}),error=>({completed:false,message:diagnosticText(error.message)}));
      const requested=await bounded('await-document-request',()=>requestedDocument);
      const intercepted=await bounded('await-owned-document-interceptor',()=>documentEntered);
      assert.equal(intercepted.request,requested);assert.equal(documentRequest,requested);
      assert.equal(requested.method(),'GET');assert.equal(requested.url(),reloadWindow.reload_url);
      assert.equal(reloadWindow.request_observed,true);assert.equal(reloadWindow.request_url,reloadWindow.reload_url);
      if(bridgeError||barrierError)throw bridgeError||barrierError;
      barrierReleased=true;
      recordDiagnostic('original-chat','barrier-response-release',{mode,window_id:reloadWindow.id,
        document_request_id:ownedRequestId(requested),request_observed:true,document_intercepted:true,
        native_read_id:barrierSelection.read_id,owner_tick_id:barrierSelection.owner_tick_id,...barrierResponse});
      releaseBarrier('fulfill');
      const completion=await bounded('await-in-document-probe',()=>probeCompletion);
      if(completion.error)throw completion.error;
      const {pending:held,fulfilled_cycle:fulfilledCycle,stop_sequence:stopSequence}=completion.result;
      if(mode==='script-control')ok(held.api&&held.navigations===1&&held.navigationType==='reload'&&held.trusted
        &&held.sameDocument===false&&held.hasSignal&&!held.hidden&&fulfilledCycle.read_ids.length>0,
        'A native script reload keeps real attention reads active until actual pagehide');
      else ok(held.api&&held.navigations===0&&!held.hidden&&fulfilledCycle.read_ids.length>0,
        'A held protocol reload records a fulfilled real attention cycle without assuming a Navigation API event');
      equal(completion.result.same_document,true,
        'Stopping '+mode+' proves a new real attention GET200 in the surviving document');
      probeSucceeded=true;
      recordDiagnostic('original-chat','navigation-regression',{mode,window_id:reloadWindow.id,pending:held,barrier:barrierWitness,
        fulfilled_cycle:fulfilledCycle,stop_sequence:stopSequence,canceled:true});
    }catch(error){heldNavigationError=error;recordDiagnostic('original-chat','navigation-probe-failed',{mode,error:diagnosticError(error)});}
    finally{
      stage('release-document');
      releaseDocument();
      if(!barrierReleased)releaseBarrier('abort');
      // A failed early bridge can precede route entry. Join that actual
      // handler before removing interception, so failure cannot release a
      // late request into a replacement document. One deadline bounds both
      // owned routes and cannot hide the original assertion.
      const cleanupErrors=[],deadline=Date.now()+30000;
      const cleanup=(name,operation)=>bounded(name,operation,Math.max(1,deadline-Date.now()));
      let documentJoined=!navigation,barrierJoined=false,probeDisposed=false,barrierExpected=Boolean(barrierSelection||barrierRequest);
      if(!navigation)try{
        const canceled=await cleanup('dispose-unstarted-probe',()=>page.evaluate(()=>window.__vp3PerformanceReloadProbe?.cancel()));
        probeDisposed=true;barrierExpected||=canceled?.barrier_selected===true;
      }catch(error){cleanupErrors.push(error);}
      if(navigation)try{
        await cleanup('join-document-entry',()=>documentEntered);
        const error=await cleanup('join-document-handler',()=>documentHandled);if(error)cleanupErrors.push(error);else documentJoined=true;
      }catch(error){cleanupErrors.push(error);}
      if(documentJoined)try{await cleanup('remove-document-route',()=>page.unroute(heldDocument,holdDocument));}catch(error){cleanupErrors.push(error);}
      if(barrierExpected)try{
        await cleanup('join-barrier-entry',()=>barrierEntered);
        const error=await cleanup('join-barrier-handler',()=>barrierHandled);if(error)cleanupErrors.push(error);barrierJoined=true;
      }catch(error){cleanupErrors.push(error);}
      else barrierJoined=probeDisposed;
      if(barrierJoined)try{
        // unroute removes future callbacks synchronously; retain and join every
        // entered pass-through callback instead of losing a late continue error.
        await cleanup('remove-attention-barrier',()=>page.unroute(attentionUrl,holdAttention));
        const failures=(await cleanup('join-attention-pass-throughs',()=>Promise.all(attentionPassHandlers))).filter(Boolean);
        cleanupErrors.push(...failures);
        recordDiagnostic('original-chat','attention-pass-throughs-joined',{mode,window_id:reloadWindow?.id||null,handlers:attentionPassHandlers.length,errors:failures.length});
      }catch(error){cleanupErrors.push(error);}
      if(navigation)try{const outcome=await cleanup('join-navigation-task',()=>navigation);recordDiagnostic('original-chat','navigation-task',{mode,...outcome});}catch(error){cleanupErrors.push(error);}
      if(probeSucceeded&&!heldNavigationError&&!bridgeError&&!barrierError&&!cleanupErrors.length)try{
        const survived=await cleanup('verify-surviving-document',()=>page.evaluate(documentId=>
          window.__vp3PerformanceReloadProbe?.verifySurvived(documentId),reloadWindow.document_id));
        assert.equal(survived?.document_id,reloadWindow.document_id);assert.equal(survived.same_document,true);
        recordDiagnostic('original-chat','navigation-cleanup-survived',{mode,window_id:reloadWindow.id,...survived});
      }catch(error){cleanupErrors.push(error);}
      if(!probeDisposed&&documentJoined)try{await cleanup('dispose-in-document-probe',()=>page.evaluate(()=>window.__vp3PerformanceReloadProbe?.cancel()));}catch(error){cleanupErrors.push(error);}
      if(bridge)try{await cleanup('dispose-probe-bridge',()=>bridge.dispose());}catch(error){cleanupErrors.push(error);}
      observedPages.get(page).activeWindow=null;
      for(const error of cleanupErrors)recordDiagnostic('original-chat','navigation-cleanup',{error:diagnosticError(error)});
      heldNavigationError??=bridgeError||barrierError||cleanupErrors[0]||null;
    }
    if(heldNavigationError)throw heldNavigationError;
  }
  await heldReloadProbe('protocol-control');
  await heldReloadProbe('script-control');
  await page.evaluate(()=>window.__vp3AttentionLifecycle.restore());
  const reviewsBeforeHistory=requests.filter(x=>x.action==='review').length;
  const historyReloadWindow=await openReloadWindow(page,'original-history');
  await page.reload();await ready(page);await cardReady(page);
  await closeReloadWindow(page,historyReloadWindow);
  equal(await page.locator('.vp3-performance-metrics strong').allTextContents(),['3','45 s','50%','3'],'History restores the exact original Chat snapshot, not a later transient refresh');
  equal(requests.filter(x=>x.action==='review').length,reviewsBeforeHistory,'History restore does not mint or acknowledge a display proof');

  const other=await context.newPage();await observePage(other,'rediscovered-chat');
  await other.goto(f.base+'/chat.php?conversation_id=15');await ready(other);
  const projected=(await f.performance('read',{conversation_id:15,reference:report.reference,result_hash:report.result_hash})).data.performance;
  const previousReviewed=(await f.latest(15)).reference;
  equal(await other.evaluate(value=>window.VP3_MUSIC_PERFORMANCE_V1.open(value),projected),true,'Same-Agent rediscovery uses the currently open authorized Chat');await cardReady(other);
  await geometry(other,other.locator('.vp3-music-performance'),'Rediscovered desktop report');
  equal((await f.latest(15)).reference,previousReviewed,'Read-only rediscovery cannot replace Last report');
  await f.rows('UPDATE artist_workspaces_v181 SET artist_user_id=2 WHERE id=330');
  await other.locator('[data-performance-refresh]').click();
  await other.waitForFunction(()=>document.querySelector('.vp3-music-performance')?.dataset.performanceState==='error');
  ok(!(await other.locator('#chatThread').textContent()).includes('Performance Studio'),'Current authority loss clears workspace and figures from the whole message');
  equal(await other.locator('.vp3-music-performance a,.vp3-music-performance [data-performance-refresh]').count(),0,'Revoked card exposes no report or refresh action');
  await geometry(other,other.locator('.vp3-music-performance'),'Unavailable rediscovered report');
  await other.locator('.vp3-music-performance').evaluate(n=>n.scrollIntoView({block:'start'}));
  equal(await f.latest(15),null,'Revocation also clears Last report on the server');
  await capture(other,'revoked-desktop.png');await flushNative(other);await other.close();
  await f.rows('UPDATE artist_workspaces_v181 SET artist_user_id=1 WHERE id=330');
  await f.rows('UPDATE music_listening_sessions_v1 SET accepted_played_ms=20000 WHERE session_id=3301');

  const firstContext=await browser.newContext({viewport:{width:390,height:844}}),first=await firstContext.newPage();
  await observePage(first,'first-chat-recovery');
  await first.goto(f.base+'/chat.php?first_chat=1');await ready(first);
  equal(await first.evaluate(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87.conversationId()),0,'First-ever Chat starts with literal zero');
  const firstCounts={chats:await count('chat_conversations'),messages:await count('chat_messages'),models:await count('fixture_model_calls')};
  const sends=[];let lostTurn;
  await first.route('**/api/chat-v236.php?agent=7',async route=>{const body=route.request().postDataJSON();
    if(body?.action==='send'){sends.push(body);const response=await route.fetch();if(!lostTurn){lostTurn=await response.json();await route.abort('failed');return;}await route.fulfill({response});return;}await route.continue();});
  await send(first,query);await first.waitForFunction(()=>!window.STONEFELLOW_CHAT_CONTINUITY_V87.isBusy());
  ok(lostTurn?.ok,'The first Chat response committed before transport acknowledgement was lost');
  await first.reload();await ready(first);
  equal(await first.evaluate(()=>window.STONEFELLOW_CHAT.initialConversationId),lostTurn.conversation_id,'Reloaded server selects the newly allocated positive Chat');
  equal(await first.evaluate(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87.conversationId()),0,'Saved uncertain turn retains original zero despite server default');
  equal(await first.locator('#chatInput').inputValue(),query,'The uncertain draft survives reload');
  await first.locator('#sendChatButton').click();await cardReady(first);
  equal(sends.length,2,'Reload retries the original turn once');equal(sends[0].music_performance_request_id,sends[1].music_performance_request_id,'Reload preserves the performance request UUID');
  equal(sends.map(x=>x.conversation_id),[0,0],'Both transports retain original Chat zero');
  equal(await count('chat_conversations'),firstCounts.chats+1);equal(await count('chat_messages'),firstCounts.messages+2);equal(await count('fixture_model_calls'),firstCounts.models+1);
  await capture(first,'chat-zero-recovered-phone390.png');await flushNative(first);await firstContext.close();

  // Open the exact action emitted by a report against the actual native page.
  const nativeContext=await browser.newContext({viewport:{width:1440,height:1000},timezoneId:'UTC',extraHTTPHeaders:{'X-User':'11'}});
  const destination=await nativeContext.newPage();await observePage(destination,'native-destination');const nativeRequests=[];
  destination.on('request',r=>{if(/\/api\/music-(analytics|listening-totals)-v1\.php$/.test(r.url())&&r.method()==='POST')nativeRequests.push({url:r.url(),body:r.postDataJSON()});});
  const dated=native.report('dated',{workspace_id:1,period:'7d',timezone:'America/Phoenix',channel:'provider',traffic:'audience',site_id:native.seed.production.site_id,recording_id:native.seed.recordings[10]});
  equal((await destination.goto(native.base+dated.performance.actions[0].url)).status(),200,'Exact dated action opens actual Music Workspace');
  await destination.waitForFunction(()=>document.getElementById('musicAnalytics')?.dataset.reportState==='ready');
  equal(nativeRequests.length,1,'A dated destination loads only its targeted report');
  for(const [key,value] of Object.entries(dated.performance.selectors))equal(nativeRequests[0].body[key],value,'Dated destination hydrates exact '+key);
  equal(nativeRequests[0].body.offset,0);equal(nativeRequests[0].body.limit,20);equal(await destination.locator('#musicAnalyticsMetrics strong').allTextContents(),['1','1','20 s','100%']);
  equal(await destination.locator('#musicAnalyticsTimezone').inputValue(),'America/Phoenix','Captured timezone supersedes this browser UTC');
  const landing=await destination.locator('#musicOverviewTitle').evaluate(n=>({top:n.getBoundingClientRect().top,
    headerBottom:document.querySelector('[data-member-header]').getBoundingClientRect().bottom}));
  ok(landing.top>=landing.headerBottom,'The exact dated action lands its heading below the fixed native header');
  ok(await destination.locator('#musicAnalyticsRefresh').evaluate(n=>n.getBoundingClientRect().top>=document.querySelector('[data-member-header]').getBoundingClientRect().bottom),
    'The native exact destination also exposes its complete Refresh action');
  await capture(destination,'destination-dated-desktop.png');
  const totals=native.report('totals',{workspace_id:1,channel:'provider',traffic:'audience'});nativeRequests.length=0;
  await destination.goto(native.base+totals.performance.actions[0].url);
  await destination.waitForFunction(()=>document.getElementById('musicListeningTotals')?.dataset.reportState==='ready');
  equal(nativeRequests.length,1,'An all-retained destination does not also fetch a dated overview');
  equal(nativeRequests[0].body.scope,'workspace');equal(nativeRequests[0].body.workspace_id,1);equal(nativeRequests[0].body.channel,'provider');equal(nativeRequests[0].body.traffic,'audience');
  await destination.setViewportSize({width:390,height:844});
  await destination.waitForFunction(()=>{const nav=document.getElementById('chatSidebar');return nav.getBoundingClientRect().right<=0&&nav.getAnimations().every(a=>a.playState!=='running');});
  await destination.locator('#musicListeningTotals').evaluate(n=>n.scrollIntoView({block:'start'}));
  const target=destination.locator('#musicListeningTotals').getByRole('button',{name:'Refresh totals',exact:true});
  ok(await target.evaluate(n=>{const r=n.getBoundingClientRect(),p=document.elementFromPoint(r.left+r.width/2,r.top+r.height/2);return n===p||n.contains(p);}),
    'Mobile native report action is clear of the settled sidebar and fixed header');
  ok(await destination.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'Mobile native destination has no horizontal overflow');
  await capture(destination,'destination-totals-phone390.png');
  nativeRequests.length=0;
  const malformed=await destination.goto(native.base+'/music-workspace.php?workspace=1&music_report=totals&scope=platform');
  equal(malformed.status(),422,'Malformed report destination fails before fallback workspace selection');equal(nativeRequests.length,0,'Rejected destination makes no broad report request');
  await flushNative(destination);await nativeContext.close();await flushNative(page);
  runtimeErrorGate=classifyPerformanceBrowserErrors({browser:browserName,journals:nativeJournals,applications:applicationPages,
    driverErrors:rawDriverErrors,windows:reloadWindows,controls:nativeControls,controlWindowId});
  errors.push(...runtimeErrorGate.errors);
  for(const [label,journal] of Object.entries(nativeJournals))for(const record of journal.records||[])
    if(record.name==='reload-probe-transport-failed')errors.push({kind:'reload-probe-transport-failed',label,...record});
  equal(errors,[],'Actual browser runtimes complete without native JavaScript errors or unexplained driver diagnostics');
  ok(!/Fatal error|PHP Warning|Parse error/.test(f.logs+'\n'+native.logs),'Actual controllers and destination page emit no PHP failures');
  writeFileSync(join(artifacts,'evidence.json'),JSON.stringify({browser:browserName,checks,skips:0,screenshots,evidence,runtime_error_gate:runtimeErrorGate,diagnostics:diagnosticSnapshot()},null,2)+'\n');
  console.log('MUSIC_PERFORMANCE_BROWSER_V1=PASS '+browserName+' ('+checks+' checks; '+screenshots.length+' screenshots; zero skips)');
}catch(error){
  browserFailure=error;
  const deadline=Date.now()+30000;
  for(const [page,observed] of observedPages){if(page.isClosed())continue;try{
    recordDiagnostic(observed.label,'failure-journal-capture');
    await boundedDiagnostic('failure journal: '+observed.label,()=>flushNative(page),Math.max(1,deadline-Date.now()));
  }catch(captureError){recordDiagnostic(observed.label,'native-journal-read-failed',{error:diagnosticError(captureError)});}}
  writeFailureDiagnostic(error);
  console.error(f.logs.slice(-2000)+'\n'+native.logs.slice(-2000));throw error;
}
finally{
  const primaryFailure=browserFailure;
  try{await boundedDiagnostic('browser close',()=>browser?.close());}
  catch(error){
    recordDiagnostic('runner','browser-close-failed',{error:diagnosticError(error)});
    writeFailureDiagnostic(primaryFailure||error);
    if(!primaryFailure)throw error;
  }finally{f.close();native.close();}
}
