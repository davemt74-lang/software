<?php
declare(strict_types=1);

/** End-to-end loopback. Use --mysql only with an empty disposable database. */
if(PHP_SAPI!=='cli')exit;
$mysql=in_array('--mysql',$argv,true);
if($mysql){
    $dsn=getenv('MUSIC_TEST_MYSQL_DSN')?:'';
    if(!str_starts_with($dsn,'mysql:'))throw new RuntimeException('Set MUSIC_TEST_MYSQL_DSN for --mysql.');
    $pdo=new PDO($dsn,getenv('MUSIC_TEST_MYSQL_USER')?:'',getenv('MUSIC_TEST_MYSQL_PASSWORD')?:'',[
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false
    ]);
    if(!preg_match('/\Avp3_music_test[a-zA-Z0-9_]*\z/',(string)$pdo->query('SELECT DATABASE()')->fetchColumn())||
        (int)$pdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()')->fetchColumn()!==0)
        throw new RuntimeException('Use an empty disposable vp3_music_test database.');
    $GLOBALS['musicSongTestConnection']=$pdo;
}
define('MUSIC_PROVIDER_PUBLISH_TEST_LIBRARY_ONLY',true);
require __DIR__.'/music-provider-publish-v1.php';

function hosted_test_media(array $fx,array $receipt,int $status=200,string $range='',string $ifRange='',bool $head=false): array
{
    $ch=curl_init($fx['base_url'].substr($receipt['media']['url'],strlen($fx['canonical_url'])));
    $request=['Origin: '.$fx['site']['origin']];
    if($range!=='')$request[]='Range: '.$range;
    if($ifRange!=='')$request[]='If-Range: '.$ifRange;
    curl_setopt_array($ch,[CURLOPT_HTTPHEADER=>$request,CURLOPT_NOBODY=>$head,CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_HEADER=>true,CURLOPT_TIMEOUT=>10,CURLOPT_PROXY=>'']);
    $raw=curl_exec($ch);
    if($raw===false)throw new RuntimeException('Loopback media request failed');
    $size=curl_getinfo($ch,CURLINFO_HEADER_SIZE);
    $body=substr($raw,$size);
    provider_playback_test_equal(curl_getinfo($ch,CURLINFO_RESPONSE_CODE),$status,'Media response '.$range.' '.substr($body,0,64));
    return [substr($raw,0,$size),$body];
}

function hosted_test_run(array $fx):void
{
    $pdo=db();$check='provider_playback_test_equal';
    $site=$fx['site'];$sid=$site['site_id'];
    $base=['site_id'=>$sid,'origin'=>$site['origin'],'installation_id'=>$fx['installation_id']];
    $path=provider_publish_test_wav(91);
    $stream=fopen($path,'r+b');fseek($stream,16000*60+44);
    fwrite($stream,str_repeat("\x34\x12",8000*31));fclose($stream);
    $sha=hash_file('sha256',$path);
    $song=['title'=>'Hosted fixture','artist'=>'Test artist','release'=>'Test release','genre'=>'Test',
        'source_key'=>hash('sha256','stoneward-track:hosted'),'revision'=>hash('sha256','revision'),
        'extension'=>'wav','size'=>filesize($path),'duration_ms'=>91000,'sha256'=>$sha,'metadata'=>[]];
    $create=['action'=>'publish.create','confirmed'=>true,'grant_id'=>$fx['grant_id']]+$base;
    $progress=['action'=>'hosted.progress','phase'=>'uploading','source_key'=>$song['source_key'],'title'=>$song['title']]+$base;
    provider_publish_test_post($fx,$progress,null,403,'backend_required',true,null,true);
    provider_publish_test_post($fx,$progress,null,200,null,true);
    $check($pdo->query('SELECT pending_title FROM music_hosting_cards_v1')->fetchColumn(),$song['title'],'Missing pending song');
    $preview=['artist'=>'Test artist','album'=>'Preview album','track_number'=>2,'duration_seconds'=>91,'artwork'=>'album'];
    provider_publish_test_post($fx,$progress+['catalog'=>['thumbnail'=>'https://example.invalid/private']+$preview],null,422,'invalid_request',true);
    $preview['thumbnail']='iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/p9sAAAAASUVORK5CYII=';
    provider_publish_test_post($fx,$progress+['catalog'=>$preview],null,200,null,true);
    require_once dirname(__DIR__).'/includes/music-hosting-activity-v1.php';
    $pending=music_hosting_cards_v1($pdo,music_provider_v1_manager($pdo,1,11),0,2)[0]['preview'];
    $check($pending['album'],'Preview album','Live album');
    $check($pending['thumbnail'],'data:image/png;base64,'.$preview['thumbnail'],'Live cover');
    $batch=['id'=>music_song_metadata_v1_uuid(),'position'=>1,'count'=>1];
    provider_publish_test_post($fx,$create+['song'=>$song,'batch'=>['position'=>2]+$batch],$path,422,'invalid_request');
    provider_playback_test_fault('music_hosting_batches_v1');
    provider_publish_test_post($fx,$create+['song'=>$song,'batch'=>$batch],$path,503);
    $pdo->exec('DROP TRIGGER provider_test_failure');
    $check((int)$pdo->query('SELECT COUNT(*) FROM music_provider_publications_v1')->fetchColumn(),0,'Playlist receipt failure left a publication');
    $published=provider_publish_test_post($fx,$create+['song'=>$song,'batch'=>$batch],$path)['published'];
    $check($pdo->query('SELECT pending_title FROM music_hosting_cards_v1')->fetchColumn(),null,'Uploaded song still pending');
    $rid=$published['recording_id'];
    $repair=['action'=>'publish.status','keys'=>[$song['source_key']],'reviewed_batch'=>[
        'grant'=>$fx['grant_id'],'stage'=>'uploaded','count'=>1,'id'=>$batch['id'],'slots'=>[[$song['source_key'],$song['revision'],1]]]]+$base;
    $check(provider_publish_test_post($fx,$repair,null)['slots_confirmed'],1,'Exact playlist replay');
    $repair['reviewed_batch']['count']=2;
    provider_publish_test_post($fx,$repair,null,409,'batch_conflict');
    $repair['reviewed_batch']['grant']=music_song_metadata_v1_uuid();
    provider_publish_test_post($fx,$repair,null,403,'publishing_disabled');
    $pin=['recording_id'=>$rid,'asset_id'=>$published['asset_id'],'sha256'=>$sha]+$base;
    $verify=['action'=>'hosted.verify','source_key'=>$song['source_key']]+$pin;
    $grant=['action'=>'hosted.grant','mode'=>'full']+$pin;
    $backend=static fn(array $request,int $status=200,?string $code=null):array=>
        provider_publish_test_post($fx,$request,null,$status,$code,true);
    $visitor=static fn(array $request,int $status=200,?string $code=null,string $token=''):array=>
        provider_publish_test_post($fx,$request,null,$status,$code,true,$token,true);
    $backend($verify,404,'unavailable');
    $selection=['action'=>'selection.update','site_id'=>$sid,'recording_ids'=>[$rid]];
    $backend($selection+['request_id'=>music_song_metadata_v1_uuid(),'expected_selection_revision'=>0]);
    $visitor($verify,403,'backend_required',$fx['credential']);
    $backend($grant,404,'hosted_unavailable');
    foreach([['sha256'=>str_repeat('a',64)],['origin'=>'https://other.example.com'],['installation_id'=>music_song_metadata_v1_uuid()],
        ['source_key'=>str_repeat('a',64)],['asset_id'=>music_song_metadata_v1_uuid()]] as $invalid)$backend($invalid+$verify,404,'hosted_unavailable');
    foreach(['expected_workspace_id','expected_site_revision','expected_selection_revision'] as $field)
        $backend([$field=>999999]+$verify,409,'connection_conflict');
    $unrestricted=provider_playback_test_begin($site,$rid);
    $old=$visitor($unrestricted);
    $q=$pdo->prepare('SELECT stored_path FROM music_assets_v1 WHERE asset_id=?');$q->execute([$pin['asset_id']]);
    $stored=music_media_local_path((string)$q->fetchColumn());$q->closeCursor();
    $mutate=static function(int $pos,string $byte)use($stored):void{
        $f=fopen($stored,'r+b');fseek($f,$pos);fwrite($f,$byte);fclose($f);
    };
    $mutate(901000,'x');$backend($verify,404,'unavailable');$mutate(901000,"\0");
    $check((int)$pdo->query('SELECT COUNT(*) FROM music_provider_hosted_v1')->fetchColumn(),0,'Failed proof changed routing');
    provider_playback_test_fault('music_provider_hosted_v1');
    $backend($verify,503);
    $pdo->exec('DROP TRIGGER provider_test_failure');
    hosted_test_media($fx,$old,206,'bytes=0-1');
    $result=$backend($verify);$proof=$result['proof'];
    $check($result['site']['workspace_id'],1,'Workspace identity');
    $check($proof['duration_ms'],91000,'WAV timing');
    $check($proof['preview_ready'],true,'Preview missing');
    $check($proof['byte_size'],filesize($path),'Full size');
    $check($proof['sha256'],$sha,'Wrong proof hash');
    $check(isset($proof['renditions']),false,'Private block proof leaked');
    $check($backend($verify)['proof'],$proof,'Lost verification reply');
    provider_playback_test_fault('music_hosting_events_v1');
    $backend(['action'=>'hosted.active']+$verify,503,'activity_unavailable');
    $pdo->exec('DROP TRIGGER provider_test_failure');
    $check($backend(['action'=>'hosted.active']+$verify)['proof'],$proof,'Activation mismatch');
    $backend(['action'=>'hosted.active']+$verify);
    foreach(['uploaded','connected','verified','active'] as $stage){
        $q=$pdo->prepare('SELECT COUNT(*) FROM music_hosting_events_v1 WHERE recording_id=? AND stage=?');
        $q->execute([$rid,$stage]);$check((int)$q->fetchColumn(),1,'Missing or duplicated activity for '.$stage);$q->closeCursor();
    }

    require_once dirname(__DIR__).'/includes/music-hosting-activity-v1.php';
    $owner=music_provider_v1_manager($pdo,1,11);
    $card=music_hosting_cards_v1($pdo,$owner,0,2,true);
    $check(count($card),1,'One main feed card');
    $check((int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn(),1,'No duplicate posts');
    $check(count($card[0]['songs']),1,'One song in current card');
    $check($card[0]['preview'],null,'No pending preview after publishing');
    $check($card[0]['songs'][0],['title'=>'Hosted fixture','track_id'=>(int)$published['catalog_track_id'],'album_id'=>0,
        'album'=>'','release_date'=>'','track_number'=>0,'duration_seconds'=>91,'artist'=>'Test artist','genre'=>'Test','isrc'=>'',
        'song_photo'=>0,'album_photo'=>0,'artwork'=>'none','stage'=>'active','latest'=>'active'],'Current recorded status');
    $check(count($card[0]['events']),4,'Event history');
    $check($card[0]['batches'][0]['tracks'],[(int)$published['catalog_track_id']],'Batch receipt references native track');
    $check($card[0]['batches'][0]['id'],$batch['id'],'Reviewed batch identity');
    $version=null;
    $check(count(music_hosting_cards_v1($pdo,$owner,0,2,false,'',$version)),1,'Initial poll');
    $check(music_hosting_cards_v1($pdo,$owner,0,2,false,$version),[],'Unchanged poll');
    $pdo->beginTransaction();
    try{
        $pdo->exec("UPDATE music_hosting_events_v1 SET created_ms=created_ms+100000,stage='synced' WHERE stage='uploaded'");
        $pdo->exec('DELETE FROM chat_messages');
        $check(music_hosting_cards_v1($pdo,$owner,0,2),[],'Feed access requires message');
        $evidence=music_hosting_brain_v1($pdo,$owner,0,2,'Is Hosted fixture connected?')[0]['text']??'';
        $check(str_contains($evidence,'"current":"active"')&&str_contains($evidence,'"last_event":"synced"'),true,'Latest sync is not a hosting downgrade');
        $check(str_contains($evidence,'"total":1'),true,'Owner catalog counts survive missing message');
        $pdo->exec('DELETE FROM music_provider_publications_v1');
        $check(count(music_hosting_cards_v1($pdo,$owner,0,2,true)[0]['songs']),1,'Native selection without publication');
    }finally{$pdo->rollBack();}
    // The Main Feed player uses the native artist audio route. Confirm the
    // catalog ID resolves the exact exported bytes and listening identity.
    $cardTrack=(int)$card[0]['songs'][0]['track_id'];
    $native=artist_music_v185_public_track($pdo,$cardTrack,$owner);
    $check((bool)$native,true,'Native card track access');
    $streamPath=artist_music_v185_resolve_audio($pdo,$native);
    $check($streamPath?hash_file('sha256',$streamPath):'', $sha,'Native card audio bytes');
    $listeningTrack=music_listening_v1_track($pdo,1000000000+$cardTrack,$owner);
    $check((int)$listeningTrack['id'],(int)$native['source_track_id'],'Card listening attribution');
    $check(music_hosting_cards_v1($pdo,$owner,0,1),[],'Shared chat denied');
    $check(music_hosting_cards_v1($pdo,['id'=>12],0,2),[],'Another owner denied');
    $check(music_hosting_cards_v1($pdo,$owner,3,2),[],'Another agent denied');
    $check(music_hosting_brain_v1($pdo,$owner,0,2,'my songs')[0]['source']??'','agent-brain:media:stoneward-hosting','Media brain evidence');
    $check(music_hosting_brain_v1($pdo,$owner,0,2,'weather'),[],'No unrelated brain context');
    $check(music_hosting_media_v1($pdo,$owner,0,2)[0]['specialist']??'','media','Specialist history');
    $check((int)$pdo->query('SELECT COUNT(*) FROM music_provider_sessions_v1')->fetchColumn(),1,'Verification counted playback');
    hosted_test_media($fx,$old,404);
    $visitor($unrestricted,404,'hosted_unavailable');
    $visitor(provider_playback_test_begin($site,$rid),404,'hosted_unavailable');
    $backend(['mode'=>'other']+$grant,404,'hosted_unavailable');
    $backend(['sha256'=>str_repeat('1',64)]+$grant,404,'hosted_unavailable');
    $guest=$backend(['mode'=>'preview']+$grant);
    $check($guest['byte_size'],960044,'Preview longer than 60 seconds');
    $expected=file_get_contents(provider_publish_test_wav(60));
    $check($guest['sha256'],hash('sha256',$expected),'Preview digest');
    $freeze=static fn(array $g):array=>provider_playback_test_begin($site,$g['recording_id'],
        ['hosted_grant'=>$g['hosted_grant'],'play_id'=>$g['play_id']]);
    $preview=$freeze($guest);
    $visitor(['play_id'=>music_song_metadata_v1_uuid()]+$preview,404,'hosted_unavailable');
    $visitor(['hosted_grant'=>$guest['hosted_grant'].'0']+$preview,404,'hosted_unavailable');
    $visitor(['position_ms'=>60000]+$preview,404,'hosted_unavailable');
    provider_playback_test_reject(fn()=>provider_playback_test_call($preview,$guest['expires_ms']),404,'Expired grant');
    $receipt=$visitor($preview);
    $check($visitor($preview)['session_id'],$receipt['session_id'],'Lost begin reply');
    $check($receipt['mode'],'preview','Preview receipt identity');
    $check($receipt['media']['etag'],'"sha256-'.$guest['sha256'].'"','Preview etag');
    $check($receipt['media']['byte_size'],strlen($expected),'Body size disagreement');
    [$headers,$body]=hosted_test_media($fx,$receipt,200,'bytes=900000-', '',true);
    $check($body,'','HEAD returned audio');$check(str_contains($headers,'Content-Length: 960044'),true,'HEAD disclosed a different file');
    $check(hosted_test_media($fx,$receipt)[1],$expected,'Preview included full audio');
    $check(hosted_test_media($fx,$receipt,206,'bytes=-500')[1],substr($expected,-500),'Suffix');
    $check(hosted_test_media($fx,$receipt,206,'bytes=262140-262161')[1],substr($expected,262140,22),'Cross-block range');
    $check(hosted_test_media($fx,$receipt,206,'bytes=960000-1000000')[1],substr($expected,960000),'Range overlap');
    $check(hosted_test_media($fx,$receipt,200,'bytes=960000-','"stale"')[1],$expected,'If-Range escaped preview');
    hosted_test_media($fx,$receipt,416,'bytes=960044-');
    hosted_test_media($fx,$receipt,416,'bytes=0-3,900000-');
    $event=provider_playback_test_event($preview,$receipt,1);
    $check($visitor($event,200,null,$preview['playback_key'])['mode'],'preview','Event scope');
    $renew=['action'=>'playback.renew','site_id'=>$sid,'session_id'=>$receipt['session_id'],'request_id'=>music_song_metadata_v1_uuid()];
    $renewed=$visitor($renew,200,null,$preview['playback_key']);
    $check($renewed['mode'],'preview','Renewal scope');
    $check(hosted_test_media($fx,$renewed)[1],$expected,'Renewal expanded authorization');
    $check(provider_publish_test_post($fx,['action'=>'connect.status']+$base)['stats']['starts'],0,'Guest counted as full listen');
    // A guest can hear an entire excerpt. Keep its delivery usage, never a full-song completion.
    require_once dirname(__DIR__).'/includes/music-listening-totals-v1.php';
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite')$pdo->sqliteCreateFunction('CONCAT',static fn(...$values):string=>implode('',array_map(static fn($value)=>(string)$value,$values)));
    $pdo->prepare('UPDATE music_provider_sessions_v1 SET accepted_played_ms=60000 WHERE session_id=?')->execute([$receipt['session_id']]);
    $filter=['workspace_id'=>1,'action'=>'report','traffic'=>'all','channel'=>'provider'];
    $period=music_analytics_v1_report($pdo,['id'=>11],['protocol'=>MUSIC_ANALYTICS_V1_PROTOCOL,'period'=>'30d','timezone'=>'UTC']+$filter);
    $lifetime=music_listening_totals_v1_report($pdo,['id'=>11],['protocol'=>MUSIC_LISTENING_TOTALS_V1_PROTOCOL]+$filter);
    foreach([$period,$lifetime] as $report){
        $check($report['coverage']['hosted_preview_sessions'],1,'Missing guest session');
        $check($report['coverage']['hosted_preview_starts'],1,'Missing guest start');
        $check($report['coverage']['hosted_preview_ms'],60000,'Missing guest time');
        $check($report['summary']['emitted_bytes']>0,true,'Preview delivery not counted');
        foreach(['starts','qualified_plays','completed_plays','listening_ms','completion_known_plays'] as $metric)
            $check($report['summary'][$metric],0,'Preview counted in '.$metric);
    }
    $check($lifetime['coverage']['provider_unclassified_sessions'],0,'Guest marked as unknown');
    $backend(['site_test'=>true,'mode'=>'preview']+$grant,404,'hosted_unavailable');
    $adminTest=$freeze($backend(['site_test'=>true]+$grant));
    $adminReceipt=$visitor($adminTest);
    $check($adminReceipt['coverage']['listen_class'],'site_test','Server-marked test must remain outside audience traffic');
    $visitor(provider_playback_test_event($adminTest,$adminReceipt,1),200,null,$adminTest['playback_key']);
    $check(provider_publish_test_post($fx,['action'=>'connect.status']+$base)['stats']['starts'],0,'Admin test counted as full listen');
    foreach(['audience'=>0,'tests'=>1] as $traffic=>$expected){
        $period=music_analytics_v1_report($pdo,['id'=>11],['traffic'=>$traffic,'protocol'=>MUSIC_ANALYTICS_V1_PROTOCOL,'period'=>'30d','timezone'=>'UTC']+$filter);
        $lifetime=music_listening_totals_v1_report($pdo,['id'=>11],['traffic'=>$traffic,'protocol'=>MUSIC_LISTENING_TOTALS_V1_PROTOCOL]+$filter);
        foreach([$period,$lifetime] as $report){
            $check($report['coverage']['site_test_sessions'],$expected,'Admin test traffic filtering');
            $check($report['coverage']['test_starts'],$expected,'Admin test starts');
            $check($report['summary']['starts'],$expected,'Admin starts mixed with public traffic');
        }
    }
    $chat=$freeze($backend(['audience'=>'chat']+$grant));
    $visitor($chat,404,'hosted_unavailable');
    $chatContext=['hosted_audience'=>'chat'];
    $card=music_provider_v1_playback_action($pdo,$chat,$chatContext);
    $check($card['mode'],'full','Chat authorization');
    hosted_test_media($fx,$card,404);
    $direct=music_provider_v1_media($pdo,provider_playback_test_ticket($card),$chatContext+['range'=>'bytes=0-3']);
    $check(stream_get_contents($direct['handle']),'RIFF','Private Chat read');fclose($direct['handle']);
    $fullGrant=$backend($grant);$full=$freeze($fullGrant);$fullReceipt=$visitor($full);
    $check($fullReceipt['mode'],'full','Full playback');
    $check(hash('sha256',hosted_test_media($fx,$fullReceipt)[1]),$sha,'Full file SHA-256');
    $mutate(901000,'x');
    // A read in a separate verified block still works. No changed block can be released.
    $check(hosted_test_media($fx,$fullReceipt,206,'bytes=0-3')[1],'RIFF','Unrelated block was read');
    hosted_test_media($fx,$fullReceipt,404,'bytes=901001-901021');
    hosted_test_media($fx,$fullReceipt,404);
    hosted_test_media($fx,$receipt,404,'bytes=901001-901021');
    $mutate(901000,"\0");
    $other=$pdo->query('SELECT recording_id FROM music_recordings_v1 WHERE catalog_track_id=11')->fetchColumn();
    $change=static fn(int $rev,array $ids):array=>$backend(['recording_ids'=>$ids,'expected_selection_revision'=>$rev,
        'request_id'=>music_song_metadata_v1_uuid()]+$selection);
    $unused=$freeze($backend($grant));
    $removed=$freeze($backend($grant));
    $change(1,[$other,$rid]);
    $check($visitor($unused)['mode'],'full','Adding another song invalidated the pending grant');
    hosted_test_media($fx,$receipt,206,'bytes=0-3');
    $change(2,[$other]);hosted_test_media($fx,$receipt,404);
    $change(3,[$other,$rid]);hosted_test_media($fx,$receipt,404);
    $visitor($full,404,'hosted_unavailable');
    $visitor($removed,404,'hosted_unavailable');
    $fresh=$visitor($freeze($backend($grant)));
    // Extend the checked-in synthetic stereo VBR fixture with complete frames.
    // Keep its ID3 tag and its Xing header with the corrected frame count.
    $fixtures=json_decode(file_get_contents(__DIR__.'/fixtures/stem-mp3-metadata-v1.json'),true,32,JSON_THROW_ON_ERROR);
    $bytes=base64_decode($fixtures['fixtures'][1]['base64'],true);
    $raw=tmpfile();fwrite($raw,$bytes);$parsed=music_provider_preview_mp3($raw,strlen($bytes));fclose($raw);
    $header=substr($bytes,0,$parsed['offset']);$frames=substr($bytes,$parsed['offset']);
    $xing=strpos($header,'Xing');
    $check($xing!==false,true,'Unexpected MP3 fixture format');
    $header=substr_replace($header,pack('N',unpack('N',substr($header,$xing+8,4))[1]*80),$xing+8,4);
    $long=$header.str_repeat($frames,80);
    $mp3=STONEFELLOW_ROOT.'/stereo.mp3';file_put_contents($mp3,$long);
    $track=['title'=>'Hosted VBR','size'=>filesize($mp3),'sha256'=>hash_file('sha256',$mp3),'extension'=>'mp3',
        'duration_ms'=>100000,'source_key'=>hash('sha256','stereo'),'revision'=>hash('sha256','second')]+$song;
    $mp3Record=provider_publish_test_post($fx,$create+['song'=>$track],$mp3)['published'];
    $change(4,[$other,$rid,$mp3Record['recording_id']]);
    $mp3Pin=['recording_id'=>$mp3Record['recording_id'],'asset_id'=>$mp3Record['asset_id'],'sha256'=>$track['sha256']]+$base;
    $mp3Proof=$backend(['action'=>'hosted.verify','source_key'=>$track['source_key']]+$mp3Pin)['proof'];
    $check($mp3Proof['duration_ms']>90000,true,'Full MP3 duration');
    $previewGrant=$backend(['action'=>'hosted.grant','mode'=>'preview']+$mp3Pin);
    $mp3Receipt=$visitor($freeze($previewGrant));
    $clip=hosted_test_media($fx,$mp3Receipt)[1];
    $check(str_starts_with($clip,'ID3'),false,'Preview exposed a full ID3 tag');
    $check(hash('sha256',$clip),$previewGrant['sha256'],'Signed preview bytes');
    $check(hosted_test_media($fx,$mp3Receipt,206,'bytes=-100')[1],substr($clip,-100),'MP3 suffix');
    $previewPath=STONEFELLOW_ROOT.'/preview.mp3';file_put_contents($previewPath,$clip);
    $duration=stem_mp3_metadata_v1($previewPath)['duration_seconds'];
    $check($duration>59.9&&$duration<=60,true,'MP3 excerpt exceeds 60s or is too short');
    $check(hash('sha256',hosted_test_media($fx,$visitor($freeze($backend(['action'=>'hosted.grant','mode'=>'full']+$mp3Pin))))[1]),$track['sha256'],'Full MP3 bytes');
    $pdo->prepare('UPDATE artist_catalog_tracks_v181 SET is_published=0 WHERE id=?')->execute([$published['catalog_track_id']]);
    hosted_test_media($fx,$fresh,404);
    $backend($grant,404,'unavailable');
    // Use a checked-in synthetic frame fixture for the MP3 path.
    $known=STONEFELLOW_ROOT.'/uploads/artist-music/1/known.mp3';
    $fp=fopen($known,'rb');$clip=music_provider_preview_mp3($fp,filesize($known));fclose($fp);
    $check($clip&&$clip['duration_ms']>0&&$clip['duration_ms']<=60000,true,'MP3 clip parsing');
}

$process=null;
try{
    $fixture=provider_publish_test_fixture();
    $pk=$mysql?'BIGINT PRIMARY KEY AUTO_INCREMENT':'INTEGER PRIMARY KEY AUTOINCREMENT';
    db()->exec("CREATE TABLE chat_conversations(id $pk,user_id INT,user_agent_id INT,is_shared INT)");
    db()->exec("INSERT INTO chat_conversations(user_id,user_agent_id,is_shared) VALUES(11,NULL,1),(11,NULL,0),(12,NULL,0)");
    db()->exec("CREATE TABLE chat_messages(id $pk,conversation_id INT,user_id INT NULL,role VARCHAR(32),message TEXT,context_json TEXT,created_at DATETIME)");
    $fixture['base_url']=provider_publish_test_server($process);
    hosted_test_run($fixture);
    echo 'MUSIC_PROVIDER_HOSTED_V1=PASS '.db()->getAttribute(PDO::ATTR_DRIVER_NAME)." HTTP publication, verified bytes, rollback, idempotency, signed grants, Chat isolation, previews, ranges, renewal and revocation\n";
}finally{
    if(is_resource($process)){proc_terminate($process);proc_close($process);}
    music_listening_test_clean_files(STONEFELLOW_ROOT);
    if($mysql){
        if(db()->inTransaction())db()->rollBack();
        db()->exec('SET FOREIGN_KEY_CHECKS=0');
        try{
            $tables=db()->query('SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE()')->fetchAll(PDO::FETCH_COLUMN);
            foreach($tables as $name){
                if(!preg_match('/\A[a-zA-Z0-9_]+\z/',$name))throw new RuntimeException('Unexpected fixture table.');
                db()->exec('DROP TABLE '.$name);
            }
        }finally{db()->exec('SET FOREIGN_KEY_CHECKS=1');}
    }
}
