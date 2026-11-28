import assert from 'node:assert/strict';
import {createHash,randomUUID} from 'node:crypto';
import {readFileSync} from 'node:fs';
import {join} from 'node:path';
import {startMusicPerformanceFixture} from './music-performance-fixture-v1.mjs';

// Actual JSON, typed Chat, NDJSON, history, destination and Top of Mind routes.
// Authentication and model classification are controlled; all report queries,
// immutable writes, binding, authority and render acknowledgements are real.
const f=await startMusicPerformanceFixture();
let checks=0;
const equal=(actual,expected,label)=>{assert.deepEqual(actual,expected,label);checks++;};
const check=(value,label)=>{assert.ok(value,label);checks++;};
async function accepted(promise,status=200){
  const r=await promise;equal(r.response.status,status,r.raw);equal(r.data.ok,status===200,r.raw);
  check(/no-store/.test(r.response.headers.get('cache-control')||''),'Performance responses cannot be shared or cached.');return r.data;
}
const report=(view,selectors,requestId=randomUUID(),extra={},headers={})=>f.performance('report',{view,selectors,request_id:requestId,...extra},headers);
const read=(performance,extra={},headers={})=>f.performance('read',{reference:performance.reference,result_hash:performance.result_hash,...extra},headers);
const review=(proof,extra={},headers={})=>f.performance('review',{reference:proof.reference,result_hash:proof.result_hash,
  review_token:proof.token,review_generation:proof.generation,...extra},headers);
const aggregateCount=()=>f.aggregateCalls().length;
const rows=sql=>f.rows(sql);
const marker=data=>data.music_performance_v1;
const proof=data=>data.music_performance_review_v1;
const dated=f.seed.selectors;
const totals={workspace_id:f.seed.workspace_id,channel:'all',traffic:'audience'};
const typedQuery='Show listening performance for workspace '+f.seed.workspace_id+' for the last 30 days';
const totalsQuery='Show all-time listening totals for workspace '+f.seed.workspace_id;
const voiceBody=(message,key,extra={})=>({conversation_id:14,agent_context:{user_agent_id:7},csrf_token:'fixture',message,idempotency_key:key,...extra});
async function voice(body){
  const r=await f.request('/api/chat-stream-v121.php?agent=7',body);
  const events=r.raw.trim().split('\n').filter(Boolean).map(line=>JSON.parse(line));
  return {...r,events,done:events.find(event=>event.type==='done')?.data};
}
const mind=(cid=14,headers={})=>f.json('/api/agent-top-of-mind-v1.php?agent_id=7&conversation_id='+cid,undefined,
  {'X-VP3-Working-Attention':f.workingAttentionBinding,...headers});
function verifyPerformance(value,view){
  equal([value.protocol,value.owner_user_id,value.agent_id,value.conversation_id],['vp3_music_performance_v1',1,7,14]);
  equal(value.reference.kind,'snapshot');check(/^[a-f0-9]{32}$/.test(value.reference.id),'Snapshot identity is opaque.');
  check(/^[a-f0-9]{64}$/.test(value.result_hash),'Snapshot result has an exact hash.');equal(value.view,view);
  equal(value.workspace.id,f.seed.workspace_id);check(Number.isFinite(Date.parse(value.snapshot_at)),'Snapshot time is explicit.');
  equal([value.ranking.pagination.offset,value.ranking.pagination.limit],[0,20]);
  check(value.ranking.items.length<=20,'Snapshot ranking is bounded.');
  equal(value.actions.map(action=>action.type),['open_report','refresh']);
  for(const secret of ['PRIVATE','listener_hash','session_token','playback_key','contact_email','rights_notes','source_json'])
    check(!JSON.stringify(value).includes(secret),'Safe aggregate projection excludes '+secret+'.');
}
function verifyProof(value,performance){
  check(value,'Only a fresh report may include render-review proof.');equal(value.reference,performance.reference);equal(value.result_hash,performance.result_hash);
  check(/^[a-f0-9]{64}$/.test(value.token),'Review token is opaque.');
  check(/^[1-9][0-9]{0,19}$/.test(value.generation),'Review generation remains an exact decimal string.');
  check(Number.isFinite(Date.parse(value.expires_at)),'Review proof expiry is explicit.');
}

