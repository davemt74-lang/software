import assert from 'node:assert/strict';
import {taskControlsServer} from './fixtures/task-controls-http-v1.mjs';
const server=await taskControlsServer(),url=server.base+'/api/agent-task-controls-v1.php';let checks=0;
const input={owner_key:'1',csrf_token:'fixture',agent_id:7,conversation_id:10,action:'list'};
async function post(body=input,headers={}){const response=await fetch(url,{method:'POST',headers:{'Content-Type':'application/json',...headers},body:typeof body==='string'?body:JSON.stringify(body)});const text=await response.text();let data;try{data=JSON.parse(text);}catch{throw Error(text);}return {response,data};}
async function check(label,fn){await fn();checks++;console.log('PASS '+label);}
try{
  await check('real manual endpoint rejects GET and anonymous use',async()=>{assert.equal((await fetch(url)).status,405);assert.equal((await post(input,{'X-Fixture-Anonymous':'1'})).response.status,401);});
  await check('CSRF owner and participant boundaries hold',async()=>{assert.equal((await post({...input,csrf_token:'wrong'})).response.status,419);assert.equal((await post({...input,owner_key:'2'})).response.status,409);assert.equal((await post(input,{'X-Fixture-Denied':'1'})).response.status,403);assert.equal((await post(input,{'X-Fixture-Participant':'1'})).response.status,403);});
  await check('invalid JSON oversized bodies and private executor fields rejected',async()=>{assert.equal((await post('{')).response.status,422);assert.equal((await post('x'.repeat(18001))).response.status,413);assert.equal((await post({...input,_source_message:1})).response.status,422);assert.equal((await post({...input,action:'confirm_list'})).response.status,422);});
  let saved;
  await check('manual HTTP save returns real canonical task',async()=>{const r=await post({...input,action:'save',kind:'task',title:'API task',notes:'Saved from controls',priority_rating:10,request_id:'http-create-task'});assert.equal(r.response.status,200,JSON.stringify(r.data));saved=r.data.record;assert.equal(saved.title,'API task');assert.equal(saved.priority_rating,10);});
  await check('cross-Agent and cross-account task reads are denied',async()=>{assert.equal((await post({...input,action:'read',kind:'task',id:saved.id,agent_id:8,conversation_id:11})).response.status,403);assert.equal((await post({...input,action:'read',kind:'task',id:saved.id,owner_key:'2',agent_id:9,conversation_id:12},{'X-Fixture-User':'2'})).response.status,403);});
  await check('stale HTTP revisions preserve saved task',async()=>{const r=await post({...input,action:'archive',kind:'task',id:saved.id,revision:'old',request_id:'http-stale-change'});assert.equal(r.response.status,409);const state=await post({...input,action:'read',kind:'task',id:saved.id});assert.equal(state.data.record.archived_at,null);});
  await check('valid HTTP Remind in creates linked canonical schedule',async()=>{const r=await post({...input,action:'remind',kind:'task',id:saved.id,revision:saved.revision,request_id:'http-remind-days',schedule:{days:1,timezone:'America/Phoenix'}});assert.equal(r.response.status,200,JSON.stringify(r.data));assert.equal(r.data.record.reminder.recurrence,'none');assert.equal(r.data.record.reminder.timezone,'America/Phoenix');});
  console.log(`TASK_CONTROLS_API=PASS (${checks} cases)`);
}finally{await server.stop();}
