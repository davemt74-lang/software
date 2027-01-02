// node tests/fourbag-chat-browser-v1.mjs
// Run the shipped Chat thread, specialist registry, drawer and Fourbag client.
// Serve synthetic private account data at the HTTP boundary. No site credentials or external network.
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {createRequire} from 'node:module';
const {chromium} = createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE || 'playwright');

const origin='https://vp3.test', endpoint='/api/fourbag-player-v1.php', manageUrl='/connections.php?app=fourbag#connections-app-fourbag';
const styles=['chat.css','chat-media-v86.css','chat-media-v91.css','chat-media-v93.css','agent-proactive-v93.css',
  'chat-v97.css','team-chat-v109.css','chat-specialist-rail-v1.css','chat-connection-card-v1.css','chat-fourbag-v1.css'];
const scripts=['chat.js','chat-specialist-rail-v1.js','chat-mobile-specialists-v1.js','chat-connection-card-v1.js','chat-fourbag-character-v1.js','chat-fourbag-v1.js'];
const files=new Map([...styles,...scripts,'assets/fourbag/player-r352.js'].map(file=>['/'+file,readFileSync(new URL('../'+file,import.meta.url),'utf8')]));
const shell=connected=>`<!doctype html><html lang="en"><meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  ${styles.map(file=>`<link rel="stylesheet" href="/${file}">`).join('')}
  <body>
  <div class="chat-app">
    <aside class="chat-sidebar" id="chatSidebar">
      <div class="chat-sidebar-top"><a class="chat-brand" href="/">VP3</a>
        <button id="closeChatSidebar" class="chat-icon-button mobile-only" aria-label="Close menu">×</button>
      </div>
      <div class="vp3-chat-mobile-tabs" role="tablist" hidden>
        <button id="home" role="tab" data-chat-mobile-tab="home">Home</button>
        <button id="specialists" role="tab" data-chat-mobile-tab="specialists">Specialists</button>
      </div>
      <div id="chatMobileHomePanel" class="chat-sidebar-sections">
        <section class="chat-sidebar-history-section">
          <div class="chat-history-heading"><div class="chat-history-label">Chats</div>
            <button class="chat-history-new" id="newChatButton" aria-label="New chat">+</button>
          </div>
          <nav id="chatHistory" class="chat-history"></nav>
        </section>
      </div>
      <section class="vp3-chat-mobile-specialists" data-chat-mobile-specialists hidden>
        <p data-chat-specialist-mobile-empty>No specialists</p><ul data-chat-specialist-mobile-list></ul>
      </section>
    </aside>
    <div class="chat-sidebar-backdrop" id="chatSidebarBackdrop"></div>
    <main class="chat-main">
      <header class="chat-topbar"><button id="openChatSidebar" class="chat-icon-button mobile-only" aria-label="Open menu">☰</button><div class="chat-topbar-spacer"></div></header>
      <section id="chatThread" class="chat-thread" data-view="chat"><div id="chatWelcome" hidden></div></section>
      <div class="chat-composer-shell" id="chatComposerShell">
        <form class="chat-composer" id="chatForm"><textarea id="chatInput" rows="1" placeholder="Message OB1"></textarea><button id="sendChatButton" aria-label="Send">↑</button></form>
      </div>
    </main>
  </div>
  <aside class="sf-online-rail-v109" id="sfOnlineRailV109"><div id="sfChatSettingsRailSlotV132"></div></aside>
  <script>
    window.STONEFELLOW_CHAT={userId:7,agentId:0,initialConversationId:42,mainFeedConversationId:42,
      initialView:'chat',endpoint:'/api/chat',csrf:'fixture',workingAttentionBinding:'private'};
    window.STONEFELLOW_SPECIALIST_MANAGEMENT={ownerId:7,ownerBinding:'owner',endpoint:'/api/management'};
    window.roster=active=>({state:{contract:'vp3.specialist-management.v1',ready:true,
      specialists:[{id:'connected-sites',label:'Connected Sites',rail_visible:active,active,activity_mode:'on_request'}]},
      ownerBinding:'owner'});
    window.VP3SpecialistManagement={snapshot:()=>roster(true),open:id=>{window.settingsId=id;}};
    window.VP3_FOURBAG_V1={connected:${connected},fourbagUrl:"https://fourbag.com/connect.php#agent",ownerId:7,agentId:0,csrf:'fixture',endpoint:'${endpoint}',manageUrl:'${manageUrl}'};
  </script>
  ${scripts.map(file=>`<script src="/${file}"${/mobile|connection-card|fourbag/.test(file)?' defer':''}></script>`).join('')}</html>`;
