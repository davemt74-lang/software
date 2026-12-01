import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import {sourceFixture} from './fixtures/chat-source-browser-v1.mjs';

// The full production Chat sender, retry owner, history renderer and command
// module run together. HTTP is the boundary; PHP covers native authorization.
const {chromium} = await import(process.env.VP3_PLAYWRIGHT_MODULE || 'playwright');
const browser = await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH || undefined});
let checks = 0;
async function check(label,run) { await run();checks++;console.log('PASS ' + label); }
try {
  const f = await sourceFixture(browser,{fullChat:true}),p = f.page;
  await check('typed /emails opens the picker and consumes only its own command',async () => {
    assert.equal(await p.locator('#vp3ChatTaskMode').inputValue(),'automatic');
    await p.getByLabel('Chat draft').fill('/emails Vendor');await p.getByRole('button',{name:'Send message',exact:true}).click();await p.locator('[data-source-key="email:one"]').waitFor();
    assert.equal(await p.getByRole('searchbox').inputValue(),'Vendor');assert.equal(await p.getByLabel('Chat draft').inputValue(),'');assert.equal(f.requests.filter(row => row.action === 'send').length,0);
    assert.equal(f.requests.filter(row => row.action === 'task.route' || row.action === 'task.prepare').length,0);
    await f.select('email:one');await f.select('email:two');await p.getByRole('button',{name:'Add selected',exact:true}).click();await p.locator('[data-chat-sources]:not([hidden])').waitFor();
  });
  await check('an existing Knowledge attachment stays intact until the owner resolves the source choice',async () => {
    await p.evaluate(() => {
      fixture.knowledge = [{id:81,revision:'private-knowledge'}];fixture.knowledgeConsumed = 0;fixture.revisionConsumed = 0;fixture.ambientRead = 0;
      window.VP3ProjectKnowledgeR6 = {value:() => ({attachments:fixture.knowledge}),consume:() => { fixture.knowledgeConsumed++;fixture.knowledge = []; }};
      window.VP3KnowledgeRevisionsR11 = {value:() => { fixture.ambientRead++;return {id:81}; },consume:() => fixture.revisionConsumed++};
      window.VP3_COGNITIVE_PRESENTATION = {followUpReference:() => { fixture.ambientRead++;return {ref:'old-report'}; }};
      window.STONEFELLOW_TRANSCRIPTION_CANVAS = {sourceContext:() => { fixture.ambientRead++;return {session_id:4}; },selection:() => { fixture.ambientRead++;return {session_id:4,selected_text:'Other transcript'}; }};
      window.VP3AgentScreenShare = {contextForPrompt:() => { fixture.ambientRead++;return {screen_observation:'Other screenshot'}; }};
    });
    await p.getByLabel('Chat draft').fill('Compare the selected email sources.');await p.getByRole('button',{name:'Send message',exact:true}).click();
    await p.getByText('Choose either the selected email/capture sources or your attached Knowledge sources for this request. Both selections and your draft are kept.',{exact:true}).waitFor();
    assert.equal(f.requests.filter(row => row.action === 'send').length,0);assert.equal(await p.evaluate(() => fixture.knowledge.length),1);
    assert.equal(await p.getByLabel('Chat draft').inputValue(),'Compare the selected email sources.');
    await p.evaluate(() => { fixture.knowledge = []; });await p.getByLabel('Chat draft').fill('');
  });
  await check('normal submission binds the complete reviewed group and clickable report citations',async () => {
    await p.getByRole('button',{name:'Compare',exact:true}).click();assert.match(await p.getByLabel('Chat draft').inputValue(),/Compare these sources/);
    await p.getByRole('button',{name:'Send message',exact:true}).click();await p.locator('[data-chat-message-role="assistant"] [data-chat-source-group]').waitFor();
    const sent = f.requests.find(row => row.action === 'send');assert.deepEqual(Object.keys(sent.chat_sources_v1).sort(),['group_id','request_id','revision']);
    assert.equal(f.requests.filter(row => row.action === 'task.route' || row.action === 'task.prepare').length,0);
    assert.equal(Object.hasOwn(sent.chat_sources_v1,'sources'),false);assert.equal(f.sent.size,1);assert.equal(f.messages.length,2);
    for (const field of ['working_context_ref','agent_context','knowledge_revision','project_knowledge_r6']) assert.equal(Object.hasOwn(sent,field),false);
    assert.deepEqual(await p.evaluate(() => [fixture.knowledgeConsumed,fixture.revisionConsumed,fixture.ambientRead]),[0,0,0]);
    assert.equal(await p.locator('[data-source-action="inline-citation"]').count(),2);assert.equal(await p.locator('[data-chat-sources]:not([hidden])').count(),1);
    await p.getByRole('button',{name:'View source S2',exact:true}).click();await p.locator('[data-source-label="S2"]').waitFor();assert.match(await p.locator('.vp3-source-content').innerText(),/\$2,100/);await p.getByRole('button',{name:'Done',exact:true}).click();
  });
  await check('Chrome mode follows the visible source group with a new request identity',async () => {
    const first = f.requests.find(row => row.action === 'send').chat_sources_v1;
    await p.evaluate(() => { const mode = document.getElementById('vp3ChatTaskMode');mode.value = 'chrome';mode.dispatchEvent(new Event('change',{bubbles:true})); });
    await p.getByLabel('Chat draft').fill('Which vendor can meet our December deadline?');await p.getByRole('button',{name:'Send message',exact:true}).click();
    await p.waitForFunction(() => document.querySelectorAll('[data-chat-message-role="assistant"]').length === 2);
    const next = f.requests.findLast(row => row.action === 'send').chat_sources_v1;assert.equal(next.group_id,first.group_id);assert.equal(next.revision,first.revision);assert.notEqual(next.request_id,first.request_id);
    assert.equal(f.requests.filter(row => row.path === '/api/chat-browser-research-v1.php' && ['prepare','start'].includes(row.action)).length,0);
    assert.equal(await p.locator('#chatToolsPanel').isVisible(),false);
    await p.evaluate(() => { const mode = document.getElementById('vp3ChatTaskMode');mode.value = 'automatic';mode.dispatchEvent(new Event('change',{bubbles:true})); });
  });
  await check('a receipt for another prompt in the same source group cannot consume the current request',async () => {
    const response = [...f.sent.values()][0],request = f.requests.find(row => row.action === 'send').chat_sources_v1;
    assert.equal(await p.evaluate(({response,request}) => VP3ChatSources.validateResponse(response,request,42),{response,request}),true);
    assert.equal(await p.evaluate(({response,request}) => VP3ChatSources.validateResponse({...response,chat_sources_request_id:'f'.repeat(32)},request,42),{response,request}),false);
    assert.equal(await p.evaluate(({response,request}) => VP3ChatSources.validateResponse({...response,assistant_message_id:response.user_message_id},request,42),{response,request}),false);
  });
  await check('reload restores source history and keeps the active reviewed selection',async () => {
    await f.reload();await p.locator('[data-chat-sources]:not([hidden])').waitFor();await p.waitForFunction(() => document.querySelector('[data-chat-sources]').textContent.includes('2 emails'));
    assert.equal(await p.locator('[data-chat-message-role="assistant"] [data-chat-source-group]').count(),2);assert.equal(await p.locator('[data-source-action="inline-citation"]').count(),4);
    assert.equal(await p.evaluate(() => window.sourceInjected),undefined);assert.ok(f.requests.some(row => row.action === 'get'));
  });
  await check('source links reopen the exact reviewed source without starting an analysis',async () => {
    const id = [...f.groups.keys()][0],sentBefore = f.requests.filter(row => row.action === 'send').length;
    await f.reload('?agent=7&conversation_id=42&source_group=' + id + '&source=S2');
    await p.locator('[data-source-dialog] [data-source-label="S2"]').waitFor();assert.match(await p.locator('.vp3-source-content').innerText(),/\$2,100/);
    assert.equal(f.requests.filter(row => row.action === 'send').length,sentBefore);await p.getByRole('button',{name:'Done',exact:true}).click();
  });
  await check('an interrupted acknowledgement reuses the same saved request without duplicate messages',async () => {
    f.loseResponse();await p.getByLabel('Chat draft').fill('Prepare a final comparison report.');await p.getByRole('button',{name:'Send message',exact:true}).click();
    await p.waitForFunction(() => document.getElementById('chatInput').disabled === false && document.getElementById('chatInput').value === 'Prepare a final comparison report.');
    const failed = f.requests.findLast(row => row.action === 'send').chat_sources_v1, committedCount = f.messages.length;
    await p.getByRole('button',{name:'Add sources',exact:true}).click();await p.locator('[data-source-key="email:one"]').waitFor();await p.getByRole('button',{name:'Add selected',exact:true}).click();await p.locator('[data-source-dialog]').waitFor({state:'detached'});
    assert.deepEqual(await p.evaluate(() => VP3ChatSources.requestContext(42,document.getElementById('chatInput').value)),failed);
    await f.reload();await p.waitForFunction(() => document.querySelector('[data-chat-sources]')?.textContent.includes('2 emails'));
    await p.getByRole('button',{name:'Send message',exact:true}).click();await p.waitForFunction(() => document.getElementById('chatInput').disabled === false && document.getElementById('chatInput').value === '');
    assert.deepEqual(f.requests.findLast(row => row.action === 'send').chat_sources_v1,failed);assert.equal(f.messages.length,committedCount);
    assert.equal(await p.locator('[data-chat-message-role="assistant"]').count(),3);assert.equal(await p.locator('[data-chat-message-role="user"]').count(),3);
  });
  await check('clearing sources keeps a new draft and sends an ordinary request',async () => {
    await p.getByLabel('Chat draft').fill('A separate question for the Agent.');await p.getByRole('button',{name:'Clear sources',exact:true}).click();assert.equal(await p.getByLabel('Chat draft').inputValue(),'A separate question for the Agent.');
    await p.getByRole('button',{name:'Send message',exact:true}).click();await p.getByText('Ordinary Chat response.',{exact:true}).waitFor();assert.equal(Object.hasOwn(f.requests.findLast(row => row.action === 'send'),'chat_sources_v1'),false);
    assert.equal(f.requests.filter(row => row.action === 'task.route').length,1);
    await f.reload();assert.equal(await p.evaluate(() => VP3ChatSources.hasSelection()),false);assert.equal(await p.locator('[data-chat-sources]:not([hidden])').count(),0);
  });
  await check('history reuse rechecks authority and a changed source blocks dispatch until review',async () => {
    await p.evaluate(() => { document.getElementById('chatInput').disabled = true; });
    await p.getByRole('button',{name:'Use these sources',exact:true}).first().click();assert.equal(await p.evaluate(() => VP3ChatSources.hasSelection()),false);
    await p.evaluate(() => { document.getElementById('chatInput').disabled = false; });
    await p.getByRole('button',{name:'Use these sources',exact:true}).first().click();await p.waitForFunction(() => document.querySelector('[data-chat-sources]')?.textContent.includes('2 emails'));
    const group = [...f.groups.values()][0];group.available = false;
    await p.getByLabel('Chat draft').fill('Compare these again.');await p.getByRole('button',{name:'Send message',exact:true}).click();await p.getByText('Sources need review',{exact:true}).waitFor();
    assert.equal(await p.getByLabel('Chat draft').inputValue(),'Compare these again.');const count = f.requests.filter(row => row.action === 'send').length;
    await p.getByRole('button',{name:'Send message',exact:true}).click();assert.equal(f.requests.filter(row => row.action === 'send').length,count);
    await f.reload();await p.getByText('Sources need review',{exact:true}).waitFor();assert.equal(await p.locator('[data-chat-sources]').getByText(/Vendor One/).count(),0);
    assert.ok(await p.getByText('The sources for this request are no longer available.',{exact:true}).count() > 0);
  });
  await check('a late reviewed selection cannot cross a real Chat navigation',async () => {
    await p.getByRole('button',{name:'Clear sources',exact:true}).click();await p.getByLabel('Chat draft').fill('');
    await p.getByLabel('Choose a Chat command').click();await p.getByRole('option',{name:'/capture Annotated passages and saved captures'}).click();await p.locator('[data-source-key="capture:one"]').waitFor();await f.select('capture:one');
    const gate = f.defer('review');await p.getByRole('button',{name:'Add selected',exact:true}).click();await gate.began;
    await p.evaluate(() => { void STONEFELLOW_CHAT_CONTINUITY_V87.openConversation(99); });gate.release();await p.waitForFunction(() => STONEFELLOW_CHAT_CONTINUITY_V87.conversationId() === 99 && STONEFELLOW_CHAT_CONTINUITY_V87.isReady());
    assert.equal(await p.locator('[data-source-dialog]').count(),0);assert.equal(await p.evaluate(() => VP3ChatSources.hasSelection()),false);
  });
  assert.deepEqual(f.errors,[]);await p.close();
  await check('a history refresh withdraws revoked source cards, reports, and active selection',async () => {
    const refresh = await sourceFixture(browser,{fullChat:true}),page = refresh.page;await refresh.stage();
    await page.getByLabel('Chat draft').fill('Summarize this quote.');await page.getByRole('button',{name:'Send message',exact:true}).click();await page.locator('[data-chat-message-role="assistant"] [data-chat-source-group]').waitFor();
    const group = [...refresh.groups.values()][0];group.available = false;
    refresh.response('messages_after',{json:{ok:true,conversation_id:42,messages:refresh.history()}});
    await page.evaluate(() => STONEFELLOW_CHAT_CONTINUITY_V87.syncConversation(42));await page.getByText('Sources need review',{exact:true}).waitFor();
    assert.equal(await page.locator('[data-chat-sources]').getByText(/Vendor One/).count(),0);
    assert.equal(await page.locator('[data-chat-message-role="assistant"] .message-text').isVisible(),false);
    assert.equal(await page.locator('[data-chat-message-role="assistant"] .message-text').textContent(),'The sources for this report are no longer available.');
    assert.equal(await page.locator('[data-chat-source-group] [data-source-action="citation"]').count(),0);
    assert.equal(refresh.requests.filter(row => row.action === 'send').length,1);assert.deepEqual(refresh.errors,[]);await page.close();
  });
  await check('unconfirmed dispatch can be checked then deliberately prepared as a new request',async () => {
    const recovery = await sourceFixture(browser,{fullChat:true}),page = recovery.page;await recovery.stage();recovery.unconfirmResponse();
    await page.getByLabel('Chat draft').fill('Compare this quote.');await page.getByRole('button',{name:'Send message',exact:true}).click();
    await page.getByRole('button',{name:'Check saved result',exact:true}).waitFor();await page.waitForFunction(() => !document.getElementById('chatInput').disabled);
    const first = recovery.requests.findLast(row => row.action === 'send').chat_sources_v1;
    await page.getByRole('button',{name:'Send message',exact:true}).click();await page.waitForFunction(() => !document.getElementById('chatInput').disabled);
    assert.deepEqual(recovery.requests.findLast(row => row.action === 'send').chat_sources_v1,first);assert.equal(recovery.sent.size,0);
    const sendsBeforeCheck = recovery.requests.filter(row => row.action === 'send').length;
    await page.getByRole('button',{name:'Check saved result',exact:true}).click();await page.getByRole('button',{name:'Prepare a new request',exact:true}).waitFor();
    assert.equal(recovery.requests.filter(row => row.action === 'send').length,sendsBeforeCheck);
    await page.getByRole('button',{name:'Prepare a new request',exact:true}).click();assert.equal(await page.getByLabel('Chat draft').inputValue(),'Compare this quote.');
    await page.getByRole('button',{name:'Send message',exact:true}).click();await page.locator('[data-chat-message-role="assistant"] [data-chat-source-group]').waitFor();
    assert.notEqual(recovery.requests.findLast(row => row.action === 'send').chat_sources_v1.request_id,first.request_id);assert.equal(recovery.sent.size,1);assert.deepEqual(recovery.errors,[]);await page.close();
  });
  await check('checking a committed result recovers it without another send',async () => {
    const recovery = await sourceFixture(browser,{fullChat:true}),page = recovery.page;await recovery.stage();recovery.loseResponse();
    await page.getByLabel('Chat draft').fill('Summarize this quote.');await page.getByRole('button',{name:'Send message',exact:true}).click();await page.getByRole('button',{name:'Check saved result',exact:true}).waitFor();
    await page.waitForFunction(() => !document.getElementById('chatInput').disabled);const before = recovery.requests.filter(row => row.action === 'send').length;
    await page.getByRole('button',{name:'Check saved result',exact:true}).click();await page.waitForFunction(() => document.getElementById('chatInput').value === '');
    assert.equal(recovery.requests.filter(row => row.action === 'send').length,before);assert.equal(await page.locator('[data-chat-message-role="assistant"]').count(),1);assert.deepEqual(recovery.errors,[]);await page.close();
  });
  await check('real Chat phone source group leaves the normal composer usable',async () => {
    const mobile = await sourceFixture(browser,{fullChat:true,viewport:{width:390,height:760}}), page = mobile.page;await mobile.stage(['email:one','email:two']);
    await page.getByLabel('Chat draft').fill('Compare the delivery commitments.');await page.getByRole('button',{name:'Send message',exact:true}).click();await page.locator('[data-chat-message-role="assistant"] [data-chat-source-group]').waitFor();
    await fs.mkdir(new URL('../artifacts/chat-source-commands/',import.meta.url),{recursive:true});await page.screenshot({path:new URL('../artifacts/chat-source-commands/mobile-report.png',import.meta.url).pathname});
    const layout = await page.evaluate(() => {
      const send = document.getElementById('sendChatButton'),sendBox = send.getBoundingClientRect(),thread = document.getElementById('chatThread'),shell = document.getElementById('chatComposerShell');
      const report = thread.querySelector('[data-chat-message-role="assistant"] .message-text'),reportBox = report.getBoundingClientRect();
      return {width:innerWidth,body:document.documentElement.scrollWidth,sendRight:sendBox.right,sendBottom:sendBox.bottom,height:innerHeight,
        sendHit:send.contains(document.elementFromPoint(sendBox.x + sendBox.width/2,sendBox.y + sendBox.height/2)),
        reportVisible:reportBox.bottom <= shell.getBoundingClientRect().top && reportBox.top >= thread.getBoundingClientRect().top,
        reserve:thread.hasAttribute('data-vp3-source-composer-space'),tools:document.getElementById('chatToolsButton').getBoundingClientRect().width};
    });
    assert.ok(layout.body <= layout.width + 1 && layout.sendRight <= layout.width && layout.sendBottom <= layout.height);
    assert.ok(layout.sendHit && layout.reportVisible && layout.tools > 0);assert.equal(layout.reserve,false);assert.deepEqual(mobile.errors,[]);await page.close();
  });
  console.log('PASS ' + checks + ' integrated source Chat journeys');
} finally { await browser.close(); }
