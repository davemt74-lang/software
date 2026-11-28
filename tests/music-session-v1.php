<?php
declare(strict_types=1);

if(($argv[1]??'')==='--worker'){
    $musicSessionWorker=json_decode((string)file_get_contents($argv[2]),true,32,JSON_THROW_ON_ERROR);
    define('STONEFELLOW_ROOT',$musicSessionWorker['fixture_root']);
}
require_once __DIR__.'/fixtures/music-session-v1.php';

class MusicSessionTestPDO extends PDO
{
    public ?Closure $sessionHook=null;
    public function prepare(string $query,array $options=[]): PDOStatement|false
    {
        $statement=parent::prepare($query,$options);
        if($this->sessionHook!==null)($this->sessionHook)($this,$query);
        return $statement;
    }
}

function music_session_assert_v1(bool $condition,string $label): void
{
    if(!$condition)throw new RuntimeException('FAIL: '.$label);
    $GLOBALS['music_session_assertions_v1']=($GLOBALS['music_session_assertions_v1']??0)+1;
}
function music_session_error_v1(callable $call,int|array $status,string $label): void
{
    try{$call();}catch(RuntimeException $error){
        music_session_assert_v1(in_array((int)$error->getCode(),(array)$status,true),$label.' ('.$error->getCode().': '.$error->getMessage().')');return;
    }
    throw new RuntimeException('FAIL: '.$label.' did not reject');
}
function music_session_count_v1(PDO $pdo,string $table): int{return (int)$pdo->query('SELECT COUNT(*) FROM '.$table)->fetchColumn();}
function music_session_ids_v1(array $payload): array{return array_map(static fn(array $item):array=>[$item['source'],$item['source_id']],$payload['items']);}

