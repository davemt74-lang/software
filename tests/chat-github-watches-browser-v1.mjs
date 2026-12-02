import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import path from 'node:path';
import {randomBytes} from 'node:crypto';
import {githubWatchFixture} from './fixtures/chat-github-watches-browser-v1.mjs';

const f = await githubWatchFixture();
const {chromium} = await import(process.env.VP3_PLAYWRIGHT_MODULE || 'playwright');
let browser,checks = 0;
const check = (condition,label) => { assert.ok(condition,label);checks++; };
const equal = (actual,expected,label) => { assert.deepEqual(actual,expected,label);checks++; };
async function request(action,fields={},options={},expected=200) {
  const result = await f.call(action,fields,options);equal(result.status,expected,action + ': ' + JSON.stringify(result.data));
  check(result.headers.get('cache-control')?.includes('no-store'),'Watch responses are never cached');return result.data;
}
async function source(action,fields={},expected=200) {
  const result = await f.source(action,fields);equal(result.status,expected,action + ': ' + JSON.stringify(result.data));return result.data;
}
const sourceFields = group => ({source_group_id:group.id,source_revision:group.revision});
const createFields = (group,review,id=randomBytes(16).toString('hex')) => ({...sourceFields(group),request_id:id,review_revision:review.review_revision,github_revision:review.github_revision});
async function until(test,label,timeout=12000) { const end=Date.now()+timeout;while(!await test()){if(Date.now()>end)throw Error(label);await new Promise(resolve=>setTimeout(resolve,50));} }
async function stageGitHub(page) {
  const clear=page.getByRole('button',{name:'Clear sources',exact:true});if(await clear.isVisible())await clear.click();
  await page.getByLabel('Chat draft').fill('/github');await page.getByLabel('Chat draft').press('Enter');
  for(const number of [17,18])await page.locator('[data-source-key="github_pr:7:'+number+'"]').check();
  await page.getByRole('button',{name:'Add selected',exact:true}).click();await page.getByText('Sources: 2 GitHub PRs',{exact:true}).waitFor();
}
async function newWatchReview(page) {
  await page.getByRole('button',{name:'Watch selected PRs',exact:true}).click();
  await page.waitForFunction(()=>[...document.querySelectorAll('[data-github-watch-dialog] button')].some(button=>!button.disabled&&['Save reviewed watches','Review another watch request','Review selection again'].includes(button.textContent)));
  const again=page.getByRole('button',{name:/^Review (another watch request|selection again)$/});if(await again.isVisible())await again.click();
  await page.getByRole('button',{name:'Save reviewed watches',exact:true}).waitFor();
}
try {
  equal(f.scalar("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name LIKE 'phone_%'"),0,'The actual source/watch host has no Phone schema or enrollment');
  f.run('$grant=vp3_github_state_v1($pdo,csg_user());vp3_github_policy_save_v1($pdo,csg_user(),["revision"=>$grant["revision"],"repositories"=>[7],"updates"=>true,"agent_read"=>true,"code_read"=>false,"investigation_read"=>true],"csg_http");');
  await f.configure({investigation:true});
  const repositories = await source('github_repositories');equal(repositories.default_repository_id,7,'A single permitted repository is explicit');
  const listed = await source('list',{kind:'github',repository_id:7,query:''});equal(listed.items.length,10,'Actual GitHub listing is bounded to ten PRs');
  const group = (await source('review',{selections:listed.items.slice(0,2).map(item=>({ref:item.ref,review_ids:[]}))})).group;
  equal(group.sources.map(item=>item.github.number),[17,18],'Reviewed source membership preserves the selected order');
  equal(f.scalar('SELECT COUNT(*) FROM chat_messages'),0,'Source listing and review create no Chat message');
  for (const table of ['chat_github_watch_members_v1','chat_github_watch_outbox_v1','chat_github_watch_groups_v1','chat_github_watch_requests_v1']) f.run('$pdo->exec(' + JSON.stringify('DROP TABLE '+table) + ');');
  await request('review',sourceFields(group),{},503);
  equal((await source('get',{group_id:group.id})).group.revision,group.revision,'Ordinary source review survives a missing watch-card upgrade');
  f.run('vp3_chat_github_watches_install_v1($pdo);');
  const readsBefore = (await f.providerReads()).length;
  const review = (await request('review',sourceFields(group))).review;
  check(review.ready && review.members.length===2,'Local watch review shows the exact ordered selection');
  equal((await f.providerReads()).length,readsBefore,'Watch review performs no provider I/O');
  equal(f.scalar('SELECT COUNT(*) FROM chat_github_watch_requests_v1'),0,'Review does not reserve a mutation');
  await request('create',{...createFields(group,review),enable_calls:true},{},422);
  await request('review',{...sourceFields(group),csrf_token:'stale'},{},419);
  await request('review',{...sourceFields(group),owner_key:'3'},{},409);
  await request('review',{...sourceFields(group),conversation_id:21},{},403);
  const input = createFields(group,review),created = await request('create',input);
  equal(created.request.status,'completed','Actual create commits a completed receipt');
  check(created.group.available && created.group.members.length===2,'Created group contains both actual saved watches');
  equal(f.scalar('SELECT COUNT(*) FROM agent_github_watches_v1'),2,'Exactly two canonical saved watches were created');
  equal(f.scalar('SELECT COUNT(*) FROM chat_messages'),1,'Exactly one native assistant card was created');
  equal(f.scalar('SELECT role FROM chat_messages'),'assistant','The original card uses the native assistant message lane');
  const savedReads = (await f.providerReads()).length,replayed = await request('create',input);
  equal(replayed.group.id,created.group.id,'Same request recovers the original group');equal(replayed.group.message_id,created.group.message_id,'Same request recovers the original message');
  equal((await f.providerReads()).length,savedReads,'Completed replay has no provider dispatch');
  await request('create',{...input,source_revision:'f'.repeat(64)},{},409);
  const cancellation = randomBytes(16).toString('hex'),canceled = await request('cancel',{request_id:cancellation});
  equal(canceled.request.status,'canceled','Canceling an absent request creates a terminal tombstone');
  const late = await request('create',createFields(group,review,cancellation));equal(late.request.status,'canceled','A delayed original create cannot pass the cancel tombstone');
  equal(f.scalar('SELECT COUNT(*) FROM chat_messages'),1,'Canceled create adds no watch card');
  const alreadySaved = await request('cancel',{request_id:input.request_id});equal(alreadySaved.request.status,'completed','Cancel after commit truthfully returns the original completed receipt');

  browser = await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH || undefined});
  const page = await browser.newPage({viewport:{width:1180,height:900}}),errors=[];
  page.on('pageerror',error=>errors.push(error.message));page.setDefaultTimeout(12000);
  await page.goto(f.base+'/chat.php');await page.waitForFunction(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87?.isReady());
  await page.locator('[data-github-watch-card]').waitFor();equal(await page.locator('[data-github-watch-card]').count(),1,'Actual Chat history hydrates the original saved watch card');
  await page.getByLabel('Chat draft').fill('/github');await page.getByLabel('Chat draft').press('Enter');
  await page.locator('[data-source-key="github_pr:7:17"]').check();await page.locator('[data-source-key="github_pr:7:18"]').check();
  await page.getByRole('button',{name:'Add selected',exact:true}).click();await page.getByText('Sources: 2 GitHub PRs',{exact:true}).waitFor();
  const frozen = await page.evaluate(()=>VP3ChatSources.requestContext(11,'Compare these PRs.'));
  const watchSelection=page.getByRole('button',{name:'Watch selected PRs',exact:true});await watchSelection.focus();await page.keyboard.press('Enter');
  await page.getByRole('button',{name:'Save reviewed watches',exact:true}).waitFor();
  equal(await page.locator('.vp3-gh-watch-review-list>li').count(),2,'Browser review shows all exact PR targets before saving');
  await page.keyboard.press('Escape');check(await watchSelection.evaluate(element=>document.activeElement===element),'Escape returns keyboard focus to the explicit Watch control');
  equal(f.scalar('SELECT COUNT(*) FROM chat_messages'),1,'Closing a review without saving creates no card');
  await page.keyboard.press('Enter');await page.getByRole('button',{name:'Save reviewed watches',exact:true}).waitFor();
  await page.getByRole('button',{name:'Close',exact:true}).focus();await page.keyboard.press('Tab');
  check(await page.getByRole('button',{name:'Save reviewed watches',exact:true}).evaluate(element=>document.activeElement===element),'The reviewed Save action is reachable by keyboard');
  await page.keyboard.press('Enter');await page.getByRole('heading',{name:'Watch request saved',exact:true}).waitFor();
  await page.getByRole('button',{name:'Close',exact:true}).click();await page.waitForFunction(()=>document.querySelectorAll('[data-github-watch-card]').length===2);
  equal(f.scalar('SELECT COUNT(*) FROM agent_github_watches_v1'),2,'A second explicit card reuses canonical watches');
  equal(f.scalar('SELECT COUNT(*) FROM chat_messages'),2,'A second explicit request creates its own original card');
  equal(await page.evaluate(()=>VP3ChatSources.requestContext(11,'Compare these PRs.')),frozen,'Watching does not replace the frozen analysis selection or request identity');
  const messageIds = await page.locator('[data-chat-message-id]').evaluateAll(nodes=>nodes.map(node=>node.dataset.chatMessageId));
  const card = page.locator('[data-github-watch-card]').first();await card.locator('summary').first().click();await card.locator('summary').first().focus();
  f.worker('failure');await page.evaluate(()=>VP3ChatGitHubWatches.refresh());
  await card.getByText('Active watch · Checks need attention',{exact:true}).first().waitFor();
  await card.getByText('Possible code defect',{exact:true}).first().waitFor();
  check((await card.innerText()).includes('Findings are provisional.'),'Native investigation rendering labels the classification provisional');
  check((await card.innerText()).includes('Candidate changed files: src/app.php'),'The original card displays verified candidate paths');
  equal(await card.getByRole('link',{name:'View failed job 201'}).first().getAttribute('href'),'https://github.com/fixture/private-repo/actions/runs/102/job/201','The original card links to the verified failed job');
  check(!(await page.locator('#chatThread').innerText()).includes('PRIVATE_RAW_'),'Raw logs and annotations never enter the actual browser DOM');
  equal(await page.locator('[data-chat-message-id]').evaluateAll(nodes=>nodes.map(node=>node.dataset.chatMessageId)),messageIds,'Real worker refresh updates the same native message IDs without duplicate bubbles');
  check(await card.locator('details').first().evaluate(element=>element.open),'In-place refresh preserves expanded PR details');
  check(await card.locator('summary').first().evaluate(element=>document.activeElement===element),'In-place refresh preserves keyboard focus on the same PR summary');
  equal(await page.evaluate(()=>VP3ChatSources.requestContext(11,'Compare these PRs.')),frozen,'Live worker observations leave the analysis snapshot unchanged');
  // A two-PR card can advance beyond another card sharing only its first watch.
  // Reproduce the interleaving between a control commit and its current projection.
  const singleList=await source('list',{kind:'github',repository_id:7,query:''});
  const singleSource=(await source('review',{selections:singleList.items.slice(0,1).map(item=>({ref:item.ref,review_ids:[]}))})).group;
  const singleReview=(await request('review',sourceFields(singleSource))).review;
  const single=(await request('create',createFields(singleSource,singleReview))).group;
  await page.evaluate(()=>VP3ChatGitHubWatches.refresh());
  const singleCard=page.locator('[data-github-watch-card="'+single.id+'"]');await singleCard.waitFor();
  equal(await singleCard.locator('details').count(),1,'The overlapping card contains only its one explicitly selected PR');
  const overlappingMessageIds=await page.locator('[data-chat-message-id]').evaluateAll(nodes=>nodes.map(node=>node.dataset.chatMessageId));
  let releaseBeforeControl,enteredBeforeControl;
  const beforeControlHeld=new Promise(resolve=>releaseBeforeControl=resolve),beforeControlEntered=new Promise(resolve=>enteredBeforeControl=resolve);
  let holdBeforeControl=true,interleaveControl=true;
  const holdOldControlHistory=async route=>{if(holdBeforeControl&&route.request().postDataJSON()?.action==='messages_after'){
    holdBeforeControl=false;const response=await route.fetch();enteredBeforeControl();await beforeControlHeld;return route.fulfill({response});}return route.continue();};
  const observeOtherMember=async route=>{if(interleaveControl&&route.request().postDataJSON()?.action==='control'){
    interleaveControl=false;const response=await route.fetch(),data=await response.json();
    f.worker('passed');
    const current=(await request('get',{group_id:data.group.id})).group,shared=(await request('get',{group_id:single.id})).group;
    check(current.projection_version>shared.projection_version,'The unrelated PR observation gives the two-PR card a newer version than the one-PR card');
    return route.fulfill({response,json:{...data,group:current}});}return route.continue();};
  await page.route('**/api/chat-v236.php?agent=7',holdOldControlHistory);
  const olderControlHistory=page.evaluate(()=>VP3ChatGitHubWatches.refresh()).catch(error=>error);
  try {
    await beforeControlEntered;await page.route('**/api/chat-github-watches-v1.php',observeOtherMember);
    await card.getByRole('button',{name:'Pause shared watch for S1',exact:true}).click();
    await card.getByText('Paused watch · Checks need attention',{exact:true}).waitFor();
    await page.locator('[data-github-watch-card]').nth(1).getByText('Paused watch · Checks need attention',{exact:true}).waitFor();
    await singleCard.getByText('Paused watch · Checks need attention',{exact:true}).waitFor();
    check(Number(await singleCard.getAttribute('data-projection-version'))<Number(await card.getAttribute('data-projection-version')),'The one-PR card refreshes at its own lower valid projection version');
    releaseBeforeControl();await olderControlHistory;
    equal(await singleCard.getByText('Active watch · Checks need attention',{exact:true}).count(),0,'A delayed pre-control history response cannot restore the old shared-watch state');
    equal(await page.locator('[data-chat-message-id]').evaluateAll(nodes=>nodes.map(node=>node.dataset.chatMessageId)),overlappingMessageIds,'Shared control updates all original overlapping cards without creating new messages');
  } finally {
    releaseBeforeControl();await olderControlHistory;
    await page.unroute('**/api/chat-v236.php?agent=7',holdOldControlHistory);
    await page.unroute('**/api/chat-github-watches-v1.php',observeOtherMember);
  }
  equal(f.scalar("SELECT COUNT(*) FROM agent_github_watches_v1 WHERE status='paused'"),1,'Shared pause changes exactly one canonical watch');
  equal(f.scalar("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name LIKE 'phone_%'"),0,'Browse, watch, worker delivery and controls introduce no Phone setup');
  equal(errors,[],'Actual controller/native Chat browser has no JavaScript errors');
  const screenshots=path.resolve(process.env.VP3_GITHUB_CHAT_SCREENSHOTS || 'artifacts/github-chat');await fs.mkdir(screenshots,{recursive:true});
  await page.screenshot({path:path.join(screenshots,'github-chat-desktop.png'),fullPage:true});
  await page.setViewportSize({width:320,height:720});
  await page.waitForFunction(()=>document.querySelector('.chat-sidebar').getBoundingClientRect().right<=0);
  await page.screenshot({path:path.join(screenshots,'github-chat-mobile.png'),fullPage:true});
  check(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'Watch cards fit a320px viewport');
  check(await page.evaluate(()=>[...document.querySelectorAll('[data-github-watch-card], [data-github-watch-card] *')].every(element=>!['auto','scroll'].includes(getComputedStyle(element).overflowY)||element.scrollHeight<=element.clientHeight+1)),'Watch cards introduce no nested vertical scroller');
  await page.setViewportSize({width:1180,height:900});
  const rejectRefresh=async route=>{if(route.request().postDataJSON()?.action==='messages_after')return route.fulfill({status:503,json:{ok:false,error:'Fixture history is temporarily unavailable.'}});return route.continue();};
  await page.route('**/api/chat-v236.php?agent=7',rejectRefresh);await page.evaluate(()=>VP3ChatGitHubWatches.refresh());
  await card.getByText('Monitoring could not be refreshed. These saved observations may be out of date.',{exact:true}).waitFor();
  equal(await card.locator('.vp3-gh-watch-health').getAttribute('data-state'),'unavailable','Failed monitoring refresh cannot leave an old green health card');
  await page.unroute('**/api/chat-v236.php?agent=7',rejectRefresh);await page.evaluate(()=>VP3ChatGitHubWatches.refresh());
  await card.locator('.vp3-gh-watch-health[data-state="healthy"]').waitFor();

  await stageGitHub(page);await newWatchReview(page);
  check((await page.locator('.vp3-gh-watch-review-list').innerText()).includes('existing paused watch'),'Review truthfully retains an existing paused watch');
  let lostPayload,loseNext=true;
  const loseAcknowledgement=async route=>{const payload=route.request().postDataJSON();if(loseNext&&payload?.action==='create'){
    loseNext=false;lostPayload=payload;const response=await route.fetch();const saved=await response.json();assert.equal(saved.request.status,'completed');
    return route.fulfill({status:503,json:{ok:false,error:'Fixture saved acknowledgement was lost.'}});}return route.continue();};
  await page.route('**/api/chat-github-watches-v1.php',loseAcknowledgement);const beforeLost=Number(f.scalar('SELECT COUNT(*) FROM chat_messages'));
  await page.getByRole('button',{name:'Save reviewed watches',exact:true}).click();await page.getByText('Fixture saved acknowledgement was lost.',{exact:false}).waitFor();
  equal(f.scalar('SELECT COUNT(*) FROM chat_messages'),beforeLost+1,'Lost HTTP acknowledgement follows one real committed card');
  const readsAfterLost=(await f.providerReads()).length;await page.unroute('**/api/chat-github-watches-v1.php',loseAcknowledgement);
  await page.getByRole('button',{name:'Check saved request',exact:true}).click();await page.getByRole('heading',{name:'Watch request saved',exact:true}).waitFor();
  equal((await f.providerReads()).length,readsAfterLost,'Checking an uncertain Watch request does not verify PRs again');
  equal(await page.evaluate(()=>JSON.parse(sessionStorage.getItem('vp3:github-watch-request:1:7:11')).payload.request_id),lostPayload.request_id,'Recovery preserves the original durable Watch request identity');
  equal(f.scalar('SELECT COUNT(*) FROM chat_messages'),beforeLost+1,'Recovery creates no second card');
  await page.getByRole('button',{name:'Close',exact:true}).click();

  // The actual provider is held after its owner-fenced request reservation.
  // Closing the dialog keeps the identity; cancellation can still win safely.
  await fs.rm(path.join(f.root,'create-entered'),{force:true});await fs.rm(path.join(f.root,'create-release'),{force:true});await f.configure({hold_create:true});
  await newWatchReview(page);const beforeCancel=Number(f.scalar('SELECT COUNT(*) FROM chat_messages'));
  const canceledCreateReply=page.waitForResponse(response=>new URL(response.url()).pathname==='/api/chat-github-watches-v1.php'&&response.request().postDataJSON()?.action==='create');
  await page.getByRole('button',{name:'Save reviewed watches',exact:true}).click();
  await until(async()=>fs.access(path.join(f.root,'create-entered')).then(()=>true,()=>false),'Provider did not reach the controlled request reservation');
  const pendingId=await page.evaluate(()=>JSON.parse(sessionStorage.getItem('vp3:github-watch-request:1:7:11')).payload.request_id);
  await page.getByRole('button',{name:'Close',exact:true}).click();await page.getByRole('button',{name:'Watch selected PRs',exact:true}).click();
  await page.getByRole('heading',{name:'Watch request received',exact:true}).waitFor();
  equal(await page.evaluate(()=>JSON.parse(sessionStorage.getItem('vp3:github-watch-request:1:7:11')).payload.request_id),pendingId,'Closing and reopening keeps the pending original request');
  await page.getByRole('button',{name:'Cancel unfinished request',exact:true}).click();await page.getByRole('heading',{name:'Unfinished request canceled',exact:true}).waitFor();
  await fs.writeFile(path.join(f.root,'create-release'),'release');await f.configure({hold_create:false});
  equal((await (await canceledCreateReply).json()).request.status,'canceled','The released original verification returns the same terminal cancellation');
  await until(()=>f.scalar('SELECT state FROM chat_github_watch_requests_v1 WHERE request_id='+"'"+pendingId+"'")==='canceled','Cancel receipt was not retained');
  equal(f.scalar('SELECT COUNT(*) FROM chat_messages'),beforeCancel,'Cancellation of a real in-flight verification creates no card');
  equal(f.scalar("SELECT COUNT(*) FROM agent_github_watches_v1 WHERE status='paused'"),1,'Canceling a new request does not stop or resume existing watches');
  await page.getByRole('button',{name:'Close',exact:true}).click();

  // A later completion belongs to the originating Chat even after a page switch.
  await fs.rm(path.join(f.root,'create-entered'),{force:true});await fs.rm(path.join(f.root,'create-release'),{force:true});await f.configure({hold_create:true});
  await newWatchReview(page);const beforeSwitch=Number(f.scalar('SELECT COUNT(*) FROM chat_messages'));
  await page.getByRole('button',{name:'Save reviewed watches',exact:true}).click();await until(async()=>fs.access(path.join(f.root,'create-entered')).then(()=>true,()=>false),'Switched request did not enter verification');
  const switchedId=await page.evaluate(()=>JSON.parse(sessionStorage.getItem('vp3:github-watch-request:1:7:11')).payload.request_id);
  await page.goto(f.base+'/chat.php?conversation_id=12');await page.waitForFunction(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87?.isReady());
  await fs.writeFile(path.join(f.root,'create-release'),'release');await f.configure({hold_create:false});
  await until(()=>f.scalar('SELECT state FROM chat_github_watch_requests_v1 WHERE request_id='+"'"+switchedId+"'")==='completed','Original request did not complete');
  equal(f.scalar('SELECT COUNT(*) FROM chat_messages'),beforeSwitch+1,'A late completion saves one card');
  equal(f.scalar('SELECT COUNT(*) FROM chat_messages WHERE conversation_id=12'),0,'The newly opened Chat receives no retargeted card');
  equal(await page.locator('[data-github-watch-card]').count(),0,'No late card appears in the currently different Chat');
  await page.goto(f.base+'/chat.php?conversation_id=11');await page.waitForFunction(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87?.isReady());
  await page.getByRole('button',{name:'Watch selected PRs',exact:true}).click();await page.getByRole('heading',{name:'Watch request saved',exact:true}).waitFor();
  equal(await page.evaluate(()=>JSON.parse(sessionStorage.getItem('vp3:github-watch-request:1:7:11')).payload.request_id),switchedId,'Returning to the original Chat recovers its same request');
  await page.getByRole('button',{name:'Close',exact:true}).click();

  // The watch API can learn about revocation while an older authorized history
  // response is still in flight. Equal source generations must not restore it.
  let releaseHistory,historyEntered;const holdHistory=new Promise(resolve=>releaseHistory=resolve),historyBegan=new Promise(resolve=>historyEntered=resolve);
  let holdNext=true;
  const holdAuthorized=async route=>{if(holdNext&&route.request().postDataJSON()?.action==='messages_after'){
    holdNext=false;const response=await route.fetch();historyEntered();await holdHistory;return route.fulfill({response});}return route.continue();};
  await page.route('**/api/chat-v236.php?agent=7',holdAuthorized);
  const olderHistory=page.evaluate(()=>VP3ChatGitHubWatches.refresh()).catch(error=>error);
  try {
    await historyBegan;f.run("$pdo->exec(\"UPDATE agent_connections_v1 SET status='disconnected' WHERE owner_user_id=1 AND provider='github'\");");
    const redactedResponse=page.waitForResponse(response=>new URL(response.url()).pathname==='/api/chat-github-watches-v1.php'&&response.request().postDataJSON()?.action==='request');
    await page.getByRole('button',{name:'Watch selected PRs',exact:true}).click();
    const redacted=await (await redactedResponse).json();check(redacted.group.available===false,'The separate actual watch API reports current access loss');
    await page.waitForFunction(()=>![...document.querySelectorAll('[data-github-watch-card]')].some(element=>element.textContent.includes('PRIVATE_PR_')));
    releaseHistory();await olderHistory;
    check(!(await page.locator('#chatThread').innerText()).includes('PRIVATE_PR_'),'An older authorized history response cannot restore private PR fields after current redaction');
  } finally { releaseHistory();await olderHistory;await page.unroute('**/api/chat-v236.php?agent=7',holdAuthorized); }
  await page.getByRole('button',{name:'Close',exact:true}).click();
  f.run("$pdo->exec(\"UPDATE agent_connections_v1 SET status='connected' WHERE owner_user_id=1 AND provider='github'\");");
  await page.evaluate(()=>VP3ChatGitHubWatches.refresh());await stageGitHub(page);await newWatchReview(page);
  check((await page.locator('[data-github-watch-dialog]').innerText()).includes('PRIVATE_PR_'),'An open Watch review initially displays the authorized exact selection');
  f.run("$pdo->exec(\"UPDATE agent_connections_v1 SET status='disconnected' WHERE owner_user_id=1 AND provider='github'\");");
  await page.evaluate(()=>VP3ChatGitHubWatches.refresh());
  check(!(await page.locator('[data-github-watch-dialog]').innerText()).includes('PRIVATE_PR_'),'History access loss immediately withdraws private titles from an already-open Watch review');
  await page.getByRole('button',{name:'Close',exact:true}).click();
  f.run("$pdo->exec(\"UPDATE agent_connections_v1 SET status='connected' WHERE owner_user_id=1 AND provider='github'\");");
  await page.evaluate(()=>VP3ChatGitHubWatches.refresh());await stageGitHub(page);
  check((await page.locator('#chatThread').innerText()).includes('PRIVATE_PR_'),'Current authority restores the original watch cards before source access changes');
  await page.getByLabel('Chat draft').fill('/github');await page.getByLabel('Chat draft').press('Enter');
  await page.locator('[data-source-key="github_pr:7:17"]').waitFor();
  f.run("$pdo->exec(\"UPDATE agent_connections_v1 SET status='disconnected' WHERE owner_user_id=1 AND provider='github'\");");
  await page.getByRole('button',{name:'Find repositories',exact:true}).click();
  await page.getByText('Connect GitHub and allow Agent reading in Connections to select PRs.',{exact:true}).waitFor();
  check(!(await page.locator('#chatThread').innerText()).includes('PRIVATE_PR_'),'Confirmed source-API access loss immediately withdraws already-mounted watch details');
  check(!(await page.locator('[data-chat-sources]').innerText()).includes('PRIVATE_PR_'),'The same access loss withdraws the frozen source selection details');
  equal(errors,[],'All recovery, authorization, keyboard and responsive journeys finish without JavaScript errors');
  console.log('GITHUB_CHAT_BROWSER_V1=PASS '+checks+' checks; actual source/watch/Chat controllers and worker, immutable source snapshots and original-card refresh; zero live provider/model/phone calls');
} catch(error) { console.error(f.logs.slice(-14000));throw error; }
finally { await browser?.close();await f.close(); }
