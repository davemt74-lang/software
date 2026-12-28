import assert from 'node:assert/strict';
import fs from 'node:fs';
import http from 'node:http';
import {createRequire} from 'node:module';
import {copy,contract,ownerCard,chatChoice,mainChatVoiceMarkup} from './fixtures/profile-visitor-doorbell-pa3.mjs';

const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const read=name=>fs.readFileSync(new URL('../'+name,import.meta.url),'utf8');
const files = {
  '/chat.js':read('chat.js'), '/voice.js':read('chat-voice.js'), '/lease.js':read('voice-lease-v122.js'),
  '/doorbell.js':read('profile-visitor-doorbell-pa3.js'), '/chat.css':read('chat.css'), '/doorbell.css':read('profile-visitor-doorbell-pa3.css'),
  '/settings.js':read('chat-settings-v237.js'), '/settings.css':read('chat-settings-v237.css'),
  '/rail.js':read('chat-rail-controls-v132.js'), '/rail.css':read('chat-rail-controls-v132.css'), '/team.css':read('team-chat-v109.css'), '/knowledge.js':read('profile-owner-knowledge-v1.js'),
  '/followthrough.js':read('profile-owner-followthrough-v1.js'), '/followthrough.css':read('profile-owner-followthrough-v1.css'),
  '/reply-status.js':read('profile-owner-reply-status-v1.js'), '/reply-status.css':read('profile-owner-reply-status-v1.css')
};
const fixtureStyle='html,body{margin:0;height:100%;overflow:hidden}.chat-app{height:100dvh}.chat-sidebar{display:none}.chat-main{height:100dvh;display:flex;flex-direction:column;min-width:0}.chat-topbar-actions{display:flex;padding:10px;flex-shrink:0}.chat-thread{overflow:auto;flex:1;min-height:0;padding:12px}.chat-thread .message{max-width:100%;box-sizing:border-box}.message-body{min-width:0;max-width:100%}#chatComposerShell{flex-shrink:0;padding:8px}#chatForm{display:flex;gap:8px}#chatInput{min-width:0;flex:1}';
const server=http.createServer((req,res)=>{
 const path=new URL(req.url,'http://localhost').pathname;
 if(files[path]){res.writeHead(200,{'Content-Type':path.endsWith('.css')?'text/css':'text/javascript'});res.end(files[path]);return;}
 res.writeHead(200,{'Content-Type':'text/html'});
 res.end(mainChatVoiceMarkup
   .replace('</head>', ['chat','doorbell','settings','team','rail','followthrough','reply-status'].map(name => '<link rel="stylesheet" href="/'+name+'.css">').join('') + '<style>'+fixtureStyle+'</style></head>')
   .replace('</body>', `
     <script>
       window.STONEFELLOW_CHAT={userId:1,agentId:7,endpoint:'/api/chat-v236.php',csrf:'fixture',initialView:'chat',initialConversationId:42};
       window.STONEFELLOW_CHAT_SETTINGS={endpoint:'/api/chat-settings-v237.php',csrf:'fixture'};
       window.STONEFELLOW_CHAT_VOICE_BOOT={button:document.getElementById('chatVoiceButtonLegacyDormant'),intro:null,legacyDormant:true};
     </script>
     <script src="/chat.js"></script><script src="/settings.js"></script>
     <script data-voice-capture-scope="fixture-user" src="/lease.js"></script><script src="/voice.js"></script>
     <script>window.VP3_PROFILE_DOORBELL_PA3={endpoint:'/api/chat-notifications-brain-v240.php',ownerEndpoint:'/api/profile-agent.php',csrf:'fixture',userId:1};</script>
     <script src="/knowledge.js"></script><script src="/followthrough.js"></script><script src="/reply-status.js"></script><script src="/doorbell.js"></script>
     <aside id="sfOnlineRailV109" class="sf-online-rail-v109"><div class="sf-online-users-v109"></div></aside>
     <div id="sfTeamChatWindowsV109"></div><script src="/rail.js"></script></body>`));
});
await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));
const base=`http://127.0.0.1:${server.address().port}`;
let browser,checks=0;const check=(value,label)=>{assert.ok(value,label);checks++;console.log('PASS '+label);};
async function fixture(viewport={width:1200,height:1000}){
 const page=await browser.newPage({viewport}),errors=[],calls=[],holds=[];
 page.on('pageerror',error=>errors.push(error.message));page.setDefaultTimeout(12000);
 let clock=Date.now(),availability='available',nextMessage=700,blankId=99,failAvailability=false;
 const chatSettings = {presence_mode:'online',social_chat_enabled:true,sound_enabled:true,agent_voice_enabled:false};
 const profileSettings = {
   profile:{profile_agent_id:7,profile_agent_enabled:true,profile_agent_greeting:'Hello'},
   agents:[{id:7,display_name:'Profile helper'}]
 };
 const turns=new Map([[101,ownerCard(101,{server_now_ms:clock})]]),messages=new Map([[42,[]],[55,[]]]),deliveries=new Map(),tabs=new Map(),operations=new Map(),operationInputs=new Map();
 const putMessage=(cid,id,text,context={})=>{if(!messages.has(cid))messages.set(cid,[]);messages.get(cid).push({id,role:'assistant',message:text,context_json:JSON.stringify(context)});};
 await page.route('**/api/**',async route=>{
  const request=route.request(),url=new URL(request.url()),input=request.postDataJSON()||Object.fromEntries(url.searchParams),path=url.pathname;calls.push({path,...input});let payload={ok:true};
  if(path==='/api/chat-settings-v237.php'){
   if(input.action==='save_chat') for(const name of ['presence_mode','social_chat_enabled','sound_enabled']) chatSettings[name]=input[name];
   if(input.action==='save_profile_agent') Object.assign(profileSettings.profile, {
    profile_agent_id:input.profile_agent_id,profile_agent_enabled:input.profile_agent_enabled,
    profile_agent_greeting:input.profile_agent_greeting,profile_agent_instructions:input.profile_agent_instructions
   });
   Object.assign(payload,{chat:copy(chatSettings),profile_agent:copy(profileSettings),agent_voice_allowed:true});
  }else if(path==='/api/chat-v236.php'){
   if(input.action==='load')Object.assign(payload,{conversation:{id:input.conversation_id},messages:copy(messages.get(input.conversation_id)||[])});
   else if(input.action==='messages_after')Object.assign(payload,{conversation_id:input.conversation_id,messages:copy((messages.get(input.conversation_id)||[]).filter(m=>m.id>input.after_id))});
   else if(input.action==='new'){messages.set(blankId,[]);payload.conversation_id=blankId++;}
   else if(input.action==='send'){
    const id=input.conversation_id||42,userId=++nextMessage,assistantId=++nextMessage;putMessage(id,assistantId,'Private Chat response.');
    Object.assign(payload,{conversation_id:id,user_message_id:userId,assistant_message_id:assistantId,answer:'Private Chat response.'});
   }else Object.assign(payload,{conversations:[...messages.keys()].map(id=>({id,title:'Private Chat '+id,updated_at:'2026-11-03 12:00:00'})),updates:[],items:[],tracks:[]});
  }else if(input.action==='owner_knowledge_preview'){
   const turn=[...turns.values()].find(turn=>turn.conversation_id===Number(input.conversation_id)&&turn.history.some(row=>row.knowledge_requests?.some(request=>request.id===Number(input.owner_request_id)))),source=turn.history.flatMap(row=>row.knowledge_requests||[]).find(row=>row.id===Number(input.owner_request_id));
   payload.preview={contract:'vp3.profile-knowledge.v1',conversation_id:Number(input.conversation_id),owner_request_id:Number(input.owner_request_id),visitor_message_id:source.visitor_message_id,reply_message_id:source.reply_message_id,source_revision:'a'.repeat(64),question:source.question_excerpt,reply:turn.history.find(row=>row.id===source.reply_message_id).message,title:'Reviewed visitor question',content:'Question and reviewed answer',folders:[{id:5,name:'Customer questions'}],saved:null};
  }else if(input.action==='owner_response_reminder'){
   const turn=[...turns.values()].find(t=>t.conversation_id===input.conversation_id),item=turn?.response_followthrough?.items.find(row=>row.request_id===input.owner_request_id);
   assert.ok(item,'reminder identifies the exact native card question');assert.equal(input.request_revision,item.request_revision);assert.equal(input.followthrough_revision,item.revision);
   item.revision++;item.remind_at_ms=input.remind_at_ms;item.reminder_due=false;item.reminder_fired=false;item.reminder_delivery_needed=false;
   Object.assign(payload,{contract:'vp3.profile-response-followthrough.v1',duplicate:false,followthrough:copy(turn.response_followthrough)});
  }else if(input.action==='doorbell_list')Object.assign(payload,{contract,availability,reachable:true,server_now_ms:clock,turns:input.chat_conversation_id>0?[...turns.values()].filter(t=>!['replied','blocked','cancelled'].includes(t.state)||deliveries.has(t.turn_id+':'+input.chat_conversation_id)).map(t=>({...copy(t),server_now_ms:clock,chat_conversation_id:input.chat_conversation_id,chat_agent_id:input.chat_agent_id,chat_message_id:0})):[]});
  else if(input.action==='doorbell_presence'){
   if (Object.hasOwn(input, 'availability') && failAvailability) {
    failAvailability=false;
    await route.fulfill({status:503,json:{ok:false}});
    return;
   }
   const prior=tabs.get(input.tab_id),accepted=!prior||prior.presence_sequence<input.presence_sequence;
   if(accepted){tabs.set(input.tab_id,copy(input));if(input.availability)availability=input.availability;}
   Object.assign(payload,{contract,accepted,availability,reachable:availability==='available'&&[...tabs.values()].some(t=>t.visible),server_now_ms:clock});
  }else if(input.action==='doorbell_delivery'){
   const key=input.turn_id+':'+input.chat_conversation_id;let delivery=deliveries.get(key);
   if(!delivery){delivery={delivery_id:(++nextMessage).toString(16).padStart(32,'0'),chat_message_id:nextMessage};deliveries.set(key,delivery);putMessage(input.chat_conversation_id,nextMessage,'Profile visitor conversation.',{profile_handoff:{contract,turn_id:input.turn_id,revision:input.revision,conversation_id:turns.get(input.turn_id).conversation_id}});}
   for(const item of turns.get(input.turn_id).response_followthrough?.items||[])item.reminder_delivery_needed=false;
   Object.assign(payload,{contract,...delivery,message_id:delivery.chat_message_id,chat_conversation_id:input.chat_conversation_id,chat_agent_id:input.chat_agent_id,turn:{...copy(turns.get(input.turn_id)),server_now_ms:clock,chat_conversation_id:input.chat_conversation_id,chat_agent_id:input.chat_agent_id,chat_message_id:delivery.chat_message_id}});
  }else if(input.action==='doorbell_ack'){
   const turn=turns.get(input.turn_id);if(turn.state==='awaiting_delivery'){turn.state='awaiting_owner';turn.revision++;turn.acknowledged_at_ms=clock;turn.pickup_deadline_ms=clock+15000;}
   Object.assign(payload,{contract,duplicate:false,turn:{...copy(turn),server_now_ms:clock}});
  }else if(['doorbell_claim','doorbell_reply','doorbell_delegate','doorbell_resolve'].includes(input.action)){
   if(operations.has(input.request_id)){
    assert.deepEqual(input,operationInputs.get(input.request_id),'saved operation replay preserves the original request');
    payload={...copy(operations.get(input.request_id)),duplicate:true,turn:{...copy(turns.get(input.turn_id)),server_now_ms:clock}};
   }
   else{
    const turn=turns.get(input.turn_id);turn.revision++;turn.state=({doorbell_claim:'owner_claimed',doorbell_reply:'replied',doorbell_delegate:'agent_ready',doorbell_resolve:'cancelled'})[input.action];turn.responder=input.action==='doorbell_delegate'?'agent':input.action==='doorbell_resolve'?'none':'owner';
    if(input.action==='doorbell_reply')turn.history.push({id:++nextMessage,sender_type:'owner',message:input.message,created_at:'2026-11-03 12:00:01'});
    if(turn.response?.request&&['doorbell_reply','doorbell_delegate','doorbell_resolve'].includes(input.action)){turn.response.request={...turn.response.request,status:({doorbell_reply:'answered',doorbell_delegate:'delegated',doorbell_resolve:'resolved'})[input.action],reply_message_id:input.action==='doorbell_reply'?nextMessage:0,revision:turn.response.request.revision+1};if(input.action==='doorbell_reply'){const source=turn.response.request;turn.history.at(-1).knowledge_requests=[{id:source.id,conversation_id:turn.conversation_id,visitor_message_id:source.visitor_message_id,reply_message_id:nextMessage,revision:source.revision,question_excerpt:turn.visitor_message}];}}
    if(turn.chat){
     const accepted=turn.chat.live_status==='accepted';
     if(['doorbell_claim','doorbell_reply'].includes(input.action)&&turn.chat.mode==='live'){turn.chat.live_status='accepted';turn.chat.can_end_live_chat=true;turn.can_claim=false;}
     else if(input.action==='doorbell_delegate'){turn.chat.mode='agent';turn.chat.live_status=accepted?'ended':'declined';turn.chat.can_end_live_chat=false;}
     else if(input.action==='doorbell_resolve'){turn.chat.live_status='ended';turn.chat.can_end_live_chat=false;}
    }
    Object.assign(payload,{duplicate:false,turn_id:input.turn_id,conversation_id:input.conversation_id,request_id:input.request_id,turn:{...copy(turn),server_now_ms:clock}});operations.set(input.request_id,copy(payload));operationInputs.set(input.request_id,copy(input));
   }
  }else Object.assign(payload,{conversations:[],items:[],tracks:[],updates:[],route:'chat'});
  const index=holds.findIndex(h=>h.action===input.action);
  if(index>=0){const hold=holds.splice(index,1)[0];hold.arrived({input,payload,async release(overrides={},status=200){const finished=page.waitForEvent('requestfinished',{predicate:r=>r===request});await route.fulfill({status,contentType:'application/json',body:JSON.stringify({...payload,...overrides})});await finished;await page.evaluate(()=>new Promise(resolve=>requestAnimationFrame(resolve)));},async fail(){const failed=page.waitForEvent('requestfailed',{predicate:r=>r===request});await route.abort('failed');await failed;await page.evaluate(()=>new Promise(resolve=>requestAnimationFrame(resolve)));}});}
  else await route.fulfill({contentType:'application/json',body:JSON.stringify(payload)});
 });
 const f={page,errors,calls,turns,messages,deliveries,operations,tabs,get clock(){return clock;},advance(ms){clock+=ms;},hold:action=>new Promise(arrived=>holds.push({action,arrived})),card:id=>page.locator('[data-profile-doorbell-turn="'+id+'"]'),
  failNextAvailabilityWrite(){failAvailability=true;},
  refresh:()=>page.evaluate(()=>window.VP3_PROFILE_DOORBELL_PA3_RUNTIME.refresh()),
  async boot(){await page.goto(base+'/');await this.card(101).waitFor();},
  async close(){check(errors.length===0,'actual Chat and doorbell have no browser errors: '+errors.join('; '));await page.close();}};
 return f;
}
try{
 browser=await chromium.launch({headless:true,...(process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH?{executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH}:{})});
 {
  const f=await fixture({width:390,height:844});
  const turn=f.turns.get(101);
  f.messages.get(42).push({id:699,role:'assistant',message:'Profile visitor conversation.',
    context_json:JSON.stringify({profile_handoff:{contract,turn_id:101,conversation_id:turn.conversation_id,revision:turn.revision}})});
  f.deliveries.set('101:42',{delivery_id:'9'.repeat(32),chat_message_id:699});
  await f.boot();
  const saved=f.page.locator('[data-chat-message-id="699"]'),fallback=saved.locator('.message-text');
  await f.card(101).locator('.profile-doorbell-countdown').waitFor();
  check(await saved.locator('[data-profile-doorbell-turn]').count()===1&&await fallback.isHidden()&&f.messages.get(42).length===1,'a visitor post saved before Chat opened becomes one interactive card on its original message');
  await f.card(101).locator('textarea').fill('Draft for this visitor');
  f.turns.delete(101);await f.refresh();await fallback.waitFor();
  check(await f.card(101).isHidden(),'an omitted visitor has no usable reply controls');
  f.turns.set(101,turn);await f.refresh();await f.card(101).waitFor();
  check(await fallback.isHidden()&&await f.card(101).locator('textarea').inputValue()==='Draft for this visitor'&&f.messages.get(42).length===1,'restoring the same visitor hides the fallback, keeps the draft and creates no second post');
  await f.page.goto('about:blank');
  const acknowledgements=f.calls.filter(c=>c.action==='doorbell_ack').length;
  Object.assign(turn,{state:'replied',responder:'agent',revision:turn.revision+1,can_claim:false,can_delegate:false});
  await f.boot();
  check(await saved.locator('[data-profile-doorbell-turn]').count()===1&&(await f.card(101).innerText()).includes('Your Profile Agent replied.')&&await f.card(101).locator('.profile-doorbell-countdown').isHidden()&&f.calls.filter(c=>c.action==='doorbell_ack').length===acknowledgements,'a visitor handled while Chat was closed reopens with the outcome on the same post and never restarts pickup');
  await f.close();
 }
 {
  const f=await fixture({width:390,height:900}),timingContract='vp3.profile-response-followthrough.v1';
  const item={contract:timingContract,request_id:51,conversation_id:1101,visitor_message_id:2101,request_revision:1,revision:1,status:'waiting',target_seconds:3600,
   waiting_since_ms:f.clock-7200000,due_at_ms:f.clock-3600000,remind_at_ms:null,last_reminded_at_ms:f.clock,overdue:true,reminder_due:false,reminder_fired:true,reminder_delivery_needed:true,editable:true,server_now_ms:f.clock,question_excerpt:'Please ask the owner about delivery.'};
  f.turns.set(101,ownerCard(101,{state:'owner_requested',responder:'waiting',server_now_ms:f.clock,response_followthrough:{contract:timingContract,ready:true,truncated:false,server_now_ms:f.clock,items:[item]},response:{contract:'vp3.profile-response.v1',mode:'user_responses',ready:true,request:{id:51,conversation_id:1101,visitor_message_id:2101,status:'waiting',reason:'user_responses',receipt_message_id:2102,reply_message_id:0,revision:1}}}));
  await f.boot();await f.page.locator('.profile-doorbell-reminder-summary').waitFor();
  check((await f.card(101).locator('.profile-owner-followthrough-target').innerText()).includes('overdue')&&await f.page.locator('.profile-doorbell-reminder-summary button').count()===1,'real Main Chat card shows the frozen overdue target and compact reminder review action');
  await f.refresh();check(f.calls.filter(call=>call.action==='doorbell_list').at(-1).retained_turn_ids.includes(101),'native poll retains the exact mounted older reminder card for refresh');
  await f.page.locator('#chatInput').fill('Private reminder test draft');await f.card(101).locator('textarea').fill('Visitor answer draft');
  await f.card(101).locator('.profile-owner-followthrough summary').click();const input=f.card(101).locator('input[type=datetime-local]');
  await input.fill(new Date(Date.now()+3600000).toISOString().slice(0,16));await f.card(101).getByRole('button',{name:'Save reminder',exact:true}).click();await f.card(101).getByText(/Reminder saved for/).waitFor();
  const submitted=f.calls.find(call=>call.action==='owner_response_reminder');check(submitted.owner_request_id===51&&submitted.conversation_id===1101&&submitted.chat_conversation_id===42&&submitted.chat_agent_id===7,'Main Chat reminder mutation carries exact owner request, public conversation, private Chat and Agent');
  check(await f.page.locator('#chatInput').inputValue()==='Private reminder test draft'&&await f.card(101).locator('textarea').inputValue()==='Visitor answer draft'&&f.deliveries.size===1,'reminder saves preserve both drafts and the existing native delivery');
  item.reminder_fired=true;item.reminder_delivery_needed=true;item.last_reminded_at_ms=f.clock;await f.refresh();
  check(f.calls.filter(call=>call.action==='doorbell_delivery').length===2&&f.deliveries.size===1,'new reminder generation refreshes its exact existing native delivery without another Chat message');
  const denied=f.hold('doorbell_list'),refreshing=f.refresh(),blocked=await denied;await blocked.release({ok:false},403);await refreshing;
  check(await f.page.locator('.profile-doorbell-reminder-summary').isHidden()&&await f.card(101).locator('.profile-owner-followthrough-question').count()===0,'server authorization loss immediately clears reminder text and controls');await f.refresh();
  await f.page.evaluate(()=>window.dispatchEvent(new CustomEvent('stonefellow:chat-context-changing')));
  check(await f.page.locator('.profile-doorbell-reminder-summary').isHidden()&&await f.card(101).locator('.profile-owner-followthrough-question').count()===0,'context invalidation immediately clears reminder summary and question controls');await f.close();
 }
 {
  const f=await fixture({width:390,height:900}),card=ownerCard(101,{state:'owner_requested',responder:'waiting',server_now_ms:Date.now(),chat:chatChoice({mode:'agent',live_status:'none',live_text_available:false}),
    response:{contract:'vp3.profile-response.v1',mode:'user_responses',ready:true,request:{id:51,conversation_id:1101,visitor_message_id:2101,status:'waiting',reason:'user_responses',receipt_message_id:2102,reply_message_id:0,revision:1}}});
  card.history.push({id:2102,sender_type:'system',message:'Submitted to Dave. Waiting for a response.',created_at:'2026-11-03 12:00:00'});f.turns.set(101,card);
  await f.boot();
  check((await f.card(101).locator('.profile-doorbell-status').innerText()).startsWith('Awaiting your response')&&await f.card(101).locator('.profile-doorbell-countdown').isHidden(),'Main Chat shows durable owner waiting without a live pickup countdown');
  check(await f.card(101).locator('[data-doorbell-action="delegate"]').isDisabled()&&await f.card(101).locator('[data-doorbell-action="claim"]').isEnabled()&&await f.card(101).locator('[data-doorbell-action="reply"]').isEnabled()&&await f.card(101).locator('[data-doorbell-action="resolve"]').isEnabled(),'User responses retains claim, reply and resolve while disabling Agent delegation');
  await f.card(101).locator('summary').click();
  check(await f.card(101).locator('.profile-doorbell-history-system strong').innerText()==='Status','Main Chat history identifies the submission receipt separately from the Agent');
  f.advance(60000);await f.refresh();
  check(!f.calls.some(call=>call.action==='doorbell_ack')&&f.turns.get(101).state==='owner_requested','durable owner request is not acknowledged into a timed live-pickup turn');
  await f.card(101).locator('textarea').fill('Here is the requested owner answer');await f.card(101).locator('button[type="submit"]').click();
  await f.page.waitForFunction(()=>document.querySelector('[data-profile-doorbell-turn="101"] .profile-doorbell-status')?.textContent.includes('Your reply was saved'));
  check(f.turns.get(101).response.request.status==='answered'&&!(await f.card(101).locator('.profile-doorbell-status').innerText()).includes('Live text chat'),'owner reply settles the submitted request without claiming live presence');
  await f.card(101).locator('[data-profile-knowledge-open]').click();await f.page.locator('[data-profile-knowledge-form]').waitFor();
  check(f.calls.find(call=>call.action==='owner_knowledge_preview')?.owner_request_id==='51'&&await f.page.locator('[name="approve_profile_use"]').count()===0&&await f.page.getByRole('link',{name:'Open Knowledge Access (new tab)',exact:true}).getAttribute('href')===base+'/profile-agent.php?tab=knowledge','Main Chat opens the reviewed Knowledge editor and uses the existing Knowledge Access control');
  check(await f.page.getByRole('dialog').evaluate(dialog=>{const box=dialog.getBoundingClientRect();return box.left>=0&&box.right<=innerWidth&&box.bottom<=innerHeight;}),'Knowledge review editor stays inside the mobile viewport');
  await f.page.getByRole('dialog').getByRole('button',{name:'Cancel',exact:true}).click();
  const old=f.turns.get(101),answered=old.history.find(row=>row.sender_type==='owner');answered.knowledge_requests.push({id:52,conversation_id:1101,visitor_message_id:2100,reply_message_id:answered.id,revision:2,question_excerpt:'Earlier question about delivery.'});
  const next=ownerCard(102,{conversation_id:1101,visitor_message_id:3101,state:'owner_requested',responder:'waiting',server_now_ms:f.clock,chat:chatChoice({mode:'agent',live_status:'none',live_text_available:false}),history:[...copy(old.history),{id:3101,sender_type:'visitor',message:'New question still waiting',created_at:'2026-11-03 12:02:00'}],response:{contract:'vp3.profile-response.v1',mode:'user_responses',ready:true,request:{id:53,conversation_id:1101,visitor_message_id:3101,status:'waiting',reason:'user_responses',receipt_message_id:3102,reply_message_id:0,revision:1}}});
  f.turns.set(102,next);await f.refresh();await f.card(102).waitFor();await f.card(102).locator('summary').click();
  check(await f.card(102).locator('[data-profile-knowledge-open]:visible').count()===1&&await f.card(102).locator('[data-profile-knowledge-question] option').count()===2,'a newer Main Chat request retains one action on the earlier owner answer with both answered questions');
  await f.card(102).locator('[data-profile-knowledge-question]').selectOption('52');await f.card(102).locator('[data-profile-knowledge-open]:visible').click();await f.page.locator('[data-profile-knowledge-form]').waitFor();
  check(f.calls.filter(call=>call.action==='owner_knowledge_preview').at(-1).owner_request_id==='52'&&(await f.page.getByRole('dialog').locator('details').textContent()).includes('Earlier question about delivery.'),'Main Chat’s per-answer selector opens the exact earlier answered request');
  await f.page.getByRole('dialog').getByRole('button',{name:'Cancel',exact:true}).click();await f.close();
 }
 {
  const f=await fixture(),ackHold=f.hold('doorbell_ack');await f.boot();const ack=await ackHold;
  check(await f.page.evaluate(()=>STONEFELLOW_CHAT_VOICE.directOwner===true&&STONEFELLOW_CHAT_CONTINUITY!==STONEFELLOW_CHAT_CONTINUITY_V87&&typeof STONEFELLOW_CHAT_CONTINUITY.pendingVoiceSubmit==='function'&&STONEFELLOW_CHAT_VOICE.starts===0),'real Chat and voice scripts execute in production order before doorbell without capture');
  check(ack.input.chat_message_id===701&&ack.input.chat_conversation_id===42&&ack.input.chat_agent_id===7&&ack.input.turn_id===101&&ack.input.revision===1,'real mounted card ACK binds persisted Chat message and current Agent');
  check(await f.card(101).locator('.profile-doorbell-countdown').isHidden(),'a held server ACK does not invent a deadline');
  await ack.release();await f.card(101).locator('.profile-doorbell-countdown').waitFor();
  check(/1[45]s to pick up/.test(await f.card(101).innerText()),'confirmed server deadline appears in the actual canvas');
  await f.page.locator('#chatInput').fill('Private unsent text');await f.card(101).locator('textarea').fill('Visitor draft');
  await f.refresh();check(await f.page.locator('#chatInput').inputValue()==='Private unsent text'&&await f.card(101).locator('textarea').inputValue()==='Visitor draft','polling preserves private and visitor drafts separately');
  f.turns.set(202,ownerCard(202,{server_now_ms:f.clock}));await f.refresh();await f.card(202).waitFor();
  await f.card(202).locator('textarea').fill('Reply only to visitor202');const hold=f.hold('doorbell_reply');await f.card(202).locator('button[type=submit]').click();const reply=await hold;
  check(reply.input.turn_id===202&&reply.input.conversation_id===1202&&reply.input.chat_conversation_id===42&&reply.input.message==='Reply only to visitor202','real card form sends only its exact visitor draft');
  check(await f.card(202).locator('button:enabled').count()===0,'all controls on pending card are disabled');
  await f.card(202).locator('form').evaluate(form=>form.dispatchEvent(new Event('submit',{cancelable:true,bubbles:true})));
  check(f.calls.filter(c=>c.action==='doorbell_reply').length===1,'pending double submit cannot send a second reply');
  await reply.release();await f.page.waitForFunction(()=>document.querySelector('[data-profile-doorbell-turn="202"] textarea')?.value==='');
  check(await f.card(101).locator('textarea').inputValue()==='Visitor draft'&&await f.page.locator('#chatInput').inputValue()==='Private unsent text','confirmed targeted reply leaves other drafts untouched');
  check(!JSON.stringify(f.calls.filter(c=>c.path==='/api/profile-agent.php')).includes('Private unsent text'),'private composer text is absent from all owner reply requests');
  const old=f.hold('doorbell_claim');await f.card(101).locator('[data-doorbell-action=claim]').click();const claim=await old;
  await f.page.evaluate(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87.openConversation(55));await f.card(101).waitFor();await f.card(101).locator('textarea').fill('Draft in current Chat55');await claim.release();
  check(await f.page.evaluate(()=>window.STONEFELLOW_CHAT_CONTINUITY.conversationId())===55&&await f.card(101).locator('textarea').inputValue()==='Draft in current Chat55'&&!(await f.card(101).innerText()).includes('You picked up this visitor.'),'late old-context mutation cannot overwrite or navigate the current Chat');
  const before=f.calls.filter(c=>c.action==='doorbell_ack').length;await f.page.reload();await f.card(101).waitFor();
  check(await f.card(101).locator('textarea').inputValue()==='Draft in current Chat55','reload restores current visitor draft from the persisted marker');
  check(f.calls.filter(c=>c.action==='doorbell_ack').length===before,'reload does not start another pickup window');
  check(await f.page.locator('[data-profile-doorbell-turn="101"]').count()===1,'real saved-message restore and current projection create exactly one card');
  await f.page.locator('#chatInput').fill('A normal private question');await f.page.locator('#chatForm').evaluate(form=>form.requestSubmit());await f.page.getByText('Private Chat response.',{exact:true}).waitFor();
  check(f.calls.some(c=>c.path==='/api/chat-v236.php'&&c.action==='send'&&c.message==='A normal private question')&&!f.calls.some(c=>c.action==='doorbell_reply'&&c.message==='A normal private question'),'regular composer continues through the private Chat endpoint');
  await f.close();
 }
 {
  const f=await fixture();await f.boot();const card=f.card(101);await card.locator('.profile-doorbell-countdown').waitFor();
  await card.locator('textarea').fill('Committed visitor reply with lost ACK');
  const pending=f.hold('doorbell_reply');await card.locator('button[type=submit]').click();const first=await pending;await first.fail();
  await f.page.waitForFunction(()=>document.querySelector('[data-profile-doorbell-turn="101"] .profile-doorbell-notice')?.textContent.includes('could not be confirmed'));
  await f.refresh();
  check(f.turns.get(101).revision>first.input.revision&&f.turns.get(101).history.filter(m=>m.sender_type==='owner').length===1,'browser fixture retains the committed reply while its acknowledgment is lost');
  await f.page.reload();await f.card(101).waitFor();
  check(await f.card(101).locator('textarea').inputValue()===first.input.message,'reload retains the uncertain reply and its original prepared attempt');
  const pendingRetry=f.hold('doorbell_reply');await f.card(101).locator('button[type=submit]').click();const retry=await pendingRetry;
  check(JSON.stringify(retry.input)===JSON.stringify(first.input)&&retry.payload.duplicate&&f.turns.get(101).history.filter(m=>m.sender_type==='owner').length===1,'browser retry after committed-state refresh and reload reuses the original revision/request without duplicating');
  await retry.release();await f.page.waitForFunction(()=>document.querySelector('[data-profile-doorbell-turn="101"] textarea')?.value==='');
  await f.card(101).locator('textarea').fill(first.input.message);const pendingNew=f.hold('doorbell_reply');await f.card(101).locator('button[type=submit]').click();const next=await pendingNew;
  check(next.input.request_id!==first.input.request_id&&next.input.revision>first.input.revision,'a separately submitted identical browser message gets a new operation after confirmation');await next.release();await f.close();
 }
 {
  const f = await fixture();
  await f.boot();
  const gear = f.page.locator('#chatSettingsButton');
  const dialog = f.page.getByRole('dialog', {name:'Chat Settings'});
  const availability = dialog.locator('#chatSettingsVisitorAvailability #profileDoorbellAvailability');
  const online = dialog.locator('select[name="presence_mode"]');
  const oneOfEachSetting = async () => (await Promise.all([
    availability,online,dialog.locator('[name="social_chat_enabled"]'),
    dialog.locator('[name="sound_enabled"]'),dialog.locator('[name="profile_agent_id"]')
  ].map(field => field.count()))).every(count => count===1);
  const preferenceWrites = () => f.calls.filter(call => call.action==='doorbell_presence' && Object.hasOwn(call,'availability'));
  await gear.click();
  await dialog.locator('select[name="profile_agent_id"]').waitFor();
  await availability.waitFor();
  check(await f.page.locator('.chat-topbar-actions #profileDoorbellAvailability').count()===0
    && await dialog.count()===1 && await oneOfEachSetting(),
  'desktop has one Chat Settings dialog with separate presence and visitor preferences and no header dropdown');

  await availability.selectOption('away');
  const refreshedList = f.page.waitForResponse(response => response.request().postDataJSON()?.action==='doorbell_list');
  await f.refresh();
  await refreshedList;
  check(await availability.inputValue()==='away' && preferenceWrites().length===0,
    'polling preserves the staged visitor availability without writing it');
  await dialog.getByRole('button',{name:'Cancel'}).click();
  await dialog.waitFor({state:'hidden'});
  await gear.click();
  await availability.waitFor();
  check(await availability.inputValue()==='available' && preferenceWrites().length===0,
    'Cancel discards the change and reopening reads the saved value');

  await availability.selectOption('dnd');
  f.failNextAvailabilityWrite();
  await dialog.getByRole('button',{name:'Save settings'}).click();
  await dialog.locator('#chatSettingsStatus.error').waitFor();
  check(await availability.inputValue()==='dnd' && preferenceWrites().length===1,
    'a failed availability save keeps the modal and staged value available for retry');
  await online.selectOption('offline');
  await dialog.getByRole('button',{name:'Save settings'}).click();
  await dialog.waitFor({state:'hidden'});
  check(preferenceWrites().map(call => call.availability).join(',')==='dnd,dnd'
    && f.calls.some(call => call.action==='save_chat' && call.presence_mode==='offline' && !Object.hasOwn(call,'availability')),
  'Save persists Do not disturb and the separate Offline setting through their own services');

  await gear.click();
  await availability.waitFor();
  check(await availability.inputValue()==='dnd' && await online.inputValue()==='offline'
    && await f.page.locator('#chatSettingsModal').count()===1 && await oneOfEachSetting(),
  'successful save reopens with both confirmed values and no duplicate modal or control');
  check((await dialog.locator('#profileDoorbellAvailabilityStatus').innerText()).includes('Manage Main Feed alerts separately in Activity Center.'),
    'visitor availability settings explain the separate Main Feed alert controls');
  await dialog.getByRole('button',{name:'Cancel'}).click();
  await f.page.reload();
  await gear.click();
  await dialog.locator('select[name="profile_agent_id"]').waitFor();
  await availability.waitFor();
  check(await availability.inputValue()==='dnd' && await online.inputValue()==='offline',
    'both saved preferences hydrate in a fresh browser document');
  await f.close();
 }
 {
  const f=await fixture();f.turns.set(101,ownerCard(101,{server_now_ms:f.clock,chat:chatChoice()}));f.turns.set(202,ownerCard(202,{server_now_ms:f.clock,chat:chatChoice({mode:'agent',live_status:'none'})}));await f.boot();
  const card=f.card(101);await card.locator('.profile-doorbell-countdown').waitFor();await f.card(202).waitFor();
  check(await card.locator('[data-doorbell-action=claim]').innerText()==='Accept live chat'&&await card.locator('[data-doorbell-action=delegate]').innerText()==='Decline'&&(await card.innerText()).includes('requested live text chat with you'),'actual main Chat live request offers explicit Accept and Decline');
  await f.page.locator('#chatInput').fill('Private live-chat draft');await f.card(202).locator('textarea').fill('Other visitor live-chat draft');
  const hold=f.hold('doorbell_claim');await card.locator('[data-doorbell-action=claim]').click();const acceptance=await hold;
  check(acceptance.input.turn_id===101&&acceptance.input.revision===2&&acceptance.input.conversation_id===1101&&acceptance.input.chat_conversation_id===42&&acceptance.input.chat_agent_id===7,'actual live acceptance preserves exact turn, revision and conversation bindings');
  check(!(await card.innerText()).includes('Live chat accepted.')&&await card.locator('[data-doorbell-action=delegate]').innerText()==='Decline','pending browser acceptance does not announce active chat');
  await acceptance.release();await f.page.waitForFunction(()=>document.querySelector('[data-profile-doorbell-turn="101"]')?.dataset.liveStatus==='accepted');
  check((await card.innerText()).includes('Live text chat with this visitor is active.')&&await card.locator('[data-doorbell-action=delegate]').innerText()==='End live chat','confirmed direct live text status and End action appear in the real card');
  const ending=f.hold('doorbell_delegate');await card.locator('[data-doorbell-action=delegate]').click();const end=await ending;check(!(await card.innerText()).includes('Live chat ended.'),'browser End action waits for server confirmation');await end.release();
  await f.page.waitForFunction(()=>document.querySelector('[data-profile-doorbell-turn="101"]')?.dataset.liveStatus==='ended');
  check((await card.innerText()).includes('Live chat has ended.')&&await f.card(202).locator('textarea').inputValue()==='Other visitor live-chat draft'&&await f.page.locator('#chatInput').inputValue()==='Private live-chat draft','confirmed End hands back to Agent without mixing another visitor or private draft');
  f.turns.set(303,ownerCard(303,{server_now_ms:f.clock,chat:chatChoice()}));await f.refresh();const decline=f.card(303);await decline.waitFor();const declining=f.hold('doorbell_delegate');await decline.locator('[data-doorbell-action=delegate]').click();const declined=await declining;
  check(declined.input.turn_id===303&&!(await decline.innerText()).includes('Live chat declined.'),'actual Decline targets its own visitor and has no premature success');await declined.release();
  await f.page.waitForFunction(()=>document.querySelector('[data-profile-doorbell-turn="303"]')?.dataset.liveStatus==='declined');check((await decline.innerText()).includes('Live chat was declined.'),'actual declined card identifies the confirmed live outcome');await f.close();
 }
 {
  const f=await fixture();f.turns.set(101,ownerCard(101,{server_now_ms:f.clock,chat:chatChoice()}));await f.boot();await f.card(101).locator('.profile-doorbell-countdown').waitFor();await f.card(101).locator('textarea').fill('Draft retained when owner goes offline');
  const oldList=f.hold('doorbell_list'),refresh=f.refresh(),old=await oldList,nextList=f.hold('doorbell_list');f.turns.get(101).chat.live_text_available=false;
  await f.page.evaluate(()=>window.dispatchEvent(new CustomEvent('stonefellow:chat-settings-updated',{detail:{presence_mode:'offline',social_chat_enabled:false}})));
  check(await f.card(101).locator('[data-doorbell-action=claim]').isDisabled()&&(await f.card(101).innerText()).includes('Checking your updated Chat Settings'),'existing settings event immediately freezes browser live acceptance');
  await old.release();await refresh;const next=await nextList;check(await f.card(101).locator('[data-doorbell-action=claim]').isDisabled()&&(await f.card(101).innerText()).includes('Checking your updated Chat Settings'),'pre-settings response cannot re-enable browser acceptance');await next.release();
  await f.page.waitForFunction(()=>document.querySelector('[data-profile-doorbell-turn="101"] .profile-doorbell-status')?.textContent.includes('current Chat Settings or availability prevent acceptance'));
  check(await f.card(101).locator('[data-doorbell-action=claim]').isDisabled()&&await f.card(101).locator('[data-doorbell-action=reply]').isDisabled()&&await f.card(101).locator('[data-doorbell-action=delegate]').isEnabled()&&await f.card(101).locator('textarea').inputValue()==='Draft retained when owner goes offline','server refresh keeps truthful availability, decline and the retained visitor draft');
  check(f.calls.filter(c=>c.action==='doorbell_presence').every(c=>!Object.hasOwn(c,'availability')),'browser settings refresh never writes an availability preference');await f.close();
 }
 {
  const f=await fixture();f.turns.set(101,ownerCard(101,{server_now_ms:f.clock,chat:chatChoice()}));await f.boot();await f.card(101).locator('.profile-doorbell-countdown').waitFor();
  const held=f.hold('doorbell_claim');await f.card(101).locator('[data-doorbell-action=claim]').click();const acceptance=await held;await f.page.evaluate(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87.openConversation(55));await f.card(101).waitFor();await f.card(101).locator('textarea').fill('Current context draft after live request');await acceptance.release();
  check(await f.page.evaluate(()=>window.STONEFELLOW_CHAT_CONTINUITY.conversationId())===55&&await f.card(101).locator('textarea').inputValue()==='Current context draft after live request'&&!(await f.card(101).innerText()).includes('Live chat accepted.'),'stale live acceptance response cannot announce success, clear a draft or navigate the new private Chat');await f.close();
 }
 {
  const f=await fixture({width:390,height:844});f.turns.set(101,ownerCard(101,{server_now_ms:f.clock,chat:chatChoice(),visitor_label:'Visitor <img src=x onerror=alert(1)>',visitor_message:'Hello <script>window.__visitorExecuted=true</script>'}));await f.boot();
  check(await f.card(101).locator('script,img').count()===0&&await f.page.evaluate(()=>window.__visitorExecuted)!==true,'visitor markup remains literal text in the real browser');
  check(await f.page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'visitor card and availability fit the mobile viewport without horizontal scrolling');
  const gear = f.page.locator('#chatSettingsButton');
  await gear.click();
  const settings = f.page.getByRole('dialog',{name:'Chat Settings'});
  await settings.locator('#profileDoorbellAvailability').waitFor();
  check(await gear.count()===1 && await settings.count()===1,
    'mobile can open the single settings dialog and visitor availability without the desktop rail');
  await settings.getByRole('button',{name:'Cancel'}).click();
  await f.card(101).locator('textarea').scrollIntoViewIfNeeded();await f.card(101).locator('textarea').fill('Mobile visitor reply');
  const hold=f.hold('doorbell_reply');await f.card(101).locator('button[type=submit]').click();const reply=await hold;
  check(reply.input.message==='Mobile visitor reply'&&reply.input.conversation_id===1101,'mobile card reply reaches the correct visitor thread');await reply.release();
  await f.page.waitForFunction(()=>document.querySelector('[data-profile-doorbell-turn="101"]')?.dataset.liveStatus==='accepted');
  check(await f.page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1)&&await f.card(101).locator('[data-doorbell-action=delegate]').innerText()==='End live chat','accepted live text status and End control also fit the mobile viewport');
  check(await f.page.locator('#chatInput').isEnabled(),'mobile private composer remains usable after visitor reply');await f.close();
 }
 {
  const first=await fixture();await first.boot();
  const inherited=await first.page.evaluate(()=>Object.fromEntries(Object.entries(sessionStorage)));
  const second=await fixture();await second.page.addInitScript(values=>{for(const [key,value] of Object.entries(values))sessionStorage.setItem(key,value);},inherited);await second.boot();
  const firstTab=first.calls.find(c=>c.action==='doorbell_presence').tab_id,secondTab=second.calls.find(c=>c.action==='doorbell_presence').tab_id;
  check(firstTab!==secondTab,'duplicated browser storage cannot merge two documents into one presence authority');
  await first.close();await second.close();
 }
 {
  const f=await fixture({width:390,height:844}),saved=Date.now()-100000;
  const evidence={contract:'vp3.profile-reply-evidence.v1',message_id:2201,conversation_id:1101,available:true,saved_at_ms:saved,channel:'email',
   notification_status:'sent',queued_at_ms:saved+1000,sent_at_ms:saved+2000,failed_at_ms:null,viewed_at_ms:null,replied_at_ms:null,visitor_reply_message_id:null};
  const turn=ownerCard(101,{server_now_ms:f.clock,state:'owner_claimed',responder:'owner',history:[
   {id:2101,sender_type:'visitor',message:'The original question.',created_at:'2026-11-01 10:00:00'},
   {id:2201,sender_type:'owner',message:'An exact saved owner answer.',created_at:'2026-11-01 10:01:00',reply_delivery:evidence,
    knowledge_requests:[{id:51,conversation_id:1101,visitor_message_id:2101,reply_message_id:2201,revision:2,question_excerpt:'The original question.'}]}]});
  f.turns.set(101,turn);await f.boot();await f.card(101).locator('.profile-doorbell-history > summary').click();
  const status=f.card(101).locator('[data-reply-evidence="2201"]');await status.waitFor();
  check((await status.innerText()).includes('Notification sent')&&(await status.innerText()).includes('No viewed confirmation'),'native Main Chat does not present notification sending as visitor viewing');
  await f.page.locator('#chatInput').fill('Private Chat stays private');await f.card(101).locator('textarea').fill('Retain visitor reply draft');
  await f.card(101).locator('textarea').evaluate(node=>{node.focus();node.setSelectionRange(3,8);window.__deliveryDraft=node;});
  evidence.viewed_at_ms=saved+3000;evidence.replied_at_ms=saved+4000;evidence.visitor_reply_message_id=2301;
  await f.refresh();await status.locator('[data-reply-fact="visitor_reply"]').waitFor();
  check(await f.card(101).locator('textarea').evaluate(node=>node===window.__deliveryDraft&&node.value==='Retain visitor reply draft'&&document.activeElement===node&&node.selectionStart===3)&&await f.page.locator('#chatInput').inputValue()==='Private Chat stays private','evidence refresh preserves native visitor and private Chat drafts');
  check((await status.innerText()).includes('Viewed')&&(await status.innerText()).includes('Visitor replied')&&await f.card(101).locator('[data-profile-knowledge-open]:visible').count()===1,'native message gains exact viewed and visitor-replied facts without duplicating Knowledge');
  evidence.conversation_id=999;await f.refresh();await status.getByText('Viewing status unavailable',{exact:true}).waitFor();
  check(!(await status.innerText()).includes('Notification sent')&&await f.card(101).locator('p').filter({hasText:'An exact saved owner answer.'}).count()===1,'foreign optional delivery evidence is ignored while canonical native answer remains');
  check(await f.page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'native reply evidence fits the mobile chat');
  check(!f.calls.some(call=>['doorbell_reply','owner_knowledge_save','doorbell_delegate','doorbell_resolve'].includes(call.action)),'read-only status refresh performs no owner mutations');await f.close();
 }
 console.log(`PROFILE_VISITOR_DOORBELL_PA3_BROWSER=PASS (${checks} checks; actual Chat renderer, persisted history and mobile)`);
}finally{if(browser)await browser.close();await new Promise(resolve=>server.close(resolve));}
