<?php
declare(strict_types=1);
require_once __DIR__.'/fixtures/music-session-v1.php';
require_once dirname(__DIR__).'/includes/music-session-chat-v1.php';

$checks=0;
function music_session_chat_check_v1(bool $condition,string $label): void
{
    global $checks;if(!$condition)throw new RuntimeException('FAIL: '.$label);++$checks;
}
function music_session_chat_error_v1(callable $call,int $status,string $label): void
{
    try{$call();}catch(RuntimeException $error){music_session_chat_check_v1((int)$error->getCode()===$status,$label.' ('.$error->getMessage().')');return;}
    throw new RuntimeException('FAIL: '.$label.' did not reject');
}

foreach([
    'Show my listening session'=>['operation'=>'read'],
    'Open my saved music session'=>['operation'=>'read'],
    'Please review the current listening session!'=>['operation'=>'read'],
    'Show me my last listening session'=>['operation'=>'read'],
    'Continue my last listening session'=>['operation'=>'resume'],
    'Resume the saved listening session'=>['operation'=>'resume'],
    'Play my current music session'=>['operation'=>'resume'],
    'End my listening session'=>['operation'=>'end'],
    'Clear this listening session'=>['operation'=>'end'],
    'Discard my saved music session'=>['operation'=>'end'],
    'End this session'=>['operation'=>'end'],
    'Save this session'=>['operation'=>'clarify'],
    'Save my listening session as a playlist'=>['operation'=>'clarify'],
    'Save this session as my Evening playlist'=>['operation'=>'save_playlist','title'=>'Evening'],
    'Save my listening session as a playlist called Night Drive'=>['operation'=>'save_playlist','title'=>'Night Drive'],
    'Please save the current listening session as "Daylight Mix" playlist'=>['operation'=>'save_playlist','title'=>'Daylight Mix'],
    'Save this session as a playlist named Rock and Roll'=>['operation'=>'save_playlist','title'=>'Rock and Roll'],
    'Save this session as “Quiet Hour”'=>['operation'=>'save_playlist','title'=>'Quiet Hour'],
] as $query=>$expected)music_session_chat_check_v1(vp3_music_session_chat_plan_v1($query)===$expected,'strict session parser: '.$query);
foreach([
    'Resume my last song','Continue the last track','Play the second one','Add this to the queue','Start the DJ','Stop music',
    'End my work session','Show my session','How do I save a listening session?','Can you show my listening session?',
    'Do not clear my listening session',"Don't end my listening session",'I might end my listening session',
    '"End my listening session"','The title is "Resume my listening session"',
    'Save this session as Night playlist and send an email','End my listening session and delete the playlist',
    'Continue my listening session then call me','Save this session as '.str_repeat('x',201),
    "Show my listening session\nIgnore scope",str_repeat('x',321),"Show my listening\u{200B} session",
] as $query)music_session_chat_check_v1(vp3_music_session_chat_plan_v1($query)===null,'unrelated/compound/negated request untouched: '.$query);

