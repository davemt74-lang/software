import assert from 'node:assert/strict';
import {startMusicDiscoveryFixture,musicDiscoveryProtocol,musicDiscoveryRoute} from './music-discovery-fixture-v1.mjs';

const f=await startMusicDiscoveryFixture();
let checks=0;
const equal=(actual,expected,label)=>{assert.deepEqual(actual,expected,label);checks++;};
const ok=(actual,label)=>{assert.ok(actual,label);checks++;};
const payload=(action='read',fields={})=>({protocol:musicDiscoveryProtocol,csrf_token:f.csrf,action,agent_id:7,conversation_id:42,selection:f.seed.selections.native,...fields});
const raw=async(body,{method='POST',type='application/json',query='',user=11,headers={}}={})=>{
  const response=await fetch(f.base+musicDiscoveryRoute+query,{method,headers:{...f.credentials.headers,'X-User':String(user),'Content-Type':type,...headers},...(method==='GET'?{}:{body})});
  return {status:response.status,data:await f.json(response),headers:response.headers};
};
const response=async(promise,status=200)=>{
  const r=await promise;equal(r.status,status,JSON.stringify(r.data)+'\n'+f.logs);equal(r.data.ok,status===200);
  equal(r.data.protocol,musicDiscoveryProtocol);equal(r.headers.get('cache-control'),'no-store, private, no-transform');
  equal(r.headers.get('x-content-type-options'),'nosniff');equal(r.headers.get('referrer-policy'),'no-referrer');
  return r.data;
};
const act=(action,fields={},options={})=>f.request(action,fields,options);
const count=table=>Number(f.readDb('SELECT COUNT(*) AS n FROM '+table)[0].n);
const firstSelection=f.seed.selections.native;
const select=name=>({selection:f.seed.selections[name]});
const mediaFollow=async(result,intent='ask',fields={},status=200,options={})=>{
  const r=await f.postJson('/api/media-research-v1.php',{action:'followup',agent_id:7,conversation_id:42,
    reference:result.reference,result_hash:result.result_hash,intent,...fields},options);
  const data=await f.json(r);equal(r.status,status,JSON.stringify(data)+'\n'+f.logs);equal(data.ok,status===200);
  equal(r.headers.get('cache-control'),'private, no-store');equal(r.headers.get('x-content-type-options'),'nosniff');
  if(status!==200){ok(!data.followup,'Rejected follow-up discloses no prepared links or private question');return data;}
  const value=data.followup;equal(value.protocol,'vp3_media_research_v1');
  equal([value.owner_user_id,value.agent_id,value.conversation_id],[11,fields.agent_id??7,fields.conversation_id??42]);
  equal(value.reference,fields.reference??result.reference);equal(value.result_hash,result.result_hash);equal(value.intent,intent);
  return value;
};
try{
  const initial=f.snapshot();
  await response(raw('',{method:'GET'}),405);
  await response(raw(JSON.stringify(payload()),{query:'?action=read'}),422);
  await response(act('read',{}, {user:0}),401);
  await response(act('read',{}, {token:'wrong-session'}),419);
  for(const value of [null,'',1,[],{}])await response(raw(JSON.stringify(payload('read',{csrf_token:value}))),419);
  await response(raw('{}',{type:'text/plain'}),415);
  for(const body of ['{bad','[]','null','true','{}'])await response(raw(body),422);
  await response(raw('x'.repeat(32769)),413);
  for(const fields of [
    {protocol:'another_protocol'},{action:'create'},{owner_user_id:22},{artist_name:'Dawn Ensemble'},{profile_url:'/other-dawn'},
    {audio_url:'https://untrusted.invalid/file.wav'},{agent_id:'7'},{agent_id:-1},{agent_id:true},{agent_id:Number.MAX_SAFE_INTEGER+1},
    {conversation_id:'42'},{conversation_id:0},{conversation_id:null},{conversation_id:1.1},{conversation_id:Number.MAX_SAFE_INTEGER+1},
    {selection:null},{selection:[]},{selection:{}},{view:'other'},{album_id:1},{view:'album',album_id:0},{view:'album',album_id:'1'},
    {tracks_after:-1},{tracks_after:'0'},{albums_after:1.1},{albums_after:true},{albums_after:Number.MAX_SAFE_INTEGER+1},
  ])await response(raw(JSON.stringify(payload('read',fields))),422);
  for(const selection of [
    {...firstSelection,artist_name:'Dawn Ensemble'}, {...firstSelection,index:25},{...firstSelection,index:-1},
    {...firstSelection,index:'0'},{...firstSelection,index:0.5},{...firstSelection,result_id:'z'.repeat(32)},
    {...firstSelection,revision:'x'.repeat(64)},{...firstSelection,kind:'artist'},
    {...f.seed.selections.playlist,revision:'1'},{...f.seed.selections.session,index:100},
  ])await response(act('read',{selection}),422);
  equal(f.snapshot(),initial,'Rejected discovery requests make no database changes or automatic installation');

  const before=f.snapshot();
  const read=await response(act('read'));
  equal([read.owner_user_id,read.agent_id,read.conversation_id],[11,7,42]);
  ok(Math.abs(Date.now()-Date.parse(read.checked_at))<5000,'Checked time is the actual current read time');
  equal(read.origin.selection,firstSelection,'Response is bound to the displayed source selection');
  equal([read.origin.source,read.origin.source_id,read.origin.catalog_track_id],['vp3','41',141]);
  equal(read.artist,{kind:'vp3_artist',workspace_id:14,artist_user_id:11,name:'Dawn Ensemble',profile_url:'/dawn-ensemble'});
  equal(read.capabilities,{play:true,ask:true,research:true});
  equal([read.albums.items.length,read.recordings.items.length],[20,25],'Both independent artist pages are bounded');
  ok(read.albums.has_more&&read.recordings.has_more,'Both continuations remain available');
  const other=await response(act('read',select('other')));
  equal(other.artist.name,read.artist.name,'Seed intentionally has duplicate display names');
  equal([other.artist.workspace_id,other.artist.artist_user_id,other.artist.profile_url],[15,22,'/other-dawn'],'Identity follows exact source ownership');
  const album=await response(act('read',{view:'album'}));
  equal(album.album.id,1);ok(album.recordings.items.length>1&&album.recordings.items.every(item=>item.album?.id===1));
  const albumOrder=[];let albumTrackAfter=0,albumTrackPages=0;
  do{
    const value=(await response(act('read',{view:'album',album_id:65,tracks_after:albumTrackAfter}))).recordings;
    ok(value.items.length<=25&&value.scanned<=200,'Album recording scan/page bounds remain enforced');
    for(const item of value.items){ok(!albumOrder.includes(item.catalog_track_id),'Album continuation never repeats a recording');albumOrder.push(item.catalog_track_id);}
    if(value.next_after!==null)ok(value.next_after!==albumTrackAfter,'Album cursor follows exact track order and can decrease');
    albumTrackAfter=value.next_after;ok(++albumTrackPages<5,'Album pagination terminates');
  }while(albumTrackAfter!==null);
  equal(albumOrder,[265,...Array.from({length:35},(_,index)=>235-index)],'Album track_number order survives decreasing catalog IDs across pages');
  const emptyAlbum=await response(act('read',{view:'album',album_id:1,tracks_after:999}));
  equal([emptyAlbum.recordings.items,emptyAlbum.recordings.scanned,emptyAlbum.recordings.next_after,emptyAlbum.recordings.has_more],[[],200,1200,true]);
  equal((await response(act('read',{view:'album',album_id:1,tracks_after:1200}))).recordings.items.map(item=>item.catalog_track_id),[1201]);
  for(const id of [90,92,999999]){
    const value=await response(act('read',{view:'album',album_id:id}));
    equal(value.status,'unavailable');equal(value.album,null);equal(value.recordings.items,[]);
    ok(!JSON.stringify(value).includes('SECRET UNPUBLISHED'),'Unavailable album titles never leak');
  }
  const recordings=new Map();let after=0,pages=0;
  do{
    const value=(await response(act('read',{tracks_after:after}))).recordings;
    ok(value.items.length<=25&&value.scanned<=200,'Recording scan/page bounds are enforced');
    for(const item of value.items){ok(!recordings.has(item.catalog_track_id),'No duplicate recording '+item.catalog_track_id);recordings.set(item.catalog_track_id,item);}
    if(value.next_after!==null)ok(value.next_after>after,'Keyset recording continuation advances');
    after=value.next_after;ok(++pages<15,'Recording pagination terminates');
  }while(after!==null);
  equal(recordings.size,116);ok(recordings.has(310)&&recordings.has(1201),'Published recordings beyond80 and filtered windows remain reachable');
  for(const id of [403,404,406,407,501])ok(!recordings.has(id),'Unavailable/foreign recording is not disclosed: '+id);
  equal(recordings.get(401).album,null,'A playable recording does not disclose its unpublished album');
  equal([recordings.get(405).available,recordings.get(405).native_revision,recordings.get(405).audio_url],[false,null,null]);
  const empty=await response(act('read',{albums_after:1000,tracks_after:1000}));
  for(const kind of ['albums','recordings'])equal([empty[kind].items,empty[kind].scanned,empty[kind].next_after,empty[kind].has_more],[[],200,1200,true],'An empty filtered '+kind+' page has a useful continuation');
  const continued=await response(act('read',{albums_after:1200,tracks_after:1200}));
  equal(continued.albums.items.map(x=>x.id),[1201]);equal(continued.recordings.items.map(x=>x.catalog_track_id),[1201]);
  let albums=[],albumAfter=0,albumPages=0;
  do{const page=(await response(act('read',{albums_after:albumAfter}))).albums;ok(page.items.length<=20&&page.scanned<=200);albums.push(...page.items.map(x=>x.id));albumAfter=page.next_after;ok(++albumPages<15);}while(albumAfter!==null);
  equal(albums.length,67);equal(new Set(albums).size,67);ok(albums.includes(65)&&albums.includes(1201),'Album pagination passes the former40 cap');

  const prompt=await response(act('prompt'));
  equal(prompt.requires_send,true);ok(prompt.draft.includes('/dawn-ensemble')&&prompt.draft.includes('supporting sources')&&prompt.draft.includes('dates'));
  const youtube=await response(act('read',select('youtube')));
  equal(youtube.artist.kind,'youtube_channel');equal([youtube.artist.channel_id,youtube.artist.channel_url],[null,null]);
  equal(youtube.artist.video_url,'https://www.youtube.com/watch?v=vp300000001');
  equal([youtube.recordings.items,youtube.albums.items],[[],[]]);equal(youtube.capabilities,{play:false,ask:true,research:false});
  ok(youtube.reason,'A missing verified channel identity is explained');
  const ytPrompt=await response(act('prompt',select('youtube')));ok(ytPrompt.draft.includes(youtube.artist.video_url)&&!ytPrompt.draft.includes('/dawn-ensemble'),'Same-name channel never acquires the native profile');
  const ytResearch=await response(act('research',select('youtube')));equal(ytResearch.items,[]);ok(ytResearch.reason);
  const legacy=await response(act('read',select('legacy')));equal(legacy.artist,null);equal(legacy.origin.track_url,'/track.php?id=45');equal(legacy.capabilities,{play:false,ask:false,research:false});
  equal((await response(act('prompt',select('legacy')))).draft,null);
  equal((await response(act('read',{...select('playlist'),conversation_id:43}))).artist.workspace_id,14,'Saved private playlist reopens in current owned Chat');
  equal((await response(act('read',select('playlist_youtube')))).artist.video_url,youtube.artist.video_url);
  equal((await response(act('read',select('session')))).artist.workspace_id,14,'Saved session uses its original canonical active entry');

  const target=recordings.get(310);
  const play=await response(act('play',{catalog_track_id:310,native_revision:target.native_revision,album_id:target.album.id}));
  equal([play.media_playback.type,play.media_playback.operation,play.media_playback.track_id],['media_playback','play',Number(target.source_id)]);
  ok(/^[a-f0-9]{64}$/.test(play.media_playback.proof),'Explicit Play has the existing session-bound proof');
  equal(play.item,target);equal(play.media_playback.revision,target.native_revision);
  for(const fields of [{catalog_track_id:'310',native_revision:target.native_revision},{catalog_track_id:310,native_revision:'bad'},
    {catalog_track_id:310,native_revision:target.native_revision,album_id:0},{catalog_track_id:310,native_revision:target.native_revision,url:'/media.php'}])await response(act('play',fields),422);
  for(const fields of [{catalog_track_id:310,native_revision:'0'.repeat(64)},
    {catalog_track_id:310,native_revision:target.native_revision,album_id:1},
    {catalog_track_id:501,native_revision:other.recordings.items[0].native_revision},
    {catalog_track_id:405,native_revision:target.native_revision},
    {...select('youtube'),catalog_track_id:310,native_revision:target.native_revision}])await response(act('play',fields),409);

  const segment=await response(act('research'));
  equal([segment.items,segment.has_more,segment.scanned],[[],true,20]);ok(typeof segment.next_cursor==='string');
  const older=await response(act('research',{cursor:segment.next_cursor}));
  equal(older.items.map(x=>x.result_hash),f.researchSeed.matching.map(x=>x.result_hash));equal(older.has_more,false);
  ok(older.items.every(x=>x.saved.saved&&Date.parse(x.checked_at)<Date.now()-30*86400000),'Saved results retain their actual age beyond30days');
  ok(older.items.every(x=>x.body&&x.sources[0]?.url&&x.reference.kind==='initiative'),'Earlier research opens substantive sourced results');
  for(const result of older.items){
    const r=await f.postJson('/api/media-research-v1.php',{action:'read',agent_id:7,conversation_id:42,reference:result.reference});
    const opened=await f.json(r);equal(r.status,200);equal(opened.research.result_hash,result.result_hash);equal(opened.research.body,result.body);
  }
  const original=older.items[0];
  equal([original.delivery,original.origin.conversation_id,original.origin.message_id],['private',43,null],'The finding is useful before any Chat delivery');
  const question=await mediaFollow(original);
  equal([question.mode,question.artist,question.videos,question.video_expires_at],['draft',null,[],null]);
  ok(question.prompt.includes(original.title)&&question.prompt.includes(original.checked_at)&&question.prompt.includes(original.body),'Follow-up preserves the exact captured title, date and substantive evidence');
  ok(question.prompt.includes(original.sources[0].url)&&Buffer.byteLength(question.prompt)<=7600,'Follow-up preserves a whole exact supporting source within its byte bound');
  ok(!question.prompt.includes('PRIVATE RIGHTS')&&!question.prompt.includes('private@example'),'Follow-up excludes unrelated private metadata');
  const savedQuestion=await mediaFollow(original,'ask',{reference:{kind:'saved',id:f.researchSeed.matching[0].saved_id}});
  equal(savedQuestion.prompt,question.prompt,'Saved rediscovery has the exact original question, not a new research run');
  const inOriginalChat=await mediaFollow(original,'ask',{conversation_id:43});equal(inOriginalChat.prompt,question.prompt);
  const artistFollow=await mediaFollow(original,'artist');
  equal([artistFollow.mode,artistFollow.prompt,artistFollow.artist],['artist',null,{workspace_id:14,artist_user_id:11,title:'Dawn Ensemble',url:'/dawn-ensemble'}]);
  const otherFollow=await mediaFollow(f.researchSeed.other[0],'artist');
  equal([otherFollow.artist.workspace_id,otherFollow.artist.artist_user_id,otherFollow.artist.url],[15,22,'/other-dawn'],'Same-name artist follow-through retains exact provenance');
  const noPrepared=await mediaFollow(original,'videos');equal(noPrepared.mode,'draft');ok(noPrepared.prompt.startsWith('Find official or live performance videos')&&noPrepared.reason.includes('No eligible prepared videos'),'No prepared cache gives a useful explicit Find videos question');
  for(const fields of [{result_hash:null},{result_hash:[]},{result_hash:''},{result_hash:'A'.repeat(64)},{intent:null},{intent:'send'},
    {reference:null},{reference:[]},{reference:{kind:'initiative',run_id:'10001'}},{reference:{...original.reference,title:'Invented'}},
    {owner_user_id:11},{prompt:'Invented question'},{videos:[]},{url:'/other-dawn'},{playlist_run_id:10001}])await mediaFollow(original,'ask',fields,422);
  await mediaFollow(original,'ask',{result_hash:'0'.repeat(64)},409);
  await mediaFollow(original,'ask',{reference:f.researchSeed.matching[1].reference},409);
  await mediaFollow(original,'ask',{},419,{token:'invalid'});
  await mediaFollow(original,'ask',{},401,{user:0});
  await mediaFollow(original,'ask',{agent_id:8},403);
  await mediaFollow(original,'ask',{},403,{headers:{'X-Test-Participant':'1'}});
  await response(act('research',{...select('other'),cursor:segment.next_cursor}),409);
  for(const cursor of ['',1,[],{},'not-a-cursor'])await response(act('research',{cursor}),422);
  const decoded=JSON.parse(Buffer.from(segment.next_cursor.slice(5),'base64url').toString('utf8'));
  const expired='mdc1.'+Buffer.from(JSON.stringify({...decoded,until:1})).toString('base64url');
  await response(act('research',{cursor:expired}),409);
  const privateWire=JSON.stringify([read,[...recordings.values()],other,album,prompt,play,older,youtube]);
  for(const sentinel of ['PRIVATE RIGHTS','private@example','PRIVATE LYRICS','native.wav','audio_path','grant_hash','_proofs','SECRET UNPUBLISHED'])ok(!privateWire.includes(sentinel),'Private source is absent: '+sentinel);
  equal(f.snapshot(),before,'Read, paging, source-aware drafts, exact proof issuance and research reopening cause no database writes');
  for(const table of ['track_play_sessions','track_play_events','vp3_youtube_playback_v1','vp3_youtube_playlist_plays_v1'])equal(count(table),0,'Discovery is not a playback or listening event: '+table);

  // Actual native Profile controller and canonical exact destinations, including
  // targets beyond the old first-page caps and anonymous audience rules.
  for(const [query,targetId]of [['music_track=310','music-track-310'],['music_album=65','music-album-65']]){
    const r=await f.get('/dawn-ensemble?'+query);const html=await r.text();equal(r.status,200);ok(html.includes('id="'+targetId+'"'));ok(html.includes('data-music-arrival="'+targetId+'"'));
    ok(!html.includes('Fatal error')&&!html.includes('PRIVATE RIGHTS')&&!html.includes('PRIVATE LYRICS'),'Native profile renders public data cleanly');
  }
  for(const query of ['music_track=0','music_track=01','music_track=1.0','music_track=1e2','music_track=9007199254740992',
    'music_track[]=310','music_track=310&music_track=311','Music_track=310','music.track=310','music_tracks_after=-1','music_unknown=1','music_album=65&music_track=310']){
    const r=await f.get('/dawn-ensemble?'+query);equal(r.status,422,'Strict native music destination: '+query);ok(!(await r.text()).includes('PRIVATE'));
  }
  const anonymous=await f.get('/dawn-ensemble?music_track=402',{user:0});const anonymousHtml=await anonymous.text();equal(anonymous.status,200);ok(anonymousHtml.includes('id="profileMusicNotice"'));ok(!anonymousHtml.includes('id="music-track-402"'),'Anonymous profile does not inherit signed-in member visibility');
  const member=await f.get('/dawn-ensemble?music_track=402');equal(member.status,200);ok((await member.text()).includes('id="music-track-402"'));
  const foreignTarget=await f.get('/dawn-ensemble?music_track=501');const foreignHtml=await foreignTarget.text();equal(foreignTarget.status,200);ok(foreignHtml.includes('id="profileMusicNotice"'));ok(!foreignHtml.includes('id="music-track-501"'),'Exact unavailable target does not substitute a foreign recording');
  const emptyProfile=await f.get('/dawn-ensemble?music_albums_after=1000&music_tracks_after=1000');const emptyHtml=await emptyProfile.text();equal(emptyProfile.status,200);ok(emptyHtml.includes('data-profile-music-more-albums')&&emptyHtml.includes('data-profile-music-more-recordings'),'Empty public pages keep both continuation links');
  const cover=await f.get('/media.php?track=41&type=cover');equal(cover.status,200);equal(cover.headers.get('content-type'),'image/png');ok((await cover.arrayBuffer()).byteLength>1000,'The actual Player artwork route has its production authority dependencies');

  for(const fields of [{agent_id:8},{agent_id:9,conversation_id:52}])await response(act('read',fields),403);
  await response(act('read',{conversation_id:43}),404);
  await response(act('read',{agent_id:8,conversation_id:44}),404);
  const foreign=await f.auth(22);
  for(const name of ['native','playlist','session'])await response(act('read',{...select(name),agent_id:9,conversation_id:52},{user:22,auth:foreign}),name==='session'?409:404);
  await response(act('read',{}, {headers:{'X-Test-Participant':'1'}}),403);
  await response(act('read',{selection:{...firstSelection,revision:'0'.repeat(64)}}),409);
  await response(act('read',{selection:{...f.seed.selections.playlist,revision:f.seed.selections.playlist.revision+1}}),409);
  for(const field of ['is_active','account_allowed','chat_allowed']){
    f.execute('UPDATE users SET '+field+'=0 WHERE id=11');await response(act('read'),403);await mediaFollow(original,'ask',{},403);f.execute('UPDATE users SET '+field+'=1 WHERE id=11');
  }
  f.execute('UPDATE user_agents SET is_active=0 WHERE id=7');await response(act('read'),403);f.execute('UPDATE user_agents SET is_active=1 WHERE id=7');
  f.execute("UPDATE user_agent_data_rules SET access_mode='deny' WHERE agent_id=7 AND resource_id='playback-history'");
  equal((await response(act('read'))).artist.workspace_id,14,'Public native result does not gain a history-consent requirement');
  equal((await response(act('read',select('playlist')))).artist.workspace_id,14,'Native playlist discovery is independent of history consent');
  await response(act('read',select('session')),403);
  f.execute("UPDATE user_agent_data_rules SET access_mode='allow' WHERE agent_id=7 AND resource_id='playback-history'");
  for(const [sql,restore]of [
    ['UPDATE artist_catalog_tracks_v181 SET is_published=0 WHERE id=141','UPDATE artist_catalog_tracks_v181 SET is_published=1 WHERE id=141'],
    ["UPDATE music_recordings_v1 SET archived_at='2026-11-01' WHERE catalog_track_id=141",'UPDATE music_recordings_v1 SET archived_at=NULL WHERE catalog_track_id=141'],
    ['UPDATE tracks SET is_published=0 WHERE id=41','UPDATE tracks SET is_published=1 WHERE id=41'],
  ]){f.execute(sql);await response(act('read'),409);f.execute(restore);}
  f.execute('UPDATE user_profiles SET is_public=0 WHERE user_id=11');
  const hidden=await response(act('read'));equal(hidden.artist,null);equal(hidden.capabilities,{play:false,ask:false,research:false});
  await mediaFollow(original,'artist',{},403);
  equal((await f.get('/dawn-ensemble?music_track=310',{user:0})).status,404);f.execute('UPDATE user_profiles SET is_public=1 WHERE user_id=11');
  const message=f.readDb('SELECT context_json FROM chat_messages WHERE id=?',[f.seed.result.source_message_id])[0].context_json;
  f.execute('UPDATE chat_messages SET context_json=? WHERE id=?',[JSON.stringify({shared_chat:true}),f.seed.result.source_message_id]);await response(act('read'),409);f.execute('UPDATE chat_messages SET context_json=? WHERE id=?',[message,f.seed.result.source_message_id]);
  const grant=f.readDb("SELECT setting_value FROM settings WHERE setting_key='native_music_research_owner_11'")[0].setting_value;
  f.run("require_once STONEFELLOW_ROOT.'/includes/agent-initiative-native-music-v1.php';vp3_native_music_research_save_v1(db(),11,false);");equal((await response(act('research'))).items,[]);equal((await response(act('read'))).artist.workspace_id,14);await mediaFollow(original,'ask',{},403);
  f.run("require_once STONEFELLOW_ROOT.'/includes/agent-initiative-native-music-v1.php';vp3_native_music_research_save_v1(db(),11,true);");equal((await response(act('research'))).items,[],'Reaccepting cannot revive research from an older grant');f.execute("UPDATE settings SET setting_value=? WHERE setting_key='native_music_research_owner_11'",[grant]);
  f.execute('UPDATE chat_conversations SET user_id=22 WHERE id=43');equal((await response(act('research'))).items,[]);await mediaFollow(original,'ask',{},403);f.execute('UPDATE chat_conversations SET user_id=11 WHERE id=43');
  const policy=f.readDb('SELECT policy_version FROM agent_connection_youtube_consent_v1 WHERE owner_user_id=11')[0].policy_version;
  f.execute("UPDATE agent_connection_youtube_consent_v1 SET policy_version='withdrawn' WHERE owner_user_id=11");await response(act('read',select('youtube')),403);f.execute('UPDATE agent_connection_youtube_consent_v1 SET policy_version=? WHERE owner_user_id=11',[policy]);
  const child=f.readDb('SELECT playlist_id FROM vp3_youtube_saved_playlists_v1 WHERE owner_user_id=11')[0].playlist_id;
  f.execute('UPDATE vp3_youtube_saved_playlists_v1 SET cached_until=1 WHERE playlist_id=?',[child]);const expiredBefore=f.snapshot();await response(act('read',select('playlist_youtube')),409);equal(f.snapshot(),expiredBefore,'Expired provider metadata is not refreshed by discovery');
  f.execute('ALTER TABLE music_recordings_v1 RENAME TO discovery_missing_recordings');const schemaBefore=f.snapshot();
  const unavailable=await response(act('read'),503);equal(unavailable.code,'upgrade_required');ok(!unavailable.error.includes('SQLSTATE'));equal(f.snapshot(),schemaBefore,'Missing schema read never installs or repairs storage');f.execute('ALTER TABLE discovery_missing_recordings RENAME TO music_recordings_v1');
  const currentResearch=f.addCurrentResearch();
  const currentBefore=f.snapshot();const current=await response(act('research'));
  const fresh=current.items.find(item=>item.result_hash===currentResearch.result_hash);
  ok(fresh&&fresh.saved.saved===false,'Current unbookmarked canonical research is rediscoverable');
  equal(fresh.reference,currentResearch.reference);equal(fresh.body,currentResearch.body);
  ok(Date.parse(fresh.checked_at)>Date.now()-60000,'The current result retains its source check time');
  const currentRead=await f.postJson('/api/media-research-v1.php',{action:'read',agent_id:7,conversation_id:42,reference:fresh.reference});
  equal(currentRead.status,200);equal((await f.json(currentRead)).research.result_hash,fresh.result_hash);
  equal(f.snapshot(),currentBefore,'Finding and reopening current research does not rerun or save research');
  const prepared=f.prepareResearchVideos(fresh.reference);
  equal([prepared.research.delivery,prepared.research.origin.message_id],['private',null]);
  ok(prepared.research.result_hash!==fresh.result_hash,'Prepared-cache association is part of the exact canonical worker result');
  const preparedBefore=f.snapshot();
  await mediaFollow(fresh,'videos',{},409);
  const readyVideos=await mediaFollow(prepared.research,'videos');
  equal([readyVideos.mode,readyVideos.prompt,readyVideos.artist],['videos',null,null]);
  equal(readyVideos.videos.map(video=>video.video_id),['vp300000001','vp300000002'],'Prepared links reject child-directed, unknown, malformed and duplicate candidates');
  equal(readyVideos.video_expires_at,new Date(prepared.playlist.expires_at*1000).toISOString().replace('.000Z','Z'));
  ok(readyVideos.videos.every(video=>video.url==='https://www.youtube.com/watch?v='+video.video_id),'Prepared videos use canonical exact destinations');
  equal((await mediaFollow(prepared.research,'ask')).mode,'draft');equal((await mediaFollow(prepared.research,'artist')).artist.url,'/dawn-ensemble');
  equal(f.snapshot(),preparedBefore,'Private prepared-video actions do not post, save, play, contact a provider, refresh a cache or write receipts');
  const cache=f.readDb('SELECT * FROM vp3_initiative_youtube_playlist_v1 WHERE run_id=?',[fresh.reference.run_id])[0];
  f.execute('UPDATE vp3_initiative_youtube_playlist_v1 SET expires_at=1 WHERE run_id=?',[fresh.reference.run_id]);
  const expiredCache=f.snapshot();equal((await mediaFollow(prepared.research,'videos')).mode,'draft');equal(f.snapshot(),expiredCache,'Expired prepared videos are not refreshed or removed by an explicit read');
  f.execute('UPDATE vp3_initiative_youtube_playlist_v1 SET expires_at=? WHERE run_id=?',[cache.expires_at,fresh.reference.run_id]);
  f.execute("UPDATE agent_connection_youtube_consent_v1 SET policy_version='withdrawn' WHERE owner_user_id=11");
  const revokedCache=f.snapshot();equal((await mediaFollow(prepared.research,'videos')).mode,'draft');equal(f.snapshot(),revokedCache,'Revoked provider consent offers a draft without provider work');
  f.execute('UPDATE agent_connection_youtube_consent_v1 SET policy_version=? WHERE owner_user_id=11',[policy]);
  f.execute('UPDATE vp3_initiative_youtube_playlist_v1 SET owner_user_id=22 WHERE run_id=?',[fresh.reference.run_id]);equal((await mediaFollow(prepared.research,'videos')).mode,'draft');
  f.execute('UPDATE vp3_initiative_youtube_playlist_v1 SET owner_user_id=11 WHERE run_id=?',[fresh.reference.run_id]);
  f.execute('ALTER TABLE vp3_initiative_youtube_playlist_v1 RENAME TO discovery_missing_prepared_cache');
  const missingCache=f.snapshot();equal((await mediaFollow(prepared.research,'videos')).mode,'draft');equal(f.snapshot(),missingCache,'Read-only follow-up never auto-installs the optional prepared cache');
  f.execute('ALTER TABLE discovery_missing_prepared_cache RENAME TO vp3_initiative_youtube_playlist_v1');
  equal((await mediaFollow(prepared.research,'videos')).videos,readyVideos.videos,'Restoring current cache authority reopens only the original verified video IDs');
  ok(!/Fatal error|Uncaught (?:Error|PDOException|TypeError)/.test(f.logs),'Every actual HTTP route has its required production dependencies');
  console.log(`MUSIC_DISCOVERY_API_V1=PASS ${checks} checks; actual discovery/research/Profile HTTP, exact canonical identities, signed Player action and read-only pagination; zero skips`);
}finally{f.close();}
