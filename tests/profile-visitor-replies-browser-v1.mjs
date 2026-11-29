import assert from 'node:assert/strict';
import fs from 'node:fs';
import http from 'node:http';
import {createRequire} from 'node:module';
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const assets=new Map(['profile-agent.js','profile-visitor-replies-v1.js','profile.css','profile-visitor-replies-v1.css'].map(name=>['/'+name,fs.readFileSync(new URL('../'+name,import.meta.url),'utf8')]));
const ns='a'.repeat(64),token='b'.repeat(48),storage=`stonefellow-profile-agent:v1:fixture-owner:${ns}`;
const png=Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=','base64');
const server=http.createServer((req,res)=>{
  const url=new URL(req.url,'http://fixture.test');
  if(assets.has(url.pathname)){res.writeHead(200,{'Content-Type':url.pathname.endsWith('.css')?'text/css':'text/javascript'});res.end(assets.get(url.pathname));return;}
  const cfg={username:'fixture-owner',endpoint:'/api/profile-agent.php',conversationNamespace:ns,profileToken:token,ownerName:'Casey',agentName:'Public Guide',notificationPreferencesUrl:'/notification-settings.php',returnConversationId:Number(url.searchParams.get('profile_conversation')||0),returnReplyMessageId:Number(url.searchParams.get('profile_reply')||0)};
  res.writeHead(200,{'Content-Type':'text/html'});res.end(`<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/profile.css"><link rel="stylesheet" href="/profile-visitor-replies-v1.css"><style>body{margin:0;font-family:Arial,sans-serif}*{box-sizing:border-box}.profile-agent-widget-root{--profile-line:#ddd;--profile-soft:#f6f5f2;--profile-text:#171513;--profile-dark:#171513;--profile-muted:#555}.profile-agent-widget-head{grid-template-columns:1fr auto}.profile-agent-message{overflow-wrap:anywhere}.profile-agent-toolbar button{width:auto;padding:0 10px}</style></head><body><h1>Casey’s public profile</h1><textarea id="privateDraft">PRIVATE_OWNER_DRAFT</textarea><div class="profile-agent-widget-root"><section id="profileAgentShell" class="profile-agent-widget" hidden><header class="profile-agent-widget-head"><strong>Public Guide</strong><button type="button" data-close-profile-agent aria-label="Close Profile Agent">×</button></header><div class="profile-agent-thread" data-profile-agent-thread role="log" aria-label="Messages"></div><section class="profile-agent-panel" data-profile-chat-settings hidden><h2 tabindex="-1">Chat settings</h2><p data-profile-agent-disclosure></p></section><footer class="profile-agent-footer"><form class="profile-agent-compose"><textarea aria-label="Visitor message"></textarea><div class="profile-agent-toolbar"><button type="button" data-profile-chat-settings-toggle aria-expanded="false">Settings</button><button type="submit">Send</button></div><div data-profile-agent-status class="profile-agent-status" role="status"></div></form></footer></section><button type="button" class="profile-agent-launcher" data-open-profile-agent aria-expanded="false">Open chat</button></div><script>window.STONEFELLOW_PROFILE_AGENT=${JSON.stringify(cfg)};const shell=document.getElementById('profileAgentShell'),launcher=document.querySelector('[data-open-profile-agent]');window.setChatOpen=open=>{shell.hidden=!open;launcher.setAttribute('aria-expanded',String(open));dispatchEvent(new CustomEvent('vp3:profile-agent-visibility',{detail:{open}}));if(open)dispatchEvent(new CustomEvent('vp3:profile-agent-open'));};launcher.onclick=()=>setChatOpen(shell.hidden);document.querySelector('[data-close-profile-agent]').onclick=()=>setChatOpen(false);</script><script src="/profile-visitor-replies-v1.js"></script><script src="/profile-agent.js"></script></body></html>`);
});
await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));const base=`http://127.0.0.1:${server.address().port}`;
let browser,checks=0;const check=(value,label)=>{assert.ok(value,label);checks++;console.log('PASS '+label);};
const wait=async(fn)=>{for(let i=0;i<150;i++){if(fn())return;await new Promise(resolve=>setTimeout(resolve,25));}assert.ok(fn(),'expected browser request');};
const message=(id,type,text)=>({id,sender_type:type,message:text});
const denseMessages=()=>Array.from({length:60},(_,i)=>message(101+i,[9,29,49,58].includes(i)?'owner':'visitor',`Saved message ${101+i}. `+'Original conversation history. '.repeat(5)));
async function fixture({account=false,preference=true,messages=[message(101,'visitor','Please answer my question')],saved=31,returnId=0,returnReply=0,holdInitial=false,returnDenied=false,acceptedViews=null}={}){
  const context=await browser.newContext({viewport:{width:390,height:844}}),page=await context.newPage(),requests=[],errors=[],holds=[],operations=new Map();
  let clock=Date.now(),sessionChanged=false,initialHoldResolve;
  const initialHold=holdInitial?new Promise(resolve=>initialHoldResolve=resolve):null;
  let notification={contract:'vp3.profile-visitor-replies.v1',ready:true,conversation_id:saved||returnId||31,revision:0,status:'off',channel:null,destination_label:null,channels:{account,email:true},account_preference_enabled:preference,verification_status:null,server_now_ms:clock};
  const current=(cid=notification.conversation_id)=>({...notification,conversation_id:cid,server_now_ms:++clock});
  const snapshot=(cid,input)=>({ok:true,agent:{name:'Public Guide',greeting:''},conversation:cid?{conversation_id:cid,status:'open'}:null,messages:messages.filter(m=>m.id>Number(input.after_id||0)),handoff:null,chat:{contract:'vp3.profile-chat-choice.v1',owner_name:'Casey',mode:'agent',live_status:'none',live_text_available:false,can_end_live_chat:false},response:{contract:'vp3.profile-response.v1',ready:true,mode:'user_responses',request:cid?{id:7,conversation_id:cid,visitor_message_id:101,status:'waiting',reason:'user_responses',receipt_message_id:102,reply_message_id:0,revision:1}:null},reply_notifications:current(cid)});
  page.on('pageerror',error=>errors.push(error.message));
  await page.addInitScript(({storage,saved})=>{if(saved)localStorage.setItem(storage,String(saved));},{storage,saved});
  await page.route('**/api/profile-agent.php*',async route=>{
    const req=route.request(),input=req.method()==='GET'?Object.fromEntries(new URL(req.url()).searchParams):req.postDataJSON();requests.push({method:req.method(),...input});
    if(input.action==='attachment'){await route.fulfill({contentType:'image/png',body:png});return;}
    if(sessionChanged){await route.fulfill({status:409,json:{ok:false,code:'PROFILE_SESSION_CHANGED',error:'Your visitor session changed.'}});return;}
    const cid=Number(input.conversation_id||0);let result;
    if(['state','poll'].includes(input.action)){
      if(returnDenied&&cid===returnId){await route.fulfill({status:404,json:{ok:false,code:'CONVERSATION_NOT_FOUND',error:'Conversation unavailable.'}});return;}
      result=snapshot(cid,input);
    }else if(['reply_notifications_subscribe','reply_notifications_stop'].includes(input.action)){
      if(operations.has(input.request_id))assert.deepEqual(input,operations.get(input.request_id));
      else{
        operations.set(input.request_id,structuredClone(input));
        notification={...notification,revision:notification.revision+1,status:input.action==='reply_notifications_stop'?'stopped':input.channel==='email'?'pending_verification':'enabled',channel:input.channel??notification.channel,destination_label:input.channel==='email'?'v***@example.test':null,verification_status:input.channel==='email'?'queued':null};
      }
      result={ok:true,reply_notifications:current(cid)};
    }else if(input.action==='reply_notifications_viewed')result={ok:true,reply_views:{contract:'vp3.profile-visitor-reply-viewed.v1',conversation_id:cid,message_ids:acceptedViews===null?input.message_ids:input.message_ids.filter(id=>acceptedViews.includes(id))}};
    else throw Error('Unexpected fixture action '+input.action);
    const held=initialHoldResolve&&input.action==='state'?initialHoldResolve:holds.find(item=>item.action===input.action)?.resolve;
    if(held){if(held===initialHoldResolve)initialHoldResolve=null;else holds.splice(holds.findIndex(item=>item.resolve===held),1);held({input,result,release:async(payload=result)=>route.fulfill({json:payload}).catch(()=>{}),abort:async()=>route.abort('failed').catch(()=>{})});return;}
    await route.fulfill({json:result});
  });
  const query=returnId?`?profile_conversation=${returnId}&profile_reply=${returnReply}#profile-agent-chat`:'';
  await page.goto(base+'/fixture-owner'+query);await page.bringToFront();
  if(!holdInitial)await wait(()=>requests.some(r=>r.action==='state'));
  return {context,page,requests,errors,operations,initialHold,
    actions:action=>requests.filter(r=>r.action===action),
    hold:action=>new Promise(resolve=>holds.push({action,resolve})),
    setNotification:next=>{notification={...notification,...next,server_now_ms:++clock};},
    append:row=>messages.push(row),changeSession:()=>{sessionChanged=true;},
    async open(){await page.getByRole('button',{name:'Open chat',exact:true}).click();},
    async settings(){await page.getByRole('button',{name:'Settings',exact:true}).click();},
    async poll(){await page.evaluate(()=>dispatchEvent(new Event('online')));},
    // Headless-shell gives every Page visible/focused state. Exercise the
    // browser lifecycle signals explicitly instead of treating a second Page
    // as evidence that the first actually became hidden.
    async visibility(visible,focused=visible){await page.evaluate(({visible,focused})=>{
      Object.defineProperty(document,'visibilityState',{configurable:true,get:()=>visible?'visible':'hidden'});
      Object.defineProperty(document,'hidden',{configurable:true,get:()=>!visible});document.hasFocus=()=>focused;
      document.dispatchEvent(new Event('visibilitychange'));dispatchEvent(new Event(focused?'focus':'blur'));
    },{visible,focused});},
    async close(){check(errors.length===0,'visitor notifications produce no browser runtime errors');await context.close();}
  };
}
try{
  browser=await chromium.launch({headless:true,...(process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH?{executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH}:{})});
  {
    const f=await fixture();await f.open();await f.page.getByRole('button',{name:'Notify me when there’s a reply',exact:true}).click();
    check(f.actions('reply_notifications_subscribe').length===0,'opening a waiting chat does not subscribe the visitor');
    check(await f.page.getByRole('button',{name:'Use account notifications',exact:true}).isHidden(),'a guest is not offered account delivery');
    check((await f.page.locator('.profile-reply-notifications-email').innerText()).includes('shared with Casey')&&(await f.page.locator('.profile-reply-notifications-email').innerText()).includes('in their contacts'),'optional email consent names the owner and existing contacts use');
    check(await f.page.locator('#profileReplyNotificationEmail').getAttribute('maxlength')==='190','email length respects canonical CRM storage');
    await f.page.locator('#profileReplyNotificationEmail').fill('invalid');await f.page.getByRole('button',{name:'Send verification email',exact:true}).click();
    check(f.actions('reply_notifications_subscribe').length===0,'invalid email never reaches subscription mutation');
    await f.page.locator('#profileReplyNotificationEmail').fill('visitor@example.test');await f.page.getByRole('textbox',{name:'Visitor message'}).fill('Unsent visitor draft');
    await f.page.getByRole('button',{name:'Send verification email',exact:true}).click();await f.page.getByText(/The verification email is queued/).waitFor();
    const sent=f.actions('reply_notifications_subscribe')[0];
    check(sent.channel==='email'&&sent.email==='visitor@example.test'&&sent.share_email_with_owner===true&&sent.email_owner_answer===true&&sent.conversation_id===31&&sent.conversation_namespace===ns&&sent.profile_token===token,'email opt-in sends exact conversation authority and explicit answer/contacts consent');
    check(await f.page.locator('#profileReplyNotificationEmail').inputValue()===''&&!JSON.stringify(await f.page.evaluate(()=>({...localStorage,...sessionStorage}))).includes('visitor@example.test'),'confirmed email submission clears the field and stores no email in browser storage');
    check((await f.page.locator('.profile-reply-notifications-summary').innerText()).includes('Notifications stay off until you confirm'),'queued verification is not presented as an active subscription or delivered reply');
    f.setNotification({status:'enabled',revision:2,verification_status:'sent'});await f.page.getByRole('button',{name:'Check notification status',exact:true}).click();await f.page.getByText('Reply notifications are enabled for v***@example.test.',{exact:true}).waitFor();
    await f.page.getByRole('button',{name:'Stop reply notifications',exact:true}).click();await f.page.getByText('Reply notifications are stopped for this conversation.',{exact:true}).waitFor();
    check(f.actions('reply_notifications_stop').length===1&&f.actions('reply_notifications_stop')[0].revision===2,'Stop explicitly updates the current saved subscription revision');
    check(await f.page.getByRole('textbox',{name:'Visitor message'}).inputValue()==='Unsent visitor draft'&&await f.page.locator('#privateDraft').inputValue()==='PRIVATE_OWNER_DRAFT','notification choices preserve the visitor and private owner drafts');
    check(await f.page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'notification and email controls fit a 390px viewport');
    const scrolls=await f.page.evaluate(()=>[...document.querySelectorAll('#profileAgentShell *')].filter(node=>{const style=getComputedStyle(node);return node.getClientRects().length&&['auto','scroll'].includes(style.overflowY)&&node.scrollHeight>node.clientHeight+1;}).length);
    check(scrolls<=1,'notification settings preserve one visible scroll region');
    fs.mkdirSync('artifacts/profile-visitor-replies',{recursive:true});await f.page.screenshot({path:'artifacts/profile-visitor-replies/mobile-email-settings.png'});
    await f.page.setViewportSize({width:320,height:740});await f.page.locator('#profileReplyNotificationEmail').scrollIntoViewIfNeeded();
    check(await f.page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)&&await f.page.getByRole('button',{name:'Send verification email',exact:true}).isVisible(),'optional email consent controls remain usable at 320px');
    await f.page.screenshot({path:'artifacts/profile-visitor-replies/narrow-email-settings.png'});
    await f.page.setViewportSize({width:1280,height:900});
    check(await f.page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)&&await f.page.getByRole('button',{name:'Send verification email',exact:true}).isVisible(),'desktop notification settings preserve usable email and chat controls');
    await f.page.screenshot({path:'artifacts/profile-visitor-replies/desktop-email-settings.png'});await f.close();
  }
  {
    const f=await fixture({account:true,preference:false});await f.open();await f.settings();
    check(await f.page.getByRole('button',{name:'Use account notifications',exact:true}).isDisabled(),'disabled account notification preferences are respected');
    check((await f.page.getByRole('link',{name:'Notification preferences',exact:true}).getAttribute('href')).endsWith('/notification-settings.php'),'account choice links to existing preferences');
    check(await f.page.getByRole('button',{name:'Send verification email',exact:true}).isEnabled(),'signed-in visitors can explicitly choose verified email delivery');
    f.setNotification({account_preference_enabled:true});await f.page.getByRole('button',{name:'Check notification status',exact:true}).click();await f.page.getByRole('button',{name:'Use account notifications',exact:true}).click();
    await f.page.getByText('Reply notifications are enabled through your account.',{exact:true}).waitFor();
    const sent=f.actions('reply_notifications_subscribe')[0];check(sent.channel==='account'&&!('email' in sent)&&!('share_email_with_owner' in sent),'account subscription does not invent email sharing consent');await f.close();
  }
  {
    const f=await fixture();await f.open();await f.settings();await f.page.locator('#profileReplyNotificationEmail').fill('visitor@example.test');const waiting=f.hold('reply_notifications_subscribe');await f.page.getByRole('button',{name:'Send verification email',exact:true}).click();const first=await waiting;await first.abort();
    await f.page.getByText(/Retry keeps the same request/).waitFor();await f.page.getByRole('button',{name:'Check notification status',exact:true}).click();await f.page.getByRole('button',{name:'Retry verification request',exact:true}).click();
    await f.page.getByText('Confirm your email before reply notifications begin.',{exact:true}).waitFor();const attempts=f.actions('reply_notifications_subscribe');
    check(attempts.length===2&&JSON.stringify(attempts[0])===JSON.stringify(attempts[1])&&f.operations.size===1,'a lost acknowledgment retries the identical subscription despite a newer poll');await f.close();
  }
  {
    const f=await fixture();await f.open();await f.settings();await f.page.locator('#profileReplyNotificationEmail').fill('visitor@example.test');const waiting=f.hold('reply_notifications_subscribe');await f.page.getByRole('button',{name:'Send verification email',exact:true}).click();const first=await waiting;
    f.setNotification({status:'stopped',revision:3});await f.poll();await f.page.getByText('Reply notifications are stopped for this conversation.',{exact:true}).waitFor();await first.release();
    await f.page.getByText('Showing the newer notification settings.',{exact:true}).waitFor();check((await f.page.locator('.profile-reply-notifications-summary').innerText()).includes('stopped'),'a delayed subscription response cannot replace newer Stop state');await f.close();
  }
  {
    const f=await fixture();await f.open();await f.settings();await f.page.locator('#profileReplyNotificationEmail').fill('visitor@example.test');const waiting=f.hold('reply_notifications_subscribe');await f.page.getByRole('button',{name:'Send verification email',exact:true}).click();const first=await waiting;
    f.changeSession();await f.poll();await f.page.getByRole('button',{name:'Reload chat',exact:true}).waitFor();await first.release();await f.page.waitForTimeout(150);
    check(await f.page.locator('.profile-reply-notifications').isHidden()&&await f.page.locator('#profileReplyNotificationEmail').inputValue()===''&&await f.page.getByRole('textbox',{name:'Visitor message'}).isDisabled(),'account change removes contact controls and rejects a late subscription success');await f.close();
  }
  {
    const f=await fixture({messages:denseMessages()});await f.page.waitForTimeout(1100);
    check(f.actions('reply_notifications_viewed').length===0,'loading and polling a closed widget never marks owner replies viewed');
    await f.open();await f.page.locator('.profile-agent-message[data-message-id="159"]').scrollIntoViewIfNeeded();await wait(()=>f.actions('reply_notifications_viewed').length>0);
    const initial=f.actions('reply_notifications_viewed').flatMap(r=>r.message_ids);
    check(initial.includes(159)&&!initial.includes(110)&&!initial.includes(130),'view acknowledgment names only visible owner replies, not an inclusive history cursor');
    await f.page.locator('[data-profile-agent-thread]').evaluate(node=>{node.scrollTop=0;node.dispatchEvent(new Event('scroll'));});
    f.append(message(200,'owner','A new owner reply below the current reading position'));await f.poll();await f.page.getByText('A new owner reply below the current reading position',{exact:true}).waitFor({state:'attached'});await f.page.waitForTimeout(1100);
    check(await f.page.locator('[data-profile-agent-thread]').evaluate(node=>node.scrollTop)<50&&!f.actions('reply_notifications_viewed').some(r=>r.message_ids.includes(200)),'incoming polling preserves history position and does not mark a below-fold reply viewed');
    await f.settings();f.append(message(201,'owner','Owner reply while settings are open'));await f.poll();await f.page.waitForTimeout(1100);
    check(!f.actions('reply_notifications_viewed').some(r=>r.message_ids.includes(201)),'a hidden transcript behind Chat settings never counts as viewed');
    await f.settings();await f.page.locator('.profile-agent-message[data-message-id="130"]').scrollIntoViewIfNeeded();await wait(()=>f.actions('reply_notifications_viewed').some(r=>r.message_ids.includes(130)));
    check(f.actions('reply_notifications_viewed').every(r=>r.method==='POST'&&r.conversation_id===31&&r.conversation_namespace===ns&&r.profile_token===token),'visible receipts retain POST authority and exact conversation binding');
    await f.visibility(false);f.append(message(202,'owner','Owner reply in a background tab'));await f.poll();await f.page.waitForTimeout(1100);
    check(!f.actions('reply_notifications_viewed').some(r=>r.message_ids.includes(202)),'a background browser tab never marks newly received owner replies viewed');await f.visibility(true);await f.close();
  }
  {
    const f=await fixture({messages:[message(101,'visitor','Original question'),message(102,'owner','Historical reply without a view ledger')],acceptedViews:[]});await f.open();await f.page.locator('[data-message-id="102"]').scrollIntoViewIfNeeded();await wait(()=>f.actions('reply_notifications_viewed').length>0);await f.page.waitForTimeout(1100);
    check(f.actions('reply_notifications_viewed').length===1,'unconfirmed historical reply IDs back off instead of repeatedly submitting view acknowledgments');await f.close();
  }
  {
    const f=await fixture(),hold=f.hold('poll');f.append(message(210,'owner','Reply received after the visitor left this tab'));await f.open();const pending=await hold;
    await f.visibility(true,false);await pending.release();
    await f.page.getByText('Reply received after the visitor left this tab',{exact:true}).waitFor({state:'attached'});await f.page.waitForTimeout(1100);
    check(!f.actions('reply_notifications_viewed').some(request=>request.message_ids.includes(210)),'a poll already in flight cannot mark its newly delivered reply viewed after the window loses focus');
    await f.visibility(true);await f.page.locator('[data-message-id="210"]').scrollIntoViewIfNeeded();
    await wait(()=>f.actions('reply_notifications_viewed').some(request=>request.message_ids.includes(210)));
    check(f.actions('reply_notifications_viewed').some(request=>request.message_ids.includes(210)),'the pending reply is acknowledged only after it becomes visible in the active chat');await f.close();
  }
  {
    const f=await fixture({messages:[message(101,'visitor','Question'),message(102,'owner','Already visible owner answer')]}),hold=f.hold('reply_notifications_viewed');await f.open();
    await f.page.locator('[data-message-id="102"]').scrollIntoViewIfNeeded();const pending=await hold;
    await f.page.evaluate(()=>setChatOpen(false));f.append(message(103,'owner','Another reply while the chat is closed'));await f.poll();await pending.release();await f.page.waitForTimeout(1100);
    check(f.actions('reply_notifications_viewed').length===1&&f.actions('reply_notifications_viewed')[0].message_ids.join(',')==='102','late acknowledgment of a previously visible reply cannot include another reply received while the chat is hidden');await f.close();
  }
  {
    const f=await fixture({messages:[message(101,'visitor','Question'),message(102,'owner','Visible before account authority changes')]}),hold=f.hold('reply_notifications_viewed');await f.open();
    await f.page.locator('[data-message-id="102"]').scrollIntoViewIfNeeded();const pending=await hold;
    f.changeSession();await f.poll();await f.page.getByRole('button',{name:'Reload chat',exact:true}).waitFor();await pending.release();await f.page.waitForTimeout(300);
    check(await f.page.locator('.profile-agent-message.owner').count()===0&&await f.page.locator('[data-profile-reply-notifications]').isHidden()&&f.actions('reply_notifications_viewed').length===1,'late viewed acknowledgment cannot revive messages or notification controls after account authority is revoked');await f.close();
  }
  {
    const messages=[message(90,'visitor','Original image shared in this conversation'),message(91,'visitor','Image attachment'),message(102,'owner','Exact older owner reply from the notification'),...Array.from({length:24},(_,i)=>message(110+i,'visitor','Later history '+i+' — '+'saved conversation content '.repeat(4)))];
    messages[1].attachment={name:'original-photo.png',mime:'image/png'};
    const f=await fixture({messages,returnId:42,returnReply:102,holdInitial:true});const first=await f.initialHold;
    check(await f.page.evaluate(key=>localStorage.getItem(key),storage)==='31','a return selector cannot overwrite saved conversation before server verification');
    check(first.input.conversation_id==='42'&&first.input.reply_message_id==='102','return requests the exact conversation and old owner reply anchor');await first.release();
    await f.page.locator('[data-profile-return-reply]').waitFor();
    check(await f.page.evaluate(key=>localStorage.getItem(key),storage)==='42'&&await f.page.locator('#profileAgentShell').isVisible(),'successful authority verification adopts and opens the exact returned conversation');
    check(await f.page.locator('[data-profile-return-reply]').textContent()==='CaseyExact older owner reply from the notification','return highlights the exact historical owner answer');
    check(!(new URL(f.page.url()).searchParams.has('profile_conversation'))&&!new URL(f.page.url()).searchParams.has('profile_reply'),'non-secret return selectors are removed from browser URL after capture');
    const image=f.page.locator('.profile-agent-message-attachment img');check(await image.count()===1&&(await image.getAttribute('src')).includes('conversation_id=42'),'returned history restores its original image through the canonical exact-thread attachment URL');
    await wait(()=>f.actions('reply_notifications_viewed').some(r=>r.conversation_id===42&&r.message_ids.includes(102)));
    check(!f.actions('reply_notifications_viewed').some(r=>r.conversation_id===31),'return viewed receipt cannot target the previously stored conversation');
    await f.page.screenshot({path:'artifacts/profile-visitor-replies/mobile-exact-return.png'});await f.close();
  }
  {
    const f=await fixture({returnId:42,returnReply:102,returnDenied:true});await f.page.getByText('This reply link could not reopen its conversation. Your current chat is unchanged.',{exact:true}).waitFor();
    check(await f.page.evaluate(key=>localStorage.getItem(key),storage)==='31'&&await f.page.locator('[data-profile-return-reply]').count()===0,'denied return leaves the current saved conversation intact and marks no linked reply');await f.close();
  }
  console.log(`PROFILE_VISITOR_REPLIES_BROWSER_V1=PASS (${checks} checks; actual public widget, account/guest, secure return, visible receipts and mobile)`);
}finally{await browser?.close();await new Promise(resolve=>server.close(resolve));}