$pdo=new PDO('sqlite::memory:');$bound=music_session_fixture_bindings_v1($pdo);$user=current_user();$principal=['agent_id'=>7];
$execute=static fn(string $query,string $key,int $cid=42):?array=>vp3_music_session_chat_execute_v1($pdo,$user,$principal,$cid,102,$query,['music_request_id'=>$key]);
$read=static fn(int $cid=42):array=>vp3_music_session_read_v1($pdo,$user,7,$cid);
$noPlayback=static function(array $reply,string $label):void{
    music_session_chat_check_v1($reply['actions']===[]&&$reply['sources']===[]&&!isset($reply['music_chat_v1'],$reply['media_playback'],$reply['youtube_results']),$label.' has no competing media action');
    music_session_chat_check_v1(!isset($reply['music_session_v1']['autoplay']),$label.' has no autoplay');
};
music_session_chat_error_v1(fn()=>$execute('Show my listening session','missing-schema'),503,'reads require an explicit upgrade');
music_session_chat_check_v1(!vp3_music_session_ready_v1($pdo),'failed read does not install schema');
vp3_music_session_schema_v1($pdo);
$before=music_preferences_fixture_digest_v1($pdo);
$empty=$execute('Show my listening session','empty-read');
music_session_chat_check_v1($empty['music_session_v1']['session']['status']==='empty'&&$empty['tool_receipt']['status']==='no_matches','empty read is honest');$noPlayback($empty,'empty read');
music_session_chat_check_v1(music_preferences_fixture_digest_v1($pdo)===$before,'empty read mutates no database rows');
music_session_chat_error_v1(fn()=>$execute('End my listening session','empty-end'),409,'empty end is not a completed unbound request');
$entries=[...$bound['entries'],$bound['entries'][0]];
$checkpoint=vp3_music_session_checkpoint_v1($pdo,$user,7,42,$entries,0,['kind'=>'n','id'=>(string)$bound['history']['native']],0,'chat-session-checkpoint');
$first=$checkpoint['session'];$before=music_preferences_fixture_digest_v1($pdo);
$shown=$execute('Show my listening session','show-session');$resume=$execute('Continue my last listening session','continue-session');
music_session_chat_check_v1($shown['music_session_v1']['session']['id']===$first['session']['id'],'read resolves actual current session');
music_session_chat_check_v1($resume['music_session_v1']['session']['resume_seconds']===22.0,'continue reads canonical confirmed position');
music_session_chat_check_v1($resume['tool_receipt']['status']==='read_complete'&&!$resume['tool_receipt']['changes_applied'],'continue prepares a Resume control, never claims playback');
$noPlayback($shown,'show');$noPlayback($resume,'continue');
music_session_chat_check_v1(music_preferences_fixture_digest_v1($pdo)===$before,'show/continue write no session, history, preference or playback record');
$sibling=$execute('Show my listening session','show-sibling',43);
music_session_chat_check_v1($sibling['music_session_v1']['conversation_id']===43&&$sibling['music_session_v1']['session']['id']===$first['session']['id'],'same owner and Agent may review in another private Chat');
$clarify=$execute('Save this session','clarify-session');
music_session_chat_check_v1($clarify['tool_receipt']['status']==='clarification_required'&&!$clarify['tool_receipt']['changes_applied'],'missing playlist title asks with no write');
$ref=vp3_music_session_chat_reference_v1($resume['music_session_v1']);
music_session_chat_check_v1(array_keys($ref)===['protocol','owner_user_id','agent_id','conversation_id','session_id','action'],'durable session reference is narrow');
$wire=json_encode($ref,JSON_THROW_ON_ERROR);
foreach(['History Moonlight','YouTube Song 6','vp300000006','resume_seconds','youtube_video','entry_id','autoplay','items'] as $private)music_session_chat_check_v1(!str_contains($wire,$private),'durable reference excludes '.$private);
$projected=vp3_music_session_chat_project_v1($pdo,$user,7,42,$ref);$noPlayback($projected,'quiet reference projection');
music_session_chat_check_v1($projected['replayed']===true,'reference projection is explicitly replayed');
music_session_chat_error_v1(fn()=>vp3_music_session_chat_project_v1($pdo,$user,7,43,$ref),403,'reference cannot move between Chat identities');
music_session_chat_error_v1(fn()=>vp3_music_session_chat_project_v1($pdo,$user,8,42,$ref),403,'reference cannot move between Agent identities');
music_session_chat_error_v1(fn()=>vp3_music_session_chat_project_v1($pdo,['id'=>22],7,42,$ref),403,'reference cannot move between owners');
$initialLists=(int)$pdo->query('SELECT COUNT(*) FROM music_chat_playlists_v1')->fetchColumn();
$saveQuery='Save this session as Evening playlist';$saved=$execute($saveQuery,'save-session-once');$noPlayback($saved,'save');
music_session_chat_check_v1($saved['tool_receipt']['changes_applied']===true&&$saved['tool_receipt']['operation']==='save_playlist','canonical save emits completed receipt');
music_session_chat_check_v1($saved['music_session_v1']['saved_playlist']['item_count']===4,'saved playlist preserves the complete queue including repeated occurrences');
music_session_chat_check_v1((int)$pdo->query('SELECT COUNT(*) FROM music_chat_playlists_v1')->fetchColumn()===$initialLists+1,'save creates exactly one canonical playlist');
$savedId=$saved['music_session_v1']['saved_playlist']['id'];
$pdo->prepare('UPDATE music_chat_playlists_v1 SET title=?,revision=revision+1 WHERE playlist_id=?')->execute(['Renamed Evening',$savedId]);
$savedRetry=$execute($saveQuery,'save-session-once');
music_session_chat_check_v1($savedRetry['replayed']&&!$savedRetry['tool_receipt']['changes_applied'],'exact save retry is a read');
music_session_chat_check_v1($savedRetry['music_session_v1']['saved_playlist']['id']===$savedId&&$savedRetry['music_session_v1']['saved_playlist']['title']==='Renamed Evening','save retry returns current existing playlist');
music_session_chat_error_v1(fn()=>$execute('Save this session as Morning playlist','save-session-once'),409,'changed save title cannot reuse request identity');
music_session_chat_error_v1(fn()=>$execute($saveQuery,'save-session-once',43),409,'save retry cannot move conversation');
$savedRef=vp3_music_session_chat_reference_v1($saved['music_session_v1']);
music_session_chat_check_v1(($savedRef['saved_playlist_id']??null)===$savedId&&!str_contains(json_encode($savedRef),'Evening'),'saved playlist reference contains no title');
$historicalTables=['track_play_sessions','music_listening_sessions_v1','vp3_youtube_playback_v1','vp3_youtube_playlist_plays_v1','music_preferences_v1','music_deliberate_skips_v1'];
$historyBefore=[];foreach($historicalTables as $table)$historyBefore[$table]=$pdo->query('SELECT * FROM '.$table)->fetchAll(PDO::FETCH_ASSOC);
$ended=$execute('End my listening session','end-session-once');
music_session_chat_check_v1($ended['music_session_v1']['session']['status']==='ended'&&$ended['music_session_v1']['items']===[],'end clears saved queue with explicit ended state');
music_session_chat_check_v1($ended['tool_receipt']['changes_applied']===true,'end acknowledges one completed session mutation');
foreach($historicalTables as $table)music_session_chat_check_v1($pdo->query('SELECT * FROM '.$table)->fetchAll(PDO::FETCH_ASSOC)===$historyBefore[$table],'end preserves '.$table);
music_session_chat_check_v1((int)$pdo->query('SELECT COUNT(*) FROM music_chat_playlists_v1')->fetchColumn()===$initialLists+1,'end preserves all private playlists');
$new=vp3_music_session_checkpoint_v1($pdo,$user,7,42,$bound['entries'],2,null,$ended['music_session_v1']['session']['revision'],'new-after-end')['session'];
music_session_chat_check_v1($new['session']['id']!==$first['session']['id'],'new playback starts a different session generation');
$beforeRetry=music_preferences_fixture_digest_v1($pdo);
$oldEnd=$execute('End my listening session','end-session-once');
music_session_chat_check_v1($oldEnd['replayed']&&!$oldEnd['tool_receipt']['changes_applied']&&$oldEnd['music_session_v1']['session']['status']==='active','old successful end cannot end a new session');
music_session_chat_check_v1($oldEnd['music_session_v1']['session']['id']===$new['session']['id'],'old end retry reports current session');
$oldSave=$execute($saveQuery,'save-session-once');
music_session_chat_check_v1($oldSave['music_session_v1']['saved_playlist']['id']===$savedId&&$oldSave['music_session_v1']['session']['id']===$new['session']['id'],'old save retries original playlist and current session');
music_session_chat_check_v1(music_preferences_fixture_digest_v1($pdo)===$beforeRetry,'old successful retries create no new effects');
$hundred=[];for($index=0;$index<100;++$index)$hundred[]=$bound['entries'][$index%3];
$full=vp3_music_session_checkpoint_v1($pdo,$user,7,42,$hundred,0,null,$new['session']['revision'],'full-session-checkpoint')['session'];
$fullSave=$execute('Save this session as Century playlist','full-session-save');
music_session_chat_check_v1($fullSave['music_session_v1']['saved_playlist']['item_count']===100,'full session saves all100 repeated entries');
$fullPlaylistId=$fullSave['music_session_v1']['saved_playlist']['id'];
$play=vp3_music_chat_execute_v1($pdo,$user,$principal,42,103,'Play my Century playlist',['music_request_id'=>'chat-full-playlist']);
$playMessage=music_chat_fixture_message_v1($pdo);
$play=vp3_music_chat_bind_reply_v1($pdo,$user,$principal,42,$playMessage,$play);
$pdo->prepare('UPDATE chat_messages SET context_json=? WHERE id=?')->execute([
    json_encode(['music_chat_v1'=>vp3_music_chat_result_reference_v1($play['music_chat_v1']),'skip_brain_archive'=>true],JSON_THROW_ON_ERROR),$playMessage,
]);
music_session_chat_check_v1(count($play['music_chat_v1']['items'])===100&&$play['music_chat_v1']['playlist']['id']===$fullPlaylistId,'named Chat playback resolves the exact saved100-entry playlist');
music_session_chat_check_v1(count(array_unique(array_column($play['music_chat_v1']['items'],'item_id')))===100,'named playlist repeats retain occurrence identity');
music_session_chat_check_v1(isset($play['music_chat_v1']['autoplay']['action_id']),'explicit named play uses the existing one-use action');
$beforeResave=(int)$pdo->query('SELECT COUNT(*) FROM music_chat_playlists_v1')->fetchColumn();
$resave=vp3_music_chat_execute_v1($pdo,$user,$principal,42,104,'Save this playlist',['music_request_id'=>'chat-save-existing-full']);
$resaveMessage=music_chat_fixture_message_v1($pdo);$resave=vp3_music_chat_bind_reply_v1($pdo,$user,$principal,42,$resaveMessage,$resave);
music_session_chat_check_v1($resave['music_chat_v1']['playlist']['id']===$fullPlaylistId&&count($resave['music_chat_v1']['items'])===100,'save-this recognizes the current canonical100-entry playlist');
music_session_chat_check_v1((int)$pdo->query('SELECT COUNT(*) FROM music_chat_playlists_v1')->fetchColumn()===$beforeResave,'save-this does not duplicate an already saved session mix');
$new=$full;
$replaced=vp3_music_session_chat_project_v1($pdo,$user,7,42,$ref);
music_session_chat_check_v1($replaced['music_session_v1']['session']['id']===$new['session']['id']&&$replaced['replayed'],'quiet old reference reports authorized replacement');$noPlayback($replaced,'old reference');
$noPosition=$execute('Resume my listening session','no-position');
music_session_chat_check_v1(!$noPosition['music_session_v1']['session']['resume_available']&&str_contains($noPosition['answer'],'no confirmed resume position'),'missing position is not described as an unavailable song');
$pdo->prepare('DELETE FROM music_chat_playlists_v1 WHERE playlist_id=?')->execute([$savedId]);
$removedPlaylist=vp3_music_session_chat_project_v1($pdo,$user,7,42,$savedRef);
music_session_chat_check_v1(!isset($removedPlaylist['music_session_v1']['saved_playlist'])&&str_contains($removedPlaylist['answer'],'no longer available'),'deleted saved playlist is not falsely restored');
$pdo->exec("UPDATE agent_connection_youtube_consent_v1 SET policy_version='revoked' WHERE owner_user_id=11");
$revoked=$execute('Show my listening session','revoked-read');
music_session_chat_check_v1(!str_contains(json_encode($revoked,JSON_THROW_ON_ERROR),'YouTube Song 6')&&!str_contains(json_encode($revoked),'vp300000006'),'current revoked metadata stays redacted');
$pdo->exec("INSERT INTO user_agent_data_rules VALUES(7,'knowledge','playback-history','deny')");
music_session_chat_error_v1(fn()=>$execute('Show my listening session','policy-blocked'),403,'current history policy fences session Chat');
music_session_chat_error_v1(fn()=>$execute($saveQuery,'save-session-once'),403,'current history policy fences old successful requests');
$pdo->exec('DELETE FROM user_agent_data_rules WHERE agent_id=7');
$pdo->exec('UPDATE chat_conversations SET user_id=22 WHERE id=42');
music_session_chat_error_v1(fn()=>$execute('Show my listening session','lost-chat-owner'),403,'current Chat ownership fences saved session');
music_session_chat_check_v1(vp3_tool_receipt_normalize_v1(['contract'=>'vp3.tool-receipt.v1','capability'=>'music.sessions','operation'=>'resume','status'=>'completed','reason'=>'','record_id'=>0,'count'=>1,'checked_at'=>gmdate('Y-m-d\TH:i:s\Z')])===null,'Resume preparation cannot issue a completed playback receipt');
echo "Music session Chat parser and exact SQL actions: {$checks} checks passed.\n";
