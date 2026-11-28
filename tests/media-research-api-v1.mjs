import assert from 'node:assert/strict';
import {createHash,randomUUID} from 'node:crypto';
import {readFileSync} from 'node:fs';
import {join} from 'node:path';
import {startMediaResearchFixture} from './media-research-fixture-v1.mjs';

// Real PHP JSON and typed/NDJSON endpoints. Host identity and public transports
// are controlled; source checks, receipts, archive and reminders are production.
const f=await startMediaResearchFixture();
let checks=0;
const equal=(actual,expected,label)=>{assert.deepEqual(actual,expected,label);checks++;};
const ok=(value,label)=>{assert.ok(value,label);checks++;};
async function accepted(promise,status=200){
  const r=await promise;equal(r.response.status,status,r.raw);equal(r.data.ok,status===200,r.raw);
  equal(r.response.headers.get('cache-control'),'private, no-store');return r.data;
}
const read=async(reference,extra={})=>(await accepted(f.research('read',{reference,...extra}))).research;
const save=(entry,saved,revision=entry.saved.revision,key=randomUUID(),extra={})=>f.research('save',{
  reference:entry.reference,result_hash:entry.result_hash,expected_revision:revision,request_id:key,saved,...extra});
const count=async table=>Number((await f.rows('SELECT COUNT(*) AS n FROM '+table))[0].n);
const providerCount=()=>count('fixture_research_provider_calls');
const voiceBody=(message,key,extra={})=>({conversation_id:14,agent_context:{user_agent_id:7},csrf_token:'fixture',message,idempotency_key:key,...extra});
const voice=async body=>{const r=await f.request('/api/chat-stream-v121.php?agent=7',body);return {...r,events:r.raw.trim().split('\n').filter(Boolean).map(line=>JSON.parse(line))};};
const done=r=>{const value=r.events.find(event=>event.type==='done')?.data;ok(value,r.raw);return value;};
const cacheFor=body=>JSON.parse(readFileSync(join(f.root,'private/runtime-v125/idempotency',
  createHash('sha1').update('voice-chat:user-1:agent-7|'+body.idempotency_key).digest('hex')+'.json'),'utf8')).result;
