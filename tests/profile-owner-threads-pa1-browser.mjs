import assert from 'node:assert/strict';
import fs from 'node:fs';
import http from 'node:http';
import {createRequire} from 'node:module';

const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const read=name=>fs.readFileSync(new URL('../'+name,import.meta.url),'utf8');
const files={activity:read('profile-activity-chat.js'),portal:read('profile-agent-portal.js'),knowledge:read('profile-owner-knowledge-v1.js'),followthrough:read('profile-owner-followthrough-v1.js'),replyStatus:read('profile-owner-reply-status-v1.js')};
const css={activity:read('profile-activity-chat.css'),portal:read('profile-agent-portal.css'),followthrough:read('profile-owner-followthrough-v1.css'),replyStatus:read('profile-owner-reply-status-v1.css')};
const portalMarkup=`<main class="profile-agent-app"><nav>${['inbox','visitors','radar','agent','knowledge','profile','analytics'].map(tab=>`<button data-pa-tab="${tab}">${tab}</button>`).join('')}<button id="profileAgentRefresh">Refresh</button></nav><div id="profileAgentNotice"></div><div id="profileAgentServiceStatus"></div><div id="profileAgentMetrics"></div><div id="profileAgentPortal"><section data-pa-view="inbox"><div id="profileAgentAttention"></div><div id="profileAgentConversations"></div><div id="profileAgentThread" class="profile-agent-thread"></div></section><section data-pa-view="visitors"><div id="profileAgentVisitors"></div></section><section data-pa-view="radar"><div id="profileAgentRadar"></div></section><section data-pa-view="agent"><div id="profileAgentSettings"></div></section><section data-pa-view="knowledge"><div id="profileAgentKnowledge"></div></section><section data-pa-view="profile"><div id="profileAgentProfileSettings"></div></section><section data-pa-view="analytics"><div id="profileAgentAnalytics"></div></section></div></main>`;
const server=http.createServer((req,res)=>{
  const surface=req.url.startsWith('/portal')?'portal':'activity';
  res.writeHead(200,{'Content-Type':'text/html'});
  res.end(`<!doctype html><meta charset="utf-8"><style>${css[surface]} ${css.followthrough} ${css.replyStatus} [data-pa-view]{display:none}[data-pa-view].active{display:block}.profile-agent-app{display:block}.profile-agent-portal{height:auto}.profile-agent-thread{min-height:200px} nav{padding:10px}</style><div class="chat-topbar-actions"><div id="chatProfileMenu"></div><button id="chatNotificationButton">Notifications</button></div>${surface==='portal'?portalMarkup:''}<script>window.__polls=[];window.setInterval=(fn,delay)=>{window.__polls.push({fn,delay});return window.__polls.length};window.clearInterval=()=>{};window.__tick=()=>window.__polls.filter(x=>x.delay===15000).forEach(x=>x.fn());window.STONEFELLOW_AGENT_IDENTITY_V236={profileAgentEndpoint:'/api/profile-agent.php',profileAgentUrl:'/profile-agent.php',csrf:'fixture'};window.PROFILE_AGENT_PORTAL={endpoint:'/api/profile-agent.php',csrf:'fixture'};</script><script>${files.knowledge}</script><script>${files.followthrough}</script><script>${files.replyStatus}</script><script>${files[surface]}</script>`);
});
await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));
const base=`http://127.0.0.1:${server.address().port}`;
let browser,checks=0;
const check=(value,message)=>{assert.ok(value,message);checks++;console.log('PASS '+message);};
const copy=value=>JSON.parse(JSON.stringify(value));
async function fixture(surface){
  const page=await browser.newPage({viewport:{width:1280,height:1000}}),calls=[],holds=[],errors=[],savedReplies=new Map();
  page.on('pageerror',error=>errors.push(error.message));
  const threads=new Map([101,202].map(id=>[id,{conversation:{id,visitor_label:`Visitor ${id}`,status:'open',last_message_at:'2026-10-01 12:00:00'},messages:[{id,conversation_id:id,sender_type:'visitor',message:`Private question from ${id}`}]}]));
  const profile={username:'owner',bio:'Saved bio',profile_agent_id:7,profile_agent_enabled:1,profile_agent_greeting:'Saved greeting',profile_agent_instructions:'Saved instructions',profile_agent_response_mode:'automated',profile_agent_response_revision:1,profile_agent_response_ready:true,profile_agent_response_target_ready:true,profile_agent_response_target_seconds:0,is_public:1};
  const policies={knowledge:{label:'Knowledge',description:'Explicit public material',profile_agent_allowed:false,audience_scope:'private'}};
  const state=()=>({profile:copy(profile),agents:[{id:7,display_name:'Profile helper',is_active:1}],public_agent_status:{reason:'live',agent_name:'Profile helper'},profile_url:'/owner',profile_media:{},policies:copy(policies),analytics:{},notifications:{unread:0},attention:[],activity:[],visits:[],conversations:[...threads.values()].map(t=>({...t.conversation,last_summary:t.messages.at(-1)?.message||''}))});
  await page.route('**/api/profile-agent.php*',async route=>{
    const request=route.request(),input=request.method()==='POST'?request.postDataJSON():Object.fromEntries(new URL(request.url()).searchParams);
    calls.push(input);let payload={ok:true};
    if(input.action==='owner_state')payload.state=state();
    else if(input.action==='conversation_messages')Object.assign(payload,copy(threads.get(input.conversation_id)||{}));
    else if(input.action==='owner_knowledge_preview'){
      const thread=threads.get(Number(input.conversation_id)),source=thread.messages.flatMap(row=>row.knowledge_requests||[]).find(row=>row.id===Number(input.owner_request_id));
      payload.preview={contract:'vp3.profile-knowledge.v1',conversation_id:Number(input.conversation_id),owner_request_id:Number(input.owner_request_id),visitor_message_id:source.visitor_message_id,reply_message_id:source.reply_message_id,source_revision:'a'.repeat(64),question:thread.messages.find(row=>row.id===source.visitor_message_id).message,reply:thread.messages.find(row=>row.id===source.reply_message_id).message,title:'Reviewed visitor question',content:'Question and reviewed answer',folders:[{id:5,name:'Customer questions'}],saved:null};
    }
    else if(input.action==='owner_reply'){
      assert.match(input.request_id,/^[a-f0-9]{32}$/);
      const thread=threads.get(input.conversation_id),prior=savedReplies.get(input.request_id),duplicate=!!prior;
      if(prior)assert.deepEqual(input,prior.input);
      else{
        const message={id:1000+calls.length,conversation_id:input.conversation_id,sender_type:'owner',message:input.message};
        thread.messages.push(message);thread.conversation.status='owner_joined';savedReplies.set(input.request_id,{input:copy(input),message_id:message.id});
        if(thread.conversation.response?.request){thread.conversation.response.request={...thread.conversation.response.request,status:'answered',reply_message_id:message.id,revision:thread.conversation.response.request.revision+1};const source=thread.conversation.response.request;message.knowledge_requests=[{id:source.id,conversation_id:input.conversation_id,visitor_message_id:source.visitor_message_id,reply_message_id:message.id,revision:source.revision,question_excerpt:thread.messages.find(row=>row.id===source.visitor_message_id).message}];}
        if(thread.conversation.response_followthrough)thread.conversation.response_followthrough.items=[];
      }
      Object.assign(payload,{conversation_id:input.conversation_id,request_id:input.request_id,message_id:savedReplies.get(input.request_id).message_id,duplicate,state:state(),messages:copy(thread.messages)});
    }else if(input.action==='owner_response_reminder'){
      const timing=threads.get(input.conversation_id).conversation.response_followthrough,item=timing.items.find(row=>row.request_id===input.owner_request_id);
      assert.ok(item);assert.equal(input.request_revision,item.request_revision);assert.equal(input.followthrough_revision,item.revision);assert.equal(input.chat_conversation_id,undefined);
      item.revision++;item.remind_at_ms=input.remind_at_ms;Object.assign(payload,{contract:'vp3.profile-response-followthrough.v1',duplicate:false,followthrough:copy(timing)});
    }else if(input.action==='conversation_status'){
      threads.get(input.conversation_id).conversation.status=input.status;Object.assign(payload,{conversation_id:input.conversation_id,state:state()});
    }else if(input.action==='save_profile_agent'||input.action==='save_profile'){
      if(input.profile_agent_response_mode!==undefined)assert.equal(input.profile_agent_response_revision,profile.profile_agent_response_revision,'response settings submit their displayed revision');
      for(const [key,value] of Object.entries(input))if(!['action','csrf_token'].includes(key))profile[key]=value;
      if(input.profile_agent_response_mode!==undefined)profile.profile_agent_response_revision++;payload.state=state();
    }else if(input.action==='save_profile_access'){
      policies[input.resource_type]={...policies[input.resource_type],profile_agent_allowed:!!input.profile_agent_allowed,audience_scope:input.audience_scope};payload.state=state();
    }else throw new Error('Unexpected fixture action '+input.action);
    const index=holds.findIndex(h=>h.action===input.action&&(h.id===undefined||h.id===input.conversation_id));
    if(index>=0){const hold=holds.splice(index,1)[0];hold.arrived({input,payload,release:async(overrides={},status=200)=>{
      const finished=page.waitForEvent('requestfinished',{predicate:r=>r===request});
      await route.fulfill({status,contentType:'application/json',body:JSON.stringify({...payload,...overrides})});await finished;
      await page.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>resolve())));
    },fail:async()=>{
      const failed=page.waitForEvent('requestfailed',{predicate:r=>r===request});
      await route.abort('failed');await failed;
      await page.evaluate(()=>new Promise(resolve=>requestAnimationFrame(resolve)));
    }});}
    else await route.fulfill({contentType:'application/json',body:JSON.stringify(payload)});
  });
  const selectors=surface==='activity'?{form:'[data-profile-reply]',messages:'[data-profile-thread-messages]',identity:'[data-profile-thread-identity]',notice:'[data-profile-thread-notice]',resolve:'[data-profile-resolve]'}:{form:'#paReplyForm',messages:'.profile-agent-thread-messages',identity:'[data-thread-identity]',notice:'[data-thread-notice]',resolve:'[data-thread-status="resolved"]'};
  const hold=(action,id)=>new Promise(arrived=>holds.push({action,id,arrived}));
  const open=async id=>{
    if(surface==='activity')await page.evaluate(id=>window.STONEFELLOW_PROFILE_ACTIVITY.open({tab:'conversations',conversationId:id}),id);
    else{await page.locator('[data-pa-tab="inbox"]').click();await page.locator(`[data-open-conversation="${id}"]`).click();}
  };
  const ready=async id=>page.waitForFunction(({form,id})=>Number(document.querySelector(form)?.dataset.conversationId)===id,{form:selectors.form,id});
  await page.goto(base+'/'+surface);
  if(surface==='portal')await page.locator('[data-open-conversation="101"]').waitFor();
  else{
    await page.waitForFunction(()=>typeof window.STONEFELLOW_PROFILE_ACTIVITY?.open==='function');
    check(await page.locator('.chat-topbar-actions .chat-profile-activity-button').count()===0,'legacy Profile runtime leaves the main header unchanged');
    await page.evaluate(()=>window.dispatchEvent(new CustomEvent('profile-activity:open',{detail:{tab:'conversations'}})));
    await page.locator('#profileActivityCanvas').waitFor();
    check(await page.locator('[data-profile-activity-tab="conversations"]').getAttribute('class')==='active','legacy Profile event navigation still opens Conversations');
  }
  return {page,calls,threads,profile,policies,state,selectors,hold,open,ready,input:page.locator(selectors.form+' input[name="message"]'),async close(){check(errors.length===0,surface+' has no runtime errors: '+errors.join('; '));await page.close();}};
}