const post={id:12,role:'assistant',message:'Fourbag player connection.',context_json:JSON.stringify({source:'fourbag_connection_v1'})};
const feed={agent_id:0,conversation_id:42,message_id:post.id,created:false};
const rows=[{id:10,role:'assistant',message:'Your private Main Feed is ready.'}];
const chats=[{id:42,title:'Main Feed',is_main_feed:true},{id:43,title:'Another chat'}];
const errors=[],calls=[],sends=[],external=[];
const browser=await chromium.launch({headless:true,executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
const context=await browser.newContext({timezoneId:'America/Phoenix',serviceWorkers:'block'});
context.on('page',page=>page.on('pageerror',error=>errors.push(error.message)));
context.setDefaultTimeout(8000);
context.setDefaultNavigationTimeout(15000);
const entry=page=>page.locator('[data-chat-specialist="fourbag"]:not([hidden])');
const panel=page=>page.locator('#vp3FourbagDialog[open]');
const card=page=>page.locator('#chatThread [data-fourbag-card]');
const open=async(width=1270,connected=true)=>{
  const page=await context.newPage();
  await page.clock.install();
  await page.setViewportSize({width,height:844});
  await page.goto(origin+'/chat.php'+(connected?'':'?offline'));
  await page.locator('#chatThread [data-chat-message-id="10"]').waitFor();
  return page;
};
const switchTo=(page,id)=>page.evaluate(cid=>window.STONEFELLOW_CHAT_CONTINUITY.openConversation(cid),id);
const roster=(page,allowed)=>page.evaluate(on=>window.dispatchEvent(
  new CustomEvent('vp3:specialist-management-updated',{detail:window.roster(on)})),allowed);
await context.route('**/*',async route=>{
  const req=route.request(),url=new URL(req.url()),path=url.pathname;
  if(url.origin!==origin){external.push(req.url());return route.abort();}
  if(path==='/chat.php')return route.fulfill({contentType:'text/html',body:shell(!url.searchParams.has('offline'))});
  if(files.has(path))return route.fulfill({contentType:path.endsWith('.css')?'text/css':'text/javascript',body:files.get(path)});
  if(path===endpoint)return reply(route,req);
  if(path!=='/api/chat')return route.fulfill({status:404});
  const payload=req.postDataJSON()||{},cid=Number(payload.conversation_id)||42;
  if(['new','send'].includes(payload.action))sends.push(payload.action);
  const saved=cid===42?rows:[{id:27,role:'assistant',message:'Another private thread.'}];
  const messages=payload.action==='load'?saved:payload.action==='messages_after'?
    saved.filter(row=>row.id>payload.after_id||payload.pending_message_ids?.includes(row.id)):[];
  return route.fulfill({json:{ok:true,conversation_id:cid,messages,updates:[],conversations:chats}});
});
const player={name:'Westside Ace',character:{sex:'female',hand:'left',kit:{build:'regular',wear:'mesh',color:'auto'}}};
const stats={games:27,wins:18,ties:2,points:735,hits_pct:71,throws:124,ranks:[{mode:'35 High',rank:4}],
  recent:[{mode:'35 High',outcome:'win',points:21,hits:11,bags:16}]};
const now=Math.floor(Date.now()/1000);
const off={enabled:true,linked:false,state:'off',player:null,stats:null,feed:null,activity:[],results_allowed:false};
const linked={player,stats,enabled:true,linked:true,state:'linked',partial:false,results_allowed:true,
  activity:[{at:now-120,action:'invite',status:'pending'},{at:now-300,action:'message',status:'completed'}]};
let snapshot=linked,failed=false,hold;
async function reply(route,request){
  const payload=Object.fromEntries(new URLSearchParams(request.postData()));
  calls.push({method:request.method(),...payload});
  if(failed)return route.fulfill({status:503,json:{ok:false}});
  const created=snapshot.linked&&!rows.some(row=>row.id===post.id);
  if(created)rows.push(post);
  const json={ok:true,owner_id:7,agent_id:0,conversation_id:Number(payload.conversation_id),
    updated_at:now,feed:{...feed,created},...snapshot};
  if(hold)await hold;
  await route.fulfill({json});
}

const refresh=page=>panel(page).locator('[data-fourbag-refresh]').click();
const statsArea=where=>where.locator('[data-fourbag-stats]');
const waitForText=(where,text)=>where.filter({hasText:text}).waitFor();
const checkCard=async page=>{
  await waitForText(card(page),player.name);
  assert.equal(await card(page).count(),1);
  assert.equal(await page.locator('[data-chat-message-id="12"] [data-fourbag-card]').count(),1);
  assert.equal(await page.locator('[data-chat-message-id="12"]').count(),1);
  assert.equal(await entry(page).count(),1);
};
const checkFits=async locator=>assert.ok(await locator.evaluate(node=>{
  const box=node.getBoundingClientRect();
  return box.left>=0 && box.right<=innerWidth+1 && node.scrollWidth<=node.clientWidth+1;
}),'content should fit horizontally');
const waitForCharacter=async where=>{
  await where.page().waitForFunction(canvas=>canvas.getContext('2d')
    .getImageData(0,0,canvas.width,canvas.height).data.some(n=>n!==0),await where.locator('canvas').elementHandle());
};
const capture=async(page,name)=>{
  if(process.env.VP3_FOURBAG_SHOTS)await page.screenshot({path:process.env.VP3_FOURBAG_SHOTS+'/'+name+'.png'});
};

try{
  // First sync can create the post after Chat has loaded the rest of the thread.
  const page=await open();
  await checkCard(page);
  await page.locator('[data-chat-specialist^="connected-sites"]:not([hidden])').waitFor();
  await entry(page).locator('svg').waitFor();
  assert.match(await entry(page).getAttribute('aria-label'),/Fourbag/i);
  assert.match(await statsArea(card(page)).innerText(),/27/);
  assert.match(await card(page).innerText(),/11\/16 hits/i);
  await waitForCharacter(card(page));
  await checkFits(card(page));
  await capture(page,'card');
  await card(page).locator('[data-fourbag-open]').click();
  await waitForText(panel(page),player.name);
  await waitForText(statsArea(panel(page)),'735');
  assert.match(await panel(page).innerText(),/#4/);
  const activity=panel(page).locator('[data-fourbag-activity]');
  assert.match(await activity.innerText(),/pending/i);
  assert.match(await activity.innerText(),/completed/i);
  await checkFits(panel(page));
  await capture(page,'dialog');
  await page.keyboard.press('Escape');
  await panel(page).waitFor({state:'hidden'});
  await entry(page).click();
  await waitForText(panel(page),player.name);
  await panel(page).locator('[data-fourbag-close]').click();
  await entry(page).press('Enter');
  await panel(page).waitFor();
  assert.equal(await page.locator('#vp3FourbagDialog').count(),1);

  // A second tab reuses the saved post. Live updates must keep one post per tab.
  // Neither matching text nor a duplicate source marker authorizes a player card.
  rows.unshift({...post,id:8},{id:9,role:'user',message:post.message});
  const other=await open();
  await checkCard(other);
  snapshot={...linked,stats:{...stats,games:28,points:756}};
  await page.clock.fastForward(46000);
  await waitForText(panel(page),'756');
  await waitForText(statsArea(card(page)),'28');
  await other.evaluate(()=>window.dispatchEvent(new Event('vp3:fourbag-player-changed')));
  await waitForText(statsArea(card(other)),'28');
  await checkCard(other);
  assert.ok(await switchTo(other,43));
  assert.equal(await card(other).count(),0);
  assert.ok(await switchTo(other,42));
  await checkCard(other);
  await other.reload();
  await checkCard(other);
  await other.close();
  rows.splice(0,2);
  await checkCard(page);

  snapshot={...linked,player:{name:'<img src=x onerror=alert(1)>',character:null},stats:null,results_allowed:false,activity:[]};
  await refresh(page);
  await waitForText(panel(page),snapshot.player.name);
  assert.equal(await panel(page).locator('img[src="x"], canvas').count(),0);
  assert.doesNotMatch(await panel(page).innerText(),/Westside Ace|756|pending|completed/i);
  assert.doesNotMatch(await card(page).innerText(),/Westside Ace|756/);

  snapshot={...linked,partial:true,stats:null,activity:[]};
  await refresh(page);
  await waitForText(panel(page),/stats are temporarily unavailable/i);
  assert.equal(await statsArea(card(page)).count(),0);
  assert.match(await activity.innerText(),/unavailable/i);

  snapshot={...linked,owner_id:8};
  await refresh(page);
  await waitForText(panel(page),/try again/i);
  assert.equal(await card(page).count(),0);
  assert.doesNotMatch(await panel(page).innerText(),/Westside Ace/);

  snapshot={...off,state:'expired'};
  await refresh(page);
  await waitForText(panel(page),/reconnect/i);
  assert.equal(await card(page).count(),0);
  failed=true;
  await refresh(page);
  await waitForText(panel(page),/unavailable|could not|try again/i);
  failed=false;
  snapshot=linked;
  await refresh(page);
  await waitForText(panel(page),player.name);

  // A participant switch must close the private popup and discard even a late in-flight response.
  let release;
  hold=new Promise(resolve=>{release=resolve;});
  const started=page.waitForRequest(origin+endpoint);
  await refresh(page);
  await started;
  await page.evaluate(()=>{
    window.VP3ParticipantContinuity={selectedContext:()=>({participant_id:31})};
    window.dispatchEvent(new Event('vp3:participant-selection-changed'));
  });
  release();
  hold=null;
  await panel(page).waitFor({state:'hidden'});
  await entry(page).waitFor({state:'hidden'});
  await card(page).waitFor({state:'hidden'});
  const before=calls.length;
  await page.clock.fastForward(90000);
  assert.equal(calls.length,before);
  assert.doesNotMatch(await page.locator('body').innerText(),/Westside Ace/);
  await page.close();

  const mobile=await open(390);
  await waitForText(card(mobile),player.name);
  await waitForCharacter(card(mobile));
  await checkFits(card(mobile));
  await capture(mobile,'phone-card');
  await mobile.locator('#openChatSidebar').click();
  await mobile.locator('[data-chat-mobile-tab="specialists"]').click();
  await mobile.locator('[data-chat-mobile-specialist="fourbag"] button').click();
  await waitForText(panel(mobile),player.name);
  await checkFits(panel(mobile));
  await capture(mobile,'phone-dialog');
  snapshot={...off,enabled:false,linked:true,state:'linked',feed};
  await roster(mobile,false);
  await panel(mobile).waitFor({state:'hidden'});
  await card(mobile).locator('[data-fourbag-settings]').click();
  assert.equal(await mobile.evaluate(()=>window.settingsId),'connected-sites');
  assert.equal(await statsArea(card(mobile)).count(),0);
  assert.doesNotMatch(await mobile.locator('body').innerText(),/Westside Ace|Pending approval|Completed/i);
  assert.equal(await mobile.locator('[data-chat-mobile-specialist="fourbag"]').count(),0);

  snapshot=linked;
  await roster(mobile,true);
  await waitForText(card(mobile),player.name);
  // A stale enabled snapshot must not override the current roster.
  const disabledReply=mobile.waitForResponse(origin+endpoint);
  await roster(mobile,false);
  await disabledReply;
  await mobile.clock.fastForward(46000);
  assert.equal(await card(mobile).count(),0);
  await mobile.close();

  // New links made in another window must be discovered on return to a previously unlinked Chat.
  snapshot=off;
  rows.pop();
  const count=calls.length;
  const reconnect=await open(1270,false);
  await entry(reconnect).waitFor();
  assert.equal(calls.length,count);
  await entry(reconnect).click();
  await waitForText(panel(reconnect),/connect a player/i);
  assert.equal(await panel(reconnect).getByRole('link',{name:/connect player/i}).getAttribute('href'),manageUrl);
  await panel(reconnect).locator('[data-fourbag-close]').click();
  await reconnect.evaluate(()=>window.dispatchEvent(new Event('blur')));
  snapshot=linked;
  await reconnect.evaluate(()=>window.dispatchEvent(new Event('focus')));
  await checkCard(reconnect);
  await reconnect.evaluate(()=>window.dispatchEvent(new Event('blur')));
  const paused=calls.length;
  await reconnect.clock.fastForward(90000);
  assert.equal(calls.length,paused);
  await reconnect.close();

  for(const {method,action,csrf_token,owner_id,agent_id,conversation_id} of calls){
    assert.deepEqual({method,action,csrf_token,owner_id,agent_id},{method:'POST',action:'sync',csrf_token:'fixture',owner_id:'7',agent_id:'0'});
    assert.ok(['42','43'].includes(conversation_id));
  }
  assert.deepEqual(errors,[]);
  assert.deepEqual(sends,[]);
  assert.deepEqual(external,[]);
  console.log('Fourbag Chat passed · private Main Feed card, specialist, mobile, two tabs, refresh, unavailable and privacy states');
} finally {
  await browser.close();
}
