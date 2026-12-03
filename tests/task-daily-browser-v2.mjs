import assert from 'node:assert/strict';
import {chromium} from 'playwright';
import {taskControlsServer} from './fixtures/task-controls-http-v1.mjs';
import {taskDailyPage} from './fixtures/task-daily-page-v2.mjs';
const server=await taskControlsServer();taskDailyPage(server);let checks=0;
const browser=await chromium.launch({headless:true,args:['--no-sandbox'],...(process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH?{executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH}:{})});
const ck=(ok,label)=>{assert.ok(ok,label);checks++;console.log('PASS '+label);};
const base={csrf_token:'fixture',owner_key:'1',agent_id:7,conversation_id:10};
async function post(input){const r=await fetch(server.base+'/api/agent-task-controls-v1.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({...base,...input})});const d=await r.json();assert.equal(r.status,200,JSON.stringify(d));return d;}
try{
 for(const viewport of [{width:1280,height:900},{width:390,height:844}]){
  const suffix=String(viewport.width),a=(await post({action:'save',kind:'task',title:'Batch A '+suffix,priority_rating:10,request_id:crypto.randomUUID()})).record,b=(await post({action:'save',kind:'task',title:'Batch B '+suffix,priority_rating:10,request_id:crypto.randomUUID()})).record,r=(await post({action:'save',kind:'task',title:'Reminder '+suffix,schedule:{days:1,timezone:'America/Phoenix'},request_id:crypto.randomUUID()})).record;
  const page=await browser.newPage({viewport});page.setDefaultTimeout(12000);let lost=false;const batches=[],errors=[];
  page.on('pageerror',e=>errors.push(e.message));
  await page.route('**/api/hub**',route=>route.fulfill({json:{ok:true,state:{contract:'vp3.agent.activity.v1',owner_user_id:1,agent_id:7,conversation_id:10,working_attention_binding:'fixture-binding',observed_at:new Date().toISOString(),agent_name:'Agent',poll_seconds:30,coverage:{},pages:Object.fromEntries(['tasks','lists','reminders'].map(k=>[k,{next_cursor:null}])),sections:['tasks','lists','reminders'].map(id=>({id,label:id,items:[]}))}}}));
  await page.route('**/api/agent-task-controls-v1.php',async route=>{const payload=route.request().postDataJSON();if(payload.action==='bulk'){batches.push(payload);if(lost){lost=false;await route.fetch();return route.fulfill({status:503,json:{ok:false,error:'Saved response interrupted. Retry the same selection.'}});}}return route.continue();});
  await page.goto(server.base+'/index.html');await page.getByRole('button',{name:'Tasks',exact:true}).click();const popup=page.locator('.vp3-chat-specialist-activity');await popup.getByRole('button',{name:'Open workspace',exact:true}).click();
  const settled=()=>page.waitForFunction(()=>{const n=document.querySelector('[data-task-workspace]');return n&&!n.hasAttribute('aria-busy')&&!/Loading|Saving/.test(n.querySelector('[role=status]')?.textContent||'');});
  await popup.locator(`[data-task-record="task:${a.id}"]`).waitFor();await settled();
  ck(await popup.getByRole('button',{name:'Today',exact:true}).count()===1,'daily views stay in specialist popup '+suffix);
  await popup.getByRole('button',{name:'Today',exact:true}).click();await settled();await popup.locator(`[data-task-record="task:${a.id}"]`).waitFor();ck(await popup.locator(`[data-task-record="task:${a.id}"]`).count()===1,'Today includes undated urgent task '+suffix);
  await popup.getByRole('button',{name:'All dates',exact:true}).click();await settled();
  await popup.getByRole('checkbox',{name:'Select '+a.title,exact:true}).check();await popup.getByRole('checkbox',{name:'Select '+b.title,exact:true}).check();
  ck(await popup.getByText('2 selected',{exact:true}).count()===1,'two selected count visible '+suffix);
  await popup.getByRole('button',{name:'Review selected',exact:true}).click();await popup.getByLabel('Bulk action',{exact:true}).selectOption('complete');
  ck(await popup.getByRole('heading',{name:'Review 2 selected items'}).count()===1,'bulk selection reviewed inside same popup '+suffix);
  lost=true;await popup.getByRole('button',{name:'Apply to selected',exact:true}).click();await popup.getByText('Saved response interrupted. Retry the same selection.',{exact:true}).waitFor();
  ck((await post({action:'read',kind:'task',id:a.id})).record.status==='completed','server committed bulk despite lost acknowledgement '+suffix);
  await popup.getByRole('button',{name:'Apply to selected',exact:true}).click();await popup.getByText('Completed 2 selected items.',{exact:true}).waitFor();
  ck(batches.length===2&&batches[0].request_id===batches[1].request_id,'retry reuses exact durable request key '+suffix);
  ck((await post({action:'read',kind:'task',id:b.id})).record.status==='completed','retry preserves both canonical completions '+suffix);
  const entry=popup.locator(`[data-task-record="task:${r.id}"]`);await entry.getByRole('button',{name:'History & follow-ups'}).click();await popup.getByRole('heading',{name:'Reminder history: '+r.title}).waitFor();
  ck(await page.locator('.vp3-chat-specialist-activity').count()===1,'history reuses existing popup '+suffix);
  ck(await popup.getByText('No delivery recorded yet. Saving a schedule does not confirm delivery.',{exact:true}).count()===1,'empty history does not invent delivery '+suffix);
  await popup.getByRole('button',{name:'Test reminder',exact:true}).click();await popup.getByText('No device push reported',{exact:true}).waitFor();await settled();
  ck(await popup.getByText('Device display: not reported · Opened: not reported',{exact:true}).count()===1,'test shows honest device receipt state '+suffix);
  const hist=await post({action:'history',kind:r.kind,id:r.id}),event=hist.events[0];
  ck(hist.events.length===1&&hist.events[0].kind==='test','test persisted one real delivery event '+suffix);
  await popup.getByRole('checkbox',{name:'Follow up if unanswered',exact:true}).check();await popup.getByLabel('Follow-up delay in minutes',{exact:true}).fill('45');await popup.getByRole('button',{name:'Save follow-ups',exact:true}).click();
  await settled();await page.waitForFunction(()=>document.querySelector('input[aria-label="Follow up if unanswered"]')?.checked===true);
  ck(Number((await post({action:'history',kind:r.kind,id:r.id})).followup_rule.delay_minutes)===45,'follow-up form persists bounds '+suffix);
  await popup.getByRole('button',{name:'Acknowledge',exact:true}).click();await popup.getByText('Acknowledged',{exact:true}).waitFor();
  ck((await post({action:'read',kind:r.kind,id:r.id})).record.status==='open','acknowledgement preserves open task '+suffix);
  ck((await post({action:'read',kind:r.kind,id:r.id})).record.reminder.next_at===r.reminder.next_at,'test and follow-ups preserve original due schedule '+suffix);
  await page.evaluate(ref=>VP3AgentActivityHub.openTaskDelivery(ref),event.event_ref);await popup.getByRole('heading',{name:'Reminder history: '+r.title}).waitFor();ck(await popup.count()===1,'exact delivery open keeps one popup '+suffix);
  await page.evaluate(()=>{VP3AgentActivityHub.close();VP3AgentActivityHub.openSpecialist('tasks',null,{label:'Tasks & Lists'});});await page.evaluate(ref=>VP3AgentActivityHub.openTaskDelivery(ref),event.event_ref);await popup.getByRole('heading',{name:'Reminder history: '+r.title}).waitFor();ck(await popup.count()===1,'delivery opens history from specialist summary '+suffix);
  await page.goto(server.base+'/index.html?task_reminder='+event.event_ref);await popup.getByRole('heading',{name:'Reminder history: '+r.title}).waitFor();ck(!new URL(page.url()).searchParams.has('task_reminder')&&await popup.count()===1,'notification URL opens exact existing sidebar and clears focus parameter '+suffix);
  ck(await popup.evaluate(n=>n.scrollWidth<=n.clientWidth+1),'popup has no horizontal overflow '+suffix);
  await popup.evaluate(n=>n.scrollTop=n.scrollHeight);const close=popup.getByRole('button',{name:'Close',exact:true});ck(await close.isVisible(),'Close remains available in long history '+suffix);
  await page.screenshot({path:'/tmp/vp3-task-daily-'+suffix+'.png',fullPage:true});ck(errors.length===0,'no browser runtime errors '+suffix);await page.close();
 }
 console.log(`TASK_DAILY_BROWSER=PASS (${checks} cases)`);
}finally{await browser.close();await server.stop();}