try{
  await accepted(f.json('/api/media-research-v1.php'),405);
  await accepted(f.research('list',{view:'recent'},{'X-Fixture-Anonymous':'1'}),401);
  await accepted(f.research('list',{view:'recent',csrf_token:'wrong'}),419);
  await accepted(f.research('list',{view:'recent'},{'X-Fixture-Denied':'1'}),403);
  for(const body of ['{','[]','null','x'.repeat(16385)]){
    const response=await fetch(f.base+'/api/media-research-v1.php',{method:'POST',headers:{Cookie:f.cookie,'Content-Type':'application/json'},body});
    equal(response.status,body.length>16384?413:422);equal((await response.json()).ok,false);
  }
  const wrongType=await fetch(f.base+'/api/media-research-v1.php',{method:'POST',headers:{Cookie:f.cookie,'Content-Type':'text/plain'},body:'{}'});
  equal(wrongType.status,415);
  await accepted(f.research('unknown'),422);
  for(const extra of [{agent_id:'7'},{conversation_id:0},{owner_user_id:2},{query:'x'.repeat(121)},{query:'bad\nquery'},
    {limit:0},{limit:21},{cursor:[]},{view:'all'},{metadata:{body:'forged'}}])
    await accepted(f.research('list',{view:'recent',...extra}),422);
  for(const reference of [{kind:'initiative',run_id:'1'},{kind:'initiative',run_id:0},{kind:'saved',id:'bad'},
    {kind:'chat',message_id:true},{kind:'raw',title:'Forged source'},{...f.seed.private.reference,title:'extra'},[]])
    await accepted(f.research('read',{reference}),422);
  await accepted(f.research('read',{reference:f.seed.private.reference,conversation_id:12}),403);
  await accepted(f.research('read',{reference:f.seed.private.reference,agent_id:8,conversation_id:12}),404);
  await accepted(f.research('read',{reference:f.seed.private.reference,agent_id:9,conversation_id:13},{'X-Fixture-User':'2'}),404);

  const beforeRead=await f.counts(),beforeProvider=await providerCount();
  const initial=await read(f.seed.private.reference);
  equal([initial.protocol,initial.delivery,initial.title,initial.origin.message_id],
    ['vp3_media_research_v1','private','wood fired oven temperature',null]);
  equal(initial.sources.length,2);ok(initial.body.length>30);ok(initial.brief);
  equal((await read(f.seed.pending.reference)).delivery,'pending');
  equal((await read(f.seed.delivered.reference)).origin.message_id,f.seed.delivered.message_id);
  equal((await read(f.seed.empty.reference)).status,'no_matches');
  equal((await read(f.seed.old.reference)).checked_at,f.seed.old.result.initiative_tool_result.output.checked_at);
  equal((await read(f.seed.private.reference,{conversation_id:15})).origin.conversation_id,14);
  equal(await f.counts(),beforeRead,'Read/list/open do not create Chat, jobs, reminders or receipts.');
  equal(await providerCount(),beforeProvider,'Opening saved evidence performs no provider request.');

  await f.helper('more',{title:'public garden planning',count:8});
  const first=(await accepted(f.research('list',{view:'recent',limit:3}))).library;
  equal(first.items.length,3);ok(first.next_cursor);const seen=new Set(first.items.map(item=>item.result_hash));
  let cursor=first.next_cursor,pages=0;
  while(cursor){
    const p=(await accepted(f.research('list',{view:'recent',limit:3,cursor}))).library;
    for(const item of p.items){ok(!seen.has(item.result_hash),'An archive page never repeats an earlier result.');seen.add(item.result_hash);}
    cursor=p.next_cursor;ok(++pages<12,'Archive cursor advances.');
  }
  equal(seen.size,13,'All thirteen reports, including the older report, are discoverable.');
  equal((await accepted(f.research('list',{view:'recent',query:'public garden'}))).library.items.length,8);
  equal((await accepted(f.research('list',{view:'recent',query:'unmatched public subject'}))).library.items,[]);
  await accepted(f.research('list',{view:'recent',cursor:first.next_cursor,query:'other'}),422);
  await accepted(f.research('list',{view:'saved',cursor:first.next_cursor}),422);
  await accepted(f.research('list',{view:'recent',cursor:first.next_cursor,conversation_id:15}),422);

  const key=randomUUID(),beforeSave=await f.counts();
  const saved=await accepted(save(initial,true,0,key));
  equal([saved.replayed,saved.research.saved.saved,saved.research.saved.revision],[false,true,1]);
  const savedRef={kind:'saved',id:saved.research.saved.id};
  const rowCount=await count('media_research_saved_v1'),requestCount=await count('media_research_requests_v1');
  const retry=await accepted(save(initial,true,0,key));equal(retry.replayed,true);
  equal([await count('media_research_saved_v1'),await count('media_research_requests_v1')],[rowCount,requestCount]);
  await accepted(save(initial,false,0,key),409);await accepted(save(initial,false,0),409);
  for(const extra of [{result_hash:'x'},{expected_revision:-1},{expected_revision:'1'},{request_id:'not-a-uuid'},
    {saved:'true'},{sources:[]},{body:'A forged finding'}])await accepted(save(saved.research,true,1,randomUUID(),extra),422);
  equal(await f.counts(),beforeSave,'Save for later creates neither a timer nor a new research run.');
  const removed=await accepted(save(saved.research,false));equal(removed.research.saved.saved,false);
  const oldRetry=await accepted(save(initial,true,0,key));
  equal([oldRetry.replayed,oldRetry.research.saved.saved,oldRetry.research.saved.revision],[true,false,2]);
  const concurrent=await Promise.all([save(removed.research,true),save(removed.research,true)]);
  equal(concurrent.map(r=>r.response.status).sort(),[200,409],'Concurrent current-revision saves admit one writer.');
  let current=await read(savedRef);

  const start=new Date(Date.now()+24*3600000).toISOString().slice(0,19),reminderKey=randomUUID();
  const reminderInput={reference:current.reference,result_hash:current.result_hash,start_local:start,timezone:'UTC',request_id:reminderKey};
  const remindersBefore=await count('agent_reminders_v1');
  await accepted(f.json('/api/media-research-reminder-v1.php'),405);
  await accepted(f.reminder(reminderInput,{'X-Fixture-Anonymous':'1'}),401);
  await accepted(f.reminder(reminderInput,{'X-Fixture-Denied':'1'}),403);
  for(const body of ['{','[]','null','x'.repeat(12001)]){
    const response=await fetch(f.base+'/api/media-research-reminder-v1.php',{method:'POST',headers:{Cookie:f.cookie,'Content-Type':'application/json'},body});
    equal(response.status,body.length>12000?413:422);equal((await response.json()).ok,false);
  }
  const reminderType=await fetch(f.base+'/api/media-research-reminder-v1.php',{method:'POST',headers:{Cookie:f.cookie,'Content-Type':'text/plain'},body:'{}'});
  equal(reminderType.status,415);
  await accepted(f.reminder({...reminderInput,start_local:''}),422);
  await accepted(f.reminder({...reminderInput,owner_key:'2'}),409);
  await accepted(f.reminder({...reminderInput,csrf_token:'wrong'}),419);
  await accepted(f.reminder({...reminderInput,timezone:'Not/AZone'}),422);
  await accepted(f.reminder({...reminderInput,recurrence:'daily'}),422);
  for(const extra of [{agent_id:'7'},{conversation_id:0},{result_hash:[]},{start_local:start.slice(0,16)},
    {request_id:'bad'},{reference:{kind:'reminder',reminder_id:1}},{provenance:{family:'youtube'}}])
    await accepted(f.reminder({...reminderInput,...extra}),422);
  equal(await count('agent_reminders_v1'),remindersBefore,'Missing/invalid timing schedules nothing.');
  await f.control("CREATE TRIGGER fixture_research_reminder_failure BEFORE INSERT ON agent_reminders_v1 BEGIN SELECT RAISE(FAIL,'private fixture database detail'); END");
  const failedReminder=await accepted(f.reminder(reminderInput),503);
  equal(failedReminder.error,'Research reminders are temporarily unavailable. Try again.');
  await f.control('DROP TRIGGER fixture_research_reminder_failure');
  equal(await count('agent_reminders_v1'),remindersBefore,'An unexpected database failure is safely redacted and rolls the reminder back.');
  const reminded=await accepted(f.reminder(reminderInput));
  equal([reminded.start_local,reminded.timezone,reminded.status,reminded.replayed],[start,'UTC','active',false]);
  equal(await count('agent_reminders_v1'),remindersBefore+1);
  const reminderRow=(await f.rows('SELECT * FROM agent_reminders_v1 WHERE id=?',[reminded.reminder_id]))[0];
  equal([reminderRow.title,reminderRow.delivery,reminderRow.recurrence],['Review research','chat','none']);
  equal(JSON.parse(reminderRow.research_origin_json).reference,current.reference);
  ok(!reminderRow.research_origin_json.includes(current.body));
  const reminderRetry=await accepted(f.reminder(reminderInput));equal(reminderRetry.replayed,true);equal(reminderRetry.reminder_id,reminded.reminder_id);
  await accepted(f.reminder({...reminderInput,start_local:new Date(Date.now()+48*3600000).toISOString().slice(0,19)}),409);
  equal(await count('agent_reminders_v1'),remindersBefore+1);
  await f.control("UPDATE agent_reminders_v1 SET status='cancelled',next_at=NULL,revision=revision+1 WHERE id=?",[reminded.reminder_id]);
  equal((await accepted(f.reminder(reminderInput))).status,'cancelled','Creation retry does not revive a cancelled reminder.');

  // Advance only the disposable source timestamps and scheduler clock. The
  // canonical result, reminder receipt, archive/API readers and Chat are real.
  const delayedEntry=await read(f.seed.pending.reference),savedBeforeDelayed=await count('media_research_saved_v1');
  const delayedStart=new Date(Date.now()+10*86400000).toISOString().slice(0,19);
  const delayedInput={reference:delayedEntry.reference,result_hash:delayedEntry.result_hash,start_local:delayedStart,timezone:'UTC',request_id:randomUUID()};
  const delayed=await accepted(f.reminder(delayedInput)),delayedRef={kind:'reminder',reminder_id:delayed.reminder_id};
  equal(await count('media_research_saved_v1'),savedBeforeDelayed,'Scheduling an unsaved result creates no implicit bookmark.');
  const sourceRows=await f.rows("SELECT m.id,m.created_at,r.expires_at FROM chat_messages m JOIN agent_connection_youtube_results_v1 r ON r.message_id=m.id WHERE m.message='Research interest fixture'");
  for(const row of sourceRows){
    await f.control('UPDATE chat_messages SET created_at=? WHERE id=?',[new Date(Date.now()-9*86400000).toISOString().slice(0,19).replace('T',' '),row.id]);
    await f.control('UPDATE agent_connection_youtube_results_v1 SET expires_at=? WHERE message_id=?',[Math.floor(Date.now()/1000)-1,row.id]);
  }
  await accepted(f.research('read',{reference:delayedEntry.reference}),409);
  const beforeDelayedOpen=await providerCount(),delayedRead=await read(delayedRef);
  equal([delayedRead.reference,delayedRead.body,delayedRead.saved.saved,delayedRead.capabilities.followup],
    [delayedRef,delayedEntry.body,false,false],'The bound reminder reopens the exact aged unsaved report without nesting another timer.');
  const delayedRetry=await accepted(f.reminder(delayedInput));equal([delayedRetry.replayed,delayedRetry.reminder_id],[true,delayed.reminder_id]);
  equal(await count('media_research_saved_v1'),savedBeforeDelayed);
  await accepted(f.research('read',{reference:delayedRef,agent_id:8,conversation_id:12}),403);
  await accepted(f.research('read',{reference:delayedRef,agent_id:9,conversation_id:13},{'X-Fixture-User':'2'}),404);
  await accepted(f.research('read',{reference:{...delayedRef,provenance:{grant_hash:'forged'}}}),422);
  const boundRow=(await f.rows('SELECT research_origin_json FROM agent_reminders_v1 WHERE id=?',[delayed.reminder_id]))[0];
  const origin=JSON.parse(boundRow.research_origin_json);
  await f.control('UPDATE agent_reminders_v1 SET research_origin_json=? WHERE id=?',[JSON.stringify({...origin,result_hash:'0'.repeat(64)}),delayed.reminder_id]);
  await accepted(f.research('read',{reference:delayedRef}),409);
  await f.control('UPDATE agent_reminders_v1 SET research_origin_json=? WHERE id=?',[boundRow.research_origin_json,delayed.reminder_id]);
  const creation=(await f.rows('SELECT result_json FROM agent_reminder_turns_v1 WHERE owner_user_id=1 AND request_key=?',[origin.request_key]))[0];
  await f.control('UPDATE agent_reminder_turns_v1 SET result_json=? WHERE owner_user_id=1 AND request_key=?',['{}',origin.request_key]);
  await accepted(f.research('read',{reference:delayedRef}),409);await accepted(f.reminder(delayedInput),409);
  await f.control('UPDATE agent_reminder_turns_v1 SET result_json=? WHERE owner_user_id=1 AND request_key=?',[creation.result_json,origin.request_key]);
  const beforeDueMessages=await count('chat_messages'),tick=await f.helper('tick',{now:delayedStart+'Z'});
  equal(tick.response.status,200,tick.raw);equal(tick.data.delivered,1);
  equal(await count('chat_messages'),beforeDueMessages+1);
  const occurrence=(await f.rows('SELECT message_id FROM agent_reminder_occurrences_v1 WHERE reminder_id=?',[delayed.reminder_id]))[0];
  const dueHistory=await f.json('/api/chat-v236.php?agent=7',{action:'load',conversation_id:14,csrf_token:'fixture'});
  equal(dueHistory.response.status,200,dueHistory.raw);
  const dueMessage=dueHistory.data.messages.find(row=>Number(row.id)===Number(occurrence.message_id));ok(dueMessage);
  equal(JSON.parse(dueMessage.context_json).media_research_v1.reference,delayedRef);
  ok(!dueMessage.message.includes(delayedEntry.title),'Due Chat notification keeps research content behind its verified Open result action.');
  equal((await read(delayedRef)).result_hash,delayedEntry.result_hash);
  equal(await providerCount(),beforeDelayedOpen,'Delayed delivery and reopening do not rerun research providers.');
  const explicitReminderSave=await accepted(save(delayedRead,true));equal(explicitReminderSave.research.saved.saved,true);
  equal(await count('media_research_saved_v1'),savedBeforeDelayed+1,'Only the separate explicit Save action bookmarks the reminder result.');
  for(const row of sourceRows){
    await f.control('UPDATE chat_messages SET created_at=? WHERE id=?',[row.created_at,row.id]);
    await f.control('UPDATE agent_connection_youtube_results_v1 SET expires_at=? WHERE message_id=?',[row.expires_at,row.id]);
  }

  const typed=await f.chat('Research topic public garden planning');equal(typed.response.status,200,typed.raw);equal(typed.data.ok,true,typed.raw);
  const typedMarker=typed.data.media_research_v1;ok(typedMarker);equal(typedMarker.reference,{kind:'chat',message_id:typed.data.assistant_message_id});
  const direct=await read(typedMarker.reference);equal(direct.delivery,'chat');equal(direct.body,typed.data.answer);
  equal(direct.sources.map(source=>source.coverage),['page_excerpt','page_excerpt']);
  equal(direct.brief?.version,1,'Typed research retains its canonical structured brief.');
  ok(direct.body.includes('The official guide explains how to review current details'));
  const callsAfterTyped=await providerCount();
  const load=await f.json('/api/chat-v236.php?agent=7',{action:'load',conversation_id:14,csrf_token:'fixture'});
  equal(load.response.status,200,load.raw);const loaded=load.data.messages.find(row=>Number(row.id)===typed.data.assistant_message_id);ok(loaded);
  equal(JSON.parse(loaded.context_json).media_research_v1.reference,typedMarker.reference);
  equal(await providerCount(),callsAfterTyped,'Reopening typed Chat reads the original evidence without fresh research.');

  const beforeDelegation=await providerCount();
  const delegated=await f.chat('Have a specialist research topic public garden volunteer groups');
  equal(delegated.response.status,200,delegated.raw);equal(delegated.data.ok,true,delegated.raw);
  equal([delegated.data.tool_receipt.capability,delegated.data.tool_receipt.operation,delegated.data.tool_receipt.status],
    ['topic.research','prepare','clarification_required']);
  ok(delegated.data.actions.some(action=>action.label==='Review specialist Mission'&&action.url.includes('&mission=')));
  ok(!delegated.data.media_research_v1&&!delegated.data.research_canvas_v1,'A prepared delegation is not projected as a completed research result.');
  equal(await providerCount(),beforeDelegation,'Preparing a specialist Mission performs no public-source research before review.');
  await accepted(f.research('read',{reference:{kind:'chat',message_id:delegated.data.assistant_message_id}}),409);
  const delegateVoiceBody=voiceBody('Have a specialist research topic public garden volunteer groups','delegate-research-'+randomUUID());
  const delegateVoice=done(await voice(delegateVoiceBody));
  equal(delegateVoice.tool_receipt.operation,'prepare');
  ok(delegateVoice.actions.some(action=>action.label==='Review specialist Mission'));
  ok(!delegateVoice.media_research_v1&&!delegateVoice.research_canvas_v1);
  const delegatedCounts=await f.counts(),delegateReplay=done(await voice(delegateVoiceBody));
  equal(delegateReplay.replayed,true);equal(delegateReplay.actions,delegateVoice.actions);
  equal(await f.counts(),delegatedCounts);equal(await providerCount(),beforeDelegation,
    'Voice delegation replay preserves its review action without new workers, messages or provider calls.');

  const spokenBody=voiceBody('Research topic local public garden events','research-voice-'+randomUUID());
  const spoken=done(await voice(spokenBody));ok(spoken.media_research_v1);equal(spoken.media_research_v1.reference.kind,'chat');
  const voiceCounts=await f.counts(),voiceProvider=await providerCount();
  const cache=cacheFor(spokenBody),cacheText=JSON.stringify(cache);
  equal(cache.media_research_v1.reference,spoken.media_research_v1.reference);
  for(const privateText of ['Official public research details','https://research.example/direct/','The official guide explains'])
    ok(!cacheText.includes(privateText),'Voice cache retains opaque reference rather than '+privateText);
  const replay=done(await voice(spokenBody));equal(replay.replayed,true);equal(replay.answer,spoken.answer);
  equal(await f.counts(),voiceCounts);equal(await providerCount(),voiceProvider,'Voice retry performs no new source calls.');
  for(const changed of [{message:'Research topic a different garden'},{conversation_id:15},{conversation_id:0},{ephemeral_protocol:true}]){
    const rejected=await voice({...spokenBody,...changed});ok(rejected.events.some(event=>event.type==='error'),JSON.stringify(changed));
    ok(!rejected.events.some(event=>event.type==='done'||event.type==='start'),'Changed voice binding does not expose cached research.');
  }
  const newBody=voiceBody('Research topic public garden access','research-new-chat-'+randomUUID(),{conversation_id:0});
  const newChat=done(await voice(newBody));ok(newChat.conversation_id>0&&newChat.conversation_id!==14);
  const afterNew=await f.counts();const newRetry=done(await voice(newBody));
  equal(newRetry.conversation_id,newChat.conversation_id);equal(await f.counts(),afterNew);
  ok((await voice({...newBody,conversation_id:newChat.conversation_id})).events.some(event=>event.type==='error'),'Original zero-ID voice request cannot become a different positive-ID request.');

  await f.control('UPDATE chat_conversations SET user_agent_id=8 WHERE id=14');
  await accepted(f.research('read',{reference:savedRef,conversation_id:15}),403);
  const deniedVoice=await voice(spokenBody);ok(deniedVoice.events.some(event=>event.type==='error'));
  ok(!deniedVoice.raw.includes('Official public research details'),'Revoked Chat never discloses cached source titles.');
  await f.control('UPDATE chat_conversations SET user_agent_id=7 WHERE id=14');
  await f.control("UPDATE settings SET setting_value='0' WHERE setting_key='youtube_topic_research_owner_1'");
  await accepted(f.research('read',{reference:savedRef}),403);
  await accepted(f.reminder(reminderInput),403);
  await accepted(save(initial,true,0,key),403);
  equal((await f.rows('SELECT status FROM agent_reminders_v1 WHERE id=?',[reminded.reminder_id]))[0].status,'cancelled');
  await accepted(f.research('read',{reference:delayedRef}),403);
  await f.control("UPDATE settings SET setting_value='1' WHERE setting_key='youtube_topic_research_owner_1'");
  equal((await read(delayedRef)).result_hash,delayedEntry.result_hash);
  await f.control('UPDATE agent_connection_youtube_consent_v1 SET accepted_at=accepted_at+1 WHERE owner_user_id=1');
  await accepted(f.research('read',{reference:delayedRef}),403);await accepted(f.reminder(delayedInput),403);
  console.log('MEDIA_RESEARCH_API_V1=PASS ('+checks+' real HTTP/typed/NDJSON checks; zero skips)');
}catch(error){console.error(f.logs.split('\n').filter(line=>!/ Accepted$| Closing$/.test(line)).slice(-60).join('\n'));throw error;}
finally{f.close();}
