import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {createHash,randomUUID} from 'node:crypto';
import {join} from 'node:path';
import {startMusicSessionRuntimeFixture} from './music-session-runtime-fixture-v1.mjs';

const f=await startMusicSessionRuntimeFixture();
let checks=0;
const equal=(actual,expected,label)=>{assert.deepEqual(actual,expected,label);checks++;};
const ok=(actual,label)=>{assert.ok(actual,label);checks++;};
const accepted=value=>{equal(value.response.status,200,value.raw);equal(value.data.ok,true,value.raw);return value.data;};
const events=raw=>raw.trim().split('\n').filter(Boolean).map(line=>JSON.parse(line));
const voice=async body=>{const response=await f.request('/api/chat-stream-v121.php?agent=7',body);return {...response,events:events(response.raw)};};
const done=value=>{const result=value.events.find(event=>event.type==='done')?.data;ok(result,value.raw);return result;};
const voiceBody=(message,key,extra={})=>({conversation_id:14,agent_context:{user_agent_id:7},csrf_token:'fixture',message,
  music_request_id:key+'-music',idempotency_key:key,...extra});
const current=async()=>accepted(await f.sessionRequest('read')).session;
const checkpoint=async(entries,index,revision,receipt=null)=>accepted(await f.sessionRequest('checkpoint',{
  entries,current_index:index,expected_revision:revision,request_id:randomUUID(),receipt})).session;
