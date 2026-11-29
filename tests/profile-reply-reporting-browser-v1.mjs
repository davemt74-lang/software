import assert from 'node:assert/strict';
import {chromium} from 'playwright';
import {startProfileWorkspaceServer} from './fixtures/profile-specialist-workspace-server.mjs';

// Real scoped workspace API, canonical native replies and owner evidence ledger.
const server=await startProfileWorkspaceServer({analytics:true,replyReporting:true});
let browser,page,checks=0;const errors=[],requests=[];
const check=(ok,label)=>{assert.ok(ok,label);checks++;console.log('PASS '+label);};
try{
  browser=await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
  page=await browser.newPage({viewport:{width:1280,height:960}});page.setDefaultTimeout(15000);
  page.on('pageerror',error=>errors.push(error.message));page.on('request',request=>{if(request.url().includes('/api/profile-specialist-workspace-v1.php'))requests.push({method:request.method(),url:request.url()});});
  await page.goto(server.base);await page.waitForFunction(()=>window.VP3AgentActivityHub?.openProfile&&window.VP3ProfileOwnerReplyStatusV1);
  const panel=()=>page.locator('#vp3ChatSpecialistActivity'),metric=key=>panel().locator('[data-profile-analytics-metric="'+key+'"]');
  const openPeriod=async()=>{await page.evaluate(()=>VP3AgentActivityHub.openProfile({tab:'analytics',analyticsRef:fixtureSeed.analytics.ref}));await panel().locator('[data-profile-reply-period]').waitFor();};
  await openPeriod();
  for(const [key,value] of [['reply_messages_saved','3'],['reply_notifications_sent','1'],['reply_notifications_failed','1'],['reply_messages_viewed','1'],['resumed_conversations','1']])
    check((await metric(key).locator('td').first().innerText()).trim()===value,'real completed report renders '+key);
  check((await metric('median_reply_view_seconds').locator('td').first().innerText()).includes('60'),'report renders the verified saved-to-viewed timing sample');
  const backlog=panel().locator('[data-profile-reply-backlog]');
  check((await backlog.innerText()).includes('2 saved replies without a viewed confirmation · 1 notification failure'),'live reply follow-up backlog is separate from fixed completed events');
  check((await panel().locator('[data-profile-reply-period]').innerText()).includes('Historical replies without tracking records are outside')&&(await backlog.innerText()).includes('It does not establish that the answer was unread in email'),'report explains missing history and the email viewing boundary');
  await backlog.getByText('Oldest replies without viewed confirmation',{exact:true}).click();
  const older=server.seed.reply_reporting.unseen;
  await backlog.locator('[data-profile-reply-message="'+older.message_id+'"]').click();
  await panel().locator('[data-profile-selected-reply]').waitFor();
  const read=requests.filter(request=>new URL(request.url).searchParams.get('action')==='conversation').at(-1);
  check(new URL(read.url).searchParams.get('before_message_id')===String(older.message_id+1),'reply link requests the bounded history page ending at the exact selected saved answer');
  check(await panel().locator('[data-profile-selected-reply]').getAttribute('data-message-id')===String(older.message_id)&&!(await panel().innerText()).includes('Later conversation history 45.'),'selected answer is explicit instead of silently substituting the latest page');
  check((await panel().locator('[data-reply-evidence="'+older.message_id+'"]').innerText()).includes('No viewed confirmation'),'specialist older-history page shows its verified owner evidence');
  await panel().locator('[data-profile-reply-body]').fill('Keep this private owner draft while moving to latest.');
  await panel().getByRole('button',{name:'View latest messages',exact:true}).click();
  await panel().getByText('Later conversation history 45.',{exact:true}).waitFor();
  check(await panel().locator('[data-profile-selected-reply]').count()===0&&await panel().locator('[data-message-id]').count()===40,'View latest leaves exact-reply mode and restores normal bounded history');
  check(await panel().locator('textarea').last().inputValue()==='Keep this private owner draft while moving to latest.','exact reply navigation retains the owner’s edited draft');
  await openPeriod();await page.setViewportSize({width:390,height:844});
  await panel().locator('[data-profile-reply-period]').scrollIntoViewIfNeeded();
  check(await panel().evaluate(element=>element.scrollWidth<=element.clientWidth+1),'reply report fits the mobile workspace without horizontal scrolling');
  await panel().locator('[data-profile-reply-backlog]').getByText('Notification failures',{exact:true}).click();
  const failed=server.seed.reply_reporting.failed;
  check((await panel().locator('[data-reply-evidence="'+failed.message_id+'"]').last().innerText()).includes('Notification failed'),'mobile backlog exposes explicit notification failure without calling it unread');
  // A route returning a valid page from this same thread, but omitting the
  // selected answer, must not masquerade as a successful exact source open.
  await page.route('**/api/profile-specialist-workspace-v1.php*',async route=>{
    const url=new URL(route.request().url());
    if(url.searchParams.get('action')!=='conversation'||!url.searchParams.has('before_message_id'))return route.continue();
    const response=await route.fetch(),body=await response.json();body.data.messages.items=body.data.messages.items.filter(row=>row.message_id!==failed.message_id);
    await route.fulfill({response,json:body});
  });
  await panel().locator('[data-profile-reply-backlog] [data-profile-reply-message="'+failed.message_id+'"]').last().click();
  await panel().getByText('The selected saved reply is no longer available. Open the conversation from the conversation list to view its current messages.',{exact:true}).waitFor();
  check(await panel().locator('[data-message-id]').count()===0,'a missing exact answer produces a clear source error instead of showing another reply');
  check(requests.every(request=>request.method==='GET'),'status and report navigation perform no owner mutations');
  check(server.readWriteFailure()==='','actual read-only report endpoint changes no storage or provider state');
  await page.unroute('**/api/profile-specialist-workspace-v1.php*');await openPeriod();
  await panel().locator('[data-profile-reply-backlog]').getByText('Oldest replies without viewed confirmation',{exact:true}).click();
  await panel().locator('[data-profile-reply-backlog] [data-profile-reply-message="'+older.message_id+'"]').click();await panel().locator('[data-profile-selected-reply]').waitFor();
  await panel().locator('[data-profile-reply-body]').fill('A new reviewed answer after opening an older reply.');
  await panel().getByRole('button',{name:'Send reply to visitor',exact:true}).click();
  await panel().getByText('Your reply was saved. Notification and viewing status appear with the reply.',{exact:true}).waitFor();
  check(await panel().locator('[data-profile-selected-reply]').count()===0&&await panel().getByText('A new reviewed answer after opening an older reply.',{exact:true}).count()===1,
    'a confirmed owner reply from historical view opens its actual latest page without a stale older-answer banner');
  check(requests.filter(request=>request.method==='POST').length===1,'the deliberate local reply is the only owner mutation');
  check(errors.length===0,'reply report and exact source navigation have no browser runtime errors: '+errors.join('; '));
  console.log(`PROFILE_REPLY_REPORTING_BROWSER_V1=${checks} checks PASS`);
}finally{if(browser)await browser.close();await server.close();}
