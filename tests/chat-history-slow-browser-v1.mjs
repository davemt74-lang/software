import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import path from 'node:path';
import {createRequire} from 'node:module';
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const names=['chat.js','chat-voice.js','chat-connection-diagnostics-v1.js','chat-media-research-v1.js',
 'chat.css','chat-header-ui.css','chat-tools.css','chat-media-research-v1.css','stonefellow-ui.css'];
const sources=Object.fromEntries(await Promise.all(names.map(async name=>[name,await fs.readFile(new URL('../'+name,import.meta.url),'utf8')])));
const browser=await chromium.launch({headless:true,executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
const origin='https://chat-history-slow.test';
const artifacts=path.resolve(process.env.VP3_CHAT_HISTORY_ARTIFACTS||'test-results/chat-history-slow');
await fs.mkdir(artifacts,{recursive:true});
const html=`<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<link rel="stylesheet" href="/chat.css"><link rel="stylesheet" href="/chat-header-ui.css"><link rel="stylesheet" href="/chat-tools.css"><link rel="stylesheet" href="/chat-media-research-v1.css">
<style>.chat-app{grid-template-columns:minmax(0,1fr)}.chat-main{min-width:0}body{margin:0}.chat-thread{min-height:0}#newChatButton{margin:12px}[hidden]{display:none!important}</style>
<body><div class="chat-app"><main class="chat-main">
<header class="chat-topbar member-header"><button class="chat-icon-button" id="newChatButton" aria-label="New Chat">+</button><div class="chat-topbar-title"><strong>Agent Chat</strong><span>VP3</span></div><div class="chat-topbar-actions">
<button class="chat-notification-link" aria-label="Activity Center">◦</button><div class="chat-top-menu member-profile-menu" id="chatProfileMenu"><button class="chat-top-avatar" aria-label="Agent and voice controls">DE</button></div></div></header>
<nav hidden><div id="chatHistory"></div></nav>
<section class="chat-thread" id="chatThread" data-view="chat"><div id="chatWelcome"></div></section>
<div class="chat-composer-shell" id="chatComposerShell"><form class="chat-composer" id="chatForm"><textarea id="chatInput" aria-label="Message"></textarea><button id="sendChatButton" aria-label="Send">↑</button><button id="chatVoiceButton" type="button" hidden>Voice</button></form><div id="chatVoiceStatus"></div></div>
</main></div><script>window.STONEFELLOW_CHAT={userId:1,agentId:0,initialConversationId:35,initialView:'chat',endpoint:'/api/chat-v236.php',csrf:'fixture',workingAttentionBinding:'owner-session'};
window.VP3_MEDIA_RESEARCH_V1={ownerKey:'1',agentId:0,csrfToken:'fixture',workingAttentionBinding:'owner-session',endpoint:'/api/media-research-v1.php'};
const b=document.getElementById('chatVoiceButton');window.STONEFELLOW_CHAT_VOICE_BOOT={button:b,legacyDormant:true};b.id='chatVoiceButtonLegacyDormant';
</script><script src="/chat-connection-diagnostics-v1.js"></script><script src="/chat.js"></script><script src="/chat-media-research-v1.js"></script><script src="/chat-voice.js"></script></body></html>`;
let journeys=0;
try{
 for(const viewport of [{width:1280,height:800},{width:390,height:844},{width:320,height:720}]){
  for(const mode of ['slow-success','timeout-retry']){
   const context=await browser.newContext({viewport,hasTouch:viewport.width<600});
   let release,working=false;const requests=[],errors=[];
   try{
    await context.route(origin+'/**',async route=>{
     const name=new URL(route.request().url()).pathname.slice(1);
     if(!name)return route.fulfill({contentType:'text/html',body:html});
     if(sources[name])return route.fulfill({contentType:name.endsWith('.css')?'text/css':'text/javascript',body:sources[name]});
     const input=route.request().postDataJSON();requests.push({name,input});
     if(input.action==='load'){
      if(!working)await new Promise(resolve=>release=resolve);
      return route.fulfill({json:{ok:true,messages:[{id:31,role:'assistant',message:'Your saved conversation is open.'}]}}).catch(()=>{});
     }
     if(name==='api/media-research-v1.php')return route.fulfill({json:{ok:true,library:{protocol:'vp3_media_research_v1',owner_user_id:1,agent_id:0,
      conversation_id:35,view:input.view,query:input.query,items:[],next_cursor:null}}});
     return route.fulfill({json:{ok:true,conversations:[],updates:[]}});
    });
    const page=await context.newPage();page.setDefaultTimeout(5000);page.on('pageerror',error=>errors.push(error.message));
    await page.clock.install();await page.goto(origin,{waitUntil:'domcontentloaded'});
    await page.waitForFunction(()=>Boolean(window.VP3MediaResearchV1)&&STONEFELLOW_CHAT_CONTINUITY_V87.isRestoring());
    await page.locator('#chatInput').fill('Keep this draft while opening Chat');
    const library=page.getByRole('button',{name:'Research library',exact:true});
    assert.equal(await library.locator('svg').count(),1);assert.equal(await library.innerText(),'');
    assert.match(await library.getAttribute('title'),/saved artist and topic reports/);
    const header=await library.evaluate(element=>{
     const profile=document.querySelector('.member-profile-menu'),a=element.getBoundingClientRect(),b=profile.getBoundingClientRect();
     return {last:profile===profile.parentElement.lastElementChild,before:a.right<=b.left,visible:a.left>=0&&b.right<=innerWidth,
      width:a.width,height:a.height,overflow:document.documentElement.scrollWidth>innerWidth};
    });
    assert.ok(header.last&&header.before&&header.visible&&!header.overflow,JSON.stringify(header));
    assert.ok(header.width>=34&&header.height>=34);
    await library.click();
    assert.match(await page.locator('[data-chat-turn-notice]').innerText(),/saved artist and topic reports.*when Chat connects/s);
    assert.ok(!requests.some(request=>request.name==='api/media-research-v1.php'));
    await page.clock.runFor(10020);
    assert.equal(await page.locator('[data-chat-history-retry]').count(),0,'A slow successful history read must survive the old 10-second cutoff');
    assert.match(await page.locator('#chatRecoveryStatus').innerText(),/Still opening/);
    assert.equal(await page.evaluate(()=>VP3ChatConnectionDiagnosticsV1.snapshot().history.state),'loading');
    if(mode==='timeout-retry'){
     await page.clock.runFor(20020);await page.locator('[data-chat-history-retry]').waitFor();
     assert.equal(await page.evaluate(()=>VP3ChatConnectionDiagnosticsV1.snapshot().history.reason),'timeout');
     await library.click();assert.equal(await page.locator('[data-chat-history-retry]').count(),1,'An unavailable tool must not erase the history retry control');
     working=true;release();await page.locator('[data-chat-history-retry]').click();
    }else{working=true;release();}
    await page.waitForFunction(()=>STONEFELLOW_CHAT_CONTINUITY_V87.isReady()&&!STONEFELLOW_CHAT_CONTINUITY_V87.isRestoring());
    assert.match(await page.locator('[data-chat-message-id="31"]').innerText(),/saved conversation is open/);
    assert.equal(await page.locator('#chatInput').inputValue(),'Keep this draft while opening Chat');
    assert.equal(await page.locator('#chatRecoveryStatus').isVisible(),false);
    assert.equal(await page.locator('[data-chat-turn-notice]').count(),0);
    assert.equal(await page.evaluate(()=>STONEFELLOW_CHAT_CONTINUITY_V87.conversationId()),35);
    const loads=requests.filter(request=>request.input.action==='load');
    assert.equal(loads[0].input.compact_history,undefined);
    if(mode==='timeout-retry')assert.equal(loads.at(-1).input.compact_history,true);
    await library.click();await page.locator('[data-media-research-library]').waitFor({state:'visible'});
    await page.getByText('No earlier artist or topic research is available yet.',{exact:false}).waitFor();
    await page.getByRole('button',{name:'Back to Chat',exact:true}).click();
    assert.equal(await page.locator('#chatInput').inputValue(),'Keep this draft while opening Chat');
    assert.ok(requests.every(request=>!['send','new'].includes(request.input.action)),'Recovery and library navigation perform no model turn');
    assert.deepEqual(errors,[]);
    if(mode==='slow-success')await page.screenshot({path:path.join(artifacts,'chat-recovered-'+viewport.width+'.png')});
    journeys++;console.log('ok - '+mode+', Research Library and profile-last header at '+viewport.width+'px');
   }finally{release?.();await context.close();}
  }
 }
 // Starting New Chat must cancel an old load promptly, including when the
 // transport ignores cancellation and delivers a stale body later.
 {
  const context=await browser.newContext();let release,created=0;
  try{
   await context.route(origin+'/**',async route=>{
    const name=new URL(route.request().url()).pathname.slice(1);
    if(!name)return route.fulfill({contentType:'text/html',body:html});
    if(sources[name])return route.fulfill({contentType:name.endsWith('.css')?'text/css':'text/javascript',body:sources[name]});
    const input=route.request().postDataJSON();
    if(input.action==='load'){await new Promise(resolve=>release=resolve);return route.fulfill({json:{ok:true,messages:[{id:31,role:'assistant',message:'Stale history'}]}}).catch(()=>{});}
    if(input.action==='new'){created++;return route.fulfill({json:{ok:true,conversation_id:36}});}
    return route.fulfill({json:{ok:true,conversations:[],updates:[]}});
   });
   const page=await context.newPage();await page.clock.install();await page.goto(origin,{waitUntil:'domcontentloaded'});
   await page.waitForFunction(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87?.isRestoring());
   await page.locator('#chatInput').fill('Keep my draft when starting New Chat');
   assert.equal(created,0,'A slow restore never starts New Chat on its own');
   await page.getByRole('button',{name:'New Chat',exact:true}).click();
   await page.waitForFunction(()=>STONEFELLOW_CHAT_CONTINUITY_V87.isReady()&&!STONEFELLOW_CHAT_CONTINUITY_V87.isRestoring()&&STONEFELLOW_CHAT_CONTINUITY_V87.conversationId()===36);
   release();await page.clock.runFor(10020);
   assert.equal(created,1,'One + click creates exactly one chat');
   assert.equal(await page.evaluate(()=>STONEFELLOW_CHAT_CONTINUITY_V87.conversationId()),36);
   assert.equal(await page.locator('#chatInput').inputValue(),'Keep my draft when starting New Chat');
   assert.equal(await page.locator('[data-chat-message-id="31"]').count(),0);
   assert.equal(await page.locator('#chatRecoveryStatus').isVisible(),false);
   journeys++;console.log('ok - New Chat cancels the old history load without waiting for its deadline');
  }finally{release?.();await context.close();}
 }
 console.log('CHAT_HISTORY_SLOW=PASS ('+journeys+' browser journeys)');
}finally{await browser.close();}
