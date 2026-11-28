import assert from 'node:assert/strict';
import {randomUUID} from 'node:crypto';
import {performanceProtocol,performanceRoute,startMusicPerformanceFixture} from './music-performance-fixture-v1.mjs';

const f=await startMusicPerformanceFixture();let checks=0;
const equal=(a,b,label)=>{assert.deepEqual(a,b,label);checks++;};
const ok=(a,label)=>{assert.ok(a,label);checks++;};
async function accepted(promise,status=200){const result=await promise;equal(result.response.status,status,result.raw);equal(result.data.ok,status===200,result.raw);return result.data;}
const count=async table=>Number((await f.rows('SELECT COUNT(*) AS n FROM '+table))[0].n);
const selectors={workspace_id:330,period:'7d',timezone:'America/Phoenix',channel:'all',traffic:'audience'};
const report=(extra={},headers={})=>f.performance('report',{request_id:randomUUID(),view:'dated',selectors,...extra},headers);
const read=(p,extra={},headers={})=>f.performance('read',{reference:p.reference,result_hash:p.result_hash,...extra},headers);
const review=(p,proof,extra={},headers={})=>f.performance('review',{reference:p.reference,result_hash:p.result_hash,
  review_token:proof.token,review_generation:proof.generation,...extra},headers);
