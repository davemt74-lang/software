import assert from 'node:assert/strict';
import {randomUUID} from 'node:crypto';
import {startMusicSessionFixture} from './music-session-fixture-v1.mjs';

// Shipped PHP endpoint and actual SQL. Only inherited authentication and external providers are fixtures.
const fixture=await startMusicSessionFixture();
let checks=0;
const equal=(actual,expected,label)=>{assert.deepEqual(actual,expected,label);checks++;};
const ok=(value,label)=>{assert.ok(value,label);checks++;};
const sql=(statement,args=[])=>fixture.run('$q=db()->prepare($argv[2]);$q->execute(json_decode($argv[3],true,512,JSON_THROW_ON_ERROR));',statement,JSON.stringify(args));
const count=table=>Number(fixture.readDb('SELECT COUNT(*) AS n FROM '+table)[0].n);
const digest=(except=[])=>fixture.run('echo music_preferences_fixture_digest_v1(db(),json_decode($argv[2],true,512,JSON_THROW_ON_ERROR));',JSON.stringify(except));
const sourceDigest=()=>digest(['music_sessions_v1','music_session_requests_v1']);
const request=(action,fields={},options={})=>fixture.sessionRequest(action,fields,options);
const response=async(promise,status=200)=>{
  const r=await promise,data=await fixture.json(r);
  equal(r.status,status,JSON.stringify(data));equal(data.ok,status===200,JSON.stringify(data));
  equal(r.headers.get('cache-control'),'private, no-store');
  return data;
};
const read=async(fields={})=>(await response(request('read',fields))).session;
const checkpoint=(entries,current_index,receipt,expected_revision,request_id=randomUUID(),status=200)=>
  response(request('checkpoint',{entries,current_index,receipt,expected_revision,request_id}),status);
const raw=(body,type='application/json')=>fetch(fixture.baseURL+'/api/music-session-v1.php',{
  method:'POST',headers:{...fixture.credentials.headers,'Content-Type':type},body});
const identities=p=>p.items.map(item=>[item.source,item.source_id]);
const native={kind:'n',id:String(fixture.seeded.native)};
const youtube={kind:'y',id:fixture.seeded.ordinary};