try{
  await accepted(f.json('/api/music-performance-v1.php'),405);
  await accepted(report('dated',dated,randomUUID(),{}, {'X-Fixture-Anonymous':'1'}),401);
  await accepted(report('dated',dated,randomUUID(),{csrf_token:'wrong'}),419);
  await accepted(report('dated',dated,randomUUID(),{}, {'X-Fixture-Denied':'1'}),403);
  for(const body of ['{','[]','null','x'.repeat(100000)]){
    const r=await fetch(f.base+'/api/music-performance-v1.php',{method:'POST',headers:{Cookie:f.cookie,'Content-Type':'application/json'},body});
    equal(r.status,body.length>16384?413:422);equal((await r.json()).ok,false);
  }
  const wrongType=await fetch(f.base+'/api/music-performance-v1.php',{method:'POST',headers:{Cookie:f.cookie,'Content-Type':'text/plain'},body:'{}'});
  equal(wrongType.status,415);await accepted(f.performance('unknown'),422);
  for(const extra of [{agent_id:'7'},{conversation_id:0},{owner_user_id:2},{request_id:'not-a-uuid'},
    {view:'lifetime'},{reference:{kind:'snapshot',id:'a'.repeat(32)}},{review_token:'forged'}])
    await accepted(report('dated',dated,randomUUID(),extra),422);
  for(const extra of [{period:'30d'},{start_date:'2020-01-01'},{timezone:'UTC'},{recording_id:''},{album_id:0},{site_id:''},{limit:20},{offset:0}])
    await accepted(report('totals',{...totals,...extra}),422);
  for(const extra of [{timezone:'Not/AZone'},{start_date:'2026-02-30'},{recording_id:'bad'},{album_id:-1},{site_id:'bad'},
    {workspace_id:'330'},{listener_user_id:1},{limit:21}])await accepted(report('dated',{...dated,...extra}),422);

  const canonicalDated=(await f.helper('canonical',{view:'dated',selectors:dated})).data.report;
  const firstKey=randomUUID(),firstData=await accepted(report('dated',dated,firstKey));
  const first=firstData.performance;verifyPerformance(first,'dated');verifyProof(proof(firstData),first);
  equal(first.summary,canonicalDated.summary,'Performance uses the actual canonical dated metrics.');
  equal(first.period,canonicalDated.period,'Dated reports retain their exact timezone and cohort definition.');
  equal(first.coverage,canonicalDated.coverage,'Coverage is preserved rather than replaced with optimistic claims.');
  equal(first.ranking.metric,'listening_ms');equal(first.ranking.items[0].catalog_track_id,3302);
  equal(first.selectors,dated);equal(first.history,null);
  const beforeRead=await f.counts(),beforeReadAggregate=aggregateCount();
  const reopened=await accepted(read(first));equal(reopened.performance,first);check(!proof(reopened),'Read never renews a review token.');
  const sibling=await accepted(read(first,{conversation_id:15}));
  equal([sibling.performance.conversation_id,sibling.performance.origin.conversation_id],[15,14]);
  equal(sibling.performance.result_hash,first.result_hash);
  equal(await f.counts(),beforeRead,'Snapshot reads do not create Chat, reports or workflow work.');
  equal(aggregateCount(),beforeReadAggregate,'Snapshot reads perform no hidden aggregation.');
  for(const reference of [{kind:'snapshot',id:'bad'},{kind:'snapshot',id:'a'.repeat(32),title:'forged'},{kind:'report',id:first.reference.id},[]])
    await accepted(f.performance('read',{reference,result_hash:first.result_hash}),422);
  await accepted(read(first,{result_hash:'0'.repeat(64)}),409);
  await accepted(read(first,{conversation_id:12}),403);
  await accepted(read(first,{agent_id:8,conversation_id:12}),404);
  await accepted(read(first,{agent_id:9,conversation_id:13},{'X-Fixture-User':'2'}),404);

  const unreviewed=await mind();equal(unreviewed.response.status,200,unreviewed.raw);
  check(!unreviewed.data.state.music_performance_v1,'Creating or reading a report is not a rendered review.');
  const beforeReviewAggregate=aggregateCount();
  await accepted(review(proof(firstData),{review_token:'0'.repeat(64)}),403);
  await accepted(review(proof(firstData),{review_generation:1}),422);
  const reviewed=await accepted(review(proof(firstData)));equal(reviewed.reference,first.reference);equal(reviewed.replayed,false);
  check(Number.isFinite(Date.parse(reviewed.reviewed_at)),'A successful acknowledgement records review time.');
  const reviewAgain=await accepted(review(proof(firstData)));equal(reviewAgain.replayed,true);equal(reviewAgain.reviewed_at,reviewed.reviewed_at);
  check(!proof(reviewAgain)&&!reviewAgain.performance,'Review acknowledgement creates no metrics or replacement proof.');
  const afterReview=await f.counts(),reviewedMind=await mind();equal(reviewedMind.response.status,200,reviewedMind.raw);
  equal(reviewedMind.data.state.music_performance_v1.reference,first.reference);
  equal(reviewedMind.data.state.music_performance_v1.summary,first.summary);
  check(!JSON.stringify(reviewedMind.data.state.music_performance_v1).includes(proof(firstData).token),'Top of Mind cannot expose review proof.');
  equal(await f.counts(),afterReview,'Top of Mind is a read-only projection.');equal(aggregateCount(),beforeReviewAggregate,'Review and Top of Mind do not aggregate.');

  await f.helper('authority_race',{mode:'tom'});
  const lateRevokedMind=await mind();equal(lateRevokedMind.response.status,200,lateRevokedMind.raw);
  equal(Number((await rows('SELECT fired FROM fixture_performance_race WHERE id=1'))[0].fired),1,
    'A separate database connection revoked workspace access during a later Top of Mind collector.');
  equal(Number((await rows('SELECT artist_user_id FROM artist_workspaces_v181 WHERE id=330'))[0].artist_user_id),2);
  check(!lateRevokedMind.data.state.music_performance_v1,'The completed Top of Mind response drops a report revoked during later collection.');
  check(!JSON.stringify(lateRevokedMind.data.state).includes('Performance Studio'),'Late authority loss cannot leave a private workspace label in Top of Mind.');
  await accepted(read(first),403);equal(aggregateCount(),beforeReviewAggregate,'Late authority revalidation never recalculates report figures.');
  await f.control('UPDATE artist_workspaces_v181 SET artist_user_id=1 WHERE id=330');
  await f.helper('authority_race',{mode:''});

  const beforeRetry=await f.counts(),beforeRetryAggregate=aggregateCount();
  const retry=await accepted(report('dated',dated,firstKey));equal(retry.replayed,true);equal(retry.performance,first);
  if(proof(retry))equal(proof(retry),proof(firstData),'A retry cannot issue a fresh proof generation.');
  equal(await f.counts(),beforeRetry);equal(aggregateCount(),beforeRetryAggregate);
  await accepted(report('totals',totals,firstKey),409);
  await accepted(report('dated',{...dated,channel:'native'},firstKey),409);

  const canonicalTotals=(await f.helper('canonical',{view:'totals',selectors:totals})).data.report;
  const totalData=await accepted(report('totals',totals)),total=totalData.performance;verifyPerformance(total,'totals');verifyProof(proof(totalData),total);
  equal(total.summary,canonicalTotals.summary);equal(total.period,null);equal(total.selectors,totals);
  equal(total.history,canonicalTotals.history);equal(total.history.complete_lifetime,false);
  equal(total.ranking.metric,'qualified_plays');equal(total.ranking.items[0].catalog_track_id,3301,'Totals rank plays rather than dated listening time.');
  for(const value of [first,total]){
    const destination=value.actions.find(action=>action.type==='open_report').url;
    const r=await fetch(new URL(destination,f.base),{headers:{Cookie:f.cookie}});equal(r.status,200,'The actual full report destination is authorized: '+destination);
    const html=await r.text();check(html.includes('VP3_MUSIC_REPORT_DESTINATION_V1'),'The actual destination exposes validated hydration, not a decorative query link.');
    check(html.includes(viewScript(value.view)),'The destination loads its real reporting runtime.');
    const nativeRoute=value.view==='dated'?'/api/music-analytics-v1.php':'/api/music-listening-totals-v1.php';
    const nativeInput={protocol:value.view==='dated'?'vp3_music_analytics_v1':'vp3_music_listening_totals_v1',action:'report',
      csrf_token:'fixture',...value.selectors,limit:20,offset:0,...(value.view==='totals'?{scope:'workspace',group:'tracks'}:{})};
    const nativeReport=await f.json(nativeRoute,nativeInput);equal(nativeReport.response.status,200,nativeReport.raw);equal(nativeReport.data.ok,true,nativeReport.raw);
    equal(nativeReport.data.summary,value.summary,'The actual destination report POST returns the exact canonical snapshot metrics.');
    const wrongCsrf=await f.json(nativeRoute,{...nativeInput,csrf_token:'wrong-session'});equal(wrongCsrf.response.status,419,wrongCsrf.raw);equal(wrongCsrf.data.ok,false);
  }
  function viewScript(view){return view==='dated'?'music-analytics-v1.js':'music-listening-totals-v1.js';}

  await f.control('UPDATE music_listening_sessions_v1 SET accepted_played_ms=accepted_played_ms+1000 WHERE session_id=33003');
  const beforeStable=aggregateCount();equal((await accepted(read(first))).performance.summary,first.summary);
  equal((await accepted(report('dated',dated,firstKey))).performance.result_hash,first.result_hash);equal(aggregateCount(),beforeStable);
  const refreshed=(await accepted(report('dated',dated))).performance;
  check(refreshed.reference.id!==first.reference.id&&refreshed.result_hash!==first.result_hash,'Explicit refresh stores a genuinely new measured result.');
  equal(refreshed.summary.listening_ms,first.summary.listening_ms+1000);
  await f.helper('more',{count:22});
  const bounded=(await accepted(report('dated',dated))).performance;
  equal(bounded.ranking.items.length,20);equal(bounded.ranking.pagination.total,25);equal(bounded.ranking.pagination.has_more,true);
  equal(new Set(bounded.ranking.items.map(item=>item.recording_id)).size,20,'The bounded snapshot contains distinct exact recording identities.');

  const ordinaryBefore=await f.counts(),ordinaryAggregate=aggregateCount();
  const ordinary=await f.chat('Show my listening history',{music_performance_request_id:randomUUID()});
  equal(ordinary.response.status,200,ordinary.raw);equal(ordinary.data.ok,true,ordinary.raw);
  check(!marker(ordinary.data),'A candidate retry UUID leaves the existing personal listening-history request separate from artist performance.');
  equal((await f.counts()).music_performance_results_v1,ordinaryBefore.music_performance_results_v1);
  equal(aggregateCount(),ordinaryAggregate,'An ordinary candidate UUID performs no performance aggregation.');

  const typedKey=randomUUID(),typed=await f.chat(typedQuery,{music_performance_request_id:typedKey});
  equal(typed.response.status,200,typed.raw);equal(typed.data.ok,true,typed.raw);check(marker(typed.data),'Typed Chat returns the opaque performance marker.');
  const typedResult=(await accepted(f.performance('read',{reference:marker(typed.data).reference,result_hash:marker(typed.data).result_hash}))).performance;
  equal(typedResult.origin.message_id,typed.data.assistant_message_id);verifyProof(proof(typed.data),typedResult);
  const beforeTypedRetry=await f.counts(),typedAggregates=aggregateCount();
  const typedRetry=await f.chat(typedQuery,{music_performance_request_id:typedKey});equal(typedRetry.response.status,200,typedRetry.raw);
  equal(typedRetry.data.assistant_message_id,typed.data.assistant_message_id);equal(marker(typedRetry.data),marker(typed.data));
  equal(proof(typedRetry.data),proof(typed.data),'The final typed release preserves the exact original unexpired review proof.');
  equal(await f.counts(),beforeTypedRetry,'Typed replay happens before inserting another user/assistant turn.');equal(aggregateCount(),typedAggregates);
  const changedTyped=await f.chat(totalsQuery,{music_performance_request_id:typedKey});check(!changedTyped.data.ok&&!marker(changedTyped.data),'An existing typed key cannot be reused with a different query.');
  const changedTypedCid=await f.chat(typedQuery,{conversation_id:0,music_performance_request_id:typedKey});
  check(!changedTypedCid.data.ok&&!marker(changedTypedCid.data),'An original positive Chat request cannot become CID0 on retry.');
  equal(await f.counts(),beforeTypedRetry,'Rejected typed identity changes create no Chat, user turn, assistant, model call or report.');
  equal(aggregateCount(),typedAggregates);
  const history=await f.json('/api/chat-v236.php?agent=7',{action:'load',conversation_id:14,csrf_token:'fixture'});
  equal(history.response.status,200,history.raw);const message=history.data.messages.find(row=>Number(row.id)===typed.data.assistant_message_id);check(message);
  const savedContext=JSON.parse(message.context_json);equal(savedContext.music_performance_v1.reference,marker(typed.data).reference);
  check(!JSON.stringify(savedContext).includes(proof(typed.data).token),'Saved Chat context never persists a replayable review token.');
  equal(aggregateCount(),typedAggregates,'Loading Chat history does not regenerate a report.');

  await f.control("INSERT INTO artist_workspaces_v181(id,artist_user_id,workspace_name) VALUES(331,1,'Second performance workspace')");
  const later=await f.chat('Show listening performance for workspace 331 for the last 30 days',{music_performance_request_id:randomUUID()});
  equal(later.response.status,200,later.raw);check(marker(later.data),'The later history row contains an independently authorized workspace report.');
  const beforeHistoryRace=aggregateCount();await f.helper('authority_race',{mode:'history'});
  const racedHistory=await f.json('/api/chat-v236.php?agent=7',{action:'load',conversation_id:14,csrf_token:'fixture'});
  equal(racedHistory.response.status,200,racedHistory.raw);
  equal(Number((await rows('SELECT fired FROM fixture_performance_race WHERE id=1'))[0].fired),1,
    'A separate writer revoked the earlier workspace while the later report row was being projected.');
  const earlierRow=racedHistory.data.messages.find(row=>Number(row.id)===typed.data.assistant_message_id);
  check(earlierRow,'Current-access redaction retains the original Chat row identity.');
  check(!JSON.parse(earlierRow.context_json).music_performance_v1,'The completed history page removes the earlier report marker after late revocation.');
  check(!JSON.stringify(earlierRow).includes('Performance Studio'),'The completed history page cannot retain an earlier private workspace or figures.');
  check(JSON.parse(racedHistory.data.messages.find(row=>Number(row.id)===later.data.assistant_message_id).context_json).music_performance_v1,
    'An independently authorized later workspace report remains usable.');
  equal(aggregateCount(),beforeHistoryRace,'Completed-page authority revalidation never aggregates.');
  await f.control('UPDATE artist_workspaces_v181 SET artist_user_id=1 WHERE id=330');
  await f.helper('authority_race',{mode:''});

  const selectedQuery=typedQuery+' on connected site '+f.seed.site_id;
  const selected=await f.chat(selectedQuery);equal(selected.response.status,200,selected.raw);check(marker(selected.data),selected.raw);
  const selectedReport=(await accepted(f.performance('read',{reference:marker(selected.data).reference,result_hash:marker(selected.data).result_hash}))).performance;
  equal([selectedReport.selectors.channel,selectedReport.selectors.site_id],['provider',f.seed.site_id],
    'Typed planning preserves the exact selected connected site.');
  equal(selectedReport.selection_labels.site,'Artist site','Selected site uses its canonical public label.');
  equal(selectedReport.summary.listening_ms,15000,'The selected provider report excludes every native listening row.');
  equal(selectedReport.ranking.items.map(row=>row.catalog_track_id),[3303]);
  const selectedUrl=new URL(selectedReport.actions[0].url,f.base);
  equal(selectedUrl.searchParams.get('mp_site_id'),f.seed.site_id);equal(selectedUrl.searchParams.get('mp_channel'),'provider');
  const selectedDestination=await f.request(selectedUrl.pathname+selectedUrl.search);equal(selectedDestination.response.status,200,selectedDestination.raw);
  check(selectedDestination.raw.includes(f.seed.site_id),'The actual full report page receives the exact filtered site hydration.');

  const newKey=randomUUID(),beforeNew=await rows('SELECT id FROM chat_conversations');
  const created=await f.chat(totalsQuery,{conversation_id:0,music_performance_request_id:newKey});equal(created.response.status,200,created.raw);check(marker(created.data),created.raw);
  check(created.data.conversation_id>0);equal((await rows('SELECT id FROM chat_conversations')).length,beforeNew.length+1);
  const beforeNewRetry=await f.counts(),beforeNewAggregate=aggregateCount();
  const createdRetry=await f.chat(totalsQuery,{conversation_id:0,music_performance_request_id:newKey});equal(createdRetry.response.status,200,createdRetry.raw);
  equal([createdRetry.data.conversation_id,createdRetry.data.assistant_message_id],[created.data.conversation_id,created.data.assistant_message_id]);
  equal(await f.counts(),beforeNewRetry);equal(aggregateCount(),beforeNewAggregate);
  const rebound=await f.chat(totalsQuery,{conversation_id:created.data.conversation_id,music_performance_request_id:newKey});
  check(!rebound.data.ok||!marker(rebound.data),'Original CID0 cannot be replaced by its later positive Chat ID.');equal(aggregateCount(),beforeNewAggregate);

  for(const fault of ['assistant_fault','bind_fault']){
    await f.helper(fault,{enabled:true});
    const crashKey=randomUUID(),beforeCrash=await f.counts(),beforeCrashAggregate=aggregateCount();
    const interrupted=await f.chat(typedQuery,{conversation_id:0,music_performance_request_id:crashKey});
    check(!interrupted.data.ok||!marker(interrupted.data),fault+': an interrupted bind cannot return a supposedly completed turn.');
    const afterCrash=await f.counts(),committed=(await f.helper('snapshot',{request_id:crashKey})).data;
    equal(aggregateCount(),beforeCrashAggregate+1,fault+': the first attempt really executed its canonical aggregate.');
    check(committed.row,fault+': the exact immutable report committed before assistant binding.');
    equal(committed.row.assistant_message_id,null,fault+': the persisted snapshot remains explicitly unbound.');
    equal(Number(committed.row.requested_conversation_id),0,fault+': the original requested CID0 remains literal.');
    equal((await f.rows('SELECT role,message FROM chat_messages WHERE id=?',[committed.row.user_message_id]))[0],
      {role:'user',message:typedQuery},fault+': the snapshot preserves its actual original saved user request.');
    equal(afterCrash.chat_messages,beforeCrash.chat_messages+1,fault+': a failed bind retains only the original user turn, even after assistant INSERT.');
    await f.helper(fault,{enabled:false});
    await f.control('UPDATE music_listening_sessions_v1 SET accepted_played_ms=accepted_played_ms+1000 WHERE session_id=33003');
    const recovered=await f.chat(typedQuery,{conversation_id:0,music_performance_request_id:crashKey});
    equal(recovered.response.status,200,recovered.raw);check(marker(recovered.data),recovered.raw);
    equal([recovered.data.conversation_id,recovered.data.user_message_id],
      [Number(committed.row.origin_conversation_id),Number(committed.row.user_message_id)],fault+': recovery reuses original Chat and user turn.');
    equal(marker(recovered.data).result_hash,committed.row.result_hash,fault+': recovery keeps the pre-interruption result despite new source events.');
    equal(proof(recovered.data),committed.proof,fault+': recovery reuses the original proof and generation.');
    const bound=(await f.helper('snapshot',{request_id:crashKey})).data;
    const immutable=row=>Object.fromEntries(Object.entries(row).filter(([key])=>!['assistant_message_id','reviewed_ms'].includes(key)));
    equal(immutable(bound.row),immutable(committed.row),fault+': binding cannot alter the stored request, snapshot, nonce or proof expiry.');
    equal(Number(bound.row.assistant_message_id),recovered.data.assistant_message_id);
    equal(aggregateCount(),beforeCrashAggregate+1,fault+': recovery performs no second aggregation.');
    const recoveredCounts=await f.counts();equal(recoveredCounts.chat_conversations,afterCrash.chat_conversations);
    equal(recoveredCounts.chat_messages,afterCrash.chat_messages+1,fault+': recovery binds exactly one assistant.');
    const again=await f.chat(typedQuery,{conversation_id:0,music_performance_request_id:crashKey});
    equal(again.data.assistant_message_id,recovered.data.assistant_message_id);equal(await f.counts(),recoveredCounts);
    equal(aggregateCount(),beforeCrashAggregate+1);
  }

  for(const mode of ['typed','voice']){
    const releaseKey=randomUUID(),input=voiceBody(typedQuery,'performance-release-'+randomUUID(),{music_performance_request_id:releaseKey});
    const send=()=>mode==='typed'?f.chat(typedQuery,{music_performance_request_id:releaseKey}):voice(input);
    const result=reply=>mode==='typed'?reply.data:reply.done;
    const beforeRelease=await f.counts(),beforeReleaseAggregate=aggregateCount();
    await f.helper('authority_race',{mode:'release'});
    const blocked=await send();equal(blocked.response.status,200,blocked.raw);check(result(blocked),blocked.raw);
    equal(Number((await rows('SELECT fired FROM fixture_performance_race WHERE id=1'))[0].fired),1,
      mode+': an independent writer revoked the workspace in the real final owner callback after binding.');
    check(!marker(result(blocked))&&!proof(result(blocked)),mode+': a live reply cannot release a marker or proof after late authority loss.');
    check(!JSON.stringify(result(blocked)).includes('Performance Studio'),mode+': a live reply cannot retain private figures after late authority loss.');
    const stored=(await f.helper('snapshot',{request_id:releaseKey})).data;
    check(Number(stored.row.assistant_message_id)>0,mode+': the immutable snapshot and opaque assistant were genuinely bound before revocation.');
    equal((await f.counts()).music_performance_results_v1,beforeRelease.music_performance_results_v1+1);
    equal(aggregateCount(),beforeReleaseAggregate+1,mode+': final current-access release performs no second aggregate.');
    await f.control('UPDATE artist_workspaces_v181 SET artist_user_id=1 WHERE id=330');
    await f.helper('authority_race',{mode:''});
    const beforeReleaseRetry=await f.counts(),recovered=await send();
    equal(recovered.response.status,200,recovered.raw);equal(marker(result(recovered)).result_hash,stored.row.result_hash);
    equal(result(recovered).assistant_message_id,Number(stored.row.assistant_message_id));
    equal(proof(result(recovered)),stored.proof,mode+': exact retry restores only the original unexpired proof, nonce and generation.');
    equal(await f.counts(),beforeReleaseRetry,mode+': exact retry adds no Chat, message, model call or snapshot.');
    equal(aggregateCount(),beforeReleaseAggregate+1);

    // Only the voice endpoint supplies an outer callback to early replay. The
    // typed endpoint has no such late writer seam; its exact replay is above.
    if(mode==='voice'){
      await f.helper('authority_race',{mode:'replay'});
      const replayBlocked=await send();equal(replayBlocked.response.status,200,replayBlocked.raw);check(result(replayBlocked),replayBlocked.raw);
      equal(Number((await rows('SELECT fired FROM fixture_performance_race WHERE id=1'))[0].fired),1,
        'Voice existing-only replay runs its actual final owner callback with an independent authority writer.');
      check(!marker(result(replayBlocked))&&!proof(result(replayBlocked)),'Voice replay rechecks access after its outer authority callback.');
      check(!JSON.stringify(result(replayBlocked)).includes('Performance Studio'),'Voice replay cannot return earlier private figures.');
      equal((await f.helper('snapshot',{request_id:releaseKey})).data.row,stored.row,'A denied late replay changes no immutable receipt or binding.');
      await f.control('UPDATE artist_workspaces_v181 SET artist_user_id=1 WHERE id=330');
      await f.helper('authority_race',{mode:''});
    }

    await f.control('UPDATE music_performance_results_v1 SET review_expires_ms=? WHERE request_key=?',[Date.now()-1000,releaseKey]);
    const expiredRow=(await f.helper('snapshot',{request_id:releaseKey})).data;
    equal(expiredRow.proof,null,mode+': the original persisted proof is now expired.');
    const expiredRetry=await send();equal(expiredRetry.response.status,200,expiredRetry.raw);
    equal(marker(result(expiredRetry)).result_hash,stored.row.result_hash,mode+': expiry preserves the exact original accessible report.');
    check(!proof(result(expiredRetry)),mode+': retry after expiry cannot issue or renew review proof.');
    equal((await f.helper('snapshot',{request_id:releaseKey})).data.row,expiredRow.row,mode+': expiry replay leaves the original receipt unchanged.');
    equal(await f.counts(),beforeReleaseRetry);equal(aggregateCount(),beforeReleaseAggregate+1);
  }

  const voiceInput=voiceBody(totalsQuery,'performance-voice-'+randomUUID(),{conversation_id:0});
  const spoken=await voice(voiceInput);equal(spoken.response.status,200,spoken.raw);check(spoken.done,spoken.raw);check(marker(spoken.done),spoken.raw);
  const spokenReport=(await accepted(f.performance('read',{conversation_id:spoken.done.conversation_id,
    reference:marker(spoken.done).reference,result_hash:marker(spoken.done).result_hash}))).performance;
  verifyProof(proof(spoken.done),spokenReport);
  const cachePath=join(f.root,'private/runtime-v125/idempotency',createHash('sha1').update('voice-chat:user-1:agent-7|'+voiceInput.idempotency_key).digest('hex')+'.json');
  const cache=JSON.parse(readFileSync(cachePath,'utf8')).result;
  check(!JSON.stringify(cache).includes(proof(spoken.done).token),'Voice cache does not persist the live review token.');
  const beforeVoiceRetry=await f.counts(),beforeVoiceAggregate=aggregateCount();
  const spokenRetry=await voice(voiceInput);equal(spokenRetry.response.status,200,spokenRetry.raw);check(spokenRetry.done,spokenRetry.raw);
  equal(spokenRetry.done.conversation_id,spoken.done.conversation_id);equal(marker(spokenRetry.done),marker(spoken.done));
  equal(proof(spokenRetry.done),proof(spoken.done),'The final voice release preserves the exact original unexpired review proof.');
  equal(await f.counts(),beforeVoiceRetry);equal(aggregateCount(),beforeVoiceAggregate);
  for(const changes of [{conversation_id:spoken.done.conversation_id},{message:typedQuery}]){
    const denied=await voice({...voiceInput,...changes});check(!denied.done||!marker(denied.done),'Changed original voice identity cannot replay the report.');
  }
  equal(aggregateCount(),beforeVoiceAggregate);

  await f.control('UPDATE artist_workspaces_v181 SET artist_user_id=2 WHERE id=?',[f.seed.workspace_id]);
  await accepted(read(first),403);await accepted(report('dated',dated,firstKey),403);await accepted(review(proof(firstData)),403);
  const revokedMind=await mind();equal(revokedMind.response.status,200,revokedMind.raw);
  check(!revokedMind.data.state.music_performance_v1,'Top of Mind removes a report when current workspace authority is revoked.');
  equal(aggregateCount(),beforeVoiceAggregate,'Revoked replay/status reads do not aggregate another report.');
  console.log('MUSIC_PERFORMANCE_API_V1=PASS '+checks+' real PHP/SQLite HTTP, typed/NDJSON, immutable snapshots, review, destinations, Top of Mind and recovery checks; zero skips');
}catch(error){console.error(f.logs.split('\n').filter(line=>!/ Accepted$| Closing$/.test(line)).slice(-55).join('\n'));throw error;}
finally{f.close();}
