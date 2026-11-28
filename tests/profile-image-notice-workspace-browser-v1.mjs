import assert from 'node:assert/strict';
import {mkdir} from 'node:fs/promises';
import {chromium} from 'playwright';
import {startProfileWorkspaceServer} from './fixtures/profile-specialist-workspace-server.mjs';

// Real owner session, SQL, canonical image workflow and private byte endpoints.
// Only the external image provider is the fixture's deterministic local transport.
const server=await startProfileWorkspaceServer({imageNotices:true});
let browser,page,checks=0,nextProjection=null,blockedReference=false,held=null,heldBytes=null;
const errors=[],mediaRequests=[],writes=[];
const check=(ok,label)=>{assert.ok(ok,label);checks++;console.log('PASS '+label);};
const defer=()=>{let resolve;const promise=new Promise(done=>{resolve=done;});return {promise,resolve};};
try{
  browser=await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
  page=await browser.newPage({viewport:{width:1280,height:960}});page.setDefaultTimeout(15000);
  await page.addInitScript(()=>{
    window.imagePreviewObjectURLs=new Set();const create=URL.createObjectURL.bind(URL),revoke=URL.revokeObjectURL.bind(URL);
    URL.createObjectURL=blob=>{const url=create(blob);window.imagePreviewObjectURLs.add(url);return url;};
    URL.revokeObjectURL=url=>{window.imagePreviewObjectURLs.delete(url);return revoke(url);};
  });
  page.on('pageerror',error=>errors.push(error.message));
  await page.route('**/api/profile-specialist-workspace-v1.php**',async route=>{
    const request=route.request(),payload=request.method()==='POST'?request.postDataJSON():Object.fromEntries(new URL(request.url()).searchParams);
    if(request.method()==='POST')writes.push(payload);
    // Capture the one intended response before awaiting PHP, so a later mode
    // cannot mutate an unrelated or already in-flight refresh.
    const mode=payload.action==='conversation'&&Number(payload.public_conversation_id)===server.seed.image_notice.conversation_id?nextProjection:null;
    if(mode)nextProjection=null;
    const response=await route.fetch();
    if(!response.ok()||!mode)return route.fulfill({response});
    const value=await response.json(),item=value.data.image_uses.items[0];
    if(mode==='duplicate_query')item.references[0].preview_url+='&conversation_id=4';
    if(mode==='wrong_reference')item.references[0].preview_url=item.references[0].preview_url.replace('reference_id=193001','reference_id=193002');
    if(mode==='foreign_result')item.result.preview_url='https://foreign.example/image.png';
    if(mode==='wrong_request')item.result.preview_url=item.result.preview_url.replace(item.request_id,'0'.repeat(32));
    if(mode==='legacy')Object.assign(item,{attention_id:0,notification_id:0,state_revision:0,wake_generation:0,disposition:'unavailable',delivery_needed:false});
    if(mode==='older_offer')Object.assign(value.data.messages,{has_more:true,next_before_message_id:item.visitor_message_id});
    if(mode==='omit_notice')value.data.image_uses.items=[];
    if(mode==='delay'&&held){held.started.resolve();await held.release.promise;}
    try{await route.fulfill({response,json:value});}catch(error){if(!/closed|disposed|cancel|abort/i.test(error.message))throw error;}
  });
  await page.route('**/api/profile-agent.php**',async route=>{
    const url=new URL(route.request().url());
    if(url.searchParams.get('action')==='owner_image_notice'){
      mediaRequests.push(url);
      if(blockedReference&&url.searchParams.get('reference_id')==='193001')return route.fulfill({status:404,contentType:'text/plain',body:'Unavailable'});
      if(heldBytes&&url.searchParams.get('kind')==='result'&&!heldBytes.used){
        const gate=heldBytes;gate.used=true;const response=await route.fetch();gate.started.resolve();await gate.release.promise;
        try{return await route.fulfill({response});}catch(error){if(!/closed|disposed|cancel|abort/i.test(error.message))throw error;return;}
      }
    }
    return route.continue();
  });
  const cid=server.seed.image_notice.conversation_id,request=server.seed.image_notice.request_id;
  const panel=()=>page.locator('#vp3ChatSpecialistActivity');
  const notice=()=>panel().locator(`[data-profile-image-use="${request}"]`);
  const reference=index=>notice().locator('[data-profile-image-preview="reference"]').nth(index);
  const result=()=>notice().locator('[data-profile-image-preview="result"]');
  const settled=()=>page.waitForFunction(()=>{const panel=document.querySelector('#vp3ChatSpecialistActivity');return panel&&!panel.querySelector('.vp3-profile-notice')?.textContent.includes('Loading');});
  async function control(action){const response=await page.request.post(server.base+'/fixture/control',{data:{action}});assert.equal(response.status(),200,await response.text());}
  async function state(){const response=await page.request.get(server.base+'/fixture/state');assert.equal(response.status(),200);return response.json();}
  async function open(){await page.evaluate(cid=>window.VP3AgentActivityHub.openProfile({tab:'conversations',publicConversationId:cid}),cid);await notice().waitFor();await settled();}
  async function refresh(mode=null){nextProjection=mode;await panel().getByRole('button',{name:'Refresh Profile',exact:true}).click();
    if(mode&&!['legacy','older_offer'].includes(mode))await panel().getByRole('button',{name:'Retry',exact:true}).waitFor();else await notice().waitFor();await settled();}
  async function loaded(){
    for(const frame of await notice().locator('[data-profile-image-preview]').all()){
      await frame.scrollIntoViewIfNeeded();await page.waitForFunction(element=>!element.hasAttribute('data-profile-image-loading'),await frame.elementHandle());
    }
    assert.ok(await notice().locator('img').evaluateAll(images=>images.every(image=>image.complete&&image.naturalWidth>0)),'all displayed private previews finished decoding');
  }
  async function viewportCapture(target,name){
    await target.evaluate(element=>element.scrollIntoView({block:'center',inline:'nearest',behavior:'instant'}));
    await page.screenshot({path:'artifacts/profile-image-notice-workspace/'+name+'.png'});
  }
  async function reachable(target){
    return target.evaluate(element=>{const r=element.getBoundingClientRect(),x=r.left+r.width/2,y=r.top+r.height/2;
      return x>=0&&x<innerWidth&&y>=0&&y<innerHeight&&element.contains(document.elementFromPoint(x,y));});
  }
  async function geometry(){
    check(await panel().evaluate(element=>element.scrollWidth<=element.clientWidth+1),'workspace has no horizontal overflow at '+page.viewportSize().width+'px');
    check(await notice().evaluate(element=>element.scrollWidth<=element.clientWidth+1),'creation and original references fit the conversation width');
  }
  await mkdir('artifacts/profile-image-notice-workspace',{recursive:true});
  await page.goto(server.base);await page.waitForFunction(()=>window.VP3AgentActivityHub?.openProfile&&window.VP3ProfileWorkspaceV1);
  await open();await loaded();
  check(await notice().count()===1&&await result().locator('img').count()===1&&await notice().locator('[data-profile-image-preview="reference"] img').count()===2,
    'the canonical completed result and both original references appear once inside the existing result message');
  check(await panel().locator(`[data-message-id="${server.seed.image_notice.result_message_id}"] img`).count()===3,'the legacy result preview is replaced rather than duplicated');
  check(await notice().locator('[data-profile-image-prompt]').textContent()===server.seed.image_notice.prompt
    &&await notice().locator('img[src="x"],script').count()===0&&!await page.evaluate(()=>window.imageNoticeAttack),
    'the exact visitor prompt stays literal and cannot execute markup');
  check((await notice().innerText()).includes('Profile owner: Fixture Owner')&&(await notice().innerText()).includes('Free use · $0.00'),
    'the result retains frozen owner and free-reference source credit');
  check(mediaRequests.length>=3&&mediaRequests.every(url=>url.origin===server.base&&url.searchParams.get('request_id')===request&&url.searchParams.get('conversation_id')===String(cid)),
    'all result and reference pixels use the exact owner-only request and conversation endpoint');
  const chat=await page.evaluate(()=>({cid:window.STONEFELLOW_CHAT_CONTINUITY.conversationId(),agent:window.STONEFELLOW_CHAT_CONTINUITY.agentId()}));
  check(mediaRequests.every(url=>url.searchParams.get('chat_conversation_id')===String(chat.cid)&&url.searchParams.get('chat_agent_id')===String(chat.agent)),
    'every private preview also rechecks this workspace’s exact owner Chat and Agent');
  const before=await state();await geometry();await notice().screenshot({path:'artifacts/profile-image-notice-workspace/desktop-creation.png'});
  await refresh();await refresh();await loaded();const reread=await state();
  check(await notice().count()===1&&JSON.stringify(reread.image_edits)===JSON.stringify(before.image_edits)&&reread.chat_messages.length===before.chat_messages.length,
    'repeated workspace reads neither duplicate the image nor create a second Chat notice or render');
  await refresh('legacy');await loaded();check(await result().locator('img').count()===1,'verified historical completion remains visible without new attention identifiers');
  const reply='Thank you for using these references. I can help with this creation.';
  await panel().locator('[data-profile-reply-body]').fill(reply);await panel().getByRole('button',{name:'Send reply to visitor',exact:true}).click();
  await panel().locator(`[data-sender="owner"]`).getByText(reply,{exact:true}).waitFor();await settled();
  const answered=await state();
  check(answered.profile_agent_messages.filter(row=>row.sender_type==='owner'&&row.message===reply&&Number(row.conversation_id)===cid).length===1
    &&writes.filter(row=>row.operation==='reply').length===1&&writes.find(row=>row.operation==='reply').public_conversation_id===cid,
    'the existing owner reply control sends one canonical reply to this exact visitor conversation');
  check(await notice().count()===1&&answered.image_edits.length===before.image_edits.length,'answering the visitor preserves the original creation without generating another image');
  await page.setViewportSize({width:390,height:844});await refresh();await loaded();await geometry();
  check(await panel().locator('[data-profile-reply-body]').isEnabled(),'the same visitor reply remains available at 390px');
  await viewportCapture(notice().locator('[data-profile-image-prompt]'),'mobile-creation');
  check(await reachable(notice().locator('[data-profile-image-prompt]')),'the literal creation request is visible within the real 390px viewport');
  await viewportCapture(panel().locator('[data-profile-reply]'),'mobile-reply');
  check(await reachable(panel().locator('[data-profile-reply-body]'))&&await reachable(panel().getByRole('button',{name:'Send reply to visitor',exact:true})),
    'the owner reply field and send control are reachable without a fixed header covering them');
  blockedReference=true;await refresh();
  await loaded();await reference(0).locator('[data-profile-image-unavailable]').waitFor();
  check(await reference(0).locator('a,img').count()===0&&await result().locator('img').count()===1,'a failed private thumbnail removes its clickable image while preserving the confirmed result');
  blockedReference=false;await refresh();await loaded();
  await control('image_notice_reference_same_size');await refresh();await loaded();
  await reference(0).locator('[data-profile-image-unavailable]').waitFor();
  check(await reference(0).locator('a,img').count()===0&&await reference(1).locator('img').count()===1,
    'a fresh preview rechecks same-size reference bytes instead of reusing previously decoded pixels');
  await control('image_notice_reference_restore');await refresh();await loaded();
  await control('image_notice_reference_change');await refresh();await loaded();
  await reference(0).locator('[data-profile-image-unavailable]').waitFor();
  check(await reference(0).locator('a,img').count()===0&&(await reference(0).innerText()).includes('Sunlit shapes')
    &&await reference(1).locator('img').count()===1,'changed reference bytes retain the frozen title but never substitute a different original image');
  await geometry();await viewportCapture(notice().locator('.vp3-profile-image-references'),'mobile-reference-unavailable');
  await control('image_notice_reference_restore');await refresh();await loaded();
  await control('image_notice_result_remove');await refresh();await loaded();await result().locator('[data-profile-image-unavailable]').waitFor();
  check(await result().locator('a,img').count()===0&&await notice().locator('[data-profile-image-preview="reference"] img').count()===2,
    'a missing saved result removes preview and download links without losing its verified reference attribution');
  await control('image_notice_result_restore');await refresh();await loaded();
  for(const mode of ['duplicate_query','wrong_reference','foreign_result','wrong_request']){
    const seen=mediaRequests.length;await refresh(mode);
    check(await panel().locator('[data-profile-image-use],img').count()===0&&mediaRequests.length===seen,
      'a malformed private preview is rejected before any image fetch: '+mode);
    await panel().getByRole('button',{name:'Retry',exact:true}).click();await notice().waitFor();await settled();await loaded();
  }
  await refresh('older_offer');await loaded();nextProjection='omit_notice';
  await panel().getByRole('button',{name:'Load older messages',exact:true}).click();await notice().waitFor({state:'hidden'});
  check(await panel().locator(`[data-message-id="${server.seed.image_notice.result_message_id}"] img`).count()===0
    &&await panel().locator(`[data-message-id="${server.seed.image_notice.result_message_id}"] [data-profile-image-unavailable]`).count()===1
    &&await page.evaluate(()=>window.imagePreviewObjectURLs.size)===0,
    'older-message pagination cannot merge a withdrawn image proof back into the current view');
  await refresh();await loaded();
  held={started:defer(),release:defer()};nextProjection='delay';
  await panel().getByRole('button',{name:'Refresh Profile',exact:true}).click();
  let timer;try{await Promise.race([held.started.promise,new Promise((_,reject)=>{timer=setTimeout(()=>reject(new Error('Delayed image response did not start')),15000);})]);}finally{clearTimeout(timer);}
  await page.evaluate(cid=>window.VP3AgentActivityHub.openProfile({tab:'conversations',publicConversationId:cid}),server.seed.secondary);
  await panel().getByText('Does the second product come in blue?',{exact:true}).waitFor();held.release.resolve();await settled();
  check(await panel().locator('[data-profile-image-use]').count()===0&&!(await panel().innerText()).includes(server.seed.image_notice.prompt),
    'a late image projection cannot restore previews after selecting a different visitor');
  await open();await loaded();heldBytes={started:defer(),release:defer(),used:false};await refresh();await result().scrollIntoViewIfNeeded();
  try{await Promise.race([heldBytes.started.promise,new Promise((_,reject)=>{timer=setTimeout(()=>reject(new Error('Delayed private byte read did not start')),15000);})]);}finally{clearTimeout(timer);}
  await page.evaluate(cid=>window.VP3AgentActivityHub.openProfile({tab:'conversations',publicConversationId:cid}),server.seed.secondary);
  await panel().getByText('Does the second product come in blue?',{exact:true}).waitFor();heldBytes.release.resolve();await settled();
  check(await panel().locator('[data-profile-image-use]').count()===0&&await page.evaluate(()=>window.imagePreviewObjectURLs.size)===0,
    'a late authenticated byte response cannot restore a previous visitor preview or leave retained object URLs');
  await open();await loaded();await control('revoke');
  await panel().getByRole('button',{name:'Refresh Profile',exact:true}).click();await panel().getByRole('button',{name:'Reload Chat',exact:true}).waitFor();
  check(await panel().locator('[data-profile-image-use],img').count()===0,'revoked Profile Chat authority clears all image and reference previews');
  check(await page.evaluate(()=>window.imagePreviewObjectURLs.size)===0,'revoked Profile Chat authority also releases all private image object URLs');
  check(server.readWriteFailure()==='','all preview and conversation GETs preserve storage and never dispatch inference');
  assert.deepEqual(errors,[],'no browser runtime errors');
  console.log(`PROFILE_IMAGE_NOTICE_WORKSPACE_BROWSER_V1=PASS (${checks} checks; real PHP/SQLite/media; desktop and390px)`);
}catch(error){
  if(page&&!page.isClosed())try{await page.screenshot({path:'artifacts/profile-image-notice-workspace/failure.png',fullPage:true,timeout:5000});}catch{}
  console.error(server.logs());throw error;
}finally{held?.release.resolve();heldBytes?.release.resolve();await browser?.close();await server.close();}
