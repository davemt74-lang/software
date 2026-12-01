import assert from 'node:assert/strict';
import fs from 'node:fs/promises';

// Exercise the production composer, send owner, history renderer, and capture
// card. HTTP is the fixture boundary; authoritative records are tested by PHP.
const {chromium}=await import(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const browser=await chromium.launch({headless:true,executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH,args:['--no-sandbox']});
const root=new URL('../',import.meta.url);
const read=file=>fs.readFile(new URL(file,root),'utf8');
const scripts=await Promise.all(['gmail-email-display-v1.js','gmail-email-capture-v1.js','chat-gmail-capture-v1.js','chat.js'].map(read));
const styles=await Promise.all(['chat.css','gmail-email-display-v1.css','gmail-email-capture-v1.css','chat-gmail-capture-v1.css'].map(read));
const captureId='a'.repeat(32),secondId='b'.repeat(32);
const selected='The project review is on December 12 at 10:00. Bring the revised proposal.';
const ownerNote='Remind me an hour before. <img src=x onerror="window.captureInjected=true">';
const original={id:captureId,capture_id:captureId,source_revision:'c'.repeat(64),owner_user_id:1,agent_id:7,conversation_id:42,chat_message_id:0,available:true,
  subject:'Project review <script>private()</script>',from:'alex@example.test',selected_text:selected,note:ownerNote,
  mode:'text',summary:'The review needs a revised proposal.',extracted_text:'',created_at:'2026-11-30T12:00:00Z',actions:[]};
let checks=0;
async function check(label,fn){await fn();checks++;console.log('PASS '+label);}

async function fixture(viewport={width:1180,height:900}){
  const page=await browser.newPage({viewport}),errors=[],requests=[],reopens=[],messages=[],sent=new Map();
  let nextMessage=100,card=structuredClone(original),failNext=false,deferNext=null,responseTransform=null,failAfterCommit=false,failCardRead=false,cardReadGate=null,cardReadStatus=0;
  const cardValue=()=>structuredClone(card);
  const ref=()=>({capture_id:card.capture_id,source_revision:card.source_revision,chat_message_id:card.chat_message_id,owner_user_id:1,agent_id:7,conversation_id:42,
    available:card.available,subject:card.available?card.subject:''});
  const projection=row=>{
    const result=structuredClone(row),context=JSON.parse(result.context_json||'{}');
    if(context.gmail_capture_card_v1)context.gmail_capture_card_v1=cardValue();
    if(context.gmail_capture_ref_v1){context.gmail_capture_ref_v1=ref();if(!card.available&&result.role==='assistant')result.message='The email source for this response is no longer available.';}
    result.context_json=JSON.stringify(context);return result;
  };
  function publish(){
    if(!card.chat_message_id){card.chat_message_id=nextMessage++;messages.push({id:card.chat_message_id,role:'user',message:'Email capture',
      created_at:'2026-11-30 12:00:00',context_json:JSON.stringify({source:'owner_gmail_capture_card',gmail_capture_card_v1:cardValue()})});}
    return cardValue();
  }
  page.on('pageerror',error=>errors.push(error.message));
  await page.route('https://capture-chat.test/**',async route=>{
    if(route.request().method()!=='POST')return route.fulfill({contentType:'text/html',body:`<!doctype html>
      <meta name="viewport" content="width=device-width,initial-scale=1">
      <div class="chat-app"><aside class="chat-sidebar"><button id="newChatButton">New chat</button><div id="chatHistory"></div></aside>
      <main class="chat-main"><header class="chat-topbar"></header><section class="chat-thread" id="chatThread"><div id="chatWelcome" hidden></div></section>
      <div class="chat-composer-shell" id="chatComposerShell"><form class="chat-composer" id="chatForm"><textarea id="chatInput" aria-label="Chat draft"></textarea><button id="sendChatButton">Send</button></form></div>
      </main></div>`});
    const payload=route.request().postDataJSON()||{},path=new URL(route.request().url()).pathname;requests.push({path,...payload});
    const ok=value=>route.fulfill({json:{ok:true,...value}});
    if(path==='/api/gmail-email-capture-v1.php'){
      if(payload.action==='reopen'){
        reopens.push(payload);assert.equal(payload.capture_id,card.capture_id);assert.equal(payload.conversation_id,42);assert.equal(payload.agent_id,7);assert.equal(payload.owner_key,'1');
        assert.equal(Object.hasOwn(payload,'source_ref'),false);
        if(!card.available)return route.fulfill({status:404,json:{ok:false,error:'Saved capture unavailable.'}});
        return ok({message:{subject:card.subject,from:card.from,body:selected,capture_source:'ab'.repeat(100)},capture:{id:card.capture_id,kind:'annotation',state:'saved',selected_text:selected,note:ownerNote,mode:'text',anchor:null,result:null,actions:card.actions}});
      }
      if(payload.action==='highlights')return ok({highlights:{items:[],next_cursor:null}});
      if(payload.action==='chat_card'){
        if(cardReadGate){const gate=cardReadGate;cardReadGate=null;gate.entered.resolve();await gate.wait;}
        if(cardReadStatus)return route.fulfill({status:cardReadStatus,json:{ok:false,error:'Saved capture unavailable.'}});
        if(failCardRead){failCardRead=false;return route.fulfill({status:503,json:{ok:false,error:'Capture read temporarily unavailable.'}});}
        return ok({card:cardValue(),chat_message_id:card.chat_message_id});
      }
      if(payload.action==='get')return ok({capture:{id:card.capture_id,kind:'annotation',state:'saved',selected_text:selected,note:ownerNote,mode:'text',anchor:null,result:null,actions:card.actions}});
      throw Error('Unexpected capture action '+payload.action);
    }
    if(path!=='/api/chat.php')return ok({items:[],updates:[],conversations:[]});
    if(payload.action==='load')return ok({conversation_id:payload.conversation_id,messages:payload.conversation_id===42?messages.map(projection):[]});
    if(payload.action==='messages_after')return ok({conversation_id:payload.conversation_id,messages:payload.conversation_id===42?messages.filter(row=>row.id>Number(payload.after_id||0)||(payload.pending_message_ids||[]).includes(row.id)).map(projection):[]});
    if(payload.action==='task.route')return ok({route:'chat'});
    if(payload.action!=='send')return ok({conversations:[],items:[],updates:[]});
    if(deferNext){const gate=deferNext;deferNext=null;gate.entered.resolve(payload);await gate.wait;}
    if(failNext){failNext=false;return route.fulfill({status:503,json:{ok:false,error:'Temporary provider failure.'}});}
    let response;
    if(payload.gmail_capture_v1){
      const attachment=payload.gmail_capture_v1;assert.equal(attachment.capture_id,card.capture_id);assert.equal(typeof attachment.request_id,'string');assert.ok(attachment.request_id.length>=16&&attachment.request_id.length<=80);assert.ok(['agent','research'].includes(attachment.route));
      assert.deepEqual(Object.keys(attachment).sort(),['capture_id','request_id','route','source_revision']);
      assert.equal(Object.hasOwn(attachment,'selected_text'),false);assert.equal(Object.hasOwn(attachment,'source_ref'),false);
      if(!card.available)return route.fulfill({status:404,json:{ok:false,error:'Saved capture unavailable.'}});
      if(attachment.source_revision!==card.source_revision)return route.fulfill({status:409,json:{ok:false,error:'The captured source changed. Review the current selection before sending.'}});
      response=sent.get(attachment.request_id);
      if(!response){
        publish();const user_message_id=nextMessage++,assistant_message_id=nextMessage++;
        const answer=attachment.route==='research'?'The reviewed public topic is ready for research.':'Bring the revised proposal to the review.';
        card.actions.push({id:attachment.request_id,kind:attachment.route,title:attachment.route==='research'?'Reviewed public research':'Ask Agent',
          status:'completed',available:true,record_id:assistant_message_id,href:'/chat.php?agent_id=7&conversation_id=42&message_id='+assistant_message_id,detail:'Response available.'});
        messages.push({id:user_message_id,role:'user',message:payload.message,created_at:'2026-11-30 12:00:01',context_json:JSON.stringify({gmail_capture_ref_v1:ref()})},
          {id:assistant_message_id,role:'assistant',message:answer,created_at:'2026-11-30 12:00:02',context_json:JSON.stringify({gmail_capture_ref_v1:ref()})});
        response={conversation_id:42,user_message_id,assistant_message_id,answer,gmail_capture_card_v1:cardValue(),gmail_capture_ref_v1:ref()};sent.set(attachment.request_id,response);
      }
    }else{
      const user_message_id=nextMessage++,assistant_message_id=nextMessage++;
      messages.push({id:user_message_id,role:'user',message:payload.message},{id:assistant_message_id,role:'assistant',message:'Unattached response.'});
      response={conversation_id:42,user_message_id,assistant_message_id,answer:'Unattached response.'};
    }
    if(failAfterCommit){failAfterCommit=false;return route.fulfill({status:503,json:{ok:false,error:'The saved response was interrupted.'}});}
    if(responseTransform){const change=responseTransform;responseTransform=null;response=change(structuredClone(response));}
    return ok(response);
  });
  async function boot(){
    await page.goto('https://capture-chat.test/');
    await page.evaluate(()=>{
      window.STONEFELLOW_CHAT={userId:1,agentId:7,endpoint:'/api/chat.php',csrf:'fixture',initialView:'chat',initialConversationId:42,workingAttentionBinding:'capture-card-fixture'};
      window.VP3_CHAT_EMAIL_V1={ownerKey:'1',agentId:7,csrf:'fixture',endpoint:'/api/chat-email-v1.php',captureEndpoint:'/api/gmail-email-capture-v1.php'};
    });
    for(const content of styles)await page.addStyleTag({content});
    for(const content of scripts)await page.addScriptTag({content});
    await page.waitForFunction(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87?.isReady());
  }
  await boot();
  return {page,errors,requests,reopens,messages,card:cardValue,publish,stage:async(prompt='What should I prepare?',route='agent',value=cardValue(),cid=42)=>
    page.evaluate(({prompt,route,value,cid})=>window.STONEFELLOW_CHAT_CONTINUITY_V87.stageGmailCapturePrompt(prompt,cid,value,route),{prompt,route,value,cid}),
    refresh:async()=>page.evaluate(value=>window.STONEFELLOW_CHAT_CONTINUITY_V87.refreshGmailCaptureCard(value,42,value.chat_message_id),publish()),
    setCard:update=>Object.assign(card,update),reload:boot,failNext:()=>{failNext=true;},loseCommittedResponse:()=>{failAfterCommit=true;},failNextCardRead:()=>{failCardRead=true;},setCardReadStatus:status=>{cardReadStatus=status;},alterResponse:change=>{responseTransform=change;},deferCardRead:()=>{
      let release,enteredResolve;const wait=new Promise(resolve=>release=resolve),entered=new Promise(resolve=>enteredResolve=resolve);cardReadGate={wait,entered:{resolve:enteredResolve}};return {release,entered};
    },defer:()=>{
      let release,enteredResolve;const wait=new Promise(resolve=>release=resolve),entered=new Promise(resolve=>enteredResolve=resolve);deferNext={wait,entered:{resolve:enteredResolve}};return {release,entered};
    }};
}

const cardSelector=`#chatThread [data-gmail-capture-card="${captureId}"]`;
const draftSelector='[data-gmail-capture-draft]:not([hidden])';
try{
  const f=await fixture(),p=f.page;
  await check('staging is atomic with existing drafts and rejects mismatched capture scope',async()=>{
    await p.getByLabel('Chat draft').fill('Keep my unfinished request.');assert.equal(await f.stage(),false);assert.equal(await p.getByLabel('Chat draft').inputValue(),'Keep my unfinished request.');assert.equal(await p.locator(draftSelector).count(),0);
    await p.getByLabel('Chat draft').fill('');
    for(const changes of [{owner_user_id:2},{agent_id:9},{conversation_id:43},{available:false},{capture_id:'not-an-id'}])assert.equal(await f.stage('What should I prepare?','agent',{...f.card(),...changes}),false);
    assert.equal(await p.getByLabel('Chat draft').inputValue(),'');assert.equal(f.requests.filter(row=>row.action==='send').length,0);
  });
  await check('editing an instruction keeps the exact capture attached without auto-send or HTML execution',async()=>{
    assert.equal(await f.stage(),true);await p.locator(draftSelector).waitFor();assert.match(await p.locator(draftSelector).innerText(),/project review|Project review/);
    await p.getByLabel('Chat draft').fill('List the items I need to prepare.');assert.equal(await p.locator(draftSelector).count(),1);
    assert.equal(await p.locator(draftSelector+' script,'+draftSelector+' img').count(),0);assert.equal(await p.evaluate(()=>window.captureInjected),undefined);assert.equal(f.requests.filter(row=>row.action==='send').length,0);
  });
  await check('local slash commands cannot submit an attached capture as an analysis request',async()=>{
    const commands=['/capture','/emails vendor quotes','/images reference photos','/marketing','/product procurement report'];
    const before=f.requests.filter(row=>row.action==='send'||row.action==='analyze').length;
    for(const command of commands){
      await p.getByLabel('Chat draft').fill(command);
      if(command==='/capture')await p.getByLabel('Chat draft').press('Enter');else await p.getByRole('button',{name:'Send',exact:true}).click();
      await p.getByText('Finish or remove the attached email capture before opening a Chat command. Your capture and draft are kept.',{exact:true}).waitFor();
      assert.equal(await p.getByLabel('Chat draft').inputValue(),command);assert.equal(await p.locator(draftSelector).count(),1);
      assert.equal(await p.evaluate(()=>STONEFELLOW_CHAT_CONTINUITY_V87.hasGmailCaptureDraft()),true);
      assert.equal(f.requests.filter(row=>row.action==='send'||row.action==='analyze').length,before);
    }
    await p.getByLabel('Chat draft').fill('List the items I need to prepare.');
  });
  await check('removing a capture preserves the typed instruction and clears the attachment',async()=>{
    await p.locator(draftSelector).getByRole('button',{name:'Remove capture',exact:true}).click();assert.equal(await p.locator(draftSelector).count(),0);assert.equal(await p.getByLabel('Chat draft').inputValue(),'List the items I need to prepare.');
    await p.getByRole('button',{name:'Send',exact:true}).click();await p.getByText('Unattached response.',{exact:true}).waitFor();assert.equal(Object.hasOwn(f.requests.find(row=>row.action==='send'),'gmail_capture_v1'),false);
  });
  await check('one normal Agent turn carries only the canonical capture reference and creates one source card',async()=>{
    assert.equal(await f.stage('Help me prepare for this review.'),true);await p.getByRole('button',{name:'Send',exact:true}).click();await p.getByText('Bring the revised proposal to the review.',{exact:true}).waitFor();
    await p.locator(cardSelector).waitFor();assert.equal(await p.locator(cardSelector).count(),1);assert.equal(await p.locator(draftSelector).count(),0);
    const sent=f.requests.filter(row=>row.action==='send').at(-1);assert.equal(sent.message,'Help me prepare for this review.');assert.equal(sent.gmail_capture_v1.capture_id,captureId);assert.equal(sent.gmail_capture_v1.route,'agent');assert.doesNotMatch(JSON.stringify(sent),/alex@example|Remind me an hour|Bring the revised proposal/);
    assert.match(await p.locator(cardSelector).innerText(),/December 12/);assert.match(await p.locator(cardSelector).innerText(),/Ask Agent/);assert.ok(await p.locator(`[data-gmail-capture-ref="${captureId}"]`).count()>=1);
  });
  await check('confirmed native actions update the existing capture card without disturbing a new draft',async()=>{
    await p.getByLabel('Chat draft').fill('Keep my next question.');const existing=f.card().actions;
    f.setCard({actions:[...existing,{id:'c'.repeat(64),kind:'calendar',record_id:31,available:true,status:'saved',title:'Project review',detail:'December 12 at 10:00',href:'/calendar-event.php?id=31'},
      {id:'d'.repeat(64),kind:'reminder',record_id:32,available:true,status:'pending',title:'Review reminder',detail:'December 12 at 09:00',href:null}]});await f.refresh();
    await p.locator(cardSelector).getByText('Review reminder',{exact:false}).waitFor();assert.equal(await p.locator(cardSelector).count(),1);assert.equal(await p.getByLabel('Chat draft').inputValue(),'Keep my next question.');
    await p.locator(cardSelector+' [data-gmail-capture-action="reminder"]').getByText('View reminder',{exact:true}).click();
    await p.locator(cardSelector).getByText('December 12 at 09:00',{exact:true}).waitFor();
  });
  await check('opening reminder details rereads its current native record and suppresses deleted record details',async()=>{
    const reminder=p.locator(cardSelector+' [data-gmail-capture-action="reminder"]');await reminder.getByText('View reminder',{exact:true}).click();
    f.setCard({actions:f.card().actions.map(action=>action.kind==='reminder'?{...action,status:'completed',detail:'Reminder completed.'}:action)});
    const before=f.requests.filter(request=>request.action==='chat_card').length;await reminder.getByText('View reminder',{exact:true}).click();await reminder.getByText('Reminder completed.',{exact:true}).waitFor();
    assert.ok(f.requests.filter(request=>request.action==='chat_card').length>before);assert.equal(await p.locator(cardSelector).count(),1);
    await reminder.getByText('View reminder',{exact:true}).click();f.setCard({actions:f.card().actions.map(action=>action.kind==='reminder'?{...action,available:false,status:'deleted',title:'',detail:'',href:null}:action)});
    await reminder.getByText('View reminder',{exact:true}).click();await reminder.getByText('This saved record is no longer available.',{exact:true}).waitFor();assert.doesNotMatch(await reminder.innerText(),/December 12|Reminder completed/);
    f.setCard({actions:f.card().actions.map(action=>action.kind==='reminder'?{...action,available:true,status:'completed',title:'Review reminder',detail:'Reminder completed.'}:action)});
  });
  await check('history reload retains one source card, associated answers and current native outcomes',async()=>{
    f.setCard({actions:f.card().actions.map(action=>action.kind==='reminder'?{...action,status:'completed',detail:'Reminder completed.'}:action)});await f.reload();await p.locator(cardSelector).waitFor();
    assert.equal(await p.locator(cardSelector).count(),1);const reminder=p.locator(cardSelector+' [data-gmail-capture-action="reminder"]');assert.equal(await reminder.getByText('Completed',{exact:true}).isVisible(),true);await reminder.getByText('View reminder',{exact:true}).click();await reminder.getByText('Reminder completed.',{exact:true}).waitFor();assert.equal(await p.getByText('Bring the revised proposal to the review.',{exact:true}).count(),1);
    assert.equal(f.requests.filter(row=>row.action==='send').length,2,'Reload does not repeat an Agent request.');
  });
  await check('failed and unconfirmed action rows reopen review without executing a second native action',async()=>{
    const originalActions=f.card().actions;
    f.setCard({actions:[...originalActions,{id:'e'.repeat(64),kind:'task',record_id:0,available:true,status:'failed',title:'Rejected task',detail:'Review the action details and try again.',retry:true},
      {id:'f'.repeat(64),kind:'reminder',record_id:0,available:true,status:'unconfirmed',title:'Reminder save not confirmed',detail:'Check its saved actions before retrying.',retry:true}]});await f.refresh();
    const failed=p.locator(cardSelector+' [data-gmail-capture-action="task"]');assert.equal(await failed.getByText('Failed',{exact:true}).isVisible(),true);
    const uncertain=p.locator(cardSelector+' [data-gmail-capture-action="reminder"]').filter({hasText:'Reminder save not confirmed'});assert.equal(await uncertain.getByText('Unconfirmed',{exact:true}).isVisible(),true);
    const before=f.reopens.length;await uncertain.getByRole('button',{name:'Review and retry',exact:true}).click();await p.getByText('Saved annotation reopened.',{exact:true}).last().waitFor();assert.equal(f.reopens.length,before+1);
    assert.equal(f.requests.filter(request=>['task','reminder','calendar'].includes(request.action)).length,0);
    await p.locator('dialog[open]').evaluateAll(elements=>{for(const element of elements)if(element.isConnected&&element.open)element.close();});f.setCard({actions:originalActions});await f.refresh();
  });
  await check('Open email resolves the exact saved capture instead of trusting the email title',async()=>{
    const before=f.reopens.length;
    await p.locator(cardSelector).getByRole('button',{name:'Open email',exact:true}).click();await p.getByText('Saved annotation reopened.',{exact:true}).last().waitFor();
    assert.equal(f.reopens.length,before+1);assert.equal(f.reopens.at(-1).capture_id,captureId);assert.equal(f.requests.filter(row=>row.action==='analyze').length,0);
    await p.locator('dialog[open]').evaluateAll(elements=>{for(const element of elements)if(element.isConnected&&element.open)element.close();});
  });
  await check('capture cards fit a phone without a nested scrolling region',async()=>{
    await p.setViewportSize({width:390,height:844});await p.locator(cardSelector).scrollIntoViewIfNeeded();
    assert.ok(await p.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
    const sizing=await p.locator(cardSelector).evaluate(element=>{const rect=element.getBoundingClientRect();return {left:rect.left,right:rect.right,nested:[...element.querySelectorAll('*')].some(child=>{const style=getComputedStyle(child);return /auto|scroll/.test(style.overflowY)&&child.scrollHeight>child.clientHeight+1;})};});
    assert.ok(sizing.left>=0&&sizing.right<=391);assert.equal(sizing.nested,false);
    if(process.env.VP3_GMAIL_CAPTURE_CARD_SCREENSHOTS){await fs.mkdir(process.env.VP3_GMAIL_CAPTURE_CARD_SCREENSHOTS,{recursive:true});await p.screenshot({path:process.env.VP3_GMAIL_CAPTURE_CARD_SCREENSHOTS+'/capture-card-phone.png',fullPage:true});}
  });
  await check('an access-denied refresh immediately removes cached source and associated answer content',async()=>{
    f.setCard({available:false,subject:'',from:'',selected_text:'',note:'',summary:'',extracted_text:'',actions:[]});f.setCardReadStatus(403);
    await p.locator(cardSelector).getByRole('button',{name:'Refresh results',exact:true}).click();await p.getByText('The email source for this response is no longer available.',{exact:true}).waitFor();
    assert.match(await p.locator(cardSelector).innerText(),/no longer available/i);assert.doesNotMatch(await p.locator('#chatThread').innerText(),/alex@example|December 12|Remind me an hour|Bring the revised proposal/);f.setCardReadStatus(0);
  });
  await check('revoked source projection replaces private capture text with unavailable state after reload',async()=>{
    f.setCard({available:false,subject:'',from:'',selected_text:'',note:'',summary:'',extracted_text:'',actions:[]});await f.reload();await p.locator(cardSelector).waitFor();
    const text=await p.locator(cardSelector).innerText();assert.match(text,/unavailable|no longer available/i);assert.doesNotMatch(text,/alex@example|December 12|Remind me an hour/);
    const opener=p.locator(cardSelector).getByRole('button',{name:'Open email',exact:true});assert.ok(await opener.count()===0||await opener.isDisabled());
  });
  assert.deepEqual(f.errors,[]);await p.close();

  const recovery=await fixture(),rp=recovery.page;
  await check('failed send retains the capture and request identity for an explicit retry',async()=>{
    assert.equal(await recovery.stage('Please review this selection.'),true);recovery.failNext();await rp.getByRole('button',{name:'Send',exact:true}).click();await rp.getByText('Temporary provider failure.',{exact:false}).waitFor();
    assert.equal(await rp.getByLabel('Chat draft').inputValue(),'Please review this selection.');assert.equal(await rp.locator(draftSelector).count(),1);
    const first=recovery.requests.find(row=>row.action==='send');await rp.getByRole('button',{name:'Send',exact:true}).click();await rp.getByText('Bring the revised proposal to the review.',{exact:true}).waitFor();
    const second=recovery.requests.filter(row=>row.action==='send').at(-1);assert.deepEqual(second.gmail_capture_v1,first.gmail_capture_v1);assert.equal(await rp.locator(cardSelector).count(),1);
  });
  await check('changing Chat clears the staged source and an old delayed response cannot enter the new Chat',async()=>{
    assert.equal(await recovery.stage('A separate follow-up.'),true);const delayed=recovery.defer();await rp.getByRole('button',{name:'Send',exact:true}).click();await delayed.entered;
    await rp.evaluate(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87.openConversation(43));await rp.waitForFunction(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87.conversationId()===43);await rp.getByLabel('Chat draft').fill('This belongs to another Chat.');delayed.release();
    await rp.waitForFunction(()=>!document.getElementById('chatInput').disabled);assert.equal(await rp.locator(draftSelector).count(),0);assert.equal(await rp.locator(cardSelector).count(),0);assert.equal(await rp.getByLabel('Chat draft').inputValue(),'This belongs to another Chat.');
  });
  assert.deepEqual(recovery.errors,[]);await rp.close();

  const draftRecovery=await fixture(),dp=draftRecovery.page;
  await check('an unsent capture is restored by identity with its edited instruction after reload',async()=>{
    assert.equal(await draftRecovery.stage('Review this captured passage.'),true);await dp.getByLabel('Chat draft').fill('List the outstanding questions.');await draftRecovery.reload();await dp.locator(draftSelector).getByRole('heading',{name:original.subject,exact:true}).waitFor();
    assert.equal(await dp.getByLabel('Chat draft').inputValue(),'List the outstanding questions.');assert.ok(draftRecovery.requests.some(request=>request.action==='chat_card'));
    const stored=await dp.evaluate(()=>sessionStorage.getItem('vp3:gmail-capture-draft:v1:1:7:42'));assert.ok(stored);assert.doesNotMatch(stored,/alex@example|December 12|Remind me an hour/);assert.equal(draftRecovery.requests.filter(request=>request.action==='send').length,0);
  });
  await check('a revoked unsent source blocks sending until it is removed without losing the instruction',async()=>{
    draftRecovery.setCard({available:false,subject:'',from:'',selected_text:'',note:'',summary:'',extracted_text:'',actions:[]});await draftRecovery.reload();await dp.locator(draftSelector).getByText('This email capture is no longer available in this Chat.',{exact:true}).waitFor();
    assert.match(await dp.locator(draftSelector).innerText(),/no longer available|unavailable/i);await dp.getByRole('button',{name:'Send',exact:true}).click();await dp.getByText('Review or remove the attached email capture before sending this message.',{exact:true}).waitFor();
    assert.equal(draftRecovery.requests.filter(request=>request.action==='send').length,0);await dp.locator(draftSelector).getByRole('button',{name:'Remove capture',exact:true}).click();assert.equal(await dp.getByLabel('Chat draft').inputValue(),'List the outstanding questions.');
  });
  assert.deepEqual(draftRecovery.errors,[]);await dp.close();

  const slowRestore=await fixture(),sr=slowRestore.page;
  await check('a slow attachment restore blocks Send until the canonical source has been checked',async()=>{
    assert.equal(await slowRestore.stage('Review this attachment after reopening.'),true);const deferred=slowRestore.deferCardRead(),loading=slowRestore.reload();await deferred.entered;await loading;
    await sr.locator(draftSelector).getByText('Restoring the attached email capture…',{exact:true}).waitFor();await sr.getByRole('button',{name:'Send',exact:true}).click();await sr.getByText('Review or remove the attached email capture before sending this message.',{exact:true}).waitFor();
    assert.equal(slowRestore.requests.filter(request=>request.action==='send').length,0);deferred.release();await sr.locator(draftSelector).getByRole('heading',{name:original.subject,exact:true}).waitFor();
    await sr.getByRole('button',{name:'Send',exact:true}).click();await sr.getByText('Bring the revised proposal to the review.',{exact:true}).waitFor();assert.equal(slowRestore.requests.filter(request=>request.action==='send').length,1);
  });
  assert.deepEqual(slowRestore.errors,[]);await sr.close();

  const interrupted=await fixture(),ip=interrupted.page;
  await check('a lost completed send survives reload and a temporary capture read failure without changing its retry identity',async()=>{
    const prompt='Explain the review requirements.';assert.equal(await interrupted.stage(prompt),true);interrupted.loseCommittedResponse();await ip.getByRole('button',{name:'Send',exact:true}).click();await ip.getByText('The saved response was interrupted.',{exact:false}).waitFor();
    const first=interrupted.requests.find(request=>request.action==='send');interrupted.failNextCardRead();await interrupted.reload();await ip.locator(draftSelector).waitFor();await ip.locator(draftSelector).getByText('This email capture is no longer available in this Chat.',{exact:true}).waitFor();
    assert.equal(await ip.getByLabel('Chat draft').inputValue(),prompt);assert.equal(await interrupted.stage(prompt),true);await ip.getByRole('button',{name:'Send',exact:true}).click();await ip.waitForFunction(()=>!document.querySelector('[data-gmail-capture-draft]:not([hidden])'));
    const last=interrupted.requests.filter(request=>request.action==='send').at(-1);assert.deepEqual(last.gmail_capture_v1,first.gmail_capture_v1,'Recovering the saved source must not turn the same uncertain send into a new model turn.');
    assert.equal(await ip.locator(cardSelector).count(),1);assert.equal(await ip.getByText('Bring the revised proposal to the review.',{exact:true}).count(),1);assert.equal(interrupted.messages.filter(message=>message.message===prompt).length,1);
  });
  assert.deepEqual(interrupted.errors,[]);await ip.close();

  const malformedResponses=[
    ['a different conversation',response=>({...response,conversation_id:43})],
    ['a missing user message identity',response=>({...response,user_message_id:0})],
    ['a fractional assistant message identity',response=>({...response,assistant_message_id:1.5})],
    ['a mismatched canonical card reference',response=>({...response,gmail_capture_ref_v1:{...response.gmail_capture_ref_v1,chat_message_id:response.gmail_capture_card_v1.chat_message_id+50}})],
    ['a changed source revision',response=>({...response,gmail_capture_card_v1:{...response.gmail_capture_card_v1,source_revision:'d'.repeat(64)},gmail_capture_ref_v1:{...response.gmail_capture_ref_v1,source_revision:'d'.repeat(64)}})],
    ['a canonical card that collides with its request',response=>({...response,gmail_capture_card_v1:{...response.gmail_capture_card_v1,chat_message_id:response.user_message_id},gmail_capture_ref_v1:{...response.gmail_capture_ref_v1,chat_message_id:response.user_message_id}})],
    ['an unavailable source carrying cached private content',response=>({...response,gmail_capture_card_v1:{...response.gmail_capture_card_v1,available:false},gmail_capture_ref_v1:{...response.gmail_capture_ref_v1,available:false}})],
  ];
  for(const [label,change] of malformedResponses){
    const invalid=await fixture(),vp=invalid.page;
    await check('a send response with '+label+' cannot move Chat or discard the attached draft',async()=>{
      const prompt='Review the attached email.';assert.equal(await invalid.stage(prompt),true);invalid.alterResponse(change);
      // A separate authoritative reconciliation could legitimately show a saved
      // card. With that read temporarily unavailable, only the malformed reply
      // is present and must never be promoted into a confirmed result.
      invalid.failNextCardRead();await vp.getByRole('button',{name:'Send',exact:true}).click();
      await vp.waitForFunction(text=>document.getElementById('chatInput').value===text&&!document.getElementById('sendChatButton').disabled,prompt);
      assert.equal(await vp.evaluate(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87.conversationId()),42);assert.equal(await vp.locator(draftSelector).count(),1);assert.equal(await vp.locator(cardSelector).count(),0);assert.equal(await vp.getByText('Bring the revised proposal to the review.',{exact:true}).count(),0);
      assert.equal(invalid.requests.filter(request=>request.action==='send').length,1);assert.match(await vp.locator('#chatThread').innerText(),/could not confirm|could not be matched|invalid/i);
    });
    assert.deepEqual(invalid.errors,[]);await vp.close();
  }

  const longDraft=await fixture({width:390,height:844}),ld=longDraft.page;
  await check('reviewing a long selected passage on a phone keeps the composer capture controls reachable',async()=>{
    longDraft.setCard({selected_text:'A longer captured passage with several details to review. '.repeat(70)});assert.equal(await longDraft.stage('Review all of this.'),true);
    await ld.locator(draftSelector).getByText('View selection',{exact:true}).click();
    if(process.env.VP3_GMAIL_CAPTURE_CARD_SCREENSHOTS){await fs.mkdir(process.env.VP3_GMAIL_CAPTURE_CARD_SCREENSHOTS,{recursive:true});await ld.screenshot({path:process.env.VP3_GMAIL_CAPTURE_CARD_SCREENSHOTS+'/capture-draft-long-phone.png',fullPage:true});}
    const activeDialog=ld.locator('dialog[open]');
    if(await activeDialog.count()){
      assert.ok(await activeDialog.last().isVisible());await activeDialog.evaluateAll(elements=>{for(const element of elements)if(element.isConnected&&element.open)element.close();});
    }
    const remove=ld.locator(draftSelector).getByRole('button',{name:'Remove capture',exact:true});await remove.scrollIntoViewIfNeeded();const rect=await remove.boundingBox();assert.ok(rect&&rect.y>=0&&rect.y+rect.height<=844,'The complete source view cannot push Remove capture outside the non-scrolling viewport.');
    await remove.click();assert.equal(await ld.getByLabel('Chat draft').inputValue(),'Review all of this.');
  });
  assert.deepEqual(longDraft.errors,[]);await ld.close();

  const research=await fixture(),qp=research.page;
  await check('public research keeps the reviewed query separate from private capture material',async()=>{
    assert.equal(await research.stage('/research Example Camera X2','research'),true);await qp.getByRole('button',{name:'Send',exact:true}).click();await qp.getByText('The reviewed public topic is ready for research.',{exact:true}).waitFor();
    const request=research.requests.find(row=>row.action==='send');assert.equal(request.message,'/research Example Camera X2');assert.equal(request.gmail_capture_v1.route,'research');assert.doesNotMatch(JSON.stringify(request),/alex@example|Remind me an hour|revised proposal/);assert.equal(await qp.locator(cardSelector).count(),1);
  });
  await check('an Amazon handoff displays an opened search without inventing a purchase or research result',async()=>{
    research.setCard({actions:[{id:'f'.repeat(64),kind:'amazon',title:'Example Camera X2',status:'opened',detail:'Amazon search opened.',available:true,href:null}]});await research.refresh();
    await qp.locator(cardSelector+' [data-gmail-capture-action="amazon"]').getByText('View details',{exact:true}).click();
    const text=await qp.locator(cardSelector).innerText();assert.match(text,/Amazon search opened/);assert.doesNotMatch(text,/Purchased|Purchase complete|Research complete/i);
  });
  assert.deepEqual(research.errors,[]);await qp.close();
  console.log(`PASS ${checks} Gmail capture Chat browser workflows`);
}finally{await browser.close();}
