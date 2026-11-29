import assert from 'node:assert/strict';
import {randomBytes} from 'node:crypto';
import {startProfileWorkspaceServer} from './fixtures/profile-specialist-workspace-server.mjs';

// Real production HTTP/session/SQL boundaries, installed SM1 and a local model
// dispatch spy. No provider, notification or live visitor is contacted.
const server=await startProfileWorkspaceServer({analytics:false,specialistManagement:true});
let checks=0;
const check=(truth,label)=>{assert.ok(truth,label);++checks;console.log('PASS '+label);};
const id=()=>randomBytes(16).toString('hex');
try{
  const login=await fetch(server.base+'/session'),session=await login.json();
  const headers={Cookie:login.headers.get('set-cookie').split(';')[0],'X-VP3-Working-Attention':session.binding};
  const scope={chat_agent_id:7,chat_conversation_id:11},cid=session.seed.primary;
  async function request(action,input={},method='GET'){
    const url=new URL(server.base+'/api/profile-specialist-workspace-v1.php'),payload={action,...scope,...input};
    const options={method,headers:{...headers}};
    if(method==='POST'){options.headers['Content-Type']='application/json';options.body=JSON.stringify({...payload,csrf_token:session.csrf});}
    else for(const [key,value]of Object.entries(payload))url.searchParams.set(key,String(value));
    const response=await fetch(url,options),body=await response.json();return {response,body};
  }
  async function success(action,input={},method='GET'){
    const result=await request(action,input,method);
    assert.equal(result.response.status,200,JSON.stringify(result.body));assert.equal(result.body.ok,true,JSON.stringify(result.body));
    assert.deepEqual(result.body.scope,{owner_user_id:1,...scope});assert.equal(result.body.working_attention_binding,session.binding);
    return result.body.data;
  }
  const state=async()=>(await fetch(server.base+'/fixture/state',{headers})).json();
  async function setEnabled(enabled){
    const response=await fetch(server.base+'/fixture/control',{method:'POST',headers:{...headers,'Content-Type':'application/json'},
      body:JSON.stringify({action:enabled?'specialist_enable':'specialist_disable'})});
    assert.equal(response.status,200,await response.text());
  }
  const view=()=>success('conversation',{public_conversation_id:cid});
  const prepare=(source,supersedes)=>({public_conversation_id:cid,turn_id:source.current_turn.turn_id,revision:source.current_turn.revision,
    source_revision:source.source.source_revision,prepare_request_id:id(),instruction:'Prepare a short private reply for review.',
    ...(supersedes?{supersedes_request_id:supersedes}:{})});
  let thread=await view();
  const claimed=await success('conversation_action',{public_conversation_id:cid,turn_id:thread.current_turn.turn_id,revision:thread.current_turn.revision,
    operation:'claim',request_id:id()},'POST');
  check(claimed.current_turn.can_reply,'owner can claim the exact conversation while private Profile is disabled');
  thread=await view();
  check(!thread.assistance.can_prepare&&thread.assistance.reason==='specialist_user_disabled','successful scoped conversation read explains installed disabled Profile assistance');
  check(thread.conversation.can_manual_reply&&thread.current_turn.can_reply,'private specialist policy preserves the canonical manual reply grant');
  const before=await state(),deniedWire=prepare(thread);
  const denied=(await success('draft_prepare',deniedWire,'POST')).draft;
  check(denied.state==='failed'&&denied.reason==='specialist_user_disabled'&&!denied.can_resume&&!denied.can_regenerate&&!denied.attempted,
    'production draft prepare returns HTTP200 terminal specialist denial without claiming inference');
  let stored=await state();
  check(stored.provider_dispatches.length===0,'disabled private Profile does not reach the model dispatch spy');
  check(JSON.stringify(stored.profile_agent_messages)===JSON.stringify(before.profile_agent_messages)
    &&JSON.stringify(stored.profile_agent_handoff_operations_pa3)===JSON.stringify(before.profile_agent_handoff_operations_pa3),
    'denied private draft changes no public messages or owner handoff operation');
  const recovered=(await success('draft_status',{public_conversation_id:cid,prepare_request_id:deniedWire.prepare_request_id})).draft;
  check(recovered.prepare_request_id===deniedWire.prepare_request_id&&recovered.state==='failed'&&!recovered.can_resume,'GET recovers the exact denied saved request without replay');

  await setEnabled(true);
  thread=await view();
  check(thread.assistance.can_prepare&&(await state()).provider_dispatches.length===0,'enabling Profile and reading its source does not start inference');
  const oldRetry=(await success('draft_prepare',deniedWire,'POST')).draft;
  check(oldRetry.state==='failed'&&oldRetry.reason==='specialist_user_disabled'&&!oldRetry.can_resume&&oldRetry.can_regenerate
    &&(await state()).provider_dispatches.length===0,'the old denied request stays terminal after re-enable and offers explicit regeneration only');
  const freshWire=prepare(thread,deniedWire.prepare_request_id),fresh=(await success('draft_prepare',freshWire,'POST')).draft;
  check(fresh.state==='ready'&&fresh.current&&fresh.prepare_request_id===freshWire.prepare_request_id,'explicit fresh request is prepared under the current specialist assignment');
  stored=await state();
  check(stored.provider_dispatches.length===1&&stored.provider_dispatches[0]===freshWire.prepare_request_id,'fresh explicit request performs one exact local model dispatch');
  check(!('specialist_assignment' in fresh.source)&&!('specialist_receipt' in fresh.source),'private assignment and execution receipt are excluded from the client source');

  await setEnabled(false);await setEnabled(true);
  const superseded=(await success('draft_status',{public_conversation_id:cid,prepare_request_id:freshWire.prepare_request_id})).draft;
  check(superseded.state==='failed'&&superseded.reason==='specialist_superseded_assignment'&&!superseded.can_resume&&superseded.can_regenerate&&superseded.text==='',
    'off/on invalidates the old prepared result and withholds its text');
  const retried=(await success('draft_prepare',freshWire,'POST')).draft;
  check(retried.state==='failed'&&retried.reason==='specialist_superseded_assignment'&&(await state()).provider_dispatches.length===1,
    'same-ID retry cannot revive a superseded specialist assignment');
  const latestWire=prepare(await view(),freshWire.prepare_request_id),latest=(await success('draft_prepare',latestWire,'POST')).draft;
  check(latest.state==='ready'&&(await state()).provider_dispatches.length===2,'another explicit fresh request succeeds after the assignment changes');

  await setEnabled(false);thread=await view();
  const reply={public_conversation_id:cid,turn_id:thread.current_turn.turn_id,revision:thread.current_turn.revision,
    operation:'reply',request_id:id(),message:'The owner can still answer manually with the private specialist disabled.'};
  const staleSend=await request('conversation_action',{...reply,prepare_request_id:latestWire.prepare_request_id},'POST');
  check(staleSend.response.status===409,'the old generated-draft control cannot bypass current specialist policy');
  reply.request_id=id();
  const sent=await success('conversation_action',reply,'POST'),duplicate=await success('conversation_action',reply,'POST');
  check(sent.message_id>0&&duplicate.message_id===sent.message_id&&duplicate.duplicate,'manual reply succeeds and repeated exact submission recovers one durable receipt');
  stored=await state();const ownerMessages=stored.profile_agent_messages.filter(message=>Number(message.conversation_id)===cid&&message.sender_type==='owner');
  check(ownerMessages.length===1&&ownerMessages[0].message===reply.message&&stored.provider_dispatches.length===2,
    'disabled specialist leaves one exact owner-written reply and causes no new inference');
  check(server.readWriteFailure()==='','availability and draft-status GETs remain read-only with installed SM1');
  console.log('PROFILE_OWNER_DRAFT_SPECIALIST_HTTP_V1=PASS ('+checks+' checks; sqlite HTTP)');
}catch(error){console.error(server.logs());throw error;}
finally{await server.close();}
