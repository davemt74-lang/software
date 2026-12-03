import assert from 'node:assert/strict';
import fs from 'node:fs';
import {taskControlsServer} from './fixtures/task-controls-http-v1.mjs';
const server=await taskControlsServer(),endpoint=server.base+'/api/agent-task-controls-v1.php';let checks=0;
const base={csrf_token:'fixture',owner_key:'1',agent_id:7,conversation_id:10};
const ck=(ok,label)=>{assert.ok(ok,label);checks++;console.log('PASS '+label);};
async function post(input,headers={}){const r=await fetch(endpoint,{method:'POST',headers:{'Content-Type':'application/json',...headers},body:JSON.stringify({...base,...input})});return {status:r.status,data:await r.json()};}
async function make(title,extra={}){const r=await post({action:'save',kind:'task',title,request_id:crypto.randomUUID(),...extra});assert.equal(r.status,200,JSON.stringify(r));return r.data.record;}
async function read(r){return (await post({action:'read',kind:r.kind,id:r.id})).data.record;}
const sel=r=>({kind:r.kind,id:r.id,revision:r.revision});
try{
  for(const [headers,status] of [[{'X-Fixture-Anonymous':'1'},401],[{'X-Fixture-Participant':'1'},403],[{'X-Fixture-Denied':'1'},403]])ck((await post({action:'bulk',operation:'archive',items:[],request_id:crypto.randomUUID()},headers)).status===status,'bulk auth boundary '+status);
  ck((await post({action:'history',csrf_token:'wrong'})).status===419,'history checks CSRF');
  ck((await post({action:'list',owner_key:'2',day_view:'today'})).status===409,'daily view checks account binding');
  ck((await post({action:'list',day_view:'tomorrow'})).status===422,'daily view whitelist enforced');
  ck((await post({action:'list',day_view:'today',timezone:'Invalid/Zone'})).status===422,'daily timezone validated');
  ck((await post({action:'list',day_view:'today',internal:true})).status===422,'unknown endpoint fields rejected');
  const a=await make('HTTP A'),b=await make('HTTP B');
  const batch={action:'bulk',operation:'priority',items:[sel(a),sel(b)],priority_rating:10,request_id:crypto.randomUUID()};
  const first=await post(batch);ck(first.status===200&&first.data.count===2,'bulk HTTP save returns verified count');
  ck((await read(a)).priority_rating===10&&(await read(b)).priority_rating===10,'bulk HTTP writes canonical state');
  ck(JSON.stringify((await post(batch)).data)===JSON.stringify(first.data),'HTTP bulk replay returns same receipt');
  ck((await post({...batch,priority_rating:8})).status===409,'changed request cannot reuse receipt');
  ck((await post({...batch,request_id:crypto.randomUUID()})).status===409,'stale selected revisions reject entire batch');
  ck((await post({...batch,items:[],request_id:crypto.randomUUID()})).status===422,'empty HTTP batch rejected');
  ck((await post({...batch,items:Array(21).fill(sel(a)),request_id:crypto.randomUUID()})).status===422,'oversized HTTP batch rejected');
  ck((await post({...batch,items:[{...sel(await read(a)),private:true}],request_id:crypto.randomUUID()})).status===422,'unknown nested selection fields rejected');
  const r=await make('HTTP reminder',{schedule:{days:1,timezone:'America/Phoenix'}}),fields={kind:r.kind,id:r.id,revision:r.revision};
  let h=await post({action:'history',...fields});ck(h.status===200&&h.data.events.length===0,'empty HTTP history creates no deliveries');
  ck(Number(h.data.followup_rule.enabled)===0&&h.data.worker===null,'HTTP history reports disabled follow-ups and unobserved worker');
  ck((await post({action:'delivery_test',...fields,request_id:crypto.randomUUID()})).status===200,'HTTP test reminder saves verified channels');
  h=await post({action:'history',...fields});const event=h.data.events[0];
  ck(event.chat_saved&&event.notification_saved&&event.stage==='not_configured','HTTP history distinguishes saved channels from device push');
  ck(!JSON.stringify(h.data).match(/receipt_token|credential_hash|payload_hash|private_key|web\.push/),'history excludes transport credentials');
  ck((await read(r)).reminder.next_at===r.reminder.next_at,'HTTP test preserves schedule');
  ck((await post({action:'delivery_open',event_ref:event.event_ref})).status===200,'opaque event resolves exact record');
  ck((await post({action:'delivery_open',event_ref:event.event_ref,agent_id:8,conversation_id:11})).status===404,'opaque event cannot cross Agent');
  ck((await post({action:'delivery_open',event_ref:event.event_ref,owner_key:'2',agent_id:9,conversation_id:12},{'X-Fixture-User':'2'})).status===404,'opaque event cannot cross owner');
  ck((await post({action:'delivery_open',event_ref:'https://example.com/'})).status===422,'caller URLs rejected as event references');
  const rule={enabled:true,delay_minutes:30,max_attempts:2,quiet_start:'22:00',quiet_end:'08:00'};
  const saved=await post({action:'followup_rule',...fields,followup_rule:rule,request_id:crypto.randomUUID()});ck(saved.status===200&&Number(saved.data.record.followup_rule.enabled)===1,'HTTP explicit opt-in persists rule');
  ck((await post({action:'followup_rule',...fields,followup_rule:rule,request_id:crypto.randomUUID()})).status===409,'stale rule edits rejected');
  const current=await read(r);ck((await post({action:'followup_rule',kind:r.kind,id:r.id,revision:current.revision,followup_rule:{...rule,max_attempts:6},request_id:crypto.randomUUID()})).status===422,'HTTP follow-up attempt limit enforced');
  fs.copyFileSync('task-reminder-open-v2.php',server.tmp+'/task-reminder-open-v2.php');
  const link=server.base+'/task-reminder-open-v2.php?event='+event.event_ref;
  const redirect=await fetch(link,{redirect:'manual'});ck(redirect.status===303&&new URL(redirect.headers.get('location'),server.base).searchParams.get('agent')==='7','notification route selects exact Agent');
  ck((await fetch(link,{redirect:'manual',headers:{'X-Fixture-Participant':'1'}})).status===403,'notification route rejects participant scope');
  ck((await fetch(link,{redirect:'manual',headers:{'X-Fixture-User':'2'}})).status===404,'notification route rejects other owner');
  const anonymous=await fetch(link,{redirect:'manual',headers:{'X-Fixture-Anonymous':'1'}});ck(anonymous.status===303&&anonymous.headers.get('location').includes('return_to='),'notification route retains safe sign-in return');
  console.log(`TASK_DAILY_API=PASS (${checks} cases)`);
}finally{await server.stop();}