const noPlayback=(reply,label)=>{
  equal(reply.music_chat_v1,undefined,label+' has no extra music card');equal(reply.youtube_results,undefined,label+' has no provider command');
  equal(reply.media_playback,undefined,label+' has no playback descriptor');equal(reply.media,[],label+' has no appended recommendations');
  equal(reply.actions,[],label+' has no side action');equal(reply.music_session_v1.autoplay,undefined,label+' has no autoplay');
};
const safeReference=(row,label)=>{
  const wire=typeof row==='string'?row:JSON.stringify(row);
  for(const value of ['History Moonlight','YouTube Song 6','vp300000006','Fixture Channel','resume_seconds','native_revision','youtube_video','thumbnail_url','autoplay','entry_id'])
    ok(!wire.includes(value),label+' contains no '+value);
};
const cacheFor=body=>{
  const name=createHash('sha1').update('voice-chat:user-1:agent-7|'+body.idempotency_key).digest('hex')+'.json';
  return JSON.parse(readFileSync(join(f.root,'private/runtime-v125/idempotency',name),'utf8')).result;
};
try{
  const baseline=await f.state();
  const plays={native:baseline.track_play_sessions.length,youtube:baseline.vp3_youtube_playback_v1.length,child:baseline.vp3_youtube_playlist_plays_v1.length};
  const empty=accepted(await f.chat('Show my listening session'));
  equal(empty.music_session_v1.session.status,'empty');equal(empty.tool_receipt.status,'no_matches');noPlayback(empty,'empty read');
  equal((await f.sessionState()).music_sessions_v1.length,0,'Reading empty state does not create a session.');
  const first=await checkpoint([...f.entries,f.entries[0]],0,0,{kind:'n',id:String(f.seed.native)});
  equal(first.items.length,4);equal(first.session.resume_seconds,22);
  const continued=accepted(await f.chat('Continue my last listening session'));
  equal(continued.music_session_v1.session.id,first.session.id);equal(continued.music_session_v1.session.resume_seconds,22);
  equal(continued.tool_receipt.status,'read_complete');equal(continued.tool_receipt.changes_applied,false);noPlayback(continued,'typed continue');
  ok(continued.answer.includes('Select Resume'),'Typed continue offers an explicit user control.');
  const afterContinue=await f.state();
  const row=afterContinue.chat_messages.find(item=>Number(item.id)===continued.assistant_message_id);
  safeReference(row.context_json,'Persisted session reference');
  const reference=JSON.parse(row.context_json).music_session_v1;
  equal(Object.keys(reference).sort(),['action','agent_id','conversation_id','owner_user_id','protocol','session_id']);
  equal(reference.protocol,'vp3_music_session_v1');equal(reference.session_id,first.session.id);
  equal(row.message,'Private listening session state was displayed in this Chat.');
  equal(JSON.parse(row.context_json).skip_brain_archive,true);
  const userRow=afterContinue.chat_messages.find(item=>Number(item.id)===continued.user_message_id);
  equal(JSON.parse(userRow.context_json).skip_brain_archive,true,'Session instruction stays out of Brain archive.');
  const loaded=accepted(await f.json('/api/chat-v236.php?agent=7',{action:'load',conversation_id:14,csrf_token:'fixture'}));
  safeReference(loaded.messages.find(item=>Number(item.id)===continued.assistant_message_id).context_json,'Reopened session reference');

  const saveQuery='Save this session as my Evening playlist',saveKey='typed-session-save';
  const saved=accepted(await f.chat(saveQuery,{music_request_id:saveKey}));noPlayback(saved,'typed save');
  equal(saved.tool_receipt.changes_applied,true);equal(saved.music_session_v1.saved_playlist.item_count,4);
  const savedId=saved.music_session_v1.saved_playlist.id;
  const savedState=await f.sessionState();
  const rename=accepted(await f.music('playlist_update',{playlist_id:savedId,revision:saved.music_session_v1.saved_playlist.revision,title:'Renamed Evening'}));
  equal(rename.music_chat_v1.playlist.title,'Renamed Evening');
  const typedRetry=accepted(await f.chat(saveQuery,{music_request_id:saveKey}));noPlayback(typedRetry,'typed save retry');
  equal(typedRetry.replayed,true);equal(typedRetry.tool_receipt.changes_applied,false);
  equal(typedRetry.music_session_v1.saved_playlist.id,savedId);equal(typedRetry.music_session_v1.saved_playlist.title,'Renamed Evening');
  equal((await f.sessionState()).music_chat_playlists_v1.length,savedState.music_chat_playlists_v1.length,'Retry after rename creates no playlist.');
  ok((await f.chat('Save this session as Morning playlist',{music_request_id:saveKey})).response.status>=400,'Changed query cannot reuse a successful session request.');
  const clarify=accepted(await f.chat('Save this session'));noPlayback(clarify,'missing title');equal(clarify.tool_receipt.status,'clarification_required');

  const resumeBody=voiceBody('Resume my listening session','voice-session-resume');
  const spoken=done(await voice(resumeBody));noPlayback(spoken,'voice continue');equal(spoken.music_session_v1.session.resume_seconds,22);
  const chatCount=(await f.state()).chat_messages.length,sessionBefore=await f.sessionState();
  const cached=cacheFor(resumeBody);safeReference(cached,'Voice session cache');
  equal(cached.music_session_requested_conversation_id,14);equal(cached.music_session_v1.session_id,first.session.id);
  equal(cached.music_session_v1.action,'resume');equal(cached.music_session_v1.items,undefined);
  const retry=done(await voice(resumeBody));noPlayback(retry,'voice retry');equal(retry.replayed,true);
  equal(retry.music_session_requested_conversation_id,undefined);equal(retry.music_session_query_hash,undefined);
  equal((await f.state()).chat_messages.length,chatCount,'Voice retry creates no Chat turns.');
  equal(await f.sessionState(),sessionBefore,'Voice retry mutates no sessions or playlists.');
  for(const changed of [{message:'Show my listening session'},{conversation_id:15},{conversation_id:0},{ephemeral_protocol:true}]){
    const failure=await voice({...resumeBody,...changed});ok(failure.events.some(event=>event.type==='error'),'Changed voice binding rejected: '+JSON.stringify(changed));
    ok(!failure.events.some(event=>event.type==='start'||event.type==='done'),'Changed voice binding exposes no cached session.');
  }
  equal((await f.state()).chat_messages.length,chatCount,'Rejected voice binding creates no Chat turns.');

  const newChatBody=voiceBody('Show my listening session','voice-session-new-chat',{conversation_id:0});
  const newChat=done(await voice(newChatBody));noPlayback(newChat,'new Chat read');
  ok(newChat.conversation_id>0&&newChat.conversation_id!==14);equal(newChat.music_session_v1.session.id,first.session.id);
  equal(newChat.music_session_v1.conversation_id,newChat.conversation_id,'Session projects to the authorized new private Chat.');
  equal(cacheFor(newChatBody).music_session_requested_conversation_id,0,'Original zero requested conversation is kept separately.');
  const newChatState=await f.state();
  const newChatRetry=done(await voice(newChatBody));noPlayback(newChatRetry,'new Chat retry');
  equal([newChatRetry.conversation_id,newChatRetry.assistant_message_id],[newChat.conversation_id,newChat.assistant_message_id]);
  equal((await f.state()).chat_messages.length,newChatState.chat_messages.length,'Original zero-id retry does not allocate again.');
  ok((await voice({...newChatBody,conversation_id:newChat.conversation_id})).events.some(event=>event.type==='error'),'Allocated positive ID cannot replace the original zero request identity.');

  const voiceSaveBody=voiceBody('Save this session as Voice Mix playlist','voice-session-save');
  const voiceSaved=done(await voice(voiceSaveBody));noPlayback(voiceSaved,'voice save');equal(voiceSaved.tool_receipt.changes_applied,true);
  const voiceSavedId=voiceSaved.music_session_v1.saved_playlist.id;
  const voiceSaveState=await f.sessionState();
  const voiceSaveRetry=done(await voice(voiceSaveBody));noPlayback(voiceSaveRetry,'voice save retry');
  equal(voiceSaveRetry.music_session_v1.saved_playlist.id,voiceSavedId);equal(voiceSaveRetry.tool_receipt.changes_applied,false);
  equal(await f.sessionState(),voiceSaveState,'Voice cache replay saves no second playlist.');
  safeReference(cacheFor(voiceSaveBody),'Voice save cache');
  const endBody=voiceBody('End my listening session','voice-session-end');
  const ended=done(await voice(endBody));noPlayback(ended,'voice end');
  equal(ended.music_session_v1.session.status,'ended');equal(ended.music_session_v1.items,[]);equal(ended.tool_receipt.changes_applied,true);
  const replacement=await checkpoint(f.entries,2,ended.music_session_v1.session.revision);
  ok(replacement.session.id!==first.session.id);equal(replacement.session.status,'active');
  const replacementState=await f.sessionState();
  const oldEnd=done(await voice(endBody));noPlayback(oldEnd,'old end replay');equal(oldEnd.tool_receipt.changes_applied,false);
  equal(oldEnd.music_session_v1.session.id,replacement.session.id);equal(oldEnd.music_session_v1.session.status,'active');
  equal(await f.sessionState(),replacementState,'An old end cache cannot clear the replacement session.');
  const differentTransport=done(await voice({...endBody,idempotency_key:'voice-session-end-new-transport'}));noPlayback(differentTransport,'same command receipt with new transport');
  equal(differentTransport.music_session_v1.session.id,replacement.session.id);equal(differentTransport.tool_receipt.changes_applied,false);
  equal(await f.sessionState(),replacementState,'Same durable command with new voice transport does not end the replacement session.');
  const oldResume=done(await voice(resumeBody));noPlayback(oldResume,'old resume replay');equal(oldResume.music_session_v1.session.id,replacement.session.id);
  equal(oldResume.music_session_v1.session.resume_available,false);ok(oldResume.answer.includes('no confirmed resume position'));
  await f.control('DELETE FROM music_chat_playlists_v1 WHERE playlist_id=?',[voiceSavedId]);
  const deletedList=done(await voice(voiceSaveBody));noPlayback(deletedList,'deleted saved playlist');
  equal(deletedList.music_session_v1.saved_playlist,undefined);ok(deletedList.answer.includes('no longer available'));
  const removedState=await f.sessionState();
  const deletedOtherTransport=done(await voice({...voiceSaveBody,idempotency_key:'voice-deleted-playlist-new-transport'}));
  equal(deletedOtherTransport.music_session_v1.saved_playlist,undefined);equal(await f.sessionState(),removedState,'Deleted saved playlist is not recreated by original request retry.');

  await f.control("UPDATE tracks SET title='PRIVATE WITHDRAWN TRACK',owner_user_id=2,visibility='private' WHERE id=71");
  const withdrawn=done(await voice(resumeBody));noPlayback(withdrawn,'withdrawn source replay');
  ok(!JSON.stringify(withdrawn).includes('PRIVATE WITHDRAWN TRACK'));ok(!JSON.stringify(withdrawn).includes('History Moonlight'));
  await f.control("UPDATE agent_connection_youtube_consent_v1 SET policy_version='revoked' WHERE owner_user_id=1");
  const revoked=done(await voice(resumeBody));noPlayback(revoked,'revoked YouTube replay');
  ok(!JSON.stringify(revoked).includes('YouTube Song 6'));ok(!JSON.stringify(revoked).includes('vp300000006'));
  await f.control("INSERT INTO user_agent_data_rules(agent_id,resource_type,resource_id,access_mode) VALUES(7,'knowledge','playback-history','deny')");
  ok((await voice(resumeBody)).events.some(event=>event.type==='error'),'Current Agent data policy blocks voice restoration.');
  await f.control("DELETE FROM user_agent_data_rules WHERE agent_id=7 AND resource_id='playback-history'");
  await f.control('UPDATE chat_conversations SET user_id=2 WHERE id=14');
  ok((await voice(resumeBody)).events.some(event=>event.type==='error'),'Current Chat ownership blocks voice restoration.');
  await f.control('UPDATE chat_conversations SET user_id=1 WHERE id=14');
  const final=await f.state();
  equal(final.track_play_sessions.length,plays.native);equal(final.vp3_youtube_playback_v1.length,plays.youtube);equal(final.vp3_youtube_playlist_plays_v1.length,plays.child);
  equal(final.fixture_model_calls.length,0,'Explicit session commands use native services without model/provider inference.');
  equal(final.fixture_archive_attempts.length,0,'Session private contents and commands stay out of Brain archive.');
  console.log('MUSIC_SESSION_RUNTIME_V1=PASS checks='+checks);
}catch(error){console.error(f.logs.slice(-10000));throw error;}
finally{f.close();}
