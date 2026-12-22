import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import { chromium } from 'playwright';

const executablePath = process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH;
const browser = await chromium.launch({headless:true,args:['--no-sandbox'],...(executablePath ? {executablePath} : {})});
const page = await browser.newPage({viewport:{width:1280,height:900}});
const source = file => fs.readFile(new URL('../' + file, import.meta.url), 'utf8');
const binding = 'fixture-working-attention';
const requests = [];
const errors = [];
const subject = 'Bridge repair <img src=x onerror=alert(1)>';
const commitment = 'Verify shipping date <img src=x>';
const job = {run_id:27,kind:'topic',subject,state:'queued',meeting_followup:{title:'Supplier call',commitment,url:'/meeting.php?meeting=supplier'}};
let specialist = job;
let concurrent = null;
let wrongBinding = false;
let delayed;
let denied = false;
page.on('pageerror', error => errors.push(error.message));

await page.route('https://research.test/', route => route.fulfill({contentType:'text/html',body:`<!doctype html>
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <div class="chat-app"><aside class="chat-sidebar" id="chatSidebar"><button id="closeChatSidebar">Close menu</button>
  <div class="vp3-chat-mobile-tabs" role="tablist" hidden><button id="fixtureHome" role="tab" data-chat-mobile-tab="home">Home</button><button id="fixtureSpecialists" role="tab" data-chat-mobile-tab="specialists">Specialists</button></div>
  <div id="chatMobileHomePanel"><button id="newChatButton">New chat</button><div id="chatHistory"></div></div>
  <section class="vp3-chat-mobile-specialists" data-chat-mobile-specialists hidden><p data-chat-specialist-mobile-empty>No specialists</p><ul data-chat-specialist-mobile-list></ul></section></aside>
  <main class="chat-main"><header class="chat-topbar"><button id="openChatSidebar">Open menu</button></header><section class="chat-thread" id="chatThread"><div id="chatWelcome" hidden></div></section>
  <div class="chat-composer-shell" id="chatComposerShell"><form class="chat-composer" id="chatForm"><textarea id="chatInput"></textarea><button id="sendChatButton">Send</button></form></div>
  </main></div><aside class="sf-online-rail-v109" id="sfOnlineRailV109"><div id="sfChatSettingsRailSlotV132"></div></aside>`}));

await page.route('**/api/**', async route => {
  const request = route.request();
  const url = new URL(request.url());
  if (url.pathname === '/api/initiative-research-status-v1.php') {
    assert.equal(request.method(),'GET');
    assert.equal(request.postData(),null);
    assert.equal(request.headers()['x-vp3-working-attention'],binding);
    assert.equal(url.searchParams.get('agent_id'),'7');
    assert.equal(url.searchParams.get('view'),'assignments');
    const conversationId = Number(url.searchParams.get('conversation_id'));
    assert.ok([42,43].includes(conversationId));
    requests.push(conversationId);
    const json = {ok:true,owner_user_id:1,agent_id:7,conversation_id:conversationId,
      working_attention_binding:wrongBinding?'other-session':binding,
      specialist:conversationId===42?specialist:null,
      ...(concurrent ? {specialists:conversationId===42?concurrent:[]} : {})};
    if (denied) return route.fulfill({status:403,json:{ok:false}});
    if (delayed && conversationId===42) {
      const gate = delayed;
      delayed = null;
      gate.started();
      await gate.release;
      try { await route.fulfill({json}); } catch (_error) {}
      return;
    }
    return route.fulfill({json});
  }
  const payload = request.postDataJSON() || {};
  return route.fulfill({json:{ok:true,conversation_id:payload.conversation_id,conversations:[],updates:[],messages:[]}});
});

const button = page.locator('[data-chat-specialist="research:27"]:not([hidden])');
const panel = page.locator('[data-chat-specialist-panel="research:27"]');
const inline = page.locator('.vp3-chat-research-specialist-status');
const progress = page.getByRole('button',{name:'View research progress'});
const refresh = () => page.evaluate(() => window.dispatchEvent(new Event('vp3:chat-history-updated')));
const running = (expiresAt = Date.now()+60000) => ({...job,state:'running',lease_expires_at:new Date(expiresAt).toISOString()});

