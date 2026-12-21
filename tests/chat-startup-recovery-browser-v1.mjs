import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import {createRequire} from 'node:module';
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const sources=Object.fromEntries(await Promise.all(['chat.js','chat-voice.js','agent-phone-shell-v1.js'].map(async name=>[name,await fs.readFile(new URL('../'+name,import.meta.url),'utf8')])));
const browser=await chromium.launch({headless:true,executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
const origin='https://chat-startup-recovery.test';let checks=0;
const markup=`<!doctype html><meta charset="utf-8"><button id="newChatButton">New Chat</button><div id="chatHistory"></div>
<section id="chatThread" data-view="chat"><div id="chatWelcome"></div></section>
<form id="chatForm"><textarea id="chatInput"></textarea><button id="sendChatButton">Send</button><button id="chatVoiceButton" type="button">Voice</button></form><div id="chatVoiceStatus"></div>
<script>window.STONEFELLOW_CHAT={userId:1,agentId:0,initialConversationId:42,initialView:'chat',endpoint:'/api/chat.php',csrf:'fixture',workingAttentionBinding:'owner-session'};
const b=document.getElementById('chatVoiceButton');window.STONEFELLOW_CHAT_VOICE_BOOT={button:b,legacyDormant:true};b.id='chatVoiceButtonLegacyDormant';</script><script src="/chat.js"></script><script src="/chat-voice.js"></script>`;
try{
 for(const failure of [500,503,419,400,'network','malformed','timeout']){
  const context=await browser.newContext();let working=false,release,loads=0;const requests=[],errors=[];
  try{
   await context.addInitScript(()=>{
    window.nativeStarts=0;window.SpeechRecognition=class{start(){window.nativeStarts++;}stop(){}abort(){}};
    window.speechSynthesis={cancel(){}};
   });
   await context.route(origin+'/**',async route=>{
    const url=new URL(route.request().url());
    if(url.pathname==='/')return route.fulfill({contentType:'text/html',body:markup});
    if(sources[url.pathname.slice(1)]){
     // A refreshed 419 session has a new document before Chat's runtime loads.
     if(failure===419&&working&&url.pathname==='/chat.js')await new Promise(resolve=>setTimeout(resolve,150));
     return route.fulfill({contentType:'text/javascript',body:sources[url.pathname.slice(1)]});
    }
    const input=route.request().postDataJSON();requests.push(input);
    if(input.action==='new')return route.fulfill({json:{ok:true,conversation_id:73}});
    if(input.action==='load'){
     loads++;
     if(!working){
      if(failure==='network')return route.abort('failed');
      if(failure==='timeout'){await new Promise(r=>release=r);return route.fulfill({json:{ok:true,messages:[]}}).catch(()=>{});}
      if(failure==='malformed')return route.fulfill({json:{ok:true,messages:null}});
      return route.fulfill({status:failure,json:{ok:false,error:'SQLSTATE private-provider-key-canary'}});
     }
     return route.fulfill({json:{ok:true,messages:[{id:1,role:'assistant',message:'Recovered saved conversation'}]}});
    }
    return route.fulfill({json:{ok:true,updates:[],conversations:[]}});
   });
   const page=await context.newPage();page.setDefaultTimeout(5000);page.on('pageerror',e=>errors.push(e.message));
   if(failure==='timeout')await page.clock.install();
   await page.goto(origin,{waitUntil:'domcontentloaded'});
   if(failure==='timeout'){await page.waitForFunction(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87?.isRestoring());await page.clock.runFor(30020);}
   const retry=page.locator('[data-chat-history-retry]');await retry.waitFor();
   assert.equal(await page.evaluate(()=>STONEFELLOW_CHAT_CONTINUITY_V87.isReady()),false);
   assert.doesNotMatch(await page.locator('#chatRecoveryStatus').innerText(),/SQLSTATE|private-provider/);
   await page.locator('#chatInput').fill('Keep my unsent draft');assert.equal(await retry.count(),1,'Typing must retain the recovery control');
   await page.locator('#sendChatButton').click();assert.equal(await retry.count(),1,'A blocked send must retain the recovery control');
   await page.locator('#chatVoiceButton').click();
   try{await page.waitForFunction(()=>document.getElementById('chatVoiceStatus').textContent.includes('Chat has not connected'));}
   catch(error){console.log({failure,errors,state:await page.evaluate(()=>({voice:document.getElementById('chatVoiceStatus').textContent,ready:STONEFELLOW_CHAT_CONTINUITY_V87.isReady(),enabled:window.VP3ConversationControls?.isEnabled?.(),starts:window.nativeStarts}))});throw error;}
   assert.equal(await page.evaluate(()=>nativeStarts),0,'Unready Chat must not capture or dispatch speech');
   working=true;release?.();
   await retry.click();
   await page.waitForFunction(()=>{
    const continuity=window.STONEFELLOW_CHAT_CONTINUITY_V87;
    return continuity?.isReady()&&!continuity.isRestoring();
   });
   assert.equal(await page.locator('[data-chat-message-id="1"]').textContent().then(t=>t.includes('Recovered saved conversation')),true);
   assert.ok(requests.every(r=>!['send','new'].includes(r.action)),'Recovery never sends or creates a Chat');
   if(failure===419){
    assert.equal(await page.evaluate(()=>JSON.parse(sessionStorage.getItem('vp3:chat:drafts:1:0'))[0].text),'Keep my unsent draft','A refreshed session preserves the disconnected draft in New Chat');
    await page.locator('#newChatButton').click();
   }
   assert.equal(await page.locator('#chatInput').inputValue(),'Keep my unsent draft');
   assert.equal(await page.locator('#chatVoiceStatus').innerText(),'','A recovered Chat clears the stale connection warning');
   assert.equal(loads,2,'Recovery loads the original conversation once without retrying a model run');
   assert.equal(requests.filter(r=>r.action==='send').length,0);
   assert.equal(requests.filter(r=>r.action==='new').length,failure===419?1:0,'Only an explicit New Chat click creates a conversation');assert.deepEqual(errors,[]);
   checks++;console.log('ok - saved Chat and voice recover after '+failure);
  }finally{release?.();await context.close();}
 }
 // A detached retry control cannot reopen a previous Chat after owner intent or identity changes.
 for(const change of ['new-chat','account','participant']){
  const context=await browser.newContext();let loads=0;
  try{
   await context.route(origin+'/**',async route=>{
    const url=new URL(route.request().url());
    if(url.pathname==='/')return route.fulfill({contentType:'text/html',body:markup});
    if(sources[url.pathname.slice(1)])return route.fulfill({contentType:'text/javascript',body:sources[url.pathname.slice(1)]});
    const input=route.request().postDataJSON();if(input.action==='load'){loads++;return route.fulfill({status:503,json:{ok:false,error:'Temporary failure'}});}
    return route.fulfill({json:{ok:true,updates:[],conversations:[]}});
   });
   const page=await context.newPage();await page.goto(origin);await page.locator('[data-chat-history-retry]').waitFor();
   const stale=await page.locator('[data-chat-history-retry]').elementHandle();
   if(change==='new-chat')await page.locator('#newChatButton').click();
   else await page.evaluate(kind=>{
    if(kind==='account')window.STONEFELLOW_CHAT.userId=2;
    else window.dispatchEvent(new Event('vp3:participant-selection-changed'));
   },change);
   await stale.evaluate(button=>button.click());
   assert.equal(loads,1);checks++;
  }finally{await context.close();}
 }
 // Repeated background failures back off, and a successful read resets the normal cadence.
 {
  const context=await browser.newContext();let requests=0,working=false;
  try{
   await context.route(origin+'/**',async route=>{
    if(new URL(route.request().url()).pathname==='/')return route.fulfill({contentType:'text/html',body:`<!doctype html><body><h1>Private page</h1><script>window.VP3_AGENT_PHONE_SHELL_V1={enabled:true,owner_id:1,endpoint:'/api/agent-phone-shell-v1.php',csrf:'fixture',binding:'owner-session'};</script><script src="/agent-phone-shell-v1.js"></script>`});
    if(route.request().url().endsWith('/agent-phone-shell-v1.js'))return route.fulfill({contentType:'text/javascript',body:sources['agent-phone-shell-v1.js']});
    requests++;return route.fulfill({status:working?200:503,json:working?{ok:true,owner_user_id:1,updates:[]}:{ok:false,error:'Temporarily unavailable'}});
   });
   const page=await context.newPage();await page.clock.install();await page.clock.pauseAt(new Date(Date.now()+1000));await page.goto(origin);await page.bringToFront();
   await page.waitForFunction(()=>Boolean(window.VP3AgentPhoneShellV1));await page.waitForTimeout(50);assert.equal(requests,1);
   await page.clock.runFor(10000);await page.evaluate(()=>VP3AgentPhoneShellV1.refresh());assert.equal(requests,1);
   await page.clock.runFor(10000);await page.waitForTimeout(50);assert.equal(requests,2);
   await page.clock.runFor(30000);await page.evaluate(()=>window.dispatchEvent(new Event('focus')));assert.equal(requests,2);
   await page.clock.runFor(10000);await page.waitForTimeout(50);assert.equal(requests,3);
   working=true;await page.clock.runFor(80000);await page.waitForTimeout(50);assert.equal(requests,4);
   await page.clock.runFor(10000);await page.waitForTimeout(50);assert.equal(requests,5);checks++;
   const deferred=await page.evaluate(async()=>{
    const fetch=window.fetch;
    window.fetch=async()=>{throw Object.assign(new DOMException('Background queue full','AbortError'),{vp3QueueDeferred:true});};
    try{await VP3AgentPhoneShellV1.refresh();return VP3AgentPhoneShellV1.activityStatus();}
    finally{window.fetch=fetch;}
   });
   assert.equal(deferred.deferred,true);assert.equal(deferred.failures,0);assert.equal(deferred.retryAt,null);
   await page.clock.runFor(10000);await page.waitForTimeout(50);assert.equal(requests,6);
   assert.equal(await page.evaluate(()=>VP3AgentPhoneShellV1.activityStatus().deferred),false);checks++;
  }finally{await context.close();}
 }
 console.log('CHAT_STARTUP_RECOVERY=PASS ('+checks+' browser journeys)');
}finally{await browser.close();}