try{
  const originalCounts={snapshots:await count('music_performance_snapshots_v1'),messages:await count('chat_messages'),plays:await count('track_play_sessions')};
  const get=await f.request(performanceRoute);equal(get.response.status,405);equal(get.response.headers.get('allow'),'POST');
  await accepted(report({csrf_token:'wrong'}),419);await accepted(report({}, {'X-Fixture-Anonymous':'1'}),401);
  await accepted(report({protocol:'wrong'}),422);await accepted(report({agent_id:'7'}),422);await accepted(report({conversation_id:0}),422);
  await accepted(report({ignored_owner_id:1}),422);await accepted(report({request_id:'not-a-uuid'}),422);
  const wrongType=await fetch(f.base+performanceRoute,{method:'POST',headers:{Cookie:f.cookie,'Content-Type':'text/plain'},body:'{}'});equal(wrongType.status,415);
  const badJson=await fetch(f.base+performanceRoute,{method:'POST',headers:{Cookie:f.cookie,'Content-Type':'application/json'},body:'{'});equal(badJson.status,422);
  const tooBig=await fetch(f.base+performanceRoute,{method:'POST',headers:{Cookie:f.cookie,'Content-Type':'application/json'},body:' '.repeat(16385)});equal(tooBig.status,413);
  const query=await f.json(performanceRoute+'?workspace=330',{protocol:performanceProtocol,action:'report',csrf_token:'fixture',agent_id:7,conversation_id:14,request_id:randomUUID(),view:'dated',selectors});equal(query.response.status,422);
  equal(await count('music_performance_snapshots_v1'),originalCounts.snapshots,'Invalid requests do not save report evidence.');

  const key=randomUUID(),first=await accepted(report({request_id:key})),p=first.performance,proof=first.music_performance_review_v1;
  equal(first.replayed,false);equal(p.protocol,performanceProtocol);equal(p.workspace,{id:330,name:'Performance Studio'});
  equal([p.owner_user_id,p.agent_id,p.conversation_id,p.origin.conversation_id,p.origin.message_id],[1,7,14,14,null]);
  equal([p.summary.qualified_plays,p.summary.listening_ms,p.summary.starts,p.summary.completed_plays,p.summary.completion_known_plays,p.summary.completion_percent],[3,45000,3,1,2,50]);
  equal(p.ranking.metric,'listening_ms');equal(p.ranking.items.map(row=>row.catalog_track_id),[331,332]);
  equal(p.comparison.basis,'preceding_equal_calendar_days_v1');equal(p.comparison.status,'limited');
  equal(p.comparison.deltas.qualified_plays,{absolute:3,current:3,previous:0,relative_percent:null});
  equal(p.comparison.deltas.completion_percent,{current:50,percentage_points:null,previous:null});
  ok(p.comparison.notes.some(text=>text.includes('today')),'An incomplete current day is disclosed.');
  ok(p.observations.some(item=>item.kind==='leading_page')&&p.observations.some(item=>item.kind==='qualified_change'));
  equal(p.source_activity.pages.items.map(row=>row.url),['https://vp3.example.test/player.php','https://artist.example.test/track/public-performance']);
  equal(p.source_activity.pages.items[1].provenance,'registered_site_reported_page');
  equal(p.source_activity.pages.items[1].metrics.qualified_plays,1);equal(p.recommendation.kind,'review_completion');
  for(const secret of ['PRIVATE RIGHTS','private@example.test','PRIVATE-QUERY','listener_hash','listener_key'])ok(!JSON.stringify(first).includes(secret),'No private source field '+secret);
  const target=new URL(p.actions[0].url,'https://vp3.example.test');
  equal(target.pathname,'/music-workspace.php');equal(target.searchParams.get('workspace'),'330');equal(target.searchParams.get('music_report'),'dated');
  for(const [field,value] of Object.entries(p.selectors))if(field!=='workspace_id')equal(target.searchParams.get(field),String(value),'Exact destination '+field);
  ok(/^[a-f0-9]{64}$/.test(proof.token)&&proof.reference.id===p.reference.id,'A live report supplies only its own review proof.');
  equal(await f.latest(),null,'Unreviewed preparation does not become the last reviewed report.');
  const reopened=await accepted(read(p));equal(reopened.performance,p);equal(reopened.music_performance_review_v1,undefined,'Read never mints review proof.');
  const elsewhere=await accepted(read(p,{conversation_id:15}));equal(elsewhere.performance.conversation_id,15);equal(elsewhere.performance.origin.conversation_id,14);
  await accepted(read(p,{result_hash:'0'.repeat(64)}),409);
  await accepted(read(p,{agent_id:8,conversation_id:12}),404);
  await accepted(read(p,{}, {'X-Fixture-User':'2'}),403);
  await accepted(report({request_id:key,conversation_id:15}),409);
  await accepted(report({request_id:key,selectors:{...selectors,channel:'native'}}),409);

  // Replaying a request uses captured evidence after the live measurement changes.
  await f.rows('UPDATE music_listening_sessions_v1 SET accepted_played_ms=19000 WHERE session_id=3302');
  const replay=await accepted(report({request_id:key}));equal(replay.replayed,true);equal(replay.performance,p);equal(replay.music_performance_review_v1,proof);
  equal(await count('music_performance_snapshots_v1'),originalCounts.snapshots+1);await f.rows('UPDATE music_listening_sessions_v1 SET accepted_played_ms=15000 WHERE session_id=3302');
  const second=await accepted(report({view:'totals',selectors:{workspace_id:330,channel:'all',traffic:'audience'}}));
  equal(second.performance.comparison,null);equal(second.performance.source_activity,null);equal(second.performance.period,null);
  equal(second.performance.ranking.metric,'qualified_plays');equal(second.performance.summary.qualified_plays,3);equal(second.performance.summary.listening_ms,50000);
  ok(second.performance.history,'Totals disclose retained-history coverage.');
  equal(second.performance.selectors,{channel:'all',traffic:'audience',workspace_id:330});
  await accepted(report({view:'totals',selectors:{workspace_id:330,channel:'all',traffic:'audience',period:'7d'}}),422);
  await accepted(report({selectors:{...selectors,limit:999}}),422);
  await accepted(report({selectors:{...selectors,workspace_id:15}}),403);
  await accepted(report({selectors:{...selectors,recording_id:f.seed.second_recording_id}}));
  const site=await accepted(report({selectors:{...selectors,channel:'provider',site_id:f.seed.site_id}}));
  equal(site.performance.summary.qualified_plays,1);equal(site.performance.source_activity.pages.items.length,1);
  equal(site.performance.selectors.site_id,f.seed.site_id);
  ok(site.performance.actions[0].url.includes('site_id='+f.seed.site_id),'Exact site selection survives destination construction.');

  const acknowledged=await accepted(review(second.performance,second.music_performance_review_v1));equal(acknowledged.replayed,false);
  equal((await f.latest()).reference,second.performance.reference);equal((await f.latest()).music_performance_review_v1,undefined);
  const oldAcknowledged=await accepted(review(p,proof));equal(oldAcknowledged.replayed,false);
  equal((await f.latest()).reference,second.performance.reference,'Late older acknowledgments cannot displace a newer generation.');
  const oldAgain=await accepted(review(p,proof));equal(oldAgain.replayed,true);equal(oldAgain.reviewed_at,oldAcknowledged.reviewed_at);
  await accepted(review(p,proof,{review_token:'f'.repeat(64)}),409);
  const expireKey=randomUUID(),expired=await accepted(report({request_id:expireKey}));
  await f.rows('UPDATE music_performance_snapshots_v1 SET review_expires_at=1 WHERE id=?',[expired.performance.reference.id]);
  await accepted(review(expired.performance,expired.music_performance_review_v1),410);
  const replayExpired=await accepted(report({request_id:expireKey}));equal(replayExpired.replayed,true);equal(replayExpired.music_performance_review_v1,undefined);
  equal((await accepted(read(expired.performance))).music_performance_review_v1,undefined);

  // Active workspace/account/Agent/original-Chat checks run again on every read/review.
  await f.rows('UPDATE artist_workspaces_v181 SET artist_user_id=2 WHERE id=330');
  await accepted(read(p),403);await accepted(review(p,proof),403);await accepted(report({request_id:key}),403);
  equal(await f.latest(),null,'Top of Mind drops reports whose current workspace authority was revoked.');
  await f.rows('UPDATE artist_workspaces_v181 SET artist_user_id=1 WHERE id=330');
  await f.rows('UPDATE user_agents SET is_active=0 WHERE id=7');await accepted(read(p),403);await f.rows('UPDATE user_agents SET is_active=1 WHERE id=7');
  await f.rows('UPDATE users SET is_active=0 WHERE id=1');await accepted(read(p),403);await f.rows('UPDATE users SET is_active=1 WHERE id=1');
  await f.rows('UPDATE chat_conversations SET user_agent_id=8 WHERE id=14');await accepted(read(p,{conversation_id:15}),403);await f.rows('UPDATE chat_conversations SET user_agent_id=7 WHERE id=14');
  await accepted(read(p,{}, {'X-Fixture-Denied':'1'}),403);await accepted(read(p,{}, {'X-Fixture-Plugin-Disabled':'1'}),403);
  equal(await count('chat_messages'),originalCounts.messages,'API read/review/report does not manufacture Chat replies.');
  equal(await count('track_play_sessions'),originalCounts.plays,'Report reads do not manufacture listening.');
  equal(await count('fixture_model_calls'),0,'API reports/reviews do not call a model.');equal(await count('fixture_archive_attempts'),0,'Reports never archive into Brain.');
  await f.rows('DROP TABLE music_performance_snapshots_v1');
  const missing=await accepted(read(p),503);equal(missing.code,'upgrade_required');
  equal((await f.rows("SELECT COUNT(*) AS n FROM sqlite_master WHERE name='music_performance_snapshots_v1'"))[0].n,0,'Readers do not recreate schema.');
  ok(!/Fatal error|PHP Warning|Parse error/.test(f.logs),f.logs.slice(-6000));
  console.log('MUSIC_PERFORMANCE_API_V1=PASS ('+checks+' real HTTP checks; zero skips)');
}catch(error){console.error(f.logs.slice(-12000));throw error;}finally{f.close();}
