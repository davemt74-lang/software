import assert from 'node:assert/strict';
import {taskControlsServer} from './fixtures/task-controls-http-v1.mjs';
const server=await taskControlsServer({followthrough:true});let checks=0;
const ck=(ok,why)=>{assert.ok(ok,why);checks++;console.log('PASS '+why);};
const common={csrf_token:'fixture',owner_key:'1',agent_id:7,conversation_id:10};
async function owner(data,status=200,headers={}){const r=await fetch(server.base+'/api/agent-task-controls-v1.php',{method:'POST',headers:{'Content-Type':'application/json',...headers},body:JSON.stringify({...common,...data})});const j=await r.json();assert.equal(r.status,status,JSON.stringify(j));return j;}
async function phone(letter,action,data={},status=200,headers={}){const r=await fetch(server.base+'/api/phone-location-v1.php',{method:'POST',headers:{'Content-Type':'application/json','X-VP3-Phone':'1',Origin:server.base,Cookie:'vp3_phone_device_v1='+letter.repeat(43),...headers},body:JSON.stringify({action,device_id:letter.repeat(32),generation:1,...data})});const j=await r.json();assert.equal(r.status,status,JSON.stringify(j));return j;}
const nonce=()=>crypto.randomUUID();
function itemInput(view,id,extra={}){const i=view.items.find(t=>t.id===id);return {share_ref:view.ref,share_revision:view.share_revision,task_id:id,task_revision:i.revision,assignment_revision:i.followthrough.assignment_revision,request_id:nonce(),...extra};}
try{
 const list=(await owner({action:'save',kind:'list',title:'HTTP shared work',request_id:nonce()})).record;
 const task=(await owner({action:'save',kind:'task',title:'Real task',notes:'Owner secret',list_id:list.id,request_id:nonce()})).record;
 const read={action:'list_followthrough_read',id:list.id};let panel=await owner(read);
 ck(panel.items[0].record.id===task.id&&panel.settings.revision===0,'owner follow-through uses canonical endpoint and default-off settings');
 for(const [extra,status,headers] of [[{csrf_token:'bad'},419,{}],[{owner_key:'2'},409,{}],[{},401,{'X-Fixture-Anonymous':'1'}],[{},403,{'X-Fixture-Participant':'1'}],[{},403,{'X-Fixture-Denied':'1'}]]){await owner({...read,...extra},status,headers);ck(true,'follow-through retains owner, CSRF and participant boundary '+status);}
 await owner({...read,unsafe:'yes'},422);ck(true,'unknown owner control fields fail validation');
 const share=await owner({action:'share_read',id:list.id});await owner({action:'share_save',id:list.id,revision:share.record.revision,shares:share.devices.map(d=>({device_id:d.id,fingerprint:d.fingerprint,expected_revision:d.revision,enabled:true,can_check:true,can_add:true})),request_id:nonce()});
 let aRef=(await phone('a','task_lists')).lists[0].ref,bRef=(await phone('b','task_lists')).lists[0].ref;
 const readPhone=async letter=>(await phone(letter,'task_list_read',{share_ref:letter==='a'?aRef:bRef})).list;
 let a=await readPhone('a');ck(a.items[0].followthrough.assignment==='unassigned'&&!JSON.stringify(a).includes('Owner secret'),'holder gets a selective unassigned task projection');
 const claim=itemInput(a,task.id,{choice:'claim',text:''});await phone('a','task_list_reply',claim);ck((await owner({action:'read',kind:'task',id:task.id})).record.status==='in_progress','real holder claim updates native owner task');
 ck((await phone('a','task_list_reply',claim)).replayed,'claim retry uses a durable receipt through real HTTP');
 await phone('a','task_list_reply',{...claim,text:'Changed intent'},409);ck(true,'mutated HTTP retry cannot change an earlier response');
 let b=await readPhone('b');await phone('b','task_list_reply',itemInput(b,task.id,{choice:'done'}),403);ck(true,'unassigned second phone cannot complete another phone’s claimed item');
 await phone('c','task_list_reply',claim,404);ck(true,'foreign account cannot respond through a guessed list reference');
 await phone('a','task_list_reply',claim,403,{Origin:'https://other.example'});ck(true,'sibling/cross-origin request is denied');
 await phone('a','task_list_reply',claim,403,{'X-VP3-Phone':'0'});ck(true,'follow-through retains custom phone header protection');
 await phone('a','task_list_reply',claim,401,{Cookie:''});ck(true,'missing HttpOnly holder credential fails authentication');
 await phone('a','task_list_reply',{...claim,generation:2},409);ck(true,'stale phone generation cannot replay an action');
 await phone('a','task_list_reply',{...claim,owner_user_id:2},422);ck(true,'holder cannot supply extra owner authority');
 a=await readPhone('a');await phone('a','task_list_reply',itemInput(a,task.id,{choice:'unknown'}),422);ck(true,'unsupported quick response is rejected');
 await phone('a','task_list_reply',itemInput(a,task.id,{choice:'reply',text:''}),422);ck(true,'empty text reply cannot save');
 const reply=itemInput(a,task.id,{choice:'reply',text:'Need the flour first'});await phone('a','task_list_reply',reply);ck((await owner(read)).events.some(e=>e.note==='Need the flour first'),'phone text reply reaches owner activity without requiring a Chat reply click');
 const reminder=itemInput(await readPhone('a'),task.id,{days:30,timezone:'America/Phoenix'});await phone('a','task_list_remind',reminder);ck((await readPhone('a')).items[0].followthrough.reminder.state==='pending','Remind in 30 days saves a real phone-local schedule');
 ck((await phone('a','task_list_remind',reminder)).replayed,'reminder HTTP replay does not duplicate a schedule');
 for(const days of [0,31,'2']){await phone('a','task_list_remind',itemInput(await readPhone('a'),task.id,{days,timezone:'UTC'}),422);ck(true,'phone reminder validates days '+days);}
 await phone('a','task_list_reminder_cancel',itemInput(await readPhone('a'),task.id));ck((await readPhone('a')).items[0].followthrough.reminder.state==='cancelled','phone can cancel its own saved reminder');
 a=await readPhone('a');const opt={share_ref:a.ref,share_revision:a.share_revision,enabled:true,preference_revision:Number(a.followthrough.preferences.revision),request_id:nonce()};await phone('a','task_list_preferences',opt);
 ck(Number((await readPhone('a')).followthrough.preferences.enabled)===1&&Number((await readPhone('b')).followthrough.preferences.enabled)===0,'phone alert opt-in does not opt in another phone');
 panel=await owner(read);const settings={action:'list_followthrough_settings',id:list.id,revision:panel.record.revision,settings_revision:Number(panel.settings.revision),settings:{owner_updates:true,alerts:true,timezone:'America/Phoenix',quiet_start:'22:00',quiet_end:'08:00'},request_id:nonce()};await owner(settings);
 ck((await owner(read)).settings.conversation_id===10,'specialist updates bind the current real private Chat');
 await owner({...settings,request_id:nonce()},409);ck(true,'stale settings revision cannot overwrite a newer save');
 panel=await owner(read);const d=panel.phones.find(d=>d.name==='Shopping'),i=panel.items[0];const assign={action:'list_assign',id:list.id,revision:panel.record.revision,task_id:task.id,task_revision:i.record.revision,assignment_revision:i.assignment_revision,assignee_ref:d.ref,share_revision:d.revision,request_id:nonce()};await owner(assign);
 await phone('a','task_list_reply',claim,403);ck(true,'owner reassignment fences a successful old phone receipt over HTTP');
 b=await readPhone('b');await phone('b','task_list_reply',itemInput(b,task.id,{choice:'blocked',text:'Waiting on owner'}));ck((await owner({action:'read',kind:'task',id:task.id})).record.status==='waiting','Blocked maps to canonical waiting through authenticated holder API');
 await phone('b','task_list_reply',itemInput(await readPhone('b'),task.id,{choice:'done'}));ck((await owner({action:'read',kind:'task',id:task.id})).record.status==='completed','Done closes the real shared item');
 const extra=(await owner({action:'save',kind:'task',title:'Pass the item',list_id:list.id,request_id:nonce()})).record;
 const respond=async(letter,choice,status=200)=>phone(letter,'task_list_reply',itemInput(await readPhone(letter),extra.id,{choice}),status);
 await respond('a','release',409);
 await respond('a','claim');
 await respond('b','release',403);
 const release=itemInput(await readPhone('a'),extra.id,{choice:'release'});
 await phone('a','task_list_reply',release);
 ck((await phone('a','task_list_reply',release)).replayed,'release retry does not repeat the handoff');
 const available=(await readPhone('b')).items.find(i=>i.id===extra.id);
 ck(available.status==='open'&&available.followthrough.assignment==='unassigned','release makes the item available on the second phone');
 await respond('b','claim');
 ck((await readPhone('a')).items.find(i=>i.id===extra.id).followthrough.claimed_by==='Shopping','both holders see the winning voluntary claim');
 await phone('a','task_list_reply',release,403);
 await respond('b','done');
 ck((await readPhone('a')).items.find(i=>i.id===extra.id).status==='completed','next phone checks off released item for both');
 const add=async(letter,title)=>{const v=await readPhone(letter);return phone(letter,'task_list_add',{share_ref:v.ref,share_revision:v.share_revision,list_revision:v.revision,title,request_id:nonce()});};
 const title='Shared apples';
 const newItem=(await add('a',title)).list.items.find(i=>i.title===title);
 ck(!!newItem.remove_ref,'only a newly added item receives removal authority');
 await add('b',title);
 const otherView=await readPhone('b'),otherItem=otherView.items.find(i=>i.id===newItem.id);
 ck(!otherItem.remove_ref&&!otherView.items.find(i=>i.id===task.id).remove_ref,'duplicate adds and owner-created tasks confer no removal authority');
 const removal=(v,i,ref)=>({share_ref:v.ref,share_revision:v.share_revision,task_id:i.id,task_revision:i.revision,remove_ref:ref,request_id:nonce()});
 await phone('b','task_list_remove',removal(otherView,otherItem,newItem.remove_ref),403);
 const ownView=await readPhone('a'),remove=removal(ownView,newItem,newItem.remove_ref);
 await phone('a','task_list_remove',{...remove,task_revision:'stale'},409);
 await phone('a','task_list_remove',remove);
 ck((await phone('a','task_list_remove',remove)).replayed,'retry after removal is acknowledged once');
 ck(!(await readPhone('b')).items.some(i=>i.id===newItem.id)&&(await owner({action:'read',kind:'task',id:newItem.id})).record.title===title,'removal updates both phones and preserves the underlying task');
 const history=await owner(read);ck(history.events.some(e=>e.kind==='completed')&&history.events.every(e=>!('credential_hash' in e)),'owner history retains actual completion without credentials');
 console.log(`TASK_LIST_FOLLOWTHROUGH_API=PASS (${checks} cases)`);
}finally{await server.stop();}
