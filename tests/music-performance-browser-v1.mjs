import assert from 'node:assert/strict';
import {randomUUID} from 'node:crypto';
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
  let finished=false,completed=false,started=false,deadlineTimer,inputWitness=null;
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
    const sequence=observer.record('marker',{name:'reload-probe-'+stage,window_id:expected.id,mode:expected.mode,
      ...(stage==='causal-input'?data.input:{})});
    if(stage==='result'||stage==='failure')data.journal=observer.snapshot();
    const delivery=window.__vp3PerformanceReloadProbeReport({stage,sequence,window_id:expected.id,mode:expected.mode,
      document_id:expected.document_id,...data});
    // This catch belongs only to the test's transport. Its durable failure is
    // fatal at the original final error gate; application promises are untouched.
    void Promise.resolve(delivery).catch(error=>observer.record('marker',{name:'reload-probe-transport-failed',
      window_id:expected.id,message:String(error?.message||error).slice(0,2048)}));
    return sequence;
  };
  const dispose=()=>{
    clearTimeout(deadlineTimer);window.removeEventListener('beforeunload',beforeUnload);
    window.removeEventListener('keydown',causalInput,true);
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
    // The driver's native F8 input is sent only after it owns the exact
    // document request. It does not depend on a fetch surviving reload or on
    // an evaluate-based binding return reaching this outgoing document.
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
    send('result',{pending,fulfilled_cycle,input:inputWitness,stop_sequence,same_document:observer.documentId===expected.document_id&&!document.hidden,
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
    }catch(error){fail(error);}
  }
  function causalInput(event){
    if(event.key!=='F8'&&event.code!=='F8')return;
    try{
      current();
      if(!started||inputWitness||event.isTrusted!==true||event.key!=='F8'||event.code!=='F8'
        ||event.repeat||event.altKey||event.ctrlKey||event.metaKey||event.shiftKey)
        throw new Error('The Performance probe requires one trusted unmodified F8 after native beforeunload');
      window.removeEventListener('keydown',causalInput,true);
      const input={key:event.key,code:event.code,trusted:event.isTrusted,repeat:false,modifiers:false};
      const native_sequence=send('causal-input',{input});
      inputWitness={...input,native_sequence};
      setTimeout(()=>{void run().catch(fail);},0);
    }catch(error){fail(error);}
  }
  current();
  if(typeof window.__vp3PerformanceReloadProbeReport!=='function')throw new Error('The Performance probe bridge is unavailable');
  window.addEventListener('beforeunload',beforeUnload,{once:true});
  // F8 has no application handler in this isolated Chat page. Observe the
  // native event without preventing its default or stopping propagation.
  window.addEventListener('keydown',causalInput,true);
  deadlineTimer=setTimeout(()=>fail(new Error('The in-document Performance reload probe timed out')),30000);
  const probe={
    verifySurvived(documentId){
      if(!completed||documentId!==expected.document_id||window.__vp3PerformanceReloadProbe!==probe)
        throw new Error('The completed Performance probe is unavailable');
      currentDocument();
      return {document_id:observer.documentId,same_document:true};
    },
    cancel(){finished=true;dispose();return {window_id:expected.id};}
  };
  window.__vp3PerformanceReloadProbe=probe;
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
const capture=async(page,name,anchor=null)=>{
  if(anchor)await anchor.evaluate(async node=>{
    node.scrollIntoView({block:'start'});
    await new Promise((resolve,reject)=>{
      const started=performance.now();let previous=null,stable=0;
      const check=now=>{
        const top=node.getBoundingClientRect().top;
        stable=previous!==null&&Math.abs(previous-top)<.1?stable+1:0;previous=top;
        if(stable>=4&&now-started>=100)resolve();
        else if(now-started>3000)reject(new Error('The normal Chat scroll did not settle before capture.'));
        else requestAnimationFrame(check);
      };
      requestAnimationFrame(check);
    });
  });
  await page.screenshot({path:join(artifacts,name),fullPage:false});screenshots.push(name);
};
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
const mountActivityCenter=async page=>{
  await page.evaluate(()=>{
    const cfg=window.STONEFELLOW_CHAT;
    window.STONEFELLOW_NOTIFICATION_DRAWER={endpoint:'/api/_fixture-notifications.php',topOfMindEndpoint:'/api/agent-top-of-mind-v1.php',
      userId:cfg.userId,agentId:cfg.agentId,csrf:cfg.csrf,workingAttentionBinding:cfg.workingAttentionBinding};
    const menu=document.createElement('div');menu.id='chatNotificationMenu';
    const button=document.createElement('button');button.id='chatNotificationButton';button.type='button';button.className='chat-icon-button';button.textContent='○';button.setAttribute('aria-label','Activity Center');menu.append(button);
    const actions=document.createElement('div');actions.className='chat-topbar-actions';
    const profile=document.createElement('div');profile.id='chatProfileMenu';actions.append(menu,profile);document.querySelector('.chat-topbar').append(actions);
  });
  for(const file of ['agent-top-of-mind-v1.css','chat-notifications-drawer-v240.css'])await page.addStyleTag({url:f.base+'/'+file});
  for(const file of ['chat-notifications-drawer-v240.js','agent-top-of-mind-v1.js'])await page.addScriptTag({url:f.base+'/'+file});
};
const barrier=()=>{let release;const promise=new Promise(resolve=>release=resolve);return {promise,release};};
const waitForGate=async(gate,label)=>{let timer;try{return await Promise.race([gate.promise,new Promise((_,reject)=>{
  timer=setTimeout(()=>reject(new Error(label+' did not reach the actual HTTP boundary.')),20000);
})]);}finally{clearTimeout(timer);}};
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
    await capture(page,'report-'+label+'.png',card);
    await card.getByText('Source-page activity (2)',{exact:true}).click();
    await card.getByText('Source-page activity (2)',{exact:true}).scrollIntoViewIfNeeded();
    ok((await card.textContent()).includes('Registered site · reported page'),label+' states reported source-page provenance');
    await capture(page,'sources-'+label+'.png',card.getByText('Source-page activity (2)',{exact:true}).locator('..'));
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
    let releaseDocument,documentHandled=null,heldNavigationError=null,reloadWindow=null,navigation=null,bridge=null;
    let enterDocument,documentRequest=null,inputTask=null,inputError=null,inputDispatched=false,inputWitness=null;
    let probeSucceeded=false;
    let completeProbe,bridgeError=null,bridgeSequence=0,bridgePhase=0;
    const probeCompletion=new Promise(resolve=>{completeProbe=resolve;});
    const phases=['beforeunload','causal-input','held','cycle','before-stop','stopped','result'];
    const stage=name=>recordDiagnostic('original-chat','navigation-stage',{mode,window_id:reloadWindow?.id||null,stage:name});
    const bounded=(name,operation,timeout=30000)=>{stage(name);return boundedDiagnostic(mode+': '+name,operation,timeout);};
    const documentReleased=new Promise(resolve=>{releaseDocument=resolve;});
    const documentEntered=new Promise(resolve=>{enterDocument=resolve;});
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
    try{
      await bounded('install-document-route',()=>page.route(heldDocument,holdDocument));
      reloadWindow=await bounded('open-reload-window',()=>openReloadWindow(page,mode));
      // Verify this original page's scope before arming. The native observer
      // independently matches each read against its current page binding;
      // never copy the credential into a journal or diagnostic assertion.
      const pageScope=await bounded('capture-current-page-binding',()=>page.evaluate(documentId=>{
        const observer=window.__vp3PerformanceNative,cfg=window.STONEFELLOW_CHAT||{};
        if(document.hidden||observer?.documentId!==documentId)throw new Error('The original Performance page is no longer current');
        return {document_id:observer.documentId,user_id:cfg.userId,agent_id:cfg.agentId,binding:cfg.workingAttentionBinding};
      },reloadWindow.document_id));
      assert.equal(pageScope.document_id,reloadWindow.document_id);assert.equal(pageScope.user_id,1);assert.equal(pageScope.agent_id,7);
      assert.equal(typeof pageScope.binding==='string'&&/^[a-f0-9]{64}$/.test(pageScope.binding),true,'The original page has a current binding');
      bridge=await bounded('install-probe-bridge',()=>page.exposeBinding('__vp3PerformanceReloadProbeReport',(source,message)=>{
        try{
          assert.equal(source.page,page);assert.equal(source.frame,page.mainFrame());
          assert.equal(message?.window_id,reloadWindow.id);assert.equal(message.document_id,reloadWindow.document_id);assert.equal(message.mode,mode);
          assert.ok(Number.isSafeInteger(message.sequence)&&message.sequence>bridgeSequence);
          bridgeSequence=message.sequence;
          assert.equal(observedPages.get(page).childAttached,false);assert.equal(page.frames().length,1);
          if(message.stage==='failure')throw new Error(message.error?.message||'The in-document Performance probe failed');
          assert.equal(message.stage,phases[bridgePhase++],'The one-way probe phases arrive in native order');
          if(message.stage==='beforeunload')assert.equal(message.trusted,true);
          else{
            assert.equal(reloadWindow.request_observed,true,'The exact main-frame reload request precedes the held probe report');
            assert.equal(reloadWindow.request_url,reloadWindow.reload_url);assert.notEqual(reloadWindow.committed,true);
            assert.ok(documentHandled&&documentRequest&&inputDispatched,'The native input follows exact owned document interception');
          }
          stage('in-document-'+message.stage);
          if(message.stage==='causal-input'){
            assert.deepEqual(message.input,{key:'F8',code:'F8',trusted:true,repeat:false,modifiers:false});
            inputWitness={...message.input,native_sequence:message.sequence};
            recordDiagnostic('original-chat','causal-input-observed',{mode,window_id:reloadWindow.id,
              document_id:reloadWindow.document_id,document_request_id:ownedRequestId(documentRequest),...inputWitness});
          }
          if(message.stage==='held')recordDiagnostic('original-chat','navigation-held',{mode,window_id:reloadWindow.id,pending:message.pending});
          // The binding callback handles this report before its return value
          // is delivered by Playwright. The page never awaits that delivery.
          if(message.stage==='before-stop')observedPages.get(page).activeWindow=null;
          if(message.stage==='stopped')reloadWindow.stop_sequence=message.stop_sequence;
          if(message.stage==='result'){
            assert.deepEqual(message.input,inputWitness);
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
      if(bridgeError)throw bridgeError;
      inputDispatched=true;
      recordDiagnostic('original-chat','causal-input-dispatch',{mode,window_id:reloadWindow.id,document_id:reloadWindow.document_id,
        document_request_id:ownedRequestId(requested),request_observed:true,document_intercepted:true,key:'F8'});
      // The public keyboard API sends native input directly. Do not wait for
      // its transport acknowledgment before the page can prove Stop/recovery.
      inputTask=page.keyboard.press('F8').then(()=>({completed:true}),error=>{
        inputError=error;completeProbe({error});
        recordDiagnostic('original-chat','navigation-input-failed',{mode,error:diagnosticError(error)});
        return {error};
      });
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
      recordDiagnostic('original-chat','navigation-regression',{mode,window_id:reloadWindow.id,pending:held,input:inputWitness,
        fulfilled_cycle:fulfilledCycle,stop_sequence:stopSequence,canceled:true});
    }catch(error){heldNavigationError=error;recordDiagnostic('original-chat','navigation-probe-failed',{mode,error:diagnosticError(error)});}
    finally{
      stage('release-document');
      releaseDocument();
      // Join the actual owned handler before unroute, even after early failure.
      // One finite deadline covers the route, navigation and keyboard task;
      // cleanup cannot replace the primary assertion or strand a held key.
      const cleanupErrors=[],deadline=Date.now()+30000;
      const cleanup=(name,operation)=>bounded(name,operation,Math.max(1,deadline-Date.now()));
      let documentJoined=!navigation,probeDisposed=false;
      if(!navigation)try{
        await cleanup('dispose-unstarted-probe',()=>page.evaluate(()=>window.__vp3PerformanceReloadProbe?.cancel()));
        probeDisposed=true;
      }catch(error){cleanupErrors.push(error);}
      if(navigation)try{
        await cleanup('join-document-entry',()=>documentEntered);
        const error=await cleanup('join-document-handler',()=>documentHandled);if(error)cleanupErrors.push(error);else documentJoined=true;
      }catch(error){cleanupErrors.push(error);}
      if(documentJoined)try{await cleanup('remove-document-route',()=>page.unroute(heldDocument,holdDocument));}catch(error){cleanupErrors.push(error);}
      if(navigation)try{const outcome=await cleanup('join-navigation-task',()=>navigation);recordDiagnostic('original-chat','navigation-task',{mode,...outcome});}catch(error){cleanupErrors.push(error);}
      if(inputTask)try{
        const outcome=await cleanup('join-native-input',()=>inputTask);if(outcome.error)throw outcome.error;
        assert.equal(outcome.completed,true);
        recordDiagnostic('original-chat','causal-input-joined',{mode,window_id:reloadWindow.id,completed:true});
      }catch(error){cleanupErrors.push(error);}
      if(probeSucceeded&&!heldNavigationError&&!bridgeError&&!inputError&&!cleanupErrors.length)try{
        const survived=await cleanup('verify-surviving-document',()=>page.evaluate(documentId=>
          window.__vp3PerformanceReloadProbe?.verifySurvived(documentId),reloadWindow.document_id));
        assert.equal(survived?.document_id,reloadWindow.document_id);assert.equal(survived.same_document,true);
        recordDiagnostic('original-chat','navigation-cleanup-survived',{mode,window_id:reloadWindow.id,...survived});
      }catch(error){cleanupErrors.push(error);}
      if(!probeDisposed&&documentJoined)try{await cleanup('dispose-in-document-probe',()=>page.evaluate(()=>window.__vp3PerformanceReloadProbe?.cancel()));}catch(error){cleanupErrors.push(error);}
      if(bridge)try{await cleanup('dispose-probe-bridge',()=>bridge.dispose());}catch(error){cleanupErrors.push(error);}
      observedPages.get(page).activeWindow=null;
      for(const error of cleanupErrors)recordDiagnostic('original-chat','navigation-cleanup',{error:diagnosticError(error)});
      heldNavigationError??=bridgeError||inputError||cleanupErrors[0]||null;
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
  equal(await other.evaluate(value=>window.VP3_MUSIC_PERFORMANCE_V1.open(value),projected),true,'A second currently authorized card opens the same workspace snapshot');
  const sameWorkspace=other.locator('.vp3-music-performance');equal(await sameWorkspace.count(),2,'Two private330 report cards are present before revocation');
  await f.rows('INSERT INTO artist_workspaces_v181(id,artist_user_id,workspace_name) VALUES(331,1,?)',['Unrelated Studio']);
  const independent=(await f.performance('report',{conversation_id:15,request_id:randomUUID(),view:'dated',selectors:{...report.selectors,workspace_id:331}}));
  equal(independent.response.status,200,'An unrelated owned workspace has its own actual canonical report');
  equal(await other.evaluate(value=>window.VP3_MUSIC_PERFORMANCE_V1.open(value),independent.data.performance),true,'The unrelated workspace report opens alongside the private cards');
  const firstPrivate=sameWorkspace.nth(0),secondPrivate=sameWorkspace.nth(1),unrelated=sameWorkspace.nth(2);
  equal(await unrelated.locator('h3').textContent(),'Unrelated Studio','The third card belongs to a distinct authorized workspace');
  await mountActivityCenter(other);

  // Hold real successful replies from before revocation, then allow a second
  // real refresh to observe the committed loss of workspace authority. Neither
  // the older card reply nor a delayed Last report poll may restore private data.
  const oldReportReady=barrier(),oldReportRelease=barrier(),oldReportDone=barrier();
  const deniedReady=barrier(),deniedRelease=barrier(),deniedDone=barrier();
  let reportsIntercepted=0,oldReportStatus,deniedStatus;
  await other.route('**'+performanceRoute,async route=>{
    if(route.request().postDataJSON()?.action!=='report'){await route.continue();return;}
    reportsIntercepted++;
    if(reportsIntercepted===1){
      const response=await route.fetch();oldReportStatus=response.status();oldReportReady.release();
      await oldReportRelease.promise;try{await route.fulfill({response});}catch(error){
        if(!/closed|cancelled|canceled|aborted|not found|already handled/i.test(error.message))throw error;
      }finally{oldReportDone.release();}return;
    }
    if(reportsIntercepted===2){
      deniedReady.release();await deniedRelease.promise;
      const response=await route.fetch();deniedStatus=response.status();await route.fulfill({response});deniedDone.release();return;
    }
    await route.continue();
  });
  await secondPrivate.locator('[data-performance-refresh]').click();await waitForGate(oldReportReady,'The pre-revocation refresh');
  equal(oldReportStatus,200,'The delayed report was authorized by the real server before revocation');
  await firstPrivate.locator('[data-performance-refresh]').click();await waitForGate(deniedReady,'The second explicit refresh');
  await other.evaluate(()=>window.STONEFELLOW_NOTIFICATION_CENTER.openBrain());
  const mountedLast=other.locator('[aria-label="Last music performance report"]');await mountedLast.waitFor();
  ok((await mountedLast.textContent()).includes('Performance Studio'),'The mounted Last report initially contains the same private workspace');
  const oldPollReady=barrier(),oldPollRelease=barrier(),oldPollDone=barrier();let oldPoll;
  await other.route('**/api/agent-top-of-mind-v1.php*',async route=>{
    const response=await route.fetch();oldPoll=await response.json();oldPollReady.release();
    await oldPollRelease.promise;try{await route.fulfill({response});}catch(error){
      if(!/closed|cancelled|canceled|aborted|not found|already handled/i.test(error.message))throw error;
    }finally{oldPollDone.release();}
  });
  await other.evaluate(()=>window.dispatchEvent(new Event('vp3:music-performance-reviewed')));
  await waitForGate(oldPollReady,'The pre-revocation Last report poll');
  equal(oldPoll.state.music_performance_v1.workspace.id,330,'The delayed actual Top of Mind response contains the previously authorized workspace');
  await f.rows('UPDATE artist_workspaces_v181 SET artist_user_id=2 WHERE id=330');deniedRelease.release();
  await waitForGate(deniedDone,'The refresh denied after revocation');equal(deniedStatus,403,'The actual current-authority check rejects the revoked workspace');
  await other.waitForFunction(()=>[...document.querySelectorAll('.vp3-music-performance')].slice(0,2).every(node=>node.dataset.performanceState==='error'));
  for(const [index,privateCard] of [[1,firstPrivate],[2,secondPrivate]]){
    ok(!(await privateCard.textContent()).includes('Performance Studio'),'Revocation removes private workspace text from card'+index);
    equal(await privateCard.locator('.vp3-performance-metrics,a,[data-performance-refresh]').count(),0,'Revocation removes figures and report actions from card'+index);
  }
  equal(await unrelated.getAttribute('data-performance-state'),'ready','The unrelated authorized workspace remains usable');
  equal(await unrelated.locator('.vp3-performance-metrics strong').allTextContents(),['0','0 s','Unknown','0'],'The unrelated canonical figures are preserved');
  equal(await unrelated.locator('a,[data-performance-refresh]').count(),3,'The unrelated report retains its native, recommendation and Refresh actions');
  await other.waitForFunction(()=>!document.querySelector('[aria-label="Last music performance report"]'));
  ok(!(await other.locator('#chatNotificationDrawer').textContent()).includes('Performance Studio'),'Workspace denial clears the mounted private Last report');
  oldReportRelease.release();oldPollRelease.release();await waitForGate(oldReportDone,'The delayed report completion');await waitForGate(oldPollDone,'The delayed Last report completion');
  await other.waitForLoadState('networkidle');
  await other.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve))));
  equal(await firstPrivate.getAttribute('data-performance-state'),'error','Late successful replies cannot restore the first revoked card');
  equal(await secondPrivate.getAttribute('data-performance-state'),'error','Late successful replies cannot restore the second revoked card');
  equal(await mountedLast.count(),0,'A delayed previously authorized poll cannot restore Last report');
  equal(await unrelated.getAttribute('data-performance-state'),'ready','Delayed private replies do not disturb the unrelated workspace');
  await other.locator('#chatNotificationDrawer').screenshot({path:join(artifacts,'revoked-top-of-mind-desktop.png')});screenshots.push('revoked-top-of-mind-desktop.png');
  await other.evaluate(()=>window.STONEFELLOW_NOTIFICATION_CENTER.close());
  await other.waitForFunction(()=>document.getElementById('chatNotificationDrawer')?.hidden);
  await other.unroute('**'+performanceRoute);await other.unroute('**/api/agent-top-of-mind-v1.php*');
  await geometry(other,firstPrivate,'Unavailable rediscovered report');
  equal(await f.latest(15),null,'Revocation also clears Last report on the server');
  await capture(other,'revoked-desktop.png',firstPrivate);await flushNative(other);await other.close();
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
  await first.waitForLoadState('networkidle');await first.reload();await ready(first);
  equal(await first.evaluate(()=>window.STONEFELLOW_CHAT.initialConversationId),lostTurn.conversation_id,'Reloaded server selects the newly allocated positive Chat');
  equal(await first.evaluate(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87.conversationId()),0,'Saved uncertain turn retains original zero despite server default');
  equal(await first.locator('#chatInput').inputValue(),query,'The uncertain draft survives reload');
  await first.locator('#sendChatButton').click();await cardReady(first);
  equal(sends.length,2,'Reload retries the original turn once');equal(sends[0].music_performance_request_id,sends[1].music_performance_request_id,'Reload preserves the performance request UUID');
  equal(sends.map(x=>x.conversation_id),[0,0],'Both transports retain original Chat zero');
  equal(await count('chat_conversations'),firstCounts.chats+1);equal(await count('chat_messages'),firstCounts.messages+2);equal(await count('fixture_model_calls'),firstCounts.models+1);
  await capture(first,'chat-zero-recovered-phone390.png');await flushNative(first);await firstContext.close();

  // The selected source names must remain visible even when the actual dated
  // report has no matching activity and therefore no ranked-song rows.
  const albumTitle='Midnight Sessions — Northern Lights / Acoustic Edition with Previously Unreleased Live Performances from the Desert Studio';
  await f.rows('INSERT INTO artist_catalog_albums_v181(id,workspace_id,title) VALUES(339,330,?)',[albumTitle]);
  const selectedResponse=await f.performance('report',{request_id:randomUUID(),view:'dated',selectors:{workspace_id:330,period:'custom',
    start_date:'2020-01-01',end_date:'2020-01-01',timezone:'America/Phoenix',channel:'provider',traffic:'audience',
    recording_id:f.seed.recording_id,album_id:339,site_id:f.seed.site_id}});
  equal(selectedResponse.response.status,200,'The actual filtered zero-activity report is accepted');
  const selectedReport=selectedResponse.data.performance;
  equal(selectedReport.ranking.items,[],'The selected report has no ranked rows to supply incidental source names');
  equal(selectedReport.selection_labels,{recording:'Performance song',album:albumTitle,site:'Artist site'},'The backend captures exact selected names independently of measured activity');
  const selectedContext=await browser.newContext({viewport:{width:1440,height:1000}}),selectedPage=await selectedContext.newPage();
  await observePage(selectedPage,'selected-report');
  await selectedPage.goto(f.base+'/chat.php?conversation_id=14');await ready(selectedPage);
  equal(await selectedPage.evaluate(value=>window.VP3_MUSIC_PERFORMANCE_V1.open(value),selectedReport),true,'The actual saved selected report opens through the shipped controller');
  const selectedCard=selectedPage.locator('.vp3-music-performance').last(),selection=selectedCard.locator('.vp3-performance-selection');
  await selection.waitFor();
  equal(await selection.locator('dt').allTextContents(),['Recording','Album','Site'],'Every active filter has its own visible label');
  equal(await selection.locator('dd').allTextContents(),['Performance song',albumTitle,'Artist site'],'The shipped card renders exact canonical selected names');
  equal(await selectedCard.locator('.vp3-performance-metrics strong').allTextContents(),['0','0 s','Unknown','0'],'Selected names do not fabricate listening or completion');
  for(const [width,height,label] of [[1440,1000,'desktop'],[390,844,'phone390'],[320,700,'phone320']]){
    await selectedPage.setViewportSize({width,height});await selectedCard.evaluate(n=>n.scrollIntoView({block:'start'}));
    await selectedPage.waitForFunction(()=>[...document.querySelectorAll('.vp3-performance-selection dt,.vp3-performance-selection dd')].every(item=>{
      const r=item.getBoundingClientRect(),hit=document.elementFromPoint(r.left+r.width/2,r.top+r.height/2);
      return r.top>=0&&r.bottom<=innerHeight&&Boolean(hit&&(hit===item||item.contains(hit)));
    }));
    await geometry(selectedPage,selectedCard,'Selected zero-activity '+label);
    const labels=await selection.evaluate(n=>{
      const luminance=value=>{const rgb=value.match(/[\d.]+/g)?.slice(0,3).map(Number);if(!rgb||rgb.length!==3)return null;
        return rgb.map(v=>{v/=255;return v<=.04045?v/12.92:((v+.055)/1.055)**2.4;}).reduce((total,v,index)=>total+v*[.2126,.7152,.0722][index],0);};
      const background=luminance(getComputedStyle(n).backgroundColor);
      return [...n.querySelectorAll('dt,dd')].map(item=>{const rect=item.getBoundingClientRect(),foreground=luminance(getComputedStyle(item).color);
        const hit=document.elementFromPoint(rect.left+rect.width/2,rect.top+rect.height/2);
        return {text:item.textContent,wraps:item.scrollWidth<=item.clientWidth+1,visible:rect.top>=0&&rect.bottom<=innerHeight&&Boolean(hit&&(hit===item||item.contains(hit))),
          contrast:background===null||foreground===null?0:(Math.max(background,foreground)+.05)/(Math.min(background,foreground)+.05)};});
    });
    ok(labels.every(item=>item.wraps),label+' exact selector labels wrap without truncation or horizontal scroll');
    ok(labels.every(item=>item.visible),label+' all selected labels are visible and unobstructed: '+JSON.stringify(labels));
    ok(labels.every(item=>item.contrast>=4.5),label+' selected labels meet4.5:1 text contrast using computed colors');
    evidence.push({label:'selected-labels-'+label,labels});await capture(selectedPage,'selected-zero-'+label+'.png');
  }
  const selectedRefresh=selectedCard.locator('[data-performance-refresh]');await selectedRefresh.scrollIntoViewIfNeeded();
  await selectedCard.locator('.vp3-performance-actions a').focus();await selectedPage.keyboard.press('Tab');
  equal(await selectedRefresh.evaluate(n=>document.activeElement===n&&getComputedStyle(n).outlineStyle==='solid'),true,'The selected320px report retains visible keyboard focus on Refresh');
  ok(await selectedRefresh.evaluate(n=>{const r=n.getBoundingClientRect(),hit=document.elementFromPoint(r.left+r.width/2,r.top+r.height/2);return hit===n||n.contains(hit);}),
    'The selected320px report action stays clear of the composer');
  await capture(selectedPage,'selected-zero-actions-phone320.png');await selectedPage.waitForLoadState('networkidle');await flushNative(selectedPage);await selectedContext.close();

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
