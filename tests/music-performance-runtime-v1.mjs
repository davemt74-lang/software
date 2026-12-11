import assert from 'node:assert/strict';
import {createHash,randomUUID} from 'node:crypto';
import {existsSync,readFileSync} from 'node:fs';
import {join} from 'node:path';
import {startMusicPerformanceFixture} from './music-performance-fixture-v1.mjs';

const f=await startMusicPerformanceFixture();let checks=0;
const equal=(a,b,label)=>{assert.deepEqual(a,b,label);checks++;};
const ok=(a,label)=>{assert.ok(a,label);checks++;};
const accepted=result=>{equal(result.response.status,200,result.raw);equal(result.data.ok,true,result.raw);return result.data;};
const events=raw=>raw.trim().split('\n').filter(Boolean).map(line=>JSON.parse(line));
const voice=async body=>{const result=await f.request('/api/chat-stream-v121.php?agent=7',body);return {...result,events:events(result.raw)};};
const done=result=>{const data=result.events.find(event=>event.type==='done')?.data;ok(data,result.raw);equal(data.ok,true,result.raw);return data;};
const voiceBody=(message,key,extra={})=>({conversation_id:14,user_agent_id:7,csrf_token:'fixture',message,
  idempotency_key:key,reminder_timezone:'UTC',...extra});
const plan={operation:'music_performance_read',ids:['music.performance.read'],workspace_id:330,view:'dated',
  period:'7d',timezone:'America/Phoenix',channel:'all',traffic:'audience'};
