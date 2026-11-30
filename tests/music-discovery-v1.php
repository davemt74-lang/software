<?php
declare(strict_types=1);

// Existing Chat fixtures supply audience/auth adapters; metadata also requires
// the canonical visibility vocabulary before accepting a public projection.
if(!function_exists('valid_visibility')){function valid_visibility(string $value):bool{return in_array($value,['public','members','fan','artist','manager','producer','supervisor','investor','admin'],true);}}

require_once __DIR__.'/fixtures/music-chat-library-v1.php';
require_once __DIR__.'/fixtures/music-discovery-v1.php';
require_once __DIR__.'/fixtures/music-history-v1.php';
require_once dirname(__DIR__).'/includes/music-session-v1.php';
require_once dirname(__DIR__).'/includes/agent-media-research-followup-v1.php';

class MusicDiscoveryTestPDO extends PDO
{
    public function prepare(string $query,array $options=[]): PDOStatement|false
    {
        if(($observer=$GLOBALS['musicDiscoveryReadObserver']??null) instanceof Closure)$observer($this,$query);
        return parent::prepare($query,$options);
    }
}

function music_discovery_check_v1(bool $ok,string $label): void
{if(!$ok)throw new RuntimeException('FAIL '.$label);$GLOBALS['musicDiscoveryChecks']=($GLOBALS['musicDiscoveryChecks']??0)+1;echo 'PASS '.$label.PHP_EOL;}

function music_discovery_error_v1(callable $call,int|array $expected,string $label): void
{
    try{$call();}catch(RuntimeException $error){music_discovery_check_v1(in_array((int)$error->getCode(),(array)$expected,true),$label.' ('.$error->getCode().': '.$error->getMessage().')');return;}
    throw new RuntimeException('FAIL '.$label.' was accepted.');
}

function music_discovery_digest_v1(PDO $pdo): string
{
    $tables=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?$pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN)
        :$pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
    $all=[];foreach($tables as $table){if(!preg_match('/\A[a-zA-Z0-9_]+\z/D',$table))throw new RuntimeException('Invalid fixture table.');
        $rows=array_map(static fn(array $row):string=>json_encode($row,JSON_THROW_ON_ERROR),$pdo->query('SELECT * FROM '.$table)->fetchAll(PDO::FETCH_ASSOC));sort($rows,SORT_STRING);$all[$table]=$rows;}
    ksort($all,SORT_STRING);return hash('sha256',json_encode($all,JSON_THROW_ON_ERROR));
}