/** Independent processes share a real database and start barrier, never a mocked writer. */
function music_session_parallel_v1(array $connection,array $operation,int $workers=3): array
{
    $file=tempnam(sys_get_temp_dir(),'music-session-race-');$gate=$file.'.go';$children=[];
    file_put_contents($file,json_encode($connection+$operation+['gate'=>$gate,'fixture_root'=>STONEFELLOW_ROOT],JSON_THROW_ON_ERROR));chmod($file,0600);
    try{
        for($i=0;$i<$workers;++$i){
            $pipes=[];$process=proc_open([PHP_BINARY,__FILE__,'--worker',$file,(string)$i],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
            if(!is_resource($process))throw new RuntimeException('Could not start session race fixture.');
            fclose($pipes[0]);$children[]=[$process,$pipes];
        }
        $until=microtime(true)+15;
        do{
            $ready=0;for($i=0;$i<$workers;++$i)if(is_file($gate.'.ready.'.$i))++$ready;
            if($ready===$workers)break;usleep(10000);
        }while(microtime(true)<$until);
        if($ready!==$workers)throw new RuntimeException('Session race workers did not reach the barrier.');
        touch($gate);$results=[];
        foreach($children as [$process,$pipes]){
            $out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
            if(proc_close($process)!==0||$err!=='')throw new RuntimeException('Session race failed: '.$err.' '.$out);
            $results[]=json_decode($out,true,32,JSON_THROW_ON_ERROR);
        }
        return $results;
    }finally{@unlink($file);@unlink($gate);for($i=0;$i<$workers;++$i)@unlink($gate.'.ready.'.$i);}
}

function music_session_suite_v1(PDO $pdo,array $connection): int
{
    $GLOBALS['music_session_assertions_v1']=0;
    $seed=music_session_fixture_bindings_v1($pdo);$user=current_user();$entries=$seed['entries'];
    $read=static fn(?string $id=null):array=>vp3_music_session_read_v1($pdo,$user,7,42,$id);
    $checkpoint=static fn(array $list,int $index,?array $receipt,int $revision,?string $request=null):array=>
        vp3_music_session_checkpoint_v1($pdo,$user,7,42,$list,$index,$receipt,$revision,$request??music_session_fixture_request_v1());
    $end=static fn(array $p,?string $request=null):array=>vp3_music_session_end_v1($pdo,$user,7,42,
        $p['session']['id'],$p['session']['revision'],$request??music_session_fixture_request_v1());
    $save=static fn(array $p,string $title,?string $request=null):array=>vp3_music_session_save_playlist_v1($pdo,$user,7,42,
        $p['session']['id'],$p['session']['revision'],$title,$request??music_session_fixture_request_v1());
    $digest=static fn(array $except=[]):string=>music_preferences_fixture_digest_v1($pdo,$except);

    music_session_assert_v1(!vp3_music_session_ready_v1($pdo),'uninstalled session schema is not ready');
    $before=$digest();music_session_error_v1(fn()=>$read(),503,'missing schema requires explicit upgrade');
    music_session_assert_v1($digest()===$before,'missing-schema read installs nothing and writes no source data');
    vp3_music_session_schema_v1($pdo);$installed=$digest();vp3_music_session_schema_v1($pdo);
    music_session_assert_v1(vp3_music_session_ready_v1($pdo)&&$digest()===$installed,'additive explicit installation is repeatable');
    $empty=$read();music_session_assert_v1($empty['session']['status']==='empty'&&$empty['session']['id']===null
        &&$empty['session']['revision']===0&&$empty['items']===[],'new owner/Agent has an honest empty session');
    $before=$digest();$read();music_session_assert_v1($digest()===$before,'reading an empty session is mutation-free');

    $native=['kind'=>'n','id'=>(string)$seed['history']['native']];
    $youtube=['kind'=>'y','id'=>$seed['history']['ordinary']];
    $child=['kind'=>'p','id'=>$seed['history']['playlist']];
    $originalSources=$digest(['music_sessions_v1','music_session_requests_v1']);
    $key=music_session_fixture_request_v1();$first=$checkpoint($entries,0,$native,0,$key);$p=$first['session'];
    $id=$p['session']['id'];$firstRevision=$p['session']['revision'];
    music_session_assert_v1($p['protocol']==='vp3_music_chat_v1'&&$p['intent']==='session'&&!empty($p['bound']),'session uses the existing bound Music renderer contract');
    music_session_assert_v1(is_string($id)&&preg_match('/\A[a-f0-9]{32}\z/D',$id)===1&&$firstRevision===1,'first checkpoint receives one stable lifecycle and revision');
    music_session_assert_v1($p['session']['status']==='active'&&$p['session']['current_index']===0&&!$first['replayed'],'initial exact current entry is acknowledged once');
    music_session_assert_v1(music_session_ids_v1($p)===[['vp3','71'],['youtube','vp300000006'],['vp3','42']],'source identities and order survive checkpoint');
    music_session_assert_v1((float)$p['session']['resume_seconds']===22.0&&$p['session']['resume_available'],'native position comes from the exact accepted receipt');
    music_session_assert_v1(empty($p['autoplay'])&&empty($p['autoplay_index'])&&empty($p['media_playback']),'checkpoint does not carry an automatic playback action');
    music_session_assert_v1($digest(['music_sessions_v1','music_session_requests_v1'])===$originalSources,'checkpoint creates no listening, taste, playlist or provider write');
    $stored=json_encode($pdo->query('SELECT * FROM music_sessions_v1')->fetchAll(PDO::FETCH_ASSOC),JSON_THROW_ON_ERROR);
    foreach(['History Moonlight','YouTube Song 6','Fixture Channel','vp300000006','thumbnail_url','history.mp3','youtube.com'] as $secret){
        music_session_assert_v1(!str_contains($stored,$secret),'durable session omits provider/private metadata '.$secret);
    }
    $before=$digest();$again=$read($id);music_session_assert_v1(music_session_ids_v1($again)===music_session_ids_v1($p)&&$digest()===$before,'ordinary restore reads the exact queue without mutation');
    if($pdo instanceof MusicSessionTestPDO){
        $lookups=0;$revoked=false;$fresh=null;
        $pdo->sessionHook=static function(MusicSessionTestPDO $db,string $query)use(&$lookups,&$revoked):void{
            if(!str_contains($query,'SELECT payload_json,expires_at,message_id AS source_message_id FROM agent_connection_youtube_results_v1')||++$lookups!==2)return;
            $db->sessionHook=null;$revoked=true;
            $db->exec("UPDATE tracks SET visibility='private',owner_user_id=22,title='MIDREAD SESSION PRIVATE' WHERE id=71");
        };
        try{$fresh=$read($id);}
        catch(RuntimeException $error){music_session_assert_v1((int)$error->getCode()===409,'mid-projection source change rejects the stale page');}
        finally{$pdo->sessionHook=null;$pdo->exec("UPDATE tracks SET visibility='public',owner_user_id=11,title='History Moonlight' WHERE id=71");}
        music_session_assert_v1($revoked&&$lookups===2,'revocation occurs during the later entry of the second projection');
        if($fresh!==null)music_session_assert_v1(!$fresh['items'][0]['available']&&!str_contains(json_encode($fresh),'History Moonlight'),
            'later entry revocation cannot leak an earlier native title from the final projection');
    }
    $sibling=vp3_music_session_read_v1($pdo,$user,7,43,$id);
    music_session_assert_v1($sibling['session']['id']===$id&&music_session_ids_v1($sibling)===music_session_ids_v1($p),'same private owner/Agent may reopen from another authorized Chat');
    $retry=$checkpoint($entries,0,$native,0,$key);
    music_session_assert_v1($retry['replayed']&&$retry['session']['session']['revision']===$firstRevision,'lost checkpoint response does not write twice');
    music_session_error_v1(fn()=>$checkpoint(array_reverse($entries),0,$native,0,$key),409,'request key cannot be rebound to another queue');
    music_session_error_v1(fn()=>$checkpoint($entries,1,null,0),409,'independent stale revision cannot replace current state');

    $next=$checkpoint($entries,1,null,$firstRevision)['session'];
    music_session_assert_v1($next['session']['current_index']===1&&$next['session']['resume_seconds']===null&&!$next['session']['resume_available'],'changing current item cannot inherit the previous position');
    $oldRetry=$checkpoint($entries,0,$native,0,$key);
    music_session_assert_v1($oldRetry['replayed']&&$oldRetry['session']['session']['current_index']===1,'old successful retry returns newer current state');
    $p=$checkpoint($entries,1,$youtube,$next['session']['revision'])['session'];
    music_session_assert_v1((float)$p['session']['resume_seconds']===12.0&&$p['session']['resume_available'],'ordinary YouTube canonical playhead supplies confirmed position');
    $pdo->prepare('UPDATE vp3_youtube_playhead_v1 SET position_ms=5000,position_seq=2,position_at=? WHERE owner_user_id=11 AND play_id=?')->execute([time(),$seed['history']['ordinary']]);
    $p=$checkpoint($entries,1,$youtube,$p['session']['revision'])['session'];
    music_session_assert_v1((float)$p['session']['resume_seconds']===5.0,'a newer confirmed backward seek is preserved, not maximized');
    $p=$checkpoint($entries,1,$child,$p['session']['revision'])['session'];
    music_session_assert_v1((float)$p['session']['resume_seconds']===15.0,'saved YouTube playlist receipt preserves its own position');
    foreach([
        [0,$youtube],[1,$native],[0,['kind'=>'n','id'=>(string)$seed['history']['foreign']]],
        [0,['kind'=>'n','id'=>'999999999']],
    ] as [$index,$receipt])music_session_error_v1(fn()=>$checkpoint($entries,$index,$receipt,$p['session']['revision']),[404,409],'foreign, missing or mismatched receipt cannot establish progress');
    $p=$checkpoint($entries,0,$native,$p['session']['revision'])['session'];
    $pdo->prepare('UPDATE music_listening_sessions_v1 SET natural_ended=1,state=? WHERE session_id=?')->execute(['ended',$seed['history']['native']]);
    $p=$checkpoint($entries,0,$native,$p['session']['revision'])['session'];
    music_session_assert_v1($p['session']['resume_seconds']===null&&!$p['session']['resume_available']&&count($p['items'])===3,'natural completion retains queue but cannot manufacture resumable progress');
    $pdo->prepare('UPDATE music_listening_sessions_v1 SET natural_ended=0,state=? WHERE session_id=?')->execute(['paused',$seed['history']['native']]);
    $p=$checkpoint($entries,0,$native,$p['session']['revision'])['session'];
    $plays=music_session_count_v1($pdo,'track_play_sessions');
    $resolved=vp3_music_session_resolve_v1($pdo,$user,7,42,$id,$p['session']['revision'],0,true);
    music_session_assert_v1((int)($resolved['media_playback']['track_id']??0)===71,'explicit native Resume uses the canonical selected player action');
    music_session_assert_v1(music_session_count_v1($pdo,'track_play_sessions')===$plays,'resolving Resume is not itself a listen');
    music_session_error_v1(fn()=>vp3_music_session_resolve_v1($pdo,$user,7,42,$id,1,0,true),409,'stale Resume action cannot silently select a changed session');

    foreach(['is_active','account_allowed','chat_allowed'] as $column){
        $pdo->exec('UPDATE users SET '.$column.'=0 WHERE id=11');
        music_session_error_v1(fn()=>$read(),403,'live account '.$column.' checked on read');
        music_session_error_v1(fn()=>$end($p),403,'live account '.$column.' checked on write');
        $pdo->exec('UPDATE users SET '.$column.'=1 WHERE id=11');
    }
    foreach([[8,42],[7,52],[7,0]] as [$agent,$cid])music_session_error_v1(fn()=>vp3_music_session_read_v1($pdo,$user,$agent,$cid,$id),403,'exact current private Chat authority');
    music_session_error_v1(fn()=>vp3_music_session_read_v1($pdo,$user,8,44,$id),[403,404,410],'another private Agent cannot adopt this session');
    $GLOBALS['music_chat_fixture_user_id']=22;music_session_error_v1(fn()=>$read(),403,'changed authenticated owner cannot use captured account array');$GLOBALS['music_chat_fixture_user_id']=11;
    $GLOBALS['VP3_PARTICIPANT_RESOURCE_SCOPE_V1']=['participant'=>1];music_session_error_v1(fn()=>$read(),403,'participant context cannot read private session');unset($GLOBALS['VP3_PARTICIPANT_RESOURCE_SCOPE_V1']);
    $pdo->exec("INSERT INTO user_agent_data_rules VALUES(7,'knowledge','playback-history','deny')");
    music_session_error_v1(fn()=>$read(),403,'current source policy fences saved session');$pdo->exec('DELETE FROM user_agent_data_rules WHERE agent_id=7');
    $pdo->exec('UPDATE user_agents SET is_active=0 WHERE id=7');music_session_error_v1(fn()=>$read(),403,'inactive Agent cannot read a session');$pdo->exec('UPDATE user_agents SET is_active=1 WHERE id=7');

    // Save frozen playlist entries before changing the original list through its real writer.
    $savedEntries=array_map(static fn(string $name):array=>$seed['selections'][$name],['saved_native','saved_youtube','saved_other']);
    $p=$checkpoint($savedEntries,0,null,$p['session']['revision'])['session'];$frozen=music_session_ids_v1($p);
    $original=$seed['saved'];$order=array_reverse(array_column($original['items'],'item_id'));
    vp3_music_chat_playlist_update_v1($pdo,$user,7,42,$original['playlist']['id'],$original['playlist']['revision'],'Changed source playlist',$order);
    music_session_assert_v1(music_session_ids_v1($read())===$frozen,'later original playlist edits cannot reorder the saved session');

    $pdo->exec("UPDATE tracks SET visibility='private',owner_user_id=22,title='REVOKED SESSION SECRET' WHERE id=71");
    $hidden=$read();
    music_session_assert_v1(!$hidden['items'][0]['available']&&!str_contains(json_encode($hidden),'REVOKED SESSION SECRET')&&!str_contains(json_encode($hidden),'History Moonlight'),'revoked source loses both stale and current private display data');
    music_session_error_v1(fn()=>vp3_music_session_resolve_v1($pdo,$user,7,42,$id,$hidden['session']['revision'],0,false),[403,404,409,410],'unavailable source cannot be resolved for playback');
    music_session_error_v1(fn()=>$save($hidden,'Unavailable selection'),[403,409],'unavailable source cannot be copied into a new playlist');
    $removed=vp3_music_session_remove_v1($pdo,$user,7,42,$id,$hidden['session']['revision'],0,music_session_fixture_request_v1());$p=$removed['session'];
    music_session_assert_v1(count($p['items'])===2&&$p['items'][0]['source']==='youtube'&&$p['session']['current_index']===0,'owner can remove unavailable item and current index remains valid');
    $pdo->exec("UPDATE tracks SET visibility='public',owner_user_id=11,title='History Moonlight' WHERE id=71");
    $accepted=(int)$pdo->query('SELECT accepted_at FROM agent_connection_youtube_consent_v1 WHERE owner_user_id=11')->fetchColumn();
    $pdo->exec("UPDATE agent_connection_youtube_consent_v1 SET policy_version='revoked' WHERE owner_user_id=11");
    $redacted=$read();music_session_assert_v1(!$redacted['items'][0]['available']&&!str_contains(json_encode($redacted),'YouTube Song 6')&&!str_contains(json_encode($redacted),'vp300000006'),'revoked YouTube consent redacts provider metadata and identity');
    $pdo->prepare('UPDATE agent_connection_youtube_consent_v1 SET policy_version=?,accepted_at=? WHERE owner_user_id=11')->execute([VP3_YOUTUBE_CONSENT_POLICY_V1,time()]);
    music_session_assert_v1(!$read()['items'][0]['available'],'renewed consent does not revive an old session source grant');
    $pdo->prepare('UPDATE agent_connection_youtube_consent_v1 SET accepted_at=? WHERE owner_user_id=11')->execute([$accepted]);

    $p=$checkpoint([$entries[0],$entries[1],$entries[0],$entries[2]],2,$native,$p['session']['revision'])['session'];
    music_session_assert_v1(count($p['items'])===4&&music_session_ids_v1($p)[0]===music_session_ids_v1($p)[2],'intentional repeated entries remain separate ordered entries');
    music_session_assert_v1(count(array_unique(array_column($p['items'],'item_id')))===4,'repeated sources have distinct queue entry identities');
    $playlistCount=music_session_count_v1($pdo,'music_chat_playlists_v1');$saveKey=music_session_fixture_request_v1();
    $saved=$save($p,'Evening session',$saveKey);$playlist=$saved['playlist'];
    music_session_assert_v1(music_session_count_v1($pdo,'music_chat_playlists_v1')===$playlistCount+1,'save session creates exactly one canonical private playlist');
    $playlistId=$playlist['playlist']['id']??$playlist['id'];
    $list=vp3_music_chat_playlist_get_v1($pdo,$user,7,42,$playlistId);
    music_session_assert_v1(music_session_ids_v1($list)===music_session_ids_v1($p),'saved playlist preserves exact mixed order and repetitions');
    music_session_assert_v1($list['playlist']['visibility']==='private','saved session playlist remains owner-private');
    vp3_music_chat_playlist_update_v1($pdo,$user,7,42,$playlistId,$list['playlist']['revision'],'Renamed evening');
    $saveRetry=$save($p,'Evening session',$saveKey);$retryPlaylist=$saveRetry['playlist'];
    music_session_assert_v1($saveRetry['replayed']&&($retryPlaylist['playlist']['id']??$retryPlaylist['id'])===$playlistId&&music_session_count_v1($pdo,'music_chat_playlists_v1')===$playlistCount+1,'lost save response after rename returns the same current playlist');
    music_session_error_v1(fn()=>$save($p,'Different title',$saveKey),409,'frozen save request cannot create a different list');
    $maxEntries=[];for($i=0;$i<100;++$i)$maxEntries[]=$entries[$i%2];$p=$checkpoint($maxEntries,99,null,$read()['session']['revision'])['session'];
    music_session_assert_v1(count($p['items'])===100&&$p['session']['current_index']===99,'full supported 100-entry queue remains exact');
    $maxSaved=$save($p,'One hundred entries');$maxList=$maxSaved['playlist'];
    $maxList=vp3_music_chat_playlist_get_v1($pdo,$user,7,42,$maxList['playlist']['id']??$maxList['id']);
    music_session_assert_v1(count($maxList['items'])===100,'canonical playlist writer supports the complete session capacity');
    music_session_assert_v1(music_session_ids_v1($maxList)===music_session_ids_v1($p),'100-entry playlist preserves mixed sources and repeated YouTube entries');
    $last=vp3_music_chat_resolve_v1($pdo,$user,7,42,['playlist_id'=>$maxList['playlist']['id'],'revision'=>$maxList['playlist']['revision'],'index'=>99]);
    music_session_assert_v1(($last['youtube_results']['videos'][0]['video_id']??null)==='vp300000006','the existing playlist player can resolve the final repeated YouTube entry');

    music_session_assert_v1(VP3_MUSIC_CHAT_LIMIT_V1===25,'ordinary search/result limit is not widened by session playlist capacity');
    foreach([[[],0,null],[array_fill(0,101,$entries[0]),0,null],[$entries,-1,null],[$entries,3,null],
        [[['kind'=>'raw','source'=>'vp3','source_id'=>'71']],0,null],[[array_merge($entries[0],['title'=>'forged'])],0,null],
        [$entries,0,['kind'=>'failed','id'=>'1']]] as [$badEntries,$index,$receipt]){
        music_session_error_v1(fn()=>$checkpoint($badEntries,$index,$receipt,$p['session']['revision']),422,'malformed or unbounded checkpoint rejected');
    }

    // A real SQL failure must roll back the state change and request claim together.
    $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';$before=$digest();
    $pdo->exec($mysql?"CREATE TRIGGER session_fail_request BEFORE INSERT ON music_session_requests_v1 FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture rollback'"
        :"CREATE TRIGGER session_fail_request BEFORE INSERT ON music_session_requests_v1 BEGIN SELECT RAISE(ABORT,'fixture rollback'); END");
    $failed=false;try{$checkpoint($entries,0,null,$p['session']['revision']);}catch(Throwable){$failed=true;}
    $pdo->exec('DROP TRIGGER session_fail_request');
    music_session_assert_v1($failed&&$digest()===$before,'failed request receipt rolls back session writes atomically');

    $raceKey=music_session_fixture_request_v1();$priorRevision=$read()['session']['revision'];
    $races=music_session_parallel_v1($connection,['operation'=>'checkpoint','entries'=>$entries,'current_index'=>0,'receipt'=>null,
        'expected_revision'=>$priorRevision,'request_id'=>$raceKey]);
    music_session_assert_v1(count(array_filter($races,static fn(array $r):bool=>$r['ok']))===3,'identical concurrent checkpoint requests all recover one outcome');
    music_session_assert_v1(count(array_filter($races,static fn(array $r):bool=>!$r['replayed']))===1&&$read()['session']['revision']===$priorRevision+1,'one concurrent checkpoint owns the single revision change');
    $p=$read();$competing=music_session_parallel_v1($connection,['operation'=>'checkpoint','entries'=>$entries,'current_index'=>1,'receipt'=>null,
        'expected_revision'=>$p['session']['revision'],'request_id'=>music_session_fixture_request_v1(),'different_requests'=>true]);
    music_session_assert_v1(count(array_filter($competing,static fn(array $r):bool=>$r['ok']))===1,'different requests at one revision have exactly one winner');
    music_session_assert_v1(count(array_filter($competing,static fn(array $r):bool=>!$r['ok']&&$r['status']===409))===2,'competing checkpoint losers report a revision conflict');

    $p=$read();$beforeConcurrentSave=music_session_count_v1($pdo,'music_chat_playlists_v1');
    $concurrentSave=music_session_parallel_v1($connection,['operation'=>'save_playlist','session_id'=>$p['session']['id'],
        'expected_revision'=>$p['session']['revision'],'title'=>'Concurrent private session','request_id'=>music_session_fixture_request_v1()]);
    music_session_assert_v1(count(array_filter($concurrentSave,static fn(array $r):bool=>$r['ok']))===3,'concurrent identical playlist saves all recover one outcome');
    music_session_assert_v1(music_session_count_v1($pdo,'music_chat_playlists_v1')===$beforeConcurrentSave+1
        &&count(array_filter($concurrentSave,static fn(array $r):bool=>!$r['replayed']))===1,'concurrent session save writes exactly one canonical playlist');
    $deleteKey=music_session_fixture_request_v1();$deleteSave=$save($p,'Deleted session playlist',$deleteKey);$deletedList=$deleteSave['playlist']['playlist'];
    vp3_music_chat_playlist_remove_v1($pdo,$user,7,42,$deletedList['id'],$deletedList['revision']);
    $beforeDeletedRetry=music_session_count_v1($pdo,'music_chat_playlists_v1');$deletedRetry=$save($p,'Deleted session playlist',$deleteKey);
    music_session_assert_v1($deletedRetry['replayed']&&$deletedRetry['playlist']===null&&!empty($deletedRetry['playlist_unavailable'])
        &&music_session_count_v1($pdo,'music_chat_playlists_v1')===$beforeDeletedRetry,'retry of a deleted saved playlist never recreates it');
    $competingEnd=music_session_parallel_v1($connection,['operation'=>'end_checkpoint','session_id'=>$p['session']['id'],
        'entries'=>$entries,'current_index'=>0,'receipt'=>null,'expected_revision'=>$p['session']['revision'],
        'request_id'=>music_session_fixture_request_v1(),'different_requests'=>true]);
    music_session_assert_v1(count(array_filter($competingEnd,static fn(array $r):bool=>$r['ok']))===1
        &&count(array_filter($competingEnd,static fn(array $r):bool=>!$r['ok']&&$r['status']===409))===2,'End and checkpoint cannot both win the same revision');
    $p=$read();if($p['session']['status']==='ended')$p=$checkpoint($entries,0,null,$p['session']['revision'])['session'];
    $endKey=music_session_fixture_request_v1();$endRaces=music_session_parallel_v1($connection,['operation'=>'end','session_id'=>$p['session']['id'],
        'expected_revision'=>$p['session']['revision'],'request_id'=>$endKey]);
    music_session_assert_v1(count(array_filter($endRaces,static fn(array $r):bool=>$r['ok']))===3
        &&count(array_filter($endRaces,static fn(array $r):bool=>!$r['replayed']))===1,'concurrent identical End is acknowledged once');
    $ended=$read();

    music_session_assert_v1($ended['session']['status']==='ended'&&$ended['items']===[]&&!$ended['session']['resume_available'],'End discards queue/progress while retaining a lifecycle tombstone');
    music_session_assert_v1($ended['session']['revision']>$p['session']['revision'],'End advances the shared revision');
    $endRetry=$end($p,$endKey);music_session_assert_v1($endRetry['replayed']&&$endRetry['session']['session']['status']==='ended','lost End response is idempotent');
    music_session_error_v1(fn()=>$checkpoint($entries,0,null,$p['session']['revision']),409,'delayed pre-End checkpoint cannot resurrect a session');
    $prior=$checkpoint($entries,0,$native,0,$key);
    music_session_assert_v1($prior['replayed']&&$prior['session']['session']['status']==='ended','old successful checkpoint replay returns current ended state');
    $new=$checkpoint($entries,0,null,$ended['session']['revision'])['session'];
    music_session_assert_v1($new['session']['id']!==$id&&$new['session']['revision']>$ended['session']['revision'],'intentional new session gets a new lifecycle with monotonic revision');
    music_session_assert_v1(music_session_count_v1($pdo,'track_play_sessions')===$plays,'all session management remained separate from listening');
    music_session_assert_v1(vp3_music_chat_playlist_get_v1($pdo,$user,7,42,$playlistId)['playlist']['title']==='Renamed evening','ending a session does not delete or rewrite saved playlists');

    return (int)$GLOBALS['music_session_assertions_v1'];
}

if(realpath((string)($_SERVER['SCRIPT_FILENAME']??''))===__FILE__){
    if(isset($musicSessionWorker)){
        $config=$musicSessionWorker;$pdo=new PDO($config['dsn'],$config['user']??null,$config['password']??null);music_chat_fixture_bootstrap_v1($pdo);
        touch($config['gate'].'.ready.'.$argv[3]);$until=microtime(true)+15;
        while(!is_file($config['gate'])&&microtime(true)<$until)usleep(10000);
        try{
            $request=!empty($config['different_requests'])?music_session_fixture_request_v1():$config['request_id'];
            $operation=$config['operation'];if($operation==='end_checkpoint')$operation=(int)$argv[3]===0?'end':'checkpoint';
            $result=match($operation){
                'end'=>vp3_music_session_end_v1($pdo,current_user(),7,42,$config['session_id'],$config['expected_revision'],$request),
                'save_playlist'=>vp3_music_session_save_playlist_v1($pdo,current_user(),7,42,$config['session_id'],$config['expected_revision'],$config['title'],$request),
                default=>vp3_music_session_checkpoint_v1($pdo,current_user(),7,42,$config['entries'],
                    $config['current_index'],$config['receipt'],$config['expected_revision'],$request),
            };
            $out=['ok'=>true]+$result;
        }catch(RuntimeException $error){$out=['ok'=>false,'status'=>(int)$error->getCode(),'error'=>$error->getMessage()];}
        echo json_encode($out,JSON_THROW_ON_ERROR);exit;
    }
    $file=tempnam(sys_get_temp_dir(),'music-session-sqlite-');$connection=['dsn'=>'sqlite:'.$file];
    try{$count=music_session_suite_v1(new MusicSessionTestPDO($connection['dsn']),$connection);echo "Music sessions SQLite (real SQL and independent request races): {$count} checks passed.\n";}
    finally{@unlink($file);}
}
