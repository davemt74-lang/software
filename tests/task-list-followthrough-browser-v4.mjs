async function options(row){
  await row.locator('.list-options-button').click();
  await row.getByRole('dialog').waitFor();
}
import assert from 'node:assert/strict';
import fs from 'node:fs';
import {execFileSync} from 'node:child_process';
import {chromium} from 'playwright';
import {taskControlsServer} from './fixtures/task-controls-http-v1.mjs';
import {taskDailyPage} from './fixtures/task-daily-page-v2.mjs';
const server=await taskControlsServer({followthrough:true});taskDailyPage(server);let checks=0;
const browser=await chromium.launch({headless:true,args:['--no-sandbox'],...(process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH?{executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH}:{})});
const ck=(ok,why)=>{assert.ok(ok,why);checks++;console.log('PASS '+why);};
const common={csrf_token:'fixture',owner_key:'1',agent_id:7,conversation_id:10};
async function post(data){const r=await fetch(server.base+'/api/agent-task-controls-v1.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({...common,...data})});const j=await r.json();assert.equal(r.status,200,JSON.stringify(j));return j;}
const voice=`window.fakeVoice={active:null,aborts:0};class Recognizer{start(){fakeVoice.active=this;this.onstart?.();}abort(){fakeVoice.aborts++;this.onend?.();}}window.SpeechRecognition=Recognizer;window.emitVoice=text=>{const r=fakeVoice.active;r?.onresult?.({resultIndex:0,results:[Object.assign([{transcript:text}],{isFinal:true})]});r?.onend?.();};`;
const html=`<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>body{font:16px system-ui;margin:0;padding:12px}button,input,select,textarea{font:inherit}button{padding:8px}</style><style>${fs.readFileSync('phone-location-v1.css','utf8')}</style><button role="tab" id="phone-tab-requests" onclick="document.getElementById('phone-requests').hidden=false">Requests</button><button role="tab" id="phone-tab-location" onclick="document.getElementById('phone-requests').hidden=true">Location</button><section id="phone-requests"><section id="phone-shared-task-lists" class="phone-shared-lists-v3"></section></section><script>${voice}</script>${['voice-lease-v122.js','task-controls-voice-v1.js','phone-task-lists-v3.js'].map(f=>'<script>'+fs.readFileSync(f,'utf8')+'</script>').join('')}<script>const letter=new URLSearchParams(location.search).get('phone');window.lists=VP3PhoneTaskListsV3({request:async(action,data)=>{const r=await fetch('/api/phone-location-v1.php',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','X-VP3-Phone':'1'},body:JSON.stringify({action,...data})});const d=await r.json();if(!r.ok)throw Object.assign(Error(d.error),{status:r.status});return d;}});lists.bind({id:letter.repeat(32),generation:1,status:'approved'},true);</script></html>`;
fs.writeFileSync(server.tmp+'/phone-ft.html',html);
async function phonePage(letter,viewport){const page=await browser.newPage({viewport});page.setDefaultTimeout(12000);await page.context().addCookies([{name:'vp3_phone_device_v1',value:letter.repeat(43),url:server.base+'/api/phone-location-v1.php',httpOnly:true,sameSite:'Strict'}]);await page.goto(server.base+'/phone-ft.html?phone='+letter);return page;}
// Run the actual Chat composer, stylesheet, history navigation and decision binding.
const ownerScripts=['task-workspace-v1.js','task-chat-actions-v1.js','chat.js','chat-needs-answer-v1.js'];
const tray=fs.readFileSync('chat.php','utf8').match(/<div id="chatNeedsAnswer".*?<\/div>/)[0];
fs.writeFileSync(server.tmp+'/owner.html',`<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
  <div class="chat-app"><aside class="chat-sidebar"><button id="newChatButton">New Chat</button><div id="chatHistory"></div></aside>
  <main class="chat-main"><header class="chat-topbar">Agent Chat</header><section class="chat-thread" id="chatThread"><div id="chatWelcome" hidden></div></section>
  <div class="chat-composer-shell" id="chatComposerShell">${tray}<form class="chat-composer" id="chatForm"><textarea id="chatInput"></textarea>
  <button id="sendChatButton">Send</button></form></div></main></div><link rel="stylesheet" href="/chat.css">
  <script>window.STONEFELLOW_CHAT={userId:1,agentId:7,workingAttentionBinding:'fixture',endpoint:'/fixture-history',csrf:'fixture',initialView:'chat',initialConversationId:91};
  window.VP3_ORB_CONFIG={ownerKey:'1',agentId:7,workingAttentionBinding:'fixture',csrf:'fixture',taskControlsEndpoint:'/api/agent-task-controls-v1.php'};</script>
  ${ownerScripts.map(file=>'<script src="/'+file+'"></script>').join('')}`);
for(const file of ['chat.css',...ownerScripts])fs.copyFileSync(file,server.tmp+'/'+file);
async function ownerPage(viewport,saved){
  const owner=await browser.newPage({viewport});
  await owner.route('**/fixture-history',route=>{
    const body=route.request().postDataJSON();
    const original=body.conversation_id===Number(saved.conversation_id)&&body.source_message_id===Number(saved.id);
    return route.fulfill({json:{ok:true,conversations:[],updates:[],messages:body.action==='load'&&original?[{...saved,role:'assistant',message:'A shopper is asking about a replacement.'}]:[]}});
  });
  await owner.goto(server.base+'/owner.html');
  return owner;
}
try{
 for(const viewport of [{width:1280,height:900},{width:390,height:844}]){
  const suffix=String(viewport.width),list=(await post({action:'save',kind:'list',title:'Shared shift '+suffix,request_id:crypto.randomUUID()})).record;
  const task=(await post({action:'save',kind:'task',title:'Prep '+suffix,notes:'Secret recipe '+suffix,list_id:list.id,request_id:crypto.randomUUID()})).record;
  const share=await post({action:'share_read',id:list.id});await post({action:'share_save',id:list.id,revision:share.record.revision,shares:share.devices.map(d=>({device_id:d.id,fingerprint:d.fingerprint,expected_revision:d.revision,enabled:true,can_check:true,can_add:true})),request_id:crypto.randomUUID()});
  const page=await browser.newPage({viewport});page.setDefaultTimeout(12000);const errors=[];page.on('pageerror',e=>errors.push(e.message));
  await page.route('**/api/hub**',route=>route.fulfill({json:{ok:true,state:{contract:'vp3.agent.activity.v1',owner_user_id:1,agent_id:7,conversation_id:10,working_attention_binding:'fixture-binding',observed_at:new Date().toISOString(),agent_name:'Agent',poll_seconds:30,coverage:{},pages:Object.fromEntries(['tasks','lists','reminders'].map(k=>[k,{next_cursor:null}])),sections:['tasks','lists','reminders'].map(id=>({id,label:id,items:[]}))}}}));
  await page.goto(server.base+'/index.html');await page.addScriptTag({path:'task-chat-actions-v1.js'});
  await page.evaluate(()=>{
    const host=document.createElement('section');host.id='chatPhoneLists';document.body.append(host);
    window.phoneLists=window.VP3TaskWorkspaceV1.mount({host,scope:{owner:1,agent:7,cid:10},current:()=>true,listAlertsOnly:true});
  });
  const phoneLists=page.locator('#chatPhoneLists');
  await phoneLists.getByRole('button',{name:list.title,exact:true}).click();
  await phoneLists.getByLabel('Allow phone alerts for this list').check();
  await phoneLists.getByLabel('Quiet hours start').fill('21:15');
  await phoneLists.getByRole('button',{name:'Save follow-through settings'}).click();
  await phoneLists.getByText('List follow-through settings saved.',{exact:true}).waitFor();
  const savedAlerts=(await post({action:'list_followthrough_read',id:list.id})).settings;
  ck(Number(savedAlerts.alerts)===1&&savedAlerts.quiet_start==='21:15','Chat phone settings persist alerts and quiet hours '+suffix);
  await page.evaluate(()=>window.phoneLists.dispose());
  await page.evaluate(id=>{
    const message=document.createElement('article');document.body.append(message);
    window.VP3TaskChatActionsV1.bind(message,{tool_receipt:{capability:'tasks.lists',operation:'claim_status',status:'read_complete',record_id:id}},{current:()=>true});
  },list.id);
  await page.getByRole('button',{name:'Open list',exact:true}).click();
  const popup=page.locator('.vp3-chat-specialist-activity');
  await popup.locator('[data-task-record="task:'+task.id+'"]').waitFor();
  ck(await popup.getByText(list.title,{exact:true}).count()===1,'Chat opens the named checklist and its saved items '+suffix);
  await popup.getByRole('button',{name:'All lists',exact:true}).click();
  const settled=()=>page.waitForFunction(()=>{const n=document.querySelector('[data-task-workspace]');return n&&!n.hasAttribute('aria-busy')&&!/Loading|Saving/.test(n.querySelector('[role=status]')?.textContent||'');});
  await settled();await popup.getByRole('button',{name:'Lists',exact:true}).click();await popup.locator(`[data-task-record="list:${list.id}"]`).getByRole('button',{name:'Follow-through',exact:true}).click();await popup.getByRole('button',{name:'Save follow-through settings',exact:true}).waitFor();await settled();
  ck(await page.getByRole('dialog').count()===1,'assignment controls remain inside the one specialist popup '+suffix);
  await popup.getByLabel('Post specialist updates in this Chat',{exact:true}).check();await popup.getByLabel('Allow phone alerts for this list',{exact:true}).check();await popup.getByRole('button',{name:'Save follow-through settings',exact:true}).click();await settled();
  const entry=popup.locator(`[data-task-assignment="${task.id}"]`);await entry.getByLabel('Assign '+task.title,{exact:true}).selectOption({label:'Kitchen'});await entry.getByRole('button',{name:'Save assignment',exact:true}).click();await settled();
  ck((await post({action:'list_followthrough_read',id:list.id})).items[0].assignee==='Kitchen','owner popup saves a real selected-phone assignment '+suffix);
  const a=await phonePage('a',viewport),b=await phonePage('b',viewport);a.on('pageerror',e=>errors.push(e.message));b.on('pageerror',e=>errors.push(e.message));
  await a.getByRole('button',{name:'Open '+list.title,exact:true}).click();await b.getByRole('button',{name:'Open '+list.title,exact:true}).click();
  const ar=a.locator(`[data-shared-task="${task.id}"]`),br=b.locator(`[data-shared-task="${task.id}"]`);await options(ar);await ar.getByRole('button',{name:'I’ll get this',exact:true}).waitFor();await br.getByText(/Assigned to another phone/).waitFor();await a.getByRole('button',{name:'Close dialog',exact:true}).click();await options(br);
  ck(await br.getByRole('checkbox').isDisabled()&&await br.getByRole('button',{name:'Done',exact:true}).count()===0,'other phone sees assigned state without unauthorized response controls '+suffix);await b.getByRole('button',{name:'Close dialog',exact:true}).click();
  ck(!await a.locator('body').innerText().then(t=>t.includes('Secret recipe')),'phone UI excludes owner private task notes '+suffix);
  await a.getByRole('button',{name:'List settings',exact:true}).click();await a.getByLabel('Notify me about this shared list',{exact:true}).check();await a.getByRole('button',{name:'Save list alert preference',exact:true}).click();await a.getByText('List alerts requested.',{exact:false}).waitFor();
  ck(Number((await post({action:'list_followthrough_read',id:list.id})).settings.alerts)===1,'phone opt-in preserves owner list alert setting '+suffix);
  await options(ar);await ar.getByRole('button',{name:'I’ll get this',exact:true}).click();await ar.getByText(/in progress|in_progress/).waitFor();
  ck((await post({action:'read',kind:'task',id:task.id})).record.status==='in_progress','one-click claim persists canonical task state '+suffix);
  await a.getByRole('button',{name:'My items',exact:true}).click();
  await ar.getByText('Claimed by you',{exact:true}).waitFor();
  await a.getByRole('button',{name:'Available',exact:true}).click();
  await a.getByText('No open items are available.').waitFor();
  await a.getByRole('button',{name:'My items',exact:true}).click();
  await options(ar);await ar.getByRole('button',{name:'Release claim'}).click();
  await a.getByText('You have no open items on this list.').waitFor();
  await a.getByRole('button',{name:'Available',exact:true}).click();
  await options(ar);await ar.getByRole('button',{name:'I’ll get this'}).waitFor();await a.getByRole('button',{name:'Close dialog',exact:true}).click();
  await a.getByRole('button',{name:'All items',exact:true}).click();
  await a.reload();
  await a.getByRole('heading',{name:list.title,exact:true}).waitFor();
  await options(ar);ck(await ar.getByRole('button',{name:'I’ll get this'}).count()===1,'filtered release and last-list restoration work across reload '+suffix);
  await ar.getByRole('button',{name:'I’ll get this'}).waitFor();
  await b.getByRole('button',{name:'List settings',exact:true}).click();await b.getByRole('button',{name:'Refresh shared lists'}).click();
  const claimButton=row=>row.getByRole('button',{name:'I’ll get this',exact:true});
  await br.getByRole('checkbox').waitFor();await br.getByText('Assigned to another phone',{exact:false}).waitFor({state:'hidden'});
  await options(br);await claimButton(br).waitFor();
  await Promise.all([claimButton(ar).click(),claimButton(br).click()]);
  // Both pages must converge through the mutation responses, including the losing phone.
  await Promise.all([ar.getByText(/^Claimed by /).waitFor(),br.getByText(/^Claimed by /).waitFor()]);
  const aWon=await ar.getByText('Claimed by you',{exact:true}).count()>0;
  const winner=aWon?ar:br,loser=aWon?br:ar;
  ck(await loser.getByText(aWon?'Claimed by Kitchen':'Claimed by Shopping',{exact:true}).count()===1&&
    await loser.getByRole('button',{name:'Release claim'}).count()===0,'both phones agree on the first claimant '+suffix);
  await options(winner);await winner.getByRole('button',{name:'Release claim'}).click();
  await options(winner);await claimButton(winner).waitFor();await winner.getByRole('button',{name:'Close dialog'}).click();
  await a.getByRole('button',{name:'List settings',exact:true}).click();await a.getByRole('button',{name:'Refresh shared lists'}).click();
  // Opening Options cancels an in-flight list read. Wait for the released claim on this phone.
  await a.getByText('Refreshing shared lists…',{exact:true}).waitFor({state:'hidden'});
  await ar.getByText(/^Claimed by /).waitFor({state:'hidden'});
  await options(ar);await claimButton(ar).click();
  await ar.getByText('Claimed by you',{exact:true}).waitFor();
  let lost=true;const attempts=[];await a.route('**/api/phone-location-v1.php',async route=>{const input=route.request().postDataJSON();if(input.action==='task_list_reply'&&input.choice==='blocked'){attempts.push(input);if(lost){lost=false;await route.fetch();return route.fulfill({status:503,json:{error:'Saved acknowledgement interrupted'}});}}return route.continue();});
  await options(ar);await ar.getByRole('button',{name:'Blocked',exact:true}).click();await a.getByText('The change could not be confirmed.',{exact:false}).waitFor();await ar.getByRole('button',{name:'Blocked',exact:true}).click();await a.getByText('This response was already saved.',{exact:true}).waitFor();
  ck(attempts.length===2&&attempts[0].request_id===attempts[1].request_id,'interrupted quick reply reuses its request identity '+suffix);
  ck((await post({action:'list_followthrough_read',id:list.id})).events.filter(e=>e.kind==='blocked').length===1,'lost acknowledgement creates one real blocked event '+suffix);
  await options(ar);await ar.getByLabel('Reply about '+task.title,{exact:true}).fill('<img src=x onerror=alert(1)> Bring flour');await ar.getByRole('button',{name:'Send reply',exact:true}).click();await a.getByText('Reply saved for the owner.',{exact:true}).waitFor();
  await popup.getByRole('button',{name:'Refresh follow-through',exact:true}).click();await settled();ck(await popup.getByText('<img src=x onerror=alert(1)> Bring flour',{exact:false}).count()===1&&await popup.locator('img').count()===0,'owner renders phone text as text, without executing markup '+suffix);
  await options(ar);await ar.getByRole('button',{name:'🎤 Voice reply',exact:true}).click();await a.waitForFunction(()=>!!fakeVoice.active);await a.evaluate(()=>emitVoice('Please bring an extra towel'));await ar.getByLabel('Reply about '+task.title,{exact:true}).waitFor();
  ck(await ar.getByLabel('Reply about '+task.title,{exact:true}).inputValue()==='Please bring an extra towel','unrecognized voice response stays editable for review '+suffix);
  ck(!(await post({action:'list_followthrough_read',id:list.id})).events.some(e=>e.note==='Please bring an extra towel'),'unreviewed free speech is not submitted '+suffix);
  await a.evaluate(()=>{window.savedRecognizer=window.SpeechRecognition;window.savedWebkitRecognizer=window.webkitSpeechRecognition;window.SpeechRecognition=undefined;window.webkitSpeechRecognition=undefined;});await ar.getByRole('button',{name:'🎤 Voice reply',exact:true}).click();await a.getByText('Voice input is unavailable in this browser.',{exact:false}).waitFor();
  ck(await ar.getByLabel('Reply about '+task.title,{exact:true}).inputValue()==='Please bring an extra towel','unavailable voice preserves the editable text fallback '+suffix);await a.evaluate(()=>{window.SpeechRecognition=window.savedRecognizer;window.webkitSpeechRecognition=window.savedWebkitRecognizer;});
  const selectedPhone=(await post({action:'list_followthrough_read',id:list.id})).phones.find(d=>d.name==='Kitchen');await a.evaluate(({ref,id})=>lists.openNotification(ref,id),{ref:selectedPhone.ref,id:task.id});
  ck(await a.getByRole('heading',{name:list.title,exact:true}).count()===1,'opaque notification target opens the granted list in Requests '+suffix);
  ck(await a.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'active quick-response and text controls fit the phone viewport '+suffix);
  if(process.env.VP3_TASK_FT_SCREENSHOTS)await a.screenshot({path:process.env.VP3_TASK_FT_SCREENSHOTS+'/phone-active-'+suffix+'.png',fullPage:true});
  await options(ar);await ar.getByRole('button',{name:'🎤 Voice reply',exact:true}).click();await a.waitForFunction(()=>!!fakeVoice.active);await a.evaluate(()=>emitVoice('Remind me in 3 days'));await a.getByText('Your phone reminder is saved.',{exact:false}).waitFor();
  await options(ar);ck(await ar.getByText(/Your phone reminder:/).count()===1,'recognized voice reminder saves through the real phone endpoint '+suffix);
  const selector=ar.getByLabel('Days until phone reminder for '+task.title,{exact:true});ck(await selector.locator('option').count()===30,'phone quick-reminder selector contains exactly 1–30 '+suffix);
  await ar.getByRole('button',{name:'🎤 Voice reply',exact:true}).click();await a.waitForFunction(()=>!!fakeVoice.active);const aborts=await a.evaluate(()=>fakeVoice.aborts);await a.getByRole('button',{name:'Close dialog',exact:true}).click();await a.getByRole('tab',{name:'Location',exact:true}).click();await a.waitForTimeout(30);
  ck(await a.evaluate(n=>fakeVoice.aborts>n,aborts),'tab navigation immediately releases response capture '+suffix);
  await a.getByRole('tab',{name:'Requests',exact:true}).click();await options(ar);await ar.getByRole('button',{name:'🎤 Voice reply',exact:true}).waitFor();await ar.getByRole('button',{name:'🎤 Voice reply',exact:true}).click();await a.waitForFunction(()=>!!fakeVoice.active);await a.evaluate(()=>emitVoice('Done'));await a.getByText('Item completed.',{exact:true}).waitFor();
  ck((await post({action:'read',kind:'task',id:task.id})).record.status==='completed','recognized Done voice command completes the native task '+suffix);
  await options(ar);ck(await ar.getByRole('button',{name:'Done',exact:true}).count()===0,'closed item removes quick mutation controls '+suffix);await a.getByRole('button',{name:'Close dialog',exact:true}).click();
  if(process.env.VP3_TASK_FT_SCREENSHOTS){fs.mkdirSync(process.env.VP3_TASK_FT_SCREENSHOTS,{recursive:true});await page.screenshot({path:process.env.VP3_TASK_FT_SCREENSHOTS+'/owner-'+suffix+'.png'});await a.screenshot({path:process.env.VP3_TASK_FT_SCREENSHOTS+'/phone-'+suffix+'.png'});}
  const ownerFits=await popup.evaluate(n=>n.scrollWidth<=n.clientWidth+1),phoneFits=await a.evaluate(()=>document.documentElement.scrollWidth<=innerWidth);
  if(!ownerFits||!phoneFits)console.log('LAYOUT',JSON.stringify({ownerFits,phoneFits,owner:await popup.evaluate(n=>({width:n.clientWidth,scroll:n.scrollWidth,wide:[...n.querySelectorAll('*')].filter(e=>e.getBoundingClientRect().right>n.getBoundingClientRect().right).map(e=>({tag:e.tagName,cls:e.className,text:e.textContent.slice(0,50),width:e.getBoundingClientRect().width})).slice(-10)})),phone:await a.evaluate(()=>({width:innerWidth,scroll:document.documentElement.scrollWidth}))}));
  ck(ownerFits&&phoneFits,'owner and phone controls fit the viewport without horizontal overflow '+suffix);
  ck(!await a.evaluate(title=>Object.values(localStorage).some(v=>String(v).includes(title)),task.title),'list replies and content are not cached in local storage '+suffix);
  const addedTitle='Phone-added item '+suffix;
  await a.getByRole('button',{name:'Add item',exact:true}).click();await a.getByLabel('New shared item',{exact:true}).fill(addedTitle);
  await a.getByRole('button',{name:'Add shared item',exact:true}).click();
  const own=a.locator('[data-shared-task]').filter({hasText:addedTitle}),other=b.locator('[data-shared-task]').filter({hasText:addedTitle});
  await options(own);await own.getByRole('button',{name:'Remove my item'}).waitFor();
  await b.getByRole('button',{name:'List settings',exact:true}).click();await b.getByRole('button',{name:'Refresh shared lists'}).click();await other.waitFor();
  await options(other);ck(await other.getByRole('button',{name:'Remove my item'}).count()===0,'only the adding phone has the remove control '+suffix);await b.getByRole('button',{name:'Close dialog',exact:true}).click();
  await own.getByRole('button',{name:'I’ll get this',exact:true}).click();
  await options(own);await own.getByText('Can’t find it',{exact:true}).click();
  await own.getByRole('button',{name:'Dictate replacement'}).click();
  const suggested='Alternate '+suffix;
  await a.evaluate(value=>emitVoice(value),suggested);
  assert.equal(await own.getByLabel('Suggest a replacement').inputValue(),suggested);
  const sample=await a.evaluate(()=>{
    const canvas=document.createElement('canvas');canvas.width=600;canvas.height=400;
    const ctx=canvas.getContext('2d');ctx.fillStyle='#f7f2d2';ctx.fillRect(0,0,600,400);
    ctx.font='bold 45px sans-serif';ctx.fillStyle='#252525';ctx.fillText('32 oz · $4.49',35,170);
    return canvas.toDataURL('image/png').split(',')[1];
  });
  const picked={name:'label.png',mimeType:'image/png',buffer:Buffer.from(sample,'base64')};
  for(const label of ['Take photo','Choose photo']){
    const [picker]=await Promise.all([a.waitForEvent('filechooser'),own.getByRole('button',{name:label,exact:true}).click()]);
    assert.equal(await picker.element().getAttribute('capture'),label==='Take photo'?'environment':null);
    await picker.setFiles(picked);
    await own.getByAltText('Replacement photo preview').waitFor();
    if(label==='Take photo'){
      await own.getByRole('button',{name:'Remove photo',exact:true}).click();
      assert.equal(await own.getByAltText('Replacement photo preview').count(),0);
    }
  }
  const preview=await own.getByAltText('Replacement photo preview').getAttribute('src');
  await own.getByRole('button',{name:'Ask owner'}).click();
  await own.getByText('Waiting for owner · '+suggested,{exact:true}).waitFor();
  const saved=JSON.parse(execFileSync(process.env.VP3_PHP_BINARY||'php',['-r',
    '$db=new PDO("sqlite:".$argv[1]); $db->exec("INSERT OR IGNORE INTO chat_conversations(id,user_id,user_agent_id) VALUES(91,1,7)"); echo json_encode($db->query("SELECT m.id,m.context_json,m.conversation_id FROM chat_messages m JOIN agent_task_replacements_v1 r ON r.message_id=m.id ORDER BY m.id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC));',server.tmp+'/state.sqlite'],{encoding:'utf8'}));
  const ownerChat=await ownerPage(viewport,saved);
  const answer=ownerChat.getByRole('button',{name:'Needs my answer (1)',exact:true});
  await answer.waitFor();
  await ownerChat.reload();
  const otherOwner=await ownerPage(viewport,saved);
  const otherAnswer=otherOwner.getByRole('button',{name:'Needs my answer (1)',exact:true});
  await otherAnswer.waitFor();
  await answer.click();
  await ownerChat.getByAltText('Shopper’s replacement photo').waitFor();
  assert.equal(await ownerChat.getByAltText('Shopper’s replacement photo').getAttribute('src'),preview);
  await options(own);await own.getByRole('button',{name:'View your photo',exact:true}).click();
  await own.getByAltText('Submitted replacement photo').waitFor();
  ck(await own.getByAltText('Submitted replacement photo').getAttribute('src')===preview,'requesting phone and private Chat display the reviewed image '+suffix);await a.getByRole('button',{name:'Close dialog',exact:true}).click();
  await ownerChat.getByRole('button',{name:'Use '+suggested,exact:true}).click();
  const remember=viewport.width===390;
  await ownerChat.getByRole('button',{name:remember?'Remember for this list':'Use once',exact:true}).click();
  await ownerChat.getByText(remember?'Replacement approved and remembered for this list.':'Replacement approved.',{exact:true}).waitFor();
  await answer.waitFor({state:'hidden'});
  await otherAnswer.waitFor({state:'hidden',timeout:22000});
  ck(true,'reopening private Chat restores the question and a separate owner session clears after approval '+suffix);
  await ownerChat.close();await otherOwner.close();
  for(const device of [a,b]){await device.getByRole('button',{name:'List settings',exact:true}).click();await device.getByRole('button',{name:'Refresh shared lists'}).click();}
  await own.getByText('Claimed by you',{exact:true}).waitFor();await other.getByText('Claimed by Kitchen',{exact:true}).waitFor();
  ck(await own.getByRole('checkbox',{name:'Complete '+suggested,exact:true}).count()===1&&await other.getByRole('checkbox',{name:'Complete '+suggested,exact:true}).isDisabled(),'Chat approval reaches both phones and preserves the claimant '+suffix);
  await options(own);await own.getByRole('button',{name:'Done',exact:true}).click();
  await own.getByRole('checkbox',{name:'Complete '+suggested,exact:true}).waitFor();
  a.once('dialog',dialog=>dialog.dismiss());
  await options(own);await own.getByRole('button',{name:'Remove my item'}).click();await own.waitFor();
  a.once('dialog',dialog=>dialog.accept());
  await own.getByRole('button',{name:'Remove my item'}).click();await own.waitFor({state:'detached'});
  await b.getByRole('button',{name:'List settings',exact:true}).click();await b.getByRole('button',{name:'Refresh shared lists'}).click();await other.waitFor({state:'detached'});
  ck(await ar.count()===1&&await br.count()===1,'removing an addition keeps other shared items on both phones '+suffix);
  const recurring=(await post({action:'save',kind:'task',title:addedTitle,list_id:list.id,request_id:crypto.randomUUID()})).record;
  await b.getByRole('button',{name:'List settings',exact:true}).click();await b.getByRole('button',{name:'Refresh shared lists'}).click();
  const repeat=b.locator('[data-shared-task="'+recurring.id+'"]');
  await options(repeat);await repeat.getByRole('button',{name:'I’ll get this',exact:true}).click();
  await repeat.getByText('Claimed by you',{exact:true}).waitFor();
  if(remember){
    await repeat.getByText('Approved replacement: '+suggested,{exact:true}).waitFor();
    await popup.getByLabel('Tasks and lists controls').getByRole('button',{name:'Back',exact:true}).click();await settled();
    await popup.getByRole('button',{name:'Lists',exact:true}).click();
    await popup.locator('[data-task-record="list:'+list.id+'"]').getByRole('button',{name:'Open list',exact:true}).click();
    const item=popup.locator('[data-task-record="task:'+recurring.id+'"]');
    await item.getByRole('button',{name:'Approved replacement',exact:true}).click();
    await popup.getByLabel('Replacement name',{exact:true}).fill('Family '+suggested);
    await popup.getByRole('button',{name:'Save replacement',exact:true}).click();
    await popup.getByText('Replacement updated.',{exact:true}).waitFor();
  await b.getByRole('button',{name:'List settings',exact:true}).click();await b.getByRole('button',{name:'Refresh shared lists'}).click();
    await repeat.getByText('Approved replacement: Family '+suggested,{exact:true}).waitFor();
  await options(repeat);await repeat.getByRole('button',{name:'Got the replacement',exact:true}).click();
    await repeat.getByText('Picked up: Family '+suggested,{exact:true}).waitFor();
    await popup.getByRole('button',{name:'Forget replacement',exact:true}).click();
    await popup.getByText('Replacement forgotten.',{exact:true}).waitFor();
  await a.getByRole('button',{name:'List settings',exact:true}).click();await a.getByRole('button',{name:'Refresh shared lists'}).click();
    await a.locator('[data-shared-task="'+recurring.id+'"]').getByText('Picked up: Family '+suggested,{exact:true}).waitFor();
    ck(true,'remember, edit, pick up, forget and actual pickup on both phones '+suffix);
  }else{await options(repeat);ck(await repeat.getByRole('button',{name:'Got the replacement'}).count()===0,'Use once keeps a future occurrence free of a saved substitute '+suffix);await b.getByRole('button',{name:'Close dialog',exact:true}).click();}
  const permissions=await post({action:'share_read',id:list.id}),d=permissions.devices.find(d=>d.name==='Kitchen');await post({action:'share_save',id:list.id,revision:permissions.record.revision,shares:[{device_id:d.id,fingerprint:d.fingerprint,expected_revision:d.revision,enabled:false,can_check:false,can_add:false}],request_id:crypto.randomUUID()});
  await a.getByRole('button',{name:'List settings',exact:true}).click();await a.getByRole('button',{name:'Refresh shared lists',exact:true}).click();await a.getByText('List access changed.',{exact:false}).waitFor();
  ck(await a.getByText(task.title,{exact:true}).count()===0,'share revocation clears visible task content '+suffix);
  ck(errors.length===0,'no browser runtime errors '+suffix);await page.close();await a.close();await b.close();
 }
 for(const file of ['specialist-training.php','specialist-training.js','specialist-training.css','task-workspace-v1.js','task-workspace-v1.css'])
   fs.copyFileSync(file,server.tmp+'/'+file);
 const owner=await browser.newPage({viewport:{width:1280,height:900}}),shopper=await phonePage('a',{width:390,height:844});
 // This fixture exercises shopping transactions. The specialist HTTP suite covers the real member chrome.
 for(const partial of ['main-sidebar.php','member-header.php'])fs.writeFileSync(server.tmp+'/includes/'+partial,'<?php');
 const lessonUrl=server.base+'/specialist-training.php?lesson=shared-shopping&agent=7';
 await owner.goto(lessonUrl);
 await owner.getByRole('button',{name:'Start practice trip',exact:true}).click();
 await owner.getByRole('button',{name:'Share practice list with a phone'}).click();
 await owner.getByLabel('Share list with Kitchen',{exact:true}).check();
 await owner.getByLabel('Allow Kitchen to check off items',{exact:true}).check();
 await owner.getByRole('button',{name:'Save phone sharing'}).click();
 await owner.getByText('Phone permissions saved.',{exact:false}).waitFor();
 await owner.getByRole('button',{name:'Return to practice trip'}).click();
 const lesson=()=>post({action:'shopping_practice_read'});
 const started=await lesson();
 await shopper.getByRole('button',{name:'Refresh shared lists'}).click();
 await shopper.getByRole('button',{name:'Open '+started.record.title,exact:true}).click();
 const target=shopper.locator('[data-shared-task]').filter({hasText:'Current practice item'});
 await options(target);await target.getByRole('button',{name:'I’ll get this'}).click();
 await shopper.getByText('1 of 3 checkpoints',{exact:false}).waitFor();
 await shopper.reload();
 await options(target);await target.getByText('Can’t find it',{exact:true}).click();
 await target.getByLabel('Suggest a replacement').fill('Barista blend');
 await target.getByRole('button',{name:'Ask owner'}).click();
 await target.getByText('Waiting for owner · Barista blend').waitFor();
 await owner.reload();
 await owner.getByText('1 of 3 checkpoints',{exact:true}).waitFor();
 const review=owner.getByRole('link',{name:'Review replacement in Agent Chat'});
 const link=new URL(await review.getAttribute('href')),card=(await lesson()).request;
 ck(Number(link.searchParams.get('message_id'))===card.message_id&&Number(link.searchParams.get('conversation_id'))===card.conversation_id,'reopened lesson links to the original private approval card');
 await post({action:'replacement_decide',message_id:card.message_id,choice:'remember',conversation_id:card.conversation_id});
 await shopper.reload();
 await options(target);await target.getByRole('button',{name:'I’ll get this'}).click();
 await options(target);await target.getByRole('button',{name:'Got the replacement'}).click();
 await shopper.getByText('3 of 3 checkpoints',{exact:false}).waitFor();
 await owner.reload();await owner.getByText('3 of 3 checkpoints',{exact:true}).waitFor();
 ck(await shopper.getByText('Picked up: Barista blend',{exact:true}).count()===1,'mobile shopper and desktop owner resume the same completed real pickup');
 await owner.close();await shopper.close();
 console.log(`TASK_LIST_FOLLOWTHROUGH_BROWSER=PASS (${checks} cases)`);
}finally{await browser.close();await server.stop();}