try {
  await response(fixture.get('/api/music-session-v1.php'),405);
  await response(request('read',{}, {user:999}),401);
  await response(request('read',{}, {token:'invalid'}),419);
  for(const body of ['{bad json','[]','null'])await response(raw(body),422);
  await response(raw('{}','text/plain'),415);
  await response(raw('x'.repeat(65537)),413);
  await response(request('unknown'),422);
  for(const fields of [{agent_id:'7'},{conversation_id:0},{conversation_id:true},{owner_user_id:22},{source:'stoneward'},
    {session_id:[]},{items:[]},{resume:true},{unexpected:true}])await response(request('read',fields),422);
  await response(request('read',{agent_id:8}),403);
  await response(request('read',{conversation_id:52}),403);
  const beforeRead=digest();let p=await read();
  equal([p.session.id,p.session.revision,p.session.status,p.items],[null,0,'empty',[]]);
  equal(digest(),beforeRead,'Empty read neither installs nor writes a session.');
  const originalSources=sourceDigest(),key=randomUUID();
  const initial=await checkpoint(fixture.entries,0,native,0,key);p=initial.session;
  const id=p.session.id;
  equal([p.protocol,p.intent,p.session.status,p.session.current_index,initial.replayed],['vp3_music_chat_v1','session','active',0,false]);
  equal(identities(p),[['vp3','71'],['youtube','vp300000006'],['vp3','42']]);
  equal([p.session.resume_seconds,p.session.resume_available],[22,true]);
  ok(!p.autoplay&&!p.media_playback,'Saving progress is not a playback action.');
  equal(sourceDigest(),originalSources,'Checkpoint writes no listening, provider, taste or playlist state.');
  const requestCount=count('music_session_requests_v1');
  const retry=await checkpoint(fixture.entries,0,native,0,key);
  equal([retry.replayed,retry.session.session.revision,count('music_session_requests_v1')],[true,1,requestCount]);
  await checkpoint([...fixture.entries].reverse(),0,null,0,key,409);
  await checkpoint(fixture.entries,1,null,0,randomUUID(),409);
  for(const fields of [{entries:[]},{entries:null},{entries:{}},{entries:Array(101).fill(fixture.entries[0])},{current_index:-1},
    {current_index:'0'},{current_index:3},{expected_revision:'1'},{expected_revision:-1},{request_id:''},
    {receipt:[]},{receipt:{kind:'failed',id:'1'}},{receipt:{kind:'n',id:native.id,position_ms:1000}},
    {entries:[{kind:'raw',source:'vp3',source_id:'71'}]},
    {entries:[{...fixture.entries[0],title:'Forged title'}]},{position_ms:99999},{owner_user_id:22}]) {
    await response(request('checkpoint',{entries:fixture.entries,current_index:0,receipt:native,
      expected_revision:p.session.revision,request_id:randomUUID(),...fields}),422);
  }
  await checkpoint(fixture.entries,1,native,p.session.revision,randomUUID(),409);
  await checkpoint(fixture.entries,0,{kind:'n',id:String(fixture.seeded.foreign)},p.session.revision,randomUUID(),409);
  const beforeRestore=digest();const reopened=await read({session_id:id});
  equal(identities(reopened),identities(p));equal(digest(),beforeRestore);
  const sibling=await response(request('read',{session_id:id,conversation_id:42}));
  equal(sibling.session.session.id,id,'The same private Agent can restore from another authorized Chat.');
  await response(request('read',{session_id:id,agent_id:8,conversation_id:44}),410);
  const foreign=await fixture.auth(22);
  await response(request('read',{session_id:id,agent_id:9,conversation_id:52},{user:22,auth:foreign}),410);

  const plays=count('track_play_sessions');
  const resolved=await response(request('resolve',{session_id:id,revision:p.session.revision,index:0,resume:true}));
  equal(resolved.media_playback.track_id,71);equal(count('track_play_sessions'),plays,'Resolve does not count a new listen.');
  for(const fields of [{revision:0},{index:1,resume:true}])await response(request('resolve',{
    session_id:id,revision:p.session.revision,index:0,resume:true,...fields}),409);
  for(const fields of [{resume:'true'},{index:-1},{index:'0'},{revision:'1'},{session_id:''},{position_seconds:900}])await response(request('resolve',{
    session_id:id,revision:p.session.revision,index:0,resume:true,...fields}),422);
  p=(await checkpoint(fixture.entries,1,null,p.session.revision)).session;
  equal([p.session.current_index,p.session.resume_seconds,p.session.resume_available],[1,null,false]);
  p=(await checkpoint(fixture.entries,1,youtube,p.session.revision)).session;
  equal([p.session.resume_seconds,p.session.resume_available],[12,true]);
  const yt=await response(request('resolve',{session_id:id,revision:p.session.revision,index:1,resume:true}));
  equal(yt.resume_ms,12000);equal(yt.youtube_results.videos[0].video_id,'vp300000006');
  const currentRetry=await checkpoint(fixture.entries,0,native,0,key);
  equal([currentRetry.replayed,currentRetry.session.session.current_index],[true,1]);

  const dump=JSON.stringify(fixture.readDb('SELECT * FROM music_sessions_v1'));
  for(const secret of ['History Moonlight','YouTube Song 6','vp300000006','Fixture Channel','history.mp3','thumbnail_url','https://']) {
    ok(!dump.includes(secret),'Stored session excludes provider/private metadata: '+secret);
  }
  for(const column of ['is_active','account_allowed','chat_allowed']) {
    sql('UPDATE users SET '+column+'=0 WHERE id=11');
    await response(request('read'),403);
    await response(request('end',{session_id:id,expected_revision:p.session.revision,request_id:randomUUID()}),403);
    sql('UPDATE users SET '+column+'=1 WHERE id=11');
  }
  sql("INSERT INTO user_agent_data_rules VALUES(7,'knowledge','playback-history','deny')");
  await response(request('read'),403);sql('DELETE FROM user_agent_data_rules WHERE agent_id=7');
  sql("UPDATE tracks SET visibility='private',owner_user_id=22,title='PRIVATE SESSION HTTP SECRET' WHERE id=71");
  p=await read();ok(!p.items[0].available&&!JSON.stringify(p).includes('PRIVATE SESSION HTTP SECRET')&&!JSON.stringify(p).includes('History Moonlight'));
  await response(request('resolve',{session_id:id,revision:p.session.revision,index:0,resume:false}),409);
  await response(request('save_playlist',{session_id:id,expected_revision:p.session.revision,title:'Unavailable session',request_id:randomUUID()}),409);
  const removeKey=randomUUID(),beforeRemove=p;
  p=(await response(request('remove',{session_id:id,expected_revision:p.session.revision,index:0,request_id:removeKey}))).session;
  equal([p.items.length,p.session.current_index,p.items[0].source,p.session.resume_seconds],[2,0,'youtube',12]);
  const removeRetry=await response(request('remove',{session_id:id,expected_revision:beforeRemove.session.revision,index:0,request_id:removeKey}));
  equal([removeRetry.replayed,removeRetry.session.items.length],[true,2]);
  await response(request('remove',{session_id:id,expected_revision:beforeRemove.session.revision,index:0,request_id:randomUUID()}),409);
  sql("UPDATE tracks SET visibility='public',owner_user_id=11,title='History Moonlight' WHERE id=71");

  const consent=fixture.readDb('SELECT * FROM agent_connection_youtube_consent_v1 WHERE owner_user_id=11')[0];
  sql("UPDATE agent_connection_youtube_consent_v1 SET policy_version='revoked' WHERE owner_user_id=11");
  const redacted=await read();ok(!redacted.items[0].available&&!JSON.stringify(redacted).includes('YouTube Song 6')&&!JSON.stringify(redacted).includes('vp300000006'));
  const revokedRetry=await checkpoint(fixture.entries,0,native,0,key);
  equal(revokedRetry.replayed,true);ok(!revokedRetry.session.items[0].available,'A successful old retry reprojects current revoked source metadata.');
  sql('UPDATE agent_connection_youtube_consent_v1 SET policy_version=?,accepted_at=? WHERE owner_user_id=11',[consent.policy_version,consent.accepted_at]);
  p=(await checkpoint([fixture.entries[0],fixture.entries[1],fixture.entries[0]],2,native,p.session.revision)).session;
  const saveKey=randomUUID(),lists=count('music_chat_playlists_v1');
  const saved=await response(request('save_playlist',{session_id:id,expected_revision:p.session.revision,title:'Evening HTTP session',request_id:saveKey}));
  equal(count('music_chat_playlists_v1'),lists+1);equal(identities(saved.playlist),identities(p));
  equal(saved.playlist.playlist.visibility,'private');
  const savedAgain=await response(request('save_playlist',{session_id:id,expected_revision:p.session.revision,title:'Evening HTTP session',request_id:saveKey}));
  equal([savedAgain.replayed,savedAgain.playlist.playlist.id,count('music_chat_playlists_v1')],[true,saved.playlist.playlist.id,lists+1]);
  await response(request('save_playlist',{session_id:id,expected_revision:p.session.revision,title:'Changed title',request_id:saveKey}),409);

  const endKey=randomUUID(),beforeEnd=p;
  p=(await response(request('end',{session_id:id,expected_revision:p.session.revision,request_id:endKey}))).session;
  equal([p.session.status,p.items,p.session.resume_available],['ended',[],false]);
  const endedAgain=await response(request('end',{session_id:id,expected_revision:beforeEnd.session.revision,request_id:endKey}));
  equal([endedAgain.replayed,endedAgain.session.session.status],[true,'ended']);
  await checkpoint(fixture.entries,0,null,beforeEnd.session.revision,randomUUID(),409);
  const afterEndRetry=await checkpoint(fixture.entries,0,native,0,key);
  equal([afterEndRetry.replayed,afterEndRetry.session.session.status],[true,'ended']);
  const next=(await checkpoint(fixture.entries,0,null,p.session.revision)).session;
  ok(next.session.id!==id&&next.session.revision>p.session.revision);
  await response(request('read',{session_id:id}),410);
  equal(count('track_play_sessions'),plays,'Session actions and playlist saving do not manufacture listening.');
  equal(count('music_chat_playlists_v1'),lists+1,'End does not remove a saved private playlist.');

  sql('DROP TABLE music_session_requests_v1');const beforeMissing=digest();
  const missing=await response(request('read'),503);equal(missing.code,'upgrade_required');
  equal(digest(),beforeMissing,'Missing-schema endpoint does not install itself.');
  ok(!/Fatal error|PHP Warning|Parse error/.test(fixture.logs),fixture.logs.slice(-16000));
  console.log(`Music sessions HTTP: ${checks} checks passed (real PHP, current sources, exact receipts, quiet restore and retry-safe mutations).`);
} catch(error) {console.error(fixture.logs.slice(-20000));throw error;}
finally {fixture.close();}
