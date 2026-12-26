import assert from 'node:assert/strict';
import fs from 'node:fs';
import http from 'node:http';
import {createRequire} from 'node:module';
import {contract,callCard,copy,installFakeMedia} from './fixtures/profile-calls-pa3c.mjs';
import {mainChatVoiceMarkup} from './fixtures/profile-visitor-doorbell-pa3.mjs';
import {chatChoice} from './fixtures/profile-chat-choice-pa3d.mjs';

const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const read=file=>fs.readFileSync(new URL('../'+file,import.meta.url),'utf8');
const files={'/calls.js':read('profile-calls-pa3c.js'),'/calls.css':read('profile-calls-pa3c.css'),'/chat.js':read('chat.js'),'/voice.js':read('chat-voice.js'),'/chat.css':read('chat.css'),'/profile.css':read('profile.css'),'/profile-agent.js':read('profile-agent.js'),'/lease.js':read('voice-lease-v122.js')};
files['/call-activity.js']=read('profile-call-activity-pa3c.js');
files['/call-activity.css']=read('profile-call-activity-pa3c.css');
const namespace='a'.repeat(64),storageKey='stonefellow-profile-agent:v1:fixture-owner:'+namespace;
const assistance={agent:{name:'Fixture Profile Agent'},id:'8'.repeat(32),notice:'9'.repeat(64)};
const chatStyle='html,body{margin:0;height:100%;overflow:hidden}.chat-app{height:100dvh}.chat-sidebar{display:none}.chat-main{height:100dvh;display:flex;flex-direction:column;min-width:0}.chat-thread{overflow:auto;flex:1;min-height:0;padding:12px}.chat-thread .message{max-width:100%;box-sizing:border-box}.message-body{min-width:0;max-width:100%}#chatComposerShell{flex-shrink:0;padding:8px}#chatForm{display:flex;gap:8px}#chatInput{min-width:0;flex:1}';
const publicChoiceControls='<div data-profile-agent-disclosure class="profile-agent-disclosure">AI representative</div><div data-profile-live-choice class="profile-agent-live-choice"><label><input type="checkbox" data-profile-live-chat disabled><span>Request live text chat with <strong data-profile-owner-name>Human Owner</strong></span></label><small data-profile-live-availability role="status">Checking availability</small><button type="button" data-profile-end-live hidden>Return to Agent</button></div>';
const publicMarkup=`<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/profile.css"><link rel="stylesheet" href="/calls.css"><style>html,body{margin:0}.profile-agent-widget{position:static;width:100%;max-width:520px;margin:auto;max-height:100dvh;box-sizing:border-box}.profile-agent-thread{min-height:160px}textarea{font-size:16px}#privateFixture{display:none}</style></head><body><section id="profileAgentShell" class="profile-agent-widget"><button id="closeWidget" type="button">Close call view</button>${publicChoiceControls}<div class="profile-agent-thread" data-profile-agent-thread></div><form class="profile-agent-compose"><textarea aria-label="Message Profile Agent"></textarea><button type="submit">Send</button><div data-profile-agent-status role="status"></div></form></section><textarea id="privateFixture">PRIVATE_TEXT_NEVER_FORWARD</textarea><script>window.STONEFELLOW_PROFILE_AGENT={username:'fixture-owner',endpoint:'/api/profile-agent.php',callEndpoint:'/api/profile-calls-pa3c.php',callOwnerName:'Human Owner',conversationNamespace:'${namespace}',profileToken:'FIXTURE_PROFILE_TOKEN'};document.getElementById('closeWidget').onclick=()=>{document.getElementById('profileAgentShell').hidden=true;window.dispatchEvent(new CustomEvent('vp3:profile-agent-visibility',{detail:{open:false}}));};</script><script data-voice-capture-scope="fixture-user" src="/lease.js"></script><script src="/calls.js"></script><script src="/profile-agent.js"></script></body></html>`;
const server=http.createServer((request,response)=>{
  const path=new URL(request.url,'http://localhost').pathname;
  if(files[path]){response.writeHead(200,{'Content-Type':path.endsWith('.css')?'text/css':'text/javascript'});response.end(files[path]);return;}
  response.writeHead(200,{'Content-Type':'text/html'});
  if(path==='/visitor'){response.end(publicMarkup);return;}
  response.end(mainChatVoiceMarkup.replace('</head>','<link rel="stylesheet" href="/chat.css"><link rel="stylesheet" href="/calls.css"><link rel="stylesheet" href="/call-activity.css"><style>'+chatStyle+'</style></head>').replace('</body>',`<div id="profileCallActivityPa3c" data-api="/api/profile-call-activity-pa3c.php" data-csrf="FIXTURE_CSRF" hidden></div><script>window.STONEFELLOW_CHAT={userId:1,agentId:7,endpoint:'/api/chat-v236.php',csrf:'FIXTURE_CSRF',initialView:'chat',initialConversationId:42};window.STONEFELLOW_CHAT_VOICE_BOOT={button:document.getElementById('chatVoiceButtonLegacyDormant'),intro:null,legacyDormant:true};window.VP3_PROFILE_CALLS_PA3C={role:'owner',endpoint:'/api/profile-calls-pa3c.php',csrf:'FIXTURE_CSRF',userId:1};</script><script src="/chat.js"></script><script data-voice-capture-scope="fixture-user" src="/lease.js"></script><script src="/voice.js"></script><script src="/call-activity.js"></script><script src="/calls.js"></script></body>`));
});
await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));const base='http://127.0.0.1:'+server.address().port;
let browser,checks=0;function check(ok,label){assert.ok(ok,label);checks++;console.log('PASS '+label);}
async function fixture({role='owner',initial=callCard(role),cid=31,viewport={width:390,height:844},assistanceOffer=null}={}){
  const context=await browser.newContext({viewport}),requests=[],errors=[],holds=[],calls=new Map(initial?[[initial.call_id,copy(initial)]]:[]),chatMessages=new Map([[42,[]],[55,[]]]),publicMessages=[],clients=new Map();
  let currentCid=cid,nextMessage=700,ownerMode=Boolean(initial&&['preparing','ready','active'].includes(initial.state));
  await context.addInitScript({content:'('+installFakeMedia.toString()+')(window);HTMLMediaElement.prototype.play=function(){return Promise.resolve();};'});
  if(role==='visitor'&&cid)await context.addInitScript(({storageKey,cid})=>{if(!localStorage.getItem(storageKey))localStorage.setItem(storageKey,String(cid));},{storageKey,cid});
  const projected=(card,input={})=>({...copy(card),role,server_now_ms:Date.now(),...(role==='owner'?{chat_conversation_id:Number(input.chat_conversation_id||42),chat_agent_id:Number(input.chat_agent_id||7)}:{})});
  const profileChat=()=>chatChoice({owner_name:'Human Owner',mode:ownerMode?'auto':'agent',media_call_active:[...calls.values()].some(c=>['preparing','ready','active'].includes(c.state))});
  const state=(card,value)=>{if(['preparing','ready','active'].includes(value))ownerMode=true;return Object.assign(card,{state:value,revision:card.revision+1,can_accept:false,can_decline:false,can_cancel:false,can_end:['preparing','ready','active'].includes(value),can_join:['ready','active'].includes(value),cleanup_pending:value==='ending',dispatch_due:value==='preparing',can_return_to_agent:value==='ending'||value==='ended'});};
  await context.route('**/api/**',async route=>{
    const request=route.request(),url=new URL(request.url()),input=request.method()==='GET'?Object.fromEntries(url.searchParams):request.postDataJSON()||{};
    if(url.pathname!=='/api/profile-call-activity-pa3c.php')for(const key of ['call_id','revision','conversation_id','chat_conversation_id','chat_agent_id'])if(input[key]!==undefined)input[key]=Number(input[key]);requests.push({path:url.pathname,method:request.method(),...copy(input)});
    let result={ok:true},status=200;
    if(url.pathname==='/api/chat-v236.php'){
      if(input.action==='load')Object.assign(result,{conversation:{id:input.conversation_id},messages:copy(chatMessages.get(input.conversation_id)||[])});
      else if(input.action==='messages_after')Object.assign(result,{conversation_id:input.conversation_id,messages:copy((chatMessages.get(input.conversation_id)||[]).filter(m=>m.id>input.after_id))});
      else if(input.action==='send'){const cid=input.conversation_id||42,id=++nextMessage;chatMessages.get(cid).push({id,role:'assistant',message:'Private Chat response.',context_json:'{}'});Object.assign(result,{conversation_id:cid,user_message_id:id-1,assistant_message_id:id,answer:'Private Chat response.'});}
      else Object.assign(result,{conversations:[...chatMessages.keys()].map(id=>({id,title:'Private Chat '+id,updated_at:'2026-11-04 12:00:00'})),items:[],updates:[],tracks:[]});
    }else if(url.pathname==='/api/profile-agent.php'){
      if(input.action==='state'||input.action==='poll')Object.assign(result,{conversation:currentCid?{conversation_id:currentCid,status:ownerMode?'owner_joined':'open'}:null,agent:{greeting:''},chat:profileChat(),messages:publicMessages.filter(m=>m.id>Number(input.after_id||0))});
      else if(input.action==='message'){currentCid=currentCid||31;if(!profileChat().media_call_active&&input.chat_mode==='agent')ownerMode=false;const message={id:++nextMessage,sender_type:'visitor',message:input.message};publicMessages.push(message);Object.assign(result,{conversation_id:currentCid,visitor_message_id:message.id,client_request_id:input.client_request_id,conversation:{conversation_id:currentCid,status:ownerMode?'owner_joined':'open'},handoff:null,chat:profileChat()});}
      else throw new Error('Unexpected native widget action '+input.action);
    }else if(url.pathname==='/api/profile-calls-pa3c.php'){
      const op=input.action.replace(/^(owner|visitor)_/,'');
      if(!['state','heartbeat','delivery'].includes(op)&&! /^[a-f0-9]{32}$/.test(input.request_id||'')){result={ok:false,code:'PROFILE_CALL_INVALID'};status=422;}
      else if(op==='state')Object.assign(result,{contract,calls:role==='visitor'&&input.conversation_id===0?[]:[...calls.values()].map(c=>projected(c,input)),can_offer:calls.size===0&&(role!=='owner'||input.conversation_id>0),assistance_offer:assistanceOffer,reason:'',server_now_ms:Date.now(),conversation_id:input.conversation_id||0});
      else{
        let call=calls.get(input.call_id);
        if(op==='offer'){currentCid=input.conversation_id||31;call=callCard(role,{conversation_id:currentCid,mode:input.mode,offered_by:role,can_accept:false,can_decline:false,can_cancel:true,offer_expires_at_ms:Date.now()+60000});calls.set(call.call_id,call);}
        if(!call)throw new Error('Unexpected missing fixture call');
        if(op==='accept')state(call,'preparing');else if(op==='dispatch'&&call.state==='preparing')state(call,'ready');else if(op==='end')state(call,'ending');else if(op==='return_to_agent'){call.can_return_to_agent=false;call.revision++;ownerMode=false;}
        if(op==='join'&&clients.has(role)&&clients.get(role)!==input.client_instance_id){status=409;result={ok:false,code:'PROFILE_CALL_IN_USE'};}
        else{
          if(op==='join'){clients.set(role,input.client_instance_id);call.authority_valid_until_ms=Date.now()+30000;}else if(op==='heartbeat')call.authority_valid_until_ms=Date.now()+30000;
          Object.assign(result,{contract,call:projected(call,input),call_id:call.call_id,revision:call.revision,conversation_id:call.conversation_id,request_id:input.request_id||'',duplicate:false});
          if(op==='join')Object.assign(result,{role,client_instance_id:input.client_instance_id,join_intent_id:'b'.repeat(32),server_url:'wss://fixture.livekit.cloud',participant_token:'FIXTURE_'+role.toUpperCase()+'_TOKEN_'+'x'.repeat(40),participant_identity:role+'-41',peer_identity:(role==='owner'?'visitor':'owner')+'-41',expires_at_ms:result.call.server_now_ms+60000,microphone:true,camera:input.camera});
          if(op==='delivery'){
            const cid=input.chat_conversation_id,messages=chatMessages.get(cid)||[],saved=messages.find(m=>JSON.parse(m.context_json||'{}').profile_call?.call_id===call.call_id);let id=saved?.id;
            if(!id){id=++nextMessage;messages.push({id,role:'assistant',message:'Profile visitor call.',context_json:JSON.stringify({profile_call:{contract,call_id:call.call_id,revision:call.revision,conversation_id:call.conversation_id}})});chatMessages.set(cid,messages);}
            Object.assign(result,{delivery_id:'d'.repeat(32),chat_message_id:id,message_id:id,chat_conversation_id:cid,chat_agent_id:input.chat_agent_id});
          }
        }
      }
    }else if(url.pathname==='/api/profile-call-activity-pa3c.php'){
      assert.equal(input.call_id,assistance.id);
      Object.assign(result,{call_id:assistance.id,state:'listening',agent:assistance.agent,assistance_enabled:true,assistance_revision:1,assistance_toggle_available:true,
        research_available:true,research:[],cursor:1,has_more:false,transcript_url:'',segments:[{id:1,speaker:'Visitor',text:'Canonical call transcript.',start_ms:2000}]});
    }else Object.assign(result,{items:[],updates:[],route:'chat',tracks:[]});
    const index=holds.findIndex(h=>h.action===input.action);const send=(payload=result,httpStatus=status)=>route.fulfill({status:httpStatus,contentType:'application/json',body:JSON.stringify(payload)});
    if(index>=0){const hold=holds.splice(index,1)[0];hold.arrived({input,result,release:overrides=>send({...result,...overrides})});}else await send();
  });
  const newPage=async()=>{const page=await context.newPage();page.setDefaultTimeout(15000);page.on('pageerror',error=>errors.push(error.message));await page.goto(base+(role==='visitor'?'/visitor':'/owner'));return page;};
  const page=await newPage();
  const f={context,page,requests,calls,clients,chatMessages,errors,newPage,card:p=>(p||page).locator('.profile-call-card'),hold:action=>new Promise(arrived=>holds.push({action,arrived})),
    async refresh(p=page){if(role==='owner')await p.evaluate(()=>window.VP3ProfileCallsPa3c.refresh());else await p.evaluate(()=>window.dispatchEvent(new CustomEvent('vp3:profile-agent-visibility',{detail:{open:true}})));},
    async ready(){state(calls.get(41),'ready');await this.refresh();await this.card().locator('[data-call-action=join]').waitFor({state:'visible'});},
    async consent(camera=false,p=page){await this.card(p).locator('input[type=checkbox]').nth(0).check();if(camera)await this.card(p).locator('input[type=checkbox]').nth(1).check();},
    async join(p=page){await this.card(p).locator('[data-call-action=join]').click();},
    async close(){check(errors.length===0,'production Chat/Profile scripts have no browser errors: '+errors.join('; '));await context.close();}};
  if(initial)await f.card().waitFor();else await page.locator('[data-call-offer=audio]:enabled').waitFor();return f;
}
try{
  browser=await chromium.launch({headless:true,...(process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH?{executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH}:{})});
  {
    const f=await fixture();check(await f.page.evaluate(()=>__callMediaFixture.microphones===0&&__callMediaFixture.rooms.length===0),'restored main Chat call card does not capture or join');
    check(await f.page.evaluate(()=>STONEFELLOW_CHAT_VOICE.directOwner===true&&STONEFELLOW_CHAT_CONTINUITY!==STONEFELLOW_CHAT_CONTINUITY_V87&&typeof STONEFELLOW_CHAT_CONTINUITY.pendingVoiceSubmit==='function'&&STONEFELLOW_CHAT_VOICE.starts===0),'real Chat and voice scripts execute in production order before calls without starting capture');
    check(f.requests.filter(r=>['owner_state','owner_delivery'].includes(r.action)).every(r=>r.chat_agent_id===7&&r.chat_conversation_id===42),'production-order browser call delivery retains canonical Agent7 and private Chat42');
    const marker=f.chatMessages.get(42)[0];check(JSON.parse(marker.context_json).profile_call.conversation_id===31&&!JSON.parse(marker.context_json).profile_handoff,'call-only delivery stores a distinct actual Chat marker without inventing a visitor text turn');
    await f.card().locator('[data-call-action=accept]').click();await f.card().locator('[data-call-action=join]').waitFor({state:'visible'});
    check(await f.card().locator('[data-call-action=join]').isDisabled()&&await f.page.evaluate(()=>__callMediaFixture.microphones===0),'accepted browser call still requires explicit local microphone consent');
    check(!(await f.card().locator('input[type=checkbox]').nth(1).isChecked()),'camera starts off in the mobile consent card');
    await f.consent();await f.join();await f.page.waitForFunction(()=>__callMediaFixture.microphones===1);
    check(await f.page.evaluate(()=>__callMediaFixture.cameras===0),'video mode with unchecked camera acquires only microphone');
    await f.page.evaluate(()=>__callMediaFixture.rooms[0].addPeer('visitor-41'));
    await f.card().locator('audio').waitFor({state:'attached'});check((await f.card().innerText()).includes('speaking directly'),'actual remote human audio mounts in the main Chat call card');
    await f.page.locator('#chatInput').fill('Private question while calling');await f.page.locator('#chatForm').evaluate(form=>form.requestSubmit());await f.page.getByText('Private Chat response.',{exact:true}).waitFor();
    check(f.requests.some(r=>r.path==='/api/chat-v236.php'&&r.message==='Private question while calling')&&!f.requests.some(r=>r.path==='/api/profile-calls-pa3c.php'&&JSON.stringify(r).includes('Private question')),'regular Chat composer stays private during the human call');
    const held=f.hold('owner_end');await f.card().locator('[data-call-action=end]').click();const ending=await held;
    check(await f.page.evaluate(()=>__callMediaFixture.tracks.filter(t=>t.local).every(t=>t.stopped)),'browser End stops local tracks before the held server response');await ending.release();await f.page.waitForFunction(()=>document.querySelector('.profile-call-status')?.textContent.includes('cleanup is pending'));
    await f.card().locator('[data-call-action=return_to_agent]').click();await f.page.getByText('The Profile Agent can respond to your next message.',{exact:true}).waitFor();
    check(f.requests.some(r=>r.action==='owner_return_to_agent'&&r.conversation_id===31&&r.chat_conversation_id===42),'Return to Agent is an explicit action for the same visitor and private Chat');
    await f.page.reload();await f.card().waitFor();check(await f.card().count()===1&&await f.page.locator('[data-chat-message-id="'+marker.id+'"]').count()===1,'real main Chat saved history and current delivery restore one exact call card');
    check(await f.page.evaluate(()=>__callMediaFixture.microphones===0&&__callMediaFixture.rooms.length===0),'reloading a saved call never automatically reconnects or captures');
    check(await f.page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'call card fits the mobile viewport without horizontal overflow');
    check(await f.card().evaluate(card=>[card,...card.querySelectorAll('*')].every(el=>!['auto','scroll'].includes(getComputedStyle(el).overflowY))),'call card adds no nested scrolling region inside the main Chat canvas');await f.close();
  }
  {
    const f=await fixture({role:'visitor',initial:null,cid:0});await f.page.locator('[data-call-offer=audio]').click();await f.card().waitFor();
    const offer=f.requests.find(r=>r.action==='visitor_offer');check(offer.conversation_id===0&&offer.profile_token==='FIXTURE_PROFILE_TOKEN'&&offer.conversation_namespace===namespace&&offer.path==='/api/profile-calls-pa3c.php','real public call-only request carries the captured native token and namespace');
    check(await f.page.evaluate(key=>localStorage.getItem(key),storageKey)==='31'&&!f.requests.some(r=>r.action==='message'),'call-only response adopts canonical public CID without sending a fake message');
    await f.ready();await f.consent();await f.join();await f.page.waitForFunction(()=>__callMediaFixture.microphones===1);
    await f.page.waitForFunction(()=>document.querySelector('[data-profile-live-chat]')?.disabled&&document.querySelector('[data-profile-agent-status]')?.textContent.includes('paused for your direct call'));
    check(await f.page.locator('[data-profile-end-live]').isHidden(),'browser live-text controls cannot end the accepted direct call');
    await f.page.getByRole('textbox',{name:'Message Profile Agent'}).fill('Public product question');await f.page.locator('.profile-agent-compose').evaluate(form=>form.requestSubmit());await f.page.waitForFunction(()=>document.querySelector('[data-profile-agent-thread]')?.textContent.includes('Public product question'));
    check(f.requests.some(r=>r.action==='message'&&r.conversation_id===31&&r.chat_mode==='auto'&&!Object.hasOwn(r,'continue_live'))&&await f.page.evaluate(()=>!__callMediaFixture.tracks[0].stopped),'native visitor text stays owner-directed in the same thread during a live call');
    await f.page.locator('#closeWidget').click();check(await f.page.evaluate(()=>__callMediaFixture.tracks.every(t=>t.stopped)),'closing the actual public call view stops media immediately');
    await f.page.waitForFunction(()=>document.querySelector('[data-profile-live-chat]')?.checked===true);
    await f.page.evaluate(()=>{document.getElementById('profileAgentShell').hidden=false;window.dispatchEvent(new CustomEvent('vp3:profile-agent-visibility',{detail:{open:true}}));window.dispatchEvent(new CustomEvent('vp3:profile-agent-open'));});
    await f.page.getByRole('textbox',{name:'Message Profile Agent'}).fill('Post-call message for the owner');await f.page.locator('.profile-agent-compose').evaluate(form=>form.requestSubmit());await f.page.waitForFunction(()=>!document.querySelector('.profile-agent-compose textarea')?.disabled&&[...document.querySelectorAll('.profile-agent-message.visitor')].some(n=>Number(n.dataset.messageId)>0&&n.textContent.includes('Post-call message for the owner')));
    check(f.requests.filter(r=>r.action==='message').at(-1).chat_mode==='auto','browser Hangup preserves the owner text target until an explicit switch');
    await f.page.locator('[data-profile-live-chat]').uncheck();await f.page.getByRole('textbox',{name:'Message Profile Agent'}).fill('Explicitly switch to Agent');await f.page.locator('.profile-agent-compose').evaluate(form=>form.requestSubmit());await f.page.waitForFunction(()=>!document.querySelector('.profile-agent-compose textarea')?.disabled&&[...document.querySelectorAll('.profile-agent-message.visitor')].some(n=>Number(n.dataset.messageId)>0&&n.textContent.includes('Explicitly switch to Agent')));
    check(f.requests.filter(r=>r.action==='message').at(-1).chat_mode==='agent','browser explicit unchecked choice routes the next message to Agent');
    check(!JSON.stringify(f.requests).includes('PRIVATE_TEXT_NEVER_FORWARD'),'public call and text adapters never include private Chat content');await f.close();
  }
  {
    const f=await fixture();await f.ready();await f.consent();await f.join();await f.page.waitForFunction(()=>__callMediaFixture.microphones===1);
    const second=await f.newPage();await f.card(second).waitFor();await f.consent(false,second);await f.join(second);await second.getByText('This call is already open in another tab. Keep using that tab.',{exact:true}).waitFor();
    check(await second.evaluate(()=>__callMediaFixture.rooms.length===0)&&!f.requests.some(r=>r.action==='owner_end'),'duplicate-tab Join is rejected without media capture or End');
    check(await f.page.evaluate(()=>__callMediaFixture.tracks.every(t=>!t.stopped)),'duplicate-tab rejection leaves the legitimate first call intact');await f.close();
  }
  {
    const f=await fixture();await f.ready();await f.consent(true);await f.page.evaluate(()=>{window.__lateCamera=__callMediaFixture.hold('camera');});await f.join();await f.page.waitForFunction(()=>Boolean(__lateCamera.pending));
    await f.card().locator('[data-call-action=end]').click();await f.page.evaluate(()=>__lateCamera.pending.reject());await f.page.waitForFunction(()=>__callMediaFixture.tracks.filter(t=>t.local).every(t=>t.stopped));
    check(await f.page.evaluate(()=>__callMediaFixture.tracks.some(t=>t.kind==='video')&&__callMediaFixture.tracks.every(t=>t.stopped)),'late rejected browser camera permission after End leaves no active track');await f.close();
  }
  {
    const f=await fixture({role:'visitor',initial:null,cid:0,assistanceOffer:assistance});
    const notice=f.page.locator('[data-call-assistance-offer]');
    check(await notice.isVisible()&&(await notice.textContent()).includes('Fixture Profile Agent can listen to and transcribe this audio call'),
      'visitor sees the named Agent notice before placing the audio call');
    await f.page.locator('[data-call-offer=audio]').click();await f.card().waitFor();
    check(f.requests.filter(r=>r.path==='/api/profile-calls-pa3c.php'&&r.method==='POST').length===1&&
      f.requests.some(r=>r.action==='visitor_offer'&&r.assistance_notice===assistance.notice),
      'normal audio offer sends the displayed notice token in its one call request');
    await f.close();
  }
  {
    const f=await fixture({role:'visitor',initial:null,cid:0,assistanceOffer:assistance});
    await f.page.locator('[data-call-offer=video]').click();await f.card().waitFor();
    check(f.requests.some(r=>r.action==='visitor_offer'&&r.mode==='video'&&!Object.hasOwn(r,'assistance_notice'))&&
      await f.card().locator('[data-call-assistance-notice]').isHidden(),'video stays on the canonical two-human path');
    await f.close();
  }
  {
    const f=await fixture({role:'visitor',initial:null,cid:0,assistanceOffer:assistance});
    const held=f.hold('visitor_state');await f.refresh();const refreshed=await held;
    await refreshed.release({assistance_offer:{agent:assistance.agent,notice:'invalid'}});
    await f.page.locator('[data-call-assistance-offer]').waitFor({state:'hidden'});
    await f.page.locator('[data-call-offer=audio]').click();await f.card().waitFor();
    check(f.requests.some(r=>r.action==='visitor_offer'&&!Object.hasOwn(r,'assistance_notice')),
      'an invalid refreshed notice clears the previous token before a normal audio offer');
    await f.close();
  }
  {
    const f=await fixture({role:'visitor',initial:callCard('visitor',{mode:'audio',assistance:{agent:assistance.agent,notice:assistance.notice}})});
    check(await f.card().locator('[data-call-assistance-notice]').isVisible()&&await f.card().locator('[data-call-action=accept]').isEnabled(),
      'incoming assisted audio call shows its notice before the normal Accept action');
    await f.card().locator('[data-call-action=accept]').click();
    await f.card().locator('[data-call-action=join]').waitFor({state:'visible'});
    check(f.requests.some(r=>r.action==='visitor_accept'&&r.assistance_notice===assistance.notice)&&
      await f.card().locator('input[type=checkbox]:visible').count()===1,
      'normal Accept echoes its notice and the existing microphone control is the only audio checkbox');
    await f.close();
  }
  {
    const f=await fixture({initial:callCard('owner',{mode:'audio',assistance:{id:assistance.id,agent:assistance.agent}})});
    const activity=f.page.locator('#profileCallActivityPa3c'),drawer=f.page.locator('#vp3CallActivityDrawer');
    check(await activity.isHidden(),'offered assisted call keeps the owner activity drawer hidden');
    await f.card().locator('[data-call-action=accept]').click();
    await activity.getByRole('button').waitFor({state:'visible'});
    await activity.getByRole('button').click();
    await drawer.getByText('Canonical call transcript.').waitFor({state:'visible'});
    check(f.requests.some(r=>r.path==='/api/profile-call-activity-pa3c.php'&&r.call_id===assistance.id)&&await drawer.getByRole('switch').isVisible(),
      'canonical authorized owner call opens its own private transcript and assistance switch');
    await drawer.getByRole('button',{name:'Close call activity'}).click();
    await f.consent();await f.join();await f.page.waitForFunction(()=>__callMediaFixture.microphones===1);
    const nativeOperations=f.requests.filter(r=>/_(delivery|dispatch|accept|join|end)$/.test(r.action||'')).length;
    await f.page.evaluate(id=>{
      window.__keptCallNode=document.querySelector('.profile-call-card');window.__keptCallRoom=window.__callMediaFixture.rooms[0];
      const host=document.createElement('section');host.id='callWorkspaceFixture';host.style.cssText='position:fixed;z-index:10050;inset:20px 12px;width:auto;overflow:auto;background:white';document.body.append(host);
      const context={ownerUserId:1,chatAgentId:7,chatConversationId:42,workingAttentionBinding:'call-browser-workspace',publicConversationId:31,callId:41};
      const options={context:()=>context,read:async({context:captured,after,signal})=>{
        const response=await fetch('/api/profile-call-activity-pa3c.php?'+new URLSearchParams({call_id:id,after}),{signal});
        return {call_id:captured.callId,public_conversation_id:captured.publicConversationId,activity:await response.json()};
      },mutate:async()=>{throw new Error('No workspace action was selected');}};
      window.__mountCallWorkspace=()=>window.__callWorkspaceController=window.VP3ProfileCallActivityPa3c.mount(host,options);
      window.__mountCallWorkspace();
    },assistance.id);
    await f.page.locator('#callWorkspaceFixture').getByText('Canonical call transcript.').waitFor();
    await f.page.evaluate(()=>{window.__callWorkspaceController.dispose();window.__mountCallWorkspace();});
    await f.page.locator('#callWorkspaceFixture').getByText('Canonical call transcript.').waitFor();
    check(await f.page.evaluate(()=>document.querySelector('.profile-call-card')===window.__keptCallNode
      &&window.__callMediaFixture.rooms[0]===window.__keptCallRoom&&window.__callMediaFixture.disconnects===0
      &&window.__callMediaFixture.tracks.every(track=>!track.stopped)&&document.getElementById('chatThread').dataset.view==='chat'),
      'opening and reopening embedded call activity preserves the actual native card, media session and capture');
    check(await f.page.evaluate(()=>window.VP3ProfileCallsPa3c.focusOwnerCall({callId:41,publicConversationId:31,chatConversationId:42,chatAgentId:7},{beforeFocus(){window.__callWorkspaceController.dispose();document.getElementById('callWorkspaceFixture').remove();}})
      &&document.activeElement===window.__keptCallNode),
      'the browser focus bridge closes only the workspace and focuses the same live call card');
    check(f.requests.filter(r=>/_(delivery|dispatch|accept|join|end)$/.test(r.action||'')).length===nativeOperations,
      'workspace mounting, closing and focusing send no native call mutation or duplicate delivery');
    f.calls.set(42,callCard('owner',{call_id:42,conversation_id:32,state:'ended',can_accept:false,can_decline:false,can_cancel:false,can_end:false,can_join:false,cleanup_pending:false,dispatch_due:false}));
    await f.refresh();const oldCard=f.page.locator('.profile-call-card[data-profile-call-id="42"]');await oldCard.getByRole('button',{name:'View outcome'}).waitFor();
    const outcomeOperations=f.requests.filter(r=>/_(delivery|dispatch|accept|join|end)$/.test(r.action||'')).length;
    await f.page.evaluate(()=>{
      window.__outcomeSelections=[];window.VP3AgentActivityHub={openProfile(selection,trigger){window.__outcomeSelections.push(selection);const host=document.createElement('section');host.id='savedOutcomeWorkspace';host.textContent='Saved call outcome';host.dataset.callId=String(selection.callId);document.body.append(host);return true;}};
    });
    await oldCard.getByRole('button',{name:'View outcome'}).click();
    check(await f.page.evaluate(()=>JSON.stringify(window.__outcomeSelections[0])===JSON.stringify({tab:'calls',callView:'history',callId:42,publicConversationId:32})),
      'actual native View outcome selects the exact old call in the existing workspace');
    await f.page.evaluate(()=>document.getElementById('savedOutcomeWorkspace').remove());await oldCard.getByRole('button',{name:'View outcome'}).click();
    // The stored Chat message and its nested call card both carry this ID.
    check(await f.page.evaluate(()=>document.querySelector('.profile-call-card[data-profile-call-id="41"]')===window.__keptCallNode
      &&window.__callMediaFixture.rooms[0]===window.__keptCallRoom&&window.__callMediaFixture.disconnects===0
      &&window.__callMediaFixture.tracks.every(track=>!track.stopped)&&window.__outcomeSelections.length===2),
      'opening and reopening old saved outcomes preserves the active native card and live media');
    check(f.requests.filter(r=>/_(delivery|dispatch|accept|join|end)$/.test(r.action||'')).length===outcomeOperations,
      'the native outcome launcher creates no delivery, dispatch, acceptance, join or end');
    await f.page.evaluate(()=>document.getElementById('savedOutcomeWorkspace').remove());
    check(await f.page.evaluate(()=>{window.dispatchEvent(new Event('stonefellow:chat-context-changing'));return document.getElementById('profileCallActivityPa3c').hidden&&!document.getElementById('vp3CallActivityDrawer').open;}),
      'changing Chat context clears the drawer synchronously');
    await f.close();
  }
  {
    const f=await fixture();
    await f.ready();
    check(await f.page.evaluate(()=>VP3ProfileCallsPa3c.speechBusy()),'an accepted call protects its voice channel before local Join');
    const rejectState=route=>route.fulfill({status:503,json:{ok:false}});
    await f.page.route('**/api/profile-calls-pa3c.php?*',rejectState);
    await f.refresh();
    check(await f.page.evaluate(()=>VP3ProfileCallsPa3c.speechBusy()),'a failed state read cannot clear the call guard');
    await f.page.unroute('**/api/profile-calls-pa3c.php?*',rejectState);
    const original=f.calls.get(41);
    f.calls.clear();
    await f.refresh();
    await f.page.waitForFunction(()=>!VP3ProfileCallsPa3c.speechBusy());
    check(await f.card().count()===0&&await f.page.getByText('Review this call in Profile Activity.',{exact:true}).isVisible(),'only a complete fresh owner state retires removed controls and releases stale speech locks');
    f.calls.set(41,original);
    await f.refresh();await f.card().waitFor();
    check(await f.card().count()===1&&f.chatMessages.get(42).length===1&&!await f.card().locator('input[type=checkbox]').first().isChecked(),'the same saved message can recover its call card once without restoring consent');
    await f.page.goto('about:blank');
    Object.assign(original,{state:'ended',revision:original.revision+1,can_join:false,can_end:false});
    const reopened=await f.newPage();
    await f.card(reopened).getByRole('button',{name:'View outcome'}).waitFor();
    check(await f.card(reopened).count()===1&&f.chatMessages.get(42).length===1&&await reopened.evaluate(()=>!VP3ProfileCallsPa3c.speechBusy()&&__callMediaFixture.microphones===0),'a call that ended with Chat closed reopens as one saved outcome without capturing audio or blocking speech');
    await f.close();
  }
  {
    const f=await fixture();
    f.calls.set(42,callCard('owner',{call_id:42,conversation_id:32}));
    f.calls.set(43,callCard('owner',{call_id:43,conversation_id:33}));
    await f.page.route('**/api/profile-calls-pa3c.php',route=>{
      const data=route.request().postDataJSON();
      return data.action==='owner_delivery'&&data.call_id===42
        ?route.fulfill({status:409,json:{ok:false,code:'PROFILE_CALL_CHANGED'}}):route.fallback();
    });
    await f.refresh();
    await f.page.locator('.profile-call-card[data-profile-call-id="43"]').waitFor();
    check(await f.card().count()===2&&f.chatMessages.get(42).length===2,'one changed offer does not prevent later valid call cards from reaching the owner');
    await f.page.reload();
    await f.page.locator('.profile-call-card[data-profile-call-id="43"]').waitFor();
    check(await f.card().count()===2&&f.chatMessages.get(42).length===2,'saved owner call cards survive a reload exactly once alongside a stale offer');
    await f.close();
  }
  console.log('PROFILE_CALLS_PA3C_BROWSER=PASS ('+checks+' assertions)');
}finally{await browser?.close();await new Promise(resolve=>server.close(resolve));}