const count=async table=>Number((await f.rows('SELECT COUNT(*) AS n FROM '+table))[0].n);
const load=async cid=>accepted(await f.json('/api/chat-v236.php?agent=7',{action:'load',conversation_id:cid,csrf_token:'fixture'}));
const context=row=>typeof row.context_json==='string'?JSON.parse(row.context_json):row.context;
const query='Show my artist performance for workspace 330 for the last 7 days';
try{
  await f.plan(query,plan);
  const initial=await f.state(),key=randomUUID();
  const typed=accepted(await f.chat(query,{music_performance_request_id:key}));
  const report=typed.music_performance_v1,proof=typed.music_performance_review_v1;
  equal(typed.input_mode,'text');equal(typed.tool_receipt.capability,'music.performance.read');equal(typed.tool_receipt.operation,'read');
  equal([report.summary.qualified_plays,report.summary.listening_ms,report.summary.completion_percent],[3,45000,50]);
  equal(report.comparison.deltas.qualified_plays.relative_percent,null);equal(report.source_activity.pages.items.length,2);
  equal(report.origin,{conversation_id:14,message_id:typed.assistant_message_id});
  equal(typed.media,[]);equal(typed.music_chat_v1,undefined);equal(typed.youtube_results,undefined);
  ok(typed.answer.includes('prior value is zero')&&typed.answer.includes('duration')&&typed.answer.includes('Next:'),'Live answer explains supported evidence and a relevant next action.');
  ok(proof?.reference.id===report.reference.id,'Only the live result receives its exact original display proof.');
  const saved=await f.state(),assistant=saved.chat_messages.find(row=>Number(row.id)===typed.assistant_message_id);
  const marker=context(assistant).music_performance_v1;
  equal(Object.keys(marker).sort(),['agent_id','conversation_id','owner_user_id','protocol','reference','result_hash']);
  equal(context(assistant).chat_user_message_id,typed.user_message_id);equal(context(assistant).skip_brain_archive,true);
  equal(context(saved.chat_messages.find(row=>Number(row.id)===typed.user_message_id)).skip_brain_archive,true);
  for(const secret of ['Performance Studio','qualified_plays','source_activity','review_token',proof.token,'PRIVATE RIGHTS','private@example.test'])
    ok(!assistant.message.includes(secret)&&!assistant.context_json.includes(secret),'Saved assistant remains an opaque reference without '+secret);
  equal(await f.latest(),null,'A prepared Chat report is not automatically reviewed.');

  const history=await load(14),loaded=history.messages.find(row=>Number(row.id)===typed.assistant_message_id);
  equal(context(loaded).music_performance_v1,marker);equal(context(loaded).music_performance_review_v1,undefined);
  ok(loaded.message.includes('3 qualified listens'),'History reprojects the saved evidence with current authority.');
  equal(await count('fixture_model_calls'),1,'Typed report needs only its controlled classifier, not report narration.');
  await f.rows('UPDATE music_listening_sessions_v1 SET accepted_played_ms=0 WHERE session_id=3301');
  const retry=accepted(await f.chat(query,{music_performance_request_id:key}));
  equal([retry.conversation_id,retry.user_message_id,retry.assistant_message_id],[14,typed.user_message_id,typed.assistant_message_id]);
  equal(retry.music_performance_v1,report);equal(retry.music_performance_review_v1,proof);equal(retry.replayed,true);
  equal(await count('fixture_model_calls'),1,'Exact request retries do not classify again.');
  equal((await f.state()).chat_messages.length,saved.chat_messages.length,'Exact retry does not insert another turn.');
  equal((await f.chat(query+' again',{music_performance_request_id:key})).data.ok,false,'Changed query cannot take over a request.');
  equal((await f.chat(query,{conversation_id:15,music_performance_request_id:key})).data.ok,false,'Changed original Chat cannot reuse request identity.');
  await f.rows('UPDATE music_listening_sessions_v1 SET accepted_played_ms=20000 WHERE session_id=3301');

  const zeroKey=randomUUID(),beforeZero={chats:await count('chat_conversations'),messages:await count('chat_messages')};
  const zero=accepted(await f.chat(query,{conversation_id:0,music_performance_request_id:zeroKey}));
  equal(zero.conversation_id,Number((await f.rows('SELECT MIN(id) AS id FROM chat_conversations WHERE user_id=1 AND user_agent_id=7 AND COALESCE(artist_workspace_id,0)=0'))[0].id),'An unaddressed request reuses the first private Chat.');
  equal(await count('chat_conversations'),beforeZero.chats);equal(await count('chat_messages'),beforeZero.messages+2);
  const zeroModels=await count('fixture_model_calls');
  const zeroRetry=accepted(await f.chat(query,{conversation_id:0,music_performance_request_id:zeroKey}));
  equal([zeroRetry.conversation_id,zeroRetry.user_message_id,zeroRetry.assistant_message_id],[zero.conversation_id,zero.user_message_id,zero.assistant_message_id]);
  equal(await count('chat_conversations'),beforeZero.chats);equal(await count('chat_messages'),beforeZero.messages+2);
  equal(await count('fixture_model_calls'),zeroModels,'CID zero replay happens before classification or Chat allocation.');
  equal((await f.chat(query,{conversation_id:zero.conversation_id,music_performance_request_id:zeroKey})).data.ok,false,'Retry preserves the originally requested zero, not a replacement positive Chat.');

  const interruptedKey=randomUUID(),interrupted=accepted(await f.helper('unbound',{
    conversation_id:14,requested_conversation_id:0,query,plan,request_id:interruptedKey}));
  const interruptedReport=interrupted.tool.music_performance_v1;
  const beforeRecovery={chats:await count('chat_conversations'),messages:await count('chat_messages'),snapshots:await count('music_performance_snapshots_v1'),models:await count('fixture_model_calls')};
  await f.rows('UPDATE music_listening_sessions_v1 SET accepted_played_ms=0 WHERE session_id=3301');
  const recovered=accepted(await f.chat(query,{conversation_id:0,music_performance_request_id:interruptedKey}));
  equal(recovered.conversation_id,14);equal(recovered.user_message_id,interrupted.user_message_id);ok(recovered.assistant_message_id>0);
  equal(recovered.music_performance_v1.reference,interruptedReport.reference);equal(recovered.music_performance_v1.summary,interruptedReport.summary);
  equal(await count('chat_conversations'),beforeRecovery.chats);equal(await count('chat_messages'),beforeRecovery.messages+1);
  equal(await count('music_performance_snapshots_v1'),beforeRecovery.snapshots);equal(await count('fixture_model_calls'),beforeRecovery.models);
  equal((await f.rows('SELECT assistant_message_id FROM music_performance_snapshots_v1 WHERE id=?',[interruptedReport.reference.id]))[0].assistant_message_id,recovered.assistant_message_id);
  const recoveredAgain=accepted(await f.chat(query,{conversation_id:0,music_performance_request_id:interruptedKey}));
  equal(recoveredAgain.assistant_message_id,recovered.assistant_message_id,'Recovery and normal completion share one canonical binder.');
  equal(await count('chat_messages'),beforeRecovery.messages+1);
  await f.rows('DELETE FROM chat_messages WHERE id=?',[recovered.assistant_message_id]);
  equal((await f.chat(query,{conversation_id:0,music_performance_request_id:interruptedKey})).data.ok,false,'An intentionally removed bound reply cannot be recreated.');
  equal(await count('chat_messages'),beforeRecovery.messages);
  await f.rows('UPDATE music_listening_sessions_v1 SET accepted_played_ms=20000 WHERE session_id=3301');

  const body=voiceBody(query,'performance-voice-explicit',{music_performance_request_id:randomUUID()});
  const voiced=done(await voice(body));equal(voiced.input_mode,'voice');equal(voiced.music_performance_v1.summary,report.summary);
  ok(voiced.music_performance_review_v1,'Completed live NDJSON supplies the original display proof.');
  const voiceCounts={messages:await count('chat_messages'),models:await count('fixture_model_calls'),snapshots:await count('music_performance_snapshots_v1')};
  const voiceRetry=done(await voice(body));equal(voiceRetry.assistant_message_id,voiced.assistant_message_id);
  equal(voiceRetry.music_performance_review_v1,voiced.music_performance_review_v1);equal(voiceRetry.replayed,true);
  const otherTransport=done(await voice({...body,idempotency_key:'performance-voice-new-transport'}));
  equal(otherTransport.assistant_message_id,voiced.assistant_message_id,'Stable performance identity survives a different voice transport key.');
  ok((await voice({...body,message:query+' changed'})).events.some(row=>row.type==='error'));
  ok((await voice({...body,conversation_id:15})).events.some(row=>row.type==='error'));
  equal(await count('chat_messages'),voiceCounts.messages);equal(await count('fixture_model_calls'),voiceCounts.models);equal(await count('music_performance_snapshots_v1'),voiceCounts.snapshots);

  // This vocabulary deliberately bypasses the optional regex hint. The ordinary
  // production classification route must still preserve performance privacy.
  const classifiedQuery='Explain Performance Studio figures',classifiedPlan={...plan,workspace:'Performance Studio'};
  delete classifiedPlan.workspace_id;await f.plan(classifiedQuery,classifiedPlan);
  const classifiedKey=randomUUID(),classified=accepted(await f.chat(classifiedQuery,{music_performance_request_id:classifiedKey}));
  equal(classified.music_performance_v1.summary,report.summary);
  const classifiedSaved=(await f.state()).chat_messages;
  equal(context(classifiedSaved.find(row=>Number(row.id)===classified.user_message_id)).skip_brain_archive,true,'Model-classified user turns are marked private before archive.');
  const fallbackBody=voiceBody(classifiedQuery,'performance-classified-voice');
  const fallback=done(await voice(fallbackBody));equal(fallback.music_performance_v1.summary,report.summary);
  const cacheName=createHash('sha1').update('voice-chat:user-1:agent-7|'+fallbackBody.idempotency_key).digest('hex')+'.json';
  const cachePath=join(f.root,'private/runtime-v125/idempotency',cacheName);
  ok(existsSync(cachePath),'The non-hint voice path reaches the actual transport receipt.');
  const cacheText=readFileSync(cachePath,'utf8'),cached=JSON.parse(cacheText).result;
  equal(Object.keys(cached.music_performance_v1).sort(),Object.keys(marker).sort());
  for(const secret of ['Performance Studio','qualified_plays','source_activity',fallback.music_performance_review_v1.token])ok(!cacheText.includes(secret),'Voice cache excludes '+secret);
  equal(cached.music_performance_review_v1,undefined);
  const fallbackCounts={messages:await count('chat_messages'),models:await count('fixture_model_calls')};
  const fallbackRetry=done(await voice(fallbackBody));equal(fallbackRetry.assistant_message_id,fallback.assistant_message_id);
  equal(fallbackRetry.music_performance_review_v1,fallback.music_performance_review_v1,'Exact request replay recovers only the original live proof.');
  equal(await count('chat_messages'),fallbackCounts.messages);equal(await count('fixture_model_calls'),fallbackCounts.models);

  await f.rows('UPDATE music_performance_snapshots_v1 SET review_expires_at=1 WHERE id=?',[report.reference.id]);
  equal(accepted(await f.chat(query,{music_performance_request_id:key})).music_performance_review_v1,undefined,'A request retry never renews an expired proof.');
  const historyModels=await count('fixture_model_calls');
  await f.rows('UPDATE artist_workspaces_v181 SET artist_user_id=2 WHERE id=330');
  const revoked=(await load(14)).messages.find(row=>Number(row.id)===typed.assistant_message_id);
  equal(revoked.message,'This saved artist performance report is unavailable with current access.');
  equal(context(revoked).music_performance_v1,undefined);equal(context(revoked).tool_receipt,undefined);equal(context(revoked).actions,[]);
  ok(!JSON.stringify(revoked).includes('Performance Studio')&&!JSON.stringify(revoked).includes('3 qualified'),'Revoked history removes metrics and workspace labels.');
  equal((await f.chat(query,{music_performance_request_id:key})).data.ok,false);ok((await voice(body)).events.some(row=>row.type==='error'));
  equal(await f.latest(),null);equal(await count('fixture_model_calls'),historyModels,'Restoration and denial do not call the model.');
  await f.rows('UPDATE artist_workspaces_v181 SET artist_user_id=1 WHERE id=330');

  // Every typed request carries a candidate identity. An older installation's
  // ordinary Chat must not be blocked by the optional performance table.
  await f.rows('DROP TABLE music_performance_snapshots_v1');
  const unrelated=accepted(await f.chat('Show my listening history',{music_performance_request_id:randomUUID()}));
  ok(unrelated.music_history_v1?.items.length>0,'An ordinary request remains usable before the performance upgrade.');
  equal((await f.rows("SELECT COUNT(*) AS n FROM sqlite_master WHERE name='music_performance_snapshots_v1'"))[0].n,0,'Ordinary readers never install performance storage.');
  const final=await f.state();equal(final.track_play_sessions.length,initial.track_play_sessions.length);
  equal(final.fixture_archive_attempts.length,0,'No report, retry, history read or recovery copies private performance into Brain.');
  ok(!/Fatal error|PHP Warning|Parse error/.test(f.logs),f.logs.slice(-6000));
  console.log('MUSIC_PERFORMANCE_RUNTIME_V1=PASS ('+checks+' real typed/NDJSON checks; zero skips)');
}catch(error){console.error(f.logs.slice(-12000));throw error;}finally{f.close();}
