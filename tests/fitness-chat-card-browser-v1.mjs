// node tests/fitness-chat-card-browser-v1.mjs
// Exercise the real Chat, specialist registry, drawer and connected cards in Chromium.
// All account data is synthetic. Network responses terminate in this process.
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {createRequire} from 'node:module';
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE || 'playwright');
const origin='https://vp3.test', endpoint='/api/fitness-chat-card-v1.php', fourbag='/api/fourbag-player-v1.php';
const manageUrl='/connections.php?app=fitness#connections-app-fitness', reportsUrl='/fitness-specialist.php';
const styles=['chat.css','chat-media-v86.css','chat-media-v91.css','chat-media-v93.css','agent-proactive-v93.css',
  'chat-v97.css','team-chat-v109.css','chat-specialist-rail-v1.css','chat-connection-card-v1.css','chat-fitness-card-v1.css','chat-fourbag-v1.css'];
const scripts=['chat.js','chat-specialist-rail-v1.js','chat-mobile-specialists-v1.js','chat-connection-card-v1.js','chat-fitness-card-v1.js',
  'chat-fourbag-character-v1.js','chat-fourbag-v1.js'];
const files=new Map([...styles,...scripts].map(file=>['/'+file,readFileSync(new URL('../'+file,import.meta.url),'utf8')]));
const shell=(connected,enabled)=>`<!doctype html><html lang="en"><meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  ${styles.map(file=>`<link rel="stylesheet" href="/${file}">`).join('')}
  <body><div class="chat-app">
    <aside class="chat-sidebar" id="chatSidebar">
      <div class="chat-sidebar-top"><a class="chat-brand" href="/">VP3</a>
        <button id="closeChatSidebar" class="chat-icon-button mobile-only" aria-label="Close menu">×</button>
      </div>
      <div class="vp3-chat-mobile-tabs" role="tablist" hidden>
        <button role="tab" data-chat-mobile-tab="home">Home</button>
        <button role="tab" data-chat-mobile-tab="specialists">Specialists</button>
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
  </div><aside class="sf-online-rail-v109" id="sfOnlineRailV109"><div id="sfChatSettingsRailSlotV132"></div></aside>
  <script>
    window.STONEFELLOW_CHAT={userId:7,agentId:0,initialConversationId:42,mainFeedConversationId:42,
      initialView:'chat',endpoint:'/api/chat',csrf:'test-csrf-only',workingAttentionBinding:'private'};
    window.STONEFELLOW_SPECIALIST_MANAGEMENT={ownerId:7,ownerBinding:'owner',endpoint:'/api/management'};
    window.roster=active=>({state:{contract:'vp3.specialist-management.v1',ready:true,specialists:[
      {id:'connected-sites',label:'Connected Sites',rail_visible:true,active:true,activity_mode:'on_request'},
      {id:'fitness',label:'Fitness',rail_visible:active,active,enabled:active,activity_mode:'on_request'}
    ]},ownerBinding:'owner'});
    window.currentRoster=roster(${enabled});
    window.VP3SpecialistManagement={snapshot:()=>currentRoster,open:id=>{window.settingsId=id;}};
    const owner={ownerId:7,agentId:0,csrf:STONEFELLOW_CHAT.csrf};
    window.VP3_FOURBAG_V1={...owner,connected:true,fourbagUrl:'https://fourbag.com/connect.php#agent',
      endpoint:'${fourbag}',manageUrl:'/connections.php?app=fourbag#connections-app-fourbag'};
    window.VP3_FITNESS_CARD_V1={...owner,connected:${connected},endpoint:'${endpoint}',manageUrl:'${manageUrl}',
      reportsUrl:'${reportsUrl}',fitnessUrl:'https://fitness.vp3.me/'};
  </script>
  ${scripts.map(file=>`<script src="/${file}"${/mobile|connection-card|fourbag|fitness/.test(file)?' defer':''}></script>`).join('')}</html>`;
