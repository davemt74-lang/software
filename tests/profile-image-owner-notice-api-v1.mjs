import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import net from 'node:net';
import {spawn,spawnSync} from 'node:child_process';

const root=process.cwd(),tmp=fs.mkdtempSync(path.join(os.tmpdir(),'vp3-image-owner-notice-api-'));
const php=process.env.VP3_PHP_BINARY||'php',config=path.join(tmp,'fixture.json'),fixture=path.resolve('tests/fixtures/profile-image-owner-notice-api-db-v1.php');
const invoke=(action,...args)=>{const r=spawnSync(php,[fixture,action,config,...args.map(String)],{encoding:'utf8'});assert.equal(r.status,0,r.stderr||r.stdout);return r.stdout;};
let seed=JSON.parse(invoke('init')),checks=0,logs='';
const check=(ok,label)=>{assert.ok(ok,label+'\n'+logs.slice(-1600));checks++;console.log('PASS '+label);};
fs.mkdirSync(path.join(tmp,'includes'));fs.mkdirSync(path.join(tmp,'api'));
for(const name of fs.readdirSync('includes'))if(name!=='bootstrap.php')fs.symlinkSync(path.resolve('includes',name),path.join(tmp,'includes',name));
fs.copyFileSync('api/profile-agent.php',path.join(tmp,'api/profile-agent.php'));
fs.copyFileSync('api/chat-notifications-brain-v240.php',path.join(tmp,'api/chat-notifications-brain-v240.php'));
fs.copyFileSync('tests/fixtures/profile-image-edit-api-bootstrap-v1.php',path.join(tmp,'includes/bootstrap.php'));
fs.writeFileSync(path.join(tmp,'boot.php'),`<?php require __DIR__.'/includes/bootstrap.php';header('Content-Type: application/json');echo json_encode(['csrf'=>csrf_token()]);`);
const reservation=net.createServer();await new Promise(r=>reservation.listen(0,'127.0.0.1',r));const port=reservation.address().port;await new Promise(r=>reservation.close(r));
const child=spawn(php,['-d','display_errors=0','-S',`127.0.0.1:${port}`,'-t',tmp],{env:{...process.env,VP3_PA3_ROOT:root,VP3_PA3_CONFIG:config},stdio:['ignore','ignore','pipe']});child.stderr.on('data',v=>logs+=v);
const base=`http://127.0.0.1:${port}`,headers=(owner=1,readOnly=false)=>({'X-Fixture-User':String(owner),Cookie:`PHPSESSID=ownerNotice${owner}`,...readOnly?{'X-Fixture-Read-Only':'1'}:{}});
const fields=(kind='result')=>({action:'owner_image_notice',conversation_id:seed.cid,request_id:seed.request_id,kind,...kind==='reference'?{reference_id:11}:{},preview:'1'});
async function get(input=fields(),owner=1,readOnly=false){const response=await fetch(base+'/api/profile-agent.php?'+new URLSearchParams(input),{headers:headers(owner,readOnly)});return {status:response.status,headers:response.headers,bytes:Buffer.from(await response.arrayBuffer())};}
async function post(endpoint,input,owner=1){
    const response=await fetch(base+'/api/'+endpoint,{method:'POST',headers:{...headers(owner),'Content-Type':'application/json'},body:JSON.stringify(input)});
    const text=await response.text();let data;try{data=JSON.parse(text);}catch{throw Error('Invalid native API response: '+text+'\n'+logs.slice(-1600));}
    return {status:response.status,data};
}
try{
    let ready=false,boot;for(let i=0;i<80;i++){try{const r=await fetch(base+'/boot.php',{headers:headers()});if(r.status===200){boot=await r.json();ready=true;break;}}catch{}await new Promise(r=>setTimeout(r,25));}assert.ok(ready,logs);
    let r=await get();check(r.status===200&&r.headers.get('content-type')==='image/png'&&r.bytes.equals(Buffer.from(invoke('png',1024,127),'base64')),'real owner endpoint returns the exact completed result');
    check(r.headers.get('cache-control')==='private, no-store'&&r.headers.get('x-content-type-options')==='nosniff'&&r.headers.get('cross-origin-resource-policy')==='same-origin'&&r.headers.get('content-security-policy')==="default-src 'none'; sandbox",'private result response forbids shared caching, sniffing and cross-origin use');
    r=await get(fields('reference'));check(r.status===200&&r.bytes.equals(Buffer.from(invoke('png',2,11),'base64')),'real owner reference endpoint returns the frozen source pixels');
    const download=fields();delete download.preview;r=await get(download);check(r.status===200&&r.headers.get('content-disposition').startsWith('attachment;')&&r.bytes.equals(Buffer.from(invoke('png',1024,127),'base64')),'result download retains the same canonical private proof');
    const before=invoke('state'),readOnlyResult=await get(fields(),1,true),readOnlyReference=await get(fields('reference'),1,true);
    check(readOnlyResult.status===200&&readOnlyReference.status===200&&invoke('state')===before,'actual read-only image requests create no work, events, messages or usage');
    for(const owner of [0,2,4]){r=await get(fields(),owner);check((owner===0?r.status===401:[403,404].includes(r.status))&&!r.bytes.equals(Buffer.from(invoke('png',1024,127),'base64')),'user '+owner+' cannot address the owner-only render');}
    for(const [patch,label] of [[{request_id:'f'.repeat(32)},'unknown request'],[{conversation_id:seed.cid+1000},'wrong conversation'],[{kind:'input'},'unsupported kind'],[{reference_id:11},'reference selector on result'],[{request_id:'not-hex'},'malformed request'],[{conversation_id:'01'},'noncanonical conversation'],[{file_path:'/private/output.png'},'arbitrary path'],[{preview:'yes'},'malformed preview']]){r=await get({...fields(),...patch});check([404,422].includes(r.status),label+' fails closed');}
    invoke('change','unselected_reference');
    for(const reference_id of [0,13,99,'01']){r=await get({...fields('reference'),reference_id});check([404,422].includes(r.status),'unselected or malformed reference '+reference_id+' is denied');}
    const posted=await fetch(base+'/api/profile-agent.php',{method:'POST',headers:{...headers(),'Content-Type':'application/json'},body:JSON.stringify({...fields(),csrf_token:boot.csrf})});check(posted.status===405,'owner image-use endpoint rejects POST even with valid CSRF');await posted.arrayBuffer();
    r=await get({...fields(),chat_conversation_id:11,chat_agent_id:7});check(r.status===200,'native Chat scope permits the exact currently owned Chat and Agent');
    for(const patch of [{chat_conversation_id:13,chat_agent_id:9},{chat_conversation_id:11,chat_agent_id:8},{chat_conversation_id:11}]){r=await get({...fields(),...patch});check([403,404,422].includes(r.status),'wrong or incomplete native Chat binding is denied');}
    const chat={csrf_token:boot.csrf,chat_conversation_id:11,chat_agent_id:7,tab_id:'c'.repeat(32)},native='chat-notifications-brain-v240.php';
    let live=await post(native,{...chat,action:'doorbell_presence',visible:true,presence_sequence:1});
    check(live.status===200&&live.data.accepted,'actual Main Chat records the current owner tab');
    live=await post(native,{...chat,action:'doorbell_list',retained_turn_ids:[]});
    const current=live.data.turns?.find(turn=>turn.conversation_id===seed.cid);
    check(live.status===200&&current?.image_uses.items[0].request_id===seed.request_id&&current.state==='replied','actual native list discovers a completed Agent-mode render with its exact image projection');
    const deliveryFields={...chat,action:'doorbell_delivery',turn_id:current.turn_id,revision:current.revision};
    const delivered=await post(native,deliveryFields),recovered=await post(native,deliveryFields);
    check(delivered.status===200&&recovered.status===200&&recovered.data.chat_message_id===delivered.data.chat_message_id&&recovered.data.delivery_id===delivered.data.delivery_id,'actual delivery retry recovers the same saved native card after a lost acknowledgment');
    const visible=delivered.data.turn.image_uses.items[0];
    check(visible.presentation_needed&&!visible.read,'actual saved-card response leaves the render unread before visible acknowledgment');
    live=await post(native,{...chat,action:'doorbell_ack',turn_id:current.turn_id,revision:current.revision,delivery_id:delivered.data.delivery_id,chat_message_id:delivered.data.chat_message_id,
        image_uses:[Object.fromEntries(['request_id','source_hash','attention_id','wake_generation'].map(key=>[key,visible[key]]))]});
    check(live.status===200&&live.data.turn.image_uses.items[0].read&&live.data.turn.pickup_deadline_ms===null&&live.data.turn.responder==='agent','actual visible image ACK records reading without taking over or starting pickup');
    const reply={...chat,action:'doorbell_reply',turn_id:current.turn_id,revision:live.data.turn.revision,conversation_id:seed.cid,request_id:'e'.repeat(32),message:'Thanks for creating this with my reference images.'};
    const sent=await post('profile-agent.php',reply),retry=await post('profile-agent.php',reply);
    check(sent.status===200&&retry.status===200&&sent.data.message_id===retry.data.message_id&&retry.data.duplicate,'actual owner reply and lost-response retry save one visitor message');
    const answered=await fetch(base+'/api/profile-agent.php?'+new URLSearchParams({action:'conversation_messages',conversation_id:seed.cid}),{headers:headers()});
    const history=await answered.json();
    check(answered.status===200&&history.messages.filter(message=>message.sender_type==='owner'&&message.message===reply.message).length===1,'the replied text is present once in the exact public visitor conversation');
    r=await get();check(r.status===200&&r.bytes.equals(Buffer.from(invoke('png',1024,127),'base64')),'completed image remains privately verifiable after its owner reply');
    invoke('change','catalog_off');invoke('change','profile_off');r=await get(fields('reference'));check(r.status===200,'owner historical reference survives public catalog disablement and retired Profile Agent');r=await get();check(r.status===200,'owner historical result survives public Profile disablement');
    seed=JSON.parse(invoke('init'));invoke('change','main_chat');r=await get();check(r.status===200,'standalone owner Profile review does not add a Main Chat permission requirement');r=await get({...fields(),chat_conversation_id:11,chat_agent_id:7});check([403,404].includes(r.status),'native-scoped image still requires current Main Chat access');
    for(const change of ['reference_bytes','reference_deleted','reference_revision','reference_foreign','result_missing','result_bytes','receipt','row_state','owner_inactive','account','profile','profile_chat']){
        seed=JSON.parse(invoke('init'));invoke('change',change);r=await get(fields(change.startsWith('reference')?'reference':'result'));
        check((['owner_inactive','account'].includes(change)?r.status===401:[403,404].includes(r.status)),change.replaceAll('_',' ')+' cannot expose stale or unproved pixels over HTTP');
    }
    check(!/PHP (Warning|Fatal)|Uncaught|Fatal error/.test(logs),'actual image-use requests produce no PHP runtime diagnostics');
    console.log(`PROFILE_IMAGE_OWNER_NOTICE_API_V1=PASS (${checks} checks; ${seed.driver})`);
}finally{child.kill('SIGTERM');await new Promise(r=>child.once('exit',r));invoke('cleanup');fs.rmSync(tmp,{recursive:true,force:true});}