try{
  browser=await chromium.launch({headless:true,...(process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH?{executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH}:{})});
  for(const surface of ['activity','portal']){
    const f=await fixture(surface),{page,selectors}=f;
    const a=f.hold('conversation_messages',101);await f.open(101);const readA=await a;
    const b=f.hold('conversation_messages',202);await f.open(202);const readB=await b;
    await readB.release();await f.ready(202);await readA.release();
    check((await page.locator(selectors.messages).innerText()).includes('Private question from 202')&&!(await page.locator(selectors.messages).innerText()).includes('Private question from 101'),surface+' reverse read completion keeps the selected visitor');
    await f.input.fill('Reply intended for visible visitor 202');const sent=f.hold('owner_reply',202);await page.locator(selectors.form+' button[type="submit"]').click();const reply=await sent;
    check(reply.input.conversation_id===202&&reply.input.message==='Reply intended for visible visitor 202',surface+' reply uses the immutable displayed conversation');
    await reply.release();await page.waitForFunction(({selector,surface})=>document.querySelector(selector)?.textContent===(surface==='portal'?'Reply saved. Notification and viewing status appear with the reply.':'Reply sent.'),{selector:selectors.notice,surface});
    check(await f.input.inputValue()==='',surface+' verified reply clears only its sent draft');

    // A later selection of the same ID must also invalidate the first read.
    const old=f.hold('conversation_messages',101);await f.open(101);const oldA=await old;
    await f.open(202);await f.ready(202);f.threads.get(101).messages.push({id:901,conversation_id:101,sender_type:'visitor',message:'Latest visitor 101 message'});
    await f.open(101);await f.ready(101);await oldA.release();
    check((await page.locator(selectors.messages).innerText()).includes('Latest visitor 101 message'),surface+' A to B to A rejects the first A response');

    const failed=f.hold('conversation_messages',202);await f.open(202);const staleFailure=await failed;await f.open(101);await f.ready(101);await staleFailure.release({ok:false,error:'STALE visitor 202 error'},503);
    check(!(await page.locator('body').innerText()).includes('STALE visitor 202 error')&&(await page.locator(selectors.messages).innerText()).includes('Latest visitor 101 message'),surface+' stale read failure cannot replace the new thread');

    for(const action of ['owner_reply','conversation_status'])for(const failure of [false,true]){
      await f.open(101);await f.ready(101);await f.input.fill('Draft for old visitor 101');
      const pending=f.hold(action,101);
      await page.locator(action==='owner_reply'?selectors.form+' button[type="submit"]':selectors.resolve).click();const mutation=await pending;
      check(mutation.input.conversation_id===101,surface+' '+action+' captures the displayed target before awaiting');
      await f.open(202);await f.ready(202);await f.input.fill('Unsent draft for current visitor 202');
      await mutation.release(failure?{ok:false,error:'STALE mutation failure'}:{},failure?503:200);
      check(Number(await page.locator(selectors.form).getAttribute('data-conversation-id'))===202&&(await f.input.inputValue())==='Unsent draft for current visitor 202',surface+' late '+action+' '+(failure?'failure':'success')+' preserves the new thread and draft');
      check(!(await page.locator(selectors.notice).innerText()).includes(failure?'STALE':'sent'),surface+' stale mutation does not publish a result in the new thread');
    }

    await f.open(101);await f.ready(101);await f.input.fill('Draft retained until exact acknowledgment');
    const badAck=f.hold('owner_reply',101);await page.locator(selectors.form+' button[type="submit"]').click();const wrong=await badAck;
    await wrong.release({conversation_id:202});
    check((await f.input.inputValue())==='Draft retained until exact acknowledgment'&&(await page.locator(selectors.notice).innerText()).includes('could not be confirmed'),surface+' mismatched mutation acknowledgment preserves the draft and reports uncertainty');
    const recoverBadAck=f.hold('owner_reply',101);await page.locator(selectors.form+' button[type="submit"]').click();const recoveredBadAck=await recoverBadAck;
    check(JSON.stringify(recoveredBadAck.input)===JSON.stringify(wrong.input)&&recoveredBadAck.payload.duplicate,surface+' wrong acknowledgment retry retains the exact request identity');await recoveredBadAck.release();
    await f.input.fill('Saved reply whose acknowledgment is lost');
    const lostAck=f.hold('owner_reply',101);await page.locator(selectors.form+' button[type="submit"]').click();const lost=await lostAck;await lost.fail();
    await page.waitForFunction(selector=>!document.querySelector(selector)?.disabled,selectors.form+' button[type="submit"]');
    await f.open(202);await f.ready(202);await f.open(101);await f.ready(101);
    check((await f.input.inputValue())==='Saved reply whose acknowledgment is lost',surface+' network failure and thread switches preserve the uncertain draft');
    const recoverLost=f.hold('owner_reply',101);await page.locator(selectors.form+' button[type="submit"]').click();const recovered=await recoverLost;
    check(JSON.stringify(recovered.input)===JSON.stringify(lost.input)&&recovered.payload.message_id===lost.payload.message_id&&recovered.payload.duplicate,surface+' actual failed-fetch retry recovers one stored message');
    await recovered.release();
    check(f.threads.get(101).messages.filter(m=>m.sender_type==='owner'&&m.message===lost.input.message).length===1&&(await f.input.inputValue())==='',surface+' confirmed retry clears the draft with no duplicated reply');
    const writes=f.calls.filter(x=>['owner_reply','conversation_status'].includes(x.action)).length;
    await f.input.fill('A focused unsent draft');await f.input.evaluate(node=>{node.focus();node.setSelectionRange(3,9);window.__savedInput=node;});
    f.threads.get(101).conversation.status='resolved';f.threads.get(101).messages.push({id:902,conversation_id:101,sender_type:'visitor',message:'Incoming while owner types'});
    await page.evaluate(()=>window.__tick());
    await page.waitForFunction(selector=>document.querySelector(selector)?.textContent.includes('Incoming while owner types'),selectors.messages);
    check(await f.input.evaluate(node=>node===window.__savedInput&&document.activeElement===node&&node.value==='A focused unsent draft'&&node.selectionStart===3&&node.selectionEnd===9),surface+' periodic transcript refresh retains the exact input, focus, selection and draft');
    check((await page.locator(selectors.identity).innerText()).includes('resolved'),surface+' periodic thread refresh shows the current saved status');
    check(f.calls.filter(x=>['owner_reply','conversation_status'].includes(x.action)).length===writes,surface+' passive refresh does not send or mutate a thread');
    await f.open(202);await f.ready(202);check((await f.input.inputValue())==='Unsent draft for current visitor 202',surface+' each visitor retains a separate unsent draft');
    await f.open(101);await f.ready(101);check((await f.input.inputValue())==='A focused unsent draft',surface+' switching back restores only that visitor draft');

    const mismatch=f.hold('conversation_messages',202);await f.open(202);const foreign=await mismatch;await foreign.release({conversation:{id:101},messages:[{message:'WRONG thread response'}]});
    check(await page.locator(selectors.form).count()===0&&!(await page.locator('body').innerText()).includes('WRONG thread response'),surface+' mismatched read response cannot create a reply form');
    await f.close();
  }

  const f=await fixture('portal'),{page}=f;
  await page.locator('[data-pa-tab="agent"]').click();const greeting=page.locator('#paAgentForm [name="profile_agent_greeting"]');
  const responseMode=page.locator('#paAgentForm [name="profile_agent_response_mode"]');await responseMode.selectOption('user_responses');
  const responseTarget=page.locator('#paAgentForm [name="profile_agent_response_target_seconds"]');check(await responseTarget.inputValue()==='0','Profile settings initially display optional owner target off');await responseTarget.selectOption('3600');
  await greeting.fill('Unsaved greeting');await greeting.evaluate(node=>{node.focus();node.setSelectionRange(2,7);window.__savedGreeting=node;});
  for(let i=0;i<3;i++){const wait=page.waitForResponse(r=>r.url().includes('action=owner_state'));await page.evaluate(()=>window.__tick());await wait;await page.evaluate(()=>new Promise(resolve=>requestAnimationFrame(resolve)));}
  check(await greeting.evaluate(node=>node===window.__savedGreeting&&document.activeElement===node&&node.value==='Unsaved greeting'&&node.selectionStart===2&&node.selectionEnd===7),'portal refresh retains dirty focused settings nodes and cursor');
  await page.locator('[data-pa-tab="inbox"]').click();await page.evaluate(()=>window.__tick());await page.locator('[data-pa-tab="agent"]').click();
  check(await greeting.inputValue()==='Unsaved greeting','portal refresh preserves settings drafts after focus moves away');
  check(await responseMode.inputValue()==='user_responses','portal refresh preserves an unsaved response-mode choice');
  check(await responseTarget.inputValue()==='3600','portal refresh preserves an unsaved response target');
  const save=f.hold('save_profile_agent');await page.locator('#paAgentForm button[type="submit"]').click();const saving=await save;
  check(f.calls.filter(x=>x.action==='save_profile_agent').length===1,'retained settings form has exactly one submit listener after repeated refreshes');
  check(saving.input.profile_agent_response_mode==='user_responses'&&saving.input.profile_agent_response_revision===1,'response mode saves with the exact displayed configuration revision');
  check(saving.input.profile_agent_response_target_seconds===3600,'Profile target shares the exact response-settings revision');
  await greeting.fill('New edits made while saving');await responseMode.selectOption('automated');await responseTarget.selectOption('14400');await saving.release();
  check(await greeting.inputValue()==='New edits made while saving','settings save acknowledgment cannot erase newer edits');
  check(await responseMode.inputValue()==='automated','response mode edited during a save remains the current draft');
  check(await responseTarget.inputValue()==='14400','target edited during a save remains the current unsent draft');
  check(await page.locator('#paAgentForm [name="profile_agent_response_revision"]').inputValue()==='2','confirmed save advances the revision without replacing newer settings edits');
  await page.locator('[data-pa-tab="profile"]').click();const bio=page.locator('#paProfileForm [name="bio"]');await bio.fill('Unsaved public bio');
  await page.locator('[data-profile-media-form="cover"] input[type="file"]').setInputFiles({name:'cover.png',mimeType:'image/png',buffer:Buffer.from('local-fixture')});
  await page.locator('[data-pa-tab="inbox"]').click();const poll=page.waitForResponse(r=>r.url().includes('action=owner_state'));await page.evaluate(()=>window.__tick());await poll;await page.locator('[data-pa-tab="profile"]').click();
  check(await bio.inputValue()==='Unsaved public bio'&&await page.locator('[data-profile-media-form="cover"] input[type="file"]').evaluate(node=>node.files[0]?.name==='cover.png'),'portal background refresh preserves profile edits and an unsubmitted file selection');
  await page.locator('[data-pa-tab="knowledge"]').click();
  const first=f.hold('save_profile_access');await page.locator('[data-policy="knowledge"] [data-policy-allow]').check();const policySave=await first;
  const next=f.hold('save_profile_access');await page.locator('[data-policy="knowledge"] [data-policy-audience]').selectOption('public');await policySave.release();const queued=await next;
  check(queued.input.profile_agent_allowed===1&&queued.input.audience_scope==='public','knowledge policy changes made during a save are serialized with their latest explicit values');await queued.release();
  check(f.calls.filter(x=>x.action==='save_profile_access').length===2,'knowledge policy retention does not duplicate change listeners or writes');
  await f.open(101);await f.ready(101);
  fs.mkdirSync('artifacts/profile-inbox-recovery',{recursive:true});
  for(const width of [390,1280]){
    await page.setViewportSize({width,height:900});
    const controls=page.locator('.profile-agent-thread-head .profile-agent-row-actions');
    check(await controls.getByRole('button',{name:'Take over',exact:true}).count()===1&&await controls.getByRole('button',{name:'Let Agent handle',exact:true}).count()===1,'Inbox exposes explicit canonical responder controls at '+width+'px');
    check(await controls.evaluate(node=>{const parent=node.closest('.profile-agent-thread').getBoundingClientRect();return [...node.querySelectorAll('button')].filter(button=>!button.hidden).every(button=>{const box=button.getBoundingClientRect();return box.left>=parent.left&&box.right<=parent.right+1;});}),'Inbox responder controls remain within the thread at '+width+'px');
    await page.locator('.profile-agent-thread-head').screenshot({path:`artifacts/profile-inbox-recovery/controls-${width}.png`});
  }
  await f.close();
  {
    const f=await fixture('portal'),{page}=f,thread=f.threads.get(101);
    f.profile.profile_agent_response_mode='user_responses';
    thread.conversation.response={contract:'vp3.profile-response.v1',mode:'user_responses',ready:true,request:{id:51,conversation_id:101,visitor_message_id:101,status:'waiting',reason:'user_responses',receipt_message_id:201,reply_message_id:0,revision:1}};
    const timingContract='vp3.profile-response-followthrough.v1',now=Date.now();thread.conversation.response_followthrough={contract:timingContract,ready:true,truncated:false,server_now_ms:now,items:[{contract:timingContract,request_id:51,conversation_id:101,visitor_message_id:101,request_revision:1,revision:1,status:'waiting',target_seconds:3600,waiting_since_ms:now,due_at_ms:now+3600000,remind_at_ms:now+3600000,last_reminded_at_ms:null,overdue:false,reminder_due:false,reminder_fired:false,reminder_delivery_needed:false,editable:true,server_now_ms:now,question_excerpt:'Private question from 101'}]};
    thread.messages.push({id:201,conversation_id:101,sender_type:'system',message:'Submitted to Dave. Waiting for a response.'});
    await page.locator('#profileAgentRefresh').click();await page.locator('[data-open-conversation="101"] [data-response-waiting]').waitFor();
    await f.open(101);await f.ready(101);
    check((await page.locator('[data-thread-response]').innerText()).startsWith('Awaiting your response')&&await page.locator('[data-thread-status="open"]').isDisabled(),'Inbox identifies the durable owner request and disables automatic delegation in User responses');
    check(await page.locator('.profile-agent-message.system small').textContent()==='Status'&&await page.locator('[data-thread-status="owner_joined"]').isEnabled(),'submission receipt is not an Agent answer and owner takeover remains available');
    await page.locator('.profile-owner-followthrough summary').click();await page.locator('.profile-owner-followthrough input[type=datetime-local]').fill(new Date(Date.now()+7200000).toISOString().slice(0,16));await page.getByRole('button',{name:'Save reminder',exact:true}).click();await page.getByText(/Reminder saved for/).waitFor();
    check(f.calls.find(call=>call.action==='owner_response_reminder')?.owner_request_id===51&&thread.conversation.response_followthrough.items[0].target_seconds===3600,'Profile Inbox saves the exact question reminder while preserving its frozen target');
    await f.input.fill('Answer to your submitted question');await page.locator('#paReplyForm button[type="submit"]').click();
    await page.getByText('Answer to your submitted question',{exact:false}).last().waitFor();
    await page.waitForFunction(()=>document.querySelector('[data-thread-response]')?.hidden===true);
    check(thread.conversation.response.request.status==='answered'&&f.calls.filter(call=>call.action==='owner_reply').length===1,'one verified owner reply settles the displayed waiting request');
    check(await page.locator('.profile-owner-followthrough-question').count()===0,'settled Profile Inbox question removes its reminder controls');
    await page.locator('[data-profile-knowledge-open]').click();await page.locator('[data-profile-knowledge-form]').waitFor();
    check(f.calls.find(call=>call.action==='owner_knowledge_preview')?.owner_request_id==='51'&&await page.locator('[name="approve_profile_use"]').count()===0&&await page.getByRole('link',{name:'Open Knowledge Access (new tab)',exact:true}).getAttribute('href')===base+'/profile-agent.php?tab=knowledge','Inbox offers reviewed Knowledge saving for the exact answered request and links to existing Knowledge Access');
    check(await page.locator('[name="folder_id"] option').allTextContents().then(names=>names.includes('Customer questions')&&names.includes('Unfiled')),'Inbox Knowledge editor uses the owner’s existing folders');
    await page.getByRole('dialog').getByRole('button',{name:'Cancel',exact:true}).click();
    const answered=thread.messages.find(row=>row.sender_type==='owner');thread.messages.splice(1,0,{id:102,conversation_id:101,sender_type:'visitor',message:'Earlier question about delivery.'});
    answered.knowledge_requests.push({id:52,conversation_id:101,visitor_message_id:102,reply_message_id:answered.id,revision:2,question_excerpt:'Earlier question about delivery.'});
    thread.conversation.response.request={id:53,conversation_id:101,visitor_message_id:302,status:'waiting',reason:'user_responses',receipt_message_id:303,reply_message_id:0,revision:1};thread.messages.push({id:302,conversation_id:101,sender_type:'visitor',message:'A new question is waiting.'},{id:303,conversation_id:101,sender_type:'system',message:'Submitted to Dave. Waiting for a response.'});
    await page.locator('#profileAgentRefresh').click();await page.waitForFunction(()=>document.querySelector('[data-profile-knowledge-question]')?.options.length===2);
    check(await page.locator('[data-profile-knowledge-open]:visible').count()===1&&(await page.locator('[data-thread-response]').innerText()).startsWith('Awaiting your response'),'a newer waiting question retains one Knowledge action on the older answered message');
    await page.locator('[data-profile-knowledge-question]').selectOption('52');await page.locator('[data-profile-knowledge-open]:visible').click();await page.locator('[data-profile-knowledge-form]').waitFor();
    check(f.calls.filter(call=>call.action==='owner_knowledge_preview').at(-1).owner_request_id==='52'&&(await page.locator('details').textContent()).includes('Earlier question about delivery.'),'one answer covering multiple questions lets the owner review the exact earlier question selected');
    await page.getByRole('dialog').getByRole('button',{name:'Cancel',exact:true}).click();
    f.profile.profile_agent_response_ready=false;await page.locator('#profileAgentRefresh').click();
    await page.locator('[data-pa-tab="agent"]').click();
    await page.getByText('Run Database Upgrade to enable response settings.',{exact:true}).waitFor();
    check(await page.locator('[name="profile_agent_response_mode"]').isDisabled(),'unavailable response storage disables its setting and explains the upgrade');
    await f.close();
  }
  {
    const f=await fixture('portal'),{page}=f,thread=f.threads.get(101),saved=Date.now()-100000;
    const evidence=(mid,changes={})=>({contract:'vp3.profile-reply-evidence.v1',message_id:mid,conversation_id:101,available:true,saved_at_ms:saved,
      channel:'email',notification_status:'queued',queued_at_ms:saved+1000,sent_at_ms:null,failed_at_ms:null,viewed_at_ms:null,replied_at_ms:null,visitor_reply_message_id:null,...changes});
    thread.conversation.status='owner_joined';
    thread.messages.push({id:201,sender_type:'owner',message:'The committed reply, still queued.',reply_delivery:evidence(201),knowledge_requests:[{id:51,conversation_id:101,visitor_message_id:101,reply_message_id:201,revision:2,question_excerpt:'Private question from 101'}]},
      {id:202,sender_type:'owner',message:'A sent notification has no viewed evidence.',reply_delivery:evidence(202,{notification_status:'sent',sent_at_ms:saved+2000})},
      {id:203,sender_type:'owner',message:'Failed notice with a verified viewed reply.',reply_delivery:evidence(203,{notification_status:'failed',failed_at_ms:saved+2000,viewed_at_ms:saved+3000,replied_at_ms:saved+4000,visitor_reply_message_id:303})},
      {id:204,sender_type:'owner',message:'Historical answer without tracking.'},
      {id:205,sender_type:'owner',message:'Mismatched optional evidence.',reply_delivery:evidence(205,{conversation_id:202,notification_status:'sent',sent_at_ms:saved+2000})});
    await f.open(101);await f.ready(101);const status=id=>page.locator('[data-reply-evidence="'+id+'"]');
    check((await status(201).innerText()).includes('Reply saved')&&(await status(201).innerText()).includes('Notification queued'),'Inbox shows committed reply saved independently of queued notification');
    check((await status(202).innerText()).includes('Notification sent')&&(await status(202).innerText()).includes('No viewed confirmation')&&await status(202).locator('[data-state="viewed"]').count()===0,'sent notification never implies viewed in owner Inbox');
    check((await status(203).innerText()).includes('Notification failed')&&(await status(203).innerText()).includes('Viewed')&&(await status(203).innerText()).includes('Visitor replied'),'failure, exact viewing and later visitor reply remain independent evidence');
    for(const mid of [204,205])check((await status(mid).innerText()).includes('Viewing status unavailable')&&!(await status(mid).innerText()).includes('No viewed confirmation'),'missing or foreign reply evidence stays unavailable for message '+mid);
    await f.input.fill('Keep my owner reply draft');await f.input.evaluate(node=>{node.focus();node.setSelectionRange(2,5);window.__replyEvidenceInput=node;});
    await page.locator('[data-profile-knowledge-message="201"]').evaluate(node=>window.__replyKnowledgeNode=node);
    thread.messages.find(row=>row.id===201).reply_delivery=evidence(201,{notification_status:'sent',sent_at_ms:saved+2000,viewed_at_ms:saved+3000});
    await page.evaluate(()=>window.__tick());await status(201).locator('[data-state="viewed"]').waitFor();
    check(await f.input.evaluate(node=>node===window.__replyEvidenceInput&&node.value==='Keep my owner reply draft'&&document.activeElement===node&&node.selectionStart===2),'delivery-only refresh preserves the exact owner composer and draft selection');
    check(await page.locator('[data-profile-knowledge-message="201"]').evaluate(node=>node===window.__replyKnowledgeNode)&&await page.locator('[data-profile-knowledge-open]:visible').count()===1,'delivery-only refresh preserves one existing Knowledge review action');
    await page.setViewportSize({width:390,height:844});check(await status(203).evaluate(node=>node.scrollWidth<=node.clientWidth+1),'long reply evidence wraps within the mobile Inbox');
    check(!f.calls.some(call=>['owner_reply','owner_knowledge_save','conversation_status'].includes(call.action)),'viewing delivery facts never sends a reply or changes a conversation');await f.close();
  }
  console.log(`PROFILE_OWNER_THREADS_PA1_BROWSER=${checks} assertions PASS`);
}finally{
  if(browser)await browser.close();await new Promise(resolve=>server.close(resolve));
}
