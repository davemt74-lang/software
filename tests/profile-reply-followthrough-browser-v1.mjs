import assert from 'node:assert/strict';
import {mkdir,readFile,writeFile} from 'node:fs/promises';
import {createHash} from 'node:crypto';
import {createRequire} from 'node:module';
import {startProfileWorkspaceServer} from './fixtures/profile-specialist-workspace-server.mjs';
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');

// Canonical scoped API, durable native reply/consent/notification records and
// production workspace/portal renderers. All delivery callbacks are local.
const server=await startProfileWorkspaceServer({replyFollowthrough:true});
const output='artifacts/profile-reply-followthrough';
let browser,page,mode='',held=null,checks=0;const requests=[],errors=[],labels=[];
const check=(truth,label)=>{assert.ok(truth,label);checks++;labels.push(label);console.log('PASS '+label);};
const defer=()=>{let resolve;const promise=new Promise(done=>{resolve=done;});return {promise,resolve};};
try{
  await mkdir(output,{recursive:true});
  browser=await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
  page=await browser.newPage({viewport:{width:1280,height:1000}});page.setDefaultTimeout(15000);
  page.on('pageerror',error=>errors.push(error.message));
  await page.route('**/api/profile-specialist-workspace-v1.php*',async route=>{
    const request=route.request(),payload=request.method()==='POST'?request.postDataJSON():Object.fromEntries(new URL(request.url()).searchParams);
    requests.push({method:request.method(),payload});
    const response=await route.fetch();
    let delayedGate=null;
    if(mode==='lose_review'&&payload.action==='reply_followthrough_action'){mode='';return route.abort('failed');}
    if(mode==='delay_review_reload'&&payload.action==='reply_followthrough_action')mode='delay_read';
    if(mode==='delay_read'&&payload.action==='conversation'&&held){
      const gate=held;held=null;mode='';delayedGate=gate;gate.started.resolve();await gate.release.promise;
    }
    if(mode==='wrong_reply'&&payload.action==='conversation'){
      mode='';const value=await response.json();value.data.reply_followthrough.items[0].message_id++;
      return route.fulfill({response,json:value});
    }
    try{await route.fulfill({response});}catch(error){if(!/closed|disposed|cancel|abort/i.test(error.message))throw error;}
    finally{delayedGate?.finished?.resolve();}
  });
  const panel=()=>page.locator('#vp3ChatSpecialistActivity');
  const review=()=>panel().locator('[data-profile-reply-followthrough]');
  const reply=()=>panel().locator('[data-profile-reply-body]');
  const seed=server.seed.reply_followthrough;
  const state=async()=>{const r=await page.request.get(server.base+'/fixture/state');assert.equal(r.status(),200);return r.json();};
  const control=async(action,name='failed')=>{const r=await page.request.post(server.base+'/fixture/control',{data:{action,case:name}});assert.equal(r.status(),200,await r.text());};
  const reload=async()=>{await page.goto(server.base);await page.waitForFunction(()=>window.VP3AgentActivityHub?.openProfile&&window.VP3ProfileOwnerReplyStatusV1);};
  const open=async(name='failed')=>{
    const row=seed[name];await page.evaluate(target=>window.STONEFELLOW_PROFILE_ACTIVITY.open({tab:'conversations',conversationId:target.cid,replyMessageId:target.message_id}),row);
    await panel().locator('[data-profile-selected-reply][data-message-id="'+row.message_id+'"]').waitFor();
    await reply().waitFor();
  };
  const refresh=async()=>{await panel().getByRole('button',{name:'Refresh Profile',exact:true}).click();await reply().waitFor();};
  const chooseLater=async()=>{
    await review().getByRole('button',{name:/^(Remind me later|Change review reminder)$/}).click();
    const at=new Date(Math.ceil((Date.now()+3600000)/60000)*60000),local=new Date(at.getTime()-at.getTimezoneOffset()*60000).toISOString().slice(0,16);
    await review().locator('[data-profile-reply-review-time]').fill(local);
    await review().getByRole('button',{name:'Save review reminder',exact:true}).click();
    await review().getByText('Your review reminder was saved.',{exact:true}).waitFor();return at.getTime();
  };
  const fits=async(width)=>{
    await page.setViewportSize({width,height:844});await review().scrollIntoViewIfNeeded();
    const b=await panel().boundingBox();check(b&&b.x>=0&&b.x+b.width<=width+1,'follow-up workspace remains inside '+width+'px viewport');
    const overflow=await panel().evaluate(element=>({horizontal:element.scrollWidth>element.clientWidth+1,nested:[...element.querySelectorAll('*')].filter(node=>node.tagName!=='TEXTAREA'&&['auto','scroll'].includes(getComputedStyle(node).overflowY)&&node.scrollHeight>node.clientHeight+1).map(node=>node.className)}));
    check(!overflow.horizontal&&overflow.nested.length===0,'follow-up controls fit '+width+'px without horizontal or nested vertical scrolling: '+JSON.stringify(overflow));
    check((await review().locator('p,label,small,button,a').evaluateAll(nodes=>nodes.filter(n=>n.getClientRects().length&&parseFloat(getComputedStyle(n).fontSize)<12))).length===0,'follow-up copy and controls stay readable at '+width+'px');
    await page.screenshot({path:output+'/followthrough-'+width+'.png',fullPage:true});
  };
  await reload();const before=await state();
  await page.evaluate(()=>VP3AgentActivityHub.openProfile({tab:'reports'}));
  const source=panel().locator('[data-profile-source="profile:reply:'+seed.failed.message_id+'"]');await source.waitFor();
  check(await source.getAttribute('href')==='/profile-agent.php?tab=inbox&conversation='+seed.failed.cid+'&reply_message_id='+seed.failed.message_id,'current Profile report finding retains its exact canonical saved-reply destination');
  await source.scrollIntoViewIfNeeded();await page.screenshot({path:output+'/followthrough-report-desktop.png',fullPage:true});
  await source.click();await panel().locator('[data-profile-selected-reply][data-message-id="'+seed.failed.message_id+'"]').waitFor();
  check(page.url()===server.base+'/','report source opens the exact reply inside the existing private Chat workspace');
  await open();
  check((await review().innerText()).includes('The notification for this saved reply failed.')&&(await review().innerText()).includes('does not tell us whether an email was read'),'failed-notification review uses exact evidence and does not call missing viewed confirmation unread');
  check(await review().getByRole('link',{name:'Open CRM contact',exact:true}).getAttribute('href')==='/contacts.php?edit_cloud='+seed.failed.crm_contact_id,'only the verified exact CRM contact link is exposed');
  check(requests.every(r=>r.method==='GET')&&JSON.stringify(before)===JSON.stringify(await state()),'opening the exact saved reply and review controls changes no records or provider state');
  await review().getByRole('button',{name:'Open private reply draft',exact:true}).click();
  check(await panel().locator('[data-profile-draft-instruction]').evaluate(n=>n===document.activeElement),'follow-up opens the existing private draft instruction');
  await review().getByRole('button',{name:'Write follow-up',exact:true}).click();
  check(await reply().evaluate(n=>n===document.activeElement),'follow-up opens the existing manual reply composer');
  await reply().fill('Keep this owner-edited follow-up private until I send it.');
  await review().scrollIntoViewIfNeeded();await page.screenshot({path:output+'/followthrough-desktop.png',fullPage:true});
  await review().getByRole('button',{name:'Mark reviewed',exact:true}).click();
  await review().getByText('You marked this reply reviewed.',{exact:true}).waitFor();
  check(await reply().inputValue()==='Keep this owner-edited follow-up private until I send it.','mark-reviewed preserves the owner’s existing private text');
  let stored=await state();
  check(stored.profile_reply_followthrough_v1.some(r=>Number(r.reply_message_id)===seed.failed.message_id&&r.state==='reviewed')&&stored.profile_agent_messages.length===before.profile_agent_messages.length&&stored.provider_dispatches.length===0,'mark-reviewed persists only private review state and sends no reply or draft request');
  await review().getByRole('button',{name:'Reopen review',exact:true}).click();await review().getByText('Reply review reopened.',{exact:true}).waitFor();
  const selectedAt=await chooseLater();stored=await state();
  check(stored.profile_reply_followthrough_v1.some(r=>Number(r.reply_message_id)===seed.failed.message_id&&r.state==='later'&&Number(r.review_at_ms)===selectedAt),'owner-selected date and time is saved for this exact reply');
  check((await review().innerText()).includes('Review reminder set for')&&await panel().locator('[data-profile-reply-body]').count()===1,'future reminder remains a valid conversation with manual reply controls');
  for(const width of [390,320])await fits(width);
  await page.setViewportSize({width:1280,height:1000});
  await control('rpf_viewed');await control('rpf_opt_out');await refresh();
  check((await review().innerText()).includes('Review reminder set for')&&!(await review().innerText()).includes('notification for this saved reply failed'),'owner-selected internal reminder survives viewing and notification opt-out');
  await control('rpf_contact_revoke');await refresh();
  check(await review().getByRole('link',{name:'Open CRM contact',exact:true}).count()===0,'revoked owner contact consent removes the former CRM navigation');
  await control('rpf_due');await refresh();
  check((await review().innerText()).includes('The time you chose to review this reply has arrived.'),'due owner reminder reopens the exact current reply for review');
  mode='lose_review';await review().getByRole('button',{name:'Mark reviewed',exact:true}).click();
  await review().getByRole('button',{name:'Retry saved review change',exact:true}).waitFor();
  const committed=await state(),attempt=requests.filter(r=>r.payload.action==='reply_followthrough_action').at(-1).payload;
  check(committed.profile_reply_followthrough_v1.find(r=>Number(r.reply_message_id)===seed.failed.message_id).state==='reviewed','fixture committed the review before its response was lost');
  await panel().getByRole('button',{name:'Close',exact:true}).click();await open();
  await review().getByRole('button',{name:'Retry saved review change',exact:true}).click();await review().getByText('Reply marked reviewed.',{exact:true}).waitFor();
  check(JSON.stringify(requests.filter(r=>r.payload.action==='reply_followthrough_action').at(-1).payload)===JSON.stringify(attempt),'response-loss recovery retries the identical revision, source, operation and request ID');
  check((await state()).profile_reply_followthrough_operations_v1.length===committed.profile_reply_followthrough_operations_v1.length,'recovered review creates no duplicate operation');
  for(const name of ['sent','viewed','no_consent']){
    await open(name);check(await review().getByRole('button',{name:'Mark reviewed',exact:true}).count()===1&&(await review().innerText()).includes('Choose whether you want to review'),'ordinary '+name+' reply remains privately reviewable without an automatic attention claim');
  }
  await chooseLater();await refresh();check((await review().innerText()).includes('Review reminder set for'),'a reply without notification consent supports an owner-selected internal reminder');
  await open('viewed');await reply().fill('A new owner follow-up saved while the review refresh is delayed.');
  held={started:defer(),release:defer(),finished:defer()};const reviewGate=held;mode='delay_review_reload';
  await review().getByRole('button',{name:'Mark reviewed',exact:true}).click();await reviewGate.started.promise;
  await panel().getByRole('button',{name:'Send reply to visitor',exact:true}).click();
  await panel().getByText('Your reply was saved. Notification and viewing status appear with the reply.',{exact:true}).waitFor();
  const manualReply=(await state()).profile_agent_messages.filter(row=>Number(row.conversation_id)===seed.viewed.cid&&row.sender_type==='owner').at(-1);
  check(await panel().locator('[data-message-id="'+manualReply.id+'"]').count()===1&&await panel().locator('[data-profile-reply-followthrough="'+seed.viewed.message_id+'"]').count()===0,'native manual send installs its newest reply before the older review refresh finishes');
  reviewGate.release.resolve();await reviewGate.finished.promise;await page.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve))));
  check(await panel().locator('[data-message-id="'+manualReply.id+'"]').count()===1&&await panel().locator('[data-profile-reply-followthrough="'+seed.viewed.message_id+'"]').count()===0
    &&await panel().locator('[data-profile-selected-reply]').count()===0,'late older review GET cannot replace the newest manual reply or revive obsolete follow-up controls');
  await open('uncertain');check((await review().innerText()).includes('The notification attempt has no confirmed result.'),'uncertain notification is shown distinctly from failure or sent');
  const mutationCount=(await state()).profile_reply_followthrough_operations_v1.length;
  await control('rpf_viewed','uncertain');await review().getByRole('button',{name:'Mark reviewed',exact:true}).click();
  await review().getByText('Choose whether you want to review this saved reply again.',{exact:true}).waitFor();
  check((await state()).profile_reply_followthrough_operations_v1.length===mutationCount,'changed source rejects the stale review and reloads current verified evidence');
  await open('sent');await page.evaluate(()=>window.detachedReplyReview=document.querySelector('[data-profile-reply-followthrough] button:nth-last-child(2)'));
  await control('rpf_new_visitor','sent');await refresh();
  check(await review().count()===0,'a newer visitor reply removes the obsolete follow-up controls');
  const writes=requests.filter(r=>r.method==='POST').length;await page.evaluate(()=>window.detachedReplyReview?.click());
  check(requests.filter(r=>r.method==='POST').length===writes,'a detached old control cannot mutate a superseded reply');
  await panel().getByRole('button',{name:'View latest messages',exact:true}).click();await panel().getByText('I returned with a newer visitor response.',{exact:true}).waitFor();
  check(await panel().locator('[data-profile-selected-reply]').count()===0,'native latest navigation leaves the old exact reply and shows current visitor context');
  mode='wrong_reply';await page.evaluate(target=>VP3AgentActivityHub.openProfile({tab:'conversations',publicConversationId:target.cid,replyMessageId:target.message_id}),seed.failed);
  await panel().getByText('The selected conversation could not be verified.',{exact:true}).waitFor();
  check(await review().count()===0&&await reply().count()===0,'mismatched review message identity clears the conversation instead of attaching actions to another reply');
  await reload();await open('no_consent');
  held={started:defer(),release:defer()};const gate=held;mode='delay_read';
  await page.evaluate(target=>VP3AgentActivityHub.openProfile({tab:'conversations',publicConversationId:target.cid,replyMessageId:target.message_id}),seed.uncertain);
  await gate.started.promise;
  await page.evaluate(target=>VP3AgentActivityHub.openProfile({tab:'conversations',publicConversationId:target.cid,replyMessageId:target.message_id}),seed.viewed);
  await panel().locator('[data-profile-selected-reply][data-message-id="'+seed.viewed.message_id+'"]').waitFor();gate.release.resolve();
  check(!(await panel().innerText()).includes('The saved owner answer for uncertain review.'),'a delayed earlier conversation cannot replace the newly selected reply');
  await control('revoke');await panel().getByRole('button',{name:'Refresh Profile',exact:true}).click();
  await panel().getByText('This Chat’s Profile access could not be verified.',{exact:true}).waitFor();
  check(await review().count()===0&&await reply().count()===0,'permission revocation removes previous reply facts and review actions');
  await control('restore');await reload();await open('viewed');
  await page.evaluate(()=>window.dispatchEvent(new CustomEvent('vp3:participant-task-context',{detail:{participant_id:9}})));
  check(await panel().count()===0,'participant context change clears the private reply review');
  await reload();await control('rpf_history');
  await page.goto(server.base+'/profile-agent.php?tab=inbox&conversation='+seed.failed.cid+'&reply_message_id='+seed.failed.message_id);
  await page.locator('[data-profile-selected-reply]').waitFor();
  check(await page.locator('[data-profile-selected-reply]').getAttribute('data-profile-message-id')===String(seed.failed.message_id)&&!(await page.locator('#profileAgentThread').innerText()).includes('Later portal history 130.'),'direct portal fallback highlights the exact saved answer even after more than 120 newer messages');
  await page.locator('#paReplyForm input').fill('Keep this portal draft.');
  await page.getByRole('button',{name:'View latest messages',exact:true}).click();await page.getByText('Later portal history 130.',{exact:false}).last().waitFor();
  check(await page.locator('[data-profile-selected-reply]').count()===0&&await page.locator('#paReplyForm input').inputValue()==='Keep this portal draft.','portal latest navigation preserves the owner draft and clears exact-history mode');
  await page.goto(server.base+'/profile-agent.php?tab=inbox&conversation='+seed.failed.cid+'&reply_message_id='+seed.viewed.message_id);
  await page.getByText('The selected saved reply is no longer available.',{exact:true}).waitFor();
  check(await page.locator('#profileAgentThread .profile-agent-message').count()===0&&await page.locator('#paReplyForm').count()===0,'foreign conversation/reply mismatch shows no substituted messages or reply controls');
  check(server.readWriteFailure()==='','all browser GETs preserve storage and never dispatch inference');
  check(errors.length===0,'production reply review and portal exact navigation have no browser errors: '+errors.join('; '));
  const hashes={};for(const file of ['profile-specialist-workspace-v1.js','profile-specialist-workspace-v1.css','agent-activity-hub-v1.js','profile-agent-portal.js','api/profile-agent.php','includes/profile-reply-followthrough-v1.php'])hashes[file]=createHash('sha256').update(await readFile(new URL('../'+file,import.meta.url))).digest('hex');
  await writeFile(output+'/browser-evidence.json',JSON.stringify({checks,labels,source_sha256:hashes,fixture:'real Profile workspace API with replyFollowthrough:true',failed_reply:{conversation_id:seed.failed.cid,message_id:seed.failed.message_id},errors,read_write_failure:server.readWriteFailure()},null,2)+'\n');
  console.log(`PROFILE_REPLY_FOLLOWTHROUGH_BROWSER_V1=PASS (${checks} checks)`);
}catch(error){
  if(page&&!page.isClosed())try{await page.screenshot({path:output+'/failure.png',fullPage:true,timeout:5000});}catch{}
  console.error(server.logs());throw error;
}finally{held?.release.resolve();await browser?.close();await server.close();}
