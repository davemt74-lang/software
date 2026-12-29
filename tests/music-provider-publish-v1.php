<?php
declare(strict_types=1);

/**
 * Test with php tests/music-provider-publish-v1.php. For a second client, pass
 * --serve, read the temporary connection JSON line, then send a newline to stop.
 * The built-in HTTP server uses real multipart upload provenance and file moves.
 */
if(PHP_SAPI!=='cli')exit;
define('STONEFELLOW_ROOT',sys_get_temp_dir().'/vp3-song-publish-'.bin2hex(random_bytes(8)));
mkdir(STONEFELLOW_ROOT,0700);
putenv('MUSIC_LISTENING_TEST_DB='.STONEFELLOW_ROOT.'/fixture.sqlite');
define('MUSIC_PROVIDER_PLAYBACK_TEST_LIBRARY_ONLY',true);
require __DIR__.'/music-provider-playback-v1.php';
$config=['site'=>['base_url'=>'https://vp3.example.com','base_path'=>''],'uploads'=>[]];

function provider_publish_test_fixture(): array
{
    global $config;
    $pdo=db();
    music_listening_test_seed();
    music_song_metadata_v1_install($pdo);
    music_listening_v1_install($pdo);
    music_provider_v1_install($pdo);
    $credential='vmp1_'.bin2hex(random_bytes(32));
    $site=provider_playback_test_owner('site.create',['origin'=>'https://artist.example.com','environment'=>'production',
        'label'=>'Test site','credential'=>$credential,'request_id'=>music_song_metadata_v1_uuid()],music_provider_v1_now())['site'];
    $verified=music_provider_v1_owner_action($pdo,['id'=>11],['protocol'=>MUSIC_PROVIDER_V1_PROTOCOL,'action'=>'site.verify',
        'workspace_id'=>1,'site_id'=>$site['site_id'],'expected_revision'=>1,'request_id'=>music_song_metadata_v1_uuid()],
        ['verify_request'=>static fn()=>$site['verification']['response']])['site'];
    provider_playback_test_owner('publishing.update',['site_id'=>$site['site_id'],'expected_revision'=>$verified['revision'],
        'expected_publishing_revision'=>0,'enabled'=>true,'request_id'=>music_song_metadata_v1_uuid()],music_provider_v1_now());
    $grant=music_provider_publish_grant($pdo,music_provider_v1_authenticate($pdo,$credential,music_provider_v1_now()));
    return ['canonical_url'=>$config['site']['base_url'],'installation_id'=>music_provider_v1_installation($pdo)['installation_id'],
        'credential'=>$credential,'grant_id'=>$grant['grant_id'],'site'=>$verified,'db_path'=>getenv('MUSIC_LISTENING_TEST_DB')];
}

function provider_publish_test_server(&$process): string
{
    global $config;
    // Keep credentials, database, originals, uploads and server logs outside the web root.
    $public=STONEFELLOW_ROOT.'/public';
    mkdir($public.'/api',0700,true);
    mkdir($public.'/includes',0700);
    $repo=dirname(__DIR__);
    foreach(['music-provider-v1.php','music-provider-publish-v1.php','music-provider-media-v1.php','music-provider-artwork-v1.php'] as $name)
        copy($repo.'/api/'.$name,$public.'/api/'.$name);
    file_put_contents($public.'/includes/music-connected-artist.php',"<?php require_once ".var_export($repo.'/includes/music-connected-artist.php',true).";");
    file_put_contents($public.'/includes/music-provider-publish-v1.php',"<?php require_once ".var_export($repo.'/includes/music-provider-publish-v1.php',true).";");
    $boot="<?php\n".'define("STONEFELLOW_ROOT",dirname(__DIR__,2));'."\n".
        '$config='.var_export($config,true).";\n".'unset($_SERVER["HTTP_X_USER"]);$GLOBALS["musicSongTestUserId"]=0;'."\n";
    if(db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'){
        // The optional hosted test already checked this disposable database.
        // Read credentials only from the CLI environment, never from the document root.
        $boot.='$GLOBALS["musicSongTestConnection"]=new PDO(getenv("MUSIC_TEST_MYSQL_DSN"),getenv("MUSIC_TEST_MYSQL_USER"),getenv("MUSIC_TEST_MYSQL_PASSWORD"),
            [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);'."\n";
    }
    foreach(['/tests/fixtures/music-listening-v1.php','/includes/music-provider-v1.php','/includes/music-provider-http-v1.php'] as $name)
        $boot.='require_once '.var_export($repo.$name,true).";\n";
    file_put_contents($public.'/includes/music-provider-bootstrap-v1.php',$boot);

    $socket=stream_socket_server('tcp://127.0.0.1:0');
    $address=stream_socket_get_name($socket,false);
    fclose($socket);
    $log=STONEFELLOW_ROOT.'/server.log';
    $process=proc_open([PHP_BINARY,'-d','display_errors=stderr','-d','post_max_size=66M','-d','upload_max_filesize=64M','-S',$address,'-t',$public],
        [0=>['pipe','r'],1=>['file',$log,'a'],2=>['file',$log,'a']],$pipes);
    fclose($pipes[0]);
    for($i=0;$i<100;$i++){
        $ready=@stream_socket_client('tcp://'.$address,$errno,$message,0.1);
        if($ready){fclose($ready);return 'http://'.$address;}
        usleep(20000);
    }
    throw new RuntimeException('Loopback server did not start.');
}

