import assert from 'node:assert/strict';
import {randomBytes} from 'node:crypto';
import {startProfileWorkspaceServer} from './fixtures/profile-specialist-workspace-server.mjs';

// Real authenticated HTTP dispatch over isolated canonical SQL records.
const server=await startProfileWorkspaceServer({replyFollowthrough:true});
let checks=0;const check=(ok,label)=>{assert.ok(ok,label);checks++;console.log('PASS '+label);};
try{
  const login=await fetch(server.base+'/session'),session=await login.json();
  const headers={Cookie:login.headers.get('set-cookie').split(';')[0],'X-VP3-Working-Attention':session.binding};
  const seed=session.seed.reply_followthrough;
  const request=async(action,input={},method='GET',overrides={})=>{
    const url=new URL(server.base+'/api/profile-specialist-workspace-v1.php'),payload={action,chat_agent_id:7,chat_conversation_id:11,...input};
    const options={method,headers:{...headers,...overrides}};
    if(method==='POST'){options.headers['Content-Type']='application/json';options.body=JSON.stringify({csrf_token:session.csrf,...payload});}
    else for(const [key,value]of Object.entries(payload))url.searchParams.set(key,String(value));
    const response=await fetch(url,options),body=await response.json();return {response,body};
  };
  const read=async(name='failed')=>{
    const target=seed[name],result=await request('reply_followthrough',{public_conversation_id:target.cid,reply_message_id:target.message_id});
    assert.equal(result.response.status,200,JSON.stringify(result.body));return result.body.data;
  };
  const stored=async()=>(await fetch(server.base+'/fixture/state',{headers})).json();
  const control=async(action,name='failed')=>{const r=await fetch(server.base+'/fixture/control',{method:'POST',headers:{...headers,'Content-Type':'application/json'},body:JSON.stringify({action,case:name})});assert.equal(r.status,200,await r.text());};
  const payload=(item,operation='reviewed',extra={})=>({public_conversation_id:item.conversation_id,reply_message_id:item.message_id,operation,revision:item.revision,source_revision:item.source_revision,request_id:randomBytes(16).toString('hex'),...extra});
  const before=await stored();const failed=await read(),uncertain=await read('uncertain');
  check(failed.reply_followthrough.contract==='vp3.profile-reply-followthrough.v1'&&failed.item.reason==='notification_failed'&&failed.item.eligible&&failed.item.can_review,'real GET exposes current failed-notification review with exact source and action authority');
  check(uncertain.item.reason==='notification_unconfirmed'&&uncertain.item.evidence.notification_status==='uncertain','interrupted notification remains unconfirmed rather than failed or delivered');
  check(failed.item.crm_contact?.id===seed.failed.crm_contact_id&&failed.item.crm_contact.url==='/contacts.php?edit_cloud='+seed.failed.crm_contact_id,'current verified owner-contact consent supplies its exact CRM destination');
  const report=(await request('overview')).body.data.report;
  check(report.findings.some(source=>source.ref==='profile:reply:'+seed.failed.message_id&&source.profile_source_kind==='reply'
    &&source.url==='/profile-agent.php?tab=inbox&conversation='+seed.failed.cid+'&reply_message_id='+seed.failed.message_id),'current Profile report includes the exact failed saved-reply source');
  for(const name of ['sent','viewed','no_consent']){const value=await read(name);check(value.item?.can_review===true&&value.item.eligible===false&&value.item.reason===null,name+' reply is privately reviewable without automatic attention');}
  check((await read('obsolete')).item===null,'a newer visitor message suppresses the obsolete reply source');
  const wrong=(await request('reply_followthrough',{public_conversation_id:seed.failed.cid,reply_message_id:seed.viewed.message_id})).body.data;
  check(wrong.item===null&&wrong.reply_followthrough.items.every(item=>item.conversation_id===seed.failed.cid),'mismatched reply ID cannot borrow another conversation source');
  check(JSON.stringify(before)===JSON.stringify(await stored())&&server.readWriteFailure()==='','all source projections are read-only and dispatch no model or mail work');
  const mark=payload(failed.item);
  for(const [input,method,extra,status,label]of[
    [mark,'GET',{},405,'GET cannot mutate review state'],
    [{...mark,csrf_token:'wrong'},'POST',{},419,'wrong CSRF cannot change a reply review'],
    [mark,'POST',{'X-VP3-Working-Attention':'wrong'},403,'wrong private-session binding cannot change a reply review'],
    [{...mark,chat_agent_id:8},'POST',{},403,'another private Agent cannot inherit review authority'],
    [{...mark,revision:999},'POST',{},409,'stale disposition revision cannot change the current reply'],
    [{...mark,reply_message_id:seed.viewed.message_id},'POST',{},409,'foreign conversation/message binding is rejected'],
    [{...mark,operation:'send'},'POST',{},422,'review endpoint has no outgoing-message operation']
  ])check((await request('reply_followthrough_action',input,method,extra)).response.status===status,label);
  const first=await request('reply_followthrough_action',mark,'POST');assert.equal(first.response.status,200,JSON.stringify(first.body));
  const duplicate=await request('reply_followthrough_action',mark,'POST');
  check(first.body.data.item.state==='reviewed'&&first.body.data.item.revision===1&&first.body.data.duplicate===false&&duplicate.body.data.duplicate===true,'same immutable review request recovers its durable result exactly once');
  check((await request('reply_followthrough_action',{...mark,operation:'reopen'},'POST')).response.status===409,'reusing the request ID for a different operation is rejected');
  const afterReview=await stored();
  check(afterReview.profile_reply_followthrough_operations_v1.length===1&&afterReview.profile_agent_messages.length===before.profile_agent_messages.length
    &&JSON.stringify(afterReview.profile_visitor_reply_events_v1)===JSON.stringify(before.profile_visitor_reply_events_v1)&&afterReview.provider_dispatches.length===0,'disposition change does not save another reply, retry a notification, or prepare a model draft');
  const noConsent=(await read('no_consent')).item,reviewAt=Date.now()+3600000;
  const schedule=await request('reply_followthrough_action',payload(noConsent,'review_later',{review_at_ms:reviewAt}),'POST');
  check(schedule.response.status===200&&schedule.body.data.item.state==='later'&&schedule.body.data.item.review_at_ms===reviewAt&&!schedule.body.data.item.eligible,'owner-selected internal reminder is allowed without notification consent');
  await control('rpf_viewed','no_consent');check((await read('no_consent')).item.state==='later','a verified view does not erase the owner’s explicit reminder');
  await control('rpf_due','no_consent');check((await read('no_consent')).item.reason==='owner_review_due'&&(await read('no_consent')).item.eligible,'a due internal reminder becomes current attention for its exact saved reply');
  const prior=(await read('uncertain')).item;await control('rpf_new_owner','uncertain');
  check((await request('reply_followthrough_action',payload(prior),'POST')).response.status===409,'a new owner reply invalidates an action based on the superseded source');
  await control('rpf_history');
  const ownerRead=async(cid,mid=null)=>{
    const url=new URL(server.base+'/api/profile-agent.php');url.searchParams.set('action','conversation_messages');url.searchParams.set('conversation_id',String(cid));if(mid!==null)url.searchParams.set('reply_message_id',String(mid));
    const response=await fetch(url,{headers});return {response,body:await response.json()};
  };
  const exact=await ownerRead(seed.failed.cid,seed.failed.message_id),latest=await ownerRead(seed.failed.cid);
  check(exact.response.status===200&&exact.body.selected_reply_message_id===seed.failed.message_id&&exact.body.messages.at(-1).id===seed.failed.message_id
    &&!exact.body.messages.some(m=>m.message==='Later portal history 130.'),'portal fallback bounds its actual history at the exact saved owner reply');
  check(latest.body.messages.length===120&&latest.body.messages.at(-1).message==='Later portal history 130.'&&!latest.body.messages.some(m=>m.id===seed.failed.message_id),'ordinary latest portal history keeps its existing 120-message bound');
  check((await ownerRead(seed.failed.cid,seed.viewed.message_id)).response.status===404&&(await ownerRead(seed.failed.cid,'01')).response.status===422,'portal exact read rejects another conversation’s reply and noncanonical identifiers');
  const viewed=(await read('viewed')).item;await control('revoke');
  const denied=await request('reply_followthrough',{public_conversation_id:seed.viewed.cid,reply_message_id:seed.viewed.message_id});
  check(denied.response.status===403&&!denied.body.data&&(await request('reply_followthrough_action',payload(viewed),'POST')).response.status===403,'revoked private Profile authority cannot read or mutate saved reply follow-up');
  check(server.readWriteFailure()==='','real report and portal GETs remain read-only through source failures');
  console.log(`PROFILE_REPLY_FOLLOWTHROUGH_HTTP=PASS (${checks} checks)`);
}catch(error){console.error(server.logs());throw error;}
finally{await server.close();}
