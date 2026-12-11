import assert from 'node:assert/strict';
import {createHash,randomUUID} from 'node:crypto';
import {existsSync,readFileSync} from 'node:fs';
import {join} from 'node:path';
import {startMusicPerformancePrivateAuthorityFixture} from './music-performance-private-authority-fixture-v1.mjs';

const f=await startMusicPerformancePrivateAuthorityFixture();let checks=0;
const equal=(actual,expected,label)=>{assert.deepEqual(actual,expected,label);checks++;};
const ok=(actual,label)=>{assert.ok(actual,label);checks++;};
async function accepted(promise,status=200){const result=await promise;equal(result.response.status,status,result.raw);equal(result.data.ok,status===200,result.raw);return result.data;}
const context=row=>typeof row.context_json==='string'?JSON.parse(row.context_json):row.context;
const count=async table=>Number((await f.rows('SELECT COUNT(*) AS n FROM '+table))[0].n);
const counts=async()=>({snapshots:await count('music_performance_snapshots_v1'),messages:await count('chat_messages'),chats:await count('chat_conversations'),models:await count('fixture_model_calls')});
const selectors={workspace_id:330,period:'7d',timezone:'America/Phoenix',channel:'all',traffic:'audience'};
const report=(extra={})=>f.performance('report',{request_id:randomUUID(),view:'dated',selectors,...extra});
const read=(p,extra={})=>f.performance('read',{reference:p.reference,result_hash:p.result_hash,...extra});
const review=(p,proof,extra={})=>f.performance('review',{reference:p.reference,result_hash:p.result_hash,review_token:proof.token,review_generation:proof.generation,...extra});
const noAggregate=label=>equal(f.trace().filter(row=>row.kind==='aggregate').length,0,label);
const privateText=value=>JSON.stringify(value);
function absent(value,label){for(const secret of ['Performance Studio','Performance song','3 qualified listens','qualified_plays','source_activity','artist.example.test'])ok(!privateText(value).includes(secret),label+' excludes '+secret);}
function done(result){const value=result.events.find(row=>row.type==='done')?.data;ok(value,result.raw);equal(value.ok,true,result.raw);return value;}
function voiceDenied(result,label){ok(result.events.some(row=>row.type==='error'),label+': an error is delivered');ok(!result.events.some(row=>row.type==='done'),label+': no successful result is delivered');absent(result.events,label);}
const plan={operation:'music_performance_read',ids:['music.performance.read'],workspace_id:330,view:'dated',period:'7d',timezone:'America/Phoenix',channel:'all',traffic:'audience'};
const query='Show my artist performance for workspace 330 for the last 7 days';
const generic='Explain Performance Studio figures';
try{
  await f.plan(query,plan);const genericPlan={...plan,workspace:'Performance Studio'};delete genericPlan.workspace_id;await f.plan(generic,genericPlan);
  // A malformed or plural numeric selector cannot become the sole currently
  // permitted workspace through model interpretation or automatic selection.
  await f.rows("INSERT INTO artist_workspaces_v181(id,artist_user_id,workspace_name) VALUES(340,1,'Another performance workspace')");
  await f.rows("INSERT INTO user_agent_data_rules(agent_id,resource_type,resource_id,access_mode) VALUES(7,'music_performance','*','deny'),(7,'music_performance','330','allow')");
  for(const mode of ['typed','voice']){
    const send=async(text,key)=>mode==='typed'?accepted(f.chat(text,{music_performance_request_id:key})):
      done(await f.voice({message:text,idempotency_key:'numeric-grounding-'+key,conversation_id:14}));
    for(const selector of ['workspace 330.5','workspaces 330 and 340']){
      const text='Show my artist performance for '+selector+' '+mode+' numeric guard';
      await f.plan(text,plan);const before=await count('music_performance_snapshots_v1');f.resetTrace();
      const response=await send(text,randomUUID());
      equal(response.tool_receipt.status,'clarification_required',mode+' '+selector+' requires one exact integer workspace.');
      ok(!response.music_performance_v1,mode+' '+selector+' never returns the sole permitted workspace implicitly.');
      equal(await count('music_performance_snapshots_v1'),before,mode+' malformed or multiple workspace choices create no snapshot.');
      noAggregate(mode+' malformed or multiple workspace choices perform no listening aggregate.');
    }
    const valid='Show my artist performance for workspace 330. '+mode+' exact integer',key=randomUUID();
    await f.plan(valid,plan);const live=await send(valid,key);
    equal(live.music_performance_v1.workspace.id,330,mode+' a sentence-ending period preserves the valid exact integer.');
    const exact=await counts();f.resetTrace();await f.plan(valid,{...plan,workspace_id:340});
    const replay=await send(valid,key);
    equal([replay.conversation_id,replay.user_message_id,replay.assistant_message_id],[live.conversation_id,live.user_message_id,live.assistant_message_id]);
    equal(replay.music_performance_v1,live.music_performance_v1);equal(replay.music_performance_review_v1,live.music_performance_review_v1);
    equal(await counts(),exact,mode+' existing-only replay precedes changed model interpretation.');
    noAggregate(mode+' existing-only exact replay never aggregates again.');
  }
  await f.clearPolicy();
  const initial=await accepted(report()),p=initial.performance,proof=initial.music_performance_review_v1;
  equal(p.summary.qualified_plays,3,'The fixture starts from actual canonical measured evidence.');
  ok(f.trace().some(row=>row.kind==='aggregate'),'An explicit fresh report really reads listening evidence.');
  ok(!privateText(p).includes('private_source_v1'),'The new original-source binding stays private.');
  f.resetTrace();
  const elsewhere=await accepted(read(p,{conversation_id:15}));
  equal(elsewhere.performance.origin.conversation_id,14,'Another current private Chat can reopen the exact source.');
  await accepted(review(p,proof,{conversation_id:15}),409);
  equal((await f.rows('SELECT reviewed_at FROM music_performance_snapshots_v1 WHERE id=?',[p.reference.id]))[0].reviewed_at,null,'A display proof from another Chat cannot mark the original reviewed.');
  await accepted(review(p,proof));
  await accepted(review(p,proof,{conversation_id:15}),409);
  noAggregate('Reopen and acknowledgment never refresh listening evidence.');

  // Workspace management and exact named-Agent data permission are separate.
  await f.rows("INSERT INTO user_agent_data_rules(agent_id,resource_type,resource_id,access_mode) VALUES(8,'music_performance','330','deny')");
  equal((await accepted(read(p))).performance.summary,p.summary,'An unrelated Agent rule does not deny the selected Agent.');
  await f.rows("INSERT INTO user_agent_data_rules(agent_id,resource_type,resource_id,access_mode) VALUES(7,'music_performance','330','deny')");
  const deniedCounts=await counts();f.resetTrace();
  absent(await accepted(read(p),403),'Exact Agent denial');
  absent(await accepted(report(),403),'Exact Agent fresh-read denial');
  await accepted(review(p,proof),403);
  equal((await accepted(f.top())).state.music_performance_v1,null,'Top of Mind clears the last report under exact named-Agent denial.');
  equal(await counts(),deniedCounts,'Denied operations create no report, Chat, turn or model call.');
  noAggregate('Exact policy denial runs before aggregation.');
  await f.clearPolicy();
  await f.rows("INSERT INTO user_data_policies(owner_user_id,resource_type,resource_id,audience_scope,owner_agents_allowed,profile_agent_allowed,stonefellow_shared) VALUES(1,'music_performance','330','private',0,0,0)");
  await accepted(read(p),403);
  await f.rows("DELETE FROM user_data_policies WHERE resource_type='music_performance'");

  // Continued manager permission does not transfer the original owner's saved evidence.
  await f.rows('UPDATE artist_workspaces_v181 SET artist_user_id=2 WHERE id=330');
  await f.rows("INSERT INTO artist_team_members(artist_user_id,member_user_id,team_role) VALUES(2,1,'manager')");
  absent(await accepted(read(p),403),'Changed original owner');
  equal((await accepted(report())).performance.workspace.id,330,'The caller still has real current manager permission; denial concerned old provenance.');
  await f.rows('DELETE FROM artist_team_members WHERE artist_user_id=2 AND member_user_id=1');
  await f.rows('UPDATE artist_workspaces_v181 SET artist_user_id=1 WHERE id=330');
  await f.rows('UPDATE music_recordings_v1 SET workspace_id=331 WHERE recording_id=?',[f.seed.recording_id]);
  absent(await accepted(read(p),404),'Moved original recording');
  await f.rows('UPDATE music_recordings_v1 SET workspace_id=330 WHERE recording_id=?',[f.seed.recording_id]);
  await f.rows('UPDATE artist_catalog_tracks_v181 SET source_track_id=999 WHERE id=331');
  await accepted(read(p),404);await f.restoreSource();
  await f.rows('UPDATE music_provider_sites_v1 SET origin=? WHERE site_id=?',['https://changed.example.test',f.seed.site_id]);
  await accepted(read(p),404);
  await f.rows('UPDATE music_provider_sites_v1 SET origin=? WHERE site_id=?',['https://artist.example.test',f.seed.site_id]);
  equal((await accepted(read(p))).performance.summary,p.summary,'Restored exact relationships retain immutable evidence.');

  // A raw voice transport key owns one immutable original requested CID.
  const voiceBody={message:query,idempotency_key:'private-authority-original-zero',conversation_id:0};
  const chatsBeforeVoice=await count('chat_conversations');
  const voiced=done(await f.voice(voiceBody));
  const [firstPrivate]=await f.rows('SELECT MIN(id) AS id FROM chat_conversations WHERE user_id=1 AND user_agent_id=7 AND COALESCE(artist_workspace_id,0)=0');
  equal(voiced.conversation_id,Number(firstPrivate.id),'Raw voice reuses the first private Chat.');
  equal(await count('chat_conversations'),chatsBeforeVoice,'Raw voice leaves the number of Chats unchanged.');
  equal(voiced.agent_id,7,'The canonical voice Agent context preserves the named Agent for original CID zero.');
  const voiceCounts=await counts();f.resetTrace();
  const retry=done(await f.voice(voiceBody));
  equal([retry.conversation_id,retry.user_message_id,retry.assistant_message_id],[voiced.conversation_id,voiced.user_message_id,voiced.assistant_message_id],'An exact original-zero retry reuses all saved identities.');
  equal(retry.music_performance_review_v1,voiced.music_performance_review_v1,'An exact retry retains only the original live proof.');
  voiceDenied(await f.voice({...voiceBody,conversation_id:voiced.conversation_id}),'Raw voice zero changed to its positive Chat');
  voiceDenied(await f.voice({...voiceBody,conversation_id:15}),'Raw voice zero changed to another private Chat');
  equal(await counts(),voiceCounts,'Changed original voice CID neither allocates a Chat nor classifies or aggregates.');
  noAggregate('Raw voice replay and conflict do not aggregate.');

  // Normal model-classified requests see a generic private-report receipt.
  const key=randomUUID(),typed=await accepted(f.chat(query,{music_performance_request_id:key}));
  const beforeModel=await count('fixture_private_performance_model');
  const classified=await accepted(f.chat(generic,{music_performance_request_id:randomUUID()}));
  ok(classified.music_performance_v1,'The ordinary classifier reaches the canonical report route.');
  const captured=(await f.rows('SELECT history_json,prompt FROM fixture_private_performance_model WHERE id>?',[beforeModel]));
  ok(captured.length>0,'The actual provider boundary was observed.');
  for(const row of captured){
    const history=JSON.parse(row.history_json);
    absent(history,'Generic model history');
    ok(!privateText(history).includes(typed.music_performance_review_v1.token),'Review secrets never enter model history.');
    const promptData=JSON.parse(row.prompt.slice(row.prompt.indexOf('\n')+1));
    const recent=promptData.recent_history_for_references_only;
    ok(Array.isArray(recent)&&recent.some(row=>row.role==='assistant'&&row.message==='This prior turn concerned a private Music Workspace report.'),'The real classifier prompt contains the generic report receipt.');
    absent(recent.filter(row=>row.role==='assistant'),'Classifier assistant history payload');
  }

  // Ambiguous live choices remain useful; their retained text and transport
  // receipt must not preserve names for a later model or stale voice retry.
  const clarificationQuery='Explain my figures';
  await f.plan(clarificationQuery,{operation:'music_performance_read',ids:['music.performance.read'],view:'dated',period:'7d'});
  const clarificationCount=await count('music_performance_snapshots_v1');f.resetTrace();
  const clarification=await accepted(f.chat(clarificationQuery,{music_performance_request_id:randomUUID()}));
  equal(clarification.tool_receipt.status,'clarification_required','An ambiguous report asks for an exact current workspace.');
  ok(clarification.answer.includes('Performance Studio'),'The live authorized clarification provides a useful current choice.');
  const clarificationRow=(await f.rows('SELECT message,context_json FROM chat_messages WHERE id=?',[clarification.assistant_message_id]))[0];
  absent(clarificationRow,'Saved clarification');
  equal(context(clarificationRow).music_performance_private_v1,true,'Saved clarification is explicitly marked private.');
  const clarificationVoiceBody={message:clarificationQuery,idempotency_key:'private-authority-clarification',conversation_id:0};
  const clarificationVoice=done(await f.voice(clarificationVoiceBody));
  equal(clarificationVoice.tool_receipt.status,'clarification_required','The ordinary voice classifier returns the same useful ambiguity state.');
  ok(clarificationVoice.answer.includes('Performance Studio'),'Live voice choices use current authorized names.');
  const cacheName=createHash('sha1').update('voice-chat:user-1:agent-7|'+clarificationVoiceBody.idempotency_key).digest('hex')+'.json';
  const cachePath=join(f.root,'private/runtime-v125/idempotency',cacheName);
  ok(existsSync(cachePath),'The actual raw-voice transport receipt is saved.');
  const cacheText=readFileSync(cachePath,'utf8'),cache=JSON.parse(cacheText).result;
  absent(cache,'Saved clarification voice receipt');
  equal(cache.music_performance_private_v1,true,'The clarification transport receipt carries its private marker.');
  equal(cache.music_performance_requested_conversation_id,0,'Clarification transport freezes the literal original CID zero.');
  const clarificationCounts=await counts();
  const clarificationRetry=done(await f.voice(clarificationVoiceBody));
  equal(clarificationRetry.assistant_message_id,clarificationVoice.assistant_message_id,'Exact clarification replay keeps its original assistant.');
  absent(clarificationRetry,'Quiet clarification retry');
  voiceDenied(await f.voice({...clarificationVoiceBody,conversation_id:clarificationVoice.conversation_id}),'Clarification raw voice zero changed to positive');
  voiceDenied(await f.voice({...clarificationVoiceBody,message:clarificationQuery+' again'}),'Clarification raw voice query changed');
  equal(await counts(),clarificationCounts,'Clarification retries and conflicts do not create turns or call the model.');
  equal(await count('music_performance_snapshots_v1'),clarificationCount,'Ambiguous choices never create report snapshots.');
  noAggregate('Clarification, storage and voice replay never aggregate.');

  // The actual classifier has already collected private workspace names when
  // the assistant INSERT observer commits a separate policy/ownership change.
  // Generic voice must defer its first choice delta, not merely redact done.
  for(const mode of ['typed','voice'])for(const change of ['policy','source']){
    const label=mode+' live clarification '+change,requestId=randomUUID();
    const voiceRequest={message:clarificationQuery,idempotency_key:'clarification-release-'+requestId,conversation_id:14};
    const snapshotCount=await count('music_performance_snapshots_v1');
    f.arm('clarification_later',{change});
    const result=mode==='typed'?await f.chat(clarificationQuery,{music_performance_request_id:requestId}):await f.voice(voiceRequest);
    const live=mode==='typed'?await accepted(Promise.resolve(result)):done(result),race=f.race();
    equal(race.fired,true,label+' reaches the actual post-choice assistant INSERT.');
    equal(race.choices_collected_before_change,true,label+' starts after workspace choices were read.');
    equal(race.independent_connection,true,label+' is committed on an independent connection.');
    equal(race.main_transaction,false,label+' occurs outside any request transaction.');
    ok(!race.stack.includes('vp3_music_performance_runtime_finish_v1'),label+' exercises the ordinary no-snapshot path.');
    equal(live.tool_receipt.status,'clarification_required',label+' remains an explicit choice request.');
    ok(!JSON.stringify(mode==='typed'?live:result.events).includes('Performance Studio'),label+' exposes no revoked name in any response event.');
    ok(!live.answer.includes('workspace 330'),label+' removes the revoked choice identity.');
    ok(live.answer.includes('Another performance workspace (workspace 340)'),label+' retains a different currently authorized choice.');
    ok(!JSON.stringify(live).includes('music_performance_choices_v1'),label+' keeps the live-only authority references internal.');
    equal(await count('music_performance_snapshots_v1'),snapshotCount,label+' creates no report snapshot.');
    noAggregate(label+' never aggregates listening evidence.');
    const retained=(await f.rows('SELECT message,context_json FROM chat_messages WHERE id=?',[live.assistant_message_id]))[0];
    absent(retained,label+' stored receipt');
    ok(!JSON.stringify(retained).includes('Another performance workspace'),label+' persists neither retained nor revoked choice names.');
    equal(context(retained).music_performance_private_v1,true,label+' keeps the private generic receipt.');
    ok(!JSON.stringify(retained).includes('music_performance_choices_v1'),label+' never persists ephemeral choice authority.');
    if(mode==='voice'){
      equal(result.events.filter(event=>event.type==='delta').map(event=>event.delta),[live.answer],label+' emits one final checked choice delta only.');
      const cachePath=join(f.root,'private/runtime-v125/idempotency',createHash('sha1').update('voice-chat:user-1:agent-7|'+voiceRequest.idempotency_key).digest('hex')+'.json');
      const cache=JSON.parse(readFileSync(cachePath,'utf8')).result;
      absent(cache,label+' cached receipt');
      ok(!JSON.stringify(cache).includes('Another performance workspace'),label+' cache remains generic for authorized names too.');
      ok(!JSON.stringify(cache).includes('music_performance_choices_v1'),label+' cache contains no ephemeral choice authority.');
      const beforeRetry=await counts(),retry=done(await f.voice(voiceRequest));
      equal(retry.assistant_message_id,live.assistant_message_id,label+' lost-ack retry retains the saved assistant.');
      absent(retry,label+' quiet retry');
      ok(!retry.answer.includes('Another performance workspace'),label+' retry does not replay a live choice list.');
      equal(await counts(),beforeRetry,label+' retry creates no turn, classifier call, or report.');
      noAggregate(label+' retry never aggregates.');
    }
    f.disarm();await f.clearPolicy();await f.rows('UPDATE artist_workspaces_v181 SET artist_user_id=1 WHERE id=330');
  }

  // Relative dates resolve from the owner's canonical scheduling preference.
  for(const [table,columns] of Object.entries({
    agent_scheduling_schedules:'id INTEGER PRIMARY KEY,owner_user_id INTEGER,agent_id INTEGER,timezone VARCHAR(64),is_default INTEGER,is_active INTEGER',
    agent_scheduling_event_types:'id INTEGER,minimum_notice_minutes INTEGER',agent_scheduling_availability:'id INTEGER',agent_scheduling_overrides:'id INTEGER',
    agent_scheduling_bookings:'id INTEGER,start_at_utc DATETIME,public_token VARCHAR(64),buffer_before_minutes INTEGER,buffer_after_minutes INTEGER'}))
    await f.rows('CREATE TABLE IF NOT EXISTS '+table+' ('+columns+')');
  await f.rows("INSERT INTO agent_scheduling_schedules(id,owner_user_id,agent_id,timezone,is_default,is_active) VALUES(991,1,7,'Pacific/Kiritimati',1,1)");
  const zoneQuery='Show listening performance for workspace 330 over seven days';const zonePlan={...plan};delete zonePlan.timezone;await f.plan(zoneQuery,zonePlan);
  const zoned=await accepted(f.chat(zoneQuery,{music_performance_request_id:randomUUID(),reminder_timezone:'Etc/GMT+12',agent_context:{timezone:'Etc/GMT+12'}}));
  equal(zoned.music_performance_v1.selectors.timezone,'Pacific/Kiritimati','Client timezone cannot replace the canonical saved user preference.');
  const selectedDate=new Intl.DateTimeFormat('en-CA',{timeZone:'Pacific/Kiritimati',year:'numeric',month:'2-digit',day:'2-digit'}).format(new Date(zoned.music_performance_v1.snapshot_at));
  equal(zoned.music_performance_v1.selectors.end_date,selectedDate,'Relative dates and immutable snapshot time use the same canonical zone.');

  // A genuine later history collector must inspect this unavailable reminder
  // after the earlier performance row has already been projected.
  await f.rows("INSERT INTO chat_messages(conversation_id,role,message,context_json) VALUES(14,'assistant',?,?)",
    ['An older follow-through reminder.',JSON.stringify({source:'agent_initiative_reminder',initiative_reminder:{message_id:999999},skip_brain_archive:true})]);
  // A second connection revokes an earlier report while a later real collector runs.
  for(const change of ['policy','source']){
    f.arm('history_later',{change});
    const history=await accepted(f.load(14,typed.assistant_message_id));const race=f.race();
    equal(race.fired,true,'The later history collector actually committed '+change+' revocation.');
    equal(race.independent_connection,true,'The revocation used an independent database connection.');
    equal(race.projected_before_change,true,'Earlier report details were already projected before the late change.');
    equal(race.main_transaction,false,'The second writer committed outside the request transaction.');
    const retained=history.messages.find(row=>Number(row.id)===typed.assistant_message_id);
    equal(retained.message,'This saved artist performance report is unavailable with current access.','Final history release removes stale report narration.');
    equal(context(retained).music_performance_v1,undefined,'Final history release removes the opaque actionable marker.');
    equal(context(retained).tool_receipt,undefined,'Final history release removes stale success receipts.');
    absent(retained,'Late history '+change+' revocation');
    noAggregate('History final authority guard performs no aggregation.');
    f.disarm();await f.clearPolicy();await f.restoreSource();
  }

  const active=await accepted(report());await accepted(review(active.performance,active.music_performance_review_v1));
  for(const change of ['policy','source']){
    f.arm('tom_later',{change});
    const top=await accepted(f.top());const race=f.race();
    equal(race.fired,true,'The real later Top of Mind collector committed '+change+' revocation.');
    equal(race.independent_connection,true,'Top of Mind revocation is independently committed.');
    equal(top.state.music_performance_v1,null,'Final Top of Mind release drops the now-unavailable report.');
    noAggregate('Top of Mind revocation handling never refreshes listening evidence.');
    f.disarm();await f.clearPolicy();await f.restoreSource();
  }

  for(const mode of ['typed','voice']){
    const requestId=randomUUID();f.arm('release_after_bind',{request_id:requestId});
    const result=mode==='typed'?await f.chat(query,{music_performance_request_id:requestId})
      :await f.voice({message:query,idempotency_key:'private-release-'+randomUUID(),music_performance_request_id:requestId});
    const race=f.race();equal(race.fired,true,mode+' outer owner callback runs after the saved assistant bind.');
    ok(race.stack.includes('vp3_music_performance_runtime_finish_v1')&&race.stack.includes('vp3_agent_chat_followthrough_owner_v2160'),'Revocation is observed at the actual outer authority callback.');
    if(mode==='typed'){equal(result.data.ok,false,'Late typed revocation denies release.');absent(result.data,'Typed post-bind denial');}
    else voiceDenied(result,'Voice post-bind denial');
    const saved=(await f.rows('SELECT assistant_message_id,result_hash FROM music_performance_snapshots_v1 WHERE request_key=?',[createHash('sha256').update(requestId).digest('hex')]))[0];
    ok(Number(saved.assistant_message_id)>0,'The race occurs after durable normal binding, not before report preparation.');
    f.disarm();await f.clearPolicy();f.resetTrace();
    const recovery=await accepted(f.chat(query,{music_performance_request_id:requestId}));
    equal(recovery.assistant_message_id,Number(saved.assistant_message_id),'Restored exact retry reuses the already bound assistant.');
    equal(recovery.music_performance_v1.result_hash,saved.result_hash,'Recovery retains the immutable original report.');
    noAggregate('Recovery after late denial never reaggregates.');
  }

  const exact=await accepted(f.chat(query,{music_performance_request_id:key}));
  equal(exact.music_performance_review_v1,typed.music_performance_review_v1,'Additional final guards never renew or replace the original proof.');
  await f.rows('UPDATE music_performance_snapshots_v1 SET review_expires_at=1 WHERE id=?',[typed.music_performance_v1.reference.id]);
  f.resetTrace();
  equal((await accepted(f.chat(query,{music_performance_request_id:key}))).music_performance_review_v1,undefined,'Expired proof remains absent on exact replay.');
  noAggregate('Expired-proof replay does not aggregate.');
  equal((await f.state()).fixture_archive_attempts.length,0,'No private report, denial or retry is copied into Brain.');
  ok(!/PHP Warning|Fatal error|Parse error/.test(f.logs),f.logs.slice(-5000));
  console.log('MUSIC_PERFORMANCE_PRIVATE_AUTHORITY_API_V1=PASS ('+checks+' actual HTTP/typed/NDJSON/Top of Mind checks; zero skips)');
}catch(error){console.error(f.logs.slice(-9000));throw error;}finally{f.close();}
