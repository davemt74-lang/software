import assert from 'node:assert/strict';
import fs from 'node:fs/promises';

// The actual capture selection, source card, native email composer and Chat
// continuity run together. HTTP is the boundary; the companion MySQL suite
// verifies the authoritative draft, source fences, writing lease and send ledger.
const {chromium}=await import(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const browser=await chromium.launch({headless:true,executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH,args:['--no-sandbox']});
const root=new URL('../',import.meta.url),read=file=>fs.readFile(new URL(file,root),'utf8');
const scripts=await Promise.all(['gmail-email-display-v1.js','gmail-email-capture-v1.js','chat-gmail-capture-v1.js','chat-email-composer-v1.js','chat.js'].map(read));
const styles=await Promise.all(['chat.css','gmail-email-display-v1.css','gmail-email-capture-v1.css','chat-gmail-capture-v1.css','chat-email-composer-v1.css'].map(read));
const captureId='a'.repeat(32),sourceRevision='b'.repeat(64),replyId='d'.repeat(32);
const selected='Please confirm whether you can deliver the revised proposal by December 12.';
const annotation='Ask whether the sample images should be attached. <img src=x onerror="window.captureReplyInjected=true">';
const direction='Confirm December 12 and ask which sample images they need.';
const generated='Hi Alex, I can deliver the revised proposal by December 12. Which sample images would you like?';
const original={id:captureId,capture_id:captureId,source_revision:sourceRevision,owner_user_id:1,agent_id:7,conversation_id:42,chat_message_id:0,
  available:true,subject:'Project proposal',from:'Alex <alex@example.test>',selected_text:selected,note:annotation,mode:'text',summary:'',extracted_text:'',created_at:'2026-12-01T12:00:00Z',actions:[]};
let checks=0;
async function check(label,work){await work();checks++;console.log('PASS '+label);}
const gate=()=>{let release,enter;const wait=new Promise(resolve=>release=resolve),entered=new Promise(resolve=>enter=resolve);return {wait,entered,release,enter};};

async function fixture({viewport={width:1180,height:900},saved=false,policy=true,image=false}={}){
  const page=await browser.newPage({viewport}),errors=[],requests=[],drafts=new Map(),messages=[],attempts=new Map();
  page.setDefaultTimeout(10000);page.on('pageerror',error=>errors.push(error.message));
  let card=structuredClone(original),nextMessage=100,sequence=0,writes=0,sends=0,reply=null,prepareGate=null,canonicalGate=null,
    losePrepare=false,failBeforePrepare=false,loseSend=false,transformPrepare=null,transformGet=null,transformReview=null,sourceStatus=0,advanceGate=null,cardReadGate=null,cardReadFailure=false;
  if(image)Object.assign(card,{mode:'photo',selected_text:'',summary:'The selected image lists the requested sample views.',extracted_text:'Side profile and rear view. Deliver by December 12.'});
  const cardValue=()=>structuredClone(card);
  const capture=()=>({id:captureId,kind:image?'analysis':'annotation',state:image?'ready':'saved',mode:card.mode,selected_text:card.selected_text,note:card.note,anchor:null,
    result:image?{coverage:'readable',summary:card.summary,extracted_text:card.extracted_text,product_query:'',dates:[]}:null,actions:card.actions});
  function publish(){
    if(!card.chat_message_id){card.chat_message_id=nextMessage++;messages.push({id:card.chat_message_id,role:'user',message:'Email capture',created_at:'2026-12-01 12:00:00',context_json:'{}'});}
    return cardValue();
  }
  function projectMessages(){return messages.map(row=>({...row,context_json:row.id===card.chat_message_id?JSON.stringify({source:'gmail_capture_card_v1',gmail_capture_card_v1:cardValue()}):row.context_json}));}
  function makeDraft(id=replyId,values={}){
    const draft={id,owner_user_id:1,agent_id:7,conversation_id:42,status:'prepared',from:'owner@example.test',to:'alex@example.test',subject:'Re: Project proposal',body:'',
      is_reply:true,can_edit:true,can_send:false,can_open_source:true,persistent:true,saved_at:'2026-12-01T12:00:00Z',attachments:[],review_token:'review-'+id+'-1',edit_revision:id+'0'.repeat(32),
      ...values};drafts.set(id,draft);return draft;
  }
  function publicDraft(draft){
    if(!draft)return null;
    return structuredClone({...draft,can_send:!sourceStatus&&['prepared','write_failed'].includes(draft.status)&&Boolean(draft.to&&draft.body),
      can_edit:!sourceStatus&&['prepared','write_failed'].includes(draft.status),
      ...(draft===reply&&!sourceStatus?{gmail_capture_reply_v1:{capture_id:captureId,source_revision:sourceRevision,owner_user_id:1,agent_id:7,conversation_id:42,chat_message_id:card.chat_message_id}}:{}),
      ...(sourceStatus?{connection_changed:true,body:'',to:'',subject:'',review_token:null}:{}),
      ...(!['prepared','write_failed'].includes(draft.status)?{review_token:null}:{})});
  }
  function revise(draft){draft.review_token='review-'+draft.id+'-'+(++sequence);draft.edit_revision=draft.id+sequence.toString(16).padStart(32,'0');}
  function syncAction(){
    if(!reply)return;
    publish();
    const action={id:'e'.repeat(64),kind:'reply',draft_id:reply.id,record_id:card.chat_message_id,owner_user_id:1,agent_id:7,conversation_id:42,
      capture_id:captureId,source_revision:sourceRevision,available:!sourceStatus,status:reply.status,title:'Reply to Alex',label:'Draft reply',result_text:reply.status==='sent'?'Gmail confirmed your email was sent.':'',detail:'',href:null};
    card.actions=[...card.actions.filter(row=>row.kind!=='reply'),action];
  }
  function replyResponse(){syncAction();return {draft:publicDraft(reply),card:cardValue(),chat_message_id:card.chat_message_id};}
  async function sendResult(route,result){return route.fulfill({json:{ok:true,...result}}).catch(()=>{});}
  await page.route('https://capture-reply.test/**',async route=>{
    if(route.request().method()!=='POST')return route.fulfill({contentType:'text/html',body:`<!doctype html>
      <meta name="viewport" content="width=device-width,initial-scale=1">
      <div class="chat-app"><aside class="chat-sidebar"><button id="newChatButton">New chat</button><div id="chatHistory"></div></aside>
      <main class="chat-main"><header class="chat-topbar"></header><section class="chat-thread" id="chatThread"><div id="chatWelcome" hidden></div></section>
      <div class="chat-composer-shell" id="chatComposerShell"><form class="chat-composer" id="chatForm"><textarea id="chatInput" aria-label="Chat draft"></textarea><button id="sendChatButton">Send</button></form></div>
      </main></div><dialog id="sourceEmail" aria-label="Original email"><button id="closeSourceEmail">Close original email</button><div id="email"></div></dialog>
      <style>#sourceEmail{width:min(760px,calc(100vw - 40px));max-height:85vh;overflow:auto;box-sizing:border-box}#sourceEmail::backdrop{background:#0005}</style>`});
    const payload=route.request().postDataJSON()||{},path=new URL(route.request().url()).pathname;requests.push({path,...payload});
    const ok=result=>sendResult(route,result),fail=(status,error)=>route.fulfill({status,json:{ok:false,error}}).catch(()=>{});
    if(path==='/api/gmail-email-capture-v1.php'){
      assert.equal(payload.owner_key,'1');assert.equal(payload.agent_id,7);assert.equal(payload.conversation_id,42);assert.equal(payload.csrf_token,'fixture');
      if(payload.action==='highlights')return ok({highlights:{items:[],next_cursor:null}});
      if(payload.action==='prepare_chat'){
        assert.equal(payload.text,card.selected_text);assert.equal(typeof payload.request_id,'string');
        if(canonicalGate){const held=canonicalGate;canonicalGate=null;held.enter(payload);await held.wait;}
        return ok({capture:capture(),card:cardValue(),chat_message_id:card.chat_message_id});
      }
      if(sourceStatus)return fail(sourceStatus,'The captured email source is no longer available.');
      if(payload.action==='chat_card'){
        const snapshot={card:cardValue(),chat_message_id:card.chat_message_id};
        if(cardReadGate){const held=cardReadGate;cardReadGate=null;held.enter(payload);await held.wait;}
        if(cardReadFailure){cardReadFailure=false;return fail(503,'The native reply status is temporarily unavailable.');}
        return ok(snapshot);
      }
      if(payload.action==='get')return ok({capture:capture()});
      if(payload.action==='reopen')return ok({message:emailMessage(),capture:capture()});
      if(payload.action==='reply_get'){
        assert.equal(Object.hasOwn(payload,'source_ref'),false);assert.equal(payload.capture_id,captureId);assert.equal(payload.source_revision,sourceRevision);
        let response=replyResponse();if(transformGet){const change=transformGet;transformGet=null;response=change(response);}return ok(response);
      }
      if(payload.action==='reply_prepare'){
        assert.equal(Object.hasOwn(payload,'source_ref'),false);assert.equal(payload.capture_id,captureId);assert.equal(payload.source_revision,sourceRevision);assert.match(payload.request_id,/^[a-f0-9]{32}$/);
        assert.deepEqual(Object.keys(payload).sort(),['action','agent_id','capture_id','conversation_id','csrf_token','instruction','owner_key','request_id','source_revision']);
        assert.ok(payload.instruction.length<=600);assert.equal(Object.hasOwn(payload,'text'),false);assert.equal(Object.hasOwn(payload,'to'),false);
        if(prepareGate){const held=prepareGate;prepareGate=null;held.enter(payload);await held.wait;}
        if(failBeforePrepare){failBeforePrepare=false;return fail(503,'Reply preparation was interrupted before the draft was saved.');}
        if(!reply){reply=makeDraft(replyId,{status:policy?'write_queued':'prepared'});reply.instruction=payload.instruction;}
        attempts.set(payload.request_id,reply.id);let response=replyResponse();
        if(losePrepare){losePrepare=false;return fail(503,'The reply preparation response was interrupted.');}
        if(transformPrepare){const change=transformPrepare;transformPrepare=null;response=change(response);}return ok(response);
      }
      assert.fail('Unexpected capture action '+payload.action);
    }
    if(path==='/api/chat-email-v1.php'){
      assert.equal(payload.owner_key,'1');assert.equal(payload.agent_id,7);assert.equal(payload.conversation_id,42);assert.equal(payload.csrf_token,'fixture');
      if(payload.action==='compose_list')return ok({drafts:[],counts:{pending:0,total:0,sent:0,discarded:0,answered:0},scope:payload.queue_scope||'chat',filter:payload.filter||'pending',next_cursor:null,from:'owner@example.test',can_send:true});
      if(payload.action==='compose_create')return ok({draft:publicDraft(makeDraft((++sequence).toString(16).padStart(32,'0'),{is_reply:false,to:payload.to||'',subject:payload.subject||'',body:payload.body||''}))});
      const draft=drafts.get(payload.draft_id);assert.ok(draft,'Only an existing canonical draft can be read or mutated.');
      if(sourceStatus&&draft===reply)return fail(sourceStatus,'The captured email source is no longer available.');
      if(payload.action==='advance_write'){
        if(draft.status==='write_queued'){
          writes++;draft.status='writing';
          if(advanceGate){const held=advanceGate;advanceGate=null;held.enter(payload);await held.wait;}
          draft.status='prepared';draft.body=generated;revise(draft);syncAction();
        }
      }else if(payload.action==='compose_generate'){
        assert.equal(payload.review_token,draft.review_token);assert.ok(payload.instruction);draft.instruction=payload.instruction;draft.status='write_queued';syncAction();
      }else if(payload.action==='compose_save'){
        assert.equal(payload.review_token,draft.review_token);if(draft.is_reply){assert.equal(payload.to,draft.to);assert.equal(payload.subject,draft.subject);}
        Object.assign(draft,{to:payload.to,subject:payload.subject,body:payload.body});revise(draft);syncAction();
      }else if(payload.action==='confirm'){
        assert.equal(payload.confirmed,true);assert.equal(payload.review_token,draft.review_token);assert.ok(draft.body);assert.equal(draft.status,'prepared');sends++;
        draft.status=loseSend?'sending':'sent';draft.can_edit=false;syncAction();
        if(loseSend){loseSend=false;return fail(503,'Gmail has not confirmed this send yet.');}
      }else if(payload.action==='review'){
        // A read does not make a queued draft, ambiguous send, or model result complete.
      }else if(payload.action==='discard'){draft.status='discarded';syncAction();}
      else assert.fail('Unexpected email composer action '+payload.action);
      let response={draft:publicDraft(draft)};
      if(payload.action==='review'&&transformReview){const change=transformReview;transformReview=null;response=change(response);}
      return ok(response);
    }
    if(path==='/api/chat.php'){
      if(payload.action==='load')return ok({conversation_id:payload.conversation_id,messages:payload.conversation_id===42?projectMessages():[]});
      if(payload.action==='messages_after')return ok({conversation_id:payload.conversation_id,messages:payload.conversation_id===42?projectMessages().filter(row=>row.id>Number(payload.after_id||0)):[]});
      if(payload.action==='task.route')return ok({route:'chat'});
      assert.notEqual(payload.action,'send','Preparing or sending an email must not send the owner’s separate Chat draft.');
    }
    return ok({items:[],updates:[],conversations:[]});
  });
  function emailMessage(){return {subject:card.subject,from:card.from,body:card.selected_text||card.extracted_text,capture_source:'ab'.repeat(100),
    display:{version:1,html:'<style>body{font:18px/1.6 Arial;padding:8px}p{margin:0 0 28px}</style><p id="selected">'+selected+'</p><p>Unselected private footer.</p>',remote_images:0}};}
  async function boot(){
    await page.goto('https://capture-reply.test/');
    await page.evaluate(policy=>{
      window.STONEFELLOW_CHAT={userId:1,agentId:7,endpoint:'/api/chat.php',csrf:'fixture',initialView:'chat',initialConversationId:42,workingAttentionBinding:'capture-reply-fixture'};
      window.VP3_CHAT_EMAIL_V1={ownerKey:'1',agentId:7,csrf:'fixture',endpoint:'/api/chat-email-v1.php',captureEndpoint:'/api/gmail-email-capture-v1.php'};
      window.VP3SpecialistManagement={snapshot:()=>({state:{specialists:[{id:'annotation',allowed:policy},{id:'gmail',allowed:policy}]}})};
      document.getElementById('closeSourceEmail').addEventListener('click',()=>document.getElementById('sourceEmail').close());
    },policy);
    for(const content of styles)await page.addStyleTag({content});for(const content of scripts)await page.addScriptTag({content});
    await page.waitForFunction(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87?.isReady());
  }
  if(saved)publish();await boot();
  async function showSelection(){
    await page.evaluate(message=>{const modal=document.getElementById('sourceEmail');modal.showModal();VP3GmailEmailDisplayV1.mount(document.getElementById('email'),message);},emailMessage());
    const target=page.frameLocator('#sourceEmail iframe').locator('#selected');await target.waitFor();
    await target.evaluate(el=>{const range=el.ownerDocument.createRange();range.selectNodeContents(el);const selection=el.ownerDocument.getSelection();selection.removeAllRanges();selection.addRange(range);});
    await target.click({button:'right'});await page.getByRole('menu',{name:'Selected email actions'}).waitFor();
  }
  return {page,errors,requests,drafts,attempts,card:cardValue,reply:()=>publicDraft(reply),writes:()=>writes,sends:()=>sends,reload:boot,showSelection,
    publish:async()=>{const value=publish();await page.evaluate(value=>window.STONEFELLOW_CHAT_CONTINUITY_V87.refreshGmailCaptureCard(value,42,value.chat_message_id),value);},
    deferPrepare:()=>prepareGate=gate(),deferCanonical:()=>canonicalGate=gate(),deferWrite:()=>advanceGate=gate(),deferCardRead:()=>cardReadGate=gate(),failCardRead:()=>{cardReadFailure=true;},
    losePrepare:()=>{losePrepare=true;},failBeforePrepare:()=>{failBeforePrepare=true;},loseSend:()=>{loseSend=true;},alterPrepare:change=>{transformPrepare=change;},alterGet:change=>{transformGet=change;},alterReview:change=>{transformReview=change;},
    revoke:(status=403)=>{sourceStatus=status;card={capture_id:captureId,id:captureId,source_revision:sourceRevision,owner_user_id:1,agent_id:7,conversation_id:42,chat_message_id:card.chat_message_id,available:false,actions:[]};},
    confirmSent:()=>{assert.ok(reply);reply.status='sent';reply.message_id='native_confirmed_message';syncAction();},
    changeCard:changes=>Object.assign(card,changes)};
}

const cardSelector=`#chatThread [data-gmail-capture-card="${captureId}"]`;
const prep=page=>page.getByRole('dialog',{name:'Draft reply about this capture',exact:true});
const editor=page=>page.locator('.vp3-email-compose').filter({visible:true});
async function openCardReply(f){await f.page.locator(cardSelector).getByRole('button',{name:'Draft reply about this capture',exact:true}).click();await prep(f.page).waitFor();}
async function prepare(f,instruction=direction){await prep(f.page).getByLabel('Reply direction (optional)',{exact:true}).fill(instruction);await prep(f.page).getByRole('button',{name:'Prepare reply draft',exact:true}).click();}
async function readyDraft(f){await editor(f.page).getByLabel('Message',{exact:true}).waitFor();await f.page.waitForFunction(expected=>[...document.querySelectorAll('.vp3-email-compose textarea')].some(el=>el.value===expected),generated);}

try{
  const selection=await fixture(),sp=selection.page;
  await check('the selection menu prepares a source-bound reply while preserving an unrelated Chat draft',async()=>{
    await sp.getByLabel('Chat draft').fill('Keep my unfinished Agent request.');await selection.showSelection();
    await sp.getByRole('menuitem',{name:'Draft reply about this capture',exact:true}).click();
    await prep(sp).getByRole('button',{name:'Prepare reply draft',exact:true}).waitFor();
    assert.match(await prep(sp).locator('.vp3-email-capture-context').innerText(),/revised proposal/);
    assert.equal(await prep(sp).getByLabel('Reply direction (optional)',{exact:true}).getAttribute('maxlength'),'600');
    assert.equal(selection.writes(),0);assert.equal(selection.sends(),0);
    await prepare(selection);await readyDraft(selection);
    assert.equal(selection.drafts.size,1);assert.equal(selection.writes(),1);assert.equal(selection.sends(),0);
    assert.equal(await sp.getByLabel('Chat draft').inputValue(),'Keep my unfinished Agent request.');
    assert.equal(await editor(sp).getByLabel('To',{exact:true}).inputValue(),'alex@example.test');
    assert.equal(await editor(sp).getByLabel('To',{exact:true}).isEditable(),false);
    assert.equal(await editor(sp).getByLabel('Subject',{exact:true}).inputValue(),'Re: Project proposal');
    assert.equal(await sp.locator(cardSelector).count(),1);assert.equal(await sp.evaluate(()=>window.captureReplyInjected),undefined);
    assert.equal(selection.requests.filter(r=>r.action==='analyze').length,0);
  });
  await check('native editing refreshes the same source card without switching the email canvas or changing Chat text',async()=>{
    await editor(sp).getByLabel('Message',{exact:true}).fill('My exact reply after reviewing the selected passage.');
    const reads=selection.requests.filter(r=>r.action==='chat_card').length;
    await editor(sp).getByRole('button',{name:'Save draft',exact:true}).click();await editor(sp).getByText('Draft saved in this Chat.',{exact:true}).waitFor();
    await sp.waitForFunction(()=>document.querySelector('#chatThread')?.dataset.view==='email');
    await sp.waitForTimeout(100);
    assert.equal(selection.reply().body,'My exact reply after reviewing the selected passage.');
    assert.ok(selection.requests.filter(r=>r.action==='chat_card').length>reads,'The native save event rereads the authoritative card.');
    assert.equal(await sp.locator(cardSelector).count(),1);assert.equal(await sp.getByLabel('Chat draft').inputValue(),'Keep my unfinished Agent request.');
    assert.equal(await editor(sp).getByLabel('Message',{exact:true}).inputValue(),selection.reply().body);
  });
  await check('saved card reopens the same native reply and keeps unsaved edits to that reply',async()=>{
    await editor(sp).getByLabel('Message',{exact:true}).fill('Keep these unsaved edits in the same reply.');
    const before=selection.requests.filter(r=>r.action==='reply_prepare').length;
    const result=await sp.evaluate(card=>window.VP3GmailEmailCaptureV1.openReplyDraft(card.actions.find(action=>action.kind==='reply'),card),selection.card());
    assert.equal(result,true);assert.equal(await editor(sp).getByLabel('Message',{exact:true}).inputValue(),'Keep these unsaved edits in the same reply.');
    assert.equal(selection.requests.filter(r=>r.action==='reply_prepare').length,before);assert.equal(selection.writes(),1);
    await editor(sp).getByRole('button',{name:'Save draft',exact:true}).click();await editor(sp).getByText('Draft saved in this Chat.',{exact:true}).waitFor();
    await editor(sp).getByRole('button',{name:'Close',exact:true}).click();await openCardReply(selection);
    await prep(sp).getByRole('button',{name:'Open saved reply',exact:true}).waitFor();
    assert.equal(await prep(sp).getByLabel('Reply direction (optional)',{exact:true}).isDisabled(),true);
    await prep(sp).getByRole('button',{name:'Open saved reply',exact:true}).click();await editor(sp).getByLabel('Message',{exact:true}).waitFor();
    assert.equal(await editor(sp).getByLabel('Message',{exact:true}).inputValue(),'Keep these unsaved edits in the same reply.');
    assert.equal(selection.drafts.size,1);assert.equal(selection.writes(),1);
  });
  await check('only explicit native Send produces a sent source-card result, once',async()=>{
    assert.equal(selection.sends(),0);
    await editor(sp).getByRole('button',{name:'Send',exact:true}).evaluate(el=>{el.click();el.click();});
    await editor(sp).getByText('Gmail confirmed your email was sent.',{exact:true}).waitFor();
    await sp.waitForFunction(id=>document.querySelector(`[data-gmail-capture-card="${id}"]`)?.textContent.includes('Reply sent'),captureId);
    assert.equal(selection.sends(),1);assert.equal(selection.drafts.size,1);assert.equal(await sp.locator(cardSelector).count(),1);
    assert.equal(await sp.getByLabel('Chat draft').inputValue(),'Keep my unfinished Agent request.');
  });
  await check('reload restores the real sent reply result and opening it does not create another draft or model request',async()=>{
    await selection.reload();await sp.locator(cardSelector).waitFor();
    assert.match(await sp.locator(cardSelector).innerText(),/Reply sent/);
    const before=selection.requests.filter(r=>r.action==='reply_prepare').length;
    await sp.locator(cardSelector).getByRole('button',{name:/^(View sent reply|Open reply)$/}).click();
    await editor(sp).getByText('Gmail confirmed your email was sent.',{exact:true}).waitFor();
    assert.equal(selection.requests.filter(r=>r.action==='reply_prepare').length,before);assert.equal(selection.writes(),1);assert.equal(selection.sends(),1);
  });

  const manual=await fixture({saved:true,policy:false}),mp=manual.page;
  await check('disabled AI drafting still offers one editable manual reply through the existing composer',async()=>{
    await openCardReply(manual);await prepare(manual,'');await editor(mp).getByLabel('Message',{exact:true}).waitFor();
    assert.equal(await editor(mp).getByLabel('Message',{exact:true}).inputValue(),'');assert.equal(manual.writes(),0);
    assert.equal(await editor(mp).getByRole('button',{name:'Send',exact:true}).isDisabled(),true);
    await editor(mp).getByLabel('Message',{exact:true}).fill('I wrote this reply myself. December 12 works.');
    await editor(mp).getByRole('button',{name:'Save draft',exact:true}).click();await editor(mp).getByText('Draft saved in this Chat.',{exact:true}).waitFor();
    await editor(mp).getByRole('button',{name:'Send',exact:true}).click();await editor(mp).getByText('Gmail confirmed your email was sent.',{exact:true}).waitFor();
    assert.equal(manual.sends(),1);assert.equal(manual.writes(),0);assert.equal(manual.requests.filter(r=>r.action==='analyze').length,0);
  });
  const photo=await fixture({saved:true,image:true}),pp=photo.page;
  await check('a saved image capture reuses its readable OCR and interpretation without another analysis',async()=>{
    await openCardReply(photo);await prep(pp).locator('summary').filter({hasText:'Text read from the captured area'}).click();
    assert.match(await prep(pp).innerText(),/Side profile and rear view/);
    await prepare(photo,'Confirm the image delivery date.');await readyDraft(photo);
    assert.equal(photo.requests.filter(r=>r.action==='analyze').length,0);assert.equal(photo.writes(),1);assert.equal(photo.drafts.size,1);
  });

  const dirty=await fixture({saved:true}),dp=dirty.page;
  await check('a different unsaved native email editor blocks preparation without consuming AI or overwriting its body',async()=>{
    assert.equal(await dp.evaluate(()=>window.VP3EmailComposerV1.openCompose({surface:'canvas'})),true);
    await editor(dp).getByLabel('Message',{exact:true}).fill('Keep my other unsaved email body.');
    await dp.evaluate(card=>window.VP3GmailEmailCaptureV1.openReply(card),dirty.card());await prep(dp).waitFor();
    const prepareButton=prep(dp).getByRole('button',{name:'Prepare reply draft',exact:true});await prepareButton.waitFor();
    assert.equal(await prepareButton.isDisabled(),true);assert.equal(dirty.requests.filter(r=>r.action==='reply_prepare').length,0);assert.equal(dirty.writes(),0);
    await prep(dp).getByRole('button',{name:'Return to current email',exact:true}).click();
    assert.equal(await editor(dp).getByLabel('Message',{exact:true}).inputValue(),'Keep my other unsaved email body.');
  });
  for(const kind of ['Agent instructions','image description']){
    const auxiliary=await fixture({saved:true}),ap=auxiliary.page;
    await check('unsubmitted '+kind+' in a different email editor are preserved before capture reply preparation',async()=>{
      assert.equal(await ap.evaluate(()=>window.VP3EmailComposerV1.openCompose({surface:'canvas'})),true);
      const label=kind==='Agent instructions'?'Instructions':'Image description';
      if(kind==='Agent instructions')await editor(ap).locator('summary').filter({hasText:'Ask the Agent'}).click();
      else await editor(ap).getByRole('button',{name:'Generate image',exact:true}).first().click();
      const typed='Keep these unsubmitted '+kind+' for my other email.';await editor(ap).getByLabel(label,{exact:true}).fill(typed);
      await ap.evaluate(card=>window.VP3GmailEmailCaptureV1.openReply(card),auxiliary.card());await prep(ap).waitFor();
      assert.equal(await prep(ap).getByRole('button',{name:'Prepare reply draft',exact:true}).isDisabled(),true);
      assert.equal(auxiliary.requests.filter(r=>r.action==='reply_prepare').length,0);assert.equal(auxiliary.writes(),0);
      await prep(ap).getByRole('button',{name:'Return to current email',exact:true}).click();assert.equal(await editor(ap).getByLabel(label,{exact:true}).inputValue(),typed);
      assert.deepEqual(auxiliary.errors,[]);
    });
    await ap.close();
  }

  const cancelled=await fixture({saved:true}),cp=cancelled.page;
  await check('closing preparation while its response is pending does not reopen or start the native writer',async()=>{
    await openCardReply(cancelled);const pending=cancelled.deferPrepare();await prepare(cancelled);await pending.entered;
    await prep(cp).getByRole('button',{name:'Close reply preparation',exact:true}).click();pending.release();await cp.waitForTimeout(100);
    assert.equal(await prep(cp).count(),0);assert.equal(await editor(cp).count(),0);assert.equal(cancelled.writes(),0);assert.equal(cancelled.sends(),0);
    await openCardReply(cancelled);await prep(cp).getByRole('button',{name:'Open saved reply',exact:true}).waitFor();
    await prep(cp).getByRole('button',{name:'Open saved reply',exact:true}).click();await readyDraft(cancelled);
    assert.equal(cancelled.drafts.size,1);assert.equal(cancelled.writes(),1);assert.equal(cancelled.requests.filter(r=>r.action==='reply_prepare').length,1);
  });
  const canonical=await fixture(),cap=canonical.page;
  await check('cancelling while the selection becomes a canonical source cannot reopen reply preparation or start inference',async()=>{
    const pending=canonical.deferCanonical();await canonical.showSelection();await cap.getByRole('menuitem',{name:'Draft reply about this capture',exact:true}).click();await pending.entered;
    await prep(cap).getByRole('button',{name:'Close reply preparation',exact:true}).click();pending.release();await cap.waitForTimeout(100);
    assert.equal(await prep(cap).count(),0);assert.equal(await editor(cap).count(),0);assert.equal(canonical.drafts.size,0);assert.equal(canonical.writes(),0);
    assert.equal(canonical.requests.filter(r=>r.action==='reply_prepare').length,0);assert.equal(canonical.requests.filter(r=>r.action==='analyze').length,0);
  });
  const late=await fixture({saved:true}),lp=late.page;
  await check('a late reply preparation response cannot switch a new Chat or expose the old source',async()=>{
    await openCardReply(late);const pending=late.deferPrepare();await prepare(late);await pending.entered;
    await lp.evaluate(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87.openConversation(43));pending.release();await lp.waitForTimeout(100);
    assert.equal(await lp.evaluate(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87.conversationId()),43);
    assert.equal(await prep(lp).count(),0);assert.equal(await editor(lp).count(),0);assert.equal(late.writes(),0);assert.equal(await lp.locator(cardSelector).count(),0);
  });
  const interrupted=await fixture({saved:true}),ip=interrupted.page;
  await check('an interrupted preparation is recovered after reload using the one native draft without a second prepare',async()=>{
    await openCardReply(interrupted);interrupted.losePrepare();await prepare(interrupted);
    await prep(ip).getByRole('button',{name:'Check saved reply',exact:true}).waitFor();assert.equal(interrupted.drafts.size,1);assert.equal(interrupted.writes(),0);
    await prep(ip).getByRole('button',{name:'Close reply preparation',exact:true}).click();await interrupted.reload();await openCardReply(interrupted);
    await prep(ip).getByRole('button',{name:'Open saved reply',exact:true}).waitFor();await prep(ip).getByRole('button',{name:'Open saved reply',exact:true}).click();await readyDraft(interrupted);
    assert.equal(interrupted.drafts.size,1);assert.equal(interrupted.writes(),1);assert.equal(interrupted.requests.filter(r=>r.action==='reply_prepare').length,1);
  });
  const retried=await fixture({saved:true}),rtp=retried.page;
  await check('a preparation interrupted before commit retains its reviewed direction and request identity across reload and retry',async()=>{
    await openCardReply(retried);retried.failBeforePrepare();await prepare(retried);
    await prep(rtp).getByRole('button',{name:'Check saved reply',exact:true}).waitFor();assert.equal(retried.drafts.size,0);assert.equal(retried.writes(),0);
    const first=retried.requests.find(r=>r.action==='reply_prepare');await prep(rtp).getByRole('button',{name:'Close reply preparation',exact:true}).click();
    await retried.reload();await openCardReply(retried);await prep(rtp).getByRole('button',{name:'Retry preparation',exact:true}).waitFor();
    assert.equal(await prep(rtp).getByLabel('Reply direction (optional)',{exact:true}).inputValue(),direction);
    assert.equal(await prep(rtp).getByLabel('Reply direction (optional)',{exact:true}).isDisabled(),true);
    await prep(rtp).getByRole('button',{name:'Retry preparation',exact:true}).click();await readyDraft(retried);
    const retry=retried.requests.filter(r=>r.action==='reply_prepare').at(-1);assert.equal(retry.request_id,first.request_id);assert.equal(retry.instruction,first.instruction);assert.equal(retry.source_revision,first.source_revision);
    assert.equal(retried.drafts.size,1);assert.equal(retried.writes(),1);assert.equal(retried.sends(),0);
  });
  const uncertain=await fixture({saved:true}),up=uncertain.page;
  await check('an ambiguous native send stays unconfirmed until a native status read confirms the same delivery',async()=>{
    await openCardReply(uncertain);await prepare(uncertain);await readyDraft(uncertain);uncertain.loseSend();
    await editor(up).getByRole('button',{name:'Send',exact:true}).click();await editor(up).getByRole('button',{name:'Check send status',exact:true}).waitFor();
    assert.equal(uncertain.sends(),1);assert.equal(uncertain.reply().status,'sending');assert.doesNotMatch(await up.locator(cardSelector).textContent(),/Gmail confirmed your email was sent/);
    uncertain.confirmSent();await editor(up).getByRole('button',{name:'Check send status',exact:true}).click();await editor(up).getByText('Gmail confirmed your email was sent.',{exact:true}).waitFor();
    await up.waitForFunction(id=>document.querySelector(`[data-gmail-capture-card="${id}"]`)?.textContent.includes('Reply sent'),captureId);
    assert.equal(uncertain.sends(),1);assert.equal(uncertain.drafts.size,1);
  });

  for(const [name,change] of [
    ['other private Chat',value=>({...value,card:{...value.card,conversation_id:43}})],
    ['different reviewed source revision',value=>({...value,card:{...value.card,source_revision:'f'.repeat(64)}})],
    ['unmatched draft action',value=>({...value,draft:{...value.draft,id:'c'.repeat(32)}})],
    ['foreign native draft binding',value=>({...value,draft:{...value.draft,gmail_capture_reply_v1:{...value.draft.gmail_capture_reply_v1,owner_user_id:2}}})],
    ['mismatched canonical card message',value=>({...value,chat_message_id:value.chat_message_id+1})],
    ['unavailable captured source',value=>({...value,card:{...value.card,available:false}})]
  ]){
    const bad=await fixture({saved:true}),bp=bad.page;
    await check(name+' response cannot open the email editor or spend a model call',async()=>{
      await openCardReply(bad);bad.alterPrepare(change);await prepare(bad);
      await prep(bp).getByRole('button',{name:'Check saved reply',exact:true}).waitFor();
      assert.equal(await editor(bp).count(),0);assert.equal(bad.writes(),0);assert.equal(bad.sends(),0);
    });
    await bp.close();
  }
  for(const kind of ['foreign','missing']){
    const native=await fixture({saved:true}),np=native.page;
    await check('a '+kind+' native review binding is rejected even after capture preparation returned a valid proof',async()=>{
      await openCardReply(native);native.alterReview(value=>{
        value.draft.body='FOREIGN_NATIVE_DRAFT_SENTINEL';
        if(kind==='foreign')value.draft.gmail_capture_reply_v1.owner_user_id=2;else delete value.draft.gmail_capture_reply_v1;
        return value;
      });
      await prepare(native);
      await np.waitForFunction(()=>document.querySelector('.vp3-email-compose-notice')?.textContent.includes('no longer matches its saved email capture'));
      assert.equal(native.writes(),0);assert.equal(native.sends(),0);
      assert.equal(await np.locator('.vp3-email-compose textarea').evaluateAll(nodes=>nodes.some(node=>node.value.includes('FOREIGN_NATIVE_DRAFT_SENTINEL'))),false);
      assert.doesNotMatch(await np.locator('#chatThread').textContent(),/FOREIGN_NATIVE_DRAFT_SENTINEL/);assert.deepEqual(native.errors,[]);
    });
    await np.close();
  }
  const revoked=await fixture({saved:true}),rp=revoked.page;
  await check('revoked source access cannot prepare a reply and removes stale source details on refresh',async()=>{
    await openCardReply(revoked);revoked.revoke();await prepare(revoked);await prep(rp).getByText('The captured email source is no longer available.',{exact:true}).waitFor();
    assert.equal(revoked.drafts.size,0);assert.equal(revoked.writes(),0);assert.equal(revoked.sends(),0);
    await prep(rp).getByRole('button',{name:'Close reply preparation',exact:true}).click();await rp.locator(cardSelector).getByRole('button',{name:'Refresh results',exact:true}).click();
    await rp.waitForFunction(id=>document.querySelector(`[data-gmail-capture-card="${id}"]`)?.textContent.includes('no longer available'),captureId);
    assert.doesNotMatch(await rp.locator(cardSelector).innerText(),/Please confirm whether|Ask which sample images/);
  });
  const denied=await fixture({saved:true}),dn=denied.page;
  await check('an authoritative denied native projection scrubs an already-open reply while preserving the separate Chat draft',async()=>{
    await dn.getByLabel('Chat draft').fill('Keep this separate owner Chat draft.');await openCardReply(denied);await prepare(denied);await readyDraft(denied);
    denied.alterReview(value=>{
      delete value.draft.gmail_capture_reply_v1;
      Object.assign(value.draft,{capture_source_changed:true,connection_changed:true,can_edit:false,can_send:false,can_open_source:false,
        body:'STALE_PRIVATE_REPLY_MUST_BE_REMOVED',subject:'STALE_PRIVATE_SUBJECT',to:'stale-private@example.test'});
      return value;
    });
    await editor(dn).getByRole('button',{name:'Reload saved draft',exact:true}).click();
    await editor(dn).getByText('This capture or its email access changed. Return to the capture before reviewing this reply.',{exact:true}).waitFor();
    for(const label of ['To','Subject','Message'])assert.equal(await editor(dn).getByLabel(label,{exact:true}).inputValue(),'');
    assert.equal(await editor(dn).getByRole('button',{name:'Send',exact:true}).isDisabled(),true);
    assert.equal(await editor(dn).getByRole('button',{name:'Save draft',exact:true}).isDisabled(),true);
    assert.equal(await dn.getByLabel('Chat draft').inputValue(),'Keep this separate owner Chat draft.');assert.equal(denied.writes(),1);assert.equal(denied.sends(),0);
    assert.doesNotMatch(await editor(dn).textContent(),/STALE_PRIVATE/);
  });
  const events=await fixture({saved:true}),ep=events.page;
  await check('native reply outcome events ignore foreign scope and unrelated drafts and read real status instead of event claims',async()=>{
    await openCardReply(events);await prepare(events);await readyDraft(events);await ep.waitForTimeout(350);
    const count=events.requests.filter(r=>r.action==='chat_card').length;
    const identity={owner_key:'1',agent_id:7,conversation_id:42,draft_id:replyId};
    for(const change of [{owner_key:'2'},{agent_id:8},{conversation_id:43},{draft_id:'f'.repeat(32)},{draft_id:3}]){
      await ep.evaluate(detail=>dispatchEvent(new CustomEvent('vp3:chat-email-draft-outcome',{detail})),{...identity,...change});
    }
    await ep.waitForTimeout(250);assert.equal(events.requests.filter(r=>r.action==='chat_card').length,count);
    await ep.evaluate(detail=>dispatchEvent(new CustomEvent('vp3:chat-email-draft-outcome',{detail})),{...identity,status:'sent',body:'FORGED_EVENT_REPLY'});
    await ep.waitForTimeout(250);assert.equal(events.requests.filter(r=>r.action==='chat_card').length,count+1);
    assert.doesNotMatch(await ep.locator(cardSelector).textContent(),/Reply sent|FORGED_EVENT_REPLY/);assert.match(await ep.locator(cardSelector).textContent(),/Reply draft ready/);
  });
  await check('explicit native AI revision refreshes the same card while retaining the active email canvas and separate Chat draft',async()=>{
    await ep.getByLabel('Chat draft').fill('Keep this separate Chat instruction.');
    await editor(ep).getByLabel('Message',{exact:true}).fill('My saved wording before an explicit revision.');
    await editor(ep).getByRole('button',{name:'Save draft',exact:true}).click();await editor(ep).getByText('Draft saved in this Chat.',{exact:true}).waitFor();
    const before=events.writes();await editor(ep).locator('summary').filter({hasText:'Ask the Agent'}).click();
    await editor(ep).getByLabel('Instructions',{exact:true}).fill('Make the greeting warmer.');await editor(ep).getByRole('button',{name:'Revise with Agent',exact:true}).click();await readyDraft(events);
    assert.equal(events.writes(),before+1);assert.equal(await ep.locator(cardSelector).count(),1);assert.equal(await ep.locator('#chatThread').getAttribute('data-view'),'email');
    assert.equal(await ep.getByLabel('Chat draft').inputValue(),'Keep this separate Chat instruction.');assert.equal(events.sends(),0);
  });
  await check('a failed status refresh offers Refresh results without overwriting native email edits or changing its canvas',async()=>{
    await ep.waitForTimeout(350);await editor(ep).getByLabel('Message',{exact:true}).fill('Keep these new unsaved email edits.');events.failCardRead();
    await ep.evaluate(detail=>dispatchEvent(new CustomEvent('vp3:chat-email-draft-outcome',{detail})),{owner_key:'1',agent_id:7,conversation_id:42,draft_id:replyId});
    await ep.waitForFunction(()=>Boolean(document.querySelector('[data-gmail-capture-refresh-notice]')));
    assert.equal(await editor(ep).getByLabel('Message',{exact:true}).inputValue(),'Keep these new unsaved email edits.');assert.equal(await ep.locator('#chatThread').getAttribute('data-view'),'email');
    assert.match(await ep.locator('[data-gmail-capture-refresh-notice]').textContent(),/Refresh results/);
  });
  await check('an outcome refresh delayed across a Chat switch cannot insert the old source into the new conversation',async()=>{
    const pending=events.deferCardRead();await ep.evaluate(detail=>dispatchEvent(new CustomEvent('vp3:chat-email-draft-outcome',{detail})),{owner_key:'1',agent_id:7,conversation_id:42,draft_id:replyId});await pending.entered;
    await ep.evaluate(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87.openConversation(43));pending.release();await ep.waitForTimeout(100);
    assert.equal(await ep.evaluate(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87.conversationId()),43);assert.equal(await ep.locator(cardSelector).count(),0);
    assert.doesNotMatch(await ep.locator('#chatThread').textContent(),/revised proposal|FORGED_EVENT_REPLY/);
  });
  const phone=await fixture({saved:true,viewport:{width:390,height:844}}),fp=phone.page;
  await check('reply direction, source preview, native editor and source card fit a phone viewport',async()=>{
    await openCardReply(phone);await prep(fp).getByLabel('Reply direction (optional)',{exact:true}).fill('Please confirm the date and ask about the images.');
    const fits=async locator=>{const box=await locator.boundingBox();assert.ok(box&&box.x>=-1&&box.x+box.width<=391);assert.equal(await locator.evaluate(el=>el.scrollWidth<=el.clientWidth+1),true);};
    await fits(prep(fp));
    if(process.env.VP3_GMAIL_CAPTURE_REPLY_SCREENSHOTS){await fs.mkdir(process.env.VP3_GMAIL_CAPTURE_REPLY_SCREENSHOTS,{recursive:true});await fp.screenshot({path:process.env.VP3_GMAIL_CAPTURE_REPLY_SCREENSHOTS+'/capture-reply-phone-preview.png',fullPage:true});}
    await prep(fp).getByRole('button',{name:'Prepare reply draft',exact:true}).click();await readyDraft(phone);await fits(editor(fp));
    assert.equal(await fp.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),true);
    if(process.env.VP3_GMAIL_CAPTURE_REPLY_SCREENSHOTS)await fp.screenshot({path:process.env.VP3_GMAIL_CAPTURE_REPLY_SCREENSHOTS+'/capture-reply-phone-editor.png',fullPage:true});
    await editor(fp).getByRole('button',{name:'Close',exact:true}).click();await fits(fp.locator(cardSelector));
  });
  for(const f of [selection,manual,photo,dirty,cancelled,canonical,late,interrupted,retried,uncertain,revoked,denied,events,phone])assert.deepEqual(f.errors,[],'No production browser errors');
}finally{await browser.close();}
console.log('PASS '+checks+' Gmail capture reply browser workflows');