function music_discovery_suite_v1(PDO $pdo): int
{
    $GLOBALS['musicDiscoveryChecks']=0;music_chat_fixture_bootstrap_v1($pdo);music_chat_fixture_schema_v1($pdo);music_chat_fixture_seed_v1($pdo);
    $GLOBALS['config']['site']=['base_url'=>'https://vp3.example.test','base_path'=>''];$user=current_user();
    music_discovery_check_v1(!vp3_music_discovery_profile_ready_v1($pdo),'missing canonical profile schema is reported without installation');
    $seed=music_discovery_fixture_v1($pdo);$user=current_user();$selection=$seed['selections']['native'];
    $action=static fn(string $kind,array $input=[]):array=>vp3_music_discovery_action_v1($pdo,$user,7,42,$kind,['selection'=>$selection]+$input);
    $before=music_discovery_digest_v1($pdo);$read=$action('read');
    music_discovery_check_v1($read['protocol']==='vp3_music_discovery_v1'&&$read['owner_user_id']===11&&$read['agent_id']===7&&$read['conversation_id']===42,'response preserves the exact current private Chat scope');
    music_discovery_check_v1($read['artist']['workspace_id']===14&&$read['artist']['artist_user_id']===11&&$read['artist']['name']==='Dawn Ensemble','native result resolves exact catalog and workspace artist identity');
    music_discovery_check_v1($read['artist']['profile_url']===url('/dawn-ensemble')&&$read['origin']['catalog_track_id']===141,'canonical profile and original catalog identity are projected');
    $other=vp3_music_discovery_action_v1($pdo,$user,7,42,'read',['selection'=>$seed['selections']['other']]);
    music_discovery_check_v1($other['artist']['name']===$read['artist']['name']&&$other['artist']['workspace_id']===15&&$other['artist']['artist_user_id']===22&&$other['artist']['profile_url']!==$read['artist']['profile_url'],'identical artist display names never merge canonical identities');
    music_discovery_check_v1(count($read['albums']['items'])===20&&count($read['recordings']['items'])===25&&$read['albums']['has_more']&&$read['recordings']['has_more'],'artist pages expose bounded independent album and recording continuations');
    $album=$action('read',['view'=>'album']);music_discovery_check_v1($album['album']['id']===1&&count($album['recordings']['items'])>1,'album view derives the selected song exact current published album');
    music_discovery_check_v1(array_reduce($album['recordings']['items'],static fn(bool $ok,array $r):bool=>$ok&&($r['album']['id']??null)===1,true),'album page contains only exact members of that canonical album');
    $ordered=$action('read',['view'=>'album','album_id'=>65]);$orderedNext=$action('read',['view'=>'album','album_id'=>65,'tracks_after'=>$ordered['recordings']['next_after']]);
    $orderedIds=array_merge(array_column($ordered['recordings']['items'],'catalog_track_id'),array_column($orderedNext['recordings']['items'],'catalog_track_id'));
    music_discovery_check_v1($orderedIds===[265,...range(235,201)]&&count($ordered['recordings']['items'])===25&&!$orderedNext['recordings']['has_more'],'album continuation retains canonical track number then ID order across a decreasing-ID boundary');
    music_discovery_check_v1($ordered['recordings']['items'][1]['track_number']===1&&$ordered['recordings']['items'][1]['genre']==='Ambient','public track number and genre survive discovery projection');
    $albumEmpty=$action('read',['view'=>'album','album_id'=>1,'tracks_after'=>999]);
    music_discovery_check_v1($albumEmpty['recordings']['items']===[]&&$albumEmpty['recordings']['scanned']===200&&$albumEmpty['recordings']['next_after']===1200,'unmapped unpublished album cursor can address an empty bounded filtered segment without metadata disclosure');
    $albumAfterEmpty=$action('read',['view'=>'album','album_id'=>1,'tracks_after'=>1200]);
    music_discovery_check_v1(array_column($albumAfterEmpty['recordings']['items'],'catalog_track_id')===[1201],'album continuation after a filtered unpublished row reaches the next public recording');
    $pdo->exec('UPDATE artist_catalog_tracks_v181 SET album_id=90 WHERE id=999');music_discovery_error_v1(fn()=>$action('read',['view'=>'album','album_id'=>1,'tracks_after'=>999]),409,'album cursor moved out of the exact current album cannot be reused');$pdo->exec('UPDATE artist_catalog_tracks_v181 SET album_id=1 WHERE id=999');
    $cursorId=$ordered['recordings']['next_after'];$cursorNumber=$ordered['recordings']['items'][24]['track_number'];
    $GLOBALS['musicDiscoveryReadObserver']=static function(PDO $connection,string $sql)use($cursorId):void{
        if(str_contains($sql,'SELECT id FROM artist_catalog_tracks_v181 WHERE workspace_id=? AND album_id=? AND (')){
            $GLOBALS['musicDiscoveryReadObserver']=null;$connection->exec('UPDATE artist_catalog_tracks_v181 SET track_number=99 WHERE id='.$cursorId);
        }
    };
    music_discovery_error_v1(fn()=>$action('read',['view'=>'album','album_id'=>65,'tracks_after'=>$cursorId]),409,'album cursor tuple changed during assembly rejects the composed continuation');$GLOBALS['musicDiscoveryReadObserver']=null;
    $pdo->prepare('UPDATE artist_catalog_tracks_v181 SET track_number=? WHERE id=?')->execute([$cursorNumber,$cursorId]);
    $missing=$action('read',['view'=>'album','album_id'=>90]);music_discovery_check_v1($missing['album']===null&&$missing['status']==='unavailable'&&$missing['recordings']['items']===[]&&!str_contains(json_encode($missing),'SECRET UNPUBLISHED'),'unpublished album yields an honest unavailable result without title leakage or substitution');
    music_discovery_error_v1(fn()=>$action('read',['view'=>'artist','album_id'=>1]),422,'album selector cannot silently filter artist view');
    foreach([['view'=>null],['album_id'=>null],['albums_after'=>null],['tracks_after'=>'25']] as $invalid)music_discovery_error_v1(fn()=>$action('read',$invalid),422,'present optional discovery fields retain exact declared types');
    $seen=[];$after=0;$pageCount=0;
    do{$page=$action('read',['tracks_after'=>$after])['recordings'];foreach($page['items'] as $item){music_discovery_check_v1(!isset($seen[$item['catalog_track_id']]),'recording continuation never repeats catalog '.$item['catalog_track_id']);$seen[$item['catalog_track_id']]=$item;}$after=$page['next_after'];if(++$pageCount>20)throw new RuntimeException('Recording paging failed to terminate.');}while($after!==null);
    music_discovery_check_v1(count($seen)===116&&isset($seen[310],$seen[1201]),'bounded recording pagination reaches beyond the former80 limit and through filtered rows');
    music_discovery_check_v1($seen[401]['album']===null&&!str_contains(json_encode($seen[401]),'SECRET UNPUBLISHED'),'recording metadata does not disclose its unpublished album');
    music_discovery_check_v1(!$seen[405]['available']&&$seen[405]['native_revision']===null&&$seen[405]['audio_url']===null,'missing current recording bytes have no playback action or audio URL');
    music_discovery_check_v1(!isset($seen[403],$seen[404],$seen[406],$seen[407],$seen[501]),'unpublished archived broken-backing and foreign-artist rows are excluded');
    $empty=$action('read',['tracks_after'=>1000,'albums_after'=>1000]);music_discovery_check_v1($empty['recordings']['items']===[]&&$empty['recordings']['scanned']===200&&$empty['recordings']['next_after']===1200&&$empty['recordings']['has_more'],'an empty200-recording segment preserves its exact continuation');
    music_discovery_check_v1($empty['albums']['items']===[]&&$empty['albums']['scanned']===200&&$empty['albums']['next_after']===1200,'an empty200-album segment also advances honestly');
    $continued=$action('read',['tracks_after'=>1200,'albums_after'=>1200]);music_discovery_check_v1($continued['recordings']['items'][0]['catalog_track_id']===1201&&$continued['albums']['items'][0]['id']===1201,'both filtered continuations reach the next available exact item');
    $albumIds=[];$after=0;do{$page=$action('read',['albums_after'=>$after])['albums'];$albumIds=array_merge($albumIds,array_column($page['items'],'id'));$after=$page['next_after'];}while($after!==null);
    music_discovery_check_v1(count($albumIds)===67&&in_array(65,$albumIds,true)&&count(array_unique($albumIds))===67,'album keyset pagination reaches beyond40 without duplicates');
    $target=$seen[310];$play=$action('play',['catalog_track_id'=>310,'native_revision'=>$target['native_revision'],'album_id'=>$target['album']['id']]);
    music_discovery_check_v1($play['media_playback']['type']==='media_playback'&&$play['media_playback']['operation']==='play'&&$play['media_playback']['track_id']===(int)$target['source_id']&&hash_equals($play['media_playback']['proof'],vp3_media_playback_proof_v1($play['media_playback'])),'explicit Play uses the established exact signed native Player action');
    music_discovery_error_v1(fn()=>$action('play',['catalog_track_id'=>310,'native_revision'=>str_repeat('0',64)]),409,'stale displayed native revision cannot authorize Play');
    music_discovery_error_v1(fn()=>$action('play',['catalog_track_id'=>501,'native_revision'=>$other['recordings']['items'][0]['native_revision']]),409,'same-name other artist recording cannot be played through this origin');
    music_discovery_error_v1(fn()=>$action('play',['catalog_track_id'=>310,'native_revision'=>$target['native_revision'],'album_id'=>1]),409,'Play rechecks exact current album membership');
    $prompt=$action('prompt');music_discovery_check_v1($prompt['requires_send']===true&&str_contains($prompt['draft'],$read['artist']['profile_url'])&&str_contains($prompt['draft'],'supporting sources'),'artist follow-up returns an explicit source-aware draft requiring Send');
    $research=$action('research');music_discovery_check_v1($research['items']===[]&&$research['reason']!==null,'absent research infrastructure is an explicit coverage state without auto-upgrade');
    $legacy=vp3_music_discovery_action_v1($pdo,$user,7,42,'read',['selection'=>$seed['selections']['legacy']]);music_discovery_check_v1($legacy['artist']===null&&!$legacy['capabilities']['ask']&&$legacy['origin']['track_url']===url('/track.php?id=45'),'unmapped legacy song remains an exact track with no inferred artist');
    $youtube=vp3_music_discovery_action_v1($pdo,$user,7,42,'read',['selection'=>$seed['selections']['youtube']]);
    music_discovery_check_v1($youtube['artist']['kind']==='youtube_channel'&&$youtube['artist']['channel_id']===null&&$youtube['artist']['channel_url']===null&&$youtube['artist']['video_url']==='https://www.youtube.com/watch?v=vp300000001','YouTube video identity stays separate and missing channel evidence is explicit');
    music_discovery_check_v1($youtube['albums']['items']===[]&&$youtube['recordings']['items']===[]&&!$youtube['capabilities']['play'],'same-name YouTube channel does not inherit native albums or recording actions');
    $list=vp3_music_discovery_action_v1($pdo,$user,7,43,'read',['selection'=>$seed['selections']['playlist']]);music_discovery_check_v1($list['artist']['workspace_id']===14&&$list['conversation_id']===43,'owner private playlist opens under current Chat while its original source remains bound');
    music_discovery_check_v1(vp3_music_discovery_action_v1($pdo,$user,7,42,'read',['selection'=>$seed['selections']['playlist_youtube']])['artist']['video_url']===$youtube['artist']['video_url'],'saved YouTube selection reads only its canonical current local cache');
    $profile=vp3_music_discovery_profile_page_v1($pdo,$seed['profile'],null,['track_id'=>310]);
    music_discovery_check_v1($profile['target']['available']&&in_array(310,array_column($profile['recordings']['items'],'catalog_track_id'),true)&&count($profile['recordings']['items'])<=25,'public profile exact recording target is reachable beyond80 without exceeding its page bound');
    music_discovery_check_v1(in_array($target['album']['id'],array_column($profile['albums']['items'],'id'),true),'exact profile recording pins its visible parent album instead of mislabelling it a single');
    $profileAlbum=vp3_music_discovery_profile_page_v1($pdo,$seed['profile'],null,['album_id'=>65]);music_discovery_check_v1($profileAlbum['album']['id']===65&&in_array(65,array_column($profileAlbum['albums']['items'],'id'),true),'exact public album target is reachable beyond40');
    music_discovery_check_v1(array_column($profileAlbum['recordings']['items'],'catalog_track_id')===array_column($ordered['recordings']['items'],'catalog_track_id'),'public profile and private discovery retain the same canonical album sequence');
    music_discovery_check_v1($profileAlbum['album']['profile_url']===url('/dawn-ensemble?music_album=65#music-album-65')&&$target['profile_url']===url('/dawn-ensemble?music_track=310#music-track-310'),'destinations use only fixed exact music query and anchor tokens');
    $unavailable=vp3_music_discovery_profile_page_v1($pdo,$seed['profile'],null,['track_id'=>501]);music_discovery_check_v1(!$unavailable['target']['available']&&$unavailable['notice']!==null&&!in_array(501,array_column($unavailable['recordings']['items'],'catalog_track_id'),true),'foreign exact profile target reports unavailable and never substitutes another artist');
    $anonymous=vp3_music_discovery_profile_page_v1($pdo,$seed['profile'],null,['track_id'=>402]);music_discovery_check_v1(!$anonymous['target']['available'],'explicit anonymous profile read cannot inherit the process signed-in audience');
    music_discovery_check_v1(vp3_music_discovery_profile_page_v1($pdo,$seed['profile'],$user,['track_id'=>402])['target']['available'],'current signed-in member can reach a published member recording');
    $wire=json_encode([$read,$seen,$profile,$play,$prompt,$youtube],JSON_THROW_ON_ERROR);music_discovery_check_v1(!str_contains($wire,'PRIVATE RIGHTS')&&!str_contains($wire,'private@example')&&!str_contains($wire,'PRIVATE LYRICS')&&!str_contains($wire,'native.wav')&&!str_contains($wire,'audio_path'),'projections omit private notes contacts lyrics and storage paths');
    music_discovery_check_v1(music_discovery_digest_v1($pdo)===$before,'browse paginate profile research prompt and proof issuance create no database effects');

    // History consent is a requirement of a saved listening session, not of an
    // ordinary published song result. Exercise both paths with the real policy.
    music_history_fixture_schema_v1($pdo);vp3_music_session_schema_v1($pdo);
    $pdo->exec("INSERT INTO user_agent_data_rules VALUES(7,'knowledge','playback-history','deny')");
    music_discovery_check_v1($action('read')['artist']['workspace_id']===14,'public native result discovery works while this Agent cannot use listening history');
    music_discovery_check_v1(vp3_music_discovery_action_v1($pdo,$user,7,42,'read',['selection'=>$seed['selections']['playlist']])['artist']['workspace_id']===14,'native saved playlist discovery does not add a history-consent prerequisite');
    $pdo->exec("UPDATE user_agent_data_rules SET access_mode='allow' WHERE agent_id=7");
    $uuid=music_song_metadata_v1_uuid();$session=vp3_music_session_checkpoint_v1($pdo,$user,7,42,[$selection],0,null,0,$uuid);
    $sessionSelection=['kind'=>'session','session_id'=>$session['session']['session']['id'],'revision'=>$session['session']['session']['revision'],'index'=>0];
    music_discovery_check_v1(vp3_music_discovery_action_v1($pdo,$user,7,42,'read',['selection'=>$sessionSelection])['artist']['workspace_id']===14,'saved session discovery reuses its exact canonical active entry');
    $pdo->exec("UPDATE user_agent_data_rules SET access_mode='deny' WHERE agent_id=7");music_discovery_error_v1(fn()=>vp3_music_discovery_action_v1($pdo,$user,7,42,'read',['selection'=>$sessionSelection]),403,'saved session keeps its existing current source policy');$pdo->exec("UPDATE user_agent_data_rules SET access_mode='allow' WHERE agent_id=7");

    $researchSeed=music_discovery_research_fixture_v1($pdo,$seed);$researchBefore=music_discovery_digest_v1($pdo);
    $segment=$action('research');
    music_discovery_check_v1($segment['items']===[]&&$segment['has_more']&&$segment['scanned']===20&&is_string($segment['next_cursor']),'same-name other artist research is excluded and an empty segment keeps a continuation');
    $matching=$action('research',['cursor'=>$segment['next_cursor']]);
    music_discovery_check_v1(array_column($matching['items'],'result_hash')===array_column($researchSeed['matching'],'result_hash')&&!$matching['has_more'],'only original native workspace and artist provenance joins earlier research');
    music_discovery_check_v1(count($matching['items'])===2&&strtotime($matching['items'][0]['checked_at'])<time()-30*86400&&$matching['items'][0]['saved']['saved'],'explicitly retained older findings remain accessible with original checked date');
    music_discovery_check_v1($matching['items'][0]['sources'][0]['url']!==''&&$matching['items'][0]['body']!==''&&$matching['items'][0]['reference']['kind']==='initiative','research uses the existing substantive source-backed result and exact open reference');
    music_discovery_check_v1(!str_contains(json_encode($matching),'grant_hash')&&!array_key_exists('_proofs',$matching),'private research provenance remains server-only');
    music_discovery_error_v1(fn()=>vp3_music_discovery_action_v1($pdo,$user,7,42,'research',['selection'=>$seed['selections']['other'],'cursor'=>$segment['next_cursor']]),409,'research continuation is bound to exact selection and current artist');
    music_discovery_check_v1(music_discovery_digest_v1($pdo)===$researchBefore,'finding and reopening existing research performs no research job or database write');
    $finding=$matching['items'][0];
    $followup=static fn(string $intent):array=>vp3_media_research_followup_v1($pdo,$user,7,42,$finding['reference'],$finding['result_hash'],$intent);
    $question=$followup('ask');
    music_discovery_check_v1($question['mode']==='draft'&&$question['reference']===$finding['reference']&&$question['result_hash']===$finding['result_hash'],'reader question stays bound to the exact private research result');
    music_discovery_check_v1(str_contains($question['prompt'],$finding['title'])&&str_contains($question['prompt'],$finding['checked_at'])&&str_contains($question['prompt'],$finding['sources'][0]['url']),'unposted research question includes the captured subject date and exact source context');
    $artistAction=$followup('artist');
    music_discovery_check_v1($artistAction['mode']==='artist'&&$artistAction['artist']===['workspace_id'=>14,'artist_user_id'=>11,'title'=>'Dawn Ensemble','url'=>'/dawn-ensemble']&&$artistAction['prompt']===null,'Explore artist uses exact native provenance and a current public profile');
    $videoAction=$followup('videos');
    music_discovery_check_v1($videoAction['mode']==='draft'&&$videoAction['videos']===[]&&$videoAction['video_expires_at']===null&&str_contains($videoAction['reason'],'No eligible prepared videos'),'absent prepared video evidence offers an honest draft without inventing playable links');
    music_discovery_check_v1(music_discovery_digest_v1($pdo)===$researchBefore,'all three research follow-up actions create no bookmark reminder Chat or provider cache');
    music_discovery_error_v1(fn()=>vp3_media_research_followup_v1($pdo,$user,7,42,$finding['reference'],str_repeat('0',64),'ask'),409,'stale displayed research hash cannot stage another result');
    music_discovery_error_v1(fn()=>vp3_media_research_followup_v1($pdo,$user,7,42,$finding['reference'],$finding['result_hash'],'send'),422,'reader action cannot submit an unsupported automatic send');
    $artistLookups=0;
    $GLOBALS['musicDiscoveryReadObserver']=static function(PDO $connection,string $sql)use(&$artistLookups):void{
        if(str_contains($sql,'SELECT w.id AS workspace_id,w.artist_user_id,u.display_name,p.username')&&++$artistLookups===2){
            $GLOBALS['musicDiscoveryReadObserver']=null;$connection->exec("UPDATE user_profiles SET username='renamed-dawn' WHERE user_id=11");
        }
    };
    music_discovery_error_v1(fn()=>$followup('artist'),409,'changed native profile destination during follow-up assembly rejects the stale link');
    $GLOBALS['musicDiscoveryReadObserver']=null;$pdo->exec("UPDATE user_profiles SET username='dawn-ensemble' WHERE user_id=11");
    $largeFinding=$finding;$largeFinding['body']=str_repeat('🌟',1200);$largeFinding['sources']=array_fill(0,6,['title'=>str_repeat('🌟',160),'url'=>'https://example.test/'.str_repeat('a',1900)]);
    $boundedDraft=vp3_media_research_followup_prompt_v1($largeFinding,'ask');
    music_discovery_check_v1(strlen($boundedDraft)<=7600&&str_contains($boundedDraft,$largeFinding['sources'][0]['url']),'Unicode source context stays within the real composer bound and keeps complete source URLs');
    $grant=vp3_native_music_research_grant_v1($pdo,11);vp3_native_music_research_save_v1($pdo,11,false);
    music_discovery_error_v1(fn()=>$followup('ask'),403,'research consent withdrawn before follow-up clears the old action authority');
    music_discovery_check_v1($action('research')['items']===[]&&$action('read')['artist']['workspace_id']===14,'revoked personal research grant hides findings while public artist discovery remains available');
    vp3_native_music_research_save_v1($pdo,11,true);music_discovery_check_v1($action('research')['items']===[],'reaccepting research does not revive results bound to an older grant');
    $pdo->prepare('UPDATE settings SET setting_value=? WHERE setting_key=?')->execute([$grant,'native_music_research_owner_11']);
    $pdo->exec('UPDATE chat_conversations SET user_id=22 WHERE id=43');music_discovery_check_v1($action('research')['items']===[],'removed original private research Chat withdraws earlier results from a still-valid music source');$pdo->exec('UPDATE chat_conversations SET user_id=11 WHERE id=43');
    $id=$researchSeed['matching'][0]['reference']['run_id'];$q=$pdo->prepare('SELECT result_json FROM agent_workflow_receipts WHERE id=?');$q->execute([$id]);$receipt=$q->fetchColumn();
    $pdo->prepare('UPDATE agent_workflow_receipts SET result_json=? WHERE id=?')->execute(['{}',$id]);
    $changed=$action('research',['cursor'=>$segment['next_cursor']]);music_discovery_check_v1(count($changed['items'])===1&&$changed['items'][0]['result_hash']===$researchSeed['matching'][1]['result_hash'],'changed original worker receipt removes only its exact unavailable result');$pdo->prepare('UPDATE agent_workflow_receipts SET result_json=? WHERE id=?')->execute([$receipt,$id]);
    $researchRead=false;
    $GLOBALS['musicDiscoveryReadObserver']=static function(PDO $connection,string $sql)use(&$researchRead):void{
        if(str_contains($sql,"SELECT * FROM (SELECT 'initiative' AS source_kind"))$researchRead=true;
        if($researchRead&&str_contains($sql,'SELECT * FROM artist_catalog_tracks_v181 WHERE source_track_id=')){
            $GLOBALS['musicDiscoveryReadObserver']=null;$connection->exec("DELETE FROM settings WHERE setting_key='native_music_research_owner_11'");
        }
    };
    music_discovery_error_v1(fn()=>$action('research',['cursor'=>$segment['next_cursor']]),403,'research grant withdrawn during final music-source recheck blocks earlier research projection');$GLOBALS['musicDiscoveryReadObserver']=null;
    $pdo->prepare('INSERT INTO settings(setting_key,setting_value) VALUES(?,?)')->execute(['native_music_research_owner_11',$grant]);
    $currentResearch=music_discovery_research_current_fixture_v1($pdo,$researchSeed);$beforeCurrent=music_discovery_digest_v1($pdo);$currentPage=$action('research');
    music_discovery_check_v1(count($currentPage['items'])===1&&$currentPage['items'][0]['result_hash']===$currentResearch['result_hash']&&!$currentPage['items'][0]['saved']['saved'],'unbookmarked earlier research uses exact current native listening provenance without an implicit save');
    music_discovery_check_v1(music_discovery_digest_v1($pdo)===$beforeCurrent,'current-source research matching neither records a new listen nor saves a bookmark');

    foreach([['is_active',0],['chat_allowed',0],['account_allowed',0]] as [$field,$value]){$pdo->exec('UPDATE users SET '.$field.'='.$value.' WHERE id=11');music_discovery_error_v1(fn()=>$action('read'),403,'current account '.$field.' is rechecked');$pdo->exec('UPDATE users SET '.$field.'=1 WHERE id=11');}
    $pdo->exec('UPDATE user_agents SET is_active=0 WHERE id=7');music_discovery_error_v1(fn()=>$action('read'),403,'inactive current Agent cannot rediscover private results');$pdo->exec('UPDATE user_agents SET is_active=1 WHERE id=7');
    music_discovery_error_v1(fn()=>vp3_music_discovery_action_v1($pdo,$user,7,43,'read',['selection'=>$selection]),404,'a result remains bound to its original current Chat');
    $pdo->prepare('UPDATE chat_messages SET conversation_id=43 WHERE id=?')->execute([$seed['result']['source_message_id']]);music_discovery_error_v1(fn()=>$action('read'),409,'moving the original reply to another authorized Chat cannot substitute its binding');$pdo->prepare('UPDATE chat_messages SET conversation_id=42 WHERE id=?')->execute([$seed['result']['source_message_id']]);
    $marker=vp3_music_chat_result_reference_v1($seed['result']);$wrong=$marker;$wrong['revision']=str_repeat('0',64);
    $pdo->prepare('UPDATE chat_messages SET context_json=? WHERE id=?')->execute([json_encode(['music_chat_v1'=>$wrong]),$seed['result']['source_message_id']]);music_discovery_error_v1(fn()=>$action('read'),409,'changed stored reply revision cannot be bypassed with an earlier displayed reference');$pdo->prepare('UPDATE chat_messages SET context_json=? WHERE id=?')->execute([json_encode(['music_chat_v1'=>$marker]),$seed['result']['source_message_id']]);
    $GLOBALS['VP3_PARTICIPANT_RESOURCE_SCOPE_V1']=['participant_id'=>22];music_discovery_error_v1(fn()=>$action('read'),403,'participant scope cannot read owner discovery');unset($GLOBALS['VP3_PARTICIPANT_RESOURCE_SCOPE_V1']);
    $GLOBALS['music_chat_fixture_user_id']=22;music_discovery_error_v1(fn()=>$action('read'),403,'changed signed-in account rejects delayed private discovery');$GLOBALS['music_chat_fixture_user_id']=11;
    foreach([['kind'=>'result','result_id'=>$selection['result_id'],'revision'=>str_repeat('0',64),'index'=>0],$selection+['artist_name'=>'Dawn Ensemble'],array_replace($selection,['index'=>25]) ] as $bad)music_discovery_error_v1(fn()=>vp3_music_discovery_action_v1($pdo,$user,7,42,'read',['selection'=>$bad]),[409,422],'exact displayed selection fields and bounds are enforced');
    $pdo->exec('UPDATE artist_catalog_tracks_v181 SET is_published=0 WHERE id=141');music_discovery_error_v1(fn()=>$action('read'),409,'origin catalog publication is rechecked independently of the legacy Player row');$pdo->exec('UPDATE artist_catalog_tracks_v181 SET is_published=1 WHERE id=141');
    $pdo->exec("UPDATE music_recordings_v1 SET archived_at='2026-11-01 00:00:00' WHERE catalog_track_id=141");music_discovery_error_v1(fn()=>$action('read'),409,'origin canonical archive is rechecked even if an old Player row remains published');$pdo->exec('UPDATE music_recordings_v1 SET archived_at=NULL WHERE catalog_track_id=141');
    $pdo->exec('UPDATE user_profiles SET is_public=0 WHERE user_id=11');music_discovery_check_v1($action('read')['artist']===null,'private profile withdraws artist destination without name-based fallback');music_discovery_error_v1(fn()=>vp3_music_discovery_profile_page_v1($pdo,$seed['profile'],null),404,'anonymous profile cannot disclose private artist music');
    music_discovery_check_v1(vp3_music_discovery_profile_page_v1($pdo,$seed['profile'],$user,['allow_owner_preview'=>true])['artist']['artist_user_id']===11,'existing owner preview remains explicit and owner-bound');$pdo->exec('UPDATE user_profiles SET is_public=1 WHERE user_id=11');
    $pdo->prepare('UPDATE chat_messages SET context_json=? WHERE id=?')->execute([json_encode(['shared_chat'=>true]),$seed['result']['source_message_id']]);music_discovery_error_v1(fn()=>$action('read'),409,'original reply becoming shared withdraws discovery');$pdo->prepare('UPDATE chat_messages SET context_json=? WHERE id=?')->execute([json_encode(['music_chat_v1'=>vp3_music_chat_result_reference_v1($seed['result'])]),$seed['result']['source_message_id']]);
    $pdo->exec("UPDATE agent_connection_youtube_consent_v1 SET policy_version='withdrawn' WHERE owner_user_id=11");music_discovery_error_v1(fn()=>vp3_music_discovery_action_v1($pdo,$user,7,42,'read',['selection'=>$seed['selections']['youtube']]),403,'current YouTube consent is rechecked before metadata');$pdo->prepare('UPDATE agent_connection_youtube_consent_v1 SET policy_version=? WHERE owner_user_id=11')->execute([VP3_YOUTUBE_CONSENT_POLICY_V1]);
    $child=$pdo->query('SELECT playlist_id FROM vp3_youtube_saved_playlists_v1 WHERE owner_user_id=11')->fetchColumn();$pdo->prepare('UPDATE vp3_youtube_saved_playlists_v1 SET cached_until=1 WHERE playlist_id=?')->execute([$child]);$beforeExpired=music_discovery_digest_v1($pdo);
    music_discovery_error_v1(fn()=>vp3_music_discovery_action_v1($pdo,$user,7,42,'read',['selection'=>$seed['selections']['playlist_youtube']]),409,'expired saved provider cache is unavailable without automatic network refresh');music_discovery_check_v1(music_discovery_digest_v1($pdo)===$beforeExpired,'expired provider discovery changes no refresh lease or cache');
    $GLOBALS['musicDiscoveryReadObserver']=static function(PDO $connection,string $sql):void{if(str_contains($sql,'SELECT id FROM artist_catalog_albums_v181 WHERE workspace_id=')){$GLOBALS['musicDiscoveryReadObserver']=null;$connection->exec('UPDATE user_profiles SET is_public=0 WHERE user_id=11');}};
    music_discovery_error_v1(fn()=>$action('read'),409,'profile withdrawn while a later page loads rejects the complete earlier projection');$GLOBALS['musicDiscoveryReadObserver']=null;$pdo->exec('UPDATE user_profiles SET is_public=1 WHERE user_id=11');
    return $GLOBALS['musicDiscoveryChecks'];
}

if(!defined('MUSIC_DISCOVERY_TEST_LIBRARY_ONLY')){
    set_error_handler(static function(int $severity,string $message,string $file,int $line):bool{if(error_reporting()&$severity)throw new ErrorException($message,0,$severity,$file,$line);return false;});
    $pdo=new MusicDiscoveryTestPDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $pdo->sqliteCreateFunction('NOW',static fn():string=>gmdate('Y-m-d H:i:s'));$count=music_discovery_suite_v1($pdo);
    echo 'MUSIC_DISCOVERY_V1=PASS '.$count.' checks'.PHP_EOL;
}