try {
  await page.goto('https://research.test/');
  await page.clock.install();
  await page.evaluate(workingAttentionBinding => {
    window.STONEFELLOW_CHAT = {userId:1,agentId:7,endpoint:'/api/chat.php',csrf:'fixture',initialView:'chat',initialConversationId:42,workingAttentionBinding};
    window.VP3_CHAT_RESEARCH_SPECIALIST_V1 = {endpoint:'/api/initiative-research-status-v1.php',ownerKey:'1',agentId:7};
  }, binding);
  for (const file of ['chat.css','team-chat-v109.css','chat-specialist-rail-v1.css','chat-research-specialist-v1.css']) {
    await page.addStyleTag({content:await source(file)});
  }
  for (const file of ['chat-specialist-rail-v1.js','chat-research-specialist-v1.js','chat.js']) {
    await page.addScriptTag({content:await source(file)});
  }

  await inline.getByText(/Waiting for the research worker/).waitFor();
  assert.equal(await button.count(),0,'Queued work has no active indicator');
  assert.equal(await progress.isVisible(),false);
  specialist = running();
  await refresh();
  await button.waitFor();
  assert.equal(await panel.count(),0,'Proactive work opens only when clicked');
  assert.equal(await inline.isVisible(),false);
  await button.click();
  await panel.getByText('Researching public sources',{exact:true}).waitFor();
  assert.equal(await panel.getAttribute('role'),'dialog');
  assert.equal(await panel.locator('img').count(),0);
  assert.equal(await panel.locator('.vp3-chat-specialist-title').textContent(),subject);
  await panel.getByText(`Meeting follow-up · ${commitment}`,{exact:true}).waitFor();

  concurrent = [running(), {...running(),run_id:28,subject:'Second research assignment',meeting_followup:null}];
  await refresh();
  await page.locator('[data-chat-specialist="research:28"][data-chat-specialist-type="research"]').waitFor();
  assert.equal(await page.locator('[data-chat-specialist-type="research"]:not([hidden])').count(),2);

  await page.setViewportSize({width:390,height:780});
  await inline.waitFor();
  assert.match(await inline.textContent(),/Research Specialist · Researching public sources/);
  await button.waitFor({state:'detached'});
  if (await panel.isVisible()) await panel.getByRole('button',{name:'Close',exact:true}).click();
  await panel.waitFor({state:'detached'});
  await progress.click();
  await panel.getByText('Researching public sources',{exact:true}).waitFor();
  assert.equal(await page.locator('#chatThread .message').count(),0,'Progress stays outside saved message history');

  concurrent = [{...job,state:'completed',verification:'leads_only',message_id:62,expires_at:new Date(Date.now()+60000).toISOString()}];
  await page.evaluate(() => {
    const row=document.createElement('div');
    row.dataset.chatMessageId='62';
    row.dataset.chatConversationId='42';
    row.scrollIntoView=()=>{ row.dataset.resultOpened='1'; };
    document.getElementById('chatThread').append(row);
  });
  await refresh();
  await page.waitForFunction(() => window.VP3ChatSpecialists.snapshot({includeResults:true}).some(item=>item.key==='research:27'&&item.state==='completed'&&item.canView));
  await panel.getByRole('button',{name:'Close',exact:true}).click();
  await page.addScriptTag({content:await source('chat-mobile-specialists-v1.js')});
  const notice=page.locator('[data-chat-specialist-notice="research:27"]');
  await notice.getByRole('button',{name:'Open result',exact:true}).waitFor();
  assert.equal(await notice.count(),1,'The same completed run supplies one inline notice');
  const menu=page.locator('#openChatSidebar');
  assert.equal(await menu.locator('[data-chat-specialist-dot]').isVisible(),false,'A result is available without indicating that work is running');
  await menu.click();
  await page.getByRole('tab',{name:'Specialists',exact:true}).click();
  const mobileResult=page.locator('[data-chat-mobile-specialist="research:27"]');
  await mobileResult.getByText(`Meeting follow-up · ${commitment}`,{exact:true}).waitFor();
  assert.equal(await mobileResult.locator('img').count(),0);
  assert.match(await mobileResult.textContent(),/Search links only · No page verified/);
  await mobileResult.getByRole('button',{name:'Open activity',exact:true}).click();
  await panel.getByRole('button',{name:'Open result',exact:true}).click();
  assert.equal(await page.locator('[data-chat-message-id="62"]').getAttribute('data-result-opened'),'1');
  await page.locator('[data-chat-message-id="62"]').evaluate(row => delete row.dataset.resultOpened);
  await page.setViewportSize({width:1280,height:900});
  await button.waitFor();
  concurrent[0].verification='quoted';
  await refresh();
  assert.equal(await button.count(),1,'Desktop retains the same research indicator for the linked result');
  assert.equal(await button.evaluate(element => getComputedStyle(element,'::after').display),'none');
  await button.click();
  await panel.getByText('Source excerpt ready to review',{exact:true}).waitFor();
  await panel.getByRole('button',{name:'Open result',exact:true}).click();
  assert.equal(await page.locator('[data-chat-message-id="62"]').getAttribute('data-result-opened'),'1');

  concurrent = null;
  specialist = null;
  await refresh();
  await inline.waitFor({state:'hidden'});
  await panel.waitFor({state:'detached'});
  await page.waitForFunction(() => window.VP3ChatSpecialists.snapshot({includeResults:true}).length===0);
  specialist = {...job,state:'failed'};
  await page.clock.fastForward(12500);
  await inline.waitFor();
  assert.match(await inline.textContent(),/Research did not finish/);
  assert.equal(await progress.isVisible(),false);
  await page.setViewportSize({width:1280,height:900});
  assert.equal(await button.count(),0,'Failed work has no active indicator');
  specialist = running();
  await refresh();
  await button.waitFor();
  denied = true;
  await refresh();
  await button.waitFor({state:'detached'});
  assert.equal(await inline.isVisible(),false);
  denied = false;

  specialist = running();
  wrongBinding = true;
  const mismatched = page.waitForResponse(response => response.url().includes('initiative-research-status-v1'));
  await refresh();
  await mismatched;
  assert.equal(await button.count(),0,'A response bound to another session must never render');
  wrongBinding = false;

  let started, release;
  const sent = new Promise(resolve => { started = resolve; });
  delayed = {started,release:new Promise(resolve => { release = resolve; })};
  await refresh();
  await sent;
  await page.evaluate(() => window.STONEFELLOW_CHAT_CONTINUITY_V87.openConversation(43));
  release();
  await page.waitForFunction(() => window.STONEFELLOW_CHAT_CONTINUITY_V87.conversationId() === 43);
  const next = page.waitForResponse(response => new URL(response.url()).searchParams.get('conversation_id') === '43');
  await refresh();
  await next;
  assert.equal(await button.count(),0,'Late work from a different Chat must remain hidden');
  assert.equal(await inline.isVisible(),false);
  assert.equal(requests.at(-1),43);

  await page.evaluate(() => window.STONEFELLOW_CHAT_CONTINUITY_V87.openConversation(42));
  await button.waitFor();
  const browserNow = await page.evaluate(() => Date.now());
  specialist = running(browserNow+2000);
  const updated = page.waitForResponse(response => response.url().includes('initiative-research-status-v1'));
  await refresh();
  await updated;
  await button.click();
  await panel.waitFor();
  await page.clock.fastForward(2100);
  await button.waitFor({state:'detached'});
  await panel.waitFor({state:'detached'});
  assert.equal(await inline.isVisible(),false,'Expired work clears its active UI without another server reply');
  specialist = running();
  await refresh();
  await button.waitFor();
  await page.evaluate(() => {
    window.VP3ParticipantContinuity = {selectedContext:() => ({participant_id:5})};
    window.dispatchEvent(new Event('vp3:participant-selection-changed'));
  });
  await button.waitFor({state:'detached'});
  assert.deepEqual(errors,[]);
  console.log('Research specialist desktop rail and mobile drawer share one linked run and exact result. Lease expiry, failure, and session/Chat isolation verified.');
} finally {
  await browser.close();
}
