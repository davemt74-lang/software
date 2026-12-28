// VP3_TEST_PROFILE_CONTENTION=1 node tests/agent-capability-chat-api.mjs
// Two real PHP endpoints with isolated SQL fixtures and one shared session.
// This isolates session serialization, not shared DB or provider latency.
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import net from 'node:net';
import {spawn,execFileSync} from 'node:child_process';
import {setTimeout as wait} from 'node:timers/promises';
export async function checkProfileContention(tmp,post){
  const php=process.env.VP3_PHP_BINARY||'php',site=path.join(tmp,'speech');
  for(const dir of ['api','includes'])fs.mkdirSync(path.join(site,dir),{recursive:true});
  for(const name of fs.readdirSync('includes'))if(name!=='bootstrap.php')fs.symlinkSync(path.resolve('includes',name),path.join(site,'includes',name));
  fs.copyFileSync('api/profile-speech-pa4a.php',path.join(site,'api/profile-speech-pa4a.php'));
  fs.copyFileSync('tests/fixtures/profile-speech-api-pa4a-bootstrap.php',path.join(site,'includes/bootstrap.php'));
  const config=path.join(site,'fixture.json'),log=path.join(site,'timing.jsonl');
  const invoke=action=>execFileSync(php,['tests/fixtures/profile-speech-api-pa4a-db.php',action,config,'{}'],{encoding:'utf8'});
  const init=JSON.parse(invoke('init'));
  const reservation=net.createServer();
  await new Promise(r=>reservation.listen(0,'127.0.0.1',r));
  const port=reservation.address().port;
  await new Promise(r=>reservation.close(r));
  const host='127.0.0.1:'+port,url='http://'+host+'/api/profile-speech-pa4a.php';
  const server=spawn(php,['-d','session.save_path='+tmp,'-S',host,'-t',site],{stdio:'ignore',env:{...process.env,
    VP3_PA3_ROOT:process.cwd(),VP3_PA3_CONFIG:config,VP3_PA4A_PROVIDER_LOG:log}});
  try{
    const cookie='PHPSESSID=sharedspeech',headers={Cookie:cookie,'X-Fixture-User':'1','X-Fixture-Now':String(init.now)};
    const own={chat_conversation_id:11,chat_agent_id:7,tab_id:'a'.repeat(32),client_instance_id:'c'.repeat(32)};
    const read=()=>fetch(url+'?'+new URLSearchParams({...own,action:'owner_state'}),{headers}).then(r=>r.json());
    let state;
    for(let i=0;i<50&&!state;i++){try{state=await read();}catch{await wait(50);}}
    const item=state.items.find(i=>i.id===init.item_id);
    const deliver=(revision,mode)=>fetch(url,{method:'POST',headers:{...headers,'Content-Type':'application/json','X-Fixture-Delivery-Mode':mode},
      body:JSON.stringify({...own,action:'owner_delivery',item_id:item.id,revision,mode:'automatic',csrf_token:'pa3-fixture-csrf'})}).then(r=>r.json());
    const conversation_id=(await post('chat-v236.php','',{action:'new'})).data.conversation_id;
    async function sample(phase){
      const metrics={};
      for(const [key,endpoint,message,options] of [
        ['typed','chat-v236.php','What is photosynthesis?',{}],
        ['voice','chat-stream-v121.php','How is your day going?',{input_mode:'voice'}],
        ['image','chat-v236.php','Generate an image of a red fox',{}]
      ]){
        const t=performance.now();
        const {data,body}=await post(endpoint,message,{...options,conversation_id,idempotency_key:'shared-'+phase+'-'+key},{
          Cookie:cookie,'X-Fixture-Shared-Session':'1','X-Fixture-Images-Ready':'1','X-VP3-Conversation-Trace':'1'});
        metrics[key]=Math.round(performance.now()-t);
        assert(data?.ok&&metrics[key]<3000,phase+' '+key+' '+metrics[key]+' ms '+body.slice(0,320));
        if(key==='image')assert.equal(data.tool_receipt?.capability,'images.generate');
        else assert(data.answer&&data.conversation_trace_v1?.events.some(e=>e.stage==='server.route'),body.slice(-450));
      }
      console.log(phase,metrics);
    }
    await sample('control');
    const delayed=deliver(item.revision,'stall_lookup');
    for(let i=0;i<150&&!fs.existsSync(log);i++)await wait(20);
    const event=JSON.parse(fs.readFileSync(log,'utf8').trim());
    assert.equal(event.operation,'lookup');assert.equal(event.session_active,false);
    await sample('during 16s lookup');
    const result=await delayed;assert.equal(result.ok,true);
    const retry=await deliver(result.item.revision,'normal');
    assert.equal(retry.chat_message_id,result.chat_message_id);
    console.log('PASS shared session remains responsive and replay keeps the same saved card');
  }finally{
    if(server.exitCode===null){const done=new Promise(r=>server.once('exit',r));server.kill();await done;}
    invoke('cleanup');
  }
}