/** Use ordinary cURL encoding for JSON status and binary song submissions. */
function provider_publish_test_post(array $fx,array $body,?string $path=null,int $expected=200,?string $code=null,
    bool $provider=false,?string $bearer=null,bool $browser=false,array $covers=[]): array
{
    $url=$fx['base_url'].'/api/'.($provider?'music-provider-v1.php':'music-provider-publish-v1.php');
    $ch=curl_init($url);
    $headers=['Accept: application/json'];
    $bearer??=$fx['credential'];
    if($bearer!=='')$headers[]='Authorization: Bearer '.$bearer;
    if($browser)$headers[]='Origin: '.$fx['site']['origin'];
    $json=json_encode(['protocol'=>MUSIC_PROVIDER_V1_PROTOCOL]+$body,JSON_THROW_ON_ERROR);
    $form=['request'=>$json];
    if($path!==null)$form['audio_file']=new CURLFile($path);
    foreach($covers as $key=>$file)$form[$key]=new CURLFile($file);
    if(count($form)===1)$headers[]='Content-Type: application/json';
    curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>count($form)===1?$json:$form,
        CURLOPT_HTTPHEADER=>$headers,CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>10,CURLOPT_PROXY=>'']);
    $response=curl_exec($ch);
    if($response===false)throw new RuntimeException('Test HTTP request failed. '.curl_error($ch));
    $status=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
    $data=json_decode($response,true,32,JSON_THROW_ON_ERROR);
    if($status!==$expected||($code!==null&&($data['code']??null)!==$code)||($data['ok']??null)!==($status===200)){
        throw new RuntimeException($body['action'].' expected '.$expected.' '.$code.', received '.$status.' '.($data['code']??'').' '.($data['message']??''));
    }
    return $data;
}

function provider_publish_test_wav(int $seconds): string
{
    $bytes=16000*$seconds;
    $wav=pack('a4Va4a4VvvVVvva4V','RIFF',$bytes+36,'WAVE','fmt ',16,1,1,8000,16000,2,16,'data',$bytes).str_repeat("\0",$bytes);
    $path=STONEFELLOW_ROOT.'/silence-'.$seconds.'.wav';
    file_put_contents($path,$wav);
    return $path;
}

function provider_publish_test_play(array $fx,array $result,string $path): void
{
    $check='provider_playback_test_equal';
    $site=$fx['site'];$recording=$result['recording_id'];
    $begin=provider_playback_test_begin($site,$recording);
    // Publication must not grant this site automatic playback.
    provider_publish_test_post($fx,$begin,null,404,'unavailable',true,'',true);
    $selection=['action'=>'selection.update','site_id'=>$site['site_id'],'request_id'=>music_song_metadata_v1_uuid(),
        'expected_selection_revision'=>0,'recording_ids'=>[$recording]];
    provider_publish_test_post($fx,$selection,null,200,null,true);
    $manifest=provider_publish_test_post($fx,['action'=>'import.manifest','site_id'=>$site['site_id']],null,200,null,true);
    $check($manifest['items'][0]['asset_id'],$result['asset_id'],'Import pointed to another file');
    $check($manifest['items'][0]['availability'],'ready','Imported song unavailable');
    $receipt=provider_publish_test_post($fx,$begin,null,200,null,true,'',true);
    $check($receipt['identity']['catalog_track_id'],$result['catalog_track_id'],'Play referenced wrong catalog track');
    $check($receipt['identity']['asset_id'],$result['asset_id'],'Play referenced wrong upload');
    $media=$receipt['media']['url'];
    $check(str_starts_with($media,$fx['canonical_url'].'/api/music-provider-media-v1.php?ticket='),true,'Playback used a different provider');
    $ch=curl_init($fx['base_url'].substr($media,strlen($fx['canonical_url'])));
    curl_setopt_array($ch,[CURLOPT_HTTPHEADER=>['Origin: '.$site['origin']],CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>10,CURLOPT_PROXY=>'']);
    $bytes=curl_exec($ch);
    $check(curl_getinfo($ch,CURLINFO_RESPONSE_CODE),200,'Media GET failed');
    $check(hash('sha256',$bytes),hash_file('sha256',$path),'Media bytes changed');
    $resume=provider_playback_test_event($begin,$receipt,1);
    $playing=provider_publish_test_post($fx,$resume,null,200,null,true,$begin['playback_key'],true);
    $check($playing['accepted_played_ms'],0,'Byte delivery became listened time');
    usleep(300000);
    $heartbeat=provider_playback_test_event($begin,$receipt,2,['event_type'=>'heartbeat','elapsed_ms'=>250,
        'cumulative_played_ms'=>250,'position_ms'=>250]);
    $heard=provider_publish_test_post($fx,$heartbeat,null,200,null,true,$begin['playback_key'],true);
    $check($heard['accepted_played_ms'],250,'Heartbeat did not record time');
    $check($heard['coverage']['delivery'],'server_emitted_bytes','No server delivery recorded');
    provider_publish_test_post($fx,$heartbeat,null,200,null,true,$begin['playback_key'],true);
    $check((int)db()->query('SELECT COUNT(*) FROM track_play_sessions')->fetchColumn(),1,'Anonymous event wrote native listening history');
}

