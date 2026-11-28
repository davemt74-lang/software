import assert from 'node:assert/strict';
import {copyFileSync,writeFileSync} from 'node:fs';
import {join} from 'node:path';
import {fileURLToPath} from 'node:url';
import {startMusicPreferencesRuntimeFixture} from './music-preferences-runtime-fixture-v1.mjs';

/** Production typed/voice/HTTP controllers with only the inherited auth and provider adapters. */
export async function startMusicSessionRuntimeFixture() {
  const f=await startMusicPreferencesRuntimeFixture();
  try {
    const repository=fileURLToPath(new URL('../',import.meta.url));
    copyFileSync(join(repository,'api/music-session-v1.php'),join(f.root,'api/music-session-v1.php'));
    writeFileSync(join(f.root,'api/_fixture-music-session.php'),`<?php
require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/music-session-v1.php';
header('Content-Type: application/json');
$body=json_decode((string)file_get_contents('php://input'),true);
if(($_SERVER['REQUEST_METHOD']??'')!=='POST'||($body['csrf_token']??null)!=='fixture'){http_response_code(403);echo '{"ok":false}';exit;}
if(($body['action']??null)==='install'){
    vp3_music_session_schema_v1(db());
    $key='runtime-session-fixture';
    $items=[['source'=>'vp3','source_id'=>'71'],music_chat_fixture_video_v1(6),['source'=>'vp3','source_id'=>'41']];
    $result=vp3_music_chat_result_store_v1(db(),current_user(),7,14,$key,hash('sha256',$key),$items,
        ['intent'=>'show','source'=>'both','requested_count'=>3]);
    $message=music_chat_fixture_message_v1(db(),14);
    $result=vp3_music_chat_result_bind_v1(db(),current_user(),7,14,$result['result_id'],$message);
    db()->prepare('UPDATE chat_messages SET context_json=? WHERE id=?')->execute([
        json_encode(['music_chat_v1'=>vp3_music_chat_result_reference_v1($result),'skip_brain_archive'=>true],JSON_THROW_ON_ERROR),$message,
    ]);
    $entries=[];for($index=0;$index<3;++$index)$entries[]=['kind'=>'result','result_id'=>$result['result_id'],'revision'=>$result['revision'],'index'=>$index];
    echo json_encode(['ok'=>true,'entries'=>$entries,'result'=>$result],JSON_THROW_ON_ERROR);exit;
}
$state=[];foreach(['music_sessions_v1','music_session_requests_v1','music_chat_playlists_v1'] as $table)$state[$table]=db()->query('SELECT * FROM '.$table)->fetchAll(PDO::FETCH_ASSOC);
echo json_encode(['ok'=>true,'state'=>$state],JSON_THROW_ON_ERROR);
`);
    const install=await f.json('/api/_fixture-music-session.php',{action:'install',csrf_token:'fixture'});
    assert.equal(install.response.status,200,install.raw);assert.equal(install.data.ok,true);
    return {...f,entries:install.data.entries,sourceResult:install.data.result,
      sessionRequest:(action,extra={},headers={})=>f.json('/api/music-session-v1.php',
        {action,agent_id:7,conversation_id:14,csrf_token:'fixture',...extra},headers),
      sessionState:async()=>(await f.json('/api/_fixture-music-session.php',{action:'state',csrf_token:'fixture'})).data.state,
      get logs(){return f.logs;},get cookie(){return f.cookie;}};
  } catch(error) {f.close();throw error;}
}
