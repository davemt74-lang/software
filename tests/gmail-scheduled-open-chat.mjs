import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {readFile} from 'node:fs/promises';
import {chromium} from 'playwright';

const shell = await readFile(new URL('./chat-history-slow-browser-v1.mjs',import.meta.url),'utf8');
const base = shell.match(/const html=`([\s\S]*?)`;/)[1];
const origin = 'https://scheduled-gmail.test';
const html = base.replace('agentId:0,initialConversationId:35','agentId:70,mainFeedConversationId:56,initialConversationId:56')
  .replace('</body>',`<script>window.VP3_GMAIL_INBOX_INITIAL_V1={endpoint:'/api/gmail-inbox-initial-v1.php',
    connectionsUrl:'/connections.php',csrf:'fixture',ownerKey:'1',agentId:70};</script>
    <script src="/gmail-inbox-initial-v1.js" defer></script></body>`);
const gap=process.argv.includes('--gap');
const push = process.argv.includes('--push');
const subject = push ? 'New delivery' : 'Scheduled arrival for the open Chat';
// No browser exists when the scheduler and reminder worker commit these rows.
const closed = process.argv.includes('--closed') ? JSON.parse(
  execFileSync('php',['tests/agent-connection-gmail-inbox-v1.php','--emit-closed-chat'],{encoding:'utf8'})
    .match(/^CLOSED_CHAT=(.+)$/m)[1]) : null;