function provider_publish_test_run(array $fx): void
{
    $check='provider_playback_test_equal';
    $site=$fx['site'];
    $base=['site_id'=>$site['site_id'],'installation_id'=>$fx['installation_id'],'origin'=>$site['origin']];
    $status=['action'=>'connect.status']+$base;
    $initial=provider_publish_test_post($fx,$status);
    $check($initial['enabled'],true,'Grant unavailable');
    $path=provider_publish_test_wav(8);
    $song=['title'=>'Test fixture','artist'=>'Test artist','release'=>'Test album','genre'=>'Folk',
        'source_key'=>hash('sha256','example:1'),'revision'=>hash('sha256','rev:1'),'size'=>filesize($path),'extension'=>'wav',
        'sha256'=>hash_file('sha256',$path),'isrc'=>'USABC2600001','duration_ms'=>8000,
        'metadata'=>['performing_artist'=>'Test artist','words_by'=>'Test writer','music_by'=>'Test writer','publisher'=>'Test publisher',
            'language'=>'en','explicit'=>'no','release_date'=>'2026-03-05','label'=>'Test label','composition_copyright'=>'© Example','master_copyright'=>'℗ Example']];
    $create=['action'=>'publish.create','grant_id'=>$fx['grant_id'],'confirmed'=>true,'song'=>$song]+$base;
    $lookup=['action'=>'publish.status','keys'=>[$song['source_key']]]+$base;
    provider_publish_test_post($fx,$create,$path,401,'invalid_credential',false,'');
    provider_publish_test_post($fx,$create,$path,403,'invalid_request',false,null,true);
    provider_publish_test_post($fx,['origin'=>'https://other.example.test']+$create,$path,403,'connection_inactive');
    provider_publish_test_post($fx,['installation_id'=>music_song_metadata_v1_uuid()]+$create,$path,403,'connection_inactive');
    provider_publish_test_post($fx,['site_id'=>music_song_metadata_v1_uuid()]+$create,$path,403,'connection_inactive');
    provider_publish_test_post($fx,['workspace_id'=>2]+$create,$path,422,'invalid_request');
    provider_publish_test_post($fx,['confirmed'=>false]+$create,$path,422,'invalid_request');
    provider_publish_test_post($fx,['grant_id'=>music_song_metadata_v1_uuid()]+$create,$path,403,'publishing_disabled');
    provider_publish_test_post($fx,['song'=>['sha256'=>hash('sha256','wrong')]+$song]+$create,$path,422,'invalid_audio');
    provider_publish_test_post($fx,['song'=>['extension'=>'mp3']+$song]+$create,$path,422,'invalid_audio');
    provider_publish_test_post($fx,['song'=>['metadata'=>['royalty_rate'=>'100%']]+$song]+$create,$path,422,'invalid_metadata');
    $check(provider_publish_test_post($fx,$lookup)['publications'],[],'Rejected requests published a song');
    $storage=STONEFELLOW_ROOT.'/uploads/artist-music/1/track-*';
    $check(glob($storage),[],'Rejected requests retained files');

    // Exercise the final authority check after storage and metadata work have begun.
    db()->exec('CREATE TRIGGER revoke_during_save BEFORE INSERT ON music_recordings_v1
        BEGIN UPDATE music_provider_publish_grants_v1 SET enabled=0; END');
    provider_publish_test_post($fx,$create,$path,403,'publishing_disabled');
    db()->exec('DROP TRIGGER revoke_during_save');
    $check(glob($storage),[],'Failed authorization left an upload');
    $check((int)db()->query('SELECT COUNT(*) FROM music_provider_publications_v1')->fetchColumn(),0,'Lost permission committed a receipt');

    $result=provider_publish_test_post($fx,$create,$path)['published'];
    $check($result['status'],'published','Not published');
    $check(provider_publish_test_post($fx,$lookup)['publications'][$song['source_key']],$result,'Missing receipt');
    $row=music_song_metadata_v1_row(db(),1,$result['catalog_track_id']);
    $check($row['recording_id'],$result['recording_id'],'Recording mapping lost');
    $check($row['current_asset_id'],$result['asset_id'],'Asset mapping lost');
    $check((int)$row['source_track_id']>0,true,'No Player backing track');
    $metadata=music_song_metadata_v1_decode($row['metadata_json']);
    $check($metadata['isrc'],$song['isrc'],'ISRC missing');
    $check($metadata['performers'][0]['name'],$song['artist'],'Artist missing');
    $check($metadata['writers'][0]['name'],$song['metadata']['words_by'],'Writer missing');
    $check($metadata['publishers'][0]['name'],$song['metadata']['publisher'],'Publisher missing');
    $check(provider_publish_test_post($fx,$create,$path)['published'],$result,'Retry changed the publication');
    $changed=['revision'=>hash('sha256','rev:2')]+$song;
    provider_publish_test_post($fx,['song'=>$changed]+$create,$path,409,'publication_conflict');
    $other=['source_key'=>hash('sha256','example:2'),'isrc'=>'']+$song;
    provider_publish_test_post($fx,['song'=>$other]+$create,$path,409,'duplicate_audio');
    $second=provider_publish_test_wav(10);
    $sameIsrc=['sha256'=>hash_file('sha256',$second),'size'=>filesize($second),'duration_ms'=>10000,'isrc'=>$song['isrc']]+$other;
    provider_publish_test_post($fx,['song'=>$sameIsrc]+$create,$second,409,'duplicate_isrc');
    $sameIsrc['isrc']='us-abc-26-00001';
    provider_publish_test_post($fx,['song'=>$sameIsrc]+$create,$second,409,'duplicate_isrc');
    $check(count(glob($storage)),1,'Failed or repeated publish leaked files');
    $check((int)db()->query('SELECT COUNT(*) FROM music_provider_publications_v1')->fetchColumn(),1,'Retry added a receipt');
    $check((int)db()->query('SELECT COUNT(*) FROM artist_catalog_tracks_v181')->fetchColumn(),4,'Failed publish left catalog rows');
    provider_publish_test_play($fx,$result,$path);
    $stats=provider_publish_test_post($fx,$status)['stats'];
    $check([$stats['published'],$stats['selected'],$stats['starts'],$stats['played_ms']],[1,1,1,250],'Unexpected site playback analytics');
    $check($stats['last_playback_ms']>0,true,'No last playback time');

    $fixtures=json_decode(file_get_contents(__DIR__.'/fixtures/stem-mp3-metadata-v1.json'),true,32,JSON_THROW_ON_ERROR);
    $mp3=STONEFELLOW_ROOT.'/stereo.mp3';
    file_put_contents($mp3,base64_decode($fixtures['fixtures'][1]['base64'],true));
    $track=['size'=>filesize($mp3),'sha256'=>hash_file('sha256',$mp3),'extension'=>'mp3','duration_ms'=>1280,'metadata'=>[]]+$other;
    $mp3Result=provider_publish_test_post($fx,['song'=>$track]+$create,$mp3)['published'];
    $check($mp3Result['status'],'published','MP3 unavailable');
    $check(music_provider_v1_selection(db(),$site['site_id']),[$result['recording_id']],'New publication changed selection');

    $inv=['action'=>'publish.inventory','offset'=>0]+$base;
    $inventory=provider_publish_test_post($fx,$inv);
    $check($inventory['total']>=2,true,'Missing publication inventory');
    $check(str_contains(json_encode($inventory),'stored_path'),false,'Storage path in inventory');
    provider_publish_test_post($fx,['snapshot'=>hash('sha256','old')]+$inv,null,409,'inventory_changed');
    // Simulate withdrawn selections in the disposable workspace. Crossing the
    // 500-song limit is a catalog pagination test, never an over-limit selection.
    $fixtureIds=[];
    $insert=db()->prepare('INSERT INTO music_provider_selections_v1(site_id,recording_id,position,selected_ms) VALUES(?,?,?,?)');
    $remove=db()->prepare('DELETE FROM music_provider_selections_v1 WHERE site_id=? AND recording_id=?');
    foreach([500,501] as $target){
        db()->beginTransaction();
        while(count($fixtureIds)+$inventory['total']<$target){
            $key=music_song_metadata_v1_uuid();$fixtureIds[]=$key;
            $insert->execute([$site['site_id'],$key,count($fixtureIds)+1,music_provider_v1_now()]);
        }
        db()->commit();
        if(isset($priorStamp))provider_publish_test_post($fx,['snapshot'=>$priorStamp,'offset'=>100]+$inv,null,409,'inventory_changed');
        $seen=[];$params=$inv;$pages=0;
        do{
            $chunk=provider_publish_test_post($fx,$params);
            $check($chunk['total'],$target,'Paged inventory total changed');
            $check(count($chunk['items'])<=100,true,'Oversize inventory page');
            array_push($seen,...array_column($chunk['items'],'id'));
            $priorStamp=$chunk['snapshot'];
            $params=['offset'=>$chunk['next_offset'],'snapshot'=>$priorStamp]+$inv;
            ++$pages;
        }while($chunk['next_offset']!==null&&$pages<8);
        $check(count(array_unique($seen)),$target,'Tombstones lost from paged inventory');
        $check($pages,$target===500?5:6,'Incorrect page count');
    }
    db()->beginTransaction();
    foreach($fixtureIds as $key)$remove->execute([$site['site_id'],$key]);
    db()->commit();
    // Emulate a native public upload with no Stoneward receipt.
    db()->prepare('DELETE FROM music_provider_publications_v1 WHERE recording_id=?')->execute([$mp3Result['recording_id']]);
    $attach=['action'=>'publish.attach','grant_id'=>$fx['grant_id'],'confirmed'=>true,
        'source_key'=>$track['source_key'],'revision'=>$track['revision'],'sha256'=>$track['sha256'],'isrc'=>'',
        'recording_id'=>$mp3Result['recording_id']]+$base;
    provider_publish_test_post($fx,['isrc'=>$song['isrc']]+$attach,null,409,'duplicate_isrc');
    provider_publish_test_post($fx,['sha256'=>hash('sha256','altered')]+$attach,null,409,'publication_conflict');
    $linked=provider_publish_test_post($fx,$attach)['published'];
    $check($linked['recording_id'],$mp3Result['recording_id'],'Native match used incorrect recording');
    $check(provider_publish_test_post($fx,$attach)['published'],$linked,'Match retry duplicated the receipt');
    $check(music_provider_v1_selection(db(),$site['site_id']),[$result['recording_id']],'Attaching changed selection');

    provider_playback_test_owner('publishing.update',['site_id'=>$site['site_id'],'expected_revision'=>$site['revision'],
        'expected_publishing_revision'=>1,'enabled'=>false,'request_id'=>music_song_metadata_v1_uuid()],music_provider_v1_now());
    provider_publish_test_post($fx,$create,$path,403,'publishing_disabled');
    $check(provider_publish_test_post($fx,$status)['enabled'],false,'Revocation did not take effect');
    $check(provider_publish_test_post($fx,$lookup)['publications'][$song['source_key']],$result,'Revocation removed an existing publication');
    db()->prepare('UPDATE artist_catalog_tracks_v181 SET is_published=0 WHERE id=?')->execute([$result['catalog_track_id']]);
    $check(provider_publish_test_post($fx,$lookup)['publications'][$song['source_key']]['status'],'unavailable','Withdrawal not reflected');
}

if(defined('MUSIC_PROVIDER_PUBLISH_TEST_LIBRARY_ONLY'))return;

$process=null;
try{
    $fixture=provider_publish_test_fixture();
    $fixture['base_url']=provider_publish_test_server($process);
    if(($argv[1]??'')==='--serve'){
        echo json_encode($fixture,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),"\n";fflush(STDOUT);
        fgets(STDIN);
    }else{
        provider_publish_test_run($fixture);
        echo "MUSIC_PROVIDER_PUBLISH_V1=PASS real multipart WAV and MP3, grants, catalog identity, metadata, duplicate rollback, selection, media, playback evidence, status and withdrawal\n";
    }
}finally{
    if(is_resource($process)){proc_terminate($process);proc_close($process);}
    music_listening_test_clean_files(STONEFELLOW_ROOT);
}