const browser=await chromium.launch({headless:true,executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
const context=await browser.newContext({timezoneId:'America/Phoenix',serviceWorkers:'block'});
const errors=[],requests=[],sent=[],external=[];
context.on('page',page=>page.on('pageerror',error=>errors.push(error.message)));
context.setDefaultTimeout(8000);
const entry=page=>page.locator('[data-chat-specialist^="fitness"]:not([hidden])');
const panel=page=>page.locator('#vp3FitnessDialog[open]');
const card=page=>page.locator('#chatThread [data-fitness-card]');
const state=(page,active)=>page.evaluate(on=>{
  window.currentRoster=window.roster(on);
  window.dispatchEvent(new CustomEvent('vp3:specialist-management-updated',{detail:window.currentRoster}));
},active);
const showText=(where,hasText)=>where.filter({hasText}).waitFor();
const fits=async locator=>assert.ok(await locator.evaluate(el=>{
  const box=el.getBoundingClientRect();
  return box.left>=0 && box.right<=innerWidth+1 && el.scrollWidth<=el.clientWidth+1;
}),'Content must fit horizontally');
const capture=async(page,name)=>{
  if(process.env.VP3_FITNESS_SHOTS)await page.screenshot({path:process.env.VP3_FITNESS_SHOTS+'/'+name+'.png'});
};
const open=async({width=1270,connected=true,enabled=true}={})=>{
  const page=await context.newPage();
  await page.clock.install({time:new Date(now*1000)});
  await page.setViewportSize({width,height:844});
  await page.goto(origin+'/chat.php?'+new URLSearchParams({connected,enabled}));
  await page.locator('#chatThread [data-chat-message-id="10"]').waitFor();
  return page;
};
const switchTo=(page,id)=>page.evaluate(cid=>window.STONEFELLOW_CHAT_CONTINUITY.openConversation(cid),id);
const refresh=page=>panel(page).locator('[data-fitness-refresh]').click();
const emit=(page,event)=>page.evaluate(type=>window.dispatchEvent(new Event(type)),event);
const load=(page)=>emit(page,'vp3:fitness-card-changed');
const marker=(id,message,source)=>({id,role:'assistant',message,context_json:JSON.stringify({source})});
const otherPost=marker(11,'Fourbag player connection.','fourbag_connection_v1');
const post=marker(12,'VP3 Fitness connected.','fitness_connection_v1');
const greeting={id:10,role:'assistant',message:'Your private Main Feed is ready.'};
const rows=[greeting,otherPost,post];
const chats=[{id:42,title:'Main Feed',is_main_feed:true},{id:43,title:'Another chat'}];
const feed=(message_id,created=false)=>({agent_id:0,conversation_id:42,message_id,created});
// Just before midnight in Phoenix. The workout window is in UTC and the diary date is local.
const now=Date.UTC(2027,0,2,6,30)/1000;
let snapshot,hold,failed=false;
await context.route('**/*',async route=>{
  const req=route.request(),url=new URL(req.url()),path=url.pathname;
  if(url.origin!==origin){external.push(req.url());return route.abort();}
  if(path==='/chat.php')return route.fulfill({contentType:'text/html',body:shell(url.searchParams.get('connected')==='true',url.searchParams.get('enabled')==='true')});
  if(files.has(path))return route.fulfill({contentType:path.endsWith('.css')?'text/css':'text/javascript',body:files.get(path)});
  if(path===endpoint||path===fourbag){
    const data=Object.fromEntries(new URLSearchParams(req.postData()));
    const scope={ok:true,owner_id:7,agent_id:0,conversation_id:Number(data.conversation_id),updated_at:now};
    if(path===fourbag)return route.fulfill({json:{...scope,linked:true,state:'linked',enabled:true,feed:feed(otherPost.id),
      player:{name:'Westside Ace',character:null},stats:null,results_allowed:false,activity:[],partial:false}});
    requests.push({method:req.method(),query:url.search,...data});
    if(failed)return route.fulfill({status:503,json:{ok:false}});
    const created=snapshot.linked&&!rows.some(row=>row.id===post.id);
    if(created)rows.push(post);
    const json={...scope,feed:snapshot.linked?feed(post.id,created):null,...snapshot};
    if(hold)await hold;
    return route.fulfill({json});
  }
  if(path!=='/api/chat')return route.fulfill({status:404});
  const payload=req.postDataJSON()||{},cid=Number(payload.conversation_id)||42;
  if(['new','send'].includes(payload.action))sent.push(payload.action);
  const saved=cid===42?rows:[{id:27,role:'assistant',message:post.message}];
  const messages=payload.action==='load'?saved:payload.action==='messages_after'?
    saved.filter(row=>row.id>payload.after_id||payload.pending_message_ids?.includes(row.id)):[];
  return route.fulfill({json:{ok:true,conversation_id:cid,messages,updates:[],conversations:chats}});
});

const off={linked:false,state:'off',active:false,can_enable:false,reason:'unavailable',
  workouts_allowed:false,nutrition_allowed:false,workouts:null,nutrition:null,activity:[]};
const inactive={...off,linked:true,state:'linked',can_enable:true,reason:'disabled'};
const consent={...inactive,active:true,can_enable:false,reason:'active'};
const date=offset=>new Date((now-offset*86400)*1000).toISOString().slice(0,10);
const workouts={start_day:date(6),end_day:date(0),count:4,seconds:4860,sets:18,reps:236,
  latest:{started:now-3600,seconds:1440,move:'Shoulder press'}};
const nutrition={day:'2027-01-01',kcal:1840,partial:false,water_ml:2150};
const enabled={...consent,workouts_allowed:true,nutrition_allowed:true,workouts,nutrition,
  activity:[{at:now-600,action:'workout_review',status:'posted'},{at:now-900,action:'nutrition_review',status:'posted'}]};
const unique=async page=>{
  await page.locator('[data-chat-message-id="12"] [data-fitness-card]').waitFor();
  assert.equal(await card(page).count(),1);
  assert.equal(await page.locator('#chatThread [data-chat-message-id="12"]').count(),1);
};
const workout=where=>where.locator('[data-fitness-workout]');
const food=where=>where.locator('[data-fitness-nutrition]');
const empty=async page=>{
  assert.equal(await page.locator('[data-fitness-workout],[data-fitness-nutrition]').count(),0);
  assert.doesNotMatch(await page.locator('body').textContent(),/Shoulder press|1,?840|2,?150|236 reps/i);
};
const checkButtons=async page=>{
  await card(page).evaluate(el=>el.closest('.message').scrollIntoView({behavior:'instant',block:'start'}));
  await page.locator('#chatThread').evaluate(thread=>thread.scrollBy({top:48,behavior:'instant'}));
  const open=card(page).locator('[data-fitness-open]');
  await open.click({trial:true});
  assert.ok(await open.evaluate(el=>el.getBoundingClientRect().bottom<=document.querySelector('#chatComposerShell').getBoundingClientRect().top+1),
    'The open button should be fully reachable above the composer');
  const badges=card(page).locator('.vp3-fit-share strong');
  assert.equal(await badges.count(),2);
  assert.ok(await badges.evaluateAll(els=>els.every(el=>{const r=document.createRange();r.selectNodeContents(el);return r.getClientRects().length===1;})),
    'Sharing badges should stay on a single line');
};
const privateCard=async page=>{
  await unique(page);
  await food(card(page)).waitFor();
  await workout(card(page)).waitFor();
  await showText(card(page),/1,?840/);
};
const assertPrivate=async page=>{
  const state=await page.evaluate(()=>JSON.stringify([localStorage,sessionStorage,history.state,location.href]));
  assert.doesNotMatch(state,/Shoulder press|test-csrf-only|fitness_connection_v1|workout_review|nutrition_review/i);
};

try{
  // An identity-only link deserves an announcement without granting the specialist or either data permission.
  snapshot=inactive;
  const first=await open({enabled:false});
  await unique(first);
  await empty(first);
  assert.equal(await entry(first).count(),0);
  const activate=card(first).getByRole('link',{name:/activate fitness/i});
  assert.equal(await activate.getAttribute('href'),manageUrl);
  await capture(first,'inactive');
  snapshot=consent;
  await state(first,true);
  await showText(card(first),/workout sharing/i);
  assert.match(await card(first).innerText(),/nutrition sharing/i);
  await empty(first);
  await entry(first).click();
  await panel(first).waitFor();
  assert.match(await panel(first).innerText(),/fitness specialist/i);
  assert.ok((await panel(first).locator('a').evaluateAll(links=>links.map(a=>a.getAttribute('href')))).includes(reportsUrl));
  await capture(first,'no-sharing');
  await first.keyboard.press('Escape');
  await panel(first).waitFor({state:'hidden'});
  await first.close();

  // Verify a link created while Chat was closed, including the case where the post predates the page.
  snapshot=enabled;
  const page=await open();
  await privateCard(page);
  await fits(card(page));
  assert.equal(await entry(page).count(),1);
  await entry(page).locator('svg').waitFor();
  assert.match(await entry(page).getAttribute('aria-label'),/fitness/i);
  await showText(page.locator('[data-chat-message-id="11"] [data-fourbag-card]'),'Westside Ace');
  assert.doesNotMatch(await card(page).innerText(),/Westside Ace/);
  await page.locator('[data-chat-specialist="fourbag"]:not([hidden])').click();
  await showText(page.locator('#vp3FourbagDialog[open]'),'Westside Ace');
  assert.equal(await panel(page).count(),0);
  await page.keyboard.press('Escape');
  await page.locator('#vp3FourbagDialog[open]').waitFor({state:'hidden'});
  await checkButtons(page);
  await capture(page,'desktop-card');
  await card(page).locator('[data-fitness-open]').click();
  await showText(food(panel(page)),/1,?840/);
  await showText(workout(panel(page)),/shoulder press/i);
  await fits(panel(page));
  const receipts=panel(page).locator('[data-fitness-activity]');
  assert.match(await receipts.innerText(),/workout review/i);
  assert.match(await receipts.innerText(),/nutrition review/i);
  assert.match(await receipts.innerText(),/posted/i);
  assert.match(await food(panel(page)).innerText(),/Jan 1, 2027/);
  assert.match(await workout(panel(page)).innerText(),/Jan 2, 2027 UTC/);
  await capture(page,'desktop-dialog');
  await panel(page).locator('[data-fitness-close]').click();
  await entry(page).press('Enter');
  await panel(page).waitFor();
  assert.equal(await page.locator('#vp3FitnessDialog').count(),1);
  await assertPrivate(page);

  // Do not decorate lookalike text or stale messages. Each tab reuses the server-bound message.
  rows.unshift({...post,id:8},{id:9,role:'user',message:post.message});
  const second=await open();
  await privateCard(second);
  snapshot={...enabled,nutrition:{...nutrition,kcal:1934}};
  await page.clock.fastForward(46000);
  await showText(food(panel(page)),/1,?934/);
  await showText(food(card(page)),/1,?934/);
  await load(second);
  await showText(food(card(second)),/1,?934/);
  await unique(second);
  assert.ok(await switchTo(second,43));
  assert.equal(await card(second).count(),0);
  assert.ok(await switchTo(second,42));
  await unique(second);
  await second.reload();
  await unique(second);
  await second.close();
  rows.splice(0,2);
  await unique(page);

  // Optional details must not leak through markup, storage or activity history.
  const unsafe='<img src="unsafe" onerror="alert(1)">';
  snapshot={...enabled,workouts:{...workouts,latest:{...workouts.latest,move:unsafe}}};
  await refresh(page);
  await showText(workout(panel(page)),unsafe);
  assert.equal(await page.locator('img[src="unsafe"]').count(),0);
  await assertPrivate(page);

  // Permission changes redact the old projection in both places. Never imply that absent reports are zero.
  snapshot={...enabled,nutrition_allowed:false};
  await refresh(page);
  await food(panel(page)).waitFor({state:'hidden'});
  await food(card(page)).waitFor({state:'hidden'});
  await workout(panel(page)).waitFor();
  assert.doesNotMatch(await receipts.innerText(),/nutrition review/i);
  snapshot={...enabled,workouts_allowed:false};
  await refresh(page);
  await showText(food(panel(page)),/1,?840/);
  assert.equal(await workout(panel(page)).count(),0);
  assert.doesNotMatch(await receipts.innerText(),/workout review/i);
  assert.equal(await workout(card(page)).count(),0);
  snapshot={...consent,workouts_allowed:true,nutrition_allowed:true};
  await refresh(page);
  await food(panel(page)).waitFor({state:'hidden'});
  await empty(page);
  snapshot=enabled;
  await refresh(page);
  await privateCard(page);
  snapshot={...enabled,owner_id:8};
  await refresh(page);
  await card(page).waitFor({state:'hidden'});
  await empty(page);
  failed=true;
  await refresh(page);
  await showText(panel(page),/unavailable|check again|try again/i);
  await empty(page);
  failed=false;
  snapshot=enabled;
  await refresh(page);
  await privateCard(page);

  // A pending request must not resurrect the old private view after a participant switch.
  let release;
  hold=new Promise(resolve=>{release=resolve;});
  const pending=page.waitForRequest(origin+endpoint);
  await refresh(page);
  await pending;
  await page.evaluate(()=>{
    window.VP3ParticipantContinuity={selectedContext:()=>({participant_id:31})};
    window.dispatchEvent(new Event('vp3:participant-selection-changed'));
  });
  release();hold=null;
  await panel(page).waitFor({state:'hidden'});
  await card(page).waitFor({state:'hidden'});
  const before=requests.length;
  await page.clock.fastForward(90000);
  assert.equal(requests.length,before);
  await empty(page);
  await page.close();

  // The phone drawer and the desktop rail must open the same specialist.
  rows.splice(1,1);
  const phone=await open({width:390});
  await privateCard(phone);
  await fits(card(phone));
  await capture(phone,'phone-unscrolled');
  await checkButtons(phone);
  await capture(phone,'phone-card');
  await phone.locator('#openChatSidebar').click();
  await phone.locator('[data-chat-mobile-tab="specialists"]').click();
  const launch=phone.locator('[data-chat-mobile-specialist^="fitness"] button');
  assert.equal(await launch.count(),1);
  await launch.click();
  await showText(food(panel(phone)),/1,?840/);
  await fits(panel(phone));
  await capture(phone,'phone-dialog');
  await phone.setViewportSize({width:320,height:640});
  await fits(panel(phone));
  await fits(card(phone));
  snapshot=inactive;
  await state(phone,false);
  await panel(phone).waitFor({state:'hidden'});
  await card(phone).getByRole('link',{name:/activate fitness/i}).waitFor();
  await empty(phone);
  assert.equal(await launch.count(),0);
  snapshot=enabled;
  await state(phone,true);
  await privateCard(phone);
  const late=phone.waitForResponse(origin+endpoint);
  await state(phone,false);
  await late;
  await phone.clock.fastForward(46000);
  await empty(phone);
  await phone.close();

  // A new confirmation can arrive in the normal Chat stream before focus changes.
  rows.pop();
  snapshot={...off,state:'pending'};
  const listening=await open({connected:false,enabled:false});
  const queried=listening.waitForResponse(origin+endpoint);
  await load(listening);
  await queried;
  assert.equal(await card(listening).count(),0);
  snapshot=inactive;
  rows.push(post);
  await listening.evaluate(()=>window.STONEFELLOW_CHAT_CONTINUITY.syncConversation(42));
  await unique(listening);
  await empty(listening);
  await listening.close();

  // Linking in another tab is discovered on return to Chat. The post is recovered after initial history load.
  rows.pop();
  snapshot=off;
  const reconnect=await open({connected:false,enabled:false});
  assert.equal(await card(reconnect).count(),0);
  await emit(reconnect,'blur');
  snapshot=inactive;
  await emit(reconnect,'focus');
  await unique(reconnect);
  await empty(reconnect);
  snapshot=enabled;
  await state(reconnect,true);
  await load(reconnect);
  await privateCard(reconnect);
  await emit(reconnect,'blur');
  const paused=requests.length;
  await reconnect.clock.fastForward(90000);
  assert.equal(requests.length,paused);
  await empty(reconnect);
  snapshot=off;
  await emit(reconnect,'focus');
  await card(reconnect).waitFor({state:'hidden'});
  await empty(reconnect);
  await reconnect.close();

  for(const {conversation_id,...request} of requests){
    assert.deepEqual(request,{method:'POST',query:'',action:'sync',csrf_token:'test-csrf-only',owner_id:'7',agent_id:'0'});
    assert.ok(['42','43'].includes(conversation_id));
  }
  assert.deepEqual(errors,[]);
  assert.deepEqual(sent,[]);
  assert.deepEqual(external,[]);
  console.log('Fitness Chat passed · first connection, independent permissions, two tabs, desktop and mobile, Fourbag, stale responses and revocation');
}finally{
  await browser.close();
}
