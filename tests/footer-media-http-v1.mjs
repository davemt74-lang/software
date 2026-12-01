import assert from 'node:assert/strict';
import {startMusicHistoryFixture} from './music-history-fixture-v1.mjs';
const fixture=await startMusicHistoryFixture();let checks=0;
try{
 const source=JSON.parse(fixture.run(`
 $q=db()->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message) VALUES(43,NULL,'assistant','Private video source')");$q->execute();$id=(int)db()->lastInsertId();
 agent_connection_youtube_results_save_v1(db(),11,43,$id,['query'=>'Workshop','expires_at'=>time()+600,'videos'=>[['video_id'=>'abcdefghijk','title'=>'Private workshop','made_for_kids'=>false]]]);
 echo json_encode(['message_id'=>$id,'video_id'=>'abcdefghijk'],JSON_THROW_ON_ERROR);`));
 async function call(status,extra={},headers={}){
  const response=await fetch(fixture.baseURL+'/api/chat-youtube-playback-v1.php',{method:'POST',headers:{...fixture.credentials.headers,'Content-Type':'application/x-www-form-urlencoded',...headers},body:new URLSearchParams({action:'dock_source',csrf_token:fixture.csrf,...source,...extra})});
  const body=await response.text();assert.equal(response.status,status,body+'\n'+fixture.logs);const data=JSON.parse(body);assert.equal(data.ok,status===200);assert.equal(response.headers.get('cache-control'),'private, no-store');checks++;return data;
 }
 const fresh=await call(200);assert.equal(fresh.source.owner_user_id,11);assert.equal(fresh.source.conversation_id,43);assert.equal(fresh.source.video.title,'Private workshop');
 await call(403,{csrf_token:'wrong'});await call(403,{}, {'X-User':'999'});await call(403,{}, {'X-User':'22'});
 await call(404,{url:'https://outside.test'});await call(404,{message_id:'1'});await call(404,{video_id:'00000000000'});
 const before=fixture.readDb('SELECT * FROM vp3_youtube_playback_v1');await call(200);assert.deepEqual(fixture.readDb('SELECT * FROM vp3_youtube_playback_v1'),before);checks++;
 const play='dddddddd-dddd-4ddd-8ddd-dddddddddddd';await call(200,{play_id:play});assert.equal((await call(200,{play_id:play})).source.playback.captureKey,'','unknown historical receipt cannot be recreated by navigation');
 fixture.run('db()->prepare("DELETE FROM chat_messages WHERE id=?")->execute([(int)$argv[2]]);',String(source.message_id));await call(404);
 console.log('FOOTER_MEDIA_HTTP=PASS ('+checks+' native HTTP cases)');
}finally{fixture.close();}
