import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import {sourceFixture} from './fixtures/chat-source-browser-v1.mjs';

const {chromium} = await import(process.env.VP3_PLAYWRIGHT_MODULE || 'playwright');
const browser = await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH || undefined});
let checks = 0;
async function check(label,run) { await run();checks++;console.log('PASS ' + label); }
try {
  const f = await sourceFixture(browser), p = f.page;
  await check('slash discovery supports keyboard completion and preserves unrelated drafts',async () => {
    await p.getByLabel('Chat draft').fill('/');await p.locator('.vp3-command-menu:not([hidden])').waitFor();assert.equal(await p.locator('.vp3-command-option').count(),6);
    await p.getByLabel('Chat draft').fill('/em');await p.getByLabel('Chat draft').press('Tab');assert.equal(await p.getByLabel('Chat draft').inputValue(),'/emails ');
    assert.equal((await p.evaluate(() => fixture.commands)).length,0);
    await p.getByLabel('Chat draft').fill('Keep my unfinished instruction');await p.getByLabel('Choose a Chat command').click();await p.getByRole('option',{name:'/images Choose photos as image references'}).click();
    assert.equal(await p.getByLabel('Chat draft').inputValue(),'Keep my unfinished instruction');assert.deepEqual(await p.evaluate(() => fixture.commands.at(-1)),{kind:'images',query:'',consumeDraft:false});
  });
  await check('email selection persists across pagination and a search change',async () => {
    await f.open();await f.select('email:one');await p.getByRole('button',{name:'Load more',exact:true}).click();await p.locator('[data-source-key="email:three"]').waitFor();await f.select('email:three');
    await p.getByRole('searchbox').fill('Vendor Two');await p.getByRole('button',{name:'Search',exact:true}).click();await p.locator('[data-source-key="email:two"]').waitFor();
    assert.match(await p.locator('.vp3-source-footer').innerText(),/2 selected/);await f.select('email:two');
    assert.equal(f.requests.filter(request => request.action === 'review').length,0);assert.equal(f.requests.filter(request => request.action === 'send').length,0);
  });
  await check('saved attachment reviews are explicit and unretrieved files stay excluded',async () => {
    await p.getByRole('button',{name:'Preview',exact:true}).click();await p.getByText('Attachments',{exact:true}).waitFor();
    const quote = p.getByLabel('Quote.pdf · readable'), terms = p.getByLabel('Terms.pdf · No saved review; not included');
    assert.equal(await quote.isChecked(),false);assert.equal(await terms.isDisabled(),true);await quote.check();
    await p.getByText('Read saved review · Quote.pdf',{exact:true}).click();await p.getByText('The attached quote includes a two-year warranty.',{exact:true}).waitFor();
    assert.match(await p.locator('.vp3-source-attachment-review').innerText(),/Two-year warranty is included. \(page 2\)/);
    await p.getByRole('button',{name:'Add selected',exact:true}).click();await p.locator('[data-chat-sources]:not([hidden])').waitFor();
    const review = f.requests.findLast(request => request.action === 'review');assert.equal(review.selections.length,3);assert.deepEqual(review.selections[2].review_ids,['a'.repeat(32)]);
    assert.match(await p.locator('[data-chat-sources]').innerText(),/1 of 2 attachments included/);assert.match(await p.locator('[data-chat-sources]').innerText(),/partial coverage/);
    assert.equal(await p.getByLabel('Chat draft').inputValue(),'Keep my unfinished instruction');
  });
  await check('review shows exact selected content and never executes source markup',async () => {
    await p.getByRole('button',{name:'Review / remove',exact:true}).click();await p.locator('.vp3-source-detail').first().waitFor();assert.equal(await p.locator('.vp3-source-detail').count(),3);
    assert.match(await p.locator('.vp3-source-content').innerText(),/\$2,400/);assert.equal(await p.evaluate(() => window.sourceInjected),undefined);
    await p.getByText('Read saved review · Quote.pdf',{exact:true}).click();assert.match(await p.locator('.vp3-source-attachment-review').innerText(),/Does the price include installation/);
    assert.equal(await p.locator('.vp3-source-content script,.vp3-source-content img').count(),0);await p.getByRole('button',{name:'Done',exact:true}).click();
  });
  await check('editing a group refreshes expired source references without changing a pending request',async () => {
    const pending = await p.evaluate(() => VP3ChatSources.requestContext(42,document.getElementById('chatInput').value));
    const previous = f.requests.findLast(row => row.action === 'review').selections.map(source => source.ref);f.rotateRefs();
    await p.getByRole('button',{name:'Add sources',exact:true}).click();await p.locator('[data-source-key="email:one"]').waitFor();
    await p.getByRole('button',{name:'Add selected',exact:true}).click();await p.locator('[data-source-dialog]').waitFor({state:'detached'});
    const current = f.requests.findLast(row => row.action === 'review').selections.map(source => source.ref);
    assert.equal(current.length,previous.length);assert.ok(current.every((ref,index) => ref !== previous[index]));
    assert.deepEqual(await p.evaluate(() => VP3ChatSources.requestContext(42,document.getElementById('chatInput').value)),pending);
  });
  await check('mixed captures require an explicit broader Chat scope',async () => {
    await p.getByRole('button',{name:'Add sources',exact:true}).click();await p.getByRole('button',{name:'Captures',exact:true}).click();await p.locator('[data-source-key="capture:one"]').waitFor();
    assert.equal(await p.locator('[data-source-key="capture:two"]').count(),0);await f.select('capture:one');
    await p.getByLabel('Capture Chat scope').selectOption('agent');await p.locator('[data-source-key="capture:two"]').waitFor();await f.select('capture:two');
    assert.match(await p.locator('.vp3-source-list').innerText(),/From: Procurement planning/);
    await p.getByRole('button',{name:'Add selected',exact:true}).click();await p.locator('[data-chat-sources]').getByText('Sources: 3 emails · 2 captures',{exact:true}).waitFor();
  });
  await check('source removal reviews a new immutable group and keeps the prompt',async () => {
    const before = [...f.groups.keys()].at(-1);await p.getByRole('button',{name:'Review / remove',exact:true}).click();await p.getByRole('button',{name:'Remove S1',exact:true}).click();
    await p.locator('[data-source-dialog]').waitFor({state:'detached'});assert.notEqual([...f.groups.keys()].at(-1),before);assert.equal(f.groups.get(before).sources.length,5);
    assert.equal(await p.getByLabel('Chat draft').inputValue(),'Keep my unfinished instruction');
  });
  await check('renumbered source references require review without overwriting the draft',async () => {
    await p.getByLabel('Chat draft').fill('Use S2 as the delivery commitment.');await p.getByRole('button',{name:'Review / remove',exact:true}).click();await p.getByRole('button',{name:'Remove S1',exact:true}).click();await p.locator('[data-source-dialog]').waitFor({state:'detached'});
    await p.getByText('Source labels changed. Review the source references in your request.',{exact:true}).waitFor();
    assert.match(await p.evaluate(() => { try { VP3ChatSources.requestContext(42,document.getElementById('chatInput').value);return ''; } catch (error) { return error.message; } }),/Source labels changed/);
    await p.getByRole('button',{name:'Keep this request',exact:true}).click();assert.equal(await p.getByLabel('Chat draft').inputValue(),'Use S2 as the delivery commitment.');
    await p.getByLabel('Chat draft').fill('Compare the warranty in S3.');await p.getByRole('button',{name:'Review / remove',exact:true}).click();await p.getByRole('button',{name:'Remove S3',exact:true}).click();await p.locator('[data-source-dialog]').waitFor({state:'detached'});
    await p.getByText('Source labels changed. Review the source references in your request.',{exact:true}).waitFor();
    assert.match(await p.evaluate(() => { try { VP3ChatSources.requestContext(42,document.getElementById('chatInput').value);return ''; } catch (error) { return error.message; } }),/Source labels changed/);
    assert.equal(await p.getByLabel('Chat draft').inputValue(),'Compare the warranty in S3.');await p.getByRole('button',{name:'Keep this request',exact:true}).click();
  });
  await check('a selected thread is an exact list and incomplete expansion is visible',async () => {
    await p.getByRole('button',{name:'Clear sources',exact:true}).click();await f.open();
    await p.getByRole('button',{name:'Include conversation',exact:true}).first().click();await p.getByText('2 emails from this conversation selected. Review the exact messages before sending.',{exact:true}).waitFor();
    assert.equal(await p.locator('[data-source-key]:checked').count(),2);f.truncate();await p.getByRole('button',{name:'Include conversation',exact:true}).first().click();
    await p.getByText('This conversation has more emails than can be included together. Select individual emails from search.',{exact:true}).waitFor();assert.equal(await p.locator('[data-source-key]:checked').count(),2);
    await p.getByRole('button',{name:'Close',exact:true}).click();
  });
  await check('a delayed list or review cannot attach to a different Chat',async () => {
    const gate = f.defer('list');await f.open();await gate.began;
    await p.evaluate(() => { fixture.cid = 99;window.dispatchEvent(new Event('stonefellow:chat-context-changing')); });gate.release();
    await p.locator('[data-source-dialog]').waitFor({state:'detached'});assert.equal(await p.evaluate(() => VP3ChatSources.hasSelection()),false);
    await p.evaluate(() => { fixture.cid = 42;window.dispatchEvent(new Event('vp3:chat-context-ready')); });
    await f.open();await f.select('email:one');const reviewGate = f.defer('review');await p.getByRole('button',{name:'Add selected',exact:true}).click();await reviewGate.began;
    await p.evaluate(() => { fixture.cid = 99;window.dispatchEvent(new Event('stonefellow:chat-context-changing')); });reviewGate.release();
    await p.locator('[data-source-dialog]').waitFor({state:'detached'});assert.equal(await p.evaluate(() => VP3ChatSources.hasSelection()),false);
  });
  await check('image references and participant views cannot accept a private source group',async () => {
    await p.evaluate(() => { fixture.cid = 42;fixture.image = true; });
    assert.equal(await p.evaluate(() => VP3ChatSources.open('emails',STONEFELLOW_CHAT_CONTINUITY_V87.mediaCommandContext())),false);
    await p.evaluate(() => { fixture.image = false;fixture.participant = true; });
    assert.equal(await p.evaluate(() => VP3ChatSources.open('emails',STONEFELLOW_CHAT_CONTINUITY_V87.mediaCommandContext())),false);
    await p.evaluate(() => { fixture.participant = false; });
    await p.evaluate(() => { document.getElementById('chatInput').disabled = true; });
    assert.equal(await p.evaluate(() => VP3ChatSources.open('emails',STONEFELLOW_CHAT_CONTINUITY_V87.mediaCommandContext())),false);
    await p.evaluate(() => { document.getElementById('chatInput').disabled = false; });
  });
  await check('failure keeps selections and provides a retry without starting analysis',async () => {
    f.response('list',{status:503,json:{ok:false,error:'Search is temporarily unavailable.'}});await f.open();await p.getByText('Search is temporarily unavailable.',{exact:false}).waitFor();
    await p.getByRole('button',{name:'Try again',exact:true}).click();await f.select('email:one');await p.getByRole('button',{name:'Add selected',exact:true}).click();await p.locator('[data-chat-sources]:not([hidden])').waitFor();
    assert.equal(f.requests.filter(request => request.action === 'send').length,0);
    const a = await p.evaluate(() => VP3ChatSources.requestContext(42,'Compare these quotes.')), b = await p.evaluate(() => VP3ChatSources.requestContext(42,'Compare these quotes.'));
    assert.deepEqual(a,b);const c = await p.evaluate(() => VP3ChatSources.requestContext(42,'Summarize these quotes.'));assert.notEqual(a.request_id,c.request_id);
  });
  assert.deepEqual(f.errors,[]);await p.close();
  await check('GitHub selection requires a repository, includes merged and closed PRs, and keeps exact ordered sources',async () => {
    const github = await sourceFixture(browser),page = github.page;
    await page.getByLabel('Chat draft').fill('Compare these reviewed PRs.');await github.open('github');
    await page.getByLabel('GitHub repository').waitFor();await page.getByLabel('GitHub repository').locator('option[value="301"]').waitFor({state:'attached'});
    assert.equal(await page.getByLabel('GitHub repository').inputValue(),'');assert.equal(github.requests.filter(row => row.action === 'list').length,0);
    await page.getByLabel('GitHub repository').selectOption('301');await github.select('github:17');await github.select('github:18');
    assert.match(await page.locator('.vp3-source-list').innerText(),/merged/);await page.getByRole('button',{name:'Load more',exact:true}).click();await github.select('github:19');
    assert.match(await page.locator('.vp3-source-list').innerText(),/closed/);
    await page.getByLabel('Search GitHub PRs').fill('#18');await page.getByRole('button',{name:'Search',exact:true}).click();await page.locator('[data-source-key="github:17"]').waitFor({state:'detached'});
    assert.match(await page.locator('.vp3-source-footer').innerText(),/3 selected/);await page.getByRole('button',{name:'Add selected',exact:true}).click();
    await page.getByText('Sources: 3 GitHub PRs',{exact:true}).waitFor();assert.equal(await page.getByLabel('Chat draft').inputValue(),'Compare these reviewed PRs.');
    const group = [...github.groups.values()].at(-1);assert.deepEqual(group.sources.map(source => source.github.number),[17,18,19]);
    await page.getByRole('button',{name:'Review / remove',exact:true}).click();await page.locator('.vp3-source-detail').first().waitFor();
    assert.match(await page.locator('.vp3-source-content').innerText(),/PR metadata, checks, workflows and review status/);
    assert.equal(github.requests.filter(row => row.action === 'send').length,0);assert.deepEqual(github.errors,[]);await page.close();
  });
  await check('GitHub repository reads cannot replace a newer source tab and mixed analysis remains explicit',async () => {
    const github = await sourceFixture(browser),page = github.page,gate = github.defer('github_repositories');
    await github.open('github');await gate.began;await page.getByRole('button',{name:'Emails',exact:true}).click();await page.locator('[data-source-key="email:one"]').waitFor();gate.release();
    assert.equal(await page.getByLabel('GitHub repository').count(),0);await github.select('email:one');await page.getByRole('button',{name:'GitHub',exact:true}).click();
    await page.getByLabel('GitHub repository').selectOption('301');await github.select('github:17');await page.getByRole('button',{name:'Add selected',exact:true}).click();
    await page.getByText('Sources: 1 email · 1 GitHub PR',{exact:true}).waitFor();assert.deepEqual([...github.groups.values()].at(-1).sources.map(source => source.kind),['email','github_pr']);
    assert.deepEqual(github.errors,[]);await page.close();
  });
  await check('small GitHub picker keeps one content scroller and reachable controls',async () => {
    const github = await sourceFixture(browser,{viewport:{width:320,height:640}}),page = github.page;await github.open('github');
    await page.getByLabel('GitHub repository').selectOption('301');await page.locator('[data-source-key="github:17"]').waitFor();
    const metrics = await page.evaluate(() => { const dialog = document.querySelector('[data-source-dialog]'),footer = dialog.querySelector('footer');
      return {width:innerWidth,height:innerHeight,body:document.documentElement.scrollWidth,footer:footer.getBoundingClientRect().bottom,
        scrollers:[...dialog.querySelectorAll('*')].filter(element => element.scrollHeight > element.clientHeight + 2 && ['auto','scroll'].includes(getComputedStyle(element).overflowY)).length}; });
    assert.ok(metrics.body <= metrics.width + 1);assert.ok(metrics.footer <= metrics.height);assert.ok(metrics.scrollers <= 1);
    await fs.mkdir(new URL('../artifacts/chat-source-commands/',import.meta.url),{recursive:true});await page.screenshot({path:new URL('../artifacts/chat-source-commands/mobile-github-picker.png',import.meta.url).pathname});
    assert.deepEqual(github.errors,[]);await page.close();
  });
  await check('later searches fence late preview, thread, and review responses',async () => {
    const race = await sourceFixture(browser),page = race.page;
    for (const action of ['preview','thread','review']) {
      await race.open();await page.locator('[data-source-key="email:one"]').waitFor();if (action === 'review') await race.select('email:one');
      const gate = race.defer(action);await page.getByRole('button',{name:action === 'preview' ? 'Preview' : action === 'thread' ? 'Include conversation' : 'Add selected',exact:true}).first().click();await gate.began;
      await page.getByRole('searchbox').fill('Vendor Two');await page.getByRole('button',{name:'Search',exact:true}).click();await page.locator('[data-source-key="email:two"]').waitFor();
      if (action === 'review') await race.select('email:two');gate.release();
      assert.equal(await page.locator('[data-source-dialog]').count(),1);assert.equal(await page.locator('[data-source-key="email:one"]').count(),0);assert.equal(await page.locator('.vp3-source-detail').count(),0);
      assert.equal(await page.evaluate(() => VP3ChatSources.hasSelection()),false);await page.getByRole('button',{name:'Close',exact:true}).click();
    }
    assert.deepEqual(race.errors,[]);await page.close();
  });
  await check('phone picker has one results scroll area and reachable selection controls',async () => {
    const mobile = await sourceFixture(browser,{viewport:{width:390,height:760}}), page = mobile.page;await mobile.open();
    await page.getByRole('button',{name:'Load more',exact:true}).click();await page.locator('[data-source-key="email:three"]').waitFor();
    const metrics = await page.evaluate(() => {
      const dialog = document.querySelector('[data-source-dialog]'), content = dialog.querySelector('[data-source-content]'), footer = dialog.querySelector('footer');
      const box = element => { const r = element.getBoundingClientRect();return {left:r.left,right:r.right,top:r.top,bottom:r.bottom}; };
      return {width:innerWidth,height:innerHeight,bodyWidth:document.documentElement.scrollWidth,dialog:box(dialog),footer:box(footer),content:box(content),
        scrollers:[...dialog.querySelectorAll('*')].filter(element => element.scrollHeight > element.clientHeight + 2 && ['auto','scroll'].includes(getComputedStyle(element).overflowY)).length};
    });
    assert.ok(metrics.bodyWidth <= metrics.width + 1);assert.ok(metrics.dialog.left >= 0 && metrics.dialog.right <= metrics.width);
    assert.ok(metrics.footer.bottom <= metrics.height && metrics.content.bottom <= metrics.footer.top + 1);assert.ok(metrics.scrollers <= 1);
    await fs.mkdir(new URL('../artifacts/chat-source-commands/',import.meta.url),{recursive:true});
    await page.screenshot({path:new URL('../artifacts/chat-source-commands/mobile-picker.png',import.meta.url).pathname});
    await mobile.select('email:one');await page.getByRole('button',{name:'Add selected',exact:true}).click();await page.locator('[data-chat-sources]:not([hidden])').waitFor();
    const layout = await page.evaluate(() => {
      const thread = document.getElementById('chatThread'),shell = document.getElementById('chatComposerShell'),send = document.getElementById('sendChatButton');
      const sendBox = send.getBoundingClientRect();
      return {overlap:thread.getBoundingClientRect().bottom - shell.getBoundingClientRect().top,reserved:thread.hasAttribute('data-vp3-source-composer-space'),
        padding:parseFloat(getComputedStyle(thread).paddingBottom),sendVisible:sendBox.right <= innerWidth && sendBox.bottom <= innerHeight,
        sendHit:send.contains(document.elementFromPoint(sendBox.x + sendBox.width/2,sendBox.y + sendBox.height/2))};
    });
    assert.ok(layout.overlap <= 1);assert.equal(layout.reserved,false);assert.ok(layout.padding < 100);assert.ok(layout.sendVisible && layout.sendHit);
    await page.screenshot({path:new URL('../artifacts/chat-source-commands/mobile-staged.png',import.meta.url).pathname});assert.deepEqual(mobile.errors,[]);await page.close();
  });
  console.log('PASS ' + checks + ' source command browser journeys');
} finally { await browser.close(); }