const browser = await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH || undefined});
try {
  if (closed) {
    const desktop=await browser.newContext({timezoneId:'America/Phoenix'});
    const phone=await browser.newContext({timezoneId:'America/Phoenix',viewport:{width:390,height:844},hasTouch:true});
    for (const device of [desktop,desktop,phone]) {
      const tab=await device.newPage();
      tab.setDefaultTimeout(9000);
      await tab.route(origin+'/**',async route=>{
        const request=route.request();
        const url=new URL(request.url());
        if(url.pathname==='/chat.php')return route.fulfill({contentType:'text/html',body:html});
        if(/\.(js|css)$/.test(url.pathname))return route.fulfill({contentType:url.pathname.endsWith('.js')?'text/javascript':'text/css',
          body:await readFile(new URL('..'+url.pathname,import.meta.url))});
        const input=request.postData()?request.postDataJSON():Object.fromEntries(url.searchParams);
        assert.ok(!['send','new'].includes(input.action));
        if(input.action==='load')assert.equal(Number(input.conversation_id),56);
        return route.fulfill({json:{ok:true,conversation_id:56,conversations:[],updates:[],messages:input.action==='load'?closed:[],
          latest_message_id:Number(closed[1].id)}});
      });
      await tab.goto(origin+'/chat.php');
      await tab.getByText(subject,{exact:true}).waitFor();
      await tab.getByText(/Check the greenhouse/).first().waitFor();
      for(const item of closed)assert.equal(await tab.locator('[data-chat-conversation-id="56"][data-chat-message-id="'+item.id+'"]').count(),1);
      assert.equal(await tab.locator('[data-gmail-inbox-update]').count(),1);
    }
    console.log('PASS Cloud saved Gmail and reminder IDs '+closed.map(x=>x.id).join(', ')+' before Chat opened. Both rendered once in two tabs and phone.');
  } else {
  const page = await browser.newPage(push ? {viewport:{width:390,height:844},hasTouch:true} : {});
  await page.addInitScript(id => {
    localStorage.setItem('vp3:chat:active:1:70',JSON.stringify({id,at:Date.now()}));
  },push ? 13 : 0);
  let result, documentLoads=0, statusReads=0, postReads=0, timedOut=false;
  await page.route(origin+'/**',async route=>{
    const url=new URL(route.request().url());
    if (url.pathname==='/chat.php') {
      documentLoads++;
      return route.fulfill({contentType:'text/html',body:html});
    }
    const name=url.pathname.slice(1);
    if (name.endsWith('.js') || name.endsWith('.css')) {
      const body=await readFile(new URL('../'+name,import.meta.url),'utf8');
      return route.fulfill({contentType:name.endsWith('.js')?'text/javascript':'text/css',body});
    }
    const request=route.request();
    const input=request.postData()?request.postDataJSON():Object.fromEntries(url.searchParams);
    if (name==='api/gmail-inbox-initial-v1.php') {
      assert.equal(input.action,'status');
      statusReads++;
      if (!gap && result && !timedOut) {
        // Leave a status read unanswered until the production eight-second deadline.
        timedOut=true;
        return;
      }
      return route.fulfill({json:{ok:true,review:{state:'needs_start',limit:50,inbox_background:{state:'checked',last_checked_at:'2026-12-11T13:00:00Z'},
        inbox_updates:result?.updates ?? {scope_ref:'e'.repeat(64),pending:false,latest:null}}}});
    }
    assert.ok(!['new','send'].includes(input.action),'opening Main Feed must not create a Chat or send a message');
    const messages=[];
    if (input.action==='load') {
      assert.equal(Number(input.conversation_id),56);
      messages.push({id:gap?4451:1,role:'assistant',message:'Already open'});
    }
    if (input.action==='messages_after' && result) {
      assert.equal(Number(input.conversation_id),56);
      if (Number(input.after_id)<Number(result.message.id) || input.pending_message_ids?.includes(Number(result.message.id))) {
        messages.push(result.message);
        postReads++;
      }
    }
    return route.fulfill({json:{ok:true,conversation_id:56,conversations:[],updates:[],messages,latest_message_id:result?.message.id??1}});
  });
  await page.goto(origin+'/chat.php');
  await page.getByText('Already open',{exact:true}).waitFor({timeout:7000});
  await page.waitForResponse(response=>response.url().includes('gmail-inbox-initial')&&response.request().method()==='POST');
  assert.equal(await page.locator('[data-gmail-inbox-update]').count(),0);
  // Run the recurring worker with native test storage only after Chat is already showing history.
  const out=execFileSync('php',['tests/agent-connection-gmail-inbox-v1.php',push ? '--emit-push-chat' : '--emit-scheduled-chat'],{encoding:'utf8'});
  result=JSON.parse(out.match(/^SCHEDULED_CHAT=(.+)$/m)[1]);
  const card=page.locator('[data-chat-conversation-id="56"][data-chat-message-id="'+result.message.id+'"] [data-gmail-inbox-update]');
  await card.getByText(subject,{exact:true}).waitFor({timeout:45000});
  assert.equal(await card.getByRole('button',{name:'Open',exact:true}).count(),1);
  assert.equal(await card.getByRole('button',{name:'Reply',exact:true}).count(),1);
  await page.waitForResponse(response=>response.url().includes('gmail-inbox-initial')&&response.request().method()==='POST',{timeout:45000});
  assert.equal(await card.count(),1);
  assert.equal(documentLoads,1);
  const monitor=await page.evaluate(()=>[window.VP3GmailInboxInitialV1.scanDiagnostics(56),window.VP3GmailInboxInitialV1.scanDiagnostics(57)]);
  assert.equal(monitor[0]?.last_checked_at,'2026-12-11T13:00:00Z');
  assert.equal(monitor[0]?.chatId,56);
  assert.equal(monitor[0]?.messageId,Number(result.message.id));
  assert.equal(monitor[0]?.rendered,true);
  assert.equal(monitor[1],null);
  if(gap){
    assert.ok(postReads>=1 && Number(result.message.id)<4451);
    const ids=await page.locator('[data-chat-message-id]').evaluateAll(nodes=>nodes.map(el=>Number(el.dataset.chatMessageId)));
    assert.ok(ids.indexOf(Number(result.message.id))<ids.indexOf(4451),'repair keeps older mail before newer posts');
  }else assert.ok(timedOut && statusReads>=3 && postReads>=1);
  console.log('PASS '+(push?'Google push':'scheduled scan')+' and replay while Chat 56 stays open: one durable post, one visible card, Open and Reply, no clicks or refresh');
  }
} finally { await browser.close(); }
