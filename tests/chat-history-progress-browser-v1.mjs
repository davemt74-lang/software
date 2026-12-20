import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import path from 'node:path';
import {execFileSync} from 'node:child_process';
import {createRequire} from 'node:module';
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const files=['chat.js','chat.css','agent-orb.css','chat-loading-progress-v1.js','chat-connection-diagnostics-v1.js','chat-message-unread-v1.js','chat-message-unread-v1.css'];
const sources=Object.fromEntries(await Promise.all(files.map(async name=>[name,await fs.readFile(new URL('../'+name,import.meta.url),'utf8')])));
const origin='https://chat-progress.test';
const oldFixture=await fs.readFile(new URL('./chat-history-slow-browser-v1.mjs',import.meta.url),'utf8');
const base=oldFixture.match(/const html=`([\s\S]*?)`;/)?.[1];assert.ok(base&&!base.includes('${'),'Reuse the established static Chat test shell');
const shell=await fs.readFile(new URL('../chat-legacy-v108.php',import.meta.url),'utf8');
const startup=shell.match(/<div id="chatStartupProgress"[\s\S]*?<\/script>/)?.[0];
assert.ok(startup,'Use the initial counter from the real page template');
const html=base.replace('initialConversationId:35','mainFeedConversationId:37,initialConversationId:35').replace('<div id="chatWelcome">',startup+'<div id="chatWelcome">').replace('</style>','#chatThread{height:650px;max-height:calc(100vh - 180px);overflow-y:auto;flex:none}</style>').replace('</body>', '<aside class="vp3-orb-root"><button type="button" class="vp3-orb-ball" aria-label="Open Agent Chat"><span class="vp3-public-orb"></span></button><span class="vp3-orb-state"><span data-orb-voice-state>Ready</span></span></aside><script>window.VP3_CHAT_MESSAGE_UNREAD_V1={endpoint:"/api/agent-chat-read-v1.php"};window.VP3_ORB_CONFIG={ownerKey:"1",workingAttentionBinding:"owner-session"};</script><link rel="stylesheet" href="/agent-orb.css"><script src="/chat-loading-progress-v1.js"></script><link rel="stylesheet" href="/chat-message-unread-v1.css"><script src="/chat-message-unread-v1.js"></script></body>');
// Open the real Connections page, rendered against an isolated inbox delivery.
const connectionsFixture=new URL('./fixtures/gmail-inbox-initial-page-v1.php',import.meta.url);
const inboxPage=execFileSync(process.env.VP3_PHP_BINARY||'php',[connectionsFixture.pathname,'app=gmail',JSON.stringify({
 state:'idle',inbox_background:{state:'checked'},latest_post_url:'/chat.php?agent=system&conversation_id=35&message_id=18',
})],{encoding:'utf8'});
const browser=await chromium.launch({headless:true,executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
const artifacts=path.resolve(process.env.VP3_CHAT_PROGRESS_ARTIFACTS||'test-results/chat-history-progress');await fs.mkdir(artifacts,{recursive:true});
let cases=0;
try{
 for(const width of [1280,390,320]){
  const context=await browser.newContext({viewport:{width,height:850}}),page=await context.newPage();
  let initialRelease,olderRelease,pauseOlder=false,olderError=false,initialPause=true;const errors=[],requests=[],acks=[];
  page.on('pageerror',e=>errors.push(e.message));
  await context.route(origin+'/**',async route=>{
   const name=new URL(route.request().url()).pathname.slice(1);
   if(name==='connections.php')return route.fulfill({contentType:'text/html',body:inboxPage});
   if(name==='chat.php')return route.fulfill({contentType:'text/html',body:html});
   if(!name)return route.fulfill({contentType:'text/html',body:html});
   if(sources[name])return route.fulfill({contentType:name.endsWith('.css')?'text/css':'text/javascript',body:sources[name]});
   if(name.endsWith('.js')||name.endsWith('.css'))return route.fulfill({body:'',contentType:name.endsWith('.js')?'text/javascript':'text/css'});
   let input={};try{input=route.request().postDataJSON()||{};}catch{}requests.push(input);
   if(name==='api/agent-chat-read-v1.php'){
    const params=new URL(route.request().url()).searchParams;
    if(params.get('action')==='sidebar')return route.fulfill({json:{ok:true,conversations:[]}});
    const ids=input.message_ids||(params.get('message_ids')||'').split(',').filter(Boolean).map(Number);
    const cid=input.conversation_id||Number(params.get('conversation_id'));
    if(input.action==='acknowledge')acks.push(...ids);
    return route.fulfill({json:{ok:true,agent_id:0,conversation_id:cid,message_ids:ids,unread_message_ids:cid===37?ids.filter(id=>id>=33&&!acks.includes(id)):[]}});
   }
   if(input.action==='load'){
    if(initialPause&&!input.before_message_id&&input.conversation_id===35)await new Promise(resolve=>initialRelease=resolve);
    if(input.before_message_id&&pauseOlder)await new Promise(resolve=>olderRelease=resolve);
    if(olderError&&input.before_message_id)return route.fulfill({status:503,json:{ok:false,error:'Unavailable'}}).catch(()=>{});
    if(input.source_message_id===18 && input.conversation_id===35){
     return route.fulfill({json:{ok:true,conversation:{id:35},messages:[{id:18,role:'assistant',message:'Gmail inbox update for this scan'}]}});
    }
    const forward=input.after_message_id||(!input.before_message_id&&input.conversation_id===37?32:0);
    const bound=input.through_message_id||125;
    const end=input.conversation_id===36?1001:forward?Math.min(bound,forward+15):Math.min(125,(input.before_message_id||126)-1),start=input.conversation_id===36?1001:forward?forward+1:Math.max(1,end-14);
    const messages=Array.from({length:end-start+1},(_,i)=>({id:start+i,role:'assistant',message:'Saved message '+(start+i)}));
    return route.fulfill({json:{ok:true,conversation:{id:input.conversation_id},messages,history_page:{version:1,limit:15,has_more:start>1&&input.conversation_id!==36,before_message_id:start,has_newer:input.conversation_id===37&&end<bound,after_message_id:end,latest_message_id:input.conversation_id===36?1001:125,oldest_unread_message_id:input.conversation_id===37&&!input.before_message_id&&!input.after_message_id?33:0}}}).catch(()=>{});
   }
   return route.fulfill({json:{ok:true,conversations:[],updates:[],messages:[]}}).catch(()=>{});
  });
  try{
   await page.clock.install();await page.goto(origin);await page.waitForFunction(()=>window.STONEFELLOW_CHAT_CONTINUITY);
   await page.waitForFunction(()=>VP3ChatConnectionDiagnosticsV1.snapshot().history?.state==='loading');
   await page.getByLabel('Message',{exact:true}).fill('Keep my draft while opening.');
   await page.clock.runFor(12000);await page.evaluate(()=>VP3ChatLoadingProgressV1.refresh());
   assert.equal(await page.locator('#chatStartupProgress').isVisible(),true);
   assert.match(await page.locator('.chat-startup-ring').innerText(),/\d+s/);
   assert.equal(requests.some(r=>r.action==='activity'),false,'Background activity waits for the first history restore');
   const progress=page.getByRole('progressbar',{name:'Opening Chat',exact:true});await progress.waitFor({state:'attached'});
   assert.equal(await progress.getAttribute('aria-valuenow'),null,'Waiting for the server has no invented percentage');
   assert.match(await progress.getAttribute('aria-valuetext'),/12 seconds elapsed/);
   await page.evaluate(async()=>{for(let i=0;i<45;i++)await fetch('/api/agent-chat-read-v1.php?action=sidebar');});
   await page.clock.resume();initialRelease();initialPause=false;
   await page.waitForFunction(()=>STONEFELLOW_CHAT_CONTINUITY.isReady()&&!STONEFELLOW_CHAT_CONTINUITY.isRestoring());
   assert.equal(await page.locator('#chatThread .message').count(),15);
   assert.equal(await page.getByLabel('Message',{exact:true}).inputValue(),'Keep my draft while opening.');
   assert.equal(await page.evaluate(()=>VP3ChatConnectionDiagnosticsV1.snapshot().history.status),200);
   assert.equal(await page.evaluate(()=>VP3ChatConnectionDiagnosticsV1.snapshot().historyRequest.status),200,'The initial HTTP result survives general request-list eviction');
   assert.equal(await page.evaluate(()=>VP3ChatConnectionDiagnosticsV1.snapshot().historyRequest.reason),'complete');
   await page.evaluate(()=>{const node=document.querySelector('#chatThread .message');window.keptMessage=node;window.keptAudio=document.createElement('audio');node.append(keptAudio);});
   pauseOlder=true;await page.getByRole('button',{name:'LOAD OLDER POSTS',exact:true}).click();
   assert.equal(await page.locator('#chatThread .message').count(),15);assert.equal(await page.evaluate(()=>STONEFELLOW_CHAT_CONTINUITY.isReady()),true);
   await page.waitForFunction(()=>document.querySelector('[data-chat-history-earlier]')?.disabled===true);
   olderRelease();pauseOlder=false;await page.clock.runFor(500);
   await page.waitForFunction(()=>document.querySelectorAll('#chatThread .message').length===30);
   assert.equal(await page.evaluate(()=>keptMessage.isConnected&&keptAudio.parentNode===keptMessage),true,'Prepending leaves existing media and message elements in place');
   olderError=true;await page.getByRole('button',{name:'LOAD OLDER POSTS',exact:true}).click();await page.clock.runFor(300);
   await page.getByRole('button',{name:'RETRY OLDER POSTS',exact:true}).waitFor();assert.equal(await page.locator('#chatThread .message').count(),30);
   olderError=false;
   for(let count=30;count<125;){
    const label=count===30?'RETRY OLDER POSTS':'LOAD OLDER POSTS';
    await page.getByRole('button',{name:label,exact:true}).click();count=Math.min(125,count+15);
    await page.waitForFunction(expected=>document.querySelectorAll('#chatThread .message').length===expected,count);
   }
   assert.equal(await page.locator('[data-chat-history-earlier]').count(),0);
   assert.equal(new Set(await page.locator('#chatThread [data-chat-message-id]').evaluateAll(nodes=>nodes.map(n=>n.dataset.chatMessageId))).size,125);
   await page.getByRole('button',{name:'New Chat',exact:true}).click();
   await page.evaluate(()=>{window.testOpen=STONEFELLOW_CHAT_CONTINUITY.openConversation(35);});await page.clock.runFor(800);assert.equal(await page.evaluate(()=>testOpen),true);
   pauseOlder=true;await page.getByRole('button',{name:'LOAD OLDER POSTS',exact:true}).click();
   await page.evaluate(()=>{window.testSwitch=STONEFELLOW_CHAT_CONTINUITY.openConversation(36);});await page.clock.runFor(800);assert.equal(await page.evaluate(()=>testSwitch),true);
   olderRelease();pauseOlder=false;await page.clock.runFor(300);
   assert.equal(await page.locator('#chatThread .message').count(),1);assert.equal(await page.locator('#chatThread .message').innerText().then(t=>t.includes('Saved message 1001')),true,'An old page cannot reappear after a Chat switch');
   await page.evaluate(()=>STONEFELLOW_CHAT_CONTINUITY.openConversation(37));
   await page.locator('[data-chat-message-id="33"] [data-chat-message-new]').waitFor();
   await page.clock.runFor(500);
   await page.locator('[data-chat-message-id="125"]').waitFor({timeout:5000});
   assert.deepEqual(await page.evaluate(()=>STONEFELLOW_CHAT_CONTINUITY.chatCanvasStatus([33,60,125]).renderedMessageIds),[33,125]);
   assert.equal(requests.filter(r=>r.conversation_id===37&&r.before_message_id===126).length,1);
   const firstNew=await page.locator('[data-chat-message-id="33"]').boundingBox(),view=await page.locator('#chatThread').boundingBox();
   assert.ok(firstNew.y>=view.y-1&&firstNew.y<view.y+180,'Opening lands on the oldest NEW post, including when unread posts span pages');
   assert.equal(await page.locator('#chatThread .message').count(),30);assert.equal(acks.length,0,'Automatic positioning never marks unread posts read');
   assert.equal(await page.getByRole('button',{name:'LOAD OLDER POSTS',exact:true}).count(),1);
   for(let count=30;count<93;){
    await page.getByRole('button',{name:'LOAD MORE',exact:true}).click();count=Math.min(93,count+15);
    await page.waitForFunction(expected=>document.querySelectorAll('#chatThread .message').length===expected,count);
   }
   assert.equal(await page.locator('[data-chat-history-newer]').count(),0);
   for(let count=93;count<125;){
    await page.getByRole('button',{name:'LOAD OLDER POSTS',exact:true}).click();count=Math.min(125,count+15);
    await page.waitForFunction(expected=>document.querySelectorAll('#chatThread .message').length===expected,count);
   }
   assert.equal(new Set(await page.locator('#chatThread [data-chat-message-id]').evaluateAll(nodes=>nodes.map(n=>n.dataset.chatMessageId))).size,125);
   await page.evaluate(()=>VP3ChatConnectionDiagnosticsV1.historyLoad({state:'loading',conversationId:37,phase:'rendering',loaded:20,total:40}));
   await page.evaluate(()=>VP3ChatLoadingProgressV1.refresh());assert.equal(await progress.getAttribute('aria-valuenow'),'50');
   assert.equal(await page.locator('#chatStartupProgress').count(),0,'The initial counter clears once Chat restores');
   await page.screenshot({path:path.join(artifacts,'orb-chat-progress-'+width+'.png')});
   await page.evaluate(()=>VP3ChatConnectionDiagnosticsV1.historyLoad({state:'failed',conversationId:37,reason:'timeout',durationMs:30013}));
   await page.evaluate(()=>VP3ChatLoadingProgressV1.refresh());await page.getByText('Chat timed out · Retry',{exact:true}).waitFor();
   assert.equal(await progress.getAttribute('aria-valuenow'),null);
   await page.evaluate(()=>window.dispatchEvent(new CustomEvent('vp3:participant-task-context',{detail:{participant_id:9}})));
   await page.evaluate(()=>VP3ChatLoadingProgressV1.refresh());assert.equal(await progress.isVisible(),false,'Changing actor clears prior progress');
   assert.deepEqual(errors,[]);assert.equal(requests.some(r=>r.action==='send'),false,'Waiting, paging and progress never submit a model turn');
   await page.goto(origin+'/connections.php');
   assert.equal(await page.getByRole('button',{name:'Check Gmail now',exact:true}).isEnabled(),true);
   await page.getByRole('link',{name:'Open latest inbox post',exact:true}).click();
   const exactPost=page.locator('#chatThread [data-chat-conversation-id="35"][data-chat-message-id="18"]');
   await exactPost.waitFor();
   assert.equal(await exactPost.innerText().then(t=>t.includes('Gmail inbox update for this scan')),true);
   assert.equal(requests.some(r=>r.action==='load'&&r.conversation_id===35&&r.source_message_id===18),true);
   console.log('PASS Connections opens the exact older inbox update in Agent Chat at '+width+'px');
   cases++;console.log('PASS history pages, retained HTTP status, drafts, live DOM, retry, truthful orb progress and actor fencing at '+width+'px');
  }catch(error){console.error(JSON.stringify({width,rows:await page.locator('#chatThread .message').count(),pager:await page.locator('[data-chat-history-newer]').allTextContents(),requests:requests.slice(-8)}));throw error;}finally{initialRelease?.();olderRelease?.();await context.close();}
 }
 console.log('CHAT_HISTORY_PROGRESS_BROWSER_V1=PASS ('+cases+' complete desktop/mobile journeys)');
}finally{await browser.close();}
