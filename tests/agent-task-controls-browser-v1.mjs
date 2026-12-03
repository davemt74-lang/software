import assert from 'node:assert/strict';
import fs from 'node:fs';
import {chromium} from 'playwright';
import {taskControlsServer} from './fixtures/task-controls-http-v1.mjs';
const server=await taskControlsServer();
const browser=await chromium.launch({headless:true,args:['--no-sandbox'],...(process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH?{executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH}:{})});
let checks=0;const check=(ok,label)=>{assert.ok(ok,label);checks++;console.log('PASS '+label);};
const scripts=['voice-lease-v122.js','task-controls-voice-v1.js','task-workspace-v1.js','task-chat-actions-v1.js','agent-activity-hub-v1.js'];
const html=`<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>body{margin:0;background:#14202f;color:#f5f7fc;font:15px system-ui;padding:12px}button{font:inherit}#launch{position:fixed;right:20px;top:80px}</style><style>${fs.readFileSync('agent-activity-hub-v1.css','utf8')}${fs.readFileSync('task-workspace-v1.css','utf8')}</style><button id="launch">Tasks</button><div id="chatThread" data-view="chat"></div><form id="chatForm"><textarea id="chatInput"></textarea></form><script>
window.STONEFELLOW_CHAT={userId:1,agentId:7,workingAttentionBinding:'fixture-binding'};
window.STONEFELLOW_CHAT_CONTINUITY={conversationId:()=>10,agentId:()=>7,isReady:()=>true,isRestoring:()=>false};
window.VP3_ORB_CONFIG={ownerKey:'1',agentId:7,csrf:'fixture',workingAttentionBinding:'fixture-binding',activityEndpoint:'/api/hub',taskControlsEndpoint:'/api/agent-task-controls-v1.php',taskControlsTimezone:'America/Phoenix'};
window.VP3TopOfMindFeedV1={specialistNames:{tasks:'Tasks & Lists'}};
window.fakeVoice={active:null,starts:0,fail:false};
class Recognizer{start(){fakeVoice.active=this;fakeVoice.starts++;if(fakeVoice.fail)this.onerror?.({error:'not-allowed'});else this.onstart?.();}abort(){this.onend?.({type:'end'});}stop(){this.onend?.({type:'end'});}}
window.SpeechRecognition=Recognizer;
window.emitVoice=text=>{const r=fakeVoice.active;r?.onresult?.({resultIndex:0,results:[Object.assign([{transcript:text}],{isFinal:true})]});r?.onend?.({type:'end'});};
</script>${scripts.map(file=>'<script>'+fs.readFileSync(file,'utf8')+'</script>').join('')}<script>document.getElementById('launch').onclick=e=>VP3AgentActivityHub.openSpecialist('tasks',e.currentTarget,{label:'Tasks & Lists'});</script></html>`;
fs.writeFileSync(server.tmp+'/index.html',html);
fs.writeFileSync(server.tmp+'/seed-post.php',`<?php require __DIR__.'/includes/bootstrap.php';$input=json_decode(file_get_contents('php://input'),true);$q=db()->prepare("INSERT INTO chat_messages(conversation_id,role,context_json) VALUES(10,'assistant',?)");$q->execute([json_encode(['tool_receipt'=>['capability'=>'tasks.lists','operation'=>'create_task','record_id'=>(int)$input['id']]])]);header('Content-Type: application/json');echo json_encode(['message_id'=>(int)db()->lastInsertId()]);`);
try{
 for(const viewport of [{width:1280,height:900},{width:390,height:844}]){
  const page=await browser.newPage({viewport});page.setDefaultTimeout(10000);const errors=[],saves=[];let failSave=false;
  page.on('pageerror',error=>errors.push(error.message));
  await page.route('**/api/hub**',route=>route.fulfill({json:{ok:true,state:{contract:'vp3.agent.activity.v1',owner_user_id:1,agent_id:7,conversation_id:10,working_attention_binding:'fixture-binding',observed_at:new Date().toISOString(),agent_name:'Agent',poll_seconds:30,coverage:{},pages:Object.fromEntries(['tasks','lists','reminders'].map(k=>[k,{next_cursor:null}])),sections:['tasks','lists','reminders'].map(id=>({id,label:id,items:[]}))}}}));
  await page.route('**/api/agent-task-controls-v1.php',async route=>{const input=route.request().postDataJSON();if(input.action==='save')saves.push(input);if(failSave&&input.action==='save'){failSave=false;return route.fulfill({status:503,json:{ok:false,error:'Connection interrupted. Your entry is kept.'}});}await route.continue();});
  await page.goto(server.base+'/index.html');await page.getByRole('button',{name:'Tasks',exact:true}).click();
  const popup=page.locator('#vp3ChatSpecialistActivity');await popup.getByRole('button',{name:'Create task or list'}).click();
  check(await popup.locator('.vp3-task-editor').count()===1,'+ opens manual editor inside actual specialist sidebar at '+viewport.width);
  check(await page.getByRole('dialog').count()===1,'manual controls create no second dialog at '+viewport.width);
  await popup.getByRole('button',{name:'New list',exact:true}).click();
  const name='Prep '+viewport.width;await popup.getByLabel('List name',{exact:true}).fill(name);await popup.getByLabel('Priority (10 is urgent)',{exact:true}).selectOption('8');
  await popup.getByRole('button',{name:'Save',exact:true}).click();await popup.locator('.vp3-task-entry').filter({has:page.getByText(name,{exact:true})}).waitFor();
  check(true,'manual list saves and returns to inventory at '+viewport.width);
  const list=popup.locator('.vp3-task-entry').filter({has:page.getByText(name,{exact:true})});await list.getByRole('button',{name:'+ Add item',exact:true}).click();
  check(await popup.getByLabel('Priority (10 is urgent)',{exact:true}).inputValue()==='8','new list item inherits starting priority at '+viewport.width);
  const title='Dough '+viewport.width;await popup.getByLabel('Task title',{exact:true}).fill(title);
  await popup.getByRole('button',{name:'Dictate Task notes',exact:true}).click();await page.waitForFunction(()=>fakeVoice.starts===1);await page.evaluate(()=>emitVoice('Mix before lunch'));
  check(await popup.getByLabel('Task notes',{exact:true}).inputValue()==='Mix before lunch','voice fills selected notes field without Chat submission at '+viewport.width);
  await popup.getByLabel('Priority (10 is urgent)',{exact:true}).selectOption('10');
  failSave=true;await popup.getByRole('button',{name:'Save',exact:true}).click();await popup.getByText('Connection interrupted. Your entry is kept.').waitFor();
  check(await popup.getByLabel('Task title',{exact:true}).inputValue()===title,'failed save retains typed and dictated entry at '+viewport.width);
  await popup.getByRole('button',{name:'Save',exact:true}).click();await popup.locator('.vp3-task-entry').filter({has:page.getByText(title,{exact:true})}).waitFor();
  check(saves.at(-1).request_id===saves.at(-2).request_id,'retry retains idempotency key at '+viewport.width);
  let task=popup.locator('.vp3-task-entry').filter({has:page.getByText(title,{exact:true})});
  check(await task.getByLabel('Days until reminder for '+title).locator('option').count()===30,'Remind in offers exactly 1–30 days at '+viewport.width);
  await task.getByLabel('Days until reminder for '+title).selectOption('30');await task.getByRole('button',{name:'Remind in',exact:true}).click();await popup.getByText(/Saved reminder #/).waitFor();
  await task.getByText(/America\/Phoenix/).waitFor();check(await task.getByText(/America\/Phoenix/).count()>0,'day reminder shows saved schedule and timezone at '+viewport.width);
  await task.getByRole('button',{name:'Set reminder',exact:true}).click();
  const future=new Date(Date.now()+86400000*2).toISOString().slice(0,10)+'T08:30:00';await popup.getByLabel('Reminder date and time',{exact:true}).fill(future.slice(0,16));await popup.getByLabel('Repeat',{exact:true}).selectOption('weekdays');
  // Pick a valid weekday for the first weekday occurrence.
  const day=new Date(future);if([0,6].includes(day.getDay()))await popup.getByLabel('Repeat',{exact:true}).selectOption('daily');
  await popup.getByRole('button',{name:'Save reminder',exact:true}).click();await task.waitFor();
  check(await task.getByRole('button',{name:'Pause reminder',exact:true}).count()===1,'manual repeat schedule is linked to saved task at '+viewport.width);
  await task.getByRole('button',{name:'Archive',exact:true}).click();await popup.getByText(/Archived “/).waitFor();
  await popup.getByLabel('Task visibility',{exact:true}).selectOption('archived');task=popup.locator('.vp3-task-entry').filter({has:page.getByText(title,{exact:true})});await task.waitFor();
  check(await task.getByText(/Reminder: paused/).count()===1,'archive retains item and pauses repeating reminder at '+viewport.width);
  await task.getByRole('button',{name:'Restore',exact:true}).click();await popup.getByLabel('Task visibility',{exact:true}).selectOption('active');await task.waitFor();
  await task.getByRole('button',{name:'Edit',exact:true}).click();check(await popup.getByLabel('Task notes',{exact:true}).inputValue()==='Mix before lunch','restored editor retains saved notes at '+viewport.width);
  await page.evaluate(()=>{window.savedRecognizer=window.SpeechRecognition;window.SpeechRecognition=undefined;window.webkitSpeechRecognition=undefined;});
  await popup.getByRole('button',{name:'Dictate Task title',exact:true}).click();await popup.getByText('Voice input is unavailable in this browser. You can type here.').waitFor();
  check(await popup.getByRole('button',{name:'Dictate Task title',exact:true}).textContent()==='🎤 Dictate'&&await popup.getByLabel('Task title',{exact:true}).inputValue()===title,'unsupported voice resets the dictation button and preserves input at '+viewport.width);
  await page.evaluate(()=>window.SpeechRecognition=window.savedRecognizer);
  await page.evaluate(()=>fakeVoice.fail=true);await popup.getByRole('button',{name:'Dictate Task title',exact:true}).click();await popup.getByText('Microphone access was blocked. You can type here.').waitFor();
  check(await popup.getByLabel('Task title',{exact:true}).inputValue()===title,'microphone denial preserves input at '+viewport.width);
  await page.evaluate(()=>fakeVoice.fail=false);await popup.getByRole('button',{name:'Dictate Task title',exact:true}).click();await page.waitForFunction(()=>fakeVoice.starts===3);
  await popup.getByRole('button',{name:'Close',exact:true}).click();await page.evaluate(()=>emitVoice('Late capture'));
  check(await page.locator('.vp3-task-editor').count()===0,'closing sidebar cancels capture and fences late speech at '+viewport.width);
  await page.getByRole('button',{name:'Tasks',exact:true}).click();await popup.getByRole('button',{name:'Open workspace',exact:true}).click();await popup.locator('[data-task-workspace]').waitFor();
  await page.screenshot({path:'/tmp/vp3-task-controls-'+viewport.width+'.png'});
  check(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'sidebar has no horizontal page overflow at '+viewport.width);
  await popup.getByRole('button',{name:'Close',exact:true}).click();
  const posted=await page.evaluate(async title=>{
    const scope={owner:1,agent:7,cid:10};const rows=await VP3TaskWorkspaceV1.request(scope,{action:'list',collection:'tasks',search:title});const target=rows.items.find(r=>r.title===title);
    const response=await fetch('/seed-post.php',{method:'POST',body:JSON.stringify({id:target.id})});const post=await response.json();
    const entry=document.createElement('section');entry.id='quick-task-post';document.getElementById('chatThread').append(entry);window.quickResult=null;
    VP3TaskChatActionsV1.bind(entry,{tool_receipt:{capability:'tasks.lists',operation:'create_task'}},{scope,messageId:post.message_id,current:()=>entry.isConnected,result:data=>window.quickResult=data});return target.id;
  },title);
  const quick=page.locator('#quick-task-post');await quick.getByRole('button',{name:'Complete task',exact:true}).waitFor();
  check(await quick.getByLabel('Days until reminder for '+title).locator('option').count()===30,'saved Chat task has direct day reminder selector at '+viewport.width);
  await quick.getByRole('button',{name:'Complete task',exact:true}).click();await page.waitForFunction(()=>quickResult?.message_id>0);
  check(await page.evaluate(()=>quickResult.reply_text==='Complete task'&&quickResult.record.status==='completed'),'one-click Chat response saves exact task and user reply at '+viewport.width);
  check(await quick.getByRole('button',{name:'Complete task',exact:true}).count()===0,'completed Chat response removes consumed controls at '+viewport.width);
  check(posted>0,'Chat controls use canonical saved task ID at '+viewport.width);
  check(errors.length===0,'production sidebar and dictation scripts have no page errors at '+viewport.width+' '+errors.join('; '));
  await page.close();
 }
 console.log(`TASK_CONTROLS_BROWSER=PASS (${checks} cases; real canonical HTTP writes, controlled speech)`);
}finally{await browser.close();await server.stop();}
