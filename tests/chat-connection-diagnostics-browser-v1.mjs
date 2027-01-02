import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import {createRequire} from 'node:module';
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const files=['chat-connection-diagnostics-v1.js','chat.js','chat-cognitive-presentation-v510.js','chat-cognitive-presentation-v510.css'];
const sources=Object.fromEntries(await Promise.all(files.map(async name=>[name,await fs.readFile(new URL('../'+name,import.meta.url),'utf8')])));
const browser=await chromium.launch({headless:true,executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
const origin='https://chat-connection-diagnostics.test';let checks=0;
const html=`<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/chat-cognitive-presentation-v510.css"><body><button id="newChatButton">New Chat</button><div id="chatHistory"></div>
<button id="chatAgentBriefButton">Agent Brief</button><aside id="chatAgentBriefPopover" hidden><div data-agent-brief-content></div><footer></footer></aside>
<section id="chatThread" data-view="chat"><div id="chatWelcome"></div><section id="chatLiveContext" hidden></section></section><form id="chatForm"><textarea id="chatInput"></textarea><button id="sendChatButton">Send</button></form>
<script>window.STONEFELLOW_CHAT={userId:1,agentId:0,initialConversationId:42,initialView:'chat',endpoint:'/api/chat.php',csrf:'PRIVATE_CSRF_CANARY',workingAttentionBinding:'PRIVATE_BINDING_CANARY'};
window.VP3_COGNITIVE_PRESENTATION_V510={cloudProcesses:{trace:'a'.repeat(16),rows:[{
  trace:'b'.repeat(16),route:'api/agent-activity-v94.php',method:'POST',action:'heartbeat',
  owner_wait_ms:27,owner_hold_ms:8,decisions:{'owner.heartbeat':1,'overlap.assessment':2,'owner.PRIVATE_UNKNOWN_KEY':1,'overlap.PRIVATE_UNKNOWN_KEY':1}
}]},specialistLabels:{advertising:'Advertising Specialist',location:'Location',future:'Future specialist'},agentId:0,workingAttentionBinding:'PRIVATE_BINDING_CANARY',initiativeRuntime:true,liveContext:true};</script>
<img alt="" src="/PRIVATE_LATE_PHOTO.jpg?token=PRIVATE_QUERY_CANARY"><script defer src="/chat-test-slow.js?token=PRIVATE_QUERY_CANARY"></script><script src="/chat-connection-diagnostics-v1.js"></script><script src="/chat.js"></script><script src="/chat-cognitive-presentation-v510.js"></script>`;
try{
 for(const missingCore of [false,true]){
  const context=await browser.newContext({acceptDownloads:true});let stage='failed',release,releasePhone;const sends=[],errors=[];
  try{
   await context.addInitScript(()=>Object.defineProperty(navigator,'clipboard',{configurable:true,value:{writeText:async text=>{window.copiedDebug=text;}}}));
   await context.route(origin+'/**',async route=>{
    const url=new URL(route.request().url());
    if(url.pathname==='/')return route.fulfill({contentType:'text/html',body:html});
    if(url.pathname==='/PRIVATE_LATE_PHOTO.jpg'){
      await new Promise(r=>setTimeout(r,1050));
      return route.fulfill({contentType:'image/svg+xml',body:'<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"/>'});
    }
    if(url.pathname==='/chat-test-slow.js'){
      await new Promise(r=>setTimeout(r,450));
      return route.fulfill({contentType:'text/javascript',body:'window.fixtureLateScript=true;'});
    }
    if(missingCore&&url.pathname==='/chat.js')return route.fulfill({status:404,body:'missing asset'});
    if(sources[url.pathname.slice(1)])return route.fulfill({contentType:url.pathname.endsWith('.css')?'text/css':'text/javascript',body:sources[url.pathname.slice(1)]});
    if(url.pathname==='/broken-source.js')return route.fulfill({contentType:'text/javascript',body:"throw new ReferenceError('PRIVATE_EXCEPTION_CANARY')"});
    if(url.pathname==='/missing.js')return route.fulfill({status:404,body:'missing asset'});
    if(url.pathname==='/api/player-library-v76.php')return route.abort('failed');
    if(url.pathname==='/api/agent-activity-v94.php')return route.fulfill({status:409,
      headers:{'X-VP3-Activity-Issue':'activity_busy',
        'X-VP3-Auth-Decision':'session_missing,restored,PRIVATE_QUERY_CANARY',
        'X-VP3-Owner-Overlap':'job','X-VP3-Owner-Source':'PRIVATE_WRONG_SOURCE',
        'Server-Timing':'vp3_total;dur=50, vp3_open;dur=1, vp3_held;dur=3, vp3_owner;dur=25, vp3_PRIVATE_CANARY;dur=10'},json:{code:'activity_busy'}});
    if(url.pathname==='/api/team-chat-v320.php')return route.fulfill({status:200,
      headers:{'Server-Timing':'vp3_total;dur=602, vp3_teamwrite;dur=452, vp3_teamread;dur=130'},json:{ok:true}});
    if(url.pathname==='/api/agent-top-of-mind-v1.php')return route.fulfill({status:503,
      headers:{'X-VP3-Work-Stage':'specialists','X-VP3-Work-Failure':'storage_contention'},json:{ok:false,error:'PRIVATE_BACKEND_ERROR'}});
    if(url.pathname==='/api/agent-phone-shell-v1.php')return route.fulfill({status:503,json:{ok:false,error:'PRIVATE_RESPONSE_CANARY'}});
    if(url.pathname==='/api/cognitive-presentation-v510.php')return route.fulfill({status:503,json:{ok:false,error:'temporarily unavailable'}});
    if(url.pathname==='/api/phone-workspace-v1.php'){
      if(url.searchParams.has('held'))await new Promise(resolve=>releasePhone=resolve);
      return route.fulfill({status:503,headers:{'X-VP3-Phone-Component':'connections','X-VP3-Phone-Failure':'missing_column',
        'X-VP3-Phone-Source':'phone-workspace-v1.php','X-VP3-Phone-Line':'123'},json:{ok:false,error:'PRIVATE_RESPONSE_CANARY'}});
    }
    if(url.pathname==='/api/chat.php'){
     const body=route.request().postDataJSON();
     if(body.action==='history_findings')return route.fulfill({status:200,
       headers:{'Server-Timing':'card_top_of_mind;dur=5243.6, card_PRIVATE_CANARY;dur=3'},json:{ok:true,messages:[]}});
     if(body.action==='send'){
      sends.push(body);
      return route.fulfill({json:{ok:true,conversation_id:43,user_message_id:45,assistant_message_id:46,answer:'PRIVATE_ANSWER_CANARY'}});
     }
     if(body.action==='load'){
      if(stage==='pending'){await new Promise(r=>release=r);return route.fulfill({json:{ok:true,messages:[]}}).catch(()=>{});}
      if(stage==='failed')return route.fulfill({status:503,headers:{'Server-Timing':'card_gmail_priority;dur=2.5, card_PRIVATE_CANARY;dur=9, card_top_of_mind;dur=2014.1'},json:{ok:false,error:'PRIVATE_RESPONSE_CANARY'}});
      return route.fulfill({json:{ok:true,messages:[{id:1,role:'assistant',message:'Recovered history'}]}});
     }
     return route.fulfill({json:{ok:true,conversations:[],updates:[]}});
    }
    return route.fulfill({status:404});
   });
   const page=await context.newPage();page.setDefaultTimeout(8000);page.on('pageerror',e=>errors.push(e.name));
   await page.goto(origin,{waitUntil:'domcontentloaded'});await page.waitForFunction(()=>window.VP3_COGNITIVE_PRESENTATION);
   if(!missingCore)await page.locator('[data-chat-history-retry]').waitFor();
   const open=async()=>{await page.locator('#chatAgentBriefButton').focus();for(let n=0;n<3;n++)await page.keyboard.press('d');await page.locator('.chat-initiative-debug').waitFor();};
   await open();const panel=page.locator('.chat-initiative-debug'),connection=panel.locator('[data-initiative-debug-connection]');
   assert.match(await connection.innerText(),missingCore?/Chat script has not initialized/:/Latest history load: Failed.*Conversation 42.*HTTP 503.*Server error/);
   assert.match(await connection.innerText(),/Voice and Canvas: Waiting for Chat/);
   await page.evaluate(async()=>{
    window.VP3AgentPhoneShellV1={ownerId:1,activityStatus:()=>({enabled:true,stopped:false,delegated:false,checking:false,failures:3,retryAt:new Date(Date.now()+80000).toISOString()})};
    await fetch('/api/agent-phone-shell-v1.php?token=PRIVATE_QUERY_CANARY',{method:'POST',headers:{Authorization:'PRIVATE_HEADER_CANARY'},body:JSON.stringify({action:'activity',csrf_token:'PRIVATE_BODY_CANARY'})});
    await fetch('/api/phone-workspace-v1.php?action=state&conversation_id=42&agent_id=0&private=PRIVATE_QUERY_CANARY');
    await fetch('/api/gmail-inbox-initial-v1.php',{method:'POST',body:JSON.stringify({action:'check_overdue',csrf_token:'PRIVATE_BODY_CANARY',check_ref:'PRIVATE_CHECKPOINT_CANARY'})});
    await fetch('/api/player-library-v76.php?private=PRIVATE_QUERY_CANARY',{method:'POST',body:JSON.stringify({action:'recent_history',draft:'PRIVATE_DRAFT_CANARY'})}).catch(()=>{});
    for(const file of ['missing.js','broken-source.js']){const s=document.createElement('script');s.src='/'+file+'?token=PRIVATE_QUERY_CANARY';document.body.append(s);}
   });
   await page.waitForFunction(()=>window.VP3ChatConnectionDiagnosticsV1.snapshot().assets.length>=(document.querySelector('[src="/chat.js"]')&&!window.STONEFELLOW_CHAT_CONTINUITY_V87?3:2));
   const text=await connection.innerText();
   assert.match(text,/Phone activity polling: Backing off/);assert.match(text,/Phone consecutive failures: 3/);
   assert.match(text,/agent-phone-shell-v1.php.*HTTP 503/);assert.match(text,/player-library-v76.php.*No HTTP response/);
   assert.match(text,/phone-workspace-v1.php.*state.*HTTP 503/);assert.match(text,/gmail-inbox-initial-v1.php.*check_overdue.*HTTP 404/);
   assert.match(text,/Phone workspace: HTTP error.*HTTP 503/);assert.match(text,/Phone failure: connections.*missing_column.*phone-workspace-v1.php.*Line 123/);
   await page.waitForLoadState('load');
   const timings=await page.evaluate(async()=>{
    await fetch('/api/agent-top-of-mind-v1.php?view=work&key=PRIVATE_CANARY');
    await fetch('/api/chat.php',{method:'POST',body:JSON.stringify({action:'history_findings',message_ids:[210]})});
    return VP3ChatConnectionDiagnosticsV1.snapshot({includeFeatures:true});
   });
   assert.ok(timings.navigation.late.some(r=>r.kind==='img'&&!r.file));
   assert.doesNotMatch(JSON.stringify(timings.navigation),/PRIVATE_/);
   assert.ok(timings.navigation.beforeListeners>=0&&timings.navigation.listeners>=0);
   assert.equal(timings.requests.findLast(row=>row.endpoint==='agent-top-of-mind-v1.php').action,'work');
   assert.equal(timings.workFailure.stage,'specialists');
   assert.match(await connection.innerText(),/Last Top of Mind work error: HTTP 503 · specialists · storage_contention/);
   assert.equal(timings.findingRequest.cardTimes['Top of Mind'],5243.6);
   assert.match(await connection.innerText(),/Top of Mind history check: Completed.*5243.6 ms/);
   assert.doesNotMatch(JSON.stringify(timings),/PRIVATE_/);
   await page.evaluate(async()=>{
    const scope={owner:1,agent:0,binding:STONEFELLOW_CHAT.workingAttentionBinding,cid:window.STONEFELLOW_CHAT_CONTINUITY_V87?.conversationId?.()||0};
    const done=VP3ChatConnectionDiagnosticsV1.beginReport('top-of-mind',scope);
    await fetch('/api/agent-top-of-mind-v1.php?key=PRIVATE_CANARY');
    done('HTTP error',503);
    VP3ChatConnectionDiagnosticsV1.beginReport('top-of-mind',scope)('loaded',200,5);
    VP3ChatConnectionDiagnosticsV1.beginReport('activity-center',scope)('partial',200,2,{
      issues:{summary:'storage_error',session:'PRIVATE_CANARY'},sources:{eyes:{state:'unavailable',reason:'source_missing',rows:0,ms:53}}});
    await fetch('/api/team-chat-v320.php?private=PRIVATE_CANARY');
    await fetch('/api/cognitive-presentation-v510.php?action=initiative_diagnostics&scope=assessment&key=PRIVATE_CANARY');
    await fetch('/api/agent-activity-v94.php',{method:'POST',body:JSON.stringify({action:'heartbeat'})});
   });
   await page.evaluate(()=>{void fetch('/api/phone-workspace-v1.php?action=state&held=1');});
   await page.waitForFunction(()=>VP3ChatConnectionDiagnosticsV1.snapshot().phoneWorkspace.reason==='pending');
   await page.evaluate(async()=>{for(let i=0;i<50;i++)await fetch('/api/agent-chat-read-v1.php?action=sidebar');});
   assert.equal(await page.evaluate(()=>VP3ChatConnectionDiagnosticsV1.snapshot().requests.some(r=>r.endpoint==='phone-workspace-v1.php')),false);
   assert.ok(await page.evaluate(()=>Number.isFinite(VP3ChatConnectionDiagnosticsV1.snapshot().phoneWorkspace.waitMs)));
   const panelState=await page.evaluate(()=>VP3ChatConnectionDiagnosticsV1.snapshot({includeFeatures:true}));
   const log=panelState.processLines.join('\n');
   assert.match(log,/Top of Mind full report last issue.*HTTP 503.*specialists.*storage_contention/);
   assert.match(log,/Activity Center state.*partial.*summary storage_error.*eyes unavailable source_missing/);
   assert.match(log,/Chat heartbeat HTTP 409.*activity_busy 1/);
   assert.match(log,/Time to headers .*retained samples/);
   assert.match(log,/PHP session open 1 ms.*PHP session held 3 ms.*account decision session_missing \+ restored/);
   assert.match(log,/Team Chat read 130 ms.*Team Chat presence write 452 ms/);
   assert.match(log,/initiative_diagnostics .*checkpoint/);
   assert.doesNotMatch(log,/PRIVATE_/);
   assert.equal(panelState.features.find(row=>row.name==='Top of Mind').latest.action,'report');
   releasePhone();
   await page.waitForFunction(()=>VP3ChatConnectionDiagnosticsV1.snapshot().phoneWorkspace.reason==='http_error');
   await page.waitForFunction(()=>document.querySelector('[data-initiative-debug-connection]').textContent.includes('Phone failure: connections'));
   assert.match(await connection.innerText(),/Phone workspace: HTTP error.*HTTP 503/,'The latest Phone result survives unrelated polling and still finishes after eviction');
   assert.match(text,/missing.js.*asset_load_failed/);assert.match(text,/broken-source.js.*ReferenceError/);
   await page.evaluate(()=>{
    window.eyesDiagnostic={owner_user_id:1,agent_id:0,conversation_id:0,state:'off',motion_model:'ready',
      startup:{version:'eyes-startup-v1',state:'failed',stage:'participant_models',attempt:2,runtime_version:'3.3.6',
        participant_models:'unavailable',hand_models:'unloaded',cache_mode:'fresh_network',recovery_result:'failed',
        failure:{code:'model_unavailable',asset:'facemesh.json',status:404,message:'PRIVATE_PROVIDER_CANARY',url:'https://private.test/PRIVATE_URL_CANARY'}}};
    window.VP3AgentEyes={diagnostics:()=>eyesDiagnostic};
    window.VP3AgentMotion={diagnostics:()=>({enabled:false,tracking:'off',pause_reason:'window_unfocused',runtime_version:'pacing-metrics-v1',
      pinch_version:'1.7.0',extractor:'human-3.3.6',target_fps:30,metrics:{effective_fps:24.5,inference_p95_ms:22,queue_p95_ms:8,model_load_ms:140,inferred:120,repeated:4,stale:1},
      gesture_actions:{version:'gesture-actions-v1',mode:'preview',last:{gesture:'doublepinch',action:'focus_chat',result:'preview',detail:'PRIVATE_ACTION_CANARY'},label:'PRIVATE_MAPPING_CANARY'},
      sample:'PRIVATE_MOTION_CANARY',landmarks:'PRIVATE_LANDMARK_CANARY'})};
    window.dispatchEvent(new Event('vp3:motion-diagnostics-changed'));
   });
   await page.waitForFunction(()=>document.querySelector('.chat-initiative-debug').textContent.includes('Motion frame rate: 24.5 FPS'));
   assert.match(await panel.innerText(),/Motion p95: inference 22 ms.*queue 8 ms.*model load 140 ms/);
   assert.match(await panel.innerText(),/Motion pause reason: Window lost focus/);
   assert.match(await panel.innerText(),/Gesture actions: Preview only/);
   assert.match(await panel.innerText(),/Last gesture action: Double pinch → Focus Chat · Preview only/);
   assert.match(await panel.innerText(),/Camera readiness: Failed.*Participant models/);
   assert.match(await panel.innerText(),/Camera last failure: Model could not load.*facemesh.json.*HTTP 404/);
   assert.match(await panel.innerText(),/Camera model cache: Fresh network recovery/);
   assert.match(await panel.innerText(),/Camera recovery: Retry failed/);
   if(!missingCore){
    await fs.mkdir('/tmp/vp3-motion-qa',{recursive:true});
    for(const [name,width,height] of [['desktop',1366,768],['mobile',360,800]]){
     await page.setViewportSize({width,height});const motion=panel.locator('[data-initiative-debug-motion-runtime]');await motion.scrollIntoViewIfNeeded();
     const layout=await motion.evaluate(el=>({scroll:el.scrollWidth,client:el.clientWidth}));
     assert.ok(layout.scroll<=layout.client+1,'Motion diagnostics fit '+name);
     const startup=panel.locator('[data-initiative-debug-eyes-startup]');await startup.scrollIntoViewIfNeeded();
     const startupLayout=await startup.evaluate(el=>({scroll:el.scrollWidth,client:el.clientWidth}));
     assert.ok(startupLayout.scroll<=startupLayout.client+1,'Camera readiness diagnostics fit '+name);
     await startup.evaluate(el=>{const dialog=el.closest('dialog'),header=dialog.querySelector(':scope > header');dialog.scrollTop+=el.getBoundingClientRect().top-header.getBoundingClientRect().bottom-12;});
     await page.screenshot({path:'/tmp/vp3-motion-qa/runtime-ddd-'+name+'.png'});
    }
    await page.setViewportSize({width:1280,height:720});
   }
   await panel.getByRole('button',{name:'Copy report',exact:true}).click();
   await page.evaluate(()=>{
     const diag=window.VP3ChatConnectionDiagnosticsV1,chat=window.STONEFELLOW_CHAT;
     const scope={owner:1,agent:0,cid:window.STONEFELLOW_CHAT_CONTINUITY_V87?.conversationId?.()||0,binding:chat.workingAttentionBinding};
     const superseded=diag.beginReport('future',scope);
     diag.beginReport('future',scope)('wrong scope or format',200);
     superseded('loaded',200,7);
     diag.beginReport('location',scope)('loaded',200,0);
     diag.beginReport('advertising',scope)('timed out');
     if(diag.beginReport('PRIVATE_UNKNOWN_KEY',scope))throw Error('unexpected specialist key');
   });
   await page.evaluate(()=>fetch('/api/agent-activity-hub-v1.php?view=media&token=PRIVATE_FEATURE_TOKEN'));
   await page.evaluate(()=>fetch('/api/agent-task-controls-v1.php?action=replacement_pending&token=PRIVATE_FEATURE_TOKEN'));
   await page.waitForFunction(()=>document.querySelector('[data-initiative-debug-features]').textContent.includes('replacement_pending'));
   await panel.getByRole('button',{name:'Copy report',exact:true}).click();
   if (!missingCore) {
     const historyId=await page.evaluate(()=>VP3ChatConnectionDiagnosticsV1.snapshot().historyRequest.id);
     await page.evaluate(()=>fetch('/api/chat.php',{method:'POST',body:JSON.stringify({action:'load',conversation_id:42,before_message_id:15})}));
     assert.equal(await page.evaluate(()=>VP3ChatConnectionDiagnosticsV1.snapshot().historyRequest.id),historyId,'Paging cannot replace the opening request in Debug');
   }
   const copied=await page.evaluate(()=>window.copiedDebug);assert.match(copied,/Chat connection:/);assert.match(copied,/Phone failure: connections.*missing_column/);assert.doesNotMatch(copied,/PRIVATE_|Authorization|csrf_token|\?token/);
   assert.match(copied,/Specialist reports: agent-activity-hub-v1.php · media · HTTP 404/);
   assert.match(copied,/Future specialist:.*Panel: wrong scope or format · HTTP 200/);
   assert.match(copied,/Location:.*Panel: loaded · HTTP 200 · 0 returned rows/);
   assert.match(copied,/Advertising Specialist:.*Panel: timed out/);
   if (!missingCore) assert.match(copied,/Card preparation by type \(slowest first\)\n  Top of Mind · 2014.1 ms\n  Priority Gmail · 2.5 ms/);
   assert.match(copied,/Decisions · owner.heartbeat × 1 · overlap.assessment × 2/);
   assert.match(copied,/Owner row lock · cumulative wait 27 ms · cumulative hold 8 ms/);
   assert.match(copied,/overlapping local holder · job.*account row lock wait 25 ms/);
   assert.match(copied,/Navigation to DOM ready: \d+ ms/);
   assert.match(copied,/Shopping, replacements and trip recaps: agent-task-controls-v1.php · replacement_pending/);
   assert.match(copied,/Motion versions: pacing-metrics-v1.*Pinch 1.7.0.*human-3.3.6/);
   assert.match(copied,/Camera runtime: Human 3.3.6.*eyes-startup-v1/);
   assert.match(copied,/Last gesture action: Double pinch → Focus Chat · Preview only/);
   assert.doesNotMatch(JSON.stringify(await page.evaluate(()=>VP3ChatConnectionDiagnosticsV1.snapshot())),/PRIVATE_/);
   const downloading=page.waitForEvent('download');await panel.getByRole('button',{name:'Download report',exact:true}).click();const download=await downloading;
   assert.match(download.suggestedFilename(),/^VP3-Chat-Diagnostics-.*\.txt$/);
   const report=await fs.readFile(await download.path(),'utf8');assert.match(report,/Chat connection:/);assert.doesNotMatch(report,/PRIVATE_/);checks++;
   assert.match(report,/Motion frames: 120 inferred.*4 repeated.*1 stale/);
   assert.match(report,/Camera startup attempt: 2.*manual retry/);
   assert.match(report,/Gesture actions: Preview only/);
   assert.match(report,/Camera recovery: Retry failed/);
   await page.evaluate(()=>{const startup=eyesDiagnostic.startup;startup.last_failure={...startup.failure,stage:'participant_models'};startup.failure=null;startup.state='ready';startup.stage='ready';startup.recovery_result='recovered';window.dispatchEvent(new Event('vp3:eyes-diagnostics-changed'));});
   await page.waitForFunction(()=>document.querySelector('.chat-initiative-debug').textContent.includes('Camera recovery: Recovered'));
   assert.match(await panel.innerText(),/Camera last failure: Model could not load.*Participant models.*facemesh.json.*HTTP 404/);
   await panel.getByRole('button',{name:'Copy report',exact:true}).click();
   const recoveredReport=await page.evaluate(()=>copiedDebug);assert.match(recoveredReport,/Camera recovery: Recovered/);assert.match(recoveredReport,/facemesh.json.*HTTP 404/);assert.doesNotMatch(recoveredReport,/PRIVATE_/);
   await page.evaluate(()=>{eyesDiagnostic.startup.failure={code:'PRIVATE_CODE_CANARY',asset:'PRIVATE_ASSET_CANARY',status:'PRIVATE_STATUS_CANARY'};window.dispatchEvent(new Event('vp3:eyes-diagnostics-changed'));});
   assert.doesNotMatch(await panel.innerText(),/PRIVATE_/,'Readiness fields are individually allowlisted');
   for(const mismatch of [{owner_user_id:2},{agent_id:2},{conversation_id:999}]){
    await page.evaluate(patch=>{window.eyesDiagnostic={...eyesDiagnostic,owner_user_id:1,agent_id:0,conversation_id:0,...patch};window.dispatchEvent(new Event('vp3:eyes-diagnostics-changed'));},mismatch);
    assert.equal(await panel.locator('[data-initiative-debug-eyes-startup]').isVisible(),false,'Readiness belongs to the current owner, Agent and Chat');
   }
   await page.evaluate(()=>{VP3AgentEyes.diagnostics=()=>({owner_user_id:2,agent_id:0,conversation_id:0,state:'off'});window.dispatchEvent(new Event('vp3:motion-diagnostics-changed'));});
   assert.doesNotMatch(await panel.innerText(),/Motion frame rate:/,'A foreign owner cannot contribute motion diagnostics');
   await panel.getByRole('button',{name:'Close',exact:true}).click();
   if(!missingCore){
    await page.clock.install();await page.clock.pauseAt(new Date(Date.now()+1000));stage='pending';await page.locator('[data-chat-history-retry]').click();await open();
    assert.match(await connection.innerText(),/Chat connection: Loading the conversation/);
    await page.clock.runFor(30020);
    await page.waitForFunction(()=>VP3ChatConnectionDiagnosticsV1.snapshot().history.reason==='timeout');
    assert.match(await connection.innerText(),/Latest history load: Failed.*Timed out/);
    release?.();await panel.getByRole('button',{name:'Close',exact:true}).click();stage='ready';await page.locator('[data-chat-history-retry]').click();
    await page.waitForFunction(()=>STONEFELLOW_CHAT_CONTINUITY_V87.isReady()&&!STONEFELLOW_CHAT_CONTINUITY_V87.isRestoring());
    await open();assert.match(await connection.innerText(),/Chat connection: Ready/);assert.match(await connection.innerText(),/Latest history load: Loaded.*Conversation 42/);
    assert.doesNotMatch(await connection.innerText(),/Card preparation by type/,'A retry without timings clears the previous attempt');
    await panel.getByRole('button',{name:'Close',exact:true}).click();stage='pending';
    await page.evaluate(()=>{void STONEFELLOW_CHAT_CONTINUITY_V87.openConversation(43);});
    await page.waitForFunction(()=>VP3ChatConnectionDiagnosticsV1.snapshot().history.conversationId===43);
    assert.equal(await page.evaluate(()=>VP3ChatConnectionDiagnosticsV1.snapshot().ready),false,'A conversation switch must not report the previous Chat as ready');
    await open();assert.match(await connection.innerText(),/Voice and Canvas: Waiting for Chat/);
    const pendingPanel=await panel.elementHandle();
    release?.();
    await page.waitForFunction(()=>STONEFELLOW_CHAT_CONTINUITY_V87.conversationId()===43&&!STONEFELLOW_CHAT_CONTINUITY_V87.isRestoring());
    assert.ok(await pendingPanel.evaluate(el=>el.isConnected&&el.open),'DDD stays open when the same conversation finishes loading');
    await panel.getByText(/Chat connection: Ready/).first().waitFor();
    assert.match(await connection.innerText(),/Chat connection: Ready/);
    assert.deepEqual(sends,[],'Diagnostics and retry must not create an AI turn');checks++;
    await panel.getByRole('button',{name:'Close',exact:true}).click();
    await page.locator('#chatInput').fill('PRIVATE_TEXT_CANARY');
    await page.locator('#chatForm').evaluate(form=>form.requestSubmit());
    await page.waitForFunction(()=>VP3ChatConnectionDiagnosticsV1.snapshot().turn?.state==='reply',null,{timeout:4500,polling:30});
    await page.clock.runFor(100);
    const sampled=await page.evaluate(()=>VP3ChatConnectionDiagnosticsV1.snapshot().turn);
    assert.equal(sends.length,1);
    assert.ok(sampled.request<=sampled.response&&sampled.response<=sampled.decoded&&sampled.decoded<=sampled.total&&sampled.total<=sampled.frame);
    await open();
    assert.match(await connection.innerText(),/Reply added to Chat.*Request to response.*Send to next frame/);
    assert.doesNotMatch(await connection.innerText(),/PRIVATE_TEXT_CANARY|PRIVATE_ANSWER_CANARY/);checks++;

   }
   await page.evaluate(()=>{window.STONEFELLOW_CHAT.userId=2;window.dispatchEvent(new Event('vp3:chat-connection-diagnostics-changed'));});
   assert.equal(await panel.count(),0);assert.equal(await page.evaluate(()=>VP3ChatConnectionDiagnosticsV1.snapshot()),null);checks++;
   console.log('ok - ddd connection report, copy/download and owner fence with '+(missingCore?'missing Chat script':'failed and recovered history'));
  }finally{release?.();releasePhone?.();await context.close();}
 }
 console.log('CHAT_CONNECTION_DIAGNOSTICS=PASS ('+checks+' journeys)');
}finally{await browser.close();}
